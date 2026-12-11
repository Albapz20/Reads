<?php
require_once "../src/Auth.php";
require_once "../src/BookService.php";

header('Content-Type: application/json; charset=utf-8');

$usuario = Auth::usuario();
if (!$usuario) {
    http_response_code(401);
    echo json_encode(['libros' => []]);
    exit;
}

// Liberar el bloqueo de sesión para que varias peticiones no se encolen
if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

$q = trim((string)($_GET['q'] ?? ''));
if (mb_strlen($q) < 3 || mb_strlen($q) > 100) {
    echo json_encode(['libros' => []]);
    exit;
}

try {
    $service = new BookService();
    $libros  = $service->sugerirLibros($q, 6);
} catch (Throwable $e) {
    echo json_encode(['libros' => []]);
    exit;
}

echo json_encode(['libros' => $libros], JSON_UNESCAPED_UNICODE);