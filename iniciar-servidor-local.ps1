$ErrorActionPreference = 'Stop'

$projectRoot = $PSScriptRoot
$phpCandidates = @(
    'C:\laragon\bin\php\php-8.3.30-Win32-vs16-x64\php.exe'
)
$phpCommand = Get-Command php -ErrorAction SilentlyContinue
if ($null -ne $phpCommand -and $phpCommand.Source -notin $phpCandidates) {
    $phpCandidates += $phpCommand.Source
}

$phpExecutable = $null
foreach ($candidate in $phpCandidates) {
    if (-not (Test-Path -LiteralPath $candidate -PathType Leaf)) {
        continue
    }

    try {
        & $candidate -r "exit(PHP_VERSION_ID >= 80300 && extension_loaded('pdo_sqlite') && extension_loaded('bcmath') && extension_loaded('mbstring') ? 0 : 1);"
        if ($LASTEXITCODE -eq 0) {
            $phpExecutable = $candidate
            break
        }
    } catch {
        # Smart App Control may block an unsigned candidate; continue to the next one.
    }
}

if ($null -eq $phpExecutable) {
    throw 'No se encontró un PHP 8.3+ ejecutable con pdo_sqlite, bcmath y mbstring. Revise Smart App Control o instale un PHP de confianza.'
}

$network = Get-NetIPConfiguration |
    Where-Object { $_.IPv4DefaultGateway -and $_.IPv4Address } |
    Sort-Object { $_.NetIPv4Interface.InterfaceMetric } |
    Select-Object -First 1
$localIPv4 = $network.IPv4Address.IPAddress
if ([string]::IsNullOrWhiteSpace($localIPv4)) {
    throw 'No se encontró una dirección IPv4 de red. Conecte este equipo a la red e inténtelo otra vez.'
}

$env:APP_ENV = 'development'
$env:APP_PUBLIC_BASE_URL = "http://${localIPv4}:8000"
Set-Location -LiteralPath $projectRoot

Write-Host "Servidor local: http://${localIPv4}:8000/"
Write-Host "PHP: $phpExecutable"
Write-Host 'El QR del PDF usará esta dirección. El teléfono debe estar en la misma red Wi-Fi.'
Write-Host 'Presione Ctrl+C para detener el servidor.'
& $phpExecutable -S '0.0.0.0:8000' -t (Join-Path $projectRoot 'public') (Join-Path $projectRoot 'router.php')
