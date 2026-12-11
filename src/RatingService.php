<?php

require_once "Database.php";

class RatingService {

    private $db;

    public function __construct() {
        $this->db = new Database();
    }

    // Guardar o actualizar puntuación estilo Mistbook
    // Nota: la columna "tension" ahora representa "Terror"
    public function guardarPuntuacion(
        $usuarioId, $libroId, $estrellas, $romance, $spicy,
        $lagrimas = 0, $plotTwist = 0, $humor = 0, $tension = 0, $originalidad = 0,
        $accion = 0, $intriga = 0, $personajes = 0
    ) {

        // Comprobar si ya existe una puntuación
        $sql = "SELECT id FROM puntuaciones WHERE usuario_id = ? AND libro_id = ?";
        $stmt = $this->db->pdo->prepare($sql);
        $stmt->execute([$usuarioId, $libroId]);

        if ($stmt->fetch()) {
            // Actualizar
            $sql = "UPDATE puntuaciones
                    SET estrellas = ?, romance = ?, spicy = ?, lagrimas = ?, plot_twist = ?, humor = ?,
                        tension = ?, originalidad = ?, accion = ?, intriga = ?, personajes = ?
                    WHERE usuario_id = ? AND libro_id = ?";
            $stmt = $this->db->pdo->prepare($sql);
            $stmt->execute([
                $estrellas, $romance, $spicy, $lagrimas, $plotTwist, $humor,
                $tension, $originalidad, $accion, $intriga, $personajes,
                $usuarioId, $libroId
            ]);
        } else {
            // Insertar
            $sql = "INSERT INTO puntuaciones
                        (usuario_id, libro_id, estrellas, romance, spicy, lagrimas, plot_twist, humor,
                         tension, originalidad, accion, intriga, personajes)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)";
            $stmt = $this->db->pdo->prepare($sql);
            $stmt->execute([
                $usuarioId, $libroId, $estrellas, $romance, $spicy, $lagrimas, $plotTwist, $humor,
                $tension, $originalidad, $accion, $intriga, $personajes
            ]);
        }

        return true;
    }

    // Obtener puntuación del usuario (SELECT *, así que ya incluye las columnas nuevas)
    public function obtenerPuntuacionUsuario($usuarioId, $libroId) {
        $sql = "SELECT * FROM puntuaciones WHERE usuario_id = ? AND libro_id = ?";
        $stmt = $this->db->pdo->prepare($sql);
        $stmt->execute([$usuarioId, $libroId]);
        return $stmt->fetch();
    }

// Obtener medias globales (los 0 se ignoran: significan "sin puntuar")
public function obtenerMedias($libroId) {
    $sql = "SELECT
                AVG(NULLIF(estrellas, 0))     AS media_estrellas,
                AVG(NULLIF(romance, 0))       AS media_romance,
                AVG(NULLIF(spicy, 0))         AS media_spicy,
                AVG(NULLIF(lagrimas, 0))      AS media_lagrimas,
                AVG(NULLIF(plot_twist, 0))    AS media_plot_twist,
                AVG(NULLIF(humor, 0))         AS media_humor,
                AVG(NULLIF(tension, 0))       AS media_tension,
                AVG(NULLIF(originalidad, 0))  AS media_originalidad,
                AVG(NULLIF(accion, 0))        AS media_accion,
                AVG(NULLIF(intriga, 0))       AS media_intriga,
                AVG(NULLIF(personajes, 0))    AS media_personajes
            FROM puntuaciones
            WHERE libro_id = ?";
    $stmt = $this->db->pdo->prepare($sql);
    $stmt->execute([$libroId]);
    return $stmt->fetch();
}
}