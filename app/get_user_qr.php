<?php
header('Content-Type: application/json');

$input = json_decode(file_get_contents("php://input"), true);
$token_id = $input['cadena'] ?? null;

if (!$token_id) {
  echo json_encode(["error" => "user_id no proporcionado"]);
  exit;
}
$partes = explode("-", $token_id);

$id_event = $partes[0]; // id
$token = $partes[1]; // token
$id_user = $partes[2]; // id user
$invitados = $partes[3]; // invitado
$activo = $partes[4]; // activo
require '../db.php'; // aquí incluyes tu conexión con $conn

$stmt = $conn->prepare("SELECT nombre, apellido FROM users WHERE id = ?");
$stmt->bind_param("i", $id_user);
$stmt->execute();
$result = $stmt->get_result();

if ($row = $result->fetch_assoc()) {
    $name = $row['nombre'] . " " . $row['apellido'];
    $stmtC = $conn->prepare("SELECT clase, dura, instructor, invitado, activo, asiste, inicio, en_espera FROM reservaciones WHERE id = ?");
    $stmtC->bind_param("i", $id_event);
    $stmtC->execute();
    $resultC = $stmtC->get_result();
  if (($rowC = $resultC->fetch_assoc()) && (int) $rowC['en_espera'] === 1) {
        // Sigue en lista de espera: no tiene lugar ni se le ha cobrado
        echo json_encode(["error" => "Esta persona sigue en lista de espera: aún no tiene lugar en la clase."]);
  } elseif ($rowC) {
        //invitados mas 1, en esta ocacion no se manejan invitados por lo que debe ser uno
        $lugares = (int)$rowC['invitado'] + 1;
        $asistencias = (int)$rowC['asiste'];
        if($asistencias < $lugares){
          $stmtR = $conn->prepare("UPDATE reservaciones SET asiste = 1 WHERE id = ?");
          $stmtR->bind_param("i", $id_event);
      
          if ($stmtR->execute()) {
              if($rowC['activo'] == 1){
                  $asisten = [
                      "id" => $id_event,
                      "name" => $name,
                      "clase" => $rowC["clase"],
                      "duracion" => $rowC["dura"],
                      "instructor" => $rowC["instructor"],
                      "invitados" => $invitados,
                      "inicia" => $rowC["inicio"]
                    ];
              }
              echo json_encode($asisten);
          }
        }else{
          echo json_encode(["error" => "Código invalido o asistencia registrada"]);
        }
        
        

        

        
    } else {
        echo json_encode(["error" => "Reserva no registrada"]);
    }
  
} else {
  echo json_encode(["error" => "Usuario no encontrado"]);
}
?>
