<?php
/*
 * Calcula el color dominante de la portada de cada libro (una sola vez por libro)
 * y lo guarda en listas_lectura.color_lomo para pintar los lomos de la estantería.
 * Se llama en segundo plano desde biblioteca.php, en tandas pequeñas.
 *
 *  - color_lomo = NULL o ''  -> pendiente de calcular
 *  - color_lomo = '#rrggbb'  -> color calculado
 *  - color_lomo = '-'        -> no se pudo (sin portada o no se pudo leer); se usa un color de reserva
 *
 * Para reintentar los fallidos:  UPDATE listas_lectura SET color_lomo = NULL WHERE color_lomo = '-';
 */
require_once "../src/Auth.php";
require_once "../src/Database.php";
require_once "../src/PortadaHelper.php";
require_once __DIR__ . '/../src/helpers.php';

header('Content-Type: application/json; charset=utf-8');
@set_time_limit(45);

$usuario = Auth::usuario();
if (!$usuario || $_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(403);
    echo json_encode(['ok' => false]);
    exit;
}

if (!function_exists('imagecreatefromstring')) {
    echo json_encode(['ok' => false, 'error' => 'gd', 'procesados' => 0, 'pendientes' => 0, 'colores' => new stdClass()]);
    exit;
}

/* Descarga una imagen remota (cURL o, si no hay, file_get_contents) */
function descargarImagen(string $url): ?string {
    if (strpos($url, '//') === 0) $url = 'https:' . $url;
    if (!preg_match('#^https?://#i', $url)) return null;

    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS      => 4,
            CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_TIMEOUT        => 7,
            CURLOPT_USERAGENT      => 'Mozilla/5.0 (compatible; Reads/1.0)',
        ]);
        $datos = curl_exec($ch);
        $ok = $datos !== false && (int)curl_getinfo($ch, CURLINFO_HTTP_CODE) === 200;
        curl_close($ch);
        if ($ok && $datos !== '' && strlen($datos) < 4000000) return $datos;
    }

    $ctx = stream_context_create(['http' => ['timeout' => 7, 'header' => "User-Agent: Mozilla/5.0\r\n"]]);
    $datos = @file_get_contents($url, false, $ctx, 0, 4000000);
    return ($datos !== false && $datos !== '') ? $datos : null;
}

/* Lee una imagen guardada en tu propio hosting */
function leerImagenLocal(string $src): ?string {
    $ruta = parse_url($src, PHP_URL_PATH);
    if (!$ruta) $ruta = $src;
    $ruta = '/' . ltrim($ruta, '/');

    $candidatos = [
        rtrim($_SERVER['DOCUMENT_ROOT'] ?? '', '/') . $ruta,
        __DIR__ . $ruta,
        __DIR__ . '/..' . $ruta,
        __DIR__ . '/' . ltrim($src, './'),
    ];
    foreach ($candidatos as $c) {
        if (is_file($c) && is_readable($c) && filesize($c) < 4000000) {
            $datos = @file_get_contents($c);
            if ($datos !== false && $datos !== '') return $datos;
        }
    }
    return null;
}

/* Color dominante: el tono más presente, dando más peso a los colores vivos
   e ignorando casi negros y casi blancos (fondos, bordes, texto). */
function colorDominante(string $binario): ?string {
    $img = @imagecreatefromstring($binario);
    if (!$img) return null;
    $w = imagesx($img);
    $h = imagesy($img);
    if ($w < 2 || $h < 2) { imagedestroy($img); return null; }

    $mini = imagecreatetruecolor(24, 36);
    imagecopyresampled($mini, $img, 0, 0, 0, 0, 24, 36, $w, $h);
    imagedestroy($img);

    $cubos = [];
    $sumTodo = [0, 0, 0];
    $nTodo = 0;

    for ($y = 0; $y < 36; $y++) {
        for ($x = 0; $x < 24; $x++) {
            $c = imagecolorat($mini, $x, $y);
            $r = ($c >> 16) & 255;
            $g = ($c >> 8) & 255;
            $b = $c & 255;

            $sumTodo[0] += $r; $sumTodo[1] += $g; $sumTodo[2] += $b; $nTodo++;

            $max = max($r, $g, $b);
            $min = min($r, $g, $b);
            $val = $max / 255;
            $sat = $max > 0 ? ($max - $min) / $max : 0;

            if ($val < .12) continue;                    // casi negro
            if ($val > .93 && $sat < .10) continue;      // casi blanco

            $peso = 0.25 + $sat * 2;
            $k = ($r >> 5) . '-' . ($g >> 5) . '-' . ($b >> 5);
            if (!isset($cubos[$k])) $cubos[$k] = ['p' => 0, 'r' => 0, 'g' => 0, 'b' => 0];
            $cubos[$k]['p'] += $peso;
            $cubos[$k]['r'] += $r * $peso;
            $cubos[$k]['g'] += $g * $peso;
            $cubos[$k]['b'] += $b * $peso;
        }
    }
    imagedestroy($mini);

    if ($cubos) {
        $mejor = null;
        foreach ($cubos as $cubo) {
            if ($mejor === null || $cubo['p'] > $mejor['p']) $mejor = $cubo;
        }
        $r = (int)round($mejor['r'] / $mejor['p']);
        $g = (int)round($mejor['g'] / $mejor['p']);
        $b = (int)round($mejor['b'] / $mejor['p']);
    } elseif ($nTodo > 0) {
        // Portada casi toda blanca o negra: se usa la media
        $r = (int)round($sumTodo[0] / $nTodo);
        $g = (int)round($sumTodo[1] / $nTodo);
        $b = (int)round($sumTodo[2] / $nTodo);
    } else {
        return null;
    }

    return sprintf('#%02x%02x%02x', $r, $g, $b);
}

try {
    $db = new Database();

    // La columna se crea si no existe
    $cols = $db->pdo->query("SHOW COLUMNS FROM listas_lectura")->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('color_lomo', $cols, true)) {
        $db->pdo->exec("ALTER TABLE listas_lectura ADD COLUMN color_lomo VARCHAR(8) NULL DEFAULT NULL");
    }

    $st = $db->pdo->prepare("SELECT id, portada FROM listas_lectura
                             WHERE usuario_id = ? AND (color_lomo IS NULL OR color_lomo = '')
                             ORDER BY id LIMIT 6");
    $st->execute([$usuario['id']]);
    $filas = $st->fetchAll(PDO::FETCH_ASSOC);

    $upd = $db->pdo->prepare("UPDATE listas_lectura SET color_lomo = ? WHERE id = ? AND usuario_id = ?");
    $colores = [];
    $procesados = 0;
    $inicio = microtime(true);

    foreach ($filas as $f) {
        if (microtime(true) - $inicio > 25) break;   // margen para no pasar del tiempo máximo

        $id = (int)$f['id'];
        $binario = null;

        $src = (string)(obtenerPortadaValida($f['portada'] ?? '', $id) ?: '');
        if ($src !== '') {
            $binario = preg_match('#^(https?:)?//#i', $src) ? descargarImagen($src) : leerImagenLocal($src);
        }
        if (!$binario && preg_match('#^https?://#i', (string)($f['portada'] ?? ''))) {
            $binario = descargarImagen((string)$f['portada']);
        }

        $hex = $binario ? colorDominante($binario) : null;
        $upd->execute([$hex ?? '-', $id, $usuario['id']]);
        if ($hex) $colores[$id] = $hex;
        $procesados++;
    }

    $stP = $db->pdo->prepare("SELECT COUNT(*) FROM listas_lectura WHERE usuario_id = ? AND (color_lomo IS NULL OR color_lomo = '')");
    $stP->execute([$usuario['id']]);
    $pendientes = (int)$stP->fetchColumn();

    echo json_encode([
        'ok'         => true,
        'procesados' => $procesados,
        'pendientes' => $pendientes,
        'colores'    => $colores ?: new stdClass(),
    ]);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'procesados' => 0, 'pendientes' => 0, 'colores' => new stdClass()]);
}