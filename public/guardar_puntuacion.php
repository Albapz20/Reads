<?php
require_once "../src/Auth.php";
require_once "../src/RatingService.php";

Auth::requiereLogin();

$usuario = Auth::usuario();
$ratingService = new RatingService();

if ($_SERVER["REQUEST_METHOD"] === "POST") {

    $libroId = $_POST["libro_id"] ?? '';
    if ($libroId === '') {
        header("Location: index.php");
        exit;
    }

    // Limita a 0-5 y admite medias puntuaciones (0.5)
    $limitar = fn($v) => max(0, min(5, round((float)$v * 2) / 2));

    $estrellas    = $limitar($_POST["estrellas"]    ?? 0);
    $romance      = $limitar($_POST["romance"]      ?? 0);
    $spicy        = $limitar($_POST["spicy"]        ?? 0);
    $lagrimas     = $limitar($_POST["lagrimas"]     ?? 0);
    $plotTwist    = $limitar($_POST["plot_twist"]   ?? 0);
    $humor        = $limitar($_POST["humor"]        ?? 0);
    $tension      = $limitar($_POST["tension"]      ?? 0);
    $originalidad = $limitar($_POST["originalidad"] ?? 0);
    $accion       = $limitar($_POST["accion"]       ?? 0);
    $intriga      = $limitar($_POST["intriga"]      ?? 0);
    $personajes   = $limitar($_POST["personajes"]   ?? 0);

    $ratingService->guardarPuntuacion(
        $usuario["id"], $libroId,
        $estrellas, $romance, $spicy, $lagrimas, $plotTwist, $humor, $tension, $originalidad,
        $accion, $intriga, $personajes
    );

    header("Location: libro.php?id=" . urlencode($libroId) . "#puntuacion");
    exit;
}