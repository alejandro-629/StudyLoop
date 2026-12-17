# StudyLoop staging on DigitalOcean: App Platform runs one image in five
# roles (web, Reverb, Horizon, scheduler, pre-deploy migrations) against
# managed MySQL 8, managed Valkey (Redis protocol, TLS) and a private Spaces
# bucket for course material. Only the app can reach the databases.

locals {
  app_url        = "https://${var.domain}"
  spaces_host    = "${var.region}.digitaloceanspaces.com"
  materials_name = "${var.name}-materials"

  image = {
    registry_type        = "GHCR"
    registry             = var.image_registry
    repository           = var.image_repository
    tag                  = var.image_tag
    registry_credentials = var.image_registry_credentials == "" ? null : var.image_registry_credentials
  }

  # Plain settings. Everything secret or generated is in local.secret_env.
  plain_env = {
    APP_NAME                            = "StudyLoop"
    APP_ENV                             = "staging"
    APP_DEBUG                           = "false"
    APP_URL                             = local.app_url
    APP_TIMEZONE                        = "UTC"
    APP_MAINTENANCE_DRIVER              = "cache"
    APP_MAINTENANCE_STORE               = "redis"
    LOG_CHANNEL                         = "json"
    LOG_LEVEL                           = "info"
    TRUSTED_PROXIES                     = "*"
    DB_CONNECTION                       = "mysql"
    DB_HOST                             = digitalocean_database_cluster.mysql.private_host
    DB_PORT                             = tostring(digitalocean_database_cluster.mysql.port)
    DB_DATABASE                         = digitalocean_database_db.app.name
    DB_USERNAME                         = digitalocean_database_user.app.name
    SESSION_DRIVER                      = "redis"
    SESSION_SECURE_COOKIE               = "true"
    SESSION_ENCRYPT                     = "true"
    CACHE_STORE                         = "redis"
    QUEUE_CONNECTION                    = "redis"
    REDIS_CLIENT                        = "phpredis"
    REDIS_QUEUE_RETRY_AFTER             = "300"
    BROADCAST_CONNECTION                = "reverb"
    REVERB_APP_ID                       = "${var.name}-reverb"
    REVERB_HOST                         = "reverb"
    REVERB_PORT                         = "8080"
    REVERB_SCHEME                       = "http"
    REVERB_SERVER_HOST                  = "0.0.0.0"
    REVERB_SERVER_PORT                  = "8080"
    FILESYSTEM_DISK                     = "local"
    STUDYLOOP_MATERIALS_DISK            = "s3"
    AWS_DEFAULT_REGION                  = "us-east-1"
    AWS_BUCKET                          = digitalocean_spaces_bucket.materials.name
    AWS_ENDPOINT                        = "https://${local.spaces_host}"
    AWS_USE_PATH_STYLE_ENDPOINT         = "false"
    MAIL_MAILER                         = "log"
    AI_PROVIDER                         = var.ai_provider
    AI_MONTHLY_TOKEN_BUDGET             = tostring(var.ai_monthly_token_budget)
    STUDYLOOP_QUEUE_STALE_AFTER_MINUTES = "10"
    STUDYLOOP_RELEASE                   = var.image_tag
    STUDYLOOP_PUBLIC_DEMO               = tostring(var.public_demo)
    STUDYLOOP_DEMO_RESET_AT             = var.demo_reset_at
  }

  secret_env = {
    APP_KEY               = "base64:${random_bytes.app_key.base64}"
    DB_PASSWORD           = digitalocean_database_user.app.password
    DB_CA_CERT            = data.digitalocean_database_ca.mysql.certificate
    REDIS_URL             = digitalocean_database_cluster.valkey.private_uri
    REVERB_APP_KEY        = random_password.reverb_key.result
    REVERB_APP_SECRET     = random_password.reverb_secret.result
    AWS_ACCESS_KEY_ID     = digitalocean_spaces_key.materials.access_key
    AWS_SECRET_ACCESS_KEY = digitalocean_spaces_key.materials.secret_key
    DEMO_PASSWORD         = random_password.demo.result
  }
}

# --- Generated secrets ------------------------------------------------------

resource "random_bytes" "app_key" {
  length = 32
}

resource "random_password" "reverb_key" {
  length  = 32
  special = false
}

resource "random_password" "reverb_secret" {
  length  = 48
  special = false
}

resource "random_password" "demo" {
  length  = 24
  special = false
}

# --- MySQL 8 ------------------------------------------------------------------

resource "digitalocean_database_cluster" "mysql" {
  name       = "${var.name}-mysql"
  engine     = "mysql"
  version    = "8"
  size       = var.mysql_size
  region     = var.region
  node_count = 1
  tags       = [var.name]
}

resource "digitalocean_database_db" "app" {
  cluster_id = digitalocean_database_cluster.mysql.id
  name       = "studyloop"
}

# The app gets its own user; the cluster's admin user is never handed out.
resource "digitalocean_database_user" "app" {
  cluster_id        = digitalocean_database_cluster.mysql.id
  name              = "studyloop"
  mysql_auth_plugin = "caching_sha2_password"
}

data "digitalocean_database_ca" "mysql" {
  cluster_id = digitalocean_database_cluster.mysql.id
}

# --- Valkey (sessions, cache, Horizon queues) ---------------------------------

resource "digitalocean_database_cluster" "valkey" {
  name       = "${var.name}-valkey"
  engine     = "valkey"
  version    = "8"
  size       = var.valkey_size
  region     = var.region
  node_count = 1
  # Queued jobs must never be evicted to make room for cache entries.
  eviction_policy = "noeviction"
  tags            = [var.name]
}

# --- Firewalls: the app (plus optional admin ranges) only -------------------

resource "digitalocean_database_firewall" "mysql" {
  cluster_id = digitalocean_database_cluster.mysql.id

  rule {
    type  = "app"
    value = digitalocean_app.studyloop.id
  }

  dynamic "rule" {
    for_each = var.allowed_admin_ips
    content {
      type  = "ip_addr"
      value = rule.value
    }
  }
}

resource "digitalocean_database_firewall" "valkey" {
  cluster_id = digitalocean_database_cluster.valkey.id

  rule {
    type  = "app"
    value = digitalocean_app.studyloop.id
  }

  dynamic "rule" {
    for_each = var.allowed_admin_ips
    content {
      type  = "ip_addr"
      value = rule.value
    }
  }
}

# --- Course material ----------------------------------------------------------

resource "digitalocean_spaces_bucket" "materials" {
  name   = local.materials_name
  region = var.region
  acl    = "private"

  # Material is content-addressed and never overwritten; versioning keeps a
  # deleted object recoverable during the staging demo.
  versioning {
    enabled = true
  }

  lifecycle_rule {
    enabled = true
    noncurrent_version_expiration {
      days = 30
    }
    abort_incomplete_multipart_upload_days = 1
  }
}

# A key that can only read and write this bucket.
resource "digitalocean_spaces_key" "materials" {
  name = "${var.name}-materials"

  grant {
    bucket     = digitalocean_spaces_bucket.materials.name
    permission = "readwrite"
  }
}

# --- App Platform -------------------------------------------------------------

resource "digitalocean_app" "studyloop" {
  spec {
    name   = var.name
    region = var.app_region

    domain {
      name = var.domain
      type = "PRIMARY"
    }

    dynamic "env" {
      for_each = local.plain_env
      content {
        key   = env.key
        value = env.value
        scope = "RUN_TIME"
        type  = "GENERAL"
      }
    }

    dynamic "env" {
      for_each = nonsensitive(toset(keys(local.secret_env)))
      content {
        key   = env.value
        value = local.secret_env[env.value]
        scope = "RUN_TIME"
        type  = "SECRET"
      }
    }

    alert {
      rule = "DEPLOYMENT_FAILED"
      dynamic "destinations" {
        for_each = length(var.alert_emails) > 0 ? [1] : []
        content {
          emails = var.alert_emails
        }
      }
    }

    alert {
      rule = "DOMAIN_FAILED"
      dynamic "destinations" {
        for_each = length(var.alert_emails) > 0 ? [1] : []
        content {
          emails = var.alert_emails
        }
      }
    }

    # Runs before every deploy: refuses unsafe settings, then migrates. A
    # failure stops the deploy and the running version keeps serving.
    job {
      name               = "predeploy"
      kind               = "PRE_DEPLOY"
      run_command        = "studyloop predeploy"
      instance_size_slug = var.instance_size
      instance_count     = 1

      image {
        registry_type        = local.image.registry_type
        registry             = local.image.registry
        repository           = local.image.repository
        tag                  = local.image.tag
        registry_credentials = local.image.registry_credentials
      }
    }

    # Public demo only: seed the demo accounts and material after each
    # deploy (the seeder only adds what is missing). The scheduler resets
    # the demo every night at var.demo_reset_at (php artisan demo:reset).
    dynamic "job" {
      for_each = var.public_demo ? [1] : []
      content {
        name               = "seed-demo"
        kind               = "POST_DEPLOY"
        run_command        = "studyloop seed"
        instance_size_slug = var.instance_size
        instance_count     = 1

        image {
          registry_type        = local.image.registry_type
          registry             = local.image.registry
          repository           = local.image.repository
          tag                  = local.image.tag
          registry_credentials = local.image.registry_credentials
        }
      }
    }

    service {
      name               = "web"
      run_command        = "studyloop web"
      http_port          = 8000
      instance_size_slug = var.instance_size
      instance_count     = var.web_instance_count

      image {
        registry_type        = local.image.registry_type
        registry             = local.image.registry
        repository           = local.image.repository
        tag                  = local.image.tag
        registry_credentials = local.image.registry_credentials
      }

      health_check {
        http_path             = "/health"
        initial_delay_seconds = 10
        period_seconds        = 15
        timeout_seconds       = 5
        failure_threshold     = 3
      }
    }

    # Browsers reach Reverb through the public domain under /app (the Pusher
    # protocol's WebSocket path); the web service broadcasts to it over the
    # internal network at reverb:8080.
    service {
      name               = "reverb"
      run_command        = "studyloop reverb"
      http_port          = 8080
      instance_size_slug = var.instance_size
      instance_count     = 1

      image {
        registry_type        = local.image.registry_type
        registry             = local.image.registry
        repository           = local.image.repository
        tag                  = local.image.tag
        registry_credentials = local.image.registry_credentials
      }

      health_check {
        port              = 8080
        http_path         = "/up"
        period_seconds    = 30
        failure_threshold = 3
      }
    }

    worker {
      name               = "horizon"
      run_command        = "studyloop horizon"
      instance_size_slug = var.instance_size
      instance_count     = 1

      image {
        registry_type        = local.image.registry_type
        registry             = local.image.registry
        repository           = local.image.repository
        tag                  = local.image.tag
        registry_credentials = local.image.registry_credentials
      }

      # Longest job (AI drafting) has a 240 s timeout; let it finish.
      termination {
        grace_period_seconds = 300
      }
    }

    worker {
      name               = "scheduler"
      run_command        = "studyloop scheduler"
      instance_size_slug = var.instance_size
      instance_count     = 1

      image {
        registry_type        = local.image.registry_type
        registry             = local.image.registry
        repository           = local.image.repository
        tag                  = local.image.tag
        registry_credentials = local.image.registry_credentials
      }
    }

    ingress {
      rule {
        component {
          name                 = "reverb"
          preserve_path_prefix = true
        }
        match {
          path {
            prefix = "/app"
          }
        }
      }

      rule {
        component {
          name = "web"
        }
        match {
          path {
            prefix = "/"
          }
        }
      }
    }
  }
}
