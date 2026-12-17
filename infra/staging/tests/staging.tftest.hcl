# terraform test on mocked providers: no DigitalOcean account or token needed.

mock_provider "digitalocean" {
  mock_data "digitalocean_database_ca" {
    defaults = {
      certificate = "-----BEGIN CERTIFICATE-----\nMOCK\n-----END CERTIFICATE-----"
    }
  }

  mock_resource "digitalocean_database_cluster" {
    defaults = {
      private_host = "private-db.internal"
      port         = 25060
      private_uri  = "rediss://default:mock@private-valkey.internal:25061"
    }
  }
}

# The random provider is real: it needs no account and keeps lengths honest.

variables {
  domain         = "staging.studyloop.example.org"
  image_registry = "alejandro-629"
  image_tag      = "0123456789abcdef0123456789abcdef01234567"
}

run "app_settings_are_safe_for_staging" {
  command = plan

  assert {
    condition = alltrue([
      for e in digitalocean_app.studyloop.spec[0].env :
      contains(["APP_ENV=staging", "APP_DEBUG=false", "LOG_CHANNEL=json", "SESSION_SECURE_COOKIE=true", "STUDYLOOP_MATERIALS_DISK=s3", "AI_PROVIDER=mock", "APP_URL=https://staging.studyloop.example.org"], "${e.key}=${e.value}")
      if contains(["APP_ENV", "APP_DEBUG", "LOG_CHANNEL", "SESSION_SECURE_COOKIE", "STUDYLOOP_MATERIALS_DISK", "AI_PROVIDER", "APP_URL"], e.key) && e.type == "GENERAL"
    ])
    error_message = "staging must run with APP_ENV=staging, no debug, JSON logs, Secure cookies, S3 material and the mock model."
  }

  assert {
    condition     = length([for e in digitalocean_app.studyloop.spec[0].env : e if e.type == "GENERAL"]) >= 30
    error_message = "the plain settings are missing."
  }

  assert {
    condition     = digitalocean_app.studyloop.spec[0].job[0].kind == "PRE_DEPLOY" && digitalocean_app.studyloop.spec[0].job[0].run_command == "studyloop predeploy"
    error_message = "migrations must run as a pre-deploy job behind deploy:check."
  }

  assert {
    condition = alltrue(concat(
      [for s in digitalocean_app.studyloop.spec[0].service : s.image[0].tag == var.image_tag && s.image[0].registry_type == "GHCR"],
      [for w in digitalocean_app.studyloop.spec[0].worker : w.image[0].tag == var.image_tag],
      [for j in digitalocean_app.studyloop.spec[0].job : j.image[0].tag == var.image_tag],
    ))
    error_message = "every component must run the same pinned image."
  }

  assert {
    condition     = [for s in digitalocean_app.studyloop.spec[0].service : s.name] == ["web", "reverb"] && [for w in digitalocean_app.studyloop.spec[0].worker : w.name] == ["horizon", "scheduler"]
    error_message = "expected web + reverb services and horizon + scheduler workers."
  }

  assert {
    condition     = digitalocean_app.studyloop.spec[0].worker[0].termination[0].grace_period_seconds > 240
    error_message = "Horizon must get longer than the longest job timeout (240 s) to stop."
  }

  assert {
    condition     = digitalocean_app.studyloop.spec[0].ingress[0].rule[0].component[0].name == "reverb" && digitalocean_app.studyloop.spec[0].ingress[0].rule[0].match[0].path[0].prefix == "/app"
    error_message = "the WebSocket path /app must route to Reverb."
  }

  assert {
    condition     = digitalocean_spaces_bucket.materials.acl == "private" && digitalocean_spaces_bucket.materials.versioning[0].enabled
    error_message = "the material bucket must be private and versioned."
  }

  assert {
    condition     = digitalocean_database_cluster.valkey.engine == "valkey" && digitalocean_database_cluster.valkey.eviction_policy == "noeviction"
    error_message = "Valkey holds the queues and must never evict keys."
  }

  assert {
    condition     = digitalocean_database_cluster.mysql.engine == "mysql" && digitalocean_database_cluster.mysql.version == "8"
    error_message = "the database must be MySQL 8."
  }

  assert {
    condition     = length(digitalocean_database_firewall.mysql.rule) == 1 && length(digitalocean_database_firewall.valkey.rule) == 1
    error_message = "without admin ranges only the app may reach the databases."
  }

  assert {
    condition     = alltrue([for r in concat(tolist(digitalocean_database_firewall.mysql.rule), tolist(digitalocean_database_firewall.valkey.rule)) : r.type == "app"])
    error_message = "database firewalls must name the app, not addresses."
  }
}

run "secrets_are_generated_and_typed_secret" {
  command = apply

  assert {
    condition = toset([for e in digitalocean_app.studyloop.spec[0].env : e.key if e.type == "SECRET"]) == toset([
      "APP_KEY", "DB_PASSWORD", "DB_CA_CERT", "REDIS_URL", "REVERB_APP_KEY", "REVERB_APP_SECRET",
      "AWS_ACCESS_KEY_ID", "AWS_SECRET_ACCESS_KEY", "DEMO_PASSWORD",
    ])
    error_message = "every credential must be a SECRET env var."
  }

  assert {
    condition     = length(setintersection(toset([for e in digitalocean_app.studyloop.spec[0].env : e.key if e.type == "GENERAL"]), toset(["APP_KEY", "DB_PASSWORD", "REDIS_URL", "AWS_SECRET_ACCESS_KEY", "DEMO_PASSWORD"]))) == 0
    error_message = "no credential may also appear as a plain variable."
  }

  assert {
    condition     = length(random_bytes.app_key.base64) == 44 && length(random_password.demo.result) >= 16
    error_message = "APP_KEY must be 32 random bytes and the demo password at least 16 characters (deploy:check refuses shorter)."
  }

  assert {
    condition     = digitalocean_spaces_key.materials.grant[0].bucket == digitalocean_spaces_bucket.materials.name && length(digitalocean_spaces_key.materials.grant) == 1
    error_message = "the Spaces key must be limited to the material bucket."
  }

  assert {
    condition     = digitalocean_database_user.app.name != "doadmin"
    error_message = "the app must not use the cluster admin user."
  }

  assert {
    condition     = tolist(digitalocean_database_firewall.mysql.rule)[0].value == digitalocean_app.studyloop.id
    error_message = "the MySQL firewall must admit this app."
  }
}

run "admin_ranges_are_added_to_both_firewalls" {
  command = plan

  variables {
    allowed_admin_ips = ["203.0.113.10/32"]
  }

  assert {
    condition     = length(digitalocean_database_firewall.mysql.rule) == 2 && length(digitalocean_database_firewall.valkey.rule) == 2
    error_message = "admin ranges must be added next to the app rule."
  }
}

run "refuses_the_whole_internet" {
  command = plan

  variables {
    allowed_admin_ips = ["0.0.0.0/0"]
  }

  expect_failures = [var.allowed_admin_ips]
}

run "refuses_a_moving_image_tag" {
  command = plan

  variables {
    image_tag = "latest"
  }

  expect_failures = [var.image_tag]
}

run "refuses_a_real_model_provider" {
  command = plan

  variables {
    ai_provider = "hosted"
  }

  expect_failures = [var.ai_provider]
}

run "refuses_a_url_as_domain" {
  command = plan

  variables {
    domain = "https://staging.studyloop.example.org/"
  }

  expect_failures = [var.domain]
}

run "refuses_zero_web_instances" {
  command = plan

  variables {
    web_instance_count = 0
  }

  expect_failures = [var.web_instance_count]
}

run "alerts_mail_the_given_addresses" {
  command = plan

  variables {
    alert_emails = ["ops@studyloop.example.org"]
  }

  assert {
    condition     = alltrue([for a in digitalocean_app.studyloop.spec[0].alert : tolist(tolist(a.destinations)[0].emails) == tolist(["ops@studyloop.example.org"])])
    error_message = "every app alert must go to alert_emails."
  }
}

run "staging_is_not_a_public_demo_by_default" {
  command = plan

  assert {
    condition     = length(digitalocean_app.studyloop.spec[0].job) == 1
    error_message = "without public_demo only the pre-deploy job runs."
  }

  assert {
    condition = alltrue([
      for e in digitalocean_app.studyloop.spec[0].env :
      contains(["STUDYLOOP_PUBLIC_DEMO=false", "STUDYLOOP_RELEASE=${var.image_tag}"], "${e.key}=${e.value}")
      if contains(["STUDYLOOP_PUBLIC_DEMO", "STUDYLOOP_RELEASE"], e.key)
    ])
    error_message = "staging must report its image SHA and stay out of public demo mode."
  }
}

run "public_demo_seeds_after_deploy_and_resets_nightly" {
  command = plan

  variables {
    public_demo   = true
    demo_reset_at = "03:15"
  }

  assert {
    condition     = [for j in digitalocean_app.studyloop.spec[0].job : "${j.kind}:${j.name}:${j.run_command}"] == ["PRE_DEPLOY:predeploy:studyloop predeploy", "POST_DEPLOY:seed-demo:studyloop seed"]
    error_message = "the public demo must migrate before and seed after each deploy."
  }

  assert {
    condition     = digitalocean_app.studyloop.spec[0].job[1].image[0].tag == var.image_tag
    error_message = "the seed job must run the deployed image."
  }

  assert {
    condition = alltrue([
      for e in digitalocean_app.studyloop.spec[0].env :
      contains(["STUDYLOOP_PUBLIC_DEMO=true", "STUDYLOOP_DEMO_RESET_AT=03:15", "AI_PROVIDER=mock"], "${e.key}=${e.value}")
      if contains(["STUDYLOOP_PUBLIC_DEMO", "STUDYLOOP_DEMO_RESET_AT", "AI_PROVIDER"], e.key)
    ])
    error_message = "the public demo must turn demo mode on with the reset time and keep the mock model."
  }

  assert {
    condition     = output.demo_smoke_command == "python3 -B scripts/demo_smoke.py https://staging.studyloop.example.org --expect-release ${var.image_tag}"
    error_message = "the smoke command must check the deployed SHA."
  }
}

run "refuses_a_bad_reset_time" {
  command = plan

  variables {
    public_demo   = true
    demo_reset_at = "4:00"
  }

  expect_failures = [var.demo_reset_at]
}
