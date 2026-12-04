[CmdletBinding()]
param(
    [ValidateRange(1024,65535)][int]$Port = 8091,
    [string]$PublicKeyPath,
    [switch]$MigrateOnly
)
$ErrorActionPreference = 'Stop'
Set-Location $PSScriptRoot
$ocsPhp = (Get-Command php -ErrorAction Stop).Source
$ocsPhpArgs = @('-d','upload_max_filesize=1024M','-d','post_max_size=1026M','-d','memory_limit=256M','-d','max_execution_time=3600','-d','max_input_time=3600')
$ocsModules = & $ocsPhp -m
foreach ($ocsExtension in @('sodium','pdo_sqlite','sqlite3')) {
    if ($ocsModules -notcontains $ocsExtension) { $ocsPhpArgs += @('-d',"extension=$ocsExtension") }
}
$env:APP_ENV = 'local'
$env:APP_URL = "http://127.0.0.1:$Port"
$env:APP_DEBUG = 'false'
$env:DB_CONNECTION = 'sqlite'
$env:DB_DATABASE = Join-Path $PSScriptRoot 'database\ocs-local.sqlite'
$env:DB_URL = ''
$env:SESSION_DRIVER = 'file'
$env:CACHE_STORE = 'file'
$env:APP_CONFIG_CACHE = "bootstrap/cache/ocs-central-local-config-$PID.php"
$env:APP_ROUTES_CACHE = "bootstrap/cache/ocs-central-local-routes-$PID.php"
if (!(Test-Path $env:DB_DATABASE)) { [IO.File]::WriteAllBytes($env:DB_DATABASE, [byte[]]@()) }
if (!$PublicKeyPath) { $PublicKeyPath = Join-Path $env:LOCALAPPDATA 'OCS-Development\tauri-demo-keys\update.key.pub' }
if (Test-Path $PublicKeyPath) {
    $env:OCS_TAURI_PUBLIC_KEY = [IO.File]::ReadAllText($PublicKeyPath).Trim()
} elseif (!$env:OCS_TAURI_PUBLIC_KEY) {
    Write-Warning 'Public key belum dikonfigurasi. Jalankan dengan -PublicKeyPath <file.pub> sebelum upload.'
}
& $ocsPhp @ocsPhpArgs artisan migrate --force --no-interaction
if ($LASTEXITCODE -ne 0) { throw 'Migrasi katalog lokal gagal. Server belum dijalankan.' }
if ($MigrateOnly) { exit 0 }
Write-Output "OCS Central lokal: http://127.0.0.1:$Port"
Write-Output 'Buka /releases untuk upload tanpa login (mode lokal). Server ini memakai SQLite lokal khusus katalog rilis.'
Write-Output 'Konfigurasi/kredensial MySQL di .env tidak diubah. Tekan Ctrl+C untuk berhenti.'
$ocsRouter = Join-Path $PSScriptRoot 'vendor\laravel\framework\src\Illuminate\Foundation\resources\server.php'
Set-Location (Join-Path $PSScriptRoot 'public')
& $ocsPhp @ocsPhpArgs -S "127.0.0.1:$Port" -t . $ocsRouter
exit $LASTEXITCODE
