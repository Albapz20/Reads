<?php
ini_set('display_errors', '0');
@set_time_limit(45);

require_once "../src/Rendimiento.php";
Rendimiento::iniciar('api_recomendaciones');

require_once "../src/Auth.php";
require_once "../src/Database.php";
require_once "../src/RecomendacionesService.php";

header('Content-Type: application/json; charset=utf-8');

$ADMIN_IDS = [3];

$usuario = Auth::usuario();
if (!$usuario) {
    http_response_code(401);
    echo json_encode(['basadoEn' => [], 'libros' => []]);
    exit;
}
$userId = (int)$usuario["id"];
Rendimiento::usuario($userId);

// Esta petición ya no escribe nada en la sesión (la caché va a la base de datos):
// se libera enseguida para no bloquear las demás páginas del usuario mientras se buscan recomendaciones.
session_write_close();

$db     = new Database();
Rendimiento::usarPdo($db->pdo);
$year   = (int)date("Y");
$debug  = isset($_GET['debug']) && in_array($userId, $ADMIN_IDS, true);

/* Caché en la base de datos (sobrevive a cerrar sesión y es la misma en todos tus dispositivos)  */
function recCacheTabla(PDO $pdo): void {
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS cache_recomendaciones (
            clave  VARCHAR(120) NOT NULL PRIMARY KEY,
            datos  MEDIUMTEXT NOT NULL,
            creado DATETIME NOT NULL
        ) CHARACTER SET utf8mb4"
    );
}

function recCacheLeer(PDO $pdo, string $clave): ?array {
    try {
        $st = $pdo->prepare("SELECT datos, TIMESTAMPDIFF(SECOND, creado, NOW()) AS edad FROM cache_recomendaciones WHERE clave = ?");
        $st->execute([$clave]);
        $f = $st->fetch(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        try { recCacheTabla($pdo); } catch (Throwable $e2) {}   // primera vez: la tabla no existe
        return null;
    }
    if (!$f) return null;
    $d = json_decode((string)$f['datos'], true);
    if (!is_array($d)) return null;
    // Con recomendaciones: 6 h. Si no ha salido nada (las APIs fallaron), solo 10 min para no insistir en cada visita.
    $ttl = empty($d['libros']) ? 600 : 6 * 3600;
    return ((int)$f['edad'] < $ttl) ? $d : null;
}

function recCacheGuardar(PDO $pdo, string $clave, array $datos): void {
    $sql = "INSERT INTO cache_recomendaciones (clave, datos, creado) VALUES (?, ?, NOW())
            ON DUPLICATE KEY UPDATE datos = VALUES(datos), creado = NOW()";
    $json = json_encode($datos, JSON_UNESCAPED_UNICODE);
    try {
        try {
            $pdo->prepare($sql)->execute([$clave, $json]);
        } catch (Throwable $e) {
            recCacheTabla($pdo);
            $pdo->prepare($sql)->execute([$clave, $json]);
        }
        if (mt_rand(1, 40) === 1) {   // limpieza: se conservan 3 días
            $pdo->exec("DELETE FROM cache_recomendaciones WHERE creado < NOW() - INTERVAL 3 DAY");
        }
    } catch (Throwable $e) {}
}

/* Últimos libros leídos */
$stmt = $db->pdo->prepare(
    "SELECT libro_id FROM listas_lectura
     WHERE usuario_id = ? AND estado = 'leido' AND YEAR(fecha_fin) = ?
     ORDER BY fecha_fin DESC, id DESC LIMIT " . RecomendacionesService::NUM_BASE
);
$stmt->execute([$userId, $year]);
$idsBase = $stmt->fetchAll(PDO::FETCH_COLUMN);

if (empty($idsBase)) {
    echo json_encode(['basadoEn' => [], 'libros' => []]);
    exit;
}

/* Idioma elegido en Ajustes */
$stmtIdioma = $db->pdo->prepare("SELECT idioma_lectura FROM ajustes_usuario WHERE usuario_id = ? LIMIT 1");
$stmtIdioma->execute([$userId]);
$idioma = (string)($stmtIdioma->fetchColumn() ?: 'spa');
Rendimiento::marca('consultas BD (libros base + idioma)');

/* Caché por usuario, libros base e idioma.
   Cambia el prefijo (rec18_) cada vez que cambie la lógica de RecomendacionesService para invalidar cachés antiguas. */
$cacheKey = 'rec18_' . $userId . '_' . $idioma . '_' . md5(json_encode($idsBase));
if (!$debug) {
    $cacheado = recCacheLeer($db->pdo, $cacheKey);
    Rendimiento::marca('leer caché de recomendaciones');
    if ($cacheado !== null) {
        Rendimiento::ref('caché');
        echo json_encode($cacheado, JSON_UNESCAPED_UNICODE);
        exit;
    }
}

/* API key de Google Books: variable de entorno o config.local.php */
$apiKey = getenv('GOOGLE_BOOKS_API_KEY') ?: '';
$rutas  = [
    __DIR__ . '/../config/config.local.php',        
    __DIR__ . '/../src/config/config.local.php',
    __DIR__ . '/../src/config.local.php',
];
$archivoUsado = null;
if ($apiKey === '') {
    foreach ($rutas as $ruta) {
        if (is_file($ruta)) {
            $archivoUsado = $ruta;
            $cfg = require $ruta;
            $apiKey = is_array($cfg) ? trim((string)($cfg['google_books_key'] ?? '')) : '';
            break;
        }
    }
}


Rendimiento::ref('calculada');
$service   = new RecomendacionesService($db->pdo, $apiKey);
$respuesta = $service->recomendar($userId, $year);
Rendimiento::marca('recomendar() (APIs externas)');

if ($debug) {
    $respuesta['debug'] = [
        'archivo_config' => $archivoUsado ?? 'no encontrado',
        'api_key'        => $apiKey !== '' ? 'configurada (' . strlen($apiKey) . ' caracteres)' : 'NO configurada',
        'consultas'      => $service->log,
    ];
} else {
    recCacheGuardar($db->pdo, $cacheKey, $respuesta);   
}

echo json_encode($respuesta, JSON_UNESCAPED_UNICODE);