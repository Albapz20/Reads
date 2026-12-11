<?php
require_once __DIR__ . "/../src/Auth.php";
require_once __DIR__ . "/../src/Database.php";
header('Content-Type: application/json; charset=utf-8');

$usuario = Auth::usuario();
if (!$usuario || $_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(403);
    echo json_encode(['ok' => false]);
    exit;
}

$db  = new Database();
$pdo = $db->pdo;
$uid = (int)$usuario['id'];
$catalogo = require __DIR__ . '/../src/DecosCatalogo.php';
$accion = $_POST['accion'] ?? '';

// Modos de una decoración:
//   sobre   -> flota sobre/delante de un libro; dx/dy son milésimas del ancho/alto de ese libro
//   antes   -> ocupa un hueco de la fila justo antes del libro
//   despues -> ocupa un hueco de la fila justo después del libro
function modoValido($m): string {
    return in_array($m, ['sobre', 'antes', 'despues'], true) ? $m : 'despues';
}

function entero($v, int $lim = 3000): int {
    return max(-$lim, min($lim, (int)round((float)$v)));
}

function libroEsDelUsuario(PDO $pdo, int $libro, int $uid): bool {
    $st = $pdo->prepare("SELECT COUNT(*) FROM listas_lectura WHERE id = ? AND usuario_id = ?");
    $st->execute([$libro, $uid]);
    return (bool)$st->fetchColumn();
}

function filaDeco(PDO $pdo, int $id, int $uid): ?array {
    $st = $pdo->prepare("SELECT id, libro_id, modo, dx, dy FROM estanteria_decos WHERE id = ? AND usuario_id = ?");
    $st->execute([$id, $uid]);
    $f = $st->fetch(PDO::FETCH_ASSOC);
    if (!$f) return null;
    return [
        'ok'    => true,
        'id'    => (int)$f['id'],
        'libro' => (int)$f['libro_id'],
        'modo'  => modoValido($f['modo']),
        'dx'    => (int)$f['dx'],
        'dy'    => (int)$f['dy'],
    ];
}

try {
    switch ($accion) {

        case 'luces': {
            $v = !empty($_POST['valor']) ? 1 : 0;
            $pdo->prepare("INSERT INTO estanteria_ajustes (usuario_id, luces) VALUES (?, ?)
                           ON DUPLICATE KEY UPDATE luces = VALUES(luces)")->execute([$uid, $v]);
            echo json_encode(['ok' => true]);
            break;
        }

        case 'orden':
        case 'orden_reset': {
            $ids = array_values(array_filter((array)($_POST['ids'] ?? []), 'is_numeric'));
            $pdo->beginTransaction();
            $st = $pdo->prepare("UPDATE listas_lectura SET orden_manual = ? WHERE id = ? AND usuario_id = ?");
            foreach ($ids as $i => $id) {
                $st->execute([$accion === 'orden' ? $i + 1 : null, (int)$id, $uid]);
            }
            $pdo->commit();
            echo json_encode(['ok' => true]);
            break;
        }

        case 'deco_add': {
            $libro = (int)($_POST['libro_id'] ?? 0);
            $tipo  = (string)($_POST['tipo'] ?? '');
            $modo  = modoValido($_POST['modo'] ?? '');
            $dx    = $modo === 'sobre' ? entero($_POST['dx'] ?? 0) : 0;
            $dy    = $modo === 'sobre' ? entero($_POST['dy'] ?? 0) : 0;
            if (!isset($catalogo[$tipo])) throw new Exception('tipo');
            if (!libroEsDelUsuario($pdo, $libro, $uid)) throw new Exception('libro');

            $st = $pdo->prepare("SELECT COUNT(*) FROM estanteria_decos WHERE usuario_id = ? AND libro_id = ?");
            $st->execute([$uid, $libro]);
            if ($st->fetchColumn() >= 6) { echo json_encode(['ok' => false, 'error' => 'max_libro']); break; }
            $st = $pdo->prepare("SELECT COUNT(*) FROM estanteria_decos WHERE usuario_id = ?");
            $st->execute([$uid]);
            if ($st->fetchColumn() >= 80) { echo json_encode(['ok' => false, 'error' => 'max_total']); break; }

            $pdo->prepare("INSERT INTO estanteria_decos (usuario_id, libro_id, tipo, modo, dx, dy)
                           VALUES (?, ?, ?, ?, ?, ?)")
                ->execute([$uid, $libro, $tipo, $modo, $dx, $dy]);
            echo json_encode(filaDeco($pdo, (int)$pdo->lastInsertId(), $uid) ?: ['ok' => false]);
            break;
        }

        case 'deco_mover': {
            $id    = (int)($_POST['id'] ?? 0);
            $libro = (int)($_POST['libro_id'] ?? 0);
            $modo  = modoValido($_POST['modo'] ?? '');
            $dx    = $modo === 'sobre' ? entero($_POST['dx'] ?? 0) : 0;
            $dy    = $modo === 'sobre' ? entero($_POST['dy'] ?? 0) : 0;

            if (!filaDeco($pdo, $id, $uid)) throw new Exception('deco');
            if (!libroEsDelUsuario($pdo, $libro, $uid)) throw new Exception('libro');

            $pdo->prepare("UPDATE estanteria_decos SET libro_id = ?, modo = ?, dx = ?, dy = ? WHERE id = ? AND usuario_id = ?")
                ->execute([$libro, $modo, $dx, $dy, $id, $uid]);
            echo json_encode(filaDeco($pdo, $id, $uid) ?: ['ok' => false]);
            break;
        }

        case 'deco_del': {
            $pdo->prepare("DELETE FROM estanteria_decos WHERE id = ? AND usuario_id = ?")
                ->execute([(int)($_POST['id'] ?? 0), $uid]);
            echo json_encode(['ok' => true]);
            break;
        }

        default:
            echo json_encode(['ok' => false]);
    }
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    echo json_encode(['ok' => false]);
}