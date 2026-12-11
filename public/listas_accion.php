<?php
require_once "../src/Auth.php";
require_once "../src/Database.php";
require_once "../src/AvatarHelper.php";
require_once "../src/ListasPersonalesService.php";

$usuario = Auth::usuario();
$ajax = !empty($_POST['ajax']);

function salir(bool $ajax, bool $ok, string $msg, string $volver): void {
    if ($ajax) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => $ok, 'msg' => $msg], JSON_UNESCAPED_UNICODE);
        exit;
    }
    if (session_status() === PHP_SESSION_NONE) @session_start();
    $_SESSION['libro_msg'] = $msg;
    header("Location: " . $volver);
    exit;
}

if (!$usuario) {
    if ($ajax) salir(true, false, 'Sesión caducada.', '');
    header("Location: login.php"); exit;
}
if ($_SERVER["REQUEST_METHOD"] !== "POST") { header("Location: perfil.php"); exit; }

$libroRef  = trim((string)($_POST['libro_ref'] ?? ''));
$tituloRef = trim((string)($_POST['titulo'] ?? ''));
$volver    = $libroRef !== '' ? "libro.php?id=" . urlencode($libroRef) . "#listas" : "perfil.php";

if (!AvatarHelper::verificarToken((string)($_POST['csrf'] ?? ''))) {
    salir($ajax, false, 'La sesión ha caducado. Recarga la página e inténtalo de nuevo.', $volver);
}

$db  = new Database();
$svc = new ListasPersonalesService($db->pdo);
$uid = (int)$usuario["id"];
$listaId   = (int)($_POST['lista_id'] ?? 0);
$lecturaId = (int)($_POST['lectura_id'] ?? 0);

// Si no llega el id interno, localizar el libro del usuario por id externo o título
if ($lecturaId === 0 && ($libroRef !== '' || $tituloRef !== '')) {
    $st = $db->pdo->prepare("SELECT id FROM listas_lectura WHERE usuario_id = ? AND (libro_id = ? OR titulo = ?) LIMIT 1");
    $st->execute([$uid, $libroRef, $tituloRef]);
    $lecturaId = (int)$st->fetchColumn();
}

$ok = false;
$msg = 'No se pudo completar la acción.';

switch ((string)($_POST['lista_accion'] ?? '')) {
    case 'anadir':
        if ($lecturaId && $svc->anadirLibro($uid, $listaId, $lecturaId)) { $ok = true; $msg = 'Libro añadido a la lista.'; }
        break;
    case 'quitar':
        if ($lecturaId && $svc->quitarLibro($uid, $listaId, $lecturaId)) { $ok = true; $msg = 'Libro quitado de la lista.'; }
        break;
    case 'crear_y_anadir':
        $nuevaId = $svc->crear($uid, (string)($_POST['nombre'] ?? ''), '', isset($_POST['publica']));
        if ($nuevaId > 0 && $lecturaId && $svc->anadirLibro($uid, $nuevaId, $lecturaId)) { $ok = true; $msg = 'Lista creada y libro añadido.'; }
        else $msg = 'Pon un nombre a la lista (máximo 50 listas).';
        break;
}

salir($ajax, $ok, $msg, $volver);