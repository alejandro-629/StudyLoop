# Public demo: deploy, nightly reset and monitoring

The public demo is the staging stack ([staging.md](staging.md)) run in **public demo mode**: its demo password is published, anyone can sign in with a demo account, and everything visitors change is wiped every night. It only ever holds the synthetic demo organizations (Northwind Community College, Harbor Tech Academy) and their sample course material.

## Turning it on

In the Terraform variables of the demo stack:

```hcl
public_demo   = true
demo_reset_at = "04:00"   # UTC, HH:MM
```

This sets three things in the app:

| Setting | Effect |
|---|---|
| `STUDYLOOP_PUBLIC_DEMO=true` | the scheduler runs `php artisan demo:reset --yes` daily; `/health` reports `"public_demo": true`; `deploy:check` adds the demo rules below |
| `STUDYLOOP_DEMO_RESET_AT` | time of the nightly reset (UTC) |
| `STUDYLOOP_RELEASE` | the deployed image SHA, reported by `/health` (set on every stack, demo or not) |

and adds a `seed-demo` **post-deploy** job (`studyloop seed`): after each deploy the demo seeder adds whatever is missing. It never overwrites existing rows or passwords.

`AI_PROVIDER` stays `mock` (Terraform refuses anything else), so visitors' typing never reaches a model provider.

### Extra deploy checks

With `STUDYLOOP_PUBLIC_DEMO=true`, `php artisan deploy:check` also refuses:

| Code | Refused when |
|---|---|
| `missing_demo_password` | `DEMO_PASSWORD` is empty (the seeder would generate one and print it into the deploy log) |
| `demo_model_not_mock` | `AI_PROVIDER` is not `mock` |
| `invalid_demo_reset_time` | `STUDYLOOP_DEMO_RESET_AT` is not `HH:MM` |

`weak_demo_password` (fewer than 16 characters) applies as everywhere. Terraform generates a 24-character password.

## The nightly reset

`php artisan demo:reset --yes` drops every table, migrates again and runs the demo seeders. It decides first, then deletes; when anything below holds it deletes nothing, prints `refused: <code>` for each reason and exits 2:

| Code | Refused when |
|---|---|
| `not_confirmed` | `--yes` was not given |
| `production` | `APP_ENV=production`, whatever else is set |
| `not_a_demo` | neither `APP_ENV` local/testing nor `STUDYLOOP_PUBLIC_DEMO=true` (plain staging resets by hand, see [staging.md](staging.md#seed-reset)) |
| `weak_demo_password` | public demo mode with a `DEMO_PASSWORD` shorter than 16 characters |
| `non_demo_data` | an organization other than `northwind-college` and `harbor-tech` exists: this database holds more than the demo |

Organizations are only ever created by the seeders, so `non_demo_data` means the command is pointed at the wrong database.

What a reset does not touch, on purpose:

- **Valkey.** Sessions, cache, queues and Horizon share it; flushing it would empty the queues of the running app too. Seeded rows get the same ids every night, so an open session still points at the same demo account; queued jobs for rows that no longer exist fail and show up as failed jobs.
- **Material files.** They are content-addressed in the Spaces bucket, so the reseeded courses reuse the same objects. Files visitors uploaded stay unreferenced (the bucket's lifecycle rule expires old versions; see [staging.md](staging.md#seed-reset) to empty the prefix).
- **Running containers.** The reset takes a few seconds; requests during it may fail once. Pick `demo_reset_at` outside the hours the demo is shown.

Locally (`APP_ENV=local`) the same command resets the development database to the seeded demo.

## Smoke test and monitoring

`scripts/demo_smoke.py` (standard library only) checks the demo from outside, the way a visitor's browser reaches it:

1. `/health` answers 200 with database and cache ok
2. it reports the expected version (`VERSION`) and, if given, release SHA
3. it runs in public demo mode (`--allow-private` skips this, e.g. for plain staging)
4. `/login` has an enforced nonce CSP with `frame-ancestors 'none'`, nosniff, `X-Frame-Options: DENY` and, over HTTPS, HSTS
5. signed out, `/dashboard` redirects to `/login`
6. the demo learner (`learner@studyloop.test`) signs in through the Livewire sign-in form
7. the dashboard shows the learner's cohort
8. the cohort's review page opens
9. signing out ends the session

It stops at the first failure. Exit codes: 0 all passed, 1 a check failed, 2 usage error (no `DEMO_SMOKE_PASSWORD`, not an origin, plain HTTP to a remote host). The password is read from the environment only and never printed.

```bash
export DEMO_SMOKE_PASSWORD="$(terraform -chdir=infra/staging output -raw demo_password)"
terraform -chdir=infra/staging output -raw demo_smoke_command | sh
```

`.github/workflows/demo-monitor.yml` runs it every 30 minutes. Repository settings: variable `DEMO_URL` (the workflow does nothing without it), optional `DEMO_EXPECT_VERSION` and `DEMO_EXPECT_RELEASE`, and secret `DEMO_SMOKE_PASSWORD`. A failed scheduled run is the alert; App Platform's own `DEPLOYMENT_FAILED`/`DOMAIN_FAILED` alerts go to `alert_emails`.

After the nightly reset the sign-in check keeps passing: the password comes from `DEMO_PASSWORD`, which the reset reuses. Five failed sign-ins in a minute lock the demo learner for a minute (the normal sign-in throttle), so a wrong `DEMO_SMOKE_PASSWORD` fails the next runs too until it is fixed.

## Release candidate

The demo runs the release named in `VERSION` (`1.0.0-rc.1`), reported by `/health` as `version`. `CHANGELOG.md` is generated from the `--no-ff` merges on `main`:

```bash
python3 -B scripts/changelog.py --output CHANGELOG.md
python3 -B scripts/changelog.py --check CHANGELOG.md   # exit 1 when stale
```

`python3 -B -m unittest discover -s scripts/tests` tests both scripts (CI job `release-tools`).

## Not done yet

- No restore rehearsal from a managed MySQL backup into a fresh cluster.
- The stack has not been applied to a real DigitalOcean account; the monitor has not run against a deployed demo.
