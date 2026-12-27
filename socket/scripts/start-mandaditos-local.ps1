$ErrorActionPreference = 'Stop'
$socketRoot = (Resolve-Path (Join-Path $PSScriptRoot '..')).Path
$apiEnvironment = Join-Path $socketRoot '../api/.env'
foreach ($line in Get-Content -LiteralPath $apiEnvironment) {
    if ($line -match '^(SOCKETCLUSTER_[A-Z_]+)=(.*)$') {
        $settingName = $Matches[1]
        $settingValue = $Matches[2].Trim().Trim('"').Trim("'")
        [Environment]::SetEnvironmentVariable($settingName, $settingValue, 'Process')
    }
}
$env:SOCKETCLUSTER_PORT = '38000'
$env:SOCKETCLUSTER_INTERNAL_PORT = '38001'
$env:SOCKETCLUSTER_BIND_HOST = '127.0.0.1'
$env:SOCKETCLUSTER_AUTH_ENABLED = 'true'
$env:SOCKETCLUSTER_AUTH_MODE = 'enforce'
$env:SOCKETCLUSTER_OPTIONS = '{"origins":"127.0.0.1:4200,127.0.0.1:8080"}'
$env:SOCKETCLUSTER_AUTHORIZE_URL = 'http://127.0.0.1:8000/int/v1/socket/authorize'
$env:SOCKETCLUSTER_CONFIG_URL = 'http://127.0.0.1:8000/int/v1/socket/config'
Push-Location $socketRoot
try { node server.js } finally { Pop-Location }
