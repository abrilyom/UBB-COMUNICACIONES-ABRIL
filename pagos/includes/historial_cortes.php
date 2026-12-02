<?php
declare(strict_types=1);

/**
 * Cortes y reactivaciones de un cliente, para mostrarlos en su expediente.
 *
 * Solo lectura. Junta en una sola lista, de lo más reciente a lo más viejo:
 *   - lo que UBB Pagos le pidió a Grezz (solicitudes_estado_servicio) y lo
 *     que Grezz respondió;
 *   - los cortes que se propusieron para aprobación (cortes_por_aprobar) y
 *     no llegaron a enviarse (por aprobar, descartados, ya no aplicaban...).
 *     Los que sí se enviaron ya aparecen como solicitud, así que no se repiten.
 *
 * Si alguna de las tablas no existe todavía, esa parte se omite y la otra
 * se muestra igual.
 */

const HCORTES_ORIGENES = [
    'SUSPENSION_AUTOMATICA'   => 'Automática',
    'REACTIVACION_AUTOMATICA' => 'Automática',
    'CONCILIACION_AUTOMATICA' => 'Automática (al conciliar un pago)',
];

const HCORTES_ESTADOS_GREZZ = [
    'COMPLETADA' => ['Confirmada por RADIUS', 'pagado'],
    'SIMULADA'   => ['Simulación (no se envió)', 'neutral'],
    'PENDIENTE'  => ['Esperando a RADIUS', 'pendiente'],
    'RECHAZADA'  => ['Rechazada por RADIUS', 'cancelado'],
];

const HCORTES_ESTADOS_PROPUESTA = [
    'POR_APROBAR'  => ['Corte por aprobar', 'pendiente'],
    'APROBADO'     => ['Corte aprobado, se envía en la siguiente ejecución', 'pendiente'],
    'DESCARTADO'   => ['Corte descartado', 'neutral'],
    'YA_NO_APLICA' => ['Corte propuesto, ya no aplicaba', 'neutral'],
    'VENCIDO'      => ['Corte propuesto, nadie lo decidió ese día', 'neutral'],
];

/**
 * @return array{eventos: array<int, array<string, mixed>>, avisos: string[]}
 */
function historialCortesCliente(mysqli $conexion, int $idCliente, int $limite = 60): array
{
    $eventos = [];
    $avisos = [];

    // 1. Solicitudes a Grezz.
    try {
        $stmt = $conexion->prepare("
            SELECT id_servicio, tipo_servicio, accion, motivo, referencia_pago,
                   usuario_solicitante, estado, mensaje_respuesta, respuesta_json,
                   fecha_solicitud, fecha_respuesta
            FROM solicitudes_estado_servicio
            WHERE id_cliente = ?
            ORDER BY fecha_solicitud DESC
            LIMIT ?
        ");
        $idTexto = (string)$idCliente;
        $stmt->bind_param('si', $idTexto, $limite);
        $stmt->execute();
        $filas = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();

        foreach ($filas as $f) {
            $usuario = (string)($f['usuario_solicitante'] ?? '');
            $automatica = isset(HCORTES_ORIGENES[$usuario]);
            [$estadoTexto, $estadoClase] = HCORTES_ESTADOS_GREZZ[$f['estado']]
                ?? [(string)$f['estado'], 'neutral'];

            $json = json_decode((string)($f['respuesta_json'] ?? ''), true);
            $resultadoGrezz = is_array($json) ? (string)($json['resultado'] ?? '') : '';

            $detalle = array_filter([
                (string)($f['motivo'] ?? ''),
                $f['referencia_pago'] ? 'Pago ' . $f['referencia_pago'] : '',
                (string)($f['mensaje_respuesta'] ?? ''),
                $resultadoGrezz !== '' && stripos((string)$f['mensaje_respuesta'], $resultadoGrezz) === false
                    ? 'RADIUS: ' . $resultadoGrezz : '',
            ]);

            $eventos[] = [
                'fecha'        => (string)$f['fecha_solicitud'],
                'id_servicio'  => (int)$f['id_servicio'],
                'accion'       => $f['accion'] === 'REACTIVAR' ? 'Reactivación' : 'Suspensión',
                'accion_clase' => $f['accion'] === 'REACTIVAR' ? 'activo' : 'suspendido',
                'origen'       => $automatica
                    ? HCORTES_ORIGENES[$usuario]
                    : 'Manual' . ($usuario !== '' ? ': ' . $usuario : ''),
                'automatica'   => $automatica,
                'estado'       => $estadoTexto,
                'estado_clase' => $estadoClase,
                'respuesta'    => (string)($f['fecha_respuesta'] ?? ''),
                'detalle'      => implode(' · ', $detalle),
            ];
        }
    } catch (Throwable $e) {
        error_log("Historial de cortes, cliente {$idCliente}: " . $e->getMessage());
        $avisos[] = 'No se pudieron leer las solicitudes a RADIUS.';
    }

    // 2. Cortes propuestos que no se enviaron.
    try {
        $stmt = $conexion->prepare("
            SELECT fecha, id_servicio, saldo_vencido, vencimiento, motivo,
                   estado, decidido_por, decidido_en, nota, creado_en
            FROM cortes_por_aprobar
            WHERE id_cliente = ?
              AND estado <> 'ENVIADO'
            ORDER BY fecha DESC
            LIMIT ?
        ");
        $stmt->bind_param('ii', $idCliente, $limite);
        $stmt->execute();
        $filas = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();

        foreach ($filas as $f) {
            [$estadoTexto, $estadoClase] = HCORTES_ESTADOS_PROPUESTA[$f['estado']]
                ?? [(string)$f['estado'], 'neutral'];

            $detalle = array_filter([
                'Debía $' . number_format((float)$f['saldo_vencido'], 2)
                    . ', vencida desde ' . $f['vencimiento'],
                (string)($f['motivo'] ?? ''),
                $f['decidido_por'] ? 'Decidió: ' . $f['decidido_por'] : '',
                (string)($f['nota'] ?? ''),
            ]);

            $eventos[] = [
                'fecha'        => (string)$f['creado_en'],
                'id_servicio'  => (int)$f['id_servicio'],
                'accion'       => 'Propuesta de corte',
                'accion_clase' => 'pendiente',
                'origen'       => 'Automática (revisión diaria)',
                'automatica'   => true,
                'estado'       => $estadoTexto,
                'estado_clase' => $estadoClase,
                'respuesta'    => (string)($f['decidido_en'] ?? ''),
                'detalle'      => implode(' · ', $detalle),
            ];
        }
    } catch (Throwable $e) {
        // La tabla llega con la migración 2026-12-12; sin ella solo se omite.
        error_log("Historial de cortes (propuestas), cliente {$idCliente}: " . $e->getMessage());
    }

    usort($eventos, fn($a, $b) => strcmp($b['fecha'], $a['fecha']));

    return ['eventos' => array_slice($eventos, 0, $limite), 'avisos' => $avisos];
}

/**
 * Desde qué día se puede cortar cada servicio: la mensualidad pendiente más
 * antigua más los días de gracia. Usa las obligaciones ya cargadas del cliente.
 *
 * @param array<int, array<string, mixed>> $obligaciones
 * @return array<int, array{vencimiento: string, corte: string, ya_toca: bool}>
 */
function proximosCortesCliente(array $obligaciones, int $diasGracia): array
{
    $masAntigua = [];
    foreach ($obligaciones as $o) {
        if (($o['concepto'] ?? '') !== 'MENSUALIDAD' || ($o['estado'] ?? '') !== 'PENDIENTE') {
            continue;
        }
        $id = (int)$o['id_servicio'];
        $venc = (string)$o['fecha_vencimiento'];
        if ($venc !== '' && (!isset($masAntigua[$id]) || $venc < $masAntigua[$id])) {
            $masAntigua[$id] = $venc;
        }
    }

    $hoy = (new DateTimeImmutable('today'))->format('Y-m-d');
    $r = [];
    foreach ($masAntigua as $id => $venc) {
        $corte = (new DateTimeImmutable($venc))->modify("+{$diasGracia} days")->format('Y-m-d');
        $r[$id] = ['vencimiento' => $venc, 'corte' => $corte, 'ya_toca' => $corte <= $hoy];
    }
    return $r;
}
