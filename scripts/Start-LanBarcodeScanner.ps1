$ErrorActionPreference = 'Stop'
$projectRoot = (Resolve-Path (Join-Path $PSScriptRoot '..')).Path
$mkcertCommand = Get-Command mkcert -ErrorAction SilentlyContinue
if (-not $mkcertCommand) {
    throw 'mkcert belum terpasang. Instal mkcert, lalu jalankan ulang scripts\Start-LanBarcodeScanner.ps1.'
}

$defaultRoute = Get-NetRoute -DestinationPrefix '0.0.0.0/0' -ErrorAction SilentlyContinue |
    Sort-Object RouteMetric |
    Select-Object -First 1
$lanAddress = if ($defaultRoute) {
    Get-NetIPAddress -InterfaceIndex $defaultRoute.InterfaceIndex -AddressFamily IPv4 -ErrorAction SilentlyContinue |
        Where-Object { $_.IPAddress -notlike '127.*' -and $_.IPAddress -notlike '169.254.*' } |
        Select-Object -First 1 -ExpandProperty IPAddress
}
if (-not $lanAddress) {
    throw 'Alamat IPv4 jaringan aktif tidak ditemukan. Sambungkan laptop ke Wi-Fi/LAN lalu coba lagi.'
}

$certificateDirectory = Join-Path $projectRoot 'storage\app\lan-scanner'
New-Item -ItemType Directory -Path $certificateDirectory -Force | Out-Null
$certificatePath = Join-Path $certificateDirectory 'lan-cert.pem'
$keyPath = Join-Path $certificateDirectory 'lan-key.pem'

Push-Location $projectRoot
$phpServer = $null
try {
    & $mkcertCommand.Source -install
    if ($LASTEXITCODE -ne 0) { throw 'mkcert gagal memasang CA development pada laptop.' }
    & $mkcertCommand.Source -cert-file $certificatePath -key-file $keyPath $lanAddress localhost 127.0.0.1
    if ($LASTEXITCODE -ne 0) { throw 'mkcert gagal membuat sertifikat HTTPS LAN.' }

    if (Test-Path 'public\hot') {
        Remove-Item -LiteralPath 'public\hot' -Force
    }
    & npm.cmd run build -- --configLoader native
    if ($LASTEXITCODE -ne 0) { throw 'Build aset gagal. Perbaiki error build lalu jalankan ulang script.' }

    $phpCommand = (Get-Command php -ErrorAction Stop).Source
    $phpServer = Start-Process -FilePath $phpCommand -ArgumentList @('artisan', 'serve', '--host=127.0.0.1', '--port=8000') -WorkingDirectory $projectRoot -WindowStyle Hidden -PassThru
    Start-Sleep -Seconds 2
    if ($phpServer.HasExited) { throw 'Laravel gagal dijalankan pada port 8000.' }

    $caDirectory = & $mkcertCommand.Source -CAROOT
    Write-Host "POS siap untuk HP: https://${lanAddress}:8443"
    Write-Host "Akun HP harus sama dengan akun POS laptop dan keduanya harus memakai Wi-Fi yang sama."
    Write-Host "Untuk mempercayai HTTPS di HP, pindahkan rootCA.pem dari folder berikut ke HP: $caDirectory"
    Write-Host 'Pasang rootCA.pem sebagai sertifikat CA pada HP. Jangan pindahkan rootCA-key.pem.'
    Write-Host 'Jika Windows Firewall meminta izin jaringan privat, izinkan Node.js untuk jaringan privat.'
    & node scripts/lan-https-proxy.mjs $certificatePath $keyPath '0.0.0.0' '8443'
} finally {
    if ($phpServer -and -not $phpServer.HasExited) {
        Stop-Process -Id $phpServer.Id -Force
    }
    Pop-Location
}
