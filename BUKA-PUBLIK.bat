@echo off
setlocal
title IBL-HRIS - Link Publik Cloudflare
cd /d "%~dp0"
powershell.exe -NoLogo -NoProfile -ExecutionPolicy Bypass -File "%~dp0start-public.ps1"
if errorlevel 1 (
    echo.
    echo Link publik belum aktif. Baca pesan di atas, lalu coba lagi.
    pause
)
endlocal
