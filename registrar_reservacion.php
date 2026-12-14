<?php
include 'db.php'; // conexión a tu base de datos
include 'error_log.php'; // manejo de errores

// Obtener datos enviados
$data = json_decode(file_get_contents('php://input'), true);

if (!$data) {
    echo json_encode(['status' => 'error', 'message' => 'No se recibieron datos']);
    exit;
}
session_start();

if (empty($_SESSION['idUser']) || empty($_SESSION['nombre'])) {
    echo json_encode(["status" => "nosession"]);
    exit();
}

$alumno = $_SESSION['idUser'];
$idClase = $data['idClas'];
$instructor = $data['ncoach'];
$clase = $data['ndisciplina'];
$dura = $data['durac'];
$idInstructor = $data['idcoach'];
$sabor = isset($data['bebida']) ? $data['bebida'] : "";
$momento = isset($data['momento']) ? $data['momento'] : "";

$restarSmoothie = (!empty($sabor) && $momento !== "Sin smoothie");
/* echo $restarSmoothie; */

$invitado = 0;
$activo = "1";
date_default_timezone_set('America/Mexico_City');
$fechaReserva = time();

$inicio = null;
$fin = null;

// Obtener información de la clase y verificar aforo
$stmtC = $conn->prepare("SELECT hora_inicio, hora_fin, aforo, reservados FROM clases WHERE id = ?");
$stmtC->bind_param("i", $idClase);
$stmtC->execute();
$resultC = $stmtC->get_result();

if ($resultC->num_rows === 0) {
    echo json_encode(["error" => "clase no encontrada"]);
    exit();
} else {
    $rowC = $resultC->fetch_assoc();
    $inicio = $rowC['hora_inicio'];
    $fecha_clase = $rowC['hora_inicio'];
    $fin = $rowC['hora_fin'];
    $aforo = $rowC['aforo'];
    $reservados = $rowC['reservados'];
}
$stmtC->close();

// Verificar créditos disponibles
$stmtCredit = $conn->prepare("SELECT credit, ilimitado FROM users WHERE id = ?");
$stmtCredit->bind_param("i", $alumno);
$stmtCredit->execute();
$resultCredit = $stmtCredit->get_result();

if ($resultCredit->num_rows === 0) {
    echo json_encode(["error" => "usuario no encontrado"]);
    exit();
} else {
    $rowCredit = $resultCredit->fetch_assoc();
    $creditDisponible = $rowCredit['credit'];
    $ilimitado = $rowCredit['ilimitado'];

    if ($creditDisponible <= 0) {
        echo json_encode(["status" => "nocredit"]);
        exit();
    }
}
$stmtCredit->close();

// Verificar si el usuario ya tiene reserva para esta fecha (evitar duplicados)
$stmtCheck = $conn->prepare("
    SELECT id 
    FROM reservaciones 
    WHERE alumno = ? 
      AND DATE(inicio) = ? 
      AND activo = '1'
    LIMIT 2
");

// extraer solo la parte de fecha (YYYY-MM-DD) de $fecha_clase
$fechaSolo = date("Y-m-d", strtotime($fecha_clase));

$stmtCheck->bind_param("is", $alumno, $fechaSolo);
$stmtCheck->execute();
$resultCheck = $stmtCheck->get_result();

if ($ilimitado == 1) {
    if ($resultCheck->num_rows > 1) {
        echo json_encode([
            "status" => "duplicate",
             "message" => "Con tu paquete ilimitado solo puedes reservar 2 clases por día"
             ]);
        $stmtCheck->close();
        exit();
    }
} else {
    if ($resultCheck->num_rows > 0) {
        echo json_encode([
            "status" => "duplicate", 
            "message" => "Solo puedes reservar 1 clase por día con tu paquete actual"
            ]);
        $stmtCheck->close();
        exit();
    }
}


$stmtCheck->close();

// Una clase que ya inició no admite reservas ni lista de espera
if (strtotime($inicio) <= time()) {
    echo json_encode(["status" => "error", "message" => "La clase ya inició"]);
    exit();
}

// No inscribir dos veces a la misma clase (con ilimitado el limite es por dia, no por clase)
$stmtMisma = $conn->prepare("SELECT id FROM reservaciones WHERE alumno = ? AND idClase = ? LIMIT 1");
$stmtMisma->bind_param("is", $alumno, $idClase);
$stmtMisma->execute();
if ($stmtMisma->get_result()->num_rows > 0) {
    $stmtMisma->close();
    echo json_encode(["status" => "duplicate", "message" => "Ya estás inscrito en esta clase"]);
    exit();
}
$stmtMisma->close();

require_once __DIR__ . '/lista_espera.php';
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

// Todo en una transaccion: credito, lugar y reserva se aplican juntos o nada
try {
    $conn->begin_transaction();

    // 1. Descontar el credito de forma atomica (tanto con lugar como en lista de espera:
    //    en la lista el credito queda apartado y se devuelve si no alcanza lugar)
    $stmtUR = $conn->prepare("UPDATE users SET credit = credit - 1 WHERE id = ? AND credit > 0");
    $stmtUR->bind_param("i", $alumno);
    $stmtUR->execute();
    $conCredito = $stmtUR->affected_rows === 1;
    $stmtUR->close();
    if (!$conCredito) {
        $conn->rollback();
        echo json_encode(["status" => "nocredit"]);
        exit();
    }

    // 2. Apartar el lugar de forma atomica: si dos personas van por el ultimo lugar, solo una lo
    //    obtiene y la otra entra a la lista de espera (antes ambas quedaban confirmadas = sobrecupo)
    $stmtLugar = $conn->prepare("UPDATE clases SET reservados = reservados + 1 WHERE id = ? AND reservados < aforo");
    $stmtLugar->bind_param("i", $idClase);
    $stmtLugar->execute();
    $lugarApartado = $stmtLugar->affected_rows === 1;
    $stmtLugar->close();

    $enEspera = $lugarApartado ? 0 : 1;
    $fechaIngresoEspera = $lugarApartado ? null : date('Y-m-d H:i:s');
    $creditoEspera = $enEspera;

    // 3. Smoothie solo con lugar confirmado (en lista se descuenta al ser promovido)
    if ($lugarApartado && $restarSmoothie) {
        $stmtSmoothie = $conn->prepare("UPDATE users SET total_smoothies = total_smoothies - 1 WHERE id = ? AND total_smoothies > 0");
        $stmtSmoothie->bind_param("i", $alumno);
        $stmtSmoothie->execute();
        $stmtSmoothie->close();
    }

    // 4. La reserva
    $stmt = $conn->prepare("INSERT INTO reservaciones (clase, idClase, alumno, dura, instructor, idInstructor, invitado, activo, sabor, momento, inicio, fin, fechaReserva, en_espera, fecha_ingreso_espera, credito_espera) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
    $stmt->bind_param("ssssssssssssssss", $clase, $idClase, $alumno, $dura, $instructor, $idInstructor, $invitado, $activo, $sabor, $momento, $inicio, $fin, $fechaReserva, $enEspera, $fechaIngresoEspera, $creditoEspera);
    $stmt->execute();
    $stmt->close();

    $conn->commit();
} catch (Throwable $e) {
    try { $conn->rollback(); } catch (Throwable $e2) {}
    error_log("registrar_reservacion: no se pudo registrar (alumno $alumno, clase $idClase): " . $e->getMessage());
    echo json_encode(['status' => 'error', 'message' => 'No se pudo registrar']);
    exit();
}

if ($enEspera == 0) {
    enviarCorreoListaEspera([
        'mail_mailing' => $_SESSION['email'],
        'mail_asunto' => "Reservaste $clase",
        'mail_motivo' => "$clase",
        'mail_motivo2' => "Te esperamos en $clase el $inicio",
        'mail_descripcion' => "Tu reservación de $clase con $instructor el $inicio, se agendó de manera exitosa! Puedes revistar los detalles de tu reserva en tu perfil.",
        'mail_tabla' => "Recuerda que puedes cancelar tu reservación hasta con 6 horas de anticipación.",
    ]);
    echo json_encode(["status" => "success"]);
    exit();
}

enviarCorreoListaEspera([
    'mail_mailing' => $_SESSION['email'],
    'mail_asunto' => "En Lista de Espera - $clase",
    'mail_motivo' => "Lista de Espera - $clase",
    'mail_motivo2' => "Estás en lista de espera para $clase",
    'mail_descripcion' => "Has sido agregado a la lista de espera para $clase con $instructor el $inicio. Apartamos 1 crédito para asegurar tu lugar: si alguien cancela, se te asigna automáticamente y te avisamos por correo.",
    'mail_tabla' => "Si no se libera un lugar antes de que inicie la clase, te devolvemos el crédito. Si ya no puedes asistir, sal de la lista desde tu perfil y también se te devuelve.",
]);
echo json_encode(["status" => "waitlist", "message" => "Agregado a lista de espera"]);
exit();
