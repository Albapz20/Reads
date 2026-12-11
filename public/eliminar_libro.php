<?php
require_once "../src/Auth.php";
require_once "../src/Database.php";
require_once "../src/ListaService.php";
require_once "../src/ListasPersonalesService.php";

$usuario = Auth::usuario();
if (!$usuario) { header("Location: login.php"); exit; }

$listaService = new ListaService();
$listaService->eliminarLibro($usuario["id"], $_POST["libro_id"]);

// Quitar también el libro de las listas personalizadas
try {
    $db = new Database();
    (new ListasPersonalesService($db->pdo))->limpiarLibro((int)$usuario["id"], (int)($_POST["libro_id"] ?? 0));
} catch (Throwable $e) {}

header("Location: perfil.php");
exit;