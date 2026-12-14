<?php
/**
 * Reserva hecha por el staff desde el calendario del panel (app/assets/js/calendar.js).
 *
 * Revisado dic 2026: antes no pedia sesion y metia gente aunque la clase estuviera llena
 * (sobrecupo). Ahora, igual que la reserva del cliente, si la clase esta llena la persona entra a
 * la lista de espera con 1 credito apartado (ver lista_espera.php). El staff no tiene el limite
 * de reservas por dia del cliente y puede inscribir en una clase ya iniciada si hay lugar.
 */
session_start();
header('Content-Type: application/json');
date_default_timezone_set('America/Mexico_City');

if (empty($_SESSION['idUser']) || !in_array((int) ($_SESSION['tipoUser'] ?? 0), [3, 4], true)) {
    http_response_code(403);
    echo json_encode(['status' => 'error', 'message' => 'Acceso denegado']);
    exit;
}

include 'db.php'; // conexión a tu base de datos
require_once __DIR__ . '/lista_espera.php';
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

$data = json_decode(file_get_contents('php://input'), true);
if (!$data) {
    echo json_encode(['status' => 'error', 'message' => 'No se recibieron datos']);
    exit;
}

$alumno = (int) ($data['id_alumno'] ?? 0);
$idClase = (int) ($data['id_event'] ?? 0);
$instructor = (string) ($data['coach'] ?? '');
$clase = (string) ($data['disciplina'] ?? '');
$dura = (string) ($data['duracion'] ?? '');
$idInstructor = (string) ($data['id_coach'] ?? '');
$invitado = 0;
$activo = "1";
$fechaReserva = time();

try {
    // Clase
    $stmt = $conn->prepare("SELECT hora_inicio, hora_fin FROM clases WHERE id = ?");
    $stmt->bind_param("i", $idClase);
    $stmt->execute();
    $rowC = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$rowC) {
        echo json_encode(['status' => 'error', 'message' => 'Clase no encontrada']);
        exit;
    }
    $inicio = $rowC['hora_inicio'];
    $fin = $rowC['hora_fin'];

    // Alumno
    $stmt = $conn->prepare("SELECT mail FROM users WHERE id = ?");
    $stmt->bind_param("i", $alumno);
    $stmt->execute();
    $rowU = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$rowU) {
        echo json_encode(['status' => 'error', 'message' => 'Alumno no encontrado']);
        exit;
    }
    $email_cte = $rowU['mail'];

    // Mismo alumno dos veces en la misma clase
    $stmt = $conn->prepare("SELECT id FROM reservaciones WHERE alumno = ? AND idClase = ? LIMIT 1");
    $stmt->bind_param("ii", $alumno, $idClase);
    $stmt->execute();
    $yaInscrito = $stmt->get_result()->num_rows > 0;
    $stmt->close();
    if ($yaInscrito) {
        echo json_encode(['status' => 'duplicate', 'message' => 'El alumno ya está inscrito (o en lista de espera) en esta clase']);
        exit;
    }

    $conn->begin_transaction();

    // 1. Credito (atomico)
    $stmt = $conn->prepare("UPDATE users SET credit = credit - 1 WHERE id = ? AND credit > 0");
    $stmt->bind_param("i", $alumno);
    $stmt->execute();
    $conCredito = $stmt->affected_rows === 1;
    $stmt->close();
    if (!$conCredito) {
        $conn->rollback();
        echo json_encode(['status' => 'nocredit', 'message' => 'El alumno no tiene créditos']);
        exit;
    }

    // 2. Lugar (atomico); si esta llena va a la lista de espera
    $stmt = $conn->prepare("UPDATE clases SET reservados = reservados + 1 WHERE id = ? AND reservados < aforo");
    $stmt->bind_param("i", $idClase);
    $stmt->execute();
    $lugarApartado = $stmt->affected_rows === 1;
    $stmt->close();

    if (!$lugarApartado && strtotime($inicio) <= time()) {
        // La lista se limpia al iniciar la clase: no tiene caso anotarlo
        $conn->rollback();
        echo json_encode(['status' => 'error', 'message' => 'La clase está llena y ya inició']);
        exit;
    }

    $enEspera = $lugarApartado ? 0 : 1;
    $fechaIngresoEspera = $lugarApartado ? null : date('Y-m-d H:i:s');
    $creditoEspera = $enEspera;

    // sabor y momento son NOT NULL sin default: sin ellos el INSERT falla con modo estricto
    $stmt = $conn->prepare("INSERT INTO reservaciones (clase, idClase, alumno, dura, instructor, idInstructor, invitado, activo, sabor, momento, inicio, fin, fechaReserva, en_espera, fecha_ingreso_espera, credito_espera) VALUES (?, ?, ?, ?, ?, ?, ?, ?, '', '', ?, ?, ?, ?, ?, ?)");
    $stmt->bind_param("ssssssssssssss", $clase, $idClase, $alumno, $dura, $instructor, $idInstructor, $invitado, $activo, $inicio, $fin, $fechaReserva, $enEspera, $fechaIngresoEspera, $creditoEspera);
    $stmt->execute();
    $idReserva = (int) $conn->insert_id;
    $stmt->close();

    // Lugar en la lista (para avisarle al staff)
    $posicion = null;
    if ($enEspera) {
        $stmt = $conn->prepare("SELECT COUNT(*) AS n FROM reservaciones WHERE idClase = ? AND en_espera = 1 AND id <= ?");
        $stmt->bind_param("ii", $idClase, $idReserva);
        $stmt->execute();
        $posicion = (int) $stmt->get_result()->fetch_assoc()['n'];
        $stmt->close();
    }

    $conn->commit();
} catch (Throwable $e) {
    try { $conn->rollback(); } catch (Throwable $e2) {}
    error_log("registrar-reserva-interna: alumno $alumno, clase $idClase: " . $e->getMessage());
    echo json_encode(['status' => 'error', 'message' => 'No se pudo registrar']);
    exit;
}

if ($enEspera) {
    enviarCorreoListaEspera([
        'mail_mailing' => $email_cte,
        'mail_asunto' => "En Lista de Espera - $clase",
        'mail_motivo' => "Lista de Espera - $clase",
        'mail_motivo2' => "Estás en lista de espera para $clase",
        'mail_descripcion' => "Te agregamos a la lista de espera para $clase con $instructor el $inicio. Apartamos 1 crédito para asegurar tu lugar: si alguien cancela, se te asigna automáticamente y te avisamos por correo.",
        'mail_tabla' => "Si no se libera un lugar antes de que inicie la clase, te devolvemos el crédito. Si ya no puedes asistir, sal de la lista desde tu perfil y también se te devuelve.",
    ]);
    echo json_encode(['success' => 'ok', 'status' => 'waitlist', 'posicion' => $posicion,
        'message' => "La clase está llena: el alumno quedó en lista de espera (lugar #$posicion) con 1 crédito apartado."]);
    exit;
}

enviarCorreoListaEspera([
    'mail_mailing' => $email_cte,
    'mail_asunto' => "Reservaste $clase",
    'mail_motivo' => "$clase",
    'mail_motivo2' => "Te esperamos en $clase el $inicio",
    'mail_descripcion' => "Tu reservación de $clase con $instructor el $inicio, se agendó de manera exitosa! Puedes revistar los detalles de tu reserva en tu perfil.",
    'mail_tabla' => "Recuerda que puedes cancelar tu reservación hasta con 6 horas de anticipación.",
]);
echo json_encode(['success' => 'ok', 'status' => 'success']);
