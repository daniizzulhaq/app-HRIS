$ErrorActionPreference = 'Stop'
$projectPath = $PSScriptRoot
Set-Location -LiteralPath $projectPath

if (-not (Test-Path -LiteralPath (Join-Path $projectPath 'vendor/autoload.php'))) {
    throw 'Dependensi belum tersedia. Jalankan composer install --no-dev terlebih dahulu.'
}
if (-not (Test-Path -LiteralPath (Join-Path $projectPath 'public/build/manifest.json'))) {
    throw 'Aset belum dibangun. Jalankan npm ci dan npm run build terlebih dahulu.'
}

function Test-LocalPort([int]$Port) {
    $client = [System.Net.Sockets.TcpClient]::new()
    try { return $client.ConnectAsync('127.0.0.1', $Port).Wait(800) -and $client.Connected }
    catch { return $false }
    finally { $client.Dispose() }
}

$phpPath = (Get-Command php -ErrorAction Stop).Source
$mysqlDirectory = 'C:\xampp\mysql\bin'
if (-not (Test-LocalPort 3306)) {
    throw 'MySQL port 3306 belum aktif. Nyalakan MySQL di XAMPP Control Panel, lalu jalankan ulang script ini.'
}

& (Join-Path $mysqlDirectory 'mysql.exe') --host=127.0.0.1 --port=3306 --user=root '--execute=CREATE DATABASE IF NOT EXISTS hrdd CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;'
if ($LASTEXITCODE -ne 0) { throw 'Koneksi database root tanpa password gagal.' }
& $phpPath artisan migrate --seed --force
if ($LASTEXITCODE -ne 0) { throw 'Migrasi / seeder gagal.' }
& $phpPath artisan hris:remind

if (-not (Test-LocalPort 8000)) {
    $serverArgs = @('-S', '127.0.0.1:8000', '-t', "`"$(Join-Path $projectPath 'public')`"", "`"$(Join-Path $projectPath 'vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php')`"")
    Start-Process -FilePath $phpPath -ArgumentList $serverArgs -WorkingDirectory (Join-Path $projectPath 'public') -WindowStyle Hidden -RedirectStandardOutput (Join-Path $projectPath 'storage/logs/server-output.log') -RedirectStandardError (Join-Path $projectPath 'storage/logs/server-error.log') | Out-Null
}
for ($attempt = 0; $attempt -lt 20; $attempt++) {
    if (Test-LocalPort 8000) { break }
    Start-Sleep -Milliseconds 300
}
$loginPage = Invoke-WebRequest -Uri 'http://127.0.0.1:8000/login' -UseBasicParsing -TimeoutSec 15
if ($loginPage.Content -notmatch 'IBL-HRIS') { throw 'Port 8000 sedang digunakan aplikasi lain.' }
Write-Host 'IBL-HRIS: http://127.0.0.1:8000' -ForegroundColor Green
Write-Host 'Login: hrd.payroll@peopleos.test | Password: PeopleOS!2026'
