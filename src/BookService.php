<?php
require_once __DIR__ . '/Rendimiento.php';

class BookService {
    private function apiKey(): string {
        static $clave = null;
        if ($clave !== null) return $clave;

        if (function_exists('config')) {
            $clave = trim((string)config('google_books_key', ''));
            if ($clave !== '') return $clave;
        }
        // Respaldo opcional: archivo local con la clave
        $archivo = __DIR__ . '/config_local.php';
        $cfg = is_file($archivo) ? include $archivo : [];
        return $clave = trim((string)($cfg['google_books_key'] ?? ''));
    }

    // Devuelve el ISBN limpio (sin guiones ni espacios) o null si no lo es
    private function normalizarIsbn(string $q): ?string {
        $s = preg_replace('/[\s-]/', '', $q);
        return preg_match('/^(97[89]\d{10}|\d{9}[\dXx])$/', $s) ? strtoupper($s) : null;
    }

    // Buscar libros por título o autor usando Google Books y Open Library
    public function buscarLibros($query) {

        $isbn = $this->normalizarIsbn((string)$query);
        $queryUrl = urlencode($isbn ? 'isbn:' . $isbn : $query);
        $key = $this->apiKey();

        // Google Books
        $urlGoogle = "https://www.googleapis.com/books/v1/volumes?q={$queryUrl}&maxResults=20&printType=books"
                   . ($key !== '' ? "&key=" . urlencode($key) : '');
        $google = $this->curlGet($urlGoogle);

        $resultados = [];

        if ($google && isset($google["items"]) && is_array($google["items"])) {

            foreach ($google["items"] as $item) {
                $info = $item["volumeInfo"] ?? [];

                // Normalizar URL de portada de Google
                $portada = $info["imageLinks"]["thumbnail"] ?? $info["imageLinks"]["smallThumbnail"] ?? "";
                if (!empty($portada)) {
                    $portada = str_replace("http://", "https://", $portada);
                } else {
                    $portada = "/Reads/img/default_cover.jpg";
                }

                $resultados[] = [
                    "id" => $item["id"],
                    "titulo" => $info["title"] ?? "Sin título",
                    "autor" => isset($info["authors"]) ? implode(", ", $info["authors"]) : "Autor desconocido",
                    "anio" => $info["publishedDate"] ?? "Desconocido",
                    "descripcion" => $info["description"] ?? "Sin descripción disponible.",
                    "portada" => $portada,
                    "paginas_totales" => $info["pageCount"] ?? 0
                ];
            }

            return $resultados;
        }

        // Open Library Fallback
        $urlOL = $isbn
            ? "https://openlibrary.org/search.json?isbn=" . urlencode($isbn)
            : "https://openlibrary.org/search.json?q=" . urlencode($query);
        $ol = $this->curlGet($urlOL);

        if ($ol && isset($ol["docs"]) && is_array($ol["docs"])) {

            foreach ($ol["docs"] as $doc) {

                $coverId = $doc["cover_i"] ?? null;
                $portada = $coverId ? "https://covers.openlibrary.org/b/id/{$coverId}-L.jpg" : "/Reads/img/default_cover.jpg";

                $resultados[] = [
                    "id" => str_replace("/works/", "", $doc["key"] ?? ""),
                    "titulo" => $doc["title"] ?? "Sin título",
                    "autor" => isset($doc["author_name"]) ? implode(", ", $doc["author_name"]) : "Autor desconocido",
                    "anio" => $doc["first_publish_year"] ?? "Desconocido",
                    "descripcion" => "",
                    "portada" => $portada,
                    "paginas_totales" => $doc["number_of_pages"] ?? 0
                ];
            }

            return $resultados;
        }

        return [];
    }

    // Versión ligera para el desplegable de sugerencias: pocos datos, tiempos cortos, sin reintentos
    public function sugerirLibros(string $query, int $max = 6): array {
        $isbn = $this->normalizarIsbn($query);
        $q    = urlencode($isbn ? 'isbn:' . $isbn : $query);
        $key  = $this->apiKey();

        // Solo los campos que necesitamos 
        $campos = 'items(id,volumeInfo(title,authors,imageLinks(smallThumbnail,thumbnail)))';
        $url = "https://www.googleapis.com/books/v1/volumes?q={$q}&maxResults=12&printType=books"
             . "&fields=" . urlencode($campos)
             . ($key !== '' ? "&key=" . urlencode($key) : '');

        $salida = [];
        $vistos = [];
        $google = $this->curlGetRapido($url);

        if ($google && !empty($google['items']) && is_array($google['items'])) {
            foreach ($google['items'] as $item) {
                $info   = $item['volumeInfo'] ?? [];
                $titulo = (string)($info['title'] ?? '');
                if ($titulo === '' || empty($item['id'])) continue;

                $autor = isset($info['authors']) ? implode(', ', $info['authors']) : '';

                // Quitar ediciones repetidas del mismo libro
                $clave = preg_replace('/[^\p{L}\p{N}]+/u', ' ', mb_strtolower($titulo . '|' . ($info['authors'][0] ?? '')));
                if (isset($vistos[$clave])) continue;
                $vistos[$clave] = true;

                $portada = $info['imageLinks']['thumbnail'] ?? $info['imageLinks']['smallThumbnail'] ?? '';
                $portada = $portada ? str_replace('http://', 'https://', $portada) : '';

                $salida[] = [
                    'id'      => (string)$item['id'],
                    'titulo'  => $titulo,
                    'autor'   => $autor,
                    'portada' => $portada,
                ];
                if (count($salida) >= $max) break;
            }
            if ($salida) return $salida;
        }

        // Respaldo: Open Library 
        $urlOL = $isbn
            ? "https://openlibrary.org/search.json?isbn=" . urlencode($isbn)
            : "https://openlibrary.org/search.json?q=" . urlencode($query);
        $urlOL .= "&fields=key,title,author_name,cover_i&limit=10";

        $ol = $this->curlGetRapido($urlOL);
        if ($ol && !empty($ol['docs']) && is_array($ol['docs'])) {
            foreach ($ol['docs'] as $doc) {
                $titulo = (string)($doc['title'] ?? '');
                if ($titulo === '' || empty($doc['key'])) continue;

                $clave = preg_replace('/[^\p{L}\p{N}]+/u', ' ', mb_strtolower($titulo . '|' . ($doc['author_name'][0] ?? '')));
                if (isset($vistos[$clave])) continue;
                $vistos[$clave] = true;

                $salida[] = [
                    'id'      => str_replace('/works/', '', $doc['key']),
                    'titulo'  => $titulo,
                    'autor'   => isset($doc['author_name']) ? implode(', ', $doc['author_name']) : '',
                    'portada' => !empty($doc['cover_i']) ? "https://covers.openlibrary.org/b/id/{$doc['cover_i']}-M.jpg" : '',
                ];
                if (count($salida) >= $max) break;
            }
        }
        return $salida;
    }

    // GET rápido: conexión máx. 2 s, total máx. 4 s, respuesta comprimida y sin reintentos
    private function curlGetRapido(string $url, int $timeout = 4) {
        $curl = curl_init();
        curl_setopt_array($curl, [
            CURLOPT_URL            => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 2,
            CURLOPT_TIMEOUT        => $timeout,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_ENCODING       => '',   
            CURLOPT_USERAGENT      => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36',
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => false,
            CURLOPT_HTTP_VERSION   => CURL_HTTP_VERSION_1_1,
        ]);
        $response = Rendimiento::exec($curl, $url);
        $codigo   = (int)curl_getinfo($curl, CURLINFO_HTTP_CODE);
        curl_close($curl);

        return ($response !== false && $codigo >= 200 && $codigo < 300) ? json_decode($response, true) : null;
    }

    // Pasa los datos de un volumen de Google Books al formato que usa la app
    private function volumenGoogleANormal(array $info): array {
        $images = $info["imageLinks"] ?? [];
        $portada = $images["extraLarge"] ?? $images["large"] ?? $images["medium"] ?? $images["thumbnail"] ?? $images["smallThumbnail"] ?? "";

        if (!empty($portada)) {
            // Forzar HTTPS
            $portada = str_replace("http://", "https://", $portada);
        } else {
            // Placeholder alternativo estable
            $portada = "https://placehold.co/350x500/e2e8f0/1e293b?text=Sin+Portada";
        }

        return [
            "title" => $info["title"] ?? "Sin título",
            "author_name" => $info["authors"] ?? ["Autor desconocido"],
            "portada" => $portada,
            "description" => $info["description"] ?? "Sin descripción disponible.",
            "number_of_pages" => $info["pageCount"] ?? 0
        ];
    }

    // Libro a partir de su ISBN: UNA búsqueda en Google Books y, si no, UNA en Open Library.
    private function obtenerPorIsbn(string $isbn, string $key) {
        $urlGoogle = "https://www.googleapis.com/books/v1/volumes?q=" . urlencode('isbn:' . $isbn) . "&maxResults=1"
                   . ($key !== '' ? "&key=" . urlencode($key) : '');
        $google = $this->curlGet($urlGoogle);
        if ($google && !empty($google["items"][0]["volumeInfo"])) {
            return $this->volumenGoogleANormal($google["items"][0]["volumeInfo"]);
        }

        $ol = $this->curlGet("https://openlibrary.org/search.json?isbn=" . urlencode($isbn)
            . "&fields=key,title,author_name,cover_i,number_of_pages_median&limit=1");
        if ($ol && !empty($ol["docs"][0]["title"])) {
            $d = $ol["docs"][0];
            $covers = !empty($d["cover_i"]) ? [(int)$d["cover_i"]] : [];
            return [
                "title" => $d["title"],
                "author_name" => !empty($d["author_name"]) ? $d["author_name"] : ["Autor desconocido"],
                "covers" => $covers,
                "portada" => $covers ? "https://covers.openlibrary.org/b/id/" . $covers[0] . "-L.jpg"
                                     : "https://placehold.co/350x500/e2e8f0/1e293b?text=Sin+Portada",
                "description" => "",
                "number_of_pages" => (int)($d["number_of_pages_median"] ?? 0)
            ];
        }
        return null;
    }

    // Obtener detalles de un libro: por ISBN, por id de Google Books, o por id de Open Library 
    public function obtenerLibro($id) {

        $key = $this->apiKey();
        $id = (string)$id;

        // El id es un ISBN
        $isbn = $this->normalizarIsbn($id);
        if ($isbn) return $this->obtenerPorIsbn($isbn, $key);

        $esOpenLibrary = (substr($id, 0, 7) === "/works/" || substr($id, 0, 2) === "OL");

        // GOOGLE BOOKS (directo por ID)
        if (!$esOpenLibrary) {
            $urlGoogle = "https://www.googleapis.com/books/v1/volumes/" . urlencode($id)
                       . ($key !== '' ? "?key=" . urlencode($key) : '');
            $google = $this->curlGet($urlGoogle);

            if ($google && isset($google["volumeInfo"])) {
                return $this->volumenGoogleANormal($google["volumeInfo"]);
            }
            return null;   
        }

        // OPEN LIBRARY
        $idOL = str_replace("/works/", "", $id);
        $urlOL = "https://openlibrary.org/works/{$idOL}.json";
        $ol = $this->curlGet($urlOL);

        if ($ol && is_array($ol) && !isset($ol["error"]) && isset($ol["title"])) {

            $nombreAutor = "Autor desconocido";
            if (isset($ol["authors"][0]["author"]["key"])) {
                $authorKey = $ol["authors"][0]["author"]["key"];
                $authorData = $this->curlGet("https://openlibrary.org{$authorKey}.json");
                if ($authorData && isset($authorData["name"])) {
                    $nombreAutor = $authorData["name"];
                }
            }

            $desc = "";
            if (isset($ol["description"])) {
                $desc = is_array($ol["description"]) ? ($ol["description"]["value"] ?? "") : $ol["description"];
            }

            $covers = $ol["covers"] ?? [];
            $portada = "https://placehold.co/350x500/e2e8f0/1e293b?text=Sin+Portada";
            if (!empty($covers) && is_array($covers) && isset($covers[0]) && $covers[0] > 0) {
                $portada = "https://covers.openlibrary.org/b/id/" . $covers[0] . "-L.jpg";
            }

            return [
                "title" => $ol["title"],
                "author_name" => [$nombreAutor],
                "covers" => $covers,
                "portada" => $portada,
                "description" => $desc,
                "number_of_pages" => $ol["number_of_pages"] ?? 0
            ];
        }

        return null;
    }

    // Términos de búsqueda (subject de Google Books) por género
    private function terminosGenero(string $genero): array {
        static $t = [
            'Romance'          => ['romance'],
            'Fantasía'         => ['fantasy'],
            'Thriller'         => ['thriller', 'suspense'],
            'Ciencia ficción'  => ['science fiction'],
            'Novela histórica' => ['historical fiction', 'historical'],
            'Young adult'      => ['young adult fiction'],
            'Terror'           => ['horror'],
            'Misterio'         => ['mystery', 'detective'],
            'Clásicos'         => ['classics', 'literary collections'],
            'Ensayo'           => ['essays', 'philosophy'],
        ];
        return $t[$genero] ?? [];
    }

    // Varias peticiones GET: en paralelo si el hosting lo permite, una a una si no
    private function multiGet(array $urls, int $timeout = 8): array {
        $paraleloOk = function_exists('curl_multi_init')
                   && function_exists('curl_multi_exec')
                   && function_exists('curl_multi_add_handle')
                   && function_exists('curl_multi_select')
                   && function_exists('curl_multi_getcontent');

        // Respaldo secuencial (InfinityFree bloquea curl_multi_*)
        if (!$paraleloOk) {
            $salida = [];
            $inicio = microtime(true);
            foreach ($urls as $u) {
                if (microtime(true) - $inicio > 20) break; // no pasarse de tiempo
                $j = $this->curlGet($u);
                if (is_array($j) && !empty($j['items'])) $salida[] = $j;
                if (count($salida) >= 3) break;
            }
            return $salida;
        }

        $mh = curl_multi_init();
        $hs = [];
        foreach ($urls as $i => $url) {
            $ch = curl_init();
            curl_setopt_array($ch, [
                CURLOPT_URL            => $url,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT => 4,
                CURLOPT_TIMEOUT        => $timeout,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_ENCODING       => '',
                CURLOPT_USERAGENT      => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36',
                CURLOPT_SSL_VERIFYPEER => false,
                CURLOPT_SSL_VERIFYHOST => false,
                CURLOPT_HTTP_VERSION   => CURL_HTTP_VERSION_1_1,
            ]);
            curl_multi_add_handle($mh, $ch);
            $hs[$i] = $ch;
        }

        do {
            $estado = curl_multi_exec($mh, $corriendo);
            if ($corriendo) curl_multi_select($mh, 1.0);
        } while ($corriendo && $estado === CURLM_OK);

        $salida = [];
        foreach ($hs as $i => $ch) {
            $codigo = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $cuerpo = curl_multi_getcontent($ch);
            if ($cuerpo && $codigo >= 200 && $codigo < 300) {
                $j = json_decode($cuerpo, true);
                if (is_array($j)) $salida[] = $j;
            }
            curl_multi_remove_handle($mh, $ch);
            curl_close($ch);
        }
        curl_multi_close($mh);
        return $salida;
    }

    // Libros de un género. Prioriza libros ACTUALES usando Open Library (filtra por año de primera publicación).
    // Google Books solo se usa como complemento, porque su fecha es la de la edición (los clásicos reeditados parecen nuevos).
    public function buscarPorGenero(string $genero, int $max = 24, int $aniosAtras = 8): array {
        $terminos = $this->terminosGenero($genero);
        if (!$terminos) return [];

        $actual  = (int)date('Y');
        $moderno = ($genero !== 'Clásicos'); // los clásicos no se filtran por año
        $minimo  = (int)($max / 2);

        // Caché de 6 h del lote descargado
        $dir = __DIR__ . '/../cache';
        if (!is_dir($dir)) @mkdir($dir, 0755, true);
        if (!is_writable($dir)) $dir = sys_get_temp_dir();
        $archivo = $dir . '/gen4_' . md5($genero) . '.json';

        $pool = null;
        if (is_file($archivo) && filemtime($archivo) > time() - 6 * 3600) {
            $pool = json_decode((string)file_get_contents($archivo), true);
        }

        if (!is_array($pool) || count($pool) < 10) {
            $pool   = [];
            $inicio = microtime(true);

            $clave = function (string $titulo, string $autor): string {
                return preg_replace('/[^\p{L}\p{N}]+/u', ' ', mb_strtolower($titulo . '|' . $autor, 'UTF-8'));
            };

            // 1) Open Library: libros publicados por primera vez en los últimos años
            $desde = $moderno ? ($actual - $aniosAtras) : 1800;
            $consultas = [];
            foreach ($terminos as $term) {
                $base = 'subject:"' . $term . '" AND first_publish_year:[' . $desde . ' TO ' . ($actual + 1) . ']';
                $consultas[] = $base . ' AND language:spa'; // primero en español
                $consultas[] = $base;                       // luego cualquier idioma
            }

            foreach ($consultas as $q) {
                if (microtime(true) - $inicio > 20) break;
                $url = 'https://openlibrary.org/search.json?' . http_build_query([
                    'q'      => $q,
                    'sort'   => 'editions', // los más populares dentro de ese rango de años
                    'limit'  => 40,
                    'fields' => 'key,title,author_name,cover_i,first_publish_year',
                ]);
                $ol = $this->curlGetRapido($url, 8);

                foreach ($ol['docs'] ?? [] as $d) {
                    $titulo = trim((string)($d['title'] ?? ''));
                    if ($titulo === '' || empty($d['cover_i']) || empty($d['key'])) continue;
                    $autor = isset($d['author_name']) ? implode(', ', array_slice($d['author_name'], 0, 3)) : 'Autor desconocido';
                    $k = $clave($titulo, $d['author_name'][0] ?? '');
                    if (isset($pool[$k])) continue;

                    $pool[$k] = [
                        'id'              => str_replace('/works/', '', $d['key']),
                        'titulo'          => $titulo,
                        'autor'           => $autor,
                        'anio'            => !empty($d['first_publish_year']) ? (string)$d['first_publish_year'] : '',
                        'descripcion'     => '',
                        'portada'         => "https://covers.openlibrary.org/b/id/{$d['cover_i']}-M.jpg",
                        'paginas_totales' => 0,
                    ];
                }
                if (count($pool) >= $max * 2) break;
            }

            // 2) Google Books como complemento, solo si Open Library ha dado pocos
            if (count($pool) < $minimo) {
                $key    = $this->apiKey();
                $campos = 'items(id,volumeInfo(title,authors,publishedDate,description,imageLinks(thumbnail,smallThumbnail)))';

                $urls = [];
                foreach ($terminos as $term) {
                    foreach ([true, false] as $soloEs) {
                        $p = [
                            'q'          => 'subject:"' . $term . '"',
                            'maxResults' => 40,
                            'printType'  => 'books',
                            'fields'     => $campos,
                        ];
                        if ($soloEs) $p['langRestrict'] = 'es';
                        if ($key !== '') $p['key'] = $key;
                        $urls[] = 'https://www.googleapis.com/books/v1/volumes?' . http_build_query($p);
                    }
                }

                foreach ($this->multiGet($urls) as $json) {
                    foreach ($json['items'] ?? [] as $item) {
                        $vol    = $item['volumeInfo'] ?? [];
                        $titulo = trim((string)($vol['title'] ?? ''));
                        $img    = $vol['imageLinks']['thumbnail'] ?? ($vol['imageLinks']['smallThumbnail'] ?? '');
                        if ($titulo === '' || $img === '' || empty($item['id'])) continue;

                        $anio = (int)substr((string)($vol['publishedDate'] ?? ''), 0, 4);
                        $k = $clave($titulo, $vol['authors'][0] ?? '');
                        if (isset($pool[$k])) continue;

                        $pool[$k] = [
                            'id'              => (string)$item['id'],
                            'titulo'          => $titulo,
                            'autor'           => isset($vol['authors']) ? implode(', ', $vol['authors']) : 'Autor desconocido',
                            'anio'            => $anio > 0 ? (string)$anio : '',
                            'descripcion'     => (string)($vol['description'] ?? ''),
                            'portada'         => str_replace('http://', 'https://', $img),
                            'paginas_totales' => 0,
                        ];
                    }
                }
            }

            $pool = array_values($pool);

            // Solo se guarda si la descarga ha sido buena
            if (count($pool) >= 10) @file_put_contents($archivo, json_encode($pool));
        }

        // Filtro por año al leer (solo géneros modernos). No se rellena con libros antiguos.
        if ($moderno) {
            $sel = [];
            foreach ([$aniosAtras, $aniosAtras + 4] as $atras) {
                $sel = array_values(array_filter($pool, function ($l) use ($actual, $atras) {
                    $a = (int)$l['anio'];
                    return $a >= $actual - $atras && $a <= $actual + 1;
                }));
                if (count($sel) >= $minimo) break;
            }
            if (!$sel) $sel = $pool; // último recurso: mejor algo que nada
        } else {
            $sel = $pool;
        }

        shuffle($sel); // un poco de todo en cada visita
        return array_slice($sel, 0, $max);
    }

    // Géneros en español => subject de Google Books
    public static function generosExplorar(): array {
        return [
            'Romance'          => 'romance',
            'Fantasía'         => 'fantasy',
            'Thriller'         => 'thriller',
            'Ciencia ficción'  => 'science fiction',
            'Novela histórica' => 'historical fiction',
            'Young adult'      => 'young adult fiction',
            'Terror'           => 'horror',
            'Misterio'         => 'mystery',
            'Clásicos'         => 'classics',
            'Ensayo'           => 'essays',
        ];
    }

    // Hacer petición GET con cURL y decodificar JSON 
    private function curlGet($url) {
        for ($intento = 1; $intento <= 2; $intento++) {
            $curl = curl_init();
            curl_setopt_array($curl, [
                CURLOPT_URL => $url,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT => 4,
                CURLOPT_TIMEOUT => 8,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_USERAGENT => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36',
                CURLOPT_SSL_VERIFYPEER => false,
                CURLOPT_SSL_VERIFYHOST => false,
                CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1
            ]);

            $response = Rendimiento::exec($curl, $url);
            $codigo = (int)curl_getinfo($curl, CURLINFO_HTTP_CODE);
            curl_close($curl);

            $reintentar = ($response === false || $codigo >= 500);
            if (!$reintentar || $intento === 2) {
                return $response ? json_decode($response, true) : null;
            }
            usleep(400000);
        }
        return null;
    }
}