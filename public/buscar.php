<?php
require_once "../src/Rendimiento.php";
Rendimiento::iniciar('buscar');
require_once "../src/Auth.php";
require_once "../src/UserService.php";
require_once "../src/BookService.php";
require_once "../src/Database.php";
require_once "../src/AvatarHelper.php";
require_once "../src/ListasPersonalesService.php";

$usuario = Auth::usuario();
if (!$usuario) {
    header("Location: login.php");
    exit;
}
Rendimiento::usuario((int)$usuario["id"]);

// Tema visual
$userService = new UserService();
$datosUsuario = $userService->obtenerUsuarioPorId($usuario["id"]);
$tema = $datosUsuario["tema_visual"] ?? "pastel";

if (empty($_SESSION['csrf_estado'])) {
    $_SESSION['csrf_estado'] = bin2hex(random_bytes(16));
}
$csrfEstado = $_SESSION['csrf_estado'];

// Se libera el bloqueo de la sesión mientras se buscan libros en APIs externas (puede tardar varios segundos);
// si no, el usuario no podría abrir otra página hasta que terminara. Se reabre más abajo.
session_write_close();

$service = new BookService();
$db = new Database();
Rendimiento::usarPdo($db->pdo);
Rendimiento::marca('arranque: requires + auth + usuario + conexión BD');

// Preferencia y borrado del historial de búsquedas
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['accion_historial'])) {
    if (hash_equals($csrfEstado, (string)($_POST['csrf'] ?? ''))) {
        $accH = $_POST['accion_historial'];
        if ($accH === 'borrar') {
            $db->pdo->prepare("DELETE FROM historial_busqueda WHERE usuario_id = ?")
                    ->execute([$usuario["id"]]);
        } elseif ($accH === 'ocultar' || $accH === 'mostrar') {
            $db->pdo->prepare("INSERT INTO ajustes_usuario (usuario_id, ocultar_recientes)
                               VALUES (?, ?)
                               ON DUPLICATE KEY UPDATE ocultar_recientes = VALUES(ocultar_recientes)")
                    ->execute([$usuario["id"], $accH === 'ocultar' ? 1 : 0]);
        }
    }
    header("Location: buscar.php");
    exit;
}

$ocultarRecientes = false;
try {
    $stOc = $db->pdo->prepare("SELECT ocultar_recientes FROM ajustes_usuario WHERE usuario_id = ? LIMIT 1");
    $stOc->execute([$usuario["id"]]);
    $ocultarRecientes = (bool)$stOc->fetchColumn();
} catch (Throwable $e) {}

// Géneros para "Explorar por género" (vienen de BookService)
$generos   = array_keys(BookService::generosExplorar());
$generoSel = trim($_GET['genero'] ?? '');
if (!in_array($generoSel, $generos, true)) $generoSel = '';

$resultados = [];
$termino = "";
$buscado = $generoSel !== '' || isset($_GET['q']);
Rendimiento::marca('ajustes + preparar búsqueda');

if ($generoSel !== '') {
    // Explorar por género: novedades, sin tocar el historial
    Rendimiento::ref('genero:' . $generoSel);
    $termino = $generoSel;
    $resultados = $service->buscarPorGenero($generoSel);
    Rendimiento::marca('buscarPorGenero (Open Library / Google, con caché de 6 h en archivo)');

} elseif (isset($_GET['q'])) {
    $termino = trim($_GET['q']);

    if ($termino !== "") {
        $esIsbn = (bool) preg_match('/^(97[89])?\d{9}[\dXx]$/', preg_replace('/[\s-]/', '', $termino));
        Rendimiento::ref($esIsbn ? 'busqueda ISBN' : 'busqueda texto');   // no se guarda lo que escribe la gente

        $resultados = $service->buscarLibros($termino);
        Rendimiento::marca('buscarLibros (Google Books, o Open Library si falla)');

        // Un ISBN con un único resultado: ir directo a la ficha
        if ($esIsbn && count($resultados) === 1) {
            header("Location: libro.php?id=" . urlencode((string)$resultados[0]["id"]));
            exit;
        }

        // No ensuciar el historial con números de ISBN ni con recomendaciones
        if (!isset($_GET['rec']) && !$esIsbn && !$ocultarRecientes) {
            $stmt = $db->pdo->prepare("INSERT INTO historial_busqueda (usuario_id, termino, fecha) VALUES (?, ?, NOW())");
            $stmt->execute([$usuario["id"], $termino]);
            Rendimiento::marca('guardar en el historial de búsquedas');
        }
    }
} else {
    Rendimiento::ref('inicio');
}

// Terminada la parte lenta: se reabre la sesión 
if (session_status() !== PHP_SESSION_ACTIVE) @session_start();

// Libros que el usuario ya tiene
$stmt = $db->pdo->prepare("SELECT libro_id, estado FROM listas_lectura WHERE usuario_id = ?");
$stmt->execute([$usuario["id"]]);
$misLibros = [];
foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
    $misLibros[(string)$r['libro_id']] = $r['estado'];
}
Rendimiento::marca('mis libros (estado de cada uno)');

// Búsquedas recientes (solo 4 para no ocupar pantalla en móvil)
$stmt = $db->pdo->prepare("SELECT termino, MAX(fecha) AS f FROM historial_busqueda WHERE usuario_id = ? GROUP BY termino ORDER BY f DESC LIMIT 4");
$stmt->execute([$usuario["id"]]);
$recientes = [];
if (!$ocultarRecientes) {
    $stmt = $db->pdo->prepare("SELECT termino, MAX(fecha) AS f FROM historial_busqueda WHERE usuario_id = ? GROUP BY termino ORDER BY f DESC LIMIT 4");
    $stmt->execute([$usuario["id"]]);
    $recientes = $stmt->fetchAll(PDO::FETCH_COLUMN);
}
Rendimiento::marca('búsquedas recientes');

// Listas personales del usuario (para el botón "Listas" de cada resultado)
$misListas  = (new ListasPersonalesService($db->pdo))->listasDeUsuario((int)$usuario["id"]);
$csrfListas = AvatarHelper::token();


$enListas = [];
try {
    $stmt = $db->pdo->prepare(
        "SELECT pl.lista_id, ll.libro_id
           FROM listas_personalizadas_libros pl
           JOIN listas_personalizadas l ON l.id = pl.lista_id
           JOIN listas_lectura ll ON ll.id = pl.lectura_id
          WHERE l.usuario_id = ?"
    );
    $stmt->execute([$usuario["id"]]);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $enListas[(string)$r['libro_id']][(int)$r['lista_id']] = true;
    }
} catch (Throwable $e) {}
Rendimiento::marca('listas personales + en qué listas está cada libro');

$estadosEtiqueta = [
    'leido'      => '✅ Leído',
    'leyendo'    => '📖 Leyendo',
    'tbr'        => '🎯 TBR',
    'guardado'   => '🎁 Wishlist',
    'abandonado' => '❌ Abandonado',
];

$hayBusqueda = ($buscado && $termino !== '');
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <?php include __DIR__ . '/pwa_head.php'; ?>
    <link rel="stylesheet" href="/Reads/temas/<?= htmlspecialchars($tema) ?>.css?v=<?= @filemtime(__DIR__ . '/../temas/' . $tema . '.css') ?>">
    <link rel="stylesheet" href="/Reads/public/css/styles.css?v=<?= @filemtime(__DIR__ . '/css/styles.css') ?>">
    <script src="main.js" defer></script>
    <title>Buscar libros</title>
</head>

<body class="page-buscar">
<div class="bs-wrap">

    <!-- Buscador -->
    <section class="bs-hero">
        <h1> Buscar libros</h1>
        <p>Encuentra tu próxima lectura por título, autor o tema.</p>

        <form method="GET" action="buscar.php" class="bs-form" autocomplete="off">
            <div class="bs-input-wrap">
                <span aria-hidden="true">🔎</span>
                <input type="text" name="q" id="bs-q" class="bs-input" autocomplete="off" required
                       placeholder="Escribe un título, autor o palabra clave..."
                       value="<?= $generoSel === '' ? htmlspecialchars($termino) : '' ?>" aria-label="Buscar libros"
                       role="combobox" aria-expanded="false" aria-controls="bs-sugerencias" aria-autocomplete="list">
                <button type="button" class="js-scan-isbn" aria-label="Escanear ISBN con la cámara" title="Escanear ISBN">📷</button>

                <!-- Sugerencias mientras se escribe -->
                <div id="bs-sugerencias" class="bs-sugerencias" role="listbox" hidden></div>
            </div>
            <button type="submit" class="bs-btn">Buscar</button>
        </form>

      <?php if ($ocultarRecientes): ?>
    <form method="POST" class="bs-hist-mostrar">
        <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrfEstado) ?>">
        <input type="hidden" name="accion_historial" value="mostrar">
        <button type="submit" class="bs-hist-link">Mostrar búsquedas recientes</button>
    </form>
<?php elseif (!empty($recientes)): ?>
<div class="bs-bloque">
    <div class="bs-hist-head">
        <h2>Búsquedas recientes</h2>
        <form method="POST" class="bs-hist-acciones">
            <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrfEstado) ?>">
            <button type="submit" name="accion_historial" value="borrar" class="bs-hist-link"
                    onclick="return confirm('¿Borrar todo tu historial de búsquedas?');">Borrar</button>
            <button type="submit" name="accion_historial" value="ocultar" class="bs-hist-link">Ocultar</button>
        </form>
    </div>
    <div class="bs-chips">
        <?php foreach ($recientes as $r): ?>
            <a class="bs-chip" href="buscar.php?q=<?= urlencode($r) ?>"><?= htmlspecialchars($r) ?></a>
        <?php endforeach; ?>
    </div>
</div>
<?php endif; ?>

        <details class="bs-bloque bs-plegable"<?= $generoSel !== '' ? ' open' : '' ?>>
            <summary> Explorar por género</summary>
            <div class="bs-chips">
                <?php foreach ($generos as $g): ?>
                    <a class="bs-chip<?= $g === $generoSel ? ' activo' : '' ?>" href="buscar.php?genero=<?= urlencode($g) ?>"><?= htmlspecialchars($g) ?></a>
                <?php endforeach; ?>
            </div>
        </details>
    </section>

    <?php if ($hayBusqueda): ?>

        <?php if (empty($resultados)): ?>
            <section class="bs-card bs-vacio">
                <div class="ico">📭</div>
                <h2>No hemos encontrado nada para «<?= htmlspecialchars($termino) ?>»</h2>
                <p>Prueba con otro título, con solo el apellido del autor o con menos palabras.</p>
            </section>

        <?php else: ?>
            <div class="bs-resultados-head">
                <h2><?= $generoSel !== '' ? 'Novedades de ' : 'Resultados para ' ?>«<?= htmlspecialchars($termino) ?>»</h2>
                <span><?= count($resultados) ?> <?= count($resultados) === 1 ? 'libro' : 'libros' ?></span>
            </div>

            <div class="bs-grid">
                <?php foreach ($resultados as $libro):
                    $tituloL  = (string)($libro["titulo"] ?? 'Sin título');
                    $autorL   = (string)($libro["autor"] ?? 'Autor desconocido');
                    $anioL    = (string)($libro["anio"] ?? '');
                    $descL    = trim(strip_tags((string)($libro["descripcion"] ?? '')));
                    $portadaL = (string)($libro["portada"] ?? '');
                    $enc      = urlencode((string)$libro["id"]);
                    $estadoL  = $misLibros[(string)$libro["id"]] ?? null;
                    $listasDeEste = $enListas[(string)$libro["id"]] ?? [];
                ?>
                <article class="bs-libro">
                    <a class="bs-cover" href="libro.php?id=<?= $enc ?>" tabindex="-1" aria-hidden="true">
                        <span class="sin"><?= htmlspecialchars($tituloL) ?></span>
                        <?php if ($portadaL !== ''): ?>
                            <img src="<?= htmlspecialchars($portadaL) ?>" alt="" loading="lazy" onerror="this.style.display='none'">
                        <?php endif; ?>
                    </a>

                    <div class="bs-info">
                        <h3><a href="libro.php?id=<?= $enc ?>"><?= htmlspecialchars($tituloL) ?></a></h3>
                        <div class="bs-meta">
                            <span><?php
                                $linksAutor = [];
                                foreach (array_filter(array_map('trim', explode(',', $autorL))) as $aNom) {
                                    $linksAutor[] = ($autorL === 'Autor desconocido')
                                        ? htmlspecialchars($aNom)
                                        : '<a href="autor.php?nombre=' . urlencode($aNom) . '">' . htmlspecialchars($aNom) . '</a>';
                                }
                                echo implode(', ', $linksAutor);
                            ?></span>
                            <?php if ($anioL !== '' && $anioL !== 'N/A'): ?><span class="anio"><?= htmlspecialchars($anioL) ?></span><?php endif; ?>
                        </div>
                        <?php if ($descL !== ''): ?><p class="bs-desc"><?= htmlspecialchars($descL) ?></p><?php endif; ?>

                        <div class="bs-acciones"
                             data-propio="<?= $estadoL ? '1' : '0' ?>"
                             data-libro-id="<?= htmlspecialchars((string)$libro["id"]) ?>"
                             data-titulo="<?= htmlspecialchars($tituloL) ?>"
                             data-autor="<?= htmlspecialchars($autorL) ?>"
                             data-portada="<?= htmlspecialchars($portadaL) ?>">
                            <a class="bs-ver" href="libro.php?id=<?= $enc ?>">Ver más</a>

                            <button type="button" class="bs-est<?= $estadoL === 'leido' ? ' activo' : '' ?>"
                                    data-estado="leido" aria-pressed="<?= $estadoL === 'leido' ? 'true' : 'false' ?>">
                                <span class="ico">✅</span> Leído
                            </button>
                            <button type="button" class="bs-est<?= $estadoL === 'tbr' ? ' activo' : '' ?>"
                                    data-estado="tbr" aria-pressed="<?= $estadoL === 'tbr' ? 'true' : 'false' ?>">
                                <span class="ico">🎯</span> TBR
                            </button>

                            <?php if ($estadoL && !in_array($estadoL, ['leido', 'tbr'], true) && isset($estadosEtiqueta[$estadoL])): ?>
                                <span class="bs-estado" title="Ya está en tu biblioteca"><?= $estadosEtiqueta[$estadoL] ?></span>
                            <?php endif; ?>

                            <?php if (!empty($misListas)): ?>
                            <details class="bs-listas">
                                <summary>📚 Listas</summary>
                                <div class="bs-listas-menu">
                                    <?php foreach ($misListas as $ls):
                                        $yaEsta = !empty($listasDeEste[(int)$ls['id']]); ?>
                                        <button type="button" class="bs-lista<?= $yaEsta ? ' activo' : '' ?>"
                                                data-lista-id="<?= (int)$ls['id'] ?>"
                                                data-nombre="<?= htmlspecialchars($ls['nombre']) ?>"><?= $yaEsta ? '✓' : '＋' ?> <?= htmlspecialchars($ls['nombre']) ?></button>
                                    <?php endforeach; ?>
                                </div>
                            </details>
                            <?php endif; ?>
                        </div>
                    </div>
                </article>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>

    <?php else: ?>

        <!-- Recomendaciones -->
        <section class="bs-card" id="bloque-recomendados">
            <h2> Recomendados para ti</h2>
            <p class="bs-sub" id="rec-subtitulo">Basado en tus últimas lecturas</p>
            <div class="rec-scroll" id="rec-carrusel">
                <span style="opacity:.6; font-size:.9rem;">Cargando sugerencias...</span>
            </div>
        </section>

    <?php endif; ?>

</div><!-- /bs-wrap -->

<!-- Overlay de carga de libro -->
<div id="cargandoLibro" class="cl-overlay" hidden>
    <div class="cl-caja">
        <div class="cl-spinner"></div>
        <p>Cargando libro…</p>
        <small>Puede tardar unos segundos</small>
    </div>
</div>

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
        <a href="biblioteca.php" class="nav-card-float">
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
function escapeHtml(t) {
    return String(t ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
}
</script>

<?php if (!$hayBusqueda): ?>
<script>
(async function () {
    const cont = document.getElementById('rec-carrusel');
    const sub  = document.getElementById('rec-subtitulo');
    const bloque = document.getElementById('bloque-recomendados');

    try {
        const res = await fetch('api_recomendaciones.php');
        if (!res.ok) throw new Error('HTTP ' + res.status);
        const data = await res.json();
        const base = data.basadoEn || [];
        const libros = data.libros || [];

        if (!libros.length) { bloque.style.display = 'none'; return; }

        if (base.length) {
            const nombres = base.slice(0, 2).map(t => '<strong>' + escapeHtml(t) + '</strong>');
            const resto = base.length - 2;
            sub.innerHTML = 'Porque leíste ' + nombres.join(' y ') + (resto > 0 ? ' y ' + resto + ' más' : '');
        }

        cont.innerHTML = libros.map(l => {
            const enlace = l.url
                ? l.url + '&rec=1'
                : 'libro.php?id=' + encodeURIComponent(l.id);
            return `
                <a class="rec-card" href="${escapeHtml(enlace)}" title="${escapeHtml(l.titulo)}">
                    <div class="portada">
                        <img src="${escapeHtml(l.portada || '')}" alt="" loading="lazy" onerror="this.closest('.rec-card').remove()">
                    </div>
                    <div class="t">${escapeHtml(l.titulo)}</div>
                    <div class="a">${escapeHtml(l.autor || '')}</div>
                </a>`;
        }).join('');
    } catch (e) {
        bloque.style.display = 'none';
    }
})();
</script>
<?php endif; ?>

<script>
// Overlay de carga al abrir un libro
(function () {
    const overlay = document.getElementById('cargandoLibro');

    // Cualquier enlace que lleve a libro.php (resultados, recomendados, sugerencias, "Ver más"...)
    document.addEventListener('click', function (e) {
        const a = e.target.closest('a[href*="libro.php"]');
        if (!a) return;
        // Ignorar clics con Ctrl/Cmd/Shift o botón central (abren pestaña nueva)
        if (e.ctrlKey || e.metaKey || e.shiftKey || e.button !== 0) return;
        overlay.hidden = false;
    });

    // Si el usuario vuelve atrás, el navegador puede restaurar la página con el overlay visible
    window.addEventListener('pageshow', function () { overlay.hidden = true; });
})();
</script>

<script>
// Sugerencias de libros mientras se escribe
(function () {
    const input = document.getElementById('bs-q');
    const caja  = document.getElementById('bs-sugerencias');
    if (!input || !caja) return;

    const MIN_CARACTERES = 3;
    const ESPERA_MS = 350;
    const cache = new Map();
    let temporizador = null;
    let controlador = null;
    let activo = -1;

    function cerrar() {
        caja.hidden = true;
        caja.innerHTML = '';
        input.setAttribute('aria-expanded', 'false');
        activo = -1;
    }

    function marcar(i) {
        const items = caja.querySelectorAll('.bs-sug');
        items.forEach((el, n) => {
            el.classList.toggle('activa', n === i);
            el.setAttribute('aria-selected', n === i ? 'true' : 'false');
        });
        activo = i;
    }

    function pintar(libros) {
        if (!libros.length) { cerrar(); return; }
        caja.innerHTML = libros.map(l => `
            <a class="bs-sug" role="option" aria-selected="false" href="libro.php?id=${encodeURIComponent(l.id)}">
                <span class="bs-sug-img">${l.portada ? `<img src="${escapeHtml(l.portada)}" alt="" loading="lazy" onerror="this.remove()">` : ''}</span>
                <span class="bs-sug-txt">
                    <span class="bs-sug-t">${escapeHtml(l.titulo)}</span>
                    <span class="bs-sug-a">${escapeHtml(l.autor || '')}</span>
                </span>
            </a>`).join('');
        caja.hidden = false;
        input.setAttribute('aria-expanded', 'true');
        activo = -1;
    }

    async function pedir(q) {
        const clave = q.toLowerCase();
        if (cache.has(clave)) { pintar(cache.get(clave)); return; }

        if (controlador) controlador.abort();
        controlador = new AbortController();

        try {
            const r = await fetch('api_sugerencias.php?q=' + encodeURIComponent(q), {
                signal: controlador.signal,
                credentials: 'same-origin'
            });
            if (!r.ok) throw new Error('HTTP ' + r.status);
            const j = await r.json();
            const libros = j.libros || [];
            cache.set(clave, libros);
            // Solo pintar si el texto no ha cambiado mientras llegaba la respuesta
            if (input.value.trim().toLowerCase() === clave) pintar(libros);
        } catch (err) {
            if (err.name !== 'AbortError') cerrar();
        }
    }

    input.addEventListener('input', function () {
        clearTimeout(temporizador);
        const q = input.value.trim();
        if (q.length < MIN_CARACTERES) {
            if (controlador) controlador.abort();
            cerrar();
            return;
        }
        temporizador = setTimeout(() => pedir(q), ESPERA_MS);
    });

    input.addEventListener('keydown', function (e) {
        const items = caja.querySelectorAll('.bs-sug');
        if (caja.hidden || !items.length) return;

        if (e.key === 'ArrowDown') {
            e.preventDefault();
            marcar((activo + 1) % items.length);
        } else if (e.key === 'ArrowUp') {
            e.preventDefault();
            marcar((activo - 1 + items.length) % items.length);
        } else if (e.key === 'Enter' && activo >= 0) {
            e.preventDefault();
            items[activo].click();
        } else if (e.key === 'Escape') {
            cerrar();
        }
    });

    // Cerrar al tocar fuera del buscador
    document.addEventListener('click', function (e) {
        if (!e.target.closest('.bs-input-wrap')) cerrar();
    });

    // Volver a mostrar las sugerencias al enfocar si ya hay texto cacheado
    input.addEventListener('focus', function () {
        const q = input.value.trim().toLowerCase();
        if (cache.has(q)) pintar(cache.get(q));
    });
})();
</script>

<script>
// Botones de estado (Leído / TBR)
(function () {
    const CSRF = <?= json_encode($csrfEstado) ?>;

    document.addEventListener('click', async function (e) {
        const btn = e.target.closest('.bs-est');
        if (!btn) return;
        if (btn.disabled || btn.classList.contains('activo')) return; // ya está en ese estado

        const caja = btn.closest('.bs-acciones');
        const botones = caja.querySelectorAll('.bs-est');
        const textoOriginal = btn.innerHTML;

        botones.forEach(b => b.disabled = true);
        btn.textContent = 'Guardando…';

        const datos = new FormData();
        datos.append('csrf', CSRF);
        datos.append('estado', btn.dataset.estado);
        datos.append('libro_id', caja.dataset.libroId);
        datos.append('titulo', caja.dataset.titulo);
        datos.append('autor', caja.dataset.autor);
        datos.append('portada', caja.dataset.portada);

        try {
            const r = await fetch('buscar_estado.php', { method: 'POST', body: datos, credentials: 'same-origin' });
            const j = await r.json().catch(() => null);
            if (!r.ok || !j || !j.ok) throw new Error((j && j.error) || 'No se pudo guardar el libro.');

            botones.forEach(b => {
                const activo = b.dataset.estado === btn.dataset.estado;
                b.classList.toggle('activo', activo);
                b.setAttribute('aria-pressed', activo ? 'true' : 'false');
            });
            caja.dataset.propio = '1';   // ya está en la biblioteca
            const insignia = caja.querySelector('.bs-estado');
            if (insignia) insignia.remove();
        } catch (err) {
            alert(err.message || 'No se pudo guardar el libro.');
        } finally {
            btn.innerHTML = textoOriginal;
            botones.forEach(b => b.disabled = false);
        }
    });
})();
</script>

<script>
// Añadir a una lista desde los resultados
(function () {
    const CSRF_ESTADO = <?= json_encode($csrfEstado) ?>;
    const CSRF_LISTAS = <?= json_encode($csrfListas) ?>;

    document.addEventListener('click', async function (e) {
        const b = e.target.closest('.bs-lista');
        if (!b || b.disabled) return;
        if (b.classList.contains('activo')) {
            alert('Este libro ya está en la lista «' + b.dataset.nombre + '». Para quitarlo, hazlo desde su ficha o desde tu perfil.');
            return;
        }

        const caja = b.closest('.bs-acciones');
        const nombre = b.dataset.nombre;
        b.disabled = true;
        b.textContent = 'Guardando…';

        try {
            // Si el libro aún no está en tu biblioteca, se guarda con el estado oculto 'lista'
            if (caja.dataset.propio !== '1') {
                const d = new FormData();
                d.append('csrf', CSRF_ESTADO);
                d.append('estado', 'lista');
                d.append('libro_id', caja.dataset.libroId);
                d.append('titulo', caja.dataset.titulo);
                d.append('autor', caja.dataset.autor);
                d.append('portada', caja.dataset.portada);
                const r = await fetch('buscar_estado.php', { method: 'POST', body: d, credentials: 'same-origin' });
                const j = await r.json().catch(() => null);
                if (!r.ok || !j || !j.ok) throw new Error((j && j.error) || 'No se pudo guardar el libro.');
                caja.dataset.propio = '1';
            }

            const f = new FormData();
            f.append('ajax', '1');
            f.append('csrf', CSRF_LISTAS);
            f.append('lista_accion', 'anadir');
            f.append('lista_id', b.dataset.listaId);
            f.append('libro_ref', caja.dataset.libroId);
            f.append('titulo', caja.dataset.titulo);
            const r2 = await fetch('listas_accion.php', { method: 'POST', body: f, credentials: 'same-origin' });
            const j2 = await r2.json().catch(() => null);
            if (!j2 || !j2.ok) throw new Error((j2 && j2.msg) || 'No se pudo añadir a la lista.');

            b.classList.add('activo');
            b.textContent = '✓ ' + nombre;
        } catch (err) {
            alert(err.message);
            b.textContent = '＋ ' + nombre;
        } finally {
            b.disabled = false;
        }
    });
})();
</script>

<script src="/Reads/public/scanner_isbn.js?v=<?= @filemtime(__DIR__ . '/scanner_isbn.js') ?>" defer></script>
</body>
</html>