<?php
require_once "../src/Auth.php";
require_once "../src/Database.php";
require_once "../src/UserService.php";
require_once "../src/PortadaHelper.php";
require_once "../src/GenerosHelper.php";
require_once __DIR__ . '/../src/helpers.php';

$usuario = Auth::usuario();
if (!$usuario) {
    header("Location: login.php");
    exit;
}

$db = new Database();
$userService = new UserService();
$datos = $userService->obtenerUsuarioPorId($usuario["id"]);
$tema = $datos["tema_visual"] ?? "pastel";

$tieneVista = false;
$tieneColor = false;
$tieneOrden = false;
try {
    $cols = $db->pdo->query("SHOW COLUMNS FROM listas_lectura")->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('vista_estanteria', $cols, true)) {
        $db->pdo->exec("ALTER TABLE listas_lectura ADD COLUMN vista_estanteria VARCHAR(8) NULL DEFAULT NULL");
    }
    if (!in_array('color_lomo', $cols, true)) {
        $db->pdo->exec("ALTER TABLE listas_lectura ADD COLUMN color_lomo VARCHAR(8) NULL DEFAULT NULL");
    }
    if (!in_array('orden_manual', $cols, true)) {
        $db->pdo->exec("ALTER TABLE listas_lectura ADD COLUMN orden_manual INT NULL DEFAULT NULL");
    }
    $cols = $db->pdo->query("SHOW COLUMNS FROM listas_lectura")->fetchAll(PDO::FETCH_COLUMN);
    $tieneVista = in_array('vista_estanteria', $cols, true);
    $tieneColor = in_array('color_lomo', $cols, true);
    $tieneOrden = in_array('orden_manual', $cols, true);
} catch (Throwable $e) {}

/* Ajustes y decoraciones de cada usuario */
$catalogoDecos = require __DIR__ . '/../src/DecosCatalogo.php';

$decosImg = [];
foreach ($catalogoDecos as $k => $c) {
    foreach (['png', 'webp', 'svg'] as $ext) {
        if (is_file(__DIR__ . "/img/decos/{$k}.{$ext}")) {
            $decosImg[$k] = "/Reads/public/img/decos/{$k}.{$ext}";
            break;
        }
    }
}
$catJs = [];
foreach ($catalogoDecos as $k => $c) {
    $catJs[$k] = ['e' => $c[0], 'n' => $c[1], 'i' => $decosImg[$k] ?? null];
}

$luces = 1;
$decosPorLibro = [];
try {
    $db->pdo->exec("CREATE TABLE IF NOT EXISTS estanteria_ajustes (
        usuario_id INT NOT NULL PRIMARY KEY,
        luces TINYINT(1) NOT NULL DEFAULT 1)");
    $db->pdo->exec("CREATE TABLE IF NOT EXISTS estanteria_decos (
        id INT AUTO_INCREMENT PRIMARY KEY,
        usuario_id INT NOT NULL,
        libro_id INT NOT NULL,
        tipo VARCHAR(16) NOT NULL,
        modo VARCHAR(8) NOT NULL DEFAULT 'despues',
        dx INT NOT NULL DEFAULT 0,
        dy INT NOT NULL DEFAULT 0,
        mdx INT NULL DEFAULT NULL,
        mdy INT NULL DEFAULT NULL,
        KEY (usuario_id, libro_id))");

    // Si la tabla ya existía de la versión anterior, se añaden las columnas de posición
    $cd = $db->pdo->query("SHOW COLUMNS FROM estanteria_decos")->fetchAll(PDO::FETCH_COLUMN);
    foreach (['dx' => 'INT NOT NULL DEFAULT 0', 'dy' => 'INT NOT NULL DEFAULT 0',
              'mdx' => 'INT NULL DEFAULT NULL', 'mdy' => 'INT NULL DEFAULT NULL'] as $c => $def) {
        if (!in_array($c, $cd, true)) $db->pdo->exec("ALTER TABLE estanteria_decos ADD COLUMN $c $def");
    }

    // Decoraciones de versiones anteriores: pasan al sistema nuevo (modo: sobre | antes | despues)
    $viejas = (int)$db->pdo->query("SELECT COUNT(*) FROM estanteria_decos WHERE modo IN ('libre','encima','junto','')")->fetchColumn();
    if ($viejas > 0) {
        $db->pdo->exec("UPDATE estanteria_decos
                        SET dy = IF(modo = 'encima', -1000, 0), dx = 0,
                            modo = IF(modo = 'encima', 'sobre', 'despues')
                        WHERE modo IN ('libre','encima','junto','')");
    }

    $st = $db->pdo->prepare("SELECT luces FROM estanteria_ajustes WHERE usuario_id = ?");
    $st->execute([$usuario["id"]]);
    if ($r = $st->fetch(PDO::FETCH_ASSOC)) $luces = (int)$r['luces'];

    $st = $db->pdo->prepare("SELECT id, libro_id, tipo, modo, dx, dy FROM estanteria_decos WHERE usuario_id = ? ORDER BY id");
    $st->execute([$usuario["id"]]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $d) {
        $decosPorLibro[(int)$d['libro_id']][] = $d;
    }
} catch (Throwable $e) {}

if (!function_exists('e')) {
    function e($texto) {
        return htmlspecialchars($texto ?? '', ENT_QUOTES, 'UTF-8');
    }
}

function modoDeco(array $d): string {
    $m = (string)($d['modo'] ?? '');
    return in_array($m, ['sobre', 'antes'], true) ? $m : 'despues';
}
function pintarDeco(array $d, array $catalogo, array $imgs): string {
    $tipo = (string)$d['tipo'];
    if (!isset($catalogo[$tipo])) return '';
    $modo = modoDeco($d);
    $glifo = isset($imgs[$tipo])
        ? '<img src="' . e($imgs[$tipo]) . '" alt="" draggable="false">'
        : e($catalogo[$tipo][0]);
    return '<span class="deco-usuario' . ($modo === 'sobre' ? '' : ' deco-fila') . '" data-id="' . (int)$d['id']
         . '" data-tipo="' . e($tipo) . '" data-libro="' . (int)$d['libro_id'] . '" data-modo="' . $modo
         . '" data-dx="' . (int)$d['dx'] . '" data-dy="' . (int)$d['dy'] . '" aria-hidden="true">'
         . '<span class="deco-glifo">' . $glifo . '</span><b class="deco-x" title="Quitar">×</b></span>';
}

/* Color del texto del lomo según lo claro u oscuro que sea el fondo */
function colorTextoLomo(string $hex): string {
    $n = hexdec(substr($hex, 1));
    $r = ($n >> 16) & 255;
    $g = ($n >> 8) & 255;
    $b = $n & 255;
    return ((0.299 * $r + 0.587 * $g + 0.114 * $b) / 255) > 0.58 ? '#2a1d12' : '#fff6e6';
}

/* Título corto para el lomo: sin paréntesis, subtítulo ni número de saga. El título completo se conserva en el enlace. */
function tituloCorto(string $t): string {
    $corto = preg_replace('/\s*[\(\[].*$/us', '', $t);
    $partes = preg_split('/\s*[:–—]\s*|\s+-\s+/u', (string)$corto);
    $corto = trim((string)($partes[0] ?? ''));
    return $corto !== '' ? $corto : trim($t);
}

/*  Estanterías disponibles */
$estantes = [
    'leido'      => ['Leídos'],
    'leyendo'    => ['Leyendo'],
    'tbr'        => ['TBR'],
    'guardado'   => ['Wishlist'],
    'abandonado' => ['Abandonados'],
];
$estado = $_GET['estado'] ?? 'leido';
if (!isset($estantes[$estado])) $estado = 'leido';

// Nº de libros de cada estantería (para las pestañas)
$stC = $db->pdo->prepare("SELECT estado, COUNT(*) FROM listas_lectura WHERE usuario_id = ? GROUP BY estado");
$stC->execute([$usuario["id"]]);
$conteos = $stC->fetchAll(PDO::FETCH_KEY_PAIR);

/* Año (solo para "Leídos") */
$yearActual = (int)date("Y");
$yearParam = $_GET['year'] ?? (string)$yearActual;
$verTodo = ($yearParam === 'todos');
$yearSeleccionado = $verTodo ? 0 : (int)$yearParam;

/* Columna de géneros (se crea si no existe) */
$colGen = columnaGeneros($db->pdo);

$colsBase = "l.id, l.libro_id, l.titulo, l.autores, l.portada, l.fecha_fin, l.paginas_totales, l.paginas_leidas";
if ($tieneVista) $colsBase .= ", l.vista_estanteria";
if ($tieneColor) $colsBase .= ", l.color_lomo";
if ($colGen !== null) $colsBase .= ", l.`{$colGen}` AS generos_raw";

$colNota = "COALESCE(
                (SELECT p.estrellas FROM puntuaciones p
                  WHERE p.usuario_id = l.usuario_id
                    AND (p.libro_id = l.libro_id OR p.libro_id = l.id)
                    AND p.estrellas > 0
                  ORDER BY (p.libro_id = l.libro_id) DESC
                  LIMIT 1),
                NULLIF(l.estrellas, 0), 0) AS estrellas";
$colNotaSimple = "COALESCE(NULLIF(l.estrellas, 0), 0) AS estrellas";

// Si el usuario ha reordenado, su orden manda; los libros sin orden van detrás
$prefOrden = $tieneOrden ? "l.orden_manual IS NULL, l.orden_manual ASC, " : "";

if ($estado === 'leido') {
    $where  = "l.usuario_id = ? AND l.estado = 'leido'";
    $orden  = $prefOrden . "l.fecha_fin ASC, l.id ASC";
    $params = [$usuario["id"]];
    if (!$verTodo) {
        $where   .= " AND YEAR(l.fecha_fin) = ?";
        $params[] = $yearSeleccionado;
    }
} else {
    $where  = "l.usuario_id = ? AND l.estado = ?";
    $orden  = $prefOrden . "l.fecha DESC, l.id DESC";
    $params = [$usuario["id"], $estado];
}

try {
    $stmt = $db->pdo->prepare("SELECT $colsBase, $colNota FROM listas_lectura l WHERE $where ORDER BY $orden");
    $stmt->execute($params);
} catch (Throwable $e) {

    $stmt = $db->pdo->prepare("SELECT $colsBase, $colNotaSimple FROM listas_lectura l WHERE $where ORDER BY $orden");
    $stmt->execute($params);
}
$libros = $stmt->fetchAll(PDO::FETCH_ASSOC);

/* Géneros de cada libro y opciones del filtro */
$opcionesGenero = [];
$sinGeneroCuenta = 0;
foreach ($libros as &$lb) {
    $lb['generos'] = $colGen !== null ? normalizarGeneros(separarGeneros((string)($lb['generos_raw'] ?? ''))) : [];
    if (!$lb['generos']) $sinGeneroCuenta++;
    foreach ($lb['generos'] as $g) $opcionesGenero[$g] = ($opcionesGenero[$g] ?? 0) + 1;
}
unset($lb);
arsort($opcionesGenero);

$generoSel = (string)($_GET['genero'] ?? '');
if ($generoSel !== '__sin__' && !isset($opcionesGenero[$generoSel])) $generoSel = '';
if ($generoSel !== '') {
    $libros = array_values(array_filter($libros, function ($lb) use ($generoSel) {
        return $generoSel === '__sin__' ? empty($lb['generos']) : in_array($generoSel, $lb['generos'], true);
    }));
}
$hayFiltroGenero = ($generoSel !== '');

// Años disponibles para el selector
$stA = $db->pdo->prepare("SELECT DISTINCT YEAR(fecha_fin) FROM listas_lectura WHERE usuario_id = ? AND estado = 'leido' AND fecha_fin IS NOT NULL ORDER BY 1 DESC");
$stA->execute([$usuario["id"]]);
$aniosDisponibles = $stA->fetchAll(PDO::FETCH_COLUMN);
if (!in_array($yearActual, $aniosDisponibles)) array_unshift($aniosDisponibles, $yearActual);

// Resumen
$totalLibros = count($libros);
$totalPaginas = array_sum(array_map(fn($l) => max((int)$l['paginas_totales'], (int)$l['paginas_leidas']), $libros));

if ($estado === 'leido') {
    $titulo = 'Estantería ' . ($verTodo ? 'histórica' : $yearSeleccionado);
} else {
    $titulo = $estantes[$estado][0];
}

/* Enlace para quitar el filtro de género conservando el resto */
$quitarFiltroUrl = '?estado=' . urlencode($estado) . ($estado === 'leido' ? '&year=' . urlencode($yearParam) : '');

/* Libros de la cuenta que aún no tienen el color de su lomo calculado */
$coloresPendientes = 0;
if ($tieneColor) {
    try {
        $stP = $db->pdo->prepare("SELECT COUNT(*) FROM listas_lectura WHERE usuario_id = ? AND (color_lomo IS NULL OR color_lomo = '')");
        $stP->execute([$usuario["id"]]);
        $coloresPendientes = (int)$stP->fetchColumn();
    } catch (Throwable $e) {
        $coloresPendientes = 0;
    }
}

/* Libros de la TBR para la tómbola "¿Qué leo ahora?" */
$tbrLibros = [];
try {
    $selG = $colGen !== null ? ", l.`{$colGen}` AS generos_raw" : "";
    $stT = $db->pdo->prepare("SELECT l.id, l.libro_id, l.titulo, l.autores, l.portada, l.paginas_totales {$selG}
                              FROM listas_lectura l
                              WHERE l.usuario_id = ? AND l.estado = 'tbr'
                              ORDER BY l.id");
    $stT->execute([$usuario["id"]]);
    foreach ($stT->fetchAll(PDO::FETCH_ASSOC) as $t) {
        $idLinkT = ($t['libro_id'] ?? '') !== '' ? $t['libro_id'] : $t['id'];
        $tbrLibros[] = [
            'titulo'  => (string)$t['titulo'],
            'autor'   => trim(explode(',', (string)($t['autores'] ?? ''))[0]),
            'portada' => (string)(obtenerPortadaValida($t['portada'] ?? '', (int)$t['id']) ?: ''),
            'paginas' => (int)($t['paginas_totales'] ?? 0),
            'generos' => $colGen !== null ? normalizarGeneros(separarGeneros((string)($t['generos_raw'] ?? ''))) : [],
            'url'     => 'libro.php?id=' . urlencode((string)$idLinkT),
        ];
    }
} catch (Throwable $e) {
    $tbrLibros = [];
}

/*  Pintar la estantería */
function generarEstanteria(array $libros, string $estado, bool $hayFiltro = false, string $quitarUrl = '',
                           array $decosPorLibro = [], array $catalogo = [], array $decosImg = []) {
    if (empty($libros)): ?>
        <div class="biblioteca-vacia">
            <?php if ($hayFiltro): ?>
                <h3>No hay libros con este filtro</h3>
                <p>Prueba con otro género o quita el filtro para ver toda la estantería.</p>
                <a href="<?= e($quitarUrl) ?>" class="btn-vacio">✖ Quitar filtro</a>
            <?php else: ?>
                <h3>Esta estantería está vacía</h3>
                <p><?= $estado === 'leido'
                    ? 'Los libros que marques como leídos irán apareciendo aquí sobre tus repisas.'
                    : 'Añade libros desde su ficha y aparecerán aquí.' ?></p>
                <a href="buscar.php" class="btn-vacio"> Buscar libros</a>
            <?php endif; ?>
        </div>
        <?php return;
    endif;

    ?>

    <div class="libros">
        <?php /* Capa de decoraciones: flotan libres sobre la estantería, ancladas a un libro */ ?>
        <div class="decos-capa">
            <?php foreach ($libros as $lb) {
                foreach ($decosPorLibro[(int)$lb['id']] ?? [] as $d) {
                    if (modoDeco($d) === 'sobre') echo pintarDeco($d, $catalogo, $decosImg);
                }
            } ?>
        </div>
        <?php foreach ($libros as $i => $libro):
            $titulo = e($libro["titulo"]);
            $tituloLomo = e(tituloCorto((string)($libro["titulo"] ?? '')));
            $autor = e(trim(explode(',', $libro["autores"] ?? '')[0]));
            $portadaSrc = obtenerPortadaValida($libro["portada"] ?? '', (int)$libro["id"]);
            $tienePortada = !empty($portadaSrc);
            $estrellas = (float)($libro["estrellas"] ?? 0);
            $idLink = ($libro["libro_id"] ?? '') !== '' ? $libro["libro_id"] : $libro["id"];

            $semilla = abs(crc32(($libro['titulo'] ?? '') . ($libro['id'] ?? '')));
            $pags    = max((int)($libro['paginas_totales'] ?? 0), 0);
            $ancho   = $pags > 0 ? (int)max(30, min(66, 24 + $pags / 11)) : 36 + ($semilla % 14);   // grosor
            $alto    = 150 + (($semilla >> 4) % 38);                                                  // 150-187 px
            $inclin  = ($semilla % 13 === 0) ? ' inclinado' : '';
            $desvioX = (($semilla >> 6) % 13) - 6;                                                    // -6..6 px (pilas)
            $giro    = ((($semilla >> 10) % 7) - 3) * 0.5;                                            // -1.5..1.5 grados (pilas)

            // Color del lomo: el de la portada si ya está calculado; si no, uno de reserva
            $colorReal = (string)($libro['color_lomo'] ?? '');
            if (preg_match('/^#[0-9a-fA-F]{6}$/', $colorReal)) {
                $fondoLomo = $colorReal;
                $textoLomo = colorTextoLomo($colorReal);
            } else {
                $hue = $semilla % 360;
                $sat = 28 + (($semilla >> 8) % 26);
                $lum = 20 + (($semilla >> 12) % 14);
                $fondoLomo = "hsl({$hue}, {$sat}%, {$lum}%)";
                $textoLomo = '#fff6e6';
            }

            // Vista elegida por el usuario: por defecto portada
            $v = $libro['vista_estanteria'] ?? '';
            $vista = in_array($v, ['lomo', 'apilado'], true) ? $v : 'portada';
        ?>
            <?php $decosLibro = $decosPorLibro[(int)$libro['id']] ?? [];
            foreach ($decosLibro as $d) { if (modoDeco($d) === 'antes') echo pintarDeco($d, $catalogo, $decosImg); } ?>
            <a href="libro.php?id=<?= urlencode((string)$idLink) ?>"
               class="libro es-<?= $vista ?><?= $inclin ?>"
               title="<?= $titulo ?>"
               data-id="<?= (int)$libro['id'] ?>"
               data-vista="<?= $vista ?>"
               style="--n:<?= min((int)$i, 30) ?>;--sw:<?= $ancho ?>px;--sh:<?= $alto ?>px;--c:<?= e($fondoLomo) ?>;--tc:<?= $textoLomo ?>;--ox:<?= $desvioX ?>px;--rot:<?= $giro ?>deg">

                <div class="lomo-cara">
                    <span class="lomo-titulo"><?= $tituloLomo ?></span>
                    <?php if ($autor !== '' && $ancho >= 40): ?><span class="lomo-autor"><?= $autor ?></span><?php endif; ?>
                    <?php if ($estrellas > 0): ?><span class="lomo-cinta" aria-hidden="true"></span><?php endif; ?>
                </div>

                <div class="libro-cuerpo">
                    <?php if ($tienePortada): ?>
                        <img src="<?= e($portadaSrc) ?>" alt="<?= $titulo ?>" class="imagen-portada" loading="lazy"
                             onerror="this.style.display='none'; this.nextElementSibling.style.display='flex';">
                    <?php endif; ?>

                    <div class="cubierta-generada" style="<?= $tienePortada ? 'display:none;' : 'display:flex;' ?>">
                        <span class="titulo-cubierta"><?= $titulo ?></span>
                        <span class="decoracion-cubierta"></span>
                    </div>

                    <?php if ($estrellas > 0): ?>
                        <span class="libro-nota">★ <?= rtrim(rtrim(number_format($estrellas, 1), '0'), '.') ?></span>
                    <?php endif; ?>

                    <span class="libro-etiqueta">
                        <strong><?= $titulo ?></strong>
                        <?php if ($autor !== ''): ?><small><?= $autor ?></small><?php endif; ?>
                    </span>
                </div>

            </a>
            <?php foreach ($decosLibro as $d) { if (modoDeco($d) === 'despues') echo pintarDeco($d, $catalogo, $decosImg); } ?>
        <?php endforeach; ?>
    </div>
    <?php
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
    <?php include __DIR__ . '/pwa_head.php'; ?>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Playfair+Display:wght@700;900&display=swap" rel="stylesheet">
<link rel="stylesheet" href="/Reads/temas/<?= htmlspecialchars($tema) ?>.css?v=<?= @filemtime(__DIR__ . '/../temas/' . $tema . '.css') ?>">
<link rel="stylesheet" href="/Reads/public/css/styles.css?v=<?= filemtime(__DIR__ . '/css/styles.css') ?>">
<script src="main.js"></script>
<title>Mi Biblioteca</title>
</head>
<body class="page-biblioteca">

<div class="biblioteca-wrapper">

    <div class="biblioteca-header">
        <div>
            <h2><?= e($titulo) ?></h2>
            <p class="biblioteca-resumen">
                <?= $totalLibros ?> <?= $totalLibros === 1 ? 'libro' : 'libros' ?>
                <?php if ($estado === 'leido' && $totalPaginas > 0): ?> · <?= number_format($totalPaginas, 0, '', '.') ?> páginas<?php endif; ?>
                <?php if ($hayFiltroGenero): ?> · <?= $generoSel === '__sin__' ? 'Sin género' : e($generoSel) ?> (<a href="<?= e($quitarFiltroUrl) ?>">quitar filtro</a>)<?php endif; ?>
             
            </p>
        </div>

        <div class="biblioteca-acciones">
            <form method="GET" action="" class="biblioteca-filtros">
                <input type="hidden" name="estado" value="<?= e($estado) ?>">

                <?php if ($estado === 'leido'): ?>
                <div class="selector-anios">
                    <select name="year" onchange="this.form.submit()" aria-label="Año">
                        <option value="todos" <?= $verTodo ? 'selected' : '' ?>>Todas las lecturas</option>
                        <?php foreach ($aniosDisponibles as $anio): ?>
                            <option value="<?= (int)$anio ?>" <?= (!$verTodo && $yearSeleccionado == $anio) ? 'selected' : '' ?>>Año <?= (int)$anio ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <?php endif; ?>

                <?php if ($colGen !== null && (!empty($opcionesGenero) || $generoSel === '__sin__')): ?>
                <div class="selector-anios">
                    <select name="genero" onchange="this.form.submit()" aria-label="Género">
                        <option value="">Todos los géneros</option>
                        <?php foreach ($opcionesGenero as $g => $n): ?>
                            <option value="<?= e($g) ?>" <?= $generoSel === $g ? 'selected' : '' ?>><?= e(estiloGenero($g)[0] . ' ' . $g) ?> (<?= (int)$n ?>)</option>
                        <?php endforeach; ?>
                        <?php if ($sinGeneroCuenta > 0 || $generoSel === '__sin__'): ?>
                            <option value="__sin__" <?= $generoSel === '__sin__' ? 'selected' : '' ?>>Sin género</option>
                        <?php endif; ?>
                    </select>
                </div>
                <?php endif; ?>
            </form>

            <?php if (!empty($libros) && $tieneVista): ?>
            <button type="button" class="btn-vista" id="editarVista">Personalizar</button>
            <?php endif; ?>

            <button type="button" class="btn-tombola" id="tomAbrir">
                 ¿Qué leo ahora? <span class="n"><?= count($tbrLibros) ?></span>
            </button>
        </div>
    </div>

    <nav class="pestanas" aria-label="Estanterías">
        <?php foreach ($estantes as $clave => [ $nombre]): ?>
            <a href="?estado=<?= $clave ?>" class="pestana <?= $estado === $clave ? 'activa' : '' ?>">
             <?= $nombre ?> <span class="n"><?= (int)($conteos[$clave] ?? 0) ?></span>
            </a>
        <?php endforeach; ?>
    </nav>

    <div class="barra-edicion" id="barraEdicion" hidden>
        <div class="edit-modos">
            <button type="button" data-modo="vista" class="on">Vista</button>
            <button type="button" data-modo="mover" <?= $hayFiltroGenero ? 'disabled title="Quita el filtro de género para reordenar"' : '' ?>>Mover libros</button>
            <button type="button" data-modo="decorar">Decorar</button>
        </div>

        <div class="edit-panel" data-panel="vista">
            <span>Cada toque cambia el libro: portada, lomo o apilado</span>
            <button type="button" data-todos="portada">Todas portadas</button>
            <button type="button" data-todos="lomo">Todos lomos</button>
            <button type="button" data-todos="apilado">Todos apilados</button>
        </div>

        <div class="edit-panel" data-panel="mover" hidden>
            <span>Toca un libro y arrástralo hasta su nuevo sitio. Si llevas el dedo al borde de la pantalla, la página se desplaza sola.</span>
            <button type="button" id="ordenReset">Orden original</button>
        </div>

        <div class="edit-panel" data-panel="decorar" hidden>
            <div class="deco-bandeja" id="decoBandeja"></div>
            <span>Arrastra una decoración a la estantería y suéltala donde quieras. Para moverla, arrástrala; para quitarla, pulsa la ×.</span>
        </div>

        <div class="edit-switches">
            <label><input type="checkbox" id="optLuces" <?= $luces ? 'checked' : '' ?>> Lucecitas</label>
        </div>
    </div>

    <div class="mueble">
        <div class="mueble-corona" aria-hidden="true"></div>

        <div class="estanteria<?= $luces ? '' : ' sin-luces' ?>">
            <?php if ($totalLibros > 0): ?>
                <div class="placa"><?= e($titulo) ?> · <?= $totalLibros ?> <?= $totalLibros === 1 ? 'libro' : 'libros' ?></div>
            <?php endif; ?>
            <?php generarEstanteria($libros, $estado, $hayFiltroGenero, $quitarFiltroUrl, $decosPorLibro, $catalogoDecos, $decosImg); ?>
        </div>

        <div class="mueble-base" aria-hidden="true"></div>
    </div>

</div>

<!-- Tómbola: ¿Qué leo ahora? -->
<dialog class="tom-dialog" id="tombola" aria-labelledby="tomTitulo">
    <button type="button" class="modal-cerrar" id="tomCerrar" aria-label="Cerrar">✕</button>
    <div class="tom-cuerpo">
        <h2 id="tomTitulo"> ¿Qué leo ahora?</h2>
        <p class="tom-sub">Gira la tómbola y deja que el azar elija uno de tu TBR.</p>

        <div id="tomVacio" hidden>
            <p class="tom-sub">Tu TBR está vacía. Añade libros pendientes para poder jugar.</p>
            <a href="buscar.php" class="tom-ver"> Buscar libros</a>
        </div>

        <div id="tomJuego">
            <label class="tom-filtro" id="tomFiltro">Género
                <select id="tomGenero" aria-label="Género de la tómbola"></select>
            </label>

            <div class="tom-ruleta" id="tomRuleta">
                <div class="tom-marca" aria-hidden="true"></div>
                <div class="tom-tira" id="tomTira"></div>
            </div>

            <div class="tom-resultado" id="tomResultado" hidden aria-live="polite"></div>

            <button type="button" class="tom-boton" id="tomGirar">🎲 ¡Girar!</button>
        </div>
    </div>
</dialog>

<!-- Navegación flotante -->
<div class="floating-nav-container">
   <nav class="quick-nav-floating">

        <a href="index.php" class="nav-card-float">
            <span class="nav-icon">🏠</span>
            <span>Inicio</span>
        </a>

        <a href="perfil.php" class="nav-card-float">
            <span class="nav-icon">👤</span>
            <span>Perfil</span>
        </a>
        <a href="biblioteca.php" class="nav-card-float active">
            <span class="nav-icon">📚</span>
            <span>Estantería</span>
        </a>
        <a href="comunidad.php" class="nav-card-float">
            <span class="nav-icon">👥</span>
            <span>Comunidad</span>
        </a>
    </nav>
</div>

<script>
// Pilas de libros apilados y baldas de madera
(function () {
    const cont = document.querySelector('.libros');
    if (!cont) return;

    const MAX_PILA = 5;                                   // libros por pila
    const esUnidad = el => el.classList.contains('libro') || el.classList.contains('pila') || el.classList.contains('deco-fila');

    function limpiar() {
        cont.querySelectorAll('.balda-madera').forEach(b => b.remove());
    }

    function desagrupar() {
        limpiar();
        cont.querySelectorAll(':scope > .pila').forEach(p => {
            while (p.firstChild) p.before(p.firstChild);
            p.remove();
        });
    }

    // Los libros "apilados" que van seguidos se agrupan en una pila (el primero abajo)
    function agruparPilas() {
        desagrupar();
        let grupo = [];
        const cerrar = () => {
            if (grupo.length > 1) {
                const p = document.createElement('div');
                p.className = 'pila';
                grupo[0].before(p);
                grupo.forEach(g => p.appendChild(g));
            }
            grupo = [];
        };
        Array.from(cont.children).forEach(el => {
            if (el.classList.contains('deco-fila')) { cerrar(); return; }   // una decoración en la fila corta la pila
            if (!el.classList.contains('libro')) return;
            if (el.classList.contains('es-apilado')) {
                grupo.push(el);
                if (grupo.length === MAX_PILA) cerrar();
            } else {
                cerrar();
            }
        });
        cerrar();
    }

    // Una balda tras el último elemento de cada fila
    function colocarBaldas() {
        limpiar();
        const unidades = Array.from(cont.children).filter(esUnidad);
        const filas = [];
        unidades.forEach(u => {
            // Se compara la base (no la parte de arriba): los libros tienen alturas distintas
            const base = u.offsetTop + u.offsetHeight;
            const ultima = filas[filas.length - 1];
            if (ultima && Math.abs(ultima.top - base) < 5) ultima.items.push(u);
            else filas.push({ top: base, items: [u] });
        });

        filas.forEach(f => {
            const balda = document.createElement('div');
            balda.className = 'balda-madera';
            balda.setAttribute('aria-hidden', 'true');
            f.items[f.items.length - 1].after(balda);
        });
        posicionarDecos();
    }

    // Decoraciones "sobre" un libro: flotan ancladas a él. 
    function posicionarDecos() {
        cont.querySelectorAll('.decos-capa .deco-usuario').forEach(d => {
            const l = cont.querySelector('.libro[data-id="' + d.dataset.libro + '"]');
            if (!l) { d.hidden = true; return; }
            d.hidden = false;
            const fx = (parseFloat(d.dataset.dx) || 0) / 1000, fy = (parseFloat(d.dataset.dy) || 0) / 1000;
            d.style.left = Math.round(l.offsetLeft + l.offsetWidth / 2 + fx * l.offsetWidth) + 'px';
            d.style.top = Math.round(l.offsetTop + l.offsetHeight + fy * l.offsetHeight) + 'px';
        });
    }

    // Se usa cuando cambia la vista, el orden o las decoraciones
    window.recolocarBaldas = function () { agruparPilas(); colocarBaldas(); };
    window.desagruparPilas = desagrupar;
    window.posicionarDecos = posicionarDecos;

    agruparPilas();
    colocarBaldas();

    let ancho = cont.clientWidth, t;
    window.addEventListener('resize', () => {
        clearTimeout(t);
        t = setTimeout(() => {
            if (cont.clientWidth !== ancho) { ancho = cont.clientWidth; colocarBaldas(); }
        }, 120);
    });
    // La fuente web cambia el tamaño del texto: recolocar cuando esté lista
    if (document.fonts && document.fonts.ready) document.fonts.ready.then(colocarBaldas);
})();

// Personalizar: vista, orden y decoraciones (todo arrastrando)
(function () {
    const est = document.querySelector('.estanteria');
    const btn = document.getElementById('editarVista');
    const barra = document.getElementById('barraEdicion');
    if (!est || !btn || !barra) return;
    const cont = est.querySelector('.libros');
    if (!cont) return;
    const capa = cont.querySelector('.decos-capa');
    const CAT = <?= json_encode($catJs, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;

    const ORDEN = ['portada', 'lomo', 'apilado'];
    let editando = false, modo = 'vista', arrastre = null, arrL = null, vy = 0;
    const recolocar = () => window.recolocarBaldas && window.recolocarBaldas();
    const arrastrandoAlgo = () => (arrastre && arrastre.activo) || (arrL && arrL.activo);

    const post = datos => {
        const fd = new FormData();
        Object.keys(datos).forEach(k => {
            if (Array.isArray(datos[k])) datos[k].forEach(v => fd.append(k + '[]', v));
            else fd.append(k, datos[k]);
        });
        return fetch('estanteria_config.php', { method: 'POST', body: fd })
            .then(r => r.json()).catch(() => ({ ok: false }));
    };

    /*  Vista  */
    function poner(l, vista) {
        ORDEN.forEach(v => l.classList.toggle('es-' + v, v === vista));
        l.dataset.vista = vista;
    }
    function guardarVista(ids, vista) {
        const fd = new FormData();
        fd.append('vista', vista);
        ids.forEach(id => fd.append('ids[]', id));
        return fetch('estanteria_vista.php', { method: 'POST', body: fd })
            .then(r => r.json()).catch(() => ({ ok: false }));
    }

    /*  Modos  */
    function setModo(m) {
        modo = m;
        est.dataset.modo = m;
        barra.querySelectorAll('[data-modo]').forEach(b => b.classList.toggle('on', b.dataset.modo === m));
        barra.querySelectorAll('[data-panel]').forEach(p => { p.hidden = p.dataset.panel !== m; });
    }
    barra.querySelectorAll('[data-modo]').forEach(b => b.addEventListener('click', () => {
        if (!b.disabled) setModo(b.dataset.modo);
    }));

    function editar(on) {
        editando = on;
        est.classList.toggle('editando', on);
        barra.hidden = !on;
        btn.textContent = on ? 'Listo' : 'Personalizar';
        if (on) setModo('vista');
        else delete est.dataset.modo;
    }
    btn.addEventListener('click', () => editar(!editando));

    est.addEventListener('dragstart', e => { if (editando) e.preventDefault(); });
    est.addEventListener('contextmenu', e => { if (editando) e.preventDefault(); });


    document.addEventListener('touchmove', e => {
        if (arrastrandoAlgo() && e.cancelable) e.preventDefault();
    }, { passive: false });

    function bucleScroll() {
        if (!arrastrandoAlgo()) return;
        if (vy) window.scrollBy(0, vy);
        requestAnimationFrame(bucleScroll);
    }

    document.getElementById('ordenReset').addEventListener('click', () => {
        if (!confirm('¿Volver al orden original de esta estantería?')) return;
        post({ accion: 'orden_reset', ids: Array.from(cont.querySelectorAll('.libro')).map(x => x.dataset.id) })
            .then(() => location.reload());
    });

  
    const filaDecos = (l, m) => Array.from(cont.querySelectorAll(':scope > .deco-fila[data-libro="' + l.dataset.id + '"][data-modo="' + m + '"]'));

    /* MOVER LIBROS: arrastrar y soltar
       Se toca el libro y se arrastra directamente (ratón y dedo).
       */
    const marca = document.createElement('div');
    marca.className = 'drop-marca';
    marca.hidden = true;
    if (capa) capa.appendChild(marca);

    const desfaseL = a => a.tactil ? 60 : 0;   // en táctil el libro se ve por encima del dedo

    est.addEventListener('pointerdown', e => {
        if (!editando || modo !== 'mover' || arrL || arrastre) return;
        if (e.pointerType === 'mouse' && e.button !== 0) return;
        const l = e.target.closest('.libro');
        if (!l) return;
        arrL = { libro: l, x0: e.clientX, y0: e.clientY, x: e.clientX, y: e.clientY,
                 activo: false, ghost: null, timer: null, tactil: e.pointerType !== 'mouse' };
        window.addEventListener('pointermove', alMoverLibro);
        window.addEventListener('pointerup', alSoltarLibro);
        window.addEventListener('pointercancel', terminarLibro);
    });

    function activarLibro() {
        const a = arrL;
        if (!a || a.activo) return;
        a.activo = true;
        const l = a.libro;
        const g = l.cloneNode(true);
        g.classList.remove('inclinado', 'elegido', 'levantado');
        g.classList.add('libro-fantasma');
        ['href', 'title', 'data-id'].forEach(at => g.removeAttribute(at));
        g.style.width = l.offsetWidth + 'px';
        g.style.height = l.offsetHeight + 'px';
        document.body.appendChild(g);
        a.ghost = g;
        l.classList.add('levantado');
        document.body.classList.add('arrastrando-deco');
        if (navigator.vibrate) navigator.vibrate(12);
        posicionarFantasma(a);
        bucleScroll();
    }

    function posicionarFantasma(a) {
        a.ghost.style.left = a.x + 'px';
        a.ghost.style.top = (a.y - desfaseL(a)) + 'px';
    }

    // Libro más cercano al punto y a qué lado de él se colocará
    function destinoLibro(x, y, libro) {
        let mejor = null, min = Infinity;
        cont.querySelectorAll('.libro').forEach(t => {
            if (t === libro) return;
            const r = t.getBoundingClientRect();
            const ddx = x < r.left ? r.left - x : (x > r.right ? x - r.right : 0);
            const ddy = y < r.top ? r.top - y : (y > r.bottom ? y - r.bottom : 0);
            const d = Math.hypot(ddx, ddy) + Math.hypot(x - (r.left + r.right) / 2, y - (r.top + r.bottom) / 2) * 0.001;
            if (d < min) { min = d; mejor = { t: t, r: r }; }
        });
        if (!mejor) return null;
        const t = mejor.t, r = mejor.r;
        const pila = !!(t.parentElement && t.parentElement.classList.contains('pila'));
        // En una pila los libros van uno encima de otro (el primero abajo): se decide por altura
        const antes = pila ? y > (r.top + r.bottom) / 2 : x < (r.left + r.right) / 2;
        return { t: t, antes: antes, pila: pila };
    }

    function mostrarMarca(dst) {
        if (!dst) { marca.hidden = true; return; }
        const t = dst.t;
        marca.hidden = false;
        if (dst.pila) {
            marca.style.left = t.offsetLeft + 'px';
            marca.style.width = t.offsetWidth + 'px';
            marca.style.height = '4px';
            marca.style.top = (dst.antes ? t.offsetTop + t.offsetHeight : t.offsetTop - 4) + 'px';
        } else {
            marca.style.top = t.offsetTop + 'px';
            marca.style.height = t.offsetHeight + 'px';
            marca.style.width = '4px';
            marca.style.left = (dst.antes ? t.offsetLeft - 5 : t.offsetLeft + t.offsetWidth + 1) + 'px';
        }
    }

    function alMoverLibro(e) {
        const a = arrL;
        if (!a) return;
        a.x = e.clientX; a.y = e.clientY;
        if (!a.activo) {
            if (Math.hypot(a.x - a.x0, a.y - a.y0) <= 5) return;   // un toque suelto no arrastra
            activarLibro();
        }
        if (e.cancelable) e.preventDefault();
        posicionarFantasma(a);
        mostrarMarca(destinoLibro(a.x, a.y - desfaseL(a), a.libro));

        // La página no se desplaza con el dedo mientras se arrastra: sube y baja sola cerca de los bordes
        const bajoBarra = barra.getBoundingClientRect().bottom;
        vy = a.y > window.innerHeight - 110 ? 12 : (a.y < bajoBarra + 20 ? -12 : 0);
    }

    function terminarLibro() {
        const a = arrL;
        window.removeEventListener('pointermove', alMoverLibro);
        window.removeEventListener('pointerup', alSoltarLibro);
        window.removeEventListener('pointercancel', terminarLibro);
        arrL = null;
        vy = 0;
        marca.hidden = true;
        document.body.classList.remove('arrastrando-deco');
        if (a) {
            clearTimeout(a.timer);
            if (a.ghost) a.ghost.remove();
            a.libro.classList.remove('levantado');
        }
        return a;
    }

    function alSoltarLibro(e) {
        const a = arrL;
        const activo = !!(a && a.activo);
        const x = e.clientX, y = e.clientY - (a ? desfaseL(a) : 0);
        terminarLibro();
        if (!a || !activo) return;
        const r = est.getBoundingClientRect();
        if (x < r.left || x > r.right || y < r.top || y > r.bottom) return;   // soltado fuera: se cancela
        const dst = destinoLibro(x, y, a.libro);
        if (!dst) return;

        window.desagruparPilas();                                              // las decoraciones de fila se mueven con el libro
        const libro = a.libro;
        const grupo = [].concat(filaDecos(libro, 'antes'), [libro], filaDecos(libro, 'despues'));   // el libro y sus decoraciones de fila
        let ref;
        if (dst.antes) {
            ref = filaDecos(dst.t, 'antes')[0] || dst.t;
        } else {
            const d = filaDecos(dst.t, 'despues');
            ref = (d.length ? d[d.length - 1] : dst.t).nextSibling;
        }
        while (ref && grupo.indexOf(ref) !== -1) ref = ref.nextSibling;
        grupo.forEach(n => cont.insertBefore(n, ref));
        recolocar();                                                           // las decoraciones flotantes siguen a su libro
        post({ accion: 'orden', ids: Array.from(cont.querySelectorAll('.libro')).map(x => x.dataset.id) });
    }

    /*  DECORAR: arrastrar y soltar */
    function glifo(tipo) {
        const c = CAT[tipo];
        if (c.i) {
            const im = document.createElement('img');
            im.src = c.i; im.alt = ''; im.draggable = false;
            return im;
        }
        return document.createTextNode(c.e);
    }

    function crearDeco(id, tipo) {
        const s = document.createElement('span');
        s.className = 'deco-usuario';
        s.dataset.id = id; s.dataset.tipo = tipo;
        s.setAttribute('aria-hidden', 'true');
        const g = document.createElement('span');
        g.className = 'deco-glifo';
        g.appendChild(glifo(tipo));
        const x = document.createElement('b');
        x.className = 'deco-x'; x.title = 'Quitar'; x.textContent = '\u00D7';
        s.appendChild(g); s.appendChild(x);
        return s;
    }

    function guardarDatos(el, j) {
        el.dataset.libro = j.libro;
        el.dataset.modo = j.modo;
        el.dataset.dx = j.dx; el.dataset.dy = j.dy;
    }

    // Coloca la decoración donde le toca según su modo: flotando sobre el libro o en un hueco de la fila
    function ubicarDeco(el) {
        const l = cont.querySelector('.libro[data-id="' + el.dataset.libro + '"]');
        if (!l) return;
        window.desagruparPilas();
        if (el.dataset.modo === 'sobre') {
            el.classList.remove('deco-fila');
            capa.appendChild(el);
        } else {
            el.classList.add('deco-fila');
            if (el.dataset.modo === 'antes') {
                cont.insertBefore(el, l);
            } else {
                const d = filaDecos(l, 'despues').filter(x => x !== el);
                cont.insertBefore(el, (d.length ? d[d.length - 1] : l).nextSibling);
            }
        }
        recolocar();
    }

    // Bandeja con las decoraciones disponibles
    const bandeja = document.getElementById('decoBandeja');
    Object.keys(CAT).forEach(k => {
        const b = document.createElement('button');
        b.type = 'button'; b.title = CAT[k].n;
        b.appendChild(glifo(k));
        b.addEventListener('pointerdown', e => {
            if (e.pointerType === 'mouse') e.preventDefault();
            empezar(e, k, null);
        });
        bandeja.appendChild(b);
    });

    // Mover una decoración ya puesta
    est.addEventListener('pointerdown', e => {
        if (!editando || modo !== 'decorar') return;
        const d = e.target.closest('.deco-usuario');
        if (!d || e.target.closest('.deco-x')) return;
        e.preventDefault();
        empezar(e, d.dataset.tipo, d);
    });

    function empezar(e, tipo, existente) {
        if (arrastre || arrL || (e.pointerType === 'mouse' && e.button !== 0)) return;
        arrastre = { tipo, existente, x0: e.clientX, y0: e.clientY, x: e.clientX, y: e.clientY,
                     activo: false, ghost: null, tactil: e.pointerType !== 'mouse' };
        window.addEventListener('pointermove', alMover);
        window.addEventListener('pointerup', alSoltar);
        window.addEventListener('pointercancel', alCancelar);
    }

    // En pantalla táctil el objeto se dibuja un poco por encima del dedo para verlo
    const desfase = a => a.tactil ? 28 : 0;

    function alMover(e) {
        const a = arrastre;
        if (!a) return;
        a.x = e.clientX; a.y = e.clientY;
        if (!a.activo) {
            if (Math.hypot(a.x - a.x0, a.y - a.y0) <= 5) return;
            a.activo = true;
            a.ghost = document.createElement('div');
            a.ghost.className = 'deco-fantasma';
            a.ghost.appendChild(glifo(a.tipo));
            document.body.appendChild(a.ghost);
            document.body.classList.add('arrastrando-deco');
            if (a.existente) a.existente.classList.add('arrastrando');
            bucleScroll();
        }
        if (e.cancelable) e.preventDefault();
        a.ghost.style.left = a.x + 'px';
        a.ghost.style.top = (a.y - desfase(a)) + 'px';

        // Desplazamiento automático solo hacia abajo, junto al borde inferior de la pantalla
        vy = a.y > window.innerHeight - 40 ? 10 : 0;
    }

    function terminar() {
        const a = arrastre;
        window.removeEventListener('pointermove', alMover);
        window.removeEventListener('pointerup', alSoltar);
        window.removeEventListener('pointercancel', alCancelar);
        arrastre = null;
        vy = 0;
        if (a) {
            if (a.ghost) a.ghost.remove();
            if (a.existente) a.existente.classList.remove('arrastrando');
        }
        document.body.classList.remove('arrastrando-deco');
        return a;
    }
    function alCancelar() { terminar(); }

    // Decide dónde queda la decoración según el punto en que se suelta 
    function decidirDeco(cx, cy) {
        const ls = Array.from(cont.querySelectorAll('.libro'));
        if (!ls.length) return null;

        let sobre = null, mejor = Infinity;
        ls.forEach(l => {
            const x0 = l.offsetLeft, x1 = x0 + l.offsetWidth, y0 = l.offsetTop, y1 = y0 + l.offsetHeight;
            if (cx >= x0 - 4 && cx <= x1 + 4 && cy >= y0 - 26 && cy <= y1 + 4) {
                const fuera = cy < y0 ? y0 - cy : (cy > y1 ? cy - y1 : 0);
                const puntos = Math.abs(cx - (x0 + x1) / 2) + fuera * 2;
                if (puntos < mejor) { mejor = puntos; sobre = l; }
            }
        });
        if (sobre) {
            const w = sobre.offsetWidth, h = sobre.offsetHeight, y0 = sobre.offsetTop, y1 = y0 + h;
            let sy = cy;
            if (Math.abs(cy - y0) < 16) sy = y0;                // se posa encima del libro
            else if (Math.abs(cy - y1) < 16) sy = y1;           // en la balda, delante del libro
            return {
                libro: sobre, modo: 'sobre',
                dx: Math.round((cx - (sobre.offsetLeft + w / 2)) / w * 1000),
                dy: Math.round((sy - y1) / h * 1000)
            };
        }

        // En el hueco: libro más cercano y lado
        let t = null, min = Infinity;
        ls.forEach(l => {
            const x0 = l.offsetLeft, x1 = x0 + l.offsetWidth, y0 = l.offsetTop, y1 = y0 + l.offsetHeight;
            const ddx = cx < x0 ? x0 - cx : (cx > x1 ? cx - x1 : 0);
            const ddy = cy < y0 ? y0 - cy : (cy > y1 ? cy - y1 : 0);
            const puntos = Math.hypot(ddx, ddy) + Math.hypot(cx - (x0 + x1) / 2, cy - (y0 + y1) / 2) * 0.001;
            if (puntos < min) { min = puntos; t = l; }
        });
        if (t.parentElement && t.parentElement.classList.contains('pila')) {
            // junto a una pila: antes de su primer libro o después del último, sin partirla
            const p = t.parentElement;
            const hijos = Array.from(p.children).filter(el => el.classList.contains('libro'));
            const izq = cx < p.offsetLeft + p.offsetWidth / 2;
            return { libro: izq ? hijos[0] : hijos[hijos.length - 1], modo: izq ? 'antes' : 'despues', dx: 0, dy: 0 };
        }
        const centro = t.offsetLeft + t.offsetWidth / 2;
        return { libro: t, modo: cx < centro ? 'antes' : 'despues', dx: 0, dy: 0 };
    }

    function alSoltar(e) {
        const a = terminar();
        if (!a || !a.activo) return;
        const x = e.clientX, y = e.clientY - desfase(a);
        const r = est.getBoundingClientRect();
        if (x < r.left || x > r.right || y < r.top || y > r.bottom) return;      // soltado fuera: se cancela
        const c = cont.getBoundingClientRect();
        const p = decidirDeco(x - c.left, y - c.top);
        if (!p) return;

        const base = { libro_id: p.libro.dataset.id, modo: p.modo, dx: p.dx, dy: p.dy };
        if (a.existente) {
            post(Object.assign({ accion: 'deco_mover', id: a.existente.dataset.id }, base)).then(j => {
                if (j.ok) { guardarDatos(a.existente, j); ubicarDeco(a.existente); }
            });
        } else {
            post(Object.assign({ accion: 'deco_add', tipo: a.tipo }, base)).then(j => {
                if (!j.ok) {
                    if (j.error === 'max_libro') alert('Ya hay demasiadas decoraciones en este libro.');
                    else if (j.error === 'max_total') alert('Has llegado al máximo de decoraciones.');
                    return;
                }
                const el = crearDeco(j.id, a.tipo);
                guardarDatos(el, j);
                capa.appendChild(el);
                ubicarDeco(el);
            });
        }
    }

    function quitarDeco(el) {
        post({ accion: 'deco_del', id: el.dataset.id }).then(j => { if (j.ok) { el.remove(); recolocar(); } });
    }

    /*  Clics sobre la estantería en modo edición  */
    est.addEventListener('click', e => {
        if (!editando) return;
        const x = e.target.closest('.deco-x');
        if (x && modo === 'decorar') { e.preventDefault(); quitarDeco(x.closest('.deco-usuario')); return; }
        const l = e.target.closest('.libro');
        if (!l) return;
        e.preventDefault();                                    // no abrir la ficha mientras editas

        if (modo === 'vista') {
            const antes = l.dataset.vista;
            const nuevo = ORDEN[(ORDEN.indexOf(antes) + 1) % ORDEN.length];
            poner(l, nuevo);
            recolocar();
            guardarVista([l.dataset.id], nuevo).then(j => { if (!j.ok) { poner(l, antes); recolocar(); } });
        }
    });

    barra.querySelectorAll('[data-todos]').forEach(b => b.addEventListener('click', () => {
        const v = b.dataset.todos;
        const ls = Array.from(est.querySelectorAll('.libro'));
        ls.forEach(l => poner(l, v));
        recolocar();
        guardarVista(ls.map(l => l.dataset.id), v);
    }));

    /*  Lucecitas  */
    document.getElementById('optLuces').addEventListener('change', e => {
        est.classList.toggle('sin-luces', !e.target.checked);
        post({ accion: 'luces', valor: e.target.checked ? 1 : 0 });
    });
})();

// Portada flotante en lomos y apilados: ratón = al pasar por encima; táctil = primer toque la muestra, segundo toque abre el libro
(function () {
    const est = document.querySelector('.estanteria');
    if (!est) return;
    const tactil = window.matchMedia('(hover: none)');

    // Desplaza la portada flotante para que no se salga del mueble
    function ajustar(l) {
        const cuerpo = l.querySelector('.libro-cuerpo');
        if (!cuerpo) return;
        const area = est.getBoundingClientRect();
        const r = l.getBoundingClientRect();
        const centro = r.left + r.width / 2;
        const mitad = cuerpo.offsetWidth / 2;
        const margen = 6;
        let dx = 0;
        if (centro - mitad < area.left + margen) dx = area.left + margen - (centro - mitad);
        else if (centro + mitad > area.right - margen) dx = area.right - margen - (centro + mitad);
        l.style.setProperty('--dx', dx + 'px');
    }

    function cerrar() {
        est.querySelectorAll('.libro.viendo').forEach(x => x.classList.remove('viendo'));
    }

    est.addEventListener('pointerover', e => {
        const l = e.target.closest('.libro');
        if (l && !l.classList.contains('es-portada')) ajustar(l);
    });

    est.addEventListener('click', e => {
        if (!tactil.matches || est.classList.contains('editando')) return;
        const l = e.target.closest('.libro');
        if (!l || l.classList.contains('es-portada')) return;
        if (!l.classList.contains('viendo')) {
            e.preventDefault();          // primer toque: solo enseña la portada
            cerrar();
            ajustar(l);
            l.classList.add('viendo');
        }                                // segundo toque: sigue el enlace
    });

    document.addEventListener('click', e => { if (!e.target.closest('.libro')) cerrar(); });
})();

// Foco de luz que sigue al cursor (solo con ratón)
(function () {
    const est = document.querySelector('.estanteria');
    if (!est || !window.matchMedia('(hover: hover)').matches) return;
    est.addEventListener('pointermove', e => {
        const r = est.getBoundingClientRect();
        est.style.setProperty('--mx', (e.clientX - r.left) + 'px');
        est.style.setProperty('--my', (e.clientY - r.top) + 'px');
    });
})();

// Tómbola "¿Qué leo ahora?"
(function () {
    const libros = <?= json_encode($tbrLibros, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    const abrir = document.getElementById("tomAbrir");
    const dlg = document.getElementById("tombola");
    if (!abrir || !dlg) return;

    const tira = document.getElementById("tomTira");
    const ruleta = document.getElementById("tomRuleta");
    const resultado = document.getElementById("tomResultado");
    const boton = document.getElementById("tomGirar");
    const selGenero = document.getElementById("tomGenero");
    const filtro = document.getElementById("tomFiltro");
    const vacio = document.getElementById("tomVacio");
    const juego = document.getElementById("tomJuego");
    const reducir = window.matchMedia("(prefers-reduced-motion: reduce)").matches;
    let girando = false, ultimo = null;

    const azar = lista => lista[Math.floor(Math.random() * lista.length)];

    function poblarGeneros() {
        const cuenta = {};
        libros.forEach(l => l.generos.forEach(g => { cuenta[g] = (cuenta[g] || 0) + 1; }));
        const nombres = Object.keys(cuenta).sort((a, b) => cuenta[b] - cuenta[a]);
        selGenero.textContent = "";
        selGenero.add(new Option("Cualquier género (" + libros.length + ")", ""));
        nombres.forEach(g => selGenero.add(new Option(g + " (" + cuenta[g] + ")", g)));
        filtro.hidden = nombres.length === 0;
    }

    function pool() {
        const g = selGenero.value;
        return g ? libros.filter(l => l.generos.indexOf(g) !== -1) : libros;
    }

    function crearItem(l) {
        const d = document.createElement("div");
        d.className = "tom-item";
        const t = document.createElement("span");
        t.textContent = l.titulo;
        d.appendChild(t);
        if (l.portada) {
            const im = document.createElement("img");
            im.src = l.portada; im.alt = "";
            im.onerror = function () { im.remove(); };
            d.appendChild(im);
        }
        return d;
    }

    // Tira de portadas quieta 
    function vistaPrevia() {
        tira.style.transition = "none";
        tira.style.transform = "translateX(0)";
        tira.textContent = "";
        resultado.hidden = true;
        const lista = pool().slice().sort(() => Math.random() - 0.5);
        const n = Math.max(6, Math.min(10, lista.length));
        for (let i = 0; i < n; i++) tira.appendChild(crearItem(lista[i % lista.length]));
    }

    function mostrar(l) {
        resultado.textContent = "";
        if (l.portada) {
            const im = document.createElement("img");
            im.className = "tom-res-portada"; im.src = l.portada; im.alt = "Portada de " + l.titulo;
            im.onerror = function () { im.remove(); };
            resultado.appendChild(im);
        }
        const info = document.createElement("div");
        info.className = "tom-res-info";

        const kicker = document.createElement("span");
        kicker.className = "tom-res-kicker"; kicker.textContent = "¡Te toca leer!";
        const tit = document.createElement("strong");
        tit.className = "tom-res-titulo"; tit.textContent = l.titulo;
        info.appendChild(kicker); info.appendChild(tit);

        if (l.autor) {
            const a = document.createElement("span");
            a.className = "tom-res-autor"; a.textContent = l.autor;
            info.appendChild(a);
        }
        const meta = [];
        if (l.paginas > 0) meta.push(l.paginas.toLocaleString("es-ES") + " páginas");
        if (l.generos.length) meta.push(l.generos.join(" · "));
        if (meta.length) {
            const m = document.createElement("span");
            m.className = "tom-res-meta"; m.textContent = meta.join(" · ");
            info.appendChild(m);
        }
        const ver = document.createElement("a");
        ver.className = "tom-ver"; ver.href = l.url; ver.textContent = "📖 Ver libro";
        info.appendChild(ver);

        resultado.appendChild(info);
        resultado.hidden = false;
    }

    function confeti() {
        const cuerpo = dlg.querySelector(".tom-cuerpo");
        const emojis = ["🎉", "✨", "📚", "⭐", "💜"];
        for (let i = 0; i < 36; i++) {
            const s = document.createElement("span");
            s.className = "tom-confeti";
            s.textContent = emojis[i % emojis.length];
            s.style.setProperty("--dx", ((Math.random() - 0.5) * 460) + "px");
            s.style.setProperty("--dy", ((Math.random() - 0.8) * 320) + "px");
            s.style.setProperty("--rot", ((Math.random() - 0.5) * 540) + "deg");
            s.style.animationDelay = (Math.random() * 0.15) + "s";
            cuerpo.appendChild(s);
            setTimeout(function () { s.remove(); }, 1800);
        }
    }

    function girar() {
        if (girando) return;
        const lista = pool();
        if (!lista.length) return;

        let ganador = azar(lista);
        if (lista.length > 1) {
            for (let k = 0; k < 12 && ganador === ultimo; k++) ganador = azar(lista);
        }
        ultimo = ganador;
        resultado.hidden = true;

        const N = 38, IDX = 32;
        tira.style.transition = "none";
        tira.style.transform = "translateX(0)";
        tira.textContent = "";
        let prev = null;
        for (let i = 0; i < N; i++) {
            let l;
            if (i === IDX) {
                l = ganador;
            } else {
                l = azar(lista);
                if (lista.length > 1) {
                    for (let k = 0; k < 12 && (l === prev || ((i === IDX - 1 || i === IDX + 1) && l === ganador)); k++) l = azar(lista);
                }
            }
            prev = l;
            tira.appendChild(crearItem(l));
        }

        void tira.offsetWidth;   // fuerza el cálculo antes de animar
        const item = tira.children[IDX];
        const w = item.offsetWidth;
        const destino = item.offsetLeft + w / 2 - ruleta.clientWidth / 2 + (Math.random() - 0.5) * w * 0.4;
        const dur = reducir ? 0.01 : 4.2;

        girando = true;
        boton.disabled = true;
        boton.textContent = "🎰 Girando…";
        tira.style.transition = "transform " + dur + "s cubic-bezier(.12,.7,.1,1)";
        tira.style.transform = "translateX(" + (-destino) + "px)";

        let hecho = false;
        const alTerminar = function (e) { if (e.target === tira) fin(); };
        function fin() {
            if (hecho) return;
            hecho = true;
            tira.removeEventListener("transitionend", alTerminar);
            girando = false;
            item.classList.add("gana");
            mostrar(ganador);
            boton.disabled = false;
            boton.textContent = "🔄 Girar otra vez";
            if (!reducir) confeti();
        }
        tira.addEventListener("transitionend", alTerminar);
        setTimeout(fin, dur * 1000 + 400);
    }

    abrir.addEventListener("click", function () {
        poblarGeneros();
        const hay = libros.length > 0;
        vacio.hidden = hay;
        juego.hidden = !hay;
        boton.textContent = "🎲 ¡Girar!";
        boton.disabled = false;
        dlg.showModal();
        if (hay) vistaPrevia();
    });
    document.getElementById("tomCerrar").addEventListener("click", function () { dlg.close(); });
    dlg.addEventListener("click", function (e) { if (e.target === dlg) dlg.close(); });
    selGenero.addEventListener("change", function () { if (!girando) vistaPrevia(); });
    boton.addEventListener("click", girar);
})();

<?php if ($coloresPendientes > 0): ?>
// Color de cada lomo a partir de su portada, en segundo plano (se aplica sin recargar)
(async function () {
    function aplicarColor(l, hex) {
        const n = parseInt(hex.slice(1), 16);
        const r = (n >> 16) & 255, g = (n >> 8) & 255, b = n & 255;
        const claro = (0.299 * r + 0.587 * g + 0.114 * b) / 255 > 0.58;
        l.style.setProperty('--c', hex);
        l.style.setProperty('--tc', claro ? '#2a1d12' : '#fff6e6');
    }
    try {
        for (let i = 0; i < 40; i++) {
            const fd = new FormData();
            fd.append("ajax", "1");
            const r = await fetch("rellenar_colores.php", { method: "POST", body: fd });
            if (!r.ok) break;
            const j = await r.json();
            Object.keys(j.colores || {}).forEach(function (id) {
                const l = document.querySelector('.libro[data-id="' + id + '"]');
                if (l) aplicarColor(l, j.colores[id]);
            });
            if (!j.pendientes || !j.procesados) break;
        }
    } catch (e) {}
})();
<?php endif; ?>

<?php if ($colGen !== null && $sinGeneroCuenta > 0): ?>
// Detección automática de géneros en segundo plano (invisible para el usuario)
(async function () {
    let procesados = 0;
    try {
        for (let i = 0; i < 40; i++) {
            const fd = new FormData();
            fd.append("accion", "procesar");
            fd.append("ajax", "1");
            const r = await fetch("rellenar_generos.php", { method: "POST", body: fd });
            if (!r.ok) break;
            const j = await r.json();
            procesados += j.procesados;
            if (!j.pendientes || !j.procesados) break;
        }
    } catch (e) {}
    const dlg = document.getElementById("tombola");
    if (procesados > 0 && !(dlg && dlg.open)) location.reload();
})();
<?php endif; ?>
    
</script>
   <script src="/Reads/public/portadas_cola.js" defer></script>
</body>
</html>