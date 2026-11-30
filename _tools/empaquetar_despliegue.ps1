# _tools/empaquetar_despliegue.ps1
# Genera un ZIP listo para llevar al servidor local de la clínica.
#
# Uso:
#   powershell -ExecutionPolicy Bypass -File .\_tools\empaquetar_despliegue.ps1
#   powershell -ExecutionPolicy Bypass -File .\_tools\empaquetar_despliegue.ps1 -SinVendor
#
# Resultado: dist\simac_webservice_<fecha_hora>.zip

param(
    [string]$OutDir = "",
    [switch]$SinVendor
)

$ErrorActionPreference = 'Stop'
$Base = (Resolve-Path (Join-Path $PSScriptRoot '..')).Path
if ($OutDir -eq "") { $OutDir = Join-Path $Base 'dist' }
if (!(Test-Path -LiteralPath $OutDir)) { New-Item -ItemType Directory -Path $OutDir -Force | Out-Null }

$stamp = Get-Date -Format 'yyyyMMdd_HHmm'
$stage = Join-Path $env:TEMP "simacws_pkg_$stamp"
$dest  = Join-Path $stage 'simac_webservice'

if (Test-Path -LiteralPath $stage) { Remove-Item -LiteralPath $stage -Recurse -Force }
New-Item -ItemType Directory -Path $dest -Force | Out-Null

# Directorios que NO van al paquete
$excludeDirs = @(
    (Join-Path $Base '.git'),
    (Join-Path $Base 'dist'),
    (Join-Path $Base 'docs'),
    (Join-Path $Base 'documentacion'),
    (Join-Path $Base '_tools'),
    (Join-Path $Base 'storage'),
    (Join-Path $Base 'public\uploads')
)
if ($SinVendor) { $excludeDirs += (Join-Path $Base 'vendor') }

# Archivos que NO van al paquete
$excludeFiles = @(
    '*.log',
    'instalacion.json',
    'stub_last_upload.json',
    'stub_last_download.json',
    'stub_last_multipart.json'
)

Write-Host "==> Copiando archivos a $dest" -ForegroundColor Cyan
$robocopyArgs = @($Base, $dest, '/E', '/NFL', '/NDL', '/NJH', '/NJS', '/NP')
$robocopyArgs += '/XD'
$robocopyArgs += $excludeDirs
$robocopyArgs += '/XF'
$robocopyArgs += $excludeFiles
& robocopy.exe @robocopyArgs | Out-Null
$rc = $LASTEXITCODE
if ($rc -ge 8) { throw "robocopy falló (código $rc)" }

# Asegurar que exista la carpeta del instalador y limpiar credenciales
$instJson = Join-Path $dest 'instalador\instalacion.json'
if (Test-Path -LiteralPath $instJson) { Remove-Item -LiteralPath $instJson -Force }

# Crear carpetas base vacías (el instalador también las crea)
foreach ($d in @('storage\inbox','storage\outbox','storage\logs','storage\maintenance','storage\sync','public\uploads')) {
    New-Item -ItemType Directory -Path (Join-Path $dest $d) -Force | Out-Null
}

$zip = Join-Path $OutDir "simac_webservice_$stamp.zip"
if (Test-Path -LiteralPath $zip) { Remove-Item -LiteralPath $zip -Force }

Write-Host "==> Comprimiendo $zip" -ForegroundColor Cyan
Compress-Archive -Path $dest -DestinationPath $zip -CompressionLevel Optimal -Force

$sizeMb = [math]::Round((Get-Item -LiteralPath $zip).Length / 1MB, 1)
Remove-Item -LiteralPath $stage -Recurse -Force

Write-Host ""
Write-Host "Paquete generado: $zip ($sizeMb MB)" -ForegroundColor Green
if ($SinVendor) {
    Write-Host "Incluye SIN vendor/: en el servidor ejecutar 'composer install'." -ForegroundColor Yellow
}
Write-Host "En el servidor: extraer en C:\xampp\htdocs\simac_webservice y seguir instalador\LEEME.txt." -ForegroundColor Green
