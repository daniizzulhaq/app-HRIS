param([switch]$CheckOnly, [switch]$NoBrowser)

$ErrorActionPreference = 'Stop'
$ProgressPreference = 'SilentlyContinue'
$projectPath = $PSScriptRoot
$runtimePath = Join-Path $projectPath 'storage/app/private/public-tunnel'
$binaryPath = Join-Path $projectPath '.tools/cloudflared.exe'
$linkPath = Join-Path $projectPath 'LINK-PUBLIK.txt'
$shortcutPath = Join-Path $projectPath 'BUKA-LINK-PUBLIK.url'
$jobHandle = [IntPtr]::Zero
$lockStream = $null
$originalEnvironment = @{}
$exitCode = 0

function Set-ProcessSetting([string]$Name, [string]$Value) {
    if (-not $originalEnvironment.ContainsKey($Name)) {
        $originalEnvironment[$Name] = [Environment]::GetEnvironmentVariable($Name, 'Process')
    }
    [Environment]::SetEnvironmentVariable($Name, $Value, 'Process')
}

function Test-Port([int]$Port) {
    $client = [Net.Sockets.TcpClient]::new()
    try { return $client.ConnectAsync('127.0.0.1', $Port).Wait(400) -and $client.Connected }
    catch { return $false }
    finally { $client.Dispose() }
}

function Read-SharedLog([string]$Path) {
    if (-not (Test-Path -LiteralPath $Path)) { return '' }
    $stream = [IO.File]::Open($Path, 'Open', 'Read', 'ReadWrite')
    $reader = [IO.StreamReader]::new($stream)
    try { return $reader.ReadToEnd() }
    finally { $reader.Dispose() }
}

function Start-OwnedProcess([string]$Executable, [string[]]$Arguments, [string]$LogName, [string]$WorkingDirectory = $projectPath) {
    $child = Start-Process -FilePath $Executable -ArgumentList $Arguments -WorkingDirectory $WorkingDirectory `
        -WindowStyle Hidden -PassThru -RedirectStandardOutput (Join-Path $runtimePath "$LogName.out.log") `
        -RedirectStandardError (Join-Path $runtimePath "$LogName.err.log")
    if (-not [PeopleOsTunnel.Job]::AssignProcessToJobObject($jobHandle, $child.Handle)) {
        $child.Kill()
        throw 'Windows tidak dapat mengawasi proses. Tutup terminal dan klik ulang BUKA-PUBLIK.bat.'
    }
    return $child
}

try {
    Set-Location -LiteralPath $projectPath
    Write-Host ''
    Write-Host '  IBL-HRIS - LINK PUBLIK CLOUDFLARE' -ForegroundColor Magenta
    Write-Host '  Login dan hak akses aplikasi tetap berlaku.'
    Write-Host '  Biarkan terminal ini terbuka selama link digunakan.'
    Write-Host ''

    New-Item -ItemType Directory -Force -Path $runtimePath | Out-Null
    try {
        $lockStream = [IO.File]::Open((Join-Path $runtimePath 'launcher.lock'), 'OpenOrCreate', 'ReadWrite', 'None')
    } catch { throw 'Launcher publik sudah berjalan. Gunakan link dari terminal yang masih terbuka.' }

    $phpCommand = Get-Command php -ErrorAction SilentlyContinue
    $phpPath = if ($phpCommand) { $phpCommand.Source } else { 'C:/xampp/php/php.exe' }
    if (-not (Test-Path -LiteralPath $phpPath)) { throw 'PHP tidak ditemukan. Pastikan XAMPP sudah terpasang.' }
    foreach ($required in @('.env', 'vendor/autoload.php', 'public/build/manifest.json')) {
        if (-not (Test-Path -LiteralPath (Join-Path $projectPath $required))) { throw "File $required belum tersedia. Selesaikan instalasi aplikasi terlebih dahulu." }
    }

    # These settings affect this launcher and its children only. The local .env stays intact.
    Set-ProcessSetting 'APP_ENV' 'production'
    Set-ProcessSetting 'APP_DEBUG' 'false'
    Set-ProcessSetting 'PUBLIC_TUNNEL' 'true'
    Set-ProcessSetting 'APP_CONFIG_CACHE' (Join-Path $runtimePath 'uncached-config.php')
    Set-ProcessSetting 'SESSION_SECURE_COOKIE' 'true'
    Set-ProcessSetting 'SESSION_COOKIE' 'peopleos_public_session'
    Set-ProcessSetting 'SESSION_DOMAIN' 'null'
    Set-ProcessSetting 'ASSET_URL' 'null'
    & $phpPath artisan migrate:status --no-ansi
    if ($LASTEXITCODE -ne 0) { throw 'Database belum terhubung. Nyalakan MySQL XAMPP pada port 3306, lalu coba lagi.' }

    if (-not (Test-Path -LiteralPath $binaryPath)) {
        $installed = Get-Command cloudflared.exe -ErrorAction SilentlyContinue
        if ($installed) { $binaryPath = $installed.Source }
        else {
            Write-Host '  Mengunduh cloudflared resmi. Ini hanya diperlukan sekali...' -ForegroundColor Cyan
            New-Item -ItemType Directory -Force -Path (Split-Path -Parent $binaryPath) | Out-Null
            [Net.ServicePointManager]::SecurityProtocol = [Net.SecurityProtocolType]::Tls12
            $architecture = if ([Environment]::Is64BitOperatingSystem) { 'amd64' } else { '386' }
            $downloadPath = Join-Path $projectPath '.tools/cloudflared.download'
            $ProgressPreference = 'SilentlyContinue'
            try {
                Invoke-WebRequest -Uri "https://github.com/cloudflare/cloudflared/releases/latest/download/cloudflared-windows-$architecture.exe" `
                    -OutFile $downloadPath -UseBasicParsing -TimeoutSec 180
                Move-Item -LiteralPath $downloadPath -Destination $binaryPath -Force
            } catch { throw 'Unduhan gagal. Unduh cloudflared Windows dari situs resmi Cloudflare dan simpan sebagai .tools/cloudflared.exe.' }
        }
    }
    & $binaryPath --version
    if ($LASTEXITCODE -ne 0) { throw 'cloudflared.exe tidak dapat dijalankan.' }

    # Windows closes every child in this Job Object when the terminal closes, even via X.
    if (-not ('PeopleOsTunnel.Job' -as [type])) {
        Add-Type -TypeDefinition @'
using System;
using System.Runtime.InteropServices;
namespace PeopleOsTunnel {
 public static class Job {
  [StructLayout(LayoutKind.Sequential)] public struct Basic {
   public long ProcessTime, JobTime; public uint Flags;
   public UIntPtr MinimumWorkingSet, MaximumWorkingSet;
   public uint ActiveProcessLimit; public UIntPtr Affinity;
   public uint PriorityClass, SchedulingClass;
  }
  [StructLayout(LayoutKind.Sequential)] public struct Io {
   public ulong ReadOps, WriteOps, OtherOps, ReadBytes, WriteBytes, OtherBytes;
  }
  [StructLayout(LayoutKind.Sequential)] public struct Extended {
   public Basic Limits; public Io IoInfo;
   public UIntPtr ProcessMemory, JobMemory, PeakProcessMemory, PeakJobMemory;
  }
  [DllImport("kernel32.dll", CharSet=CharSet.Unicode)] public static extern IntPtr CreateJobObject(IntPtr attributes, string name);
  [DllImport("kernel32.dll")] public static extern bool SetInformationJobObject(IntPtr job, int info, ref Extended limits, uint length);
  [DllImport("kernel32.dll")] public static extern bool AssignProcessToJobObject(IntPtr job, IntPtr process);
  [DllImport("kernel32.dll")] public static extern bool CloseHandle(IntPtr handle);
  public static IntPtr Create() {
   var handle=CreateJobObject(IntPtr.Zero,null); var limits=new Extended(); limits.Limits.Flags=0x2000;
   if(handle==IntPtr.Zero) throw new Exception("Tidak dapat membuat pengawas proses Windows.");
   if(!SetInformationJobObject(handle,9,ref limits,(uint)Marshal.SizeOf(limits))) {
    CloseHandle(handle); throw new Exception("Tidak dapat mengatur pengawas proses Windows.");
   }
   return handle;
  }
 }
}
'@
    }
    $jobHandle = [PeopleOsTunnel.Job]::Create()
    $originPort = 8012
    while ($originPort -le 8022 -and (Test-Port $originPort)) { $originPort++ }
    if ($originPort -gt 8022) { throw 'Port server publik 8012-8022 sedang digunakan. Tutup launcher lama terlebih dahulu.' }
    $originUrl = "http://127.0.0.1:$originPort"
    Set-ProcessSetting 'APP_URL' $originUrl
    $router = Join-Path $projectPath 'vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php'
    $server = Start-OwnedProcess $phpPath @('-d', 'display_errors=0', '-d', 'log_errors=1', '-S', "127.0.0.1:$originPort", '-t', "`"$(Join-Path $projectPath 'public')`"", "`"$router`"") 'php' (Join-Path $projectPath 'public')
    $ready = $false
    for ($attempt = 0; $attempt -lt 30; $attempt++) {
        if ($server.HasExited) { throw 'Server aplikasi berhenti. Periksa storage/app/private/public-tunnel/php.err.log.' }
        try {
            $page = Invoke-WebRequest -Uri "$originUrl/login" -UseBasicParsing -TimeoutSec 3
            if ($page.StatusCode -eq 200 -and $page.Content -match 'IBL-HRIS') { $ready = $true; break }
            Start-Sleep -Milliseconds 300
        } catch { Start-Sleep -Milliseconds 300 }
    }
    if (-not $ready) { throw 'Aplikasi belum siap. Periksa koneksi database dan log aplikasi.' }
    Write-Host "  Aplikasi siap di $originUrl" -ForegroundColor Green
    if ($CheckOnly) {
        $proxyPage = Invoke-WebRequest -Uri "$originUrl/login" -UseBasicParsing -TimeoutSec 5 -Headers @{
            'Host' = 'peopleos-check.trycloudflare.com'
            'X-Forwarded-Proto' = 'https'
            'X-Forwarded-Port' = '443'
        }
        if ($proxyPage.Content -notmatch 'https://peopleos-check\.trycloudflare\.com/build/') {
            throw 'Alamat aset HTTPS melalui proxy belum benar.'
        }
        if ($proxyPage.Headers['Set-Cookie'] -notmatch '(?i);\s*secure') {
            throw 'Cookie sesi publik belum memakai Secure.'
        }
        Write-Host '  Pemeriksaan aplikasi, aset HTTPS, dan cookie Secure berhasil.' -ForegroundColor Green
        Write-Host '  Tunnel publik belum dibuka.'
    } else {
        [IO.File]::WriteAllText($linkPath, 'Link publik sedang dibuat. Lihat terminal IBL-HRIS.')
        if (Test-Path -LiteralPath $shortcutPath) { Remove-Item -LiteralPath $shortcutPath }
        $quickConfig = Join-Path $runtimePath 'quick-tunnel.yml'
        [IO.File]::WriteAllText($quickConfig, '{}')
        $tunnel = Start-OwnedProcess $binaryPath @('tunnel', '--config', "`"$quickConfig`"", '--no-autoupdate', '--protocol', 'http2', '--url', $originUrl) 'tunnel'
        Write-Host '  Menghubungkan Cloudflare, tunggu sebentar...' -ForegroundColor Cyan
        $deadline = [DateTime]::UtcNow.AddSeconds(120)
        $publicUrl = $null
        $logPath = Join-Path $runtimePath 'tunnel.err.log'
        $connected = $false
        do {
            if ($tunnel.HasExited) {
                $failure = Read-SharedLog $logPath
                if ($failure -match 'forbidden by its access permissions|network is unreachable|No such host') {
                    throw 'Akses jaringan ke Cloudflare diblokir atau DNS tidak terhubung. Jalankan launcher langsung dari Windows Anda dan pastikan cloudflared diizinkan terhubung ke internet.'
                }
                throw 'Cloudflare berhenti. Periksa koneksi internet dan log tunnel.err.log di folder runtime.'
            }
            $log = Read-SharedLog $logPath
            if ($log -match 'https://[a-z0-9-]+\.trycloudflare\.com') { $publicUrl = $Matches[0] }
            $connected = $log -match 'Registered tunnel connection'
            if ($publicUrl -and $connected) { break }
            if ($log -match 'failed to request quick Tunnel|Error unmarshalling quick Tunnel|failed to create.*tunnel') {
                throw 'Cloudflare belum dapat membuat link. Periksa internet, lalu klik ulang launcher.'
            }
            Start-Sleep -Milliseconds 400
        } while ([DateTime]::UtcNow -lt $deadline)
        if (-not $publicUrl -or -not $connected) { throw 'Koneksi Cloudflare melewati batas waktu. Periksa internet dan pastikan cloudflared diizinkan firewall.' }

        [IO.File]::WriteAllText($linkPath, "$publicUrl`r`n`r`nLogin: $publicUrl/login`r`nLink aktif selama terminal IBL-HRIS ini terbuka.")
        [IO.File]::WriteAllText($shortcutPath, "[InternetShortcut]`r`nURL=$publicUrl/login`r`n")
        Write-Host ''
        Write-Host '  ================================================' -ForegroundColor Magenta
        Write-Host '  WEBSITE SUDAH PUBLIK' -ForegroundColor Green
        Write-Host "  $publicUrl/login" -ForegroundColor Cyan
        Write-Host '  ================================================' -ForegroundColor Magenta
        Write-Host '  Link tersimpan di LINK-PUBLIK.txt.'
        Write-Host '  Klik BUKA-LINK-PUBLIK.url untuk membuka lagi.'
        Write-Host '  Link berubah setiap kali launcher dijalankan ulang.'
        Write-Host '  Tekan Q, Ctrl+C, atau tutup terminal untuk menonaktifkan link.'
        Write-Host ''
        if (-not $NoBrowser) { Start-Process "$publicUrl/login" | Out-Null }
        while (-not $tunnel.HasExited -and -not $server.HasExited) {
            if (-not [Console]::IsInputRedirected -and [Console]::KeyAvailable) {
                if ([Console]::ReadKey($true).Key -eq [ConsoleKey]::Q) { break }
            }
            Start-Sleep -Milliseconds 300
        }
        if ($server.HasExited) { throw 'Server aplikasi berhenti. Link publik sudah dinonaktifkan.' }
        if ($tunnel.HasExited -and $tunnel.ExitCode -ne 0) { throw 'Koneksi tunnel terputus. Klik ulang BUKA-PUBLIK.bat untuk membuat link baru.' }
    }
} catch {
    $exitCode = 1
    Write-Host ''
    Write-Host "  $($_.Exception.Message)" -ForegroundColor Red
} finally {
    if ($jobHandle -ne [IntPtr]::Zero) {
        [PeopleOsTunnel.Job]::CloseHandle($jobHandle) | Out-Null
    }
    if (-not $CheckOnly -and $lockStream) {
        [IO.File]::WriteAllText($linkPath, 'Link publik sudah tidak aktif. Klik BUKA-PUBLIK.bat untuk membuat link baru.')
        if (Test-Path -LiteralPath $shortcutPath) { Remove-Item -LiteralPath $shortcutPath }
    }
    foreach ($setting in $originalEnvironment.Keys) {
        [Environment]::SetEnvironmentVariable($setting, $originalEnvironment[$setting], 'Process')
    }
    if ($lockStream) { $lockStream.Dispose() }
}
exit $exitCode
