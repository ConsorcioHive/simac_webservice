<?php
// app/Controllers/SyncController.php
namespace App\Controllers;

use App\Models\Empresa;
use App\Models\Usuario;
use App\Models\SyncLog;
use App\Services\SimacCloudClient;
use App\Services\FileDropService;
use App\Helpers\Session;
use App\Core\Database;

class SyncController
{
    private $empresa;
    private $usuario;
    private $syncLog;
    private $client;
    private $drop;
    private $pdo;

    public function __construct()
    {
        $this->pdo = Database::getConnection();
        $this->empresa = new Empresa();
        $this->usuario = new Usuario();
        $this->syncLog = new SyncLog();
        $this->drop    = new FileDropService();

        // Cliente de nube usando los parámetros configurados por clínica
        // (pestaña Administración). Si están vacíos, usa los valores globales.
        $e = $this->empresa->obtenerActiva();
        $this->client = new SimacCloudClient(
            $e['simac_cloud_url'] ?? null,
            $e['simac_api_token'] ?? null
        );
    }

    // Sube un paquete JSON de la clínica a SIMAC cloud.
    public function subir()
    {
        $empresa = $this->empresa->obtenerActiva();
        $usuarios = $this->usuario->listarPorEmpresa($empresa['id'] ?? 0);

        $payload = [
            'codigo_clinica' => $empresa['company_code'] ?? null,
            'empresa'        => $empresa,
            'usuarios'       => $usuarios,
            'generado_en'    => date('c'),
        ];

        $res = $this->client->post('/api/sync/upload', $payload);

        $this->syncLog->registrar(
            'paquete_clinica',
            'subida',
            $res['ok'] ? 'ok' : 'error',
            count($usuarios),
            $res['message'] ?? json_encode($res)
        );

        return $res;
    }

    // Sube los archivos de control de parámetros (prespuestos, servicios,
    // clientes, convenios y/o medicos) de la clínica a SIMAC cloud junto con su
    // manifiesto. La subida es independiente por tipo: solo se envían los
    // archivos que existen en la carpeta (p. ej. solo clientes.json). Si
    // $soloSiCambio=true, solo envía si el hash de los archivos difiere del
    // último hash subido con éxito (detecta archivos nuevos del sistema externo).
    public function subirArchivos($soloSiCambio = false)
    {
        $empresa = $this->empresa->obtenerActiva();
        $empresaId = (int)($empresa['id'] ?? 0);
        $companyCode = trim((string)($empresa['company_code'] ?? ''));

        // Carpeta local donde la clínica deposita los JSON (configurable por
        // clínica en Administración; por defecto igual estructura que la nube)
        $carpeta = $this->carpetaControlParametros($empresa);

        // Tipos disponibles: se envían solo los que existan en la carpeta.
        // 'migracion' es distinto: un ZIP con los JSON de migración SISMED
        // (formato metadata/columns/records, no control_parametros).
        $candidatos = [
            'prespuestos' => 'prespuestos.json',
            'servicios'   => 'servicios.json',
            'clientes'    => 'clientes.json',
            'convenios'   => 'convenios.json',
            'medicos'     => 'medicos.json',
            'productos'   => 'productos.json',
            'existencias' => 'existencias.json',
            'almacenes'   => 'almacenes.json',
            'estado'      => 'estado.json',
            // RESUMENVTA.json: resumen de ventas del dashboard, sustituye a
            // estado.json (formato nuevo con Cliente/Grupo1..4/Porcentaje/Mes).
            'resumenvta'  => 'resumenvta.json',
            'migracion'   => 'migracion.zip',
        ];

        // El ZIP de migración solo se ofrece a clínicas con el módulo SISMED.
        // Si el flag está apagado se omite aunque el archivo esté en la carpeta
        // (quedaría de una corrida anterior): la nube lo rechazaría igual.
        if (!$this->usaSismed($empresa)) {
            unset($candidatos['migracion']);
        }

        $presentes = [];
        foreach ($candidatos as $campo => $archivo) {
            if (is_file($carpeta . $archivo)) {
                $presentes[$campo] = $carpeta . $archivo;
            }
        }

        if (empty($presentes)) {
            return ['ok' => false, 'message' => 'No hay archivos de control de parámetros en ' . $carpeta];
        }

        // Hash combinado de los archivos actuales (por archivo, sin cargarlos
        // todos en RAM: migracion.zip pesa ~53 MB).
        $hashCtx = hash_init('sha256');
        foreach ($presentes as $ruta) {
            hash_update_file($hashCtx, $ruta);
        }
        $hashActual = hash_final($hashCtx);

        if ($soloSiCambio) {
            $ultimoHash = $this->ultimoHashSubido();
            if ($ultimoHash !== null && $ultimoHash === $hashActual) {
                return ['ok' => true, 'message' => 'Sin cambios: los archivos ya fueron subidos.', 'sin_cambios' => true];
            }
        }

        $archivos = [];
        $multipart = [];
        foreach ($presentes as $campo => $ruta) {
            $multipart[$campo] = $ruta;
            $archivos[] = $candidatos[$campo];
        }

        $manifiesto = [
            'token'         => $this->client->token(),
            'codigo_clinica'=> $companyCode,
            'empresa'       => $empresa['nombre'] ?? null,
            'fecha_envio'   => date('c'),
            'enviado_por'   => 'simac_webservice',
            'estado'        => 'pendiente',
            'archivos'      => $archivos,
        ];
        if (isset($multipart['migracion'])) {
            $manifiesto['tipo'] = 'migracion';
        }

        $res = $this->client->postMultipart('/index.php?page=control_parametros_sync_recibir', $multipart, $manifiesto);

        $this->syncLog->registrar(
            'control_parametros',
            'subida',
            $res['ok'] ? 'ok' : 'error',
            count($archivos),
            $res['message'] ?? json_encode($res)
        );

        // Si subió bien, recordar el hash para no reenviar lo mismo
        if (!empty($res['ok'])) {
            $this->syncLog->registrar('control_parametros_hash', 'subida', 'ok', 0, $hashActual);
        }

        return $res;
    }

    // Coloca manualmente los JSON de control de parámetros en la carpeta local
    // de la clínica (validando nombre y que sean JSON válidos) y luego dispara
    // la subida a la nube. Todos los tipos son opcionales e independientes: se
    // coloca y sube solo lo que se seleccione (p. ej. solo clientes.json).
    // Útil para pruebas: el sistema externo reemplazará esta colocación manual
    // depositando los archivos en la misma carpeta.
    public function colocarJson(): array
    {
        $empresa = $this->empresa->obtenerActiva();
        $carpeta = $this->carpetaControlParametros($empresa);
        if (!is_dir($carpeta)) {
            @mkdir($carpeta, 0755, true);
        }

        $destinos = [
            'prespuestos_json' => 'prespuestos.json',
            'servicios_json'   => 'servicios.json',
            'clientes_json'    => 'clientes.json',
            'convenios_json'   => 'convenios.json',
            'medicos_json'     => 'medicos.json',
            'productos_json'   => 'productos.json',
            'existencias_json' => 'existencias.json',
            'almacenes_json'   => 'almacenes.json',
            'estado_json'      => 'estado.json',
            'resumenvta_json'  => 'resumenvta.json',
        ];

        $colocados = 0;
        $fallos = [];
        foreach ($destinos as $campo => $nombreFinal) {
            if (empty($_FILES[$campo]['name']) || ($_FILES[$campo]['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
                continue; // opcional: cada tipo se coloca de forma independiente
            }
            $contenido = (string)@file_get_contents($_FILES[$campo]['tmp_name']);
            if (!is_array(json_decode($contenido, true))) {
                $fallos[] = "$nombreFinal no es un JSON válido.";
                continue;
            }
            file_put_contents($carpeta . $nombreFinal, $contenido);
            $colocados++;
        }

        // ZIP de migración SISMED (campo aparte: no es JSON de parámetros).
        // Al colocar uno nuevo se borra el anterior (un solo migracion.zip
        // vigente en la carpeta de la clínica).
        if (!empty($_FILES['migracion_zip']['name']) && ($_FILES['migracion_zip']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK) {
            if (!$this->usaSismed($empresa)) {
                return ['ok' => false, 'message' => 'Esta clínica no tiene el módulo SISMED habilitado (empresas.modulo_control_parametros). Contacta al administrador de la plataforma.'];
            }
            $contenido = (string)@file_get_contents($_FILES['migracion_zip']['tmp_name']);
            if (strncmp($contenido, 'PK', 2) !== 0) {
                $fallos[] = 'migracion.zip no es un ZIP válido.';
            } else {
                $viejoZip = $carpeta . 'migracion.zip';
                if (is_file($viejoZip)) {
                    @unlink($viejoZip);
                }
                file_put_contents($carpeta . 'migracion.zip', $contenido);
                $colocados++;
            }
        }

        if ($colocados === 0) {
            return ['ok' => false, 'message' => 'Selecciona al menos un archivo JSON (o migracion.zip) para colocar.'];
        }
        if (!empty($fallos)) {
            return ['ok' => false, 'message' => implode(' ', $fallos)];
        }

        $this->syncLog->registrar('control_parametros', 'colocacion', 'ok', $colocados, 'JSON colocados en ' . $carpeta);

        // Subir a la nube de inmediato
        $res = $this->subirArchivos();
        if (empty($res['ok'])) {
            return ['ok' => false, 'message' => 'JSON colocados pero falló la subida: ' . ($res['message'] ?? 'desconocido')];
        }
        return [
            'ok'      => true,
            'message' => 'JSON colocados en la clínica y subidos a la nube: ' . ($res['message'] ?? 'OK'),
            'carpeta' => trim((string)($res['data']['carpeta'] ?? '')),
        ];
    }

    // Último hash subido con éxito (último registro control_parametros_hash).
    private function ultimoHashSubido()
    {
        $stmt = $this->pdo->prepare(
            "SELECT mensaje FROM sync_log
             WHERE tipo = 'control_parametros_hash' AND estado = 'ok'
             ORDER BY id DESC LIMIT 1"
        );
        $stmt->execute();
        $row = $stmt->fetch();
        return $row ? $row['mensaje'] : null;
    }

    // Lee la respuesta que dejó la nube tras procesar el último envío de
    // control de parámetros. En modo stub lee el archivo local; en modo real
    // consulta el endpoint de la nube (autenticado por token), que devuelve el
    // respuesta_<token>.json más reciente.
    public function leerRespuesta()
    {
        $empresa = $this->empresa->obtenerActiva();
        $carpeta = $this->carpetaControlParametros($empresa);

        if ($this->client->stub()) {
            $archivo = $carpeta . 'respuesta_' . $this->client->token() . '.json';
            if (!is_file($archivo)) {
                return ['ok' => false, 'message' => 'No hay respuesta pendiente de la nube.'];
            }
            $decoded = json_decode((string)file_get_contents($archivo), true);
            return ['ok' => true, 'data' => $decoded, 'archivo' => basename($archivo)];
        }

        $res = $this->client->get('/index.php?page=control_parametros_sync_respuesta');
        if (empty($res['ok'])) {
            return ['ok' => false, 'message' => 'No se pudo consultar la nube: ' . ($res['error'] ?? 'desconocido')];
        }
        $data = $res['data'] ?? [];
        if (empty($data['ok']) || empty($data['encontrado'])) {
            return ['ok' => false, 'message' => $data['mensaje'] ?? 'No hay respuesta pendiente de la nube.'];
        }
        return [
            'ok'      => true,
            'data'    => $data['data'] ?? [],
            'archivo' => $data['archivo'] ?? null,
            'paquete' => $data['paquete'] ?? null,
        ];
    }

    // Endpoint AJAX (JSON) usado por la vista para consultar, en segundo plano,
    // si la nube ya procesó el último paquete de control de parámetros subido.
    public function respuestaAjax()
    {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($this->leerRespuesta());
        exit;
    }

    // Resuelve la carpeta local de control de parámetros: usa la ruta
    // configurada por la clínica en Administración (ruta_control_parametros)
    // si existe, o la ruta por defecto de la empresa.
    private function carpetaControlParametros(array $empresa): string
    {
        $rutaConfig = trim((string)($empresa['ruta_control_parametros'] ?? ''));
        if ($rutaConfig !== '') {
            $rutaConfig = str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $rutaConfig);
            // Absoluta (con letra de unidad o separador inicial) o relativa a la raíz del webservice
            if (preg_match('#^[A-Za-z]:[\\\\/]#', $rutaConfig) || preg_match('#^[\\\\/]#', $rutaConfig)) {
                return rtrim($rutaConfig, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
            }
            return rtrim(BASE_PATH, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR
                . ltrim($rutaConfig, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        }

        $companyCode = trim((string)($empresa['company_code'] ?? ''));
        return BASE_PATH . '/public/uploads/empresas/'
            . ($companyCode !== '' ? $companyCode : 'empresa')
            . '/archivos/control_parametros/';
    }

    // ¿La clínica tiene el módulo SISMED habilitado? Espejo local del flag de
    // la nube (simacweb.app companies.modulo_control_parametros), sembrado por
    // la migración database/migrations/2026-09-30_modulo_control_parametros.sql.
    // Solo controla la UI local: la nube revalida en apiSyncRecibir().
    private function usaSismed(?array $empresa): bool
    {
        return ($empresa['modulo_control_parametros'] ?? 'estandar') === 'sismed';
    }

    // Baja un paquete JSON desde SIMAC cloud.
    public function bajar()
    {
        $res = $this->client->get('/api/sync/download', [
            'codigo_clinica' => Session::get('empresa_codigo'),
        ]);

        $this->syncLog->registrar(
            'paquete_clinica',
            'bajada',
            $res['ok'] ? 'ok' : 'error',
            0,
            $res['message'] ?? json_encode($res)
        );

        return $res;
    }

    public function listarInbox()
    {
        return $this->drop->listarInbox();
    }

    public function listarOutbox()
    {
        return $this->drop->listarOutbox();
    }

    public function moverAOutbox($nombre)
    {
        return $this->drop->moverAOutbox($nombre);
    }

    public function index()
    {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }

        if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['_action'])) {
            if ($_POST['_action'] === 'subir') {
                $res = $this->subir();
                $msg = $res['ok'] ? 'Subida enviada a SIMAC.' : ('Error: ' . ($res['message'] ?? 'desconocido'));
            } elseif ($_POST['_action'] === 'bajar') {
                $res = $this->bajar();
                $msg = $res['ok'] ? 'Bajada recibida de SIMAC.' : ('Error: ' . ($res['message'] ?? 'desconocido'));
            } elseif ($_POST['_action'] === 'subir_archivos') {
                $res = $this->subirArchivos();
                $msg = $res['ok'] ? 'Control de parámetros subido a SIMAC.' : ('Error: ' . ($res['message'] ?? 'desconocido'));
            } elseif ($_POST['_action'] === 'leer_respuesta') {
                $res = $this->leerRespuesta();
                if ($res['ok']) {
                    $r = $res['data'] ?? [];
                    $msg = 'Respuesta: ' . ($r['estado'] ?? '?') . ' — ' . ($r['mensaje'] ?? '') . ' (' . ($res['archivo'] ?? '') . ')';
                } else {
                    $msg = 'Error: ' . ($res['message'] ?? 'desconocido');
                }
            } elseif ($_POST['_action'] === 'colocar_json') {
                $res = $this->colocarJson();
                if ($res['ok']) {
                    $carpeta = $res['carpeta'] ?? '';
                    header('Location: index.php?page=sync&m=' . urlencode('OK: ' . ($res['message'] ?? 'JSON colocados y subidos.'))
                        . ($carpeta !== '' ? '&carpeta=' . urlencode($carpeta) : ''));
                    exit;
                }
                $msg = 'Error: ' . ($res['message'] ?? 'desconocido');
            } elseif ($_POST['_action'] === 'vaciar_log') {
                $this->pdo->exec("DELETE FROM sync_log");
                $msg = 'Historial de sincronización local vaciado.';
            } elseif ($_POST['_action'] === 'mover_outbox') {
                $this->moverAOutbox($_POST['archivo'] ?? '');
                $msg = 'Archivo movido a outbox.';
            } else {
                $msg = '';
            }
            header('Location: index.php?page=sync&m=' . urlencode($msg));
            exit;
        }

        $inbox  = $this->listarInbox();
        $outbox = $this->listarOutbox();

        // Registro de sincronización con búsqueda y paginación server-side.
        $pagina = max(1, (int)($_GET['pagina'] ?? 1));
        $porPagina = (int)($_GET['por_pagina'] ?? 15);
        $porPagina = in_array($porPagina, [10, 15, 25, 50, 100], true) ? $porPagina : 15;
        $q = trim((string)($_GET['q'] ?? ''));
        list($logs, $total) = $this->syncLog->paginar($pagina, $porPagina, $q);
        $totalPaginas = max(1, (int)ceil($total / $porPagina));

        $empresa = $this->empresa->obtenerActiva();
        $GLOBALS['_page_title']   = 'Sincronización';
        $GLOBALS['_sidebar_current'] = 'sync';
        $GLOBALS['_sync_stub']    = $this->client->stub();
        $GLOBALS['_sync_empresa'] = $empresa['nombre'] ?? '';
        $GLOBALS['_sync_usa_sismed'] = $this->usaSismed($empresa);
        require APP_PATH . '/views/sync/index.php';
    }

    // Área de consulta del historial local: todo lo sucedido en este webservice.
    public function log()
    {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }

        $pagina = max(1, (int)($_GET['pagina'] ?? 1));
        $porPagina = 50;
        $offset = ($pagina - 1) * $porPagina;

        $stmt = $this->pdo->prepare(
            "SELECT * FROM sync_log ORDER BY id DESC LIMIT :lim OFFSET :off"
        );
        $stmt->bindValue('lim', $porPagina, \PDO::PARAM_INT);
        $stmt->bindValue('off', $offset, \PDO::PARAM_INT);
        $stmt->execute();
        $logs = $stmt->fetchAll();

        $total = (int)$this->pdo->query("SELECT COUNT(*) FROM sync_log")->fetchColumn();

        $GLOBALS['_page_title']   = 'Historial local';
        $GLOBALS['_sidebar_current'] = 'sync';
        require APP_PATH . '/views/sync/log.php';
    }
}
