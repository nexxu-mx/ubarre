<?php
/**
 * Reglas de la lista de espera (decisiones del estudio, dic 2026):
 * - Al entrar a la lista se descuenta 1 crédito (asegura el compromiso de tomar la clase).
 *   La reserva lo marca con credito_espera = 1.
 * - Si se libera un lugar, la persona se promueve sin volver a cobrarle el crédito.
 * - Si sale de la lista (cancela) o la clase inicia sin que alcance lugar, se le devuelve el crédito.
 * - Al iniciar la clase la lista se limpia y se avisa por correo a quien no alcanzó lugar.
 * - Estar en la lista cuenta como la reserva del día hasta que sale de ella.
 * Las reservas en espera creadas antes de este cambio tienen credito_espera = 0: no se les cobró,
 * así que al promoverlas se cobra el crédito (como antes) y al salir no se devuelve nada.
 */

/**
 * Saca de la lista de espera a quien no alcanzó lugar en clases que ya iniciaron:
 * borra la reserva en espera, devuelve el crédito apartado y le avisa por correo.
 * Devuelve cuántas reservas se limpiaron. Seguro de llamar en cada carga (cron + perezoso).
 */
function limpiarListaEsperaIniciadas(mysqli $conn): int
{
    date_default_timezone_set('America/Mexico_City');
    // hora_inicio se guarda en hora local: se compara contra la hora de PHP, no contra NOW() de MySQL
    $ahora = date('Y-m-d H:i:s');

    try {
        $stmt = $conn->prepare(
            "SELECT r.id FROM reservaciones r
               JOIN clases c ON c.id = r.idClase
              WHERE r.en_espera = 1 AND c.hora_inicio <= ?
              LIMIT 200"
        );
        $stmt->bind_param("s", $ahora);
        $stmt->execute();
        $ids = array_column($stmt->get_result()->fetch_all(MYSQLI_ASSOC), 'id');
        $stmt->close();
    } catch (Throwable $e) {
        error_log("lista_espera: no se pudo consultar la lista de espera: " . $e->getMessage());
        return 0;
    }

    $limpiadas = 0;
    foreach ($ids as $id_reserva) {
        $correo = null;
        try {
            $conn->begin_transaction();
            $stmt = $conn->prepare(
                "SELECT r.id, r.alumno, r.clase, r.inicio, r.credito_espera, u.mail
                   FROM reservaciones r
                   LEFT JOIN users u ON u.id = r.alumno
                  WHERE r.id = ? AND r.en_espera = 1
                  FOR UPDATE"
            );
            $id_reserva = (int) $id_reserva;
            $stmt->bind_param("i", $id_reserva);
            $stmt->execute();
            $fila = $stmt->get_result()->fetch_assoc();
            $stmt->close();

            if (!$fila) { // otra petición ya la promovió o la limpió
                $conn->commit();
                continue;
            }

            $stmt = $conn->prepare("DELETE FROM reservaciones WHERE id = ? AND en_espera = 1");
            $stmt->bind_param("i", $id_reserva);
            $stmt->execute();
            $stmt->close();

            $devolver = (int) $fila['credito_espera'] === 1;
            if ($devolver) {
                devolverCreditoEspera($conn, (int) $fila['alumno']);
            }
            $conn->commit();
            $limpiadas++;

            if (!empty($fila['mail'])) {
                $clase = $fila['clase'];
                $correo = [
                    'mail_mailing' => $fila['mail'],
                    'mail_asunto' => "No alcanzaste lugar - $clase",
                    'mail_motivo' => "Lista de espera - $clase",
                    'mail_motivo2' => "No se liberó ningún lugar en $clase del {$fila['inicio']}",
                    'mail_descripcion' => $devolver
                        ? "La clase ya inició y no alcanzaste lugar. Te devolvimos el crédito que apartaste al entrar a la lista de espera."
                        : "La clase ya inició y no alcanzaste lugar.",
                    'mail_tabla' => "Puedes reservar otra clase desde tu perfil.",
                ];
            }
        } catch (Throwable $e) {
            try { $conn->rollback(); } catch (Throwable $e2) {}
            error_log("lista_espera: no se pudo limpiar la reserva {$id_reserva}: " . $e->getMessage());
            continue;
        }

        if ($correo) {
            enviarCorreoListaEspera($correo);
        }
    }
    return $limpiadas;
}

/** Regresa el crédito que se apartó al entrar a la lista de espera. */
function devolverCreditoEspera(mysqli $conn, int $id_usuario): void
{
    $stmt = $conn->prepare("UPDATE users SET credit = credit + 1 WHERE id = ?");
    $stmt->bind_param("i", $id_usuario);
    $stmt->execute();
    $stmt->close();
}

/** Envía un correo con la plantilla de success_mail.php sin romper el flujo si falla. */
function enviarCorreoListaEspera(array $correo): void
{
    try {
        extract($correo); // success_mail.php lee $mail_mailing, $mail_asunto, ...
        include __DIR__ . '/success_mail.php';
    } catch (Throwable $e) {
        error_log("lista_espera: no se pudo enviar correo a {$correo['mail_mailing']}: " . $e->getMessage());
    }
}
