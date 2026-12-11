<?php
require_once "../src/Auth.php";
require_once "../src/BookService.php";

header('Content-Type: application/json; charset=utf-8');

if (!Auth::usuario()) { http_response_code(401); echo '[]'; exit; }

$q = trim((string)($_GET['q'] ?? ''));
if (mb_strlen($q) < 2) { echo '[]'; exit; }

$out = [];
try {
    foreach (array_slice((new BookService())->buscarLibros($q), 0, 8) as $l) {
        $out[] = [
            'id'      => (string)($l['id'] ?? ''),
            'titulo'  => (string)($l['titulo'] ?? ''),
            'autores' => (string)($l['autor'] ?? ''),
            'portada' => (string)($l['portada'] ?? ''),
        ];
    }
} catch (Throwable $e) {}

echo json_encode($out, JSON_UNESCAPED_UNICODE);