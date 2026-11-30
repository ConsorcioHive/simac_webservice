# instalador/instalar.ps1
# Orquestador de instalación del webservice en el servidor local de la clínica.
#
# Uso (como Administrador, recomendado):
#   powershell -ExecutionPolicy Bypass -File .\instalador\instalar.ps1
#   powershell -ExecutionPolicy Bypass -File .\instalador\instalar.ps1 -Config .\instalador\instalacion.json
#
# Qué hace:
#   1) Verifica PHP y MySQL.
#   2) Ejecuta instalador/instalar.php (BD, esquema, migraciones, empresa, admin, carpetas).
#   3) Registra las tareas de Windows (subida cada 5 min y, opcional, lotes cada 2 min).
#   4) Verifica que el webservice responda por HTTP.

param(
    [string]$Config = ""
)

$ErrorActionPreference = 'Stop'
$Base = Split-Path -Parent $PSScriptRoot

function Info($m) { Write-Host "==> $m" -ForegroundColor Cyan }
function Ok($m)   { Write-Host "OK  $m" -ForegroundColor Green }
function Warn($m) { Write-Host "AVISO $m" -ForegroundColor Yellow }
function Fail($m) { Write-Host "ERROR $m" -ForegroundColor Red; exit 1 }

Info "Instalador SIMAC Webservice"
Write-Host "    Carpeta: $Base"

# ── Config ────────────────────────────────────────────────────────────────
if ($Config -eq "") { $Config = Join-Path $PSScriptRoot 'instalacion.json' }
if (!(Test-Path -LiteralPath $Config)) {
    $ejemplo = Join-Path $PSScriptRoot 'config.ejemplo.json'
    if (!(Test-Path -LiteralPath $ejemplo)) { Fail "No existe $ejemplo" }
    Copy-Item -LiteralPath $ejemplo -Destination $Config
    Warn "No existía instalacion.json; se creó desde el ejemplo."
    Warn "Revisá company_code, token, ruta_control_parametros y clave de admin en: $Config"
}
$cfg = Get-Content -LiteralPath $Config -Raw | ConvertFrom-Json

# ── Prerrequisitos ────────────────────────────────────────────────────────
$php = Join-Path $Base '..\..\php\php.exe'
if (!(Test-Path -LiteralPath $php)) {
    $phpCmd = Get-Command php.exe -ErrorAction SilentlyContinue
    if ($phpCmd) { $php = $phpCmd.Source } else { Fail "No se encontró php.exe (XAMPP)." }
}
Ok "PHP: $php"

$port = if ($cfg.db.port) { [int]$cfg.db.port } else { 3306 }
$tcp = Test-NetConnection -ComputerName '127.0.0.1' -Port $port -WarningAction SilentlyContinue
if (-not $tcp.TcpTestSucceeded) {
    Fail "MySQL no responde en 127.0.0.1:$port. Iniciá MySQL en el panel de XAMPP y reintentá."
}
Ok "MySQL escuchando en 127.0.0.1:$port"

# ── Instalación de BD / configuración ─────────────────────────────────────
Info "Ejecutando instalador PHP..."
& $php (Join-Path $PSScriptRoot 'instalar.php') $Config
if ($LASTEXITCODE -ne 0) { Fail "El instalador PHP terminó con error ($LASTEXITCODE)." }
Ok "Base de datos y configuración listas."

# ── Tareas programadas ────────────────────────────────────────────────────
$isAdmin = ([Security.Principal.WindowsPrincipal][Security.Principal.WindowsIdentity]::GetCurrent()
    ).IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)

function Registrar-Tarea($nombre, $vbs, $minutos) {
    if (!(Test-Path -LiteralPath $vbs)) {
        Warn "No existe $vbs; no se registra la tarea $nombre."
        return
    }
    $args = @('/create', '/tn', $nombre, '/tr', "wscript.exe `"$vbs`"", '/sc', 'minute', '/mo', "$minutos",
              '/ru', 'SYSTEM', '/rl', 'HIGHEST', '/f')
    & schtasks.exe @args | Out-Null
    if ($LASTEXITCODE -eq 0) { Ok "Tarea $nombre registrada (cada $minutos min, como SYSTEM)." }
    else { Warn "No se pudo registrar la tarea $nombre (¿ejecutaste como Administrador?)." }
}

if ($isAdmin) {
    if ($cfg.tareas.subir_cp_cada_5_min) {
        Registrar-Tarea 'SIMAC_ProcesarCP' (Join-Path $Base 'sync\procesar_cp_oculto.vbs') 5
    }
    if ($cfg.tareas.traer_lotes_cada_2_min) {
        Registrar-Tarea 'SIMAC_TraerLotes' (Join-Path $Base 'sync\traer_lotes_oculto.vbs') 2
    }
} else {
    Warn "No estás como Administrador: se omitió el registro de tareas de Windows."
    Warn "Volvé a ejecutar este instalador como Administrador para activarlas."
}

# ── Verificación HTTP ─────────────────────────────────────────────────────
$url = if ($cfg.url_local) { $cfg.url_local } else { 'http://localhost/simac_webservice' }
try {
    $r = Invoke-WebRequest -Uri $url -UseBasicParsing -TimeoutSec 10
    if ($r.StatusCode -eq 200) { Ok "Webservice responde: $url (HTTP 200)" }
    else { Warn "Webservice respondió HTTP $($r.StatusCode) en $url" }
} catch {
    Warn "No se pudo verificar $url. Asegurate de que Apache esté iniciado y la carpeta esté en htdocs."
}

Write-Host ""
Info "Instalación finalizada."
Write-Host "    URL:      $url"
Write-Host "    Login:    $($cfg.admin.login)"
Write-Host "    Log sync: $Base\storage\logs\procesar_cp.log"
Write-Host ""
Write-Host "Si la clave quedó en CAMBIAR_ESTA_CLAVE, cambiarla al primer login." -ForegroundColor Yellow
