# Staging: provisioning, deploy, rollback and seed reset

Staging runs the same image as production would, with synthetic data only and the deterministic mock drafting model. Everything is described in Terraform under [`infra/staging`](../../infra/staging); nothing is created by hand except the Terraform state bucket and the DNS record.

## What gets created

| Part | DigitalOcean resource | Notes |
|---|---|---|
| Web | App Platform service `web` | FrankenPHP serving `public/` on :8000, health check `GET /health` (database + cache). `web_instance_count` 1–3. |
| Live updates | App Platform service `reverb` | Reverb on :8080. Browsers reach it at `wss://<domain>/app/…` (ingress rule), the app broadcasts to `http://reverb:8080` on the internal network. Health check `GET /up`. |
| Queue workers | App Platform worker `horizon` | One Horizon supervisor per queue (staging sizes in `config/horizon.php`), 300 s termination grace so a drafting job (240 s) can finish. |
| Scheduler | App Platform worker `scheduler` | `schedule:work` (Horizon metrics snapshots). |
| Migrations | App Platform `PRE_DEPLOY` job `predeploy` | `deploy:check`, then `migrate --force --isolated`. If either fails the deploy stops and the running version keeps serving. |
| Database | Managed MySQL 8 + database `studyloop` + user `studyloop` | The app's own user, never `doadmin`. TLS with the cluster CA (`DB_CA_CERT`, written to a file by the entry point). |
| Sessions, cache, queues | Managed Valkey 8 | `rediss://` only, eviction policy `noeviction` so queued jobs are never dropped. |
| Course material | Private Spaces bucket `<name>-materials` + a Spaces key limited to it | Versioned; old versions expire after 30 days. Web and workers share no disk, so material must live here. |
| Firewalls | `digitalocean_database_firewall` on both clusters | Only the app; `allowed_admin_ips` adds CIDR ranges (never `0.0.0.0/0`) for a one-off restore. |
| Secrets | `random_bytes` / `random_password` | `APP_KEY`, Reverb key/secret, demo password. Stored as App Platform `SECRET` variables and in Terraform state, never in the repository. |
| Alerts | App alerts `DEPLOYMENT_FAILED`, `DOMAIN_FAILED` | Mailed to `alert_emails`. |

Settings are in `local.plain_env` / `local.secret_env` of `infra/staging/main.tf`. `terraform test` (mocked providers, no account needed, also run by CI's `staging-config` job) checks the rules above: safe app settings, one pinned image for every component, secrets typed `SECRET`, a private versioned bucket, a bucket-scoped key, app-only firewalls, refused `latest` tags, refused real model providers and refused internet-wide admin ranges.

## The deploy check

`php artisan deploy:check` runs first in every pre-deploy job. In `staging` and `production` (or with `--strict`) it fails the deploy when any of these is true; elsewhere it only warns. It prints a code and the config key, never the value.

| Code | Refused when |
|---|---|
| `debug_enabled` | `APP_DEBUG` is true |
| `missing_app_key` | `APP_KEY` is empty |
| `insecure_app_url` | `APP_URL` is not `https://` |
| `insecure_session_cookie` | `SESSION_SECURE_COOKIE` is not true |
| `unsupported_database` | the default connection is not MySQL |
| `weak_database_password` | the MySQL password is empty or a `.env.example` value |
| `database_tls_missing` | no CA certificate is configured for MySQL (`DB_CA_CERT` or `MYSQL_ATTR_SSL_CA`) |
| `redis_driver_required` | cache, sessions or queues do not use Redis |
| `redis_tls_missing` | a Redis connection is neither `rediss://`, a `tls://` host nor `scheme = tls` |
| `log_channel_not_json` | `LOG_CHANNEL` is not `json` |
| `material_storage_not_shared` | `STUDYLOOP_MATERIALS_DISK` is not an S3 disk |
| `object_storage_incomplete` | the S3 disk lacks a bucket, key or secret |
| `default_reverb_credentials` | broadcasting is on and a Reverb id/key/secret is empty or a `.env.example` value |
| `unknown_ai_provider` | `AI_PROVIDER` is not `mock`, `hosted` or `local` |
| `unknown_scheduler` | `STUDYLOOP_SCHEDULER` is not `sm2` or `fsrs` |
| `csp_not_enforced` | `STUDYLOOP_CSP` is not `enforce` |
| `invalid_csp_source` | `STUDYLOOP_CSP_CONNECT_SRC` holds something other than http(s)/ws(s) origins |
| `invalid_csp_report_uri` | `STUDYLOOP_CSP_REPORT_URI` is set and not an `https://` URL |
| `rate_limit_disabled` | `STUDYLOOP_LIMIT_LIVEWIRE_PER_MINUTE` is 0 |
| `weak_demo_password` | `DEMO_PASSWORD` is set and shorter than 16 characters |
| `missing_demo_password` | `STUDYLOOP_PUBLIC_DEMO` is on and `DEMO_PASSWORD` is empty |
| `demo_model_not_mock` | `STUDYLOOP_PUBLIC_DEMO` is on and `AI_PROVIDER` is not `mock` |
| `invalid_demo_reset_time` | `STUDYLOOP_PUBLIC_DEMO` is on and `STUDYLOOP_DEMO_RESET_AT` is not `HH:MM` |

`tests/Feature/Ops/DeploymentCheckTest.php` covers each code and the exit codes.

## First provisioning

Needs: Terraform ≥ 1.7, `doctl`, a DigitalOcean token with write access, a Spaces key for the state bucket, and DNS control over the staging domain.

```bash
export DIGITALOCEAN_TOKEN=…            # never commit
export AWS_ACCESS_KEY_ID=… AWS_SECRET_ACCESS_KEY=…   # Spaces key for the state bucket
cd infra/staging
cp backend.hcl.example backend.hcl     # git-ignored; point it at the state bucket
terraform init -backend-config=backend.hcl
```

The provider also needs `SPACES_ACCESS_KEY_ID` / `SPACES_SECRET_ACCESS_KEY` (it manages the material bucket through the Spaces API).

1. Create the secrets and data services first, so the image can be built with the right Reverb key:
   ```bash
   terraform apply -var-file=staging.tfvars \
     -target=random_password.reverb_key -target=random_password.reverb_secret \
     -target=random_password.demo -target=random_bytes.app_key
   terraform output -raw reverb_app_key
   ```
   `staging.tfvars` is git-ignored; start from `example.tfvars`.
2. Run the **Staging image** workflow (Actions → Staging image) on the commit to deploy, with the staging domain as `reverb_host` and the key from step 1. It pushes `ghcr.io/<owner>/studyloop:<full sha>`. The Reverb key is public (browsers send it); the secret never leaves App Platform.
3. `terraform plan -var-file=staging.tfvars -var image_tag=<full sha>`, review it, then `terraform apply` the same plan. The first deploy runs `predeploy` (check + migrations) before any web container starts.
4. Point a `CNAME` for the domain at `terraform output -raw default_ingress`. App Platform issues the certificate.
5. Seed the demo data once (below) and sign in with an account from [setup.md](../setup.md#demo-accounts) and `terraform output -raw demo_password`.

## Deploy

Every deploy is one image SHA, built by the workflow from a commit on `main` that passed CI:

```bash
terraform plan -var-file=staging.tfvars -var image_tag=<sha> -out=deploy.plan
terraform apply deploy.plan
```

App Platform then runs `predeploy` with the new image, and only if it succeeds replaces the web, Reverb, Horizon and scheduler containers. Horizon gets SIGTERM and 300 s to finish running jobs; jobs still queued stay in Valkey and are picked up by the new workers.

After the deploy:

```bash
curl -fsS https://<domain>/health          # {"status":"ok",…}
doctl apps logs <app_id> predeploy --type deploy   # deploy:check + migrations
doctl apps logs <app_id> horizon --type run --follow
```

Logs are one redacted JSON object per line with `request_id` (see [queues-and-logging.md](queues-and-logging.md)); quote the `X-Request-Id` response header when reporting a problem.

### Migration rules

Migrations run before the new code serves traffic, while the old code is still running. So every migration must work with the code before it:

- add tables, nullable columns and indexes in one release; start using them in the next;
- drop or rename a column only once no deployed code reads it;
- every migration has a working `down()` — CI runs all of them up, down and up again on MySQL 8.

## Rollback

1. Find the last good SHA (`doctl apps list-deployments <app_id>` or the previous `image_tag` in the plan history).
2. If the bad release only **added** schema (the normal case), deploy the old SHA as above. The old code ignores new tables and columns.
3. If the bad release changed schema the old code can't run on, undo it first, from a console in the still-running web container:
   ```bash
   doctl apps console <app_id> web
   php artisan migrate:status
   php artisan migrate:rollback --step=<migrations of the bad release> --force
   ```
   then deploy the old SHA.
4. If `predeploy` itself failed, nothing was switched: fix forward or re-run with the previous SHA. A migration that failed half-way on MySQL may have left a table behind (MySQL can't roll DDL back); drop it by hand before retrying.

A bad `.env` setting is a Terraform change, so it is rolled back by applying the previous configuration commit.

## Seed reset

Staging only ever holds synthetic data, so it can be reset to the demo state:

```bash
doctl apps console <app_id> web
php artisan down --retry=60                 # maintenance flag in Valkey: every web container
php artisan horizon:clear --queue=parsing && php artisan horizon:clear --queue=ai && php artisan horizon:clear --queue=analytics
php artisan queue:flush                     # forget failed jobs
php artisan migrate:fresh --seed --force     # drops every table, then runs DemoSeeder
php artisan up
```

The demo accounts get `DEMO_PASSWORD` again (`terraform output -raw demo_password`). Uploaded files stay in the bucket under `materials/<course>/<sha256>.<ext>`; they are content-addressed, so the reseeded courses reuse identical files and others are simply unreferenced. To empty the bucket too, delete the `materials/` prefix with any S3 client using the material key — never the whole bucket, which Terraform owns.

The image's `seed` role (`studyloop seed`) refuses to run when `APP_ENV=production`.

On the public demo (`public_demo = true`) the scheduler does this every night with `php artisan demo:reset --yes`; see [public-demo.md](public-demo.md).

## Tearing down

`terraform destroy -var-file=staging.tfvars`. The material bucket is versioned and not force-destroyed: empty it first (all versions) or the destroy stops there, which is deliberate.

## Not covered yet

- The image has not been built or run in Docker here; its steps were replayed outside a container (no-dev install, autoload, package discovery, entry point with staging variables, `deploy:check`), and the trusted-proxy handling was checked against the PHP server.
- No `terraform apply` against a real account has run yet, and the staging browser suite (D54) and first demo (D56) are still to do.
