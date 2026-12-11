<?php
require_once __DIR__ . '/../config/config.php';

class PortadasVerificadas {

    const UMBRAL_TITULO = 88;

    public static int $limitado = 0;
    public static int $errores  = 0;


    private static function sinAcentos(string $s): string {
        return strtr(mb_strtolower($s, 'UTF-8'), [
            'á'=>'a','à'=>'a','â'=>'a','ä'=>'a','é'=>'e','è'=>'e','ê'=>'e','ë'=>'e',
            'í'=>'i','ì'=>'i','î'=>'i','ï'=>'i','ó'=>'o','ò'=>'o','ô'=>'o','ö'=>'o',
            'ú'=>'u','ù'=>'u','û'=>'u','ü'=>'u','ñ'=>'n','ç'=>'c',
        ]);
    }

    private static function limpiar(string $s): string {
        $s = preg_replace('/[^a-z0-9]+/', ' ', self::sinAcentos($s));
        return trim(preg_replace('/\s+/', ' ', $s));
    }

    public static function normalizar(string $titulo): string {
        $t = preg_replace('/\s*[\(\[\{].*?[\)\]\}]\s*/u', ' ', $titulo);
        $partes = preg_split('/\s*:\s*|\s+[-–—]\s+/u', $t);
        $t = self::limpiar($partes[0] ?? $t);
        return preg_replace('/^(el|la|los|las|un|una|the|a|an)\s+/', '', $t);
    }

    private static function tokens(string $s): array {
        return array_values(array_filter(explode(' ', self::limpiar($s)), fn($w) => strlen($w) >= 2));
    }

    public static function esIsbn(string $v): bool {
        return (bool)preg_match('/^(\d{9}[\dXx]|\d{13})$/', $v);
    }

    /*  Comparación */

    public static function autorCoincide(string $autoresLibro, array $autoresCandidato): ?bool {
        $nombres = array_values(array_filter(array_map('trim', preg_split('/[,;&]/u', $autoresLibro))));
        $candidato = [];
        foreach ($autoresCandidato as $a) $candidato = array_merge($candidato, self::tokens((string)$a));
        $candidato = array_unique($candidato);

        if ($nombres === [] || $candidato === [] || stripos($autoresLibro, 'desconocido') !== false) return null;

        $solapados = 0;
        foreach ($nombres as $nombre) {
            $t = self::tokens($nombre);
            if (!$t) continue;
            if (in_array(end($t), $candidato, true)) return true;
            $solapados += count(array_intersect($t, $candidato));
        }
        return $solapados >= 2;
    }

    public static function puntosTitulo(string $tituloLibro, string $tituloCandidato): int {
        $a = self::normalizar($tituloLibro);
        $b = self::normalizar($tituloCandidato);
        if ($a === '' || $b === '') return 0;
        if ($a === $b) return 100;

        similar_text($a, $b, $pct);
        $p = (int)round($pct);

        preg_match_all('/\d+/', $a, $na);
        preg_match_all('/\d+/', $b, $nb);
        if (array_diff($na[0], $nb[0]) || array_diff($nb[0], $na[0])) $p -= 30;

        return max(0, min(99, $p));
    }

    public static function coincide(string $tLibro, string $aLibro, string $tCand, array $aCand): array {
        $pt = self::puntosTitulo($tLibro, $tCand);
        $au = self::autorCoincide($aLibro, $aCand);
        $ok = $pt >= self::UMBRAL_TITULO && ($au === true || ($au === null && $pt === 100));
        return ['ok' => $ok, 'titulo' => $pt, 'autor' => $au];
    }

    /*   Red */
    private static function json(string $url): ?array {
        usleep(150000);   // pequeña pausa para no saturar a los servidores

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT        => 8,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_USERAGENT      => 'ReadsApp/1.0 (' . (defined('APP_CONTACTO') ? APP_CONTACTO : 'contacto') . ')',
        ]);
        $resp = curl_exec($ch);
        $http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($http === 429) self::$limitado++;
        if ($resp === false || $http === 0 || $http >= 400) { self::$errores++; return null; }

        $d = json_decode($resp, true);
        return is_array($d) ? $d : null;
    }

    private static function claveGoogle(): string {
        return function_exists('config') ? (string)config('google_books_key', '') : '';
    }

    private static function urlGoogle(string $q, int $max = 10): string {
        $k = self::claveGoogle();
        return 'https://www.googleapis.com/books/v1/volumes?q=' . urlencode($q)
             . '&maxResults=' . $max . '&printType=books' . ($k !== '' ? '&key=' . urlencode($k) : '');
    }

    private static function portadaGoogle(array $vi): string {
        $img = $vi['imageLinks']['thumbnail'] ?? $vi['imageLinks']['smallThumbnail'] ?? '';
        if ($img === '') return '';
        return str_replace(['http://', '&edge=curl'], ['https://', ''], $img);
    }

    /* Buscar la portada correcta */
    public static function buscar(string $titulo, string $autores, string $isbn = ''): ?array {
        // 1) Esa edición, con título y autor comprobados
        $r = self::buscarExacto($titulo, $autores, $isbn);
        if ($r) return $r;

        // 2) Como Goodreads o StoryGraph: si esa edición no tiene imagen, la de otra edición de la misma obra
        if ($isbn !== '' && ($r = self::portadaDeOtrasEdiciones($isbn, $titulo, $autores))) return $r;

        // 3) Libro en español cuyo original está en inglés: se busca con el título traducido
        foreach (self::titulosAlternativos($titulo) as $alt) {
            $r = self::buscarExacto($alt, $autores, '');
            if ($r) { $r['fuente'] .= ' · título traducido'; return $r; }
        }
        return null;
    }

    private static function buscarExacto(string $titulo, string $autores, string $isbn = ''): ?array {
        $mejor = null;

        $tituloBusqueda = trim(str_replace('"', '', preg_replace('/\s*[\(\[\{].*?[\)\]\}]\s*/u', ' ', $titulo)));
        $nombres = array_values(array_filter(array_map('trim', preg_split('/[,;&]/u', $autores))));
        $primerAutor = $nombres[0] ?? '';
        if (stripos($primerAutor, 'desconocido') !== false) $primerAutor = '';
        $primerAutor = str_replace('"', '', $primerAutor);
        $conIsbn = ($isbn !== '' && self::esIsbn($isbn));

        $considerar = function (array $c) use (&$mejor) {
            if ($mejor === null || $c['puntos'] > $mejor['puntos']) $mejor = $c;
        };
        $suficiente = function () use (&$mejor) {
            return $mejor !== null && $mejor['titulo'] === 100 && $mejor['autor_ok'] === true;
        };
        $nuevo = function (string $url, string $fuente, string $tEnc, array $aEnc, array $m, bool $porIsbn) {
            return [
                'url' => $url, 'fuente' => $fuente, 'titulo_enc' => $tEnc, 'autores_enc' => implode(', ', $aEnc),
                'titulo' => $m['titulo'], 'autor_ok' => $m['autor'],
                'puntos' => $m['titulo'] + ($m['autor'] === true ? 40 : 0) + ($porIsbn ? 30 : 0),
            ];
        };

        //  0) Portada directa por ISBN
        if ($conIsbn) {
            $urlDirecta = 'https://covers.openlibrary.org/b/isbn/' . strtoupper($isbn) . '-L.jpg?default=false';
            $bytes = self::descargar($urlDirecta);
            $info  = $bytes ? @getimagesizefromstring($bytes) : false;
            if ($info && $info[0] >= 100 && $info[1] >= 150) {
                return [
                    'url' => $urlDirecta, 'fuente' => 'Open Library (ISBN)',
                    'titulo_enc' => $titulo, 'autores_enc' => $autores,
                    'titulo' => 100, 'autor_ok' => true, 'puntos' => 999,
                ];
            }
        }

        //  1) Open Library
        $deOL = function (?array $json, bool $porIsbn) use ($titulo, $autores, $considerar, $nuevo) {
            foreach (($json['docs'] ?? []) as $d) {
                if (empty($d['cover_i'])) continue;
                $m = self::coincide($titulo, $autores, (string)($d['title'] ?? ''), (array)($d['author_name'] ?? []));
                if (!$m['ok']) continue;
                $considerar($nuevo(
                    'https://covers.openlibrary.org/b/id/' . (int)$d['cover_i'] . '-L.jpg', 'Open Library',
                    (string)($d['title'] ?? ''), (array)($d['author_name'] ?? []), $m, $porIsbn
                ));
            }
        };
        if ($conIsbn) {
            $deOL(self::json('https://openlibrary.org/search.json?' . http_build_query(['isbn' => $isbn, 'limit' => 5, 'fields' => 'title,author_name,cover_i'])), true);
        }
        if (!$suficiente()) {
            $p = ['title' => $tituloBusqueda, 'limit' => 10, 'fields' => 'title,author_name,cover_i'];
            if ($primerAutor !== '') $p['author'] = $primerAutor;
            $deOL(self::json('https://openlibrary.org/search.json?' . http_build_query($p)), false);
        }

        //  2) Apple Books
        if (!$suficiente()) {
            foreach (['es', 'us'] as $pais) {
                $json = self::json('https://itunes.apple.com/search?' . http_build_query([
                    'term' => trim($tituloBusqueda . ' ' . $primerAutor), 'entity' => 'ebook', 'country' => $pais, 'limit' => 10,
                ]));
                foreach (($json['results'] ?? []) as $r) {
                    if (empty($r['artworkUrl100'])) continue;
                    $aEnc = [(string)($r['artistName'] ?? '')];
                    $m = self::coincide($titulo, $autores, (string)($r['trackName'] ?? ''), $aEnc);
                    if (!$m['ok']) continue;
                    $considerar($nuevo(
                        str_replace('100x100bb', '600x600bb', $r['artworkUrl100']), 'Apple Books',
                        (string)($r['trackName'] ?? ''), $aEnc, $m, false
                    ));
                }
                if ($suficiente()) break;
            }
        }

        //  3) Google Books
        $deGoogle = function (?array $json, bool $porIsbn) use ($titulo, $autores, $considerar, $nuevo) {
            foreach (($json['items'] ?? []) as $it) {
                $vi  = $it['volumeInfo'] ?? [];
                $url = self::portadaGoogle($vi);
                if ($url === '') continue;
                $m = self::coincide($titulo, $autores, (string)($vi['title'] ?? ''), (array)($vi['authors'] ?? []));
                if (!$m['ok']) continue;
                $considerar($nuevo($url, 'Google Books', (string)($vi['title'] ?? ''), (array)($vi['authors'] ?? []), $m, $porIsbn));
            }
        };
        if (!$suficiente() && self::$limitado === 0) {
            if ($conIsbn) $deGoogle(self::json(self::urlGoogle('isbn:' . $isbn, 5)), true);
            if (!$suficiente() && self::$limitado === 0) {
                $q = 'intitle:"' . $tituloBusqueda . '"' . ($primerAutor !== '' ? ' inauthor:"' . $primerAutor . '"' : '');
                $deGoogle(self::json(self::urlGoogle($q)), false);
            }
        }

        return $mejor;
    }

    /* Comprobar la portada que ya tiene un libro - */
    public static function verificarActual(string $portada, string $titulo, string $autores): array {
        $p = trim($portada);

        if ($p === '' || strtolower($p) === 'sin portada' || stripos($p, 'default') !== false || stripos($p, 'placehold') !== false) {
            return ['estado' => 'sin_portada', 'detalle' => 'No tiene portada'];
        }
        if (!preg_match('~^https?://~i', $p)) {
            return ['estado' => 'propia', 'detalle' => 'Imagen guardada en tu servidor'];
        }

        // Google Books: la URL lleva el id del volumen, así que se puede ver de qué libro es
        if (stripos($p, 'books.google') !== false || stripos($p, 'googleusercontent') !== false) {
            if (preg_match('/[?&]id=([A-Za-z0-9_-]{6,20})/', $p, $m)) {
                $k = self::claveGoogle();
                $json = self::json('https://www.googleapis.com/books/v1/volumes/' . $m[1] . ($k !== '' ? '?key=' . urlencode($k) : ''));
                $vi = $json['volumeInfo'] ?? null;
                if ($vi) {
                    $r = self::coincide($titulo, $autores, (string)($vi['title'] ?? ''), (array)($vi['authors'] ?? []));
                    $de = '«' . ($vi['title'] ?? '?') . '»' . (!empty($vi['authors']) ? ' de ' . implode(', ', $vi['authors']) : '');
                    return ['estado' => $r['ok'] ? 'ok' : 'incorrecta', 'detalle' => 'La portada es de ' . $de];
                }
            }
            return ['estado' => 'desconocida', 'detalle' => 'No se pudo comprobar (Google)'];
        }

        // Open Library
        if (stripos($p, 'covers.openlibrary.org') !== false) {
            $q = null;
            if (preg_match('~/b/id/(\d+)~', $p, $m)) $q = 'cover_i:' . $m[1];
            elseif (preg_match('~/b/isbn/(\d{9}[\dXx]|\d{13})~', $p, $m)) $q = 'isbn:' . $m[1];

            if ($q) {
                $json = self::json('https://openlibrary.org/search.json?' . http_build_query(['q' => $q, 'fields' => 'title,author_name', 'limit' => 3]));
                $docs = $json['docs'] ?? [];
                foreach ($docs as $d) {
                    if (self::coincide($titulo, $autores, (string)($d['title'] ?? ''), (array)($d['author_name'] ?? []))['ok']) {
                        return ['estado' => 'ok', 'detalle' => 'Coincide con «' . ($d['title'] ?? '?') . '»'];
                    }
                }
                if ($docs) return ['estado' => 'incorrecta', 'detalle' => 'La portada es de «' . ($docs[0]['title'] ?? '?') . '»'];
            }
            return ['estado' => 'desconocida', 'detalle' => 'No se pudo comprobar (Open Library)'];
        }

        return ['estado' => 'desconocida', 'detalle' => 'Origen de la imagen no verificable'];
    }

    /* Comparar imágenes  */
    public static function descargar(string $url): ?string {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_FAILONERROR    => true,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT        => 10,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_USERAGENT      => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64)',
        ]);
        $r = curl_exec($ch);
        curl_close($ch);
        return ($r !== false && strlen($r) >= 1000) ? $r : null;
    }

    public static function huella(string $bytes): ?string {
        if (!function_exists('imagecreatefromstring')) return null;
        $img = @imagecreatefromstring($bytes);
        if (!$img) return null;

        $min = imagecreatetruecolor(9, 8);
        imagecopyresampled($min, $img, 0, 0, 0, 0, 9, 8, imagesx($img), imagesy($img));

        $gris = function (int $c): int {
            return (int)(0.299 * (($c >> 16) & 255) + 0.587 * (($c >> 8) & 255) + 0.114 * ($c & 255));
        };
        $bits = '';
        for ($y = 0; $y < 8; $y++) {
            for ($x = 0; $x < 8; $x++) {
                $bits .= ($gris(imagecolorat($min, $x, $y)) > $gris(imagecolorat($min, $x + 1, $y))) ? '1' : '0';
            }
        }
        imagedestroy($img);
        imagedestroy($min);
        return $bits;
    }

    public static function distancia(string $a, string $b): int {
        $d = 0;
        for ($i = 0; $i < 64; $i++) if ($a[$i] !== $b[$i]) $d++;
        return $d;
    }

    public static function candidatos(string $titulo, string $autores, int $max = 12): array {
        $res = [];
        $vistos = [];

        $tituloBusqueda = trim(str_replace('"', '', preg_replace('/\s*[\(\[\{].*?[\)\]\}]\s*/u', ' ', $titulo)));
        $nombres = array_values(array_filter(array_map('trim', preg_split('/[,;&]/u', $autores))));
        $primerAutor = $nombres[0] ?? '';
        if (stripos($primerAutor, 'desconocido') !== false) $primerAutor = '';
        $primerAutor = str_replace('"', '', $primerAutor);

        $agregar = function (string $url, string $fuente, string $tEnc, array $aEnc) use (&$res, &$vistos, $titulo, $autores) {
            if ($url === '' || isset($vistos[$url])) return;
            $pt = self::puntosTitulo($titulo, $tEnc);
            $au = self::autorCoincide($autores, $aEnc);
            if (!($au === true || ($au === null && $pt >= 60))) return;
            $vistos[$url] = true;
            $res[] = [
                'url' => $url, 'fuente' => $fuente, 'titulo_enc' => $tEnc,
                'autores_enc' => implode(', ', $aEnc), 'puntos' => $pt + ($au === true ? 40 : 0),
            ];
        };

        // Open Library: por título+autor y solo por autor
        $consultasOL = [['title' => $tituloBusqueda]];
        if ($primerAutor !== '') { $consultasOL[0]['author'] = $primerAutor; $consultasOL[] = ['author' => $primerAutor]; }
        foreach ($consultasOL as $q) {
            $json = self::json('https://openlibrary.org/search.json?' . http_build_query($q + ['limit' => 20, 'fields' => 'title,author_name,cover_i']));
            foreach (($json['docs'] ?? []) as $d) {
                if (empty($d['cover_i'])) continue;
                $agregar('https://covers.openlibrary.org/b/id/' . (int)$d['cover_i'] . '-L.jpg', 'Open Library',
                         (string)($d['title'] ?? ''), (array)($d['author_name'] ?? []));
            }
        }

        // Apple Books: título+autor y solo autor
        $terminos = [trim($tituloBusqueda . ' ' . $primerAutor)];
        if ($primerAutor !== '') $terminos[] = $primerAutor;
        foreach ($terminos as $term) {
            foreach (['es', 'us'] as $pais) {
                $json = self::json('https://itunes.apple.com/search?' . http_build_query(['term' => $term, 'entity' => 'ebook', 'country' => $pais, 'limit' => 20]));
                foreach (($json['results'] ?? []) as $r) {
                    if (empty($r['artworkUrl100'])) continue;
                    $agregar(str_replace('100x100bb', '600x600bb', $r['artworkUrl100']), 'Apple Books',
                             (string)($r['trackName'] ?? ''), [(string)($r['artistName'] ?? '')]);
                }
            }
        }

        // Google Books
        if (self::$limitado === 0) {
            $consultasG = [];
            if ($primerAutor !== '') {
                $consultasG[] = 'intitle:"' . $tituloBusqueda . '" inauthor:"' . $primerAutor . '"';
                $consultasG[] = 'inauthor:"' . $primerAutor . '"';
            } else {
                $consultasG[] = 'intitle:"' . $tituloBusqueda . '"';
            }
            foreach ($consultasG as $q) {
                if (self::$limitado > 0) break;
                $json = self::json(self::urlGoogle($q, 20));
                foreach (($json['items'] ?? []) as $it) {
                    $vi = $it['volumeInfo'] ?? [];
                    $agregar(self::portadaGoogle($vi), 'Google Books', (string)($vi['title'] ?? ''), (array)($vi['authors'] ?? []));
                }
            }
        }

        usort($res, fn($a, $b) => $b['puntos'] <=> $a['puntos']);
        return array_slice($res, 0, $max);
    }

    /*  Portadas directas por ISBN */
    public static function portadasPorIsbn(string $isbn): array {
        $isbn = strtoupper(preg_replace('/[^0-9X]/i', '', $isbn));
        if (!self::esIsbn($isbn)) return [];

        $fuentes = [
            'Open Library' => "https://covers.openlibrary.org/b/isbn/{$isbn}-L.jpg?default=false",
            'Google Books' => "https://books.google.com/books/content?vid=ISBN{$isbn}&printsec=frontcover&img=1&zoom=1",
        ];

        $res = [];
        foreach ($fuentes as $fuente => $url) {
            $bytes = self::descargar($url);
            if (!$bytes) continue;
            $info = @getimagesizefromstring($bytes);
            if (!$info || $info[0] < 100 || $info[1] < 150) continue;   // descarta placeholders diminutos
            $res[] = ['url' => $url, 'fuente' => $fuente, 'titulo_enc' => 'ISBN ' . $isbn, 'autores_enc' => '', 'puntos' => 0];
        }
        return $res;
    }

    /* Portadas directas */

    public static function urlsDirectas(string $libroId): array {
        $libroId = trim($libroId);
        $res = [];
        if (self::esIsbn($libroId)) {
            $isbn = strtoupper($libroId);
            $res[] = ['Open Library (ISBN)', "https://covers.openlibrary.org/b/isbn/{$isbn}-L.jpg?default=false", false];
            $res[] = ['Google Books (ISBN)', "https://books.google.com/books/content?vid=ISBN{$isbn}&printsec=frontcover&img=1&zoom=1", true];
            if ($i10 = self::isbn10($isbn)) {
                $res[] = ['Amazon (ISBN)', "https://m.media-amazon.com/images/P/{$i10}.01._SCLZZZZZZZ_.jpg", false];
            }
        } elseif (preg_match('/^[A-Za-z0-9_-]{12}$/', $libroId)) {
            $res[] = ['Google Books (id)', 'https://books.google.com/books/content?id=' . urlencode($libroId) . '&printsec=frontcover&img=1&zoom=1', true];
        }
        return $res;
    }

    /** Descarga muchas URLs a la vez. Devuelve clave => contenido (o null si falló).
     *  Si el servidor no permite curl_multi (InfinityFree), las descarga una a una. */
    public static function descargarVarias(array $urls, int $timeout = 12): array {
        if (!function_exists('curl_multi_exec')) {
            $res = [];
            foreach ($urls as $k => $u) $res[$k] = self::descargar($u);
            return $res;
        }

        $mh = curl_multi_init();
        $handles = [];
        foreach ($urls as $k => $u) {
            $ch = curl_init($u);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_FAILONERROR    => true,
                CURLOPT_CONNECTTIMEOUT => 4,
                CURLOPT_TIMEOUT        => $timeout,
                CURLOPT_SSL_VERIFYPEER => false,
                CURLOPT_USERAGENT      => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64)',
            ]);
            curl_multi_add_handle($mh, $ch);
            $handles[$k] = $ch;
        }

        do {
            $estado = curl_multi_exec($mh, $activos);
            if ($activos) curl_multi_select($mh, 1.0);
        } while ($activos && $estado === CURLM_OK);

        $res = [];
        foreach ($handles as $k => $ch) {
            $cuerpo = curl_multi_getcontent($ch);
            $res[$k] = (curl_errno($ch) === 0 && is_string($cuerpo) && strlen($cuerpo) >= 1000) ? $cuerpo : null;
            curl_multi_remove_handle($mh, $ch);
            curl_close($ch);
        }
        curl_multi_close($mh);
        return $res;
    }

    private static ?string $md5PlaceholderGoogle = null;
    private static bool $md5PlaceholderCargado = false;

    /** Google devuelve una imagen "no disponible" cuando no tiene la portada: se averigua cuál es pidiendo un ISBN que no existe */
    private static function md5PlaceholderGoogle(): ?string {
        if (self::$md5PlaceholderCargado) return self::$md5PlaceholderGoogle;
        self::$md5PlaceholderCargado = true;

        $cache = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'reads_gb_placeholder.md5';
        if (is_file($cache) && time() - filemtime($cache) < 30 * 86400) {
            $v = trim((string)@file_get_contents($cache));
            self::$md5PlaceholderGoogle = ($v === '-' || $v === '') ? null : $v;
            return self::$md5PlaceholderGoogle;
        }
        $bytes = self::descargar('https://books.google.com/books/content?vid=ISBN9780000000002&printsec=frontcover&img=1&zoom=1');
        self::$md5PlaceholderGoogle = $bytes ? md5($bytes) : null;
        @file_put_contents($cache, self::$md5PlaceholderGoogle ?? '-');
        return self::$md5PlaceholderGoogle;
    }

    public static function imagenValida(string $bytes, bool $esGoogle = false): bool {
        $info = @getimagesizefromstring($bytes);
        if (!$info || $info[0] < 100 || $info[1] < 150) return false;
        $proporcion = $info[1] / max(1, $info[0]);
        if ($proporcion < 1.2 || $proporcion > 2.0) return false;
        if ($esGoogle) {
            $ph = self::md5PlaceholderGoogle();
            if ($ph !== null && md5($bytes) === $ph) return false;
        }
        if (self::esPlaceholder($bytes)) return false;   // imágenes de relleno ya detectadas en tu servidor
        return true;
    }

    /**
     * Resuelve las portadas directas de varios libros.
     * Con curl_multi las descarga a la vez; sin él (InfinityFree) prueba las URLs de cada libro
     * en orden y se queda con la primera válida.
     * @param array $libros [['id' => 1, 'libro_id' => '978…'], …]
     * @return array id => ['bytes' => …, 'fuente' => …, 'url' => …] (solo los que se han encontrado)
     */
    public static function resolverDirectos(array $libros): array {
        if (!function_exists('curl_multi_exec')) {
            return self::resolverDirectosSecuencial($libros);
        }

        $trabajos = [];
        $porLibro = [];
        foreach ($libros as $l) {
            $id = (int)$l['id'];
            foreach (self::urlsDirectas((string)($l['libro_id'] ?? '')) as $n => [$fuente, $url, $esG]) {
                $clave = $id . '|' . $n;
                $trabajos[$clave] = $url;
                $porLibro[$id][] = [$clave, $fuente, $url, $esG];
            }
        }
        if (!$trabajos) return [];

        $bytes = self::descargarVarias($trabajos);
        $res = [];
        foreach ($porLibro as $id => $opciones) {
            foreach ($opciones as [$clave, $fuente, $url, $esG]) {
                $b = $bytes[$clave] ?? null;
                if ($b && self::imagenValida($b, $esG)) {
                    $res[$id] = ['bytes' => $b, 'fuente' => $fuente, 'url' => $url];
                    break;
                }
            }
        }
        return $res;
    }

    private static function resolverDirectosSecuencial(array $libros): array {
        $res = [];
        foreach ($libros as $l) {
            $id = (int)$l['id'];
            foreach (self::urlsDirectas((string)($l['libro_id'] ?? '')) as [$fuente, $url, $esG]) {
                $b = self::descargar($url);
                if ($b && self::imagenValida($b, $esG)) {
                    $res[$id] = ['bytes' => $b, 'fuente' => $fuente, 'url' => $url];
                    break;
                }
            }
        }
        return $res;
    }

    /*  Imágenes de relleno */
    private static ?array $placeholders = null;

    private static function rutaPlaceholders(): string {
        return __DIR__ . '/../public/uploads/portadas/_placeholders.json';
    }

    public static function placeholdersConocidos(): array {
        if (self::$placeholders === null) {
            $f = self::rutaPlaceholders();
            $d = is_file($f) ? json_decode((string)@file_get_contents($f), true) : [];
            self::$placeholders = is_array($d) ? array_values(array_filter($d, 'is_string')) : [];
        }
        return self::$placeholders;
    }

    public static function coincideConPlaceholder(string $huella): bool {
        foreach (self::placeholdersConocidos() as $ph) {
            if (strlen($ph) === 64 && self::distancia($huella, $ph) <= 6) return true;
        }
        return false;
    }

    public static function registrarPlaceholder(string $huella): void {
        if (strlen($huella) !== 64 || self::coincideConPlaceholder($huella)) return;
        $lista = self::placeholdersConocidos();
        $lista[] = $huella;
        $f = self::rutaPlaceholders();
        $dir = dirname($f);
        if (!is_dir($dir)) @mkdir($dir, 0777, true);
        @file_put_contents($f, json_encode($lista));
        self::$placeholders = $lista;
    }

    public static function esPlaceholder(string $bytes): bool {
        $h = self::huella($bytes);
        return $h !== null && self::coincideConPlaceholder($h);
    }

    private static function isbn10(string $isbn): ?string {
        $isbn = strtoupper($isbn);
        if (strlen($isbn) === 10) return $isbn;
        if (strlen($isbn) === 13 && strpos($isbn, '978') === 0) {
            $nucleo = substr($isbn, 3, 9);
            $suma = 0;
            for ($i = 0; $i < 9; $i++) $suma += (10 - $i) * (int)$nucleo[$i];
            $control = (11 - ($suma % 11)) % 11;
            return $nucleo . ($control === 10 ? 'X' : (string)$control);
        }
        return null;
    }

    /*  Portada de otra edición de la misma obra  */
    private static function portadaDeOtrasEdiciones(string $isbn, string $titulo, string $autores): ?array {
        if (!self::esIsbn($isbn)) return null;

        $edicion = self::json('https://openlibrary.org/isbn/' . strtoupper($isbn) . '.json');
        $obra = $edicion['works'][0]['key'] ?? null;
        if (!$obra) return null;

        $ids = [];
        $w = self::json('https://openlibrary.org' . $obra . '.json');
        foreach (($w['covers'] ?? []) as $c) { if ((int)$c > 0) $ids[] = (int)$c; }
        if (!$ids) {
            $eds = self::json('https://openlibrary.org' . $obra . '/editions.json?limit=40');
            foreach (($eds['entries'] ?? []) as $e) {
                foreach (($e['covers'] ?? []) as $c) { if ((int)$c > 0) $ids[] = (int)$c; }
            }
        }

        foreach (array_slice(array_values(array_unique($ids)), 0, 4) as $id) {
            $url = 'https://covers.openlibrary.org/b/id/' . $id . '-L.jpg?default=false';
            $bytes = self::descargar($url);
            if ($bytes && self::imagenValida($bytes)) {
                return [
                    'url' => $url, 'fuente' => 'Open Library (otra edición)',
                    'titulo_enc' => $titulo, 'autores_enc' => $autores,
                    'titulo' => 100, 'autor_ok' => true, 'puntos' => 500,
                ];
            }
        }
        return null;
    }

    /* Título traducido al inglés */
    private static function titulosAlternativos(string $titulo): array {
        $clave = function_exists('config') ? trim((string)config('deepl_key', '')) : '';
        if ($clave === '') return [];

        $limpio = trim(preg_replace('/\s*[\(\[\{].*?[\)\]\}]\s*/u', ' ', $titulo));
        $partes = preg_split('/\s*:\s*/u', $limpio);
        $limpio = trim($partes[0] ?? $limpio);
        if (mb_strlen($limpio) < 3) return [];

        $cache = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'reads_trad_' . md5($limpio) . '.txt';
        if (is_file($cache)) {
            $t = trim((string)@file_get_contents($cache));
            return ($t !== '' && $t !== '-') ? [$t] : [];
        }

        $host = (substr($clave, -3) === ':fx') ? 'api-free.deepl.com' : 'api.deepl.com';
        $ch = curl_init('https://' . $host . '/v2/translate');
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => http_build_query(['text' => $limpio, 'target_lang' => 'EN-US']),
            CURLOPT_HTTPHEADER     => ['Authorization: DeepL-Auth-Key ' . $clave],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT        => 8,
            CURLOPT_SSL_VERIFYPEER => false,
        ]);
        $resp = curl_exec($ch);
        $http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($resp === false || $http >= 400) return [];   // sin caché: se reintentará

        $d = json_decode($resp, true);
        $t = trim((string)($d['translations'][0]['text'] ?? ''));
        $util = ($t !== '' && self::normalizar($t) !== self::normalizar($limpio));
        @file_put_contents($cache, $util ? $t : '-');
        return $util ? [$t] : [];
    }
}