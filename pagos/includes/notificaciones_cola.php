<?php
declare(strict_types=1);

/**
 * Cola de notificaciones a clientes (WhatsApp / SMS).
 *
 * Los procesos automáticos solo ENCOLAN mensajes en la tabla
 * notificaciones_cola. El script enviar_notificaciones.php los envía con
 * el proveedor configurado. Así, si el proveedor falla, ningún pago ni
 * suspensión se detiene, y cada mensaje queda registrado.
 *
 * La columna clave_unica evita mandar dos veces el mismo aviso
 * (por ejemplo, el recordatorio de la misma mensualidad).
 */

const UBB_TIPOS_NOTIFICACION = [
    'RECORDATORIO_PREVIO',   // 3 días antes del vencimiento
    'RECORDATORIO_HOY',      // el día del vencimiento
    'ULTIMO_AVISO',          // último día del periodo de gracia
    'SUSPENSION',            // al solicitar la suspensión
    'PAGO_RECIBIDO',         // al conciliar un pago
];

/** Horas que un aviso puede esperar en la cola; después se descarta (llegaría tarde). */
const UBB_HORAS_VIGENCIA_AVISO = 48;

/** Métodos que no son dinero recibido: no generan el aviso "recibimos tu pago". */
const UBB_METODOS_SIN_AVISO_PAGO = ['CORTESIA', 'SALDO_UISP'];

/** Columnas de la factura de UISP que necesita revisarMensualidadParaAviso(). */
const UBB_SQL_FACTURA_AVISO = "
    o.uisp_invoice_id,
    f.estado AS uisp_estado,
    f.saldo AS uisp_saldo
";

/**
 * Revisa una mensualidad antes de avisarle al cliente.
 *
 * Igual que en los cortes, cuando la mensualidad viene de una factura de UISP
 * manda UISP: muchos clientes pagan en UISP y Pagos todavía no tiene ese
 * pago. Si UISP la marca PAGADA o ANULADA no se avisa; si está PENDIENTE o
 * PARCIAL se avisa por el saldo menor (el de Pagos o el de UISP). Si la
 * factura no está sincronizada, no se puede confirmar y no se avisa.
 *
 * $fila trae: saldo (saldo en Pagos), uisp_invoice_id, uisp_estado, uisp_saldo.
 *
 * @return array{avisar: bool, pagada: bool, saldo: float, motivo: ?string}
 */
function revisarMensualidadParaAviso(array $fila): array
{
    $saldo = round((float)$fila['saldo'], 2);

    if ($saldo <= 0) {
        return ['avisar' => false, 'pagada' => true, 'saldo' => 0.0, 'motivo' => 'La mensualidad ya está pagada en Pagos'];
    }

    if (($fila['uisp_invoice_id'] ?? null) === null) {
        // Factura de la plataforma o mensualidad por plan: los pagos los lleva Pagos.
        return ['avisar' => true, 'pagada' => false, 'saldo' => $saldo, 'motivo' => null];
    }

    $estado = $fila['uisp_estado'] ?? null;

    if ($estado === null) {
        return ['avisar' => false, 'pagada' => false, 'saldo' => $saldo,
            'motivo' => 'La factura de UISP no está sincronizada; no se puede confirmar el adeudo'];
    }

    if (in_array($estado, ['PAGADA', 'ANULADA'], true)) {
        return ['avisar' => false, 'pagada' => true, 'saldo' => 0.0, 'motivo' => "UISP marca la factura $estado"];
    }

    $saldoUisp = round((float)($fila['uisp_saldo'] ?? 0), 2);

    if (in_array($estado, ['PENDIENTE', 'PARCIAL'], true) && $saldoUisp > 0) {
        return ['avisar' => true, 'pagada' => false, 'saldo' => min($saldo, $saldoUisp), 'motivo' => null];
    }

    return ['avisar' => false, 'pagada' => false, 'saldo' => $saldo, 'motivo' => "La factura está $estado en UISP"];
}

/**
 * Encola el aviso "recibimos tu pago" de un pago ya guardado (oficina o UISP).
 * No avisa pagos que no son dinero (cortesía, saldo de UISP), pagos sin
 * confirmar ni pagos de hace más de 2 días (p. ej. al cargar pagos atrasados).
 *
 * @return bool true si se encoló un mensaje nuevo.
 */
function encolarPagoRecibido(mysqli $conexion, int $idPago): bool
{
    $stmt = $conexion->prepare("
        SELECT id_cliente, id_servicio, monto, fecha_pago, metodo_pago, estado_pago
        FROM pagos WHERE id_pago = ?
    ");
    $stmt->bind_param('i', $idPago);
    $stmt->execute();
    $pago = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (
        !$pago
        || $pago['estado_pago'] !== 'PAGADO'
        || in_array(strtoupper((string)$pago['metodo_pago']), UBB_METODOS_SIN_AVISO_PAGO, true)
        || $pago['id_servicio'] === null
        || strtotime((string)$pago['fecha_pago']) < strtotime('-2 days', strtotime('today'))
    ) {
        return false;
    }

    // Mensualidades a las que se aplicó y lo que les queda por pagar.
    $stmt = $conexion->prepare("
        SELECT o.id_obligacion, o.referencia_cobro,
               o.monto - COALESCE((
                   SELECT SUM(po2.monto_aplicado)
                   FROM pagos_obligaciones po2
                   INNER JOIN pagos p2 ON p2.id_pago = po2.id_pago
                   WHERE po2.id_obligacion = o.id_obligacion AND p2.estado_pago = 'PAGADO'
               ), 0) AS saldo
        FROM pagos_obligaciones po
        INNER JOIN obligaciones_pago o ON o.id_obligacion = po.id_obligacion
        WHERE po.id_pago = ?
        ORDER BY o.fecha_vencimiento, o.id_obligacion
    ");
    $stmt->bind_param('i', $idPago);
    $stmt->execute();
    $aplicadas = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    if (!$aplicadas) {
        return false;
    }

    $saldo = 0.0;
    foreach ($aplicadas as $a) {
        $saldo += max(0, (float)$a['saldo']);
    }

    return encolarNotificacion(
        $conexion,
        (int)$pago['id_cliente'],
        (int)$pago['id_servicio'],
        (int)$aplicadas[0]['id_obligacion'],
        'PAGO_RECIBIDO',
        'id-pago-' . $idPago,
        [
            'monto' => number_format((float)$pago['monto'], 2, '.', ','),
            'saldo' => number_format($saldo, 2, '.', ','),
            'referencia' => (string)$aplicadas[0]['referencia_cobro'],
        ]
    );
}

/**
 * Agrega un mensaje a la cola. Si ya existía (misma clave), no hace nada.
 *
 * @return bool true si se encoló un mensaje nuevo.
 */
function encolarNotificacion(
    mysqli $conexion,
    int $idCliente,
    int $idServicio,
    ?int $idObligacion,
    string $tipo,
    string $claveUnica,
    array $datos
): bool {
    if (!in_array($tipo, UBB_TIPOS_NOTIFICACION, true)) {
        throw new InvalidArgumentException("Tipo de notificación inválido: $tipo");
    }

    $json = json_encode($datos, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    $claveUnica = substr($tipo . ':' . $claveUnica, 0, 150);

    $stmt = $conexion->prepare("
        INSERT IGNORE INTO notificaciones_cola
            (id_cliente, id_servicio, id_obligacion, tipo, clave_unica, datos_json, estado)
        VALUES (?, ?, ?, ?, ?, ?, 'PENDIENTE')
    ");
    $stmt->bind_param('iiisss', $idCliente, $idServicio, $idObligacion, $tipo, $claveUnica, $json);
    $stmt->execute();
    $nueva = $stmt->affected_rows === 1;
    $stmt->close();

    return $nueva;
}

/**
 * Texto del mensaje para cada tipo de aviso.
 */
function redactarNotificacion(string $tipo, string $nombre, int $idServicio, array $d): string
{
    $saludo = 'Hola' . ($nombre !== '' ? ", $nombre" : '') . '. Te escribimos de UBB Comunicaciones.';
    $ref = $d['referencia'] ?? '';
    $pie = "\n\nSi ya realizaste tu pago, ignora este mensaje. Dudas: 238 211 4997.";

    return match ($tipo) {
        'RECORDATORIO_PREVIO' =>
            "$saludo\nTu mensualidad del servicio $idServicio vence el {$d['fecha']}. "
            . "Importe: \${$d['saldo']}. Referencia de pago: $ref" . $pie,
        'RECORDATORIO_HOY' =>
            "$saludo\nHoy vence tu mensualidad del servicio $idServicio. "
            . "Importe: \${$d['saldo']}. Referencia de pago: $ref" . $pie,
        'ULTIMO_AVISO' =>
            "$saludo\nHoy es el último día de tu periodo de gracia. Para evitar la suspensión "
            . "del servicio $idServicio, liquida \${$d['saldo']} con la referencia $ref" . $pie,
        'SUSPENSION' =>
            "$saludo\nTu servicio $idServicio fue suspendido por falta de pago. Saldo pendiente: "
            . "\${$d['saldo']}. Al pagar con la referencia $ref se reactiva automáticamente.",
        'PAGO_RECIBIDO' =>
            "$saludo\nRecibimos tu pago de \${$d['monto']} con referencia $ref. "
            . ((float)str_replace(',', '', (string)($d['saldo'] ?? '0')) > 0
                ? "Saldo restante: \${$d['saldo']}."
                : '¡Gracias, tu mensualidad quedó cubierta!'),
        default => throw new InvalidArgumentException("Tipo sin plantilla: $tipo"),
    };
}

/**
 * Normaliza un teléfono mexicano al formato internacional 52XXXXXXXXXX.
 * Devuelve null si no es un número de 10 dígitos válido.
 */
function normalizarTelefonoMx(?string $telefono): ?string
{
    $digitos = preg_replace('/\D+/', '', (string)$telefono);

    if (strlen($digitos) === 12 && str_starts_with($digitos, '52')) {
        $digitos = substr($digitos, 2);
    } elseif (strlen($digitos) === 13 && str_starts_with($digitos, '521')) {
        $digitos = substr($digitos, 3);
    }

    return strlen($digitos) === 10 ? '52' . $digitos : null;
}
