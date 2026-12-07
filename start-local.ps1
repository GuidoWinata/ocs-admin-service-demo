[CmdletBinding()]
param(
    [ValidateRange(1024,65535)][int]$Port = 8091,
    [string]$PublicKeyPath,
    [switch]$CheckOnly
)
$ErrorActionPreference = 'Stop'
Set-Location $PSScriptRoot
$ocsPhp = (Get-Command php -ErrorAction Stop).Source
$ocsPhpArgs = @('-d','upload_max_filesize=1024M','-d','post_max_size=1026M','-d','memory_limit=256M','-d','max_execution_time=3600','-d','max_input_time=3600')
$ocsModules = & $ocsPhp -m
foreach ($ocsExtension in @('sodium','pdo_mysql')) {
    if ($ocsModules -notcontains $ocsExtension) { $ocsPhpArgs += @('-d',"extension=$ocsExtension") }
}
$env:APP_ENV = 'local'
$env:APP_URL = "http://127.0.0.1:$Port"
$env:APP_DEBUG = 'false'
$env:DB_CONNECTION = 'mysql'
$env:SESSION_DRIVER = 'database'
$env:SESSION_SECURE_COOKIE = 'false'
$env:CACHE_STORE = 'database'
$env:QUEUE_CONNECTION = 'sync'
$env:APP_CONFIG_CACHE = "bootstrap/cache/ocs-central-local-config-$PID.php"
$env:APP_ROUTES_CACHE = "bootstrap/cache/ocs-central-local-routes-$PID.php"
if (!$PublicKeyPath) { $PublicKeyPath = Join-Path $env:LOCALAPPDATA 'OCS-Development\tauri-demo-keys\update.key.pub' }
if (Test-Path $PublicKeyPath) {
    $env:OCS_TAURI_PUBLIC_KEY = [IO.File]::ReadAllText($PublicKeyPath).Trim()
} elseif (!$env:OCS_TAURI_PUBLIC_KEY) {
    Write-Warning 'Public key belum dikonfigurasi. Jalankan dengan -PublicKeyPath <file.pub> sebelum upload.'
}
& $ocsPhp @ocsPhpArgs artisan ocs:db:check --no-interaction
if ($LASTEXITCODE -ne 0) { throw 'MySQL Central belum siap. Periksa .env dan database/sql-scripts. Server belum dijalankan.' }
if ($CheckOnly) { exit 0 }
Write-Output "OCS Central lokal: http://127.0.0.1:$Port"
Write-Output 'Buka /releases untuk upload tanpa login (mode lokal). Database Central: MySQL.'
Write-Output 'SQL scripts diterapkan secara manual. Tekan Ctrl+C untuk berhenti.'
$ocsRouter = Join-Path $PSScriptRoot 'vendor\laravel\framework\src\Illuminate\Foundation\resources\server.php'
Set-Location (Join-Path $PSScriptRoot 'public')
& $ocsPhp @ocsPhpArgs -S "127.0.0.1:$Port" -t . $ocsRouter
exit $LASTEXITCODE
