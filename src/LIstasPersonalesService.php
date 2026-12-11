<?php
class ListasPersonalesService
{
    private PDO $pdo;
    private const MAX_LISTAS = 50;

    public function __construct(PDO $pdo) { $this->pdo = $pdo; }

    /** Listas de un usuario con sus libros. $soloPublicas = true para verlas desde fuera. */
    public function listasDeUsuario(int $uid, bool $soloPublicas = false): array
    {
        $sql = "SELECT l.id, l.usuario_id, l.nombre, l.descripcion, l.publica,
                       (SELECT COUNT(*) FROM listas_personalizadas_libros pl
                          JOIN listas_lectura ll ON ll.id = pl.lectura_id
                         WHERE pl.lista_id = l.id) AS total
                  FROM listas_personalizadas l
                 WHERE l.usuario_id = ?" . ($soloPublicas ? " AND l.publica = 1" : "") . "
              ORDER BY l.actualizada_en DESC, l.id DESC";
        $st = $this->pdo->prepare($sql);
        $st->execute([$uid]);
        return $this->conLibros($st->fetchAll(PDO::FETCH_ASSOC));
    }

    /** Listas públicas de la comunidad. $modo: 'siguiendo' | 'todas' */
    public function listasDeLaComunidad(int $yo, string $modo = 'todas', int $limite = 30): array
    {
        // ⚠ Ajusta estos nombres a tus tablas reales (ver "Qué necesito" al final)
        $filtroSeguidos = $modo === 'siguiendo'
            ? " AND l.usuario_id IN (SELECT seguido_id FROM seguidores WHERE seguidor_id = :yo2)"
            : "";
        $sql = "SELECT l.id, l.usuario_id, l.nombre, l.descripcion, l.publica,
                       u.nombre AS autor, u.avatar,
                       (SELECT COUNT(*) FROM listas_personalizadas_libros pl
                          JOIN listas_lectura ll ON ll.id = pl.lectura_id
                         WHERE pl.lista_id = l.id) AS total
                  FROM listas_personalizadas l
                  JOIN usuarios u ON u.id = l.usuario_id
                 WHERE l.publica = 1
                   AND l.usuario_id <> :yo
                   AND NOT EXISTS (SELECT 1 FROM ajustes_usuario a WHERE a.usuario_id = u.id AND a.mostrar_listas = 0)
                   AND EXISTS (SELECT 1 FROM listas_personalizadas_libros x
                                 JOIN listas_lectura ll ON ll.id = x.lectura_id
                                WHERE x.lista_id = l.id)
                   $filtroSeguidos
              ORDER BY l.actualizada_en DESC
                 LIMIT " . (int)$limite;
        $st = $this->pdo->prepare($sql);
        $params = [':yo' => $yo];
        if ($modo === 'siguiendo') $params[':yo2'] = $yo;
        $st->execute($params);
        return $this->conLibros($st->fetchAll(PDO::FETCH_ASSOC));
    }

    private function conLibros(array $listas): array
    {
        if (!$listas) return [];
        $ids = array_map(fn($l) => (int)$l['id'], $listas);
        $in  = implode(',', array_fill(0, count($ids), '?'));

        $st = $this->pdo->prepare(
            "SELECT pl.lista_id, ll.id AS id, ll.id AS lectura_id,
        COALESCE(NULLIF(ll.libro_id, ''), ll.id) AS libro_id,
        ll.titulo, ll.autores, ll.portada
               FROM listas_personalizadas_libros pl
               JOIN listas_lectura ll ON ll.id = pl.lectura_id
              WHERE pl.lista_id IN ($in)
           ORDER BY pl.anadido_en DESC"
        );
        $st->execute($ids);

        $porLista = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $b) $porLista[(int)$b['lista_id']][] = $b;
        foreach ($listas as &$l) {
            $l['libros']      = $porLista[(int)$l['id']] ?? [];
            $l['descripcion'] = (string)($l['descripcion'] ?? '');
        }
        unset($l);
        return $listas;
    }

    private function esMia(int $uid, int $listaId): bool
    {
        $st = $this->pdo->prepare("SELECT 1 FROM listas_personalizadas WHERE id = ? AND usuario_id = ?");
        $st->execute([$listaId, $uid]);
        return (bool)$st->fetchColumn();
    }

    public function crear(int $uid, string $nombre, string $desc, bool $publica): int
    {
        $nombre = trim(mb_substr($nombre, 0, 80));
        if ($nombre === '') return 0;

        $st = $this->pdo->prepare("SELECT COUNT(*) FROM listas_personalizadas WHERE usuario_id = ?");
        $st->execute([$uid]);
        if ((int)$st->fetchColumn() >= self::MAX_LISTAS) return 0;

        $this->pdo->prepare("INSERT INTO listas_personalizadas (usuario_id, nombre, descripcion, publica) VALUES (?, ?, ?, ?)")
                  ->execute([$uid, $nombre, trim(mb_substr($desc, 0, 300)), $publica ? 1 : 0]);
        return (int)$this->pdo->lastInsertId();
    }

    public function actualizar(int $uid, int $listaId, string $nombre, string $desc, bool $publica): bool
    {
        $nombre = trim(mb_substr($nombre, 0, 80));
        if ($nombre === '' || !$this->esMia($uid, $listaId)) return false;
        $this->pdo->prepare("UPDATE listas_personalizadas SET nombre = ?, descripcion = ?, publica = ? WHERE id = ? AND usuario_id = ?")
                  ->execute([$nombre, trim(mb_substr($desc, 0, 300)), $publica ? 1 : 0, $listaId, $uid]);
        return true;
    }

    public function eliminar(int $uid, int $listaId): bool
    {
        if (!$this->esMia($uid, $listaId)) return false;
        $this->pdo->prepare("DELETE FROM listas_personalizadas_libros WHERE lista_id = ?")->execute([$listaId]);
        $this->pdo->prepare("DELETE FROM listas_personalizadas WHERE id = ? AND usuario_id = ?")->execute([$listaId, $uid]);
        return true;
    }

    public function anadirLibro(int $uid, int $listaId, int $lecturaId): bool
    {
        if (!$this->esMia($uid, $listaId)) return false;
        $st = $this->pdo->prepare("SELECT 1 FROM listas_lectura WHERE id = ? AND usuario_id = ?");
        $st->execute([$lecturaId, $uid]);
        if (!$st->fetchColumn()) return false;

        $this->pdo->prepare("INSERT IGNORE INTO listas_personalizadas_libros (lista_id, lectura_id) VALUES (?, ?)")
                  ->execute([$listaId, $lecturaId]);
        $this->pdo->prepare("UPDATE listas_personalizadas SET actualizada_en = NOW() WHERE id = ?")->execute([$listaId]);
        return true;
    }

    public function quitarLibro(int $uid, int $listaId, int $lecturaId): bool
    {
        if (!$this->esMia($uid, $listaId)) return false;
        $this->pdo->prepare("DELETE FROM listas_personalizadas_libros WHERE lista_id = ? AND lectura_id = ?")
                  ->execute([$listaId, $lecturaId]);
        $this->pdo->prepare("UPDATE listas_personalizadas SET actualizada_en = NOW() WHERE id = ?")->execute([$listaId]);
        return true;
    }
    
        /** Listas del usuario indicando si este libro ya está en cada una (para libro.php) */
    public function listasParaLibro(int $uid, int $lecturaId): array
    {
        $st = $this->pdo->prepare(
            "SELECT l.id, l.nombre, l.publica,
                    EXISTS(SELECT 1 FROM listas_personalizadas_libros x
                            WHERE x.lista_id = l.id AND x.lectura_id = ?) AS tiene
               FROM listas_personalizadas l
              WHERE l.usuario_id = ?
           ORDER BY l.actualizada_en DESC, l.id DESC"
        );
        $st->execute([$lecturaId, $uid]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Quita un libro de todas las listas del usuario (al eliminarlo de su biblioteca) */
    public function limpiarLibro(int $uid, int $lecturaId): void
    {
        $this->pdo->prepare(
            "DELETE pl FROM listas_personalizadas_libros pl
               JOIN listas_personalizadas l ON l.id = pl.lista_id
              WHERE pl.lectura_id = ? AND l.usuario_id = ?"
        )->execute([$lecturaId, $uid]);
    }
    
}