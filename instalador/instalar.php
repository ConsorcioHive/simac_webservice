<?php
// instalador/instalar.php — Instalación/actualización de la base local del webservice.
//
// Uso:
//   php instalador/instalar.php [ruta/al/instalacion.json]
//
// Hace, en orden:
//   1) Escribe config/database.php con los datos de conexión.
//   2) Crea la base de datos si no existe.
//   3) Carga database/schema.sql + database/seed.sql (idempotentes).
//   4) Aplica database/migrations/*.sql en orden, una sola vez (schema_migrations).
//   5) Configura la única fila de `empresas` (company_code, nombre, RIF, cloud URL,
//      token y ruta_control_parametros).
//   6) Configura el usuario administrador (login/email/clave).
//   7) Crea las carpetas de storage y de control de parámetros.
//
// No toca los JSON ya presentes ni los datos de sincronización existentes.

if (PHP_SAPI !== 'cli') {
    exit("Solo por consola (CLI).\n");
}

$base = dirname(__DIR__);
$cfgPath = $argv[1] ?? ($base . '/instalador/instalacion.json');
if (!is_file($cfgPath)) {
    fwrite(STDERR, "No existe el archivo de configuración: $cfgPath\n");
    fwrite(STDERR, "Copiá instalador/config.ejemplo.json a instalador/instalacion.json y ajustalo.\n");
    exit(1);
}

$raw = file_get_contents($cfgPath);
$cfg = json_decode($raw, true);
if (!is_array($cfg)) {
    fwrite(STDERR, "El archivo de configuración no es un JSON válido.\n");
    exit(1);
}

$db = $cfg['db'] ?? [];
$emp = $cfg['empresa'] ?? [];
$admin = $cfg['admin'] ?? [];

$host = (string)($db['host'] ?? '127.0.0.1');
$port = (int)($db['port'] ?? 3306);
$name = (string)($db['name'] ?? 'simacweb_local');
$user = (string)($db['user'] ?? 'root');
$pass = (string)($db['pass'] ?? '');
$companyCode = trim((string)($emp['company_code'] ?? ''));
if ($companyCode === '') {
    fwrite(STDERR, "Falta empresa.company_code en la configuración.\n");
    exit(1);
}
$nombreEmpresa = trim((string)($emp['nombre'] ?? ''));
if ($nombreEmpresa === '') {
    fwrite(STDERR, "Falta empresa.nombre en la configuración.\n");
    exit(1);
}

$log = function (string $msg): void {
    echo '[' . date('H:i:s') . "] $msg\n";
};

try {
    // ── 1) config/database.php ────────────────────────────────────────────────
    $dbCfg = [
        'driver'           => 'mysql',
        'host'             => $host,
        'port'             => $port,
        'dbname'           => $name,
        'user'             => $user,
        'pass'             => $pass,
        'charset'          => 'utf8mb4',
        'sslmode'          => 'disable',
        'persistent'       => false,
        'emulate_prepares' => true,
    ];
    $php = "<?php\n// Generado por instalador/instalar.php. No editar a mano en producción.\nreturn [\n";
    foreach ($dbCfg as $k => $v) {
        $php .= "    " . var_export($k, true) . " => " . var_export($v, true) . ",\n";
    }
    $php .= "];\n";
    if (file_put_contents($base . '/config/database.php', $php) === false) {
        throw new RuntimeException('No se pudo escribir config/database.php');
    }
    $log('config/database.php escrito.');

    // ── 2) Crear base ─────────────────────────────────────────────────────────
    $dsnNoDb = "mysql:host=$host;port=$port;charset=utf8mb4";
    $pdo = new PDO($dsnNoDb, $user, $pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $pdo->exec("CREATE DATABASE IF NOT EXISTS `" . str_replace('`', '', $name) . "` CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci");
    $log("Base '$name' lista.");

    $pdo = new PDO("mysql:host=$host;port=$port;dbname=$name;charset=utf8mb4", $user, $pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);

    // ── 3) Esquema + seed ─────────────────────────────────────────────────────
    ejecutarSqlArchivo($pdo, $base . '/database/schema.sql', true);
    $log('schema.sql cargado.');
    ejecutarSqlArchivo($pdo, $base . '/database/seed.sql', true);
    $log('seed.sql cargado.');

    // ── 4) Migraciones ────────────────────────────────────────────────────────
    $pdo->exec("CREATE TABLE IF NOT EXISTS schema_migrations (
        archivo     VARCHAR(255) NOT NULL PRIMARY KEY,
        aplicada_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $aplicadas = [];
    foreach ($pdo->query("SELECT archivo FROM schema_migrations") as $r) {
        $aplicadas[$r['archivo']] = true;
    }
    $migDir = $base . '/database/migrations';
    $files = glob($migDir . '/*.sql') ?: [];
    sort($files, SORT_STRING);
    foreach ($files as $file) {
        $nombre = basename($file);
        if (isset($aplicadas[$nombre])) {
            $log("Migración ya aplicada: $nombre");
            continue;
        }
        try {
            ejecutarSqlArchivo($pdo, $file);
            marcarMigracion($pdo, $nombre);
            $log("Migración aplicada: $nombre");
        } catch (PDOException $e) {
            $code = (int)($e->errorInfo[1] ?? 0);
            // 1050 = tabla existe, 1060 = columna duplicada, 1061 = índice duplicado
            $tolerables = [1050, 1060, 1061];
            if (in_array($code, $tolerables, true)) {
                marcarMigracion($pdo, $nombre);
                $log("Migración $nombre: estructura ya existente (se marca aplicada).");
            } else {
                throw $e;
            }
        }
    }

    // ── 5) Empresa ────────────────────────────────────────────────────────────
    $empresaId = upsertEmpresa($pdo, $emp, $companyCode, $nombreEmpresa);
    $log("Empresa configurada: company_code=$companyCode (id=$empresaId).");

    // ── 6) Administrador ──────────────────────────────────────────────────────
    if (!empty($admin['login']) && !empty($admin['password'])) {
        upsertAdmin($pdo, $admin, $empresaId);
        $log('Usuario administrador configurado: ' . $admin['login'] . ($admin['password'] === 'CAMBIAR_ESTA_CLAVE' ? ' (CLAVE POR DEFECTO: cámbiela al primer login)' : ''));
    }

    // ── 7) Carpetas ───────────────────────────────────────────────────────────
    $rutas = [
        'storage/inbox',
        'storage/outbox',
        'storage/logs',
        'storage/maintenance',
        'storage/sync',
        'public/uploads/empresas/' . $companyCode . '/archivos/control_parametros',
        'public/uploads/empresas/' . $companyCode . '/archivos/lotes_egresos',
    ];
    foreach ($rutas as $rel) {
        $abs = $base . '/' . $rel;
        if (!is_dir($abs) && !@mkdir($abs, 0775, true) && !is_dir($abs)) {
            throw new RuntimeException("No se pudo crear la carpeta: $abs");
        }
    }
    $log('Carpetas de storage y control de parámetros listas.');

    echo "\nInstalación completada.\n";
    echo "  URL local:      " . ($cfg['url_local'] ?? 'http://localhost/simac_webservice') . "\n";
    echo "  Empresa:        $nombreEmpresa ($companyCode)\n";
    echo "  Nube:           " . ($emp['simac_cloud_url'] ?? '(sin configurar)') . "\n";
    echo "  Ruta JSON ERP:  " . ($emp['ruta_control_parametros'] ?? "(default public/uploads/empresas/$companyCode/archivos/control_parametros)") . "\n";
} catch (\Throwable $e) {
    fwrite(STDERR, "\nERROR: " . $e->getMessage() . "\n");
    exit(1);
}

function ejecutarSqlArchivo(PDO $pdo, string $file, bool $tolerarDuplicados = false): void
{
    if (!is_file($file)) {
        throw new RuntimeException("No existe el SQL: $file");
    }
    $sql = (string)file_get_contents($file);
    // Quitar comentarios de línea para poder partir por ';' sin falsos positivos.
    $sql = preg_replace('/^\s*--.*$/m', '', $sql) ?? $sql;
    foreach (explode(';', $sql) as $stmt) {
        $stmt = trim($stmt);
        if ($stmt === '') {
            continue;
        }
        try {
            $pdo->exec($stmt);
        } catch (PDOException $e) {
            // 1050 tabla existe, 1060 columna duplicada, 1061 índice duplicado.
            $code = (int)($e->errorInfo[1] ?? 0);
            if ($tolerarDuplicados && in_array($code, [1050, 1060, 1061], true)) {
                continue;
            }
            throw $e;
        }
    }
}

function marcarMigracion(PDO $pdo, string $nombre): void
{
    $stmt = $pdo->prepare("INSERT IGNORE INTO schema_migrations (archivo) VALUES (:a)");
    $stmt->execute([':a' => $nombre]);
}

function upsertEmpresa(PDO $pdo, array $emp, string $companyCode, string $nombre): int
{
    $cols = [];
    foreach ($pdo->query("SHOW COLUMNS FROM empresas") as $r) {
        $cols[$r['Field']] = true;
    }

    // Solo se sobrescriben los campos que vienen con valor; así una
    // re-ejecución no borra datos ya cargados (RIF, dirección, etc.).
    $data = [
        'company_code' => $companyCode,
        'nombre'       => $nombre,
    ];
    foreach (['rif', 'simac_cloud_url', 'simac_api_token', 'ruta_control_parametros',
              'direccion_fiscal', 'telefono', 'email', 'modulo_control_parametros'] as $k) {
        if (isset($emp[$k]) && trim((string)$emp[$k]) !== '') {
            $data[$k] = trim((string)$emp[$k]);
        }
    }
    if (isset($data['modulo_control_parametros']) && !isset($cols['modulo_control_parametros'])) {
        unset($data['modulo_control_parametros']);
    }

    $ids = $pdo->query("SELECT id FROM empresas ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
    if (count($ids) > 1) {
        echo "AVISO: hay " . count($ids) . " filas en empresas; se configura la primera (id={$ids[0]}).\n";
    }

    if (!empty($ids)) {
        $id = (int)$ids[0];
        $set = [];
        foreach (array_keys($data) as $c) {
            $set[] = "`$c` = :$c";
        }
        $params = $data;
        $params['id'] = $id;
        $stmt = $pdo->prepare("UPDATE empresas SET " . implode(', ', $set) . " WHERE id = :id");
        $stmt->execute($params);
        return $id;
    }

    $data['tipo'] = 0;
    $colsIns = array_keys($data);
    $sql = "INSERT INTO empresas (`" . implode('`,`', $colsIns) . "`) VALUES (:" . implode(', :', $colsIns) . ")";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($data);
    return (int)$pdo->lastInsertId();
}

function upsertAdmin(PDO $pdo, array $admin, int $empresaId): void
{
    $login = trim((string)($admin['login'] ?? 'admin'));
    $email = trim((string)($admin['email'] ?? 'admin@clinica.local'));
    $password = (string)($admin['password'] ?? '');
    $hash = password_hash($password, PASSWORD_DEFAULT);

    $stmt = $pdo->prepare("SELECT id FROM usuarios WHERE login = :l OR email = :e ORDER BY id LIMIT 1");
    $stmt->execute([':l' => $login, ':e' => $email]);
    $id = $stmt->fetchColumn();

    if ($id) {
        $upd = $pdo->prepare("UPDATE usuarios SET login = :l, email = :e, password_hash = :p,
                              rol = 'superadmin', estado = 'activo', empresa_id = :emp
                              WHERE id = :id");
        $upd->execute([':l' => $login, ':e' => $email, ':p' => $hash, ':emp' => $empresaId, ':id' => (int)$id]);
        return;
    }

    $ins = $pdo->prepare("INSERT INTO usuarios
        (empresa_id, cedula, nombre, apellido, login, email, password_hash, rol, estado)
        VALUES (:emp, '00000000', 'Superadmin', NULL, :l, :e, :p, 'superadmin', 'activo')");
    $ins->execute([':emp' => $empresaId, ':l' => $login, ':e' => $email, ':p' => $hash]);
}
