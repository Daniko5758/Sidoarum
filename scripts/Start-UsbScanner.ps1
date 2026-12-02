# Jalur USB untuk kamera HP (adb reverse): HP membuka http://127.0.0.1:8000 yang diteruskan lewat kabel ke laptop.
# Tanpa Wi-Fi, tanpa HTTPS dan tanpa sertifikat (127.0.0.1 dianggap aman oleh browser HP, jadi kamera bisa dipakai).
# Syarat: kabel USB data, "Opsi pengembang > Debugging USB" aktif di HP, dan adb (Android platform-tools) di laptop.
# adb dicari di PATH, lalu di -AdbPath, lalu di scripts\platform-tools dan D:\platform-tools.
param(
    [string]$AdbPath = '',
    [int]$Port = 8000,
    [switch]$SkipBuild
)
$ErrorActionPreference = 'Stop'
$projectRoot = (Resolve-Path (Join-Path $PSScriptRoot '..')).Path

$candidates = @($AdbPath, (Join-Path $PSScriptRoot 'platform-tools\adb.exe'), 'D:\platform-tools\adb.exe') | Where-Object { $_ }
$adb = (Get-Command adb -ErrorAction SilentlyContinue).Source
if (-not $adb) { $adb = $candidates | Where-Object { Test-Path $_ } | Select-Object -First 1 }
if (-not $adb) {
    throw 'adb tidak ditemukan. Unduh "SDK Platform-Tools" untuk Windows dari developer.android.com, ekstrak (mis. ke D:\platform-tools), lalu jalankan ulang dengan -AdbPath D:\platform-tools\adb.exe.'
}

& $adb start-server | Out-Null
$devices = @(& $adb devices | Select-Object -Skip 1 | Where-Object { $_ -match '\S' })
$ready = @($devices | Where-Object { $_ -match '\sdevice$' })
if ($ready.Count -eq 0) {
    if ($devices | Where-Object { $_ -match 'unauthorized' }) {
        throw 'HP belum mengizinkan laptop ini. Lihat layar HP, lalu ketuk "Izinkan debugging USB".'
    }
    throw 'HP tidak terdeteksi. Sambungkan kabel USB data, aktifkan Debugging USB, dan pilih mode "Transfer file" bila diminta.'
}
if ($ready.Count -gt 1) { throw 'Lebih dari satu perangkat terhubung. Cabut yang lain, lalu jalankan ulang.' }

& $adb reverse "tcp:$Port" "tcp:$Port"
if ($LASTEXITCODE -ne 0) { throw 'adb reverse gagal.' }

Push-Location $projectRoot
$phpServer = $null
try {
    if (-not $SkipBuild) {
        if (Test-Path 'public\hot') { Remove-Item -LiteralPath 'public\hot' -Force }
        & npm.cmd run build -- --configLoader native
        if ($LASTEXITCODE -ne 0) { throw 'Build aset gagal.' }
    }
    $listening = Get-NetTCPConnection -LocalPort $Port -State Listen -ErrorAction SilentlyContinue
    if (-not $listening) {
        $phpCommand = (Get-Command php -ErrorAction Stop).Source
        $phpServer = Start-Process -FilePath $phpCommand -ArgumentList @('artisan', 'serve', '--host=127.0.0.1', "--port=$Port") -WorkingDirectory $projectRoot -WindowStyle Hidden -PassThru
        Start-Sleep -Seconds 2
        if ($phpServer.HasExited) { throw "Laravel gagal dijalankan pada port $Port." }
    }
    Write-Host ''
    Write-Host "Jalur USB siap. Port $Port di HP diteruskan ke laptop."
    Write-Host "1. Laptop: buka http://127.0.0.1:$Port, login, lalu Point of Sale > Scan barcode atau Scan Visual."
    Write-Host "2. HP: buka tautan yang tampil di laptop (alamatnya http://127.0.0.1:$Port/...), login dengan akun yang sama."
    Write-Host 'Tekan Ctrl+C untuk berhenti. Pastikan MySQL (XAMPP) sudah menyala.'
    Write-Host ''
    while ($true) { Start-Sleep -Seconds 5 }
} finally {
    & $adb reverse --remove "tcp:$Port" 2>$null | Out-Null
    if ($phpServer -and -not $phpServer.HasExited) { Stop-Process -Id $phpServer.Id -Force }
    Pop-Location
}
