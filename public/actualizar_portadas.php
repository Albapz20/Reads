<?php
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

@set_time_limit(0);
@ini_set('memory_limit', '512M');

if (function_exists('apache_setenv')) {
    @apache_setenv('no-gzip', '1');
}
@ini_set('zlib.output_compression', 0);
@ini_set('implicit_flush', 1);
for ($i = 0; $i < ob_get_level(); $i++) {
    ob_end_flush();
}
ob_implicit_flush(1);

require_once "../src/Database.php";
require_once "../src/PortadasService.php";

// Cuántos libros procesar por ejecución (ajusta si da timeout)
$LOTE = 25;

$db = new Database();

function conexionViva(Database &$db): PDO
{
    try {
        $db->pdo->query('SELECT 1');
    } catch (PDOException $e) {
        $db = new Database(); // reconecta
    }
    return $db->pdo;
}

// Obtener libros sin portada o con imagen genérica
$stmt = $db->pdo->prepare("SELECT id, titulo, autores, portada FROM listas_lectura");
$stmt->execute();
$todos = $stmt->fetchAll(PDO::FETCH_ASSOC);
$stmt = null;

$libros = array_filter($todos, function ($l) {
    $p = trim((string)$l['portada']);

    if ($p === '' || $p === 'sin portada' || stripos($p, 'default') !== false || stripos($p, 'placehold') !== false) {
        return true;
    }
    if (str_starts_with($p, 'uploads/')) {
        $f = __DIR__ . '/' . $p;
        return !is_file($f) || filesize($f) < 500;
    }
    return false;
});
unset($todos);

$total = count($libros);
$libros = array_slice($libros, 0, $LOTE); // solo un lote

echo "<h1>Actualizando portadas pendientes...</h1>";
echo "<p>Pendientes en total: <strong>$total</strong>. Procesando ahora: <strong>" . count($libros) . "</strong>.</p><hr>";
flush();

foreach ($libros as $l) {
    $titulo = $l["titulo"];
    $autor  = $l["autores"] ?? "";
    $id     = $l["id"];

    echo "<p>Buscando portada para: <strong>" . htmlspecialchars($titulo) . "</strong>...</p>";
    flush();

    $portada = PortadasService::obtenerPortada($titulo, $autor, $id);

    if ($portada) {
        try {
            $pdo = conexionViva($db); // <- comprueba/reconecta antes de escribir
            $update = $pdo->prepare("UPDATE listas_lectura SET portada = ? WHERE id = ?");
            $update->execute([$portada, $id]);

            echo "<p style='color:green;'>✔ Portada guardada: " . htmlspecialchars($portada) . "</p>";
        } catch (PDOException $e) {
            echo "<p style='color:orange;'>⚠ Error al guardar: " . htmlspecialchars($e->getMessage()) . "</p>";
        }
    } else {
        echo "<p style='color:red;'>✘ No se encontró portada coincidente</p>";
    }
    flush();
}

echo "<hr><h2>Lote completado.</h2>";
if ($total > count($libros)) {
    echo "<p>Quedan unos <strong>" . ($total - count($libros)) . "</strong> libros. Recarga la página para procesar el siguiente lote.</p>";
    echo "<script>setTimeout(function(){ location.reload(); }, 3000);</script>";
}
echo "<p><a href='index.php'>Volver al inicio</a></p>";