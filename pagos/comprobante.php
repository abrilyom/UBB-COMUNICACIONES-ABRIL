<?php
require_once __DIR__ . "/includes/sesion.php";
require_once __DIR__ . "/conexion.php";
require_once __DIR__ . "/../vendor/autoload.php";
require_once __DIR__ . "/includes/ticket_pago.php";
require_once __DIR__ . "/includes/cancelar_pago.php";

/*
 * Ticket de cualquier pago: comprobante.php?id=<id_pago>
 *
 * Siempre lo arma en ese momento con el diseño actual y el estado actual del
 * pago (un pago cancelado dice CANCELADO). No guarda nada. Los PDF que
 * "Registrar pago" guardó al capturar siguen en comprobantes/ como respaldo.
 */

function salirComprobante(int $codigo, string $mensaje): void
{
    http_response_code($codigo);
    header("Content-Type: text/plain; charset=utf-8");
    echo $mensaje;
    exit;
}

$idPago = filter_input(INPUT_GET, "id", FILTER_VALIDATE_INT);

if (!$idPago || $idPago <= 0) {
    salirComprobante(400, "Pago no válido.");
}

$columnasRegistro = $conexion->query("SHOW COLUMNS FROM pagos LIKE 'registrado_por'");
$tieneRegistro = $columnasRegistro && $columnasRegistro->num_rows > 0;

$stmt = $conexion->prepare(
    "SELECT id_pago, id_cliente, id_servicio, monto, fecha_pago, metodo_pago,
            referencia, estado_pago, comprobante"
    . ($tieneRegistro ? ", registrado_por" : ", NULL AS registrado_por") . "
     FROM pagos
     WHERE id_pago = ?
     LIMIT 1"
);
$stmt->bind_param("i", $idPago);
$stmt->execute();
$pago = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$pago) {
    salirComprobante(404, "No existe el pago #" . $idPago . ".");
}

$nombreDescarga = "comprobante_pago_" . (int)$pago["id_pago"] . ".pdf";

/* Mensualidades a las que se aplicó el pago. */
$stmt = $conexion->prepare(
    "SELECT o.id_obligacion, o.periodo, o.concepto, o.monto AS monto_obligacion,
            o.referencia_cobro,
            a.monto_aplicado,
            o.monto - COALESCE((
                SELECT SUM(a2.monto_aplicado)
                FROM pagos_obligaciones a2
                INNER JOIN pagos p2 ON p2.id_pago = a2.id_pago
                WHERE a2.id_obligacion = o.id_obligacion
                  AND p2.estado_pago = 'PAGADO'
                  AND p2.id_pago <= ?
            ), 0) AS saldo_despues
     FROM pagos_obligaciones a
     INNER JOIN obligaciones_pago o ON o.id_obligacion = a.id_obligacion
     WHERE a.id_pago = ?
     ORDER BY o.periodo, o.id_obligacion"
);
$stmt->bind_param("ii", $idPago, $idPago);
$stmt->execute();
$aplicaciones = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();

$idServicio = $pago["id_servicio"] !== null ? (int)$pago["id_servicio"] : null;
$datos = obtenerDatosTicket((int)$pago["id_cliente"], $idServicio, $conexion);

$referencia = trim((string)($pago["referencia"] ?? ""));

// Pagos guardados sin referencia (p. ej. en efectivo, antes del 01/12/2026): se muestra
// la referencia de la mensualidad que cubrieron (UBBC…S…M<fecha>).
if ($referencia === "") {
    $referencia = implode(", ", array_values(array_unique(array_filter(array_map(
        static fn($a) => trim((string)($a["referencia_cobro"] ?? "")),
        $aplicaciones
    ), "strlen"))));
}

$ticket = [
    "folio" => "PAG-" . str_pad((string)$pago["id_pago"], 6, "0", STR_PAD_LEFT),
    "estado_pago" => (string)$pago["estado_pago"],
    "id_cliente" => (int)$pago["id_cliente"],
    "id_servicio" => $idServicio,
    "nombre" => $datos["nombre"],
    "codigo_cliente" => $datos["codigo_cliente"],
    "codigo_servicio" => $datos["codigo_servicio"],
    "paquete" => $datos["paquete"],
    "tecnologia" => $datos["tecnologia"],
    "direccion" => $datos["direccion"],
    "periodo" => "",
    "concepto" => "",
    "saldo_restante_centavos" => 0,
    "monto" => (string)$pago["monto"],
    "referencia" => $referencia,
    "referencia_ubb" => $datos["referencia_ubb"],
    "metodo_pago" => strtoupper((string)$pago["metodo_pago"]),
    "fecha_pago" => (string)$pago["fecha_pago"],
    "ruta_logo" => __DIR__ . "/../assets/img/globo-ubb-transparente.png",
    "atendio" => (string)($pago["registrado_por"] ?? ""),
    "origen" => str_starts_with(strtoupper($referencia), "UISP-") ? "Pago registrado en UISP" : "",
];

if (count($aplicaciones) === 1) {
    $ticket["periodo"] = (string)$aplicaciones[0]["periodo"];
    $ticket["concepto"] = (string)$aplicaciones[0]["concepto"];
    // Lo que quedaba por pagar de ese mes justo después de este pago.
    $ticket["saldo_restante_centavos"] = $pago["estado_pago"] === "PAGADO"
        ? (int)round(max(0, (float)$aplicaciones[0]["saldo_despues"]) * 100)
        : 0;
} elseif (count($aplicaciones) > 1) {
    $ticket["conceptos"] = array_map(static fn($a) => [
        "periodo" => (string)$a["periodo"],
        "concepto" => (string)$a["concepto"],
        "monto" => (string)$a["monto_aplicado"],
    ], $aplicaciones);
} elseif (
    in_array($pago["estado_pago"], ["PAGADO", "PENDIENTE"], true)
    && !str_starts_with(strtoupper($referencia), "UISP-")
) {
    // Registrado cuando todavía no había mensualidad: es un pago adelantado.
    $ticket["saldo_favor_centavos"] = (int)round((float)$pago["monto"] * 100);
}

// Si se canceló desde Pagos: cuándo, quién y por qué.
$cancelacion = cancelacionesDePagos($conexion, [(int)$pago["id_pago"]])[(int)$pago["id_pago"]] ?? null;
if ($cancelacion) {
    $ticket["cancelacion"] = "Cancelado el " . date("d/m/Y H:i", strtotime($cancelacion["cancelado_en"]))
        . ($cancelacion["cancelado_por"] ? " por " . $cancelacion["cancelado_por"] : "")
        . ". Motivo: " . $cancelacion["motivo"];
}

try {
    $pdf = generarPdfTicket(construirHtmlTicket($ticket));
} catch (Throwable $e) {
    error_log("Comprobante del pago " . $idPago . ": " . $e->getMessage());
    salirComprobante(500, "No se pudo generar el comprobante. Intenta de nuevo.");
}

header("Content-Type: application/pdf");
header('Content-Disposition: inline; filename="' . $nombreDescarga . '"');
header("Content-Length: " . strlen($pdf));
header("Cache-Control: private, no-store");
echo $pdf;
