param([switch]$Standalone)
$ErrorActionPreference = 'Stop'
Set-Location (Split-Path -Parent $PSScriptRoot)
if (-not (Test-Path -LiteralPath '.env.local')) {
    throw 'Create .env.local using .env.local.example and supply the local CRM credentials, independent APP_SECRET and shared passenger encryption key.'
}
$composeArgs = @('compose', '-f', 'compose.yaml')
if (-not $Standalone) { $composeArgs += @('-f', 'compose.crm.yaml') }
function Invoke-SiteDocker {
    & docker @composeArgs @args
    if ($LASTEXITCODE -ne 0) { throw 'Site Docker command failed.' }
}
Invoke-SiteDocker build site_php
Invoke-SiteDocker run --rm --no-deps --user root site_php sh -c 'mkdir -p vendor var; chown www-data:www-data vendor var'
Invoke-SiteDocker run --rm --no-deps --user www-data site_php composer install --no-interaction --prefer-dist --no-scripts
Invoke-SiteDocker up -d
# Older CLI checks may have created root-owned compiled templates in the volume.
Invoke-SiteDocker exec -T --user root site_php chown -R www-data:www-data /var/www/html/var
Invoke-SiteDocker exec -T --user www-data site_php php bin/console cache:clear --env=prod --no-debug
Invoke-SiteDocker exec -T nginx nginx -s reload
Write-Host 'Site: http://localhost:8082 | Mailpit: http://localhost:8026'
