<?php
/**
 * Cancelacion de reservas + promocion automatica de la lista de espera.
 *
 * Revisado dic 2026 (ticket "no saben si funciona la lista de espera"):
 * - Antes moria con error fatal en cada promocion ($stmtIncr no existia) y el que cancelaba
 *   no recibia su correo; el promovido podia recibir el correo dos veces.
 * - No habia sesion ni validacion: cualquiera cancelaba cualquier reserva y el POST decidia
 *   cuantos creditos devolver ("invitado") y a quien ("usuario"). Ahora todo sale de la BD.
 * - Si quien cancela traia invitado se liberan 2 lugares: se promueve hasta 2 personas.
 * - Lista de espera (dic 2026, ver lista_espera.php): el credito se aparta al entrar a la lista,
 *   asi que al promover no se cobra de nuevo y al salir de la lista se devuelve.
 *   Las reservas en espera viejas (credito_espera = 0) se cobran al promover, como antes; si el
 *   promovido no tiene credito se salta y pasa el siguiente.
 * - Todo va en una transaccion con bloqueo de la clase (sin doble promocion ni lugares perdidos).
 * El front sigue mandando evento/usuario/classID/invitado/title; solo se usan evento y title.
 */
session_start();
date_default_timezone_set('America/Mexico_City');

if ($_SERVER["REQUEST_METHOD"] !== "POST" || !isset($_POST["evento"])) {
    echo "Acceso no autorizado.";
    exit;
}
if (empty($_SESSION['idUser'])) {
    http_response_code(401);
    echo "Inicia sesión para cancelar.";
    exit;
}

$id = intval($_POST["evento"]);
$clase = strip_tags($_POST['title'] ?? '');
$sesion_usuario = (int) $_SESSION['idUser'];
$es_staff = in_array((int) ($_SESSION['tipoUser'] ?? 0), [3, 4], true);
const LIMITE_CANCELACION_SEG = 21600; // 6 h, igual que fetch-events.php

include("db.php");
require_once __DIR__ . '/lista_espera.php';
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

$correos = []; // se envian despues del commit

try {
    $conn->begin_transaction();

    // 1. La reserva bajo bloqueo
    $stmt = $conn->prepare("SELECT id, idClase, alumno, invitado, sabor, en_espera, credito_espera, inicio, clase FROM reservaciones WHERE id = ? FOR UPDATE");
    $stmt->bind_param("i", $id);
    $stmt->execute();
    $reserva = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$reserva) {
        $conn->rollback();
        echo "Error: Reservación no encontrada.";
        exit;
    }

    $dueno = (int) $reserva['alumno'];
    $classID = (int) $reserva['idClase'];
    if ($clase === '') $clase = (string) $reserva['clase'];

    // Solo el dueño o el staff; el cliente respeta el limite de 6 h (antes solo lo validaba la pantalla)
    if (!$es_staff) {
        if ($dueno !== $sesion_usuario) {
            $conn->rollback();
            http_response_code(403);
            echo "No puedes cancelar esta reservación.";
            exit;
        }
        if ((int) $reserva['en_espera'] !== 1 && (strtotime($reserva['inicio']) - time()) <= LIMITE_CANCELACION_SEG) {
            $conn->rollback();
            http_response_code(409);
            echo "Ya pasó el límite de cancelación (6 horas antes de la clase).";
            exit;
        }
    }

    // Bloqueo de la clase: dos cancelaciones simultaneas no promueven a la misma persona
    $stmt = $conn->prepare("SELECT id FROM clases WHERE id = ? FOR UPDATE");
    $stmt->bind_param("i", $classID);
    $stmt->execute();
    $stmt->get_result();
    $stmt->close();

    // 2. Eliminar la reservación
    $stmt = $conn->prepare("DELETE FROM reservaciones WHERE id = ?");
    $stmt->bind_param("i", $id);
    $stmt->execute();
    $stmt->close();

    if ((int) $reserva['en_espera'] === 1) {
        // Salir de la lista: no ocupaba lugar; se devuelve el credito apartado al entrar
        if ((int) $reserva['credito_espera'] === 1) {
            devolverCreditoEspera($conn, $dueno);
        }
        $mensaje = (int) $reserva['credito_espera'] === 1
            ? "Saliste de la lista de espera. Se te devolvió el crédito."
            : "Saliste de la lista de espera.";
    } else {
        // 3. Devolver créditos (persona + invitado) y smoothie a quien cancela
        $lnum = (int) $reserva['invitado'] + 1;
        $smoothie = empty($reserva['sabor']) ? 0 : 1;
        $stmt = $conn->prepare("UPDATE users SET credit = credit + ?, total_smoothies = total_smoothies + ? WHERE id = ?");
        $stmt->bind_param("iii", $lnum, $smoothie, $dueno);
        $stmt->execute();
        $stmt->close();

        // 4. Promover de la lista de espera, en orden de llegada, hasta cubrir los lugares liberados.
        //    Solo antes de que inicie la clase.
        $promovidos = 0;
        $saltados = [];
        if (strtotime($reserva['inicio']) > time()) {
            $stmtWait = $conn->prepare(
                "SELECT r.id, r.alumno, r.sabor, r.momento, r.credito_espera, u.mail, u.credit, u.total_smoothies
                   FROM reservaciones r
                   JOIN users u ON u.id = r.alumno
                  WHERE r.idClase = ? AND r.en_espera = 1
                  ORDER BY r.fecha_ingreso_espera ASC, r.id ASC
                  FOR UPDATE"
            );
            $stmtWait->bind_param("i", $classID);
            $stmtWait->execute();
            $lista = $stmtWait->get_result()->fetch_all(MYSQLI_ASSOC);
            $stmtWait->close();

            foreach ($lista as $espera) {
                if ($promovidos >= $lnum) break;

                // El credito ya se aparto al entrar a la lista; las reservas viejas sin credito
                // apartado se cobran ahora y, si no tienen, se quedan en la lista y pasa el siguiente
                $cobrar_credito = (int) $espera['credito_espera'] === 1 ? 0 : 1;
                if ($cobrar_credito === 1 && (int) $espera['credit'] < 1) {
                    $saltados[] = (int) $espera['id'];
                    continue;
                }

                $id_espera = (int) $espera['id'];
                $stmt = $conn->prepare("UPDATE reservaciones SET en_espera = 0, fecha_ingreso_espera = NULL, credito_espera = 0 WHERE id = ?");
                $stmt->bind_param("i", $id_espera);
                $stmt->execute();
                $stmt->close();

                // El smoothie solo se descuenta si lo pidió y le quedan
                $pide_smoothie = !empty($espera['sabor']) && strcasecmp((string) $espera['momento'], "Sin smoothie") !== 0;
                $restar_smoothie = ($pide_smoothie && (int) $espera['total_smoothies'] > 0) ? 1 : 0;
                $alumno_espera = (int) $espera['alumno'];
                $stmt = $conn->prepare("UPDATE users SET credit = credit - ?, total_smoothies = total_smoothies - ? WHERE id = ?");
                $stmt->bind_param("iii", $cobrar_credito, $restar_smoothie, $alumno_espera);
                $stmt->execute();
                $stmt->close();

                $promovidos++;
                if (!empty($espera['mail'])) {
                    $correos[] = [
                        'mail_mailing' => $espera['mail'],
                        'mail_asunto' => "¡Confirmado! - $clase",
                        'mail_motivo' => "Promovido de Lista de Espera",
                        'mail_motivo2' => "¡Buenas noticias! Tu reservación ha sido confirmada",
                        'mail_descripcion' => "Has sido promovido de la lista de espera. Tu lugar en $clase está confirmado. ¡Te esperamos!",
                        'mail_tabla' => "Recuerda que puedes cancelar tu reservación hasta con 6 horas de anticipación.",
                    ];
                }
            }
            if ($saltados) {
                error_log("cancel_reserv: lista de espera clase {$classID}, sin crédito, saltadas reservas " . implode(',', $saltados));
            }
        }

        // 5. Los lugares que nadie ocupó quedan libres
        $libres = $lnum - $promovidos;
        if ($libres > 0) {
            $stmt = $conn->prepare("UPDATE clases SET reservados = GREATEST(reservados - ?, 0) WHERE id = ?");
            $stmt->bind_param("ii", $libres, $classID);
            $stmt->execute();
            $stmt->close();
        }

        $mensaje = $promovidos > 0
            ? "Cancelación procesada correctamente. Se asignó el lugar a $promovidos persona(s) de la lista de espera."
            : "Cancelación procesada correctamente.";
    }

    $conn->commit();
} catch (Throwable $e) {
    $conn->rollback();
    error_log("cancel_reserv: error al cancelar la reserva {$id}: " . $e->getMessage());
    http_response_code(500);
    echo "Error al cancelar la reservación.";
    exit;
}

// 6. Correo de cancelación al dueño de la reserva (antes iba al correo de la sesión: si cancelaba el admin, le llegaba al admin)
$stmt = $conn->prepare("SELECT mail FROM users WHERE id = ?");
$stmt->bind_param("i", $dueno);
$stmt->execute();
$correo_dueno = $stmt->get_result()->fetch_assoc()['mail'] ?? '';
$stmt->close();
if ($correo_dueno) {
    $correos[] = [
        'mail_mailing' => $correo_dueno,
        'mail_asunto' => "Reservación Cancelada",
        'mail_motivo' => "Cancelación Exitosa",
        'mail_motivo2' => "Tu reservación de $clase fue cancelada.",
        'mail_descripcion' => (int) $reserva['en_espera'] === 1
            ? ((int) $reserva['credito_espera'] === 1
                ? "Saliste de la lista de espera. Te devolvimos el crédito que habías apartado."
                : "Saliste de la lista de espera.")
            : "Tus créditos han sido actualizados en tu perfil.",
        'mail_tabla' => " ",
    ];
}

foreach ($correos as $correo) {
    enviarCorreoListaEspera($correo);
}

$conn->close();
echo $mensaje;
