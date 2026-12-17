output "app_id" {
  description = "App Platform app ID (for `doctl apps` commands in the runbook)."
  value       = digitalocean_app.studyloop.id
}

output "app_url" {
  description = "Public URL of staging."
  value       = local.app_url
}

output "default_ingress" {
  description = "App Platform host name to point the domain's CNAME at."
  value       = digitalocean_app.studyloop.default_ingress
}

output "materials_bucket" {
  description = "Private Spaces bucket holding course material."
  value       = digitalocean_spaces_bucket.materials.name
}

output "mysql_cluster_id" {
  value = digitalocean_database_cluster.mysql.id
}

output "valkey_cluster_id" {
  value = digitalocean_database_cluster.valkey.id
}

output "reverb_app_key" {
  description = "Public Reverb key; pass it as VITE_REVERB_APP_KEY when building the image."
  value       = random_password.reverb_key.result
  sensitive   = true
}

output "demo_password" {
  description = "Password of the seeded demo accounts."
  value       = random_password.demo.result
  sensitive   = true
}

output "demo_smoke_command" {
  description = "Outside-in check of the deployed demo (scripts/demo_smoke.py); export DEMO_SMOKE_PASSWORD=$(terraform output -raw demo_password) first."
  value       = "python3 -B scripts/demo_smoke.py ${local.app_url} --expect-release ${var.image_tag}"
}
