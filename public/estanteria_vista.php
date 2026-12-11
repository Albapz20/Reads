<?php
require_once "../src/Auth.php";
require_once "../src/Database.php";
header('Content-Type: application/json; charset=utf-8');

$usuario = Auth::usuario();
if (!$usuario || $_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(403);
    echo json_encode(['ok' => false]);
    exit;
}

// Vistas permitidas: portada (por defecto), lomo y apilado
$vista = $_POST['vista'] ?? '';
if (!in_array($vista, ['portada', 'lomo', 'apilado'], true)) $vista = 'portada';

$ids = array_values(array_unique(array_filter(array_map('intval', (array)($_POST['ids'] ?? [])))));
$ids = array_slice($ids, 0, 500);

if (!$ids) {
    echo json_encode(['ok' => false]);
    exit;
}

try {
    $db = new Database();
    $marcas = implode(',', array_fill(0, count($ids), '?'));
    $st = $db->pdo->prepare("UPDATE listas_lectura SET vista_estanteria = ? WHERE usuario_id = ? AND id IN ($marcas)");
    $st->execute(array_merge([$vista, $usuario['id']], $ids));
    echo json_encode(['ok' => true]);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['ok' => false]);
}