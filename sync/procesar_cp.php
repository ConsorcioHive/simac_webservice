<?php
// sync/procesar_cp.php — CLI: proceso programado cada 5 minutos.
//
// 1) Detecta si los JSON de control de parámetros cambiaron (hash por paquete).
// 2) Si cambiaron, los sube a SIMAC cloud (subirArchivos(true)).
// 3) Lee la respuesta que dejó la nube tras procesar.
//
// Uso (Task Scheduler):
//   php C:\xampp\htdocs\simac_webservice\sync\procesar_cp.php
// o el wrapper oculto:
//   wscript C:\xampp\htdocs\simac_webservice\sync\procesar_cp_oculto.vbs
//
// Incluye lock para que dos ejecuciones no se solapen si una subida tarda
// más de 5 minutos (el Task Scheduler puede disparar otra mientras corre).

require __DIR__ . '/../config/config.php';

use App\Controllers\SyncController;

if (PHP_SAPI !== 'cli') {
    exit('Solo por consola (cron).');
}

$lockFile = BASE_PATH . '/storage/maintenance/procesar_cp.lock';
if (!is_dir(dirname($lockFile))) {
    @mkdir(dirname($lockFile), 0775, true);
}
$lock = @fopen($lockFile, 'c');
if ($lock === false) {
    fwrite(STDERR, "No se pudo abrir el lock: $lockFile\n");
    exit(1);
}
if (!flock($lock, LOCK_EX | LOCK_NB)) {
    echo "[" . date('Y-m-d H:i:s') . "] Ya hay una ejecución en curso. Se omite este tick.\n";
    fclose($lock);
    exit(0);
}

$inicio = date('Y-m-d H:i:s');
echo "[$inicio] Inicio proceso control de parámetros.\n";

try {
    $ctrl = new SyncController();

    // Subida solo si cambió (hash de los JSON presentes en la carpeta).
    $res = $ctrl->subirArchivos(true);
    if (empty($res['ok'])) {
        echo "[$inicio] ERROR subida: " . ($res['message'] ?? json_encode($res)) . "\n";
    } elseif (!empty($res['sin_cambios'])) {
        echo "[$inicio] Sin cambios: no se subió nada.\n";
    } else {
        echo "[$inicio] Subida OK: " . ($res['message'] ?? 'OK') . "\n";
    }

    // Respuesta de la nube (si la hay). No es bloqueante: si falla, se reintenta
    // en el próximo tick.
    $resp = $ctrl->leerRespuesta();
    if (!empty($resp['ok'])) {
        $d = $resp['data'] ?? [];
        echo "[$inicio] Respuesta nube: " . ($d['estado'] ?? '?') . ' — ' . ($d['mensaje'] ?? '') . "\n";
    } else {
        echo "[$inicio] Respuesta nube: " . ($resp['message'] ?? 'sin respuesta') . "\n";
    }
} catch (\Throwable $e) {
    echo "[$inicio] EXCEPCIÓN: " . $e->getMessage() . "\n";
} finally {
    echo "[" . date('Y-m-d H:i:s') . "] Fin.\n\n";
    flock($lock, LOCK_UN);
    fclose($lock);
}
