<?php
/**
 * Cron: limpia la lista de espera de las clases que ya iniciaron (devuelve el crédito apartado y
 * avisa por correo a quien no alcanzó lugar). Programarlo en Hostinger cada 5 minutos:
 *   php /home/USUARIO/domains/ubarre.com.mx/public_html/limpiar-lista-espera.php
 * También se ejecuta solo al cargar el calendario del cliente y del admin, por si el cron falla.
 */
if (php_sapi_name() !== 'cli' && ($_SERVER['REMOTE_ADDR'] ?? '') !== '127.0.0.1') {
    http_response_code(403);
    die('Acceso denegado');
}
date_default_timezone_set('America/Mexico_City');
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/lista_espera.php';
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

$limpiadas = limpiarListaEsperaIniciadas($conn);
echo date('Y-m-d H:i:s') . " lista de espera: $limpiadas reserva(s) limpiada(s)\n";
