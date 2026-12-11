<?php
require_once "../src/Auth.php";
require_once "../src/Database.php";
require_once "../src/PortadasVerificadas.php";
require_once "../src/PortadasService.php";

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$usuario = Auth::usuario();
if (!$usuario) { http_response_code(401); echo json_encode(['error' => 'login']); exit; }
if (session_status() === PHP_SESSION_NONE) session_start();

@set_time_limit(90);
$db  = new Database();
$uid = (int)$usuario['id'];

// config() puede no existir en todos los entornos: se protege la llamada
$cfg = function (string $clave, $defecto) {
    return function_exists('config') ? config($clave, $defecto) : $defecto;
};
$esAdmin = in_array($uid, array_map('intval', (array)$cfg('admin_ids', [3])), true)
        || (!empty($usuario['email']) && in_array(strtolower($usuario['email']), array_map('strtolower', (array)$cfg('admin_emails', ['admin@admin.com'])), true));

// Memoria de la sesión (se olvida a las 6 h)
$caducar = function (array $a): array { foreach ($a as $k => $t) { if (time() - $t > 6 * 3600) unset($a[$k]); } return $a; };
$fallidas   = $caducar($_SESSION['cola_fallidas'] ?? []);
$directo    = $caducar($_SESSION['cola_directo'] ?? []);
$pausaHasta = (int)($_SESSION['cola_pausa_hasta'] ?? 0);

session_write_close();

/** Guarda valores en la sesión abriéndola solo un instante */
function guardarSesion(array $datos): void {
    if (session_status() === PHP_SESSION_NONE) session_start();
    foreach ($datos as $k => $v) $_SESSION[$k] = $v;
    session_write_close();
}

$st = $db->pdo->prepare("SELECT id, libro_id, titulo, autores FROM listas_lectura
                         WHERE usuario_id = ?
                           AND (portada IS NULL OR portada = '' OR portada LIKE '%default%' OR portada LIKE '%placehold%')
                         ORDER BY id LIMIT 500");
$st->execute([$uid]);
$todas = $st->fetchAll(PDO::FETCH_ASSOC);
$pendientes = array_values(array_filter($todas, fn($l) => !isset($fallidas[(int)$l['id']])));

$resp = ['nuevas' => [], 'pendientes' => count($pendientes), 'pausa' => false, 'rapida' => false, 'admin' => $esAdmin];

$guardar = function (int $id, string $bytes) use ($db, $uid): ?string {
    $nombre = 'portada_' . $id . '_' . time() . '.jpg';
    if (!PortadasService::guardarBytes($bytes, __DIR__ . '/uploads/portadas/' . $nombre)) return null;
    $ruta = 'uploads/portadas/' . $nombre;
    $db->pdo->prepare("UPDATE listas_lectura SET portada = ? WHERE id = ? AND usuario_id = ?")->execute([$ruta, $id, $uid]);
    return $ruta;
};

//  FASE RÁPIDA (libros con ISBN o id de Google: descarga directa, varios a la vez)
$paraDirecto = array_values(array_filter($pendientes, fn($l) =>
    !isset($directo[(int)$l['id']]) && PortadasVerificadas::urlsDirectas((string)($l['libro_id'] ?? ''))));

if ($paraDirecto) {
    // Sin curl_multi (InfinityFree) las descargas van una a una, así que el lote es pequeño
    $lote = array_slice($paraDirecto, 0, function_exists('curl_multi_exec') ? 15 : 3);
    $halladas = PortadasVerificadas::resolverDirectos($lote);

    foreach ($lote as $l) {
        $id = (int)$l['id'];
        $directo[$id] = time();
        if (isset($halladas[$id]) && ($ruta = $guardar($id, $halladas[$id]['bytes']))) {
            $resp['nuevas'][] = ['id' => $id, 'portada' => $ruta];
            $resp['pendientes']--;
        }
    }
    $resp['rapida'] = count($paraDirecto) > count($lote);
    guardarSesion(['cola_directo' => $directo]);
    $resp['pendientes'] = max(0, $resp['pendientes']);
    $resp['sin_portada'] = max(0, count($todas) - count($resp['nuevas']));
    echo json_encode($resp);
    exit;
}

//  FASE LENTA (búsqueda por título y autor)
if ($pausaHasta && time() < $pausaHasta) {
    $resp['pausa'] = true;
    $resp['sin_portada'] = max(0, count($todas) - count($resp['nuevas']));
    echo json_encode($resp);
    exit;
}

$nuevaPausa = null;

foreach (array_slice($pendientes, 0, 2) as $l) {
    PortadasVerificadas::$limitado = 0;
    $id   = (int)$l['id'];
    $isbn = PortadasVerificadas::esIsbn((string)($l['libro_id'] ?? '')) ? (string)$l['libro_id'] : '';
    $ruta = PortadasService::obtenerPortada($l['titulo'], $l['autores'] ?? '', $id, $isbn);

    if ($ruta) {
        $nuevo = 'uploads/portadas/portada_' . $id . '_' . time() . '.jpg';
        if (@rename(__DIR__ . '/' . $ruta, __DIR__ . '/' . $nuevo)) $ruta = $nuevo;
        $db->pdo->prepare("UPDATE listas_lectura SET portada = ? WHERE id = ? AND usuario_id = ?")->execute([$ruta, $id, $uid]);
        $resp['nuevas'][] = ['id' => $id, 'portada' => $ruta];
        $resp['pendientes']--;
    } elseif (PortadasVerificadas::$limitado === 0) {
        $fallidas[$id] = time();
        $resp['pendientes']--;
    }

    if (PortadasVerificadas::$limitado > 0) {
        $nuevaPausa = time() + 300;
        $resp['pausa'] = true;
        break;
    }
}

$datosSesion = ['cola_fallidas' => $fallidas];
if ($nuevaPausa) $datosSesion['cola_pausa_hasta'] = $nuevaPausa;
guardarSesion($datosSesion);

$resp['pendientes'] = max(0, $resp['pendientes']);
$resp['sin_portada'] = max(0, count($todas) - count($resp['nuevas']));
echo json_encode($resp);