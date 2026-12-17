variable "name" {
  description = "Prefix for every resource name."
  type        = string
  default     = "studyloop-staging"

  validation {
    condition     = can(regex("^[a-z][a-z0-9-]{2,30}[a-z0-9]$", var.name))
    error_message = "name must be 4-32 lowercase letters, digits or hyphens."
  }
}

variable "region" {
  description = "DigitalOcean region for the app, databases and the Spaces bucket."
  type        = string
  default     = "fra1"
}

variable "app_region" {
  description = "App Platform region slug matching var.region."
  type        = string
  default     = "fra"
}

variable "domain" {
  description = "Public host name of staging (APP_URL and the WebSocket host baked into the image)."
  type        = string

  validation {
    condition     = can(regex("^([a-z0-9]([a-z0-9-]*[a-z0-9])?\\.)+[a-z]{2,}$", var.domain))
    error_message = "domain must be a lowercase host name without scheme or path."
  }
}

variable "image_registry" {
  description = "GitHub owner whose GHCR namespace holds the studyloop image."
  type        = string
}

variable "image_repository" {
  description = "Image repository name in GHCR."
  type        = string
  default     = "studyloop"
}

variable "image_tag" {
  description = "Full 40-character commit SHA of the image to run. Tags are never reused, so a rollback is a deploy of an older SHA."
  type        = string

  validation {
    condition     = can(regex("^[0-9a-f]{40}$", var.image_tag))
    error_message = "image_tag must be a full 40-character lowercase commit SHA."
  }
}

variable "image_registry_credentials" {
  description = "`<github user>:<read:packages token>` when the GHCR package is private; empty for a public package."
  type        = string
  default     = ""
  sensitive   = true
}

variable "ai_provider" {
  description = "Item drafting model on staging. Only the deterministic mock: staging never sends course material to a model provider."
  type        = string
  default     = "mock"

  validation {
    condition     = var.ai_provider == "mock"
    error_message = "staging only runs the mock drafting provider."
  }
}

variable "ai_monthly_token_budget" {
  description = "AI_MONTHLY_TOKEN_BUDGET per organization; 0 turns drafting off."
  type        = number
  default     = 50000

  validation {
    condition     = var.ai_monthly_token_budget >= 0 && floor(var.ai_monthly_token_budget) == var.ai_monthly_token_budget
    error_message = "ai_monthly_token_budget must be a whole number of tokens, 0 or more."
  }
}

variable "web_instance_count" {
  description = "Web containers. Sessions, cache and queues live in Valkey, so more than one is safe."
  type        = number
  default     = 1

  validation {
    condition     = var.web_instance_count >= 1 && var.web_instance_count <= 3
    error_message = "web_instance_count must be between 1 and 3 on staging."
  }
}

variable "instance_size" {
  description = "App Platform size for web, Horizon, Reverb and the scheduler."
  type        = string
  default     = "apps-s-1vcpu-1gb"
}

variable "mysql_size" {
  description = "Managed MySQL node size."
  type        = string
  default     = "db-s-1vcpu-1gb"
}

variable "valkey_size" {
  description = "Managed Valkey node size."
  type        = string
  default     = "db-s-1vcpu-1gb"
}

variable "allowed_admin_ips" {
  description = "Extra addresses (CIDR) allowed to reach MySQL and Valkey directly, e.g. for a one-off restore. Empty: only the app."
  type        = list(string)
  default     = []

  validation {
    condition     = alltrue([for ip in var.allowed_admin_ips : can(cidrhost(ip, 0)) && !contains(["0.0.0.0/0", "::/0"], ip)])
    error_message = "allowed_admin_ips must be CIDR ranges and never the whole internet."
  }
}

variable "alert_emails" {
  description = "Addresses that receive deploy failure and resource alerts."
  type        = list(string)
  default     = []
}

variable "public_demo" {
  description = "Run this app as the public demo: the demo password is published, the demo is seeded after each deploy and reset every night. Only with the mock model."
  type        = bool
  default     = false
}

variable "demo_reset_at" {
  description = "UTC time (HH:MM) of the nightly demo reset when public_demo is on."
  type        = string
  default     = "04:00"

  validation {
    condition     = can(regex("^([01][0-9]|2[0-3]):[0-5][0-9]$", var.demo_reset_at))
    error_message = "demo_reset_at must be HH:MM in 24-hour UTC."
  }
}
