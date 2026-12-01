<?php
declare(strict_types=1);

/*
 * Frenos antes de cortar (acordados el 01/12/2026):
 *
 * 1. CONFIRMAR EL ADEUDO CON SU FUENTE. Cada mensualidad vencida tiene que
 *    estar respaldada por una factura que también diga que falta pagar:
 *      - Factura de UISP (obligaciones_pago.uisp_invoice_id): la copia en
 *        uisp_facturas debe estar PENDIENTE o PARCIAL, con el mismo saldo
 *        (±$1); la sincronización de facturas tiene que haber corrido bien en
 *        las últimas 24 horas y la factura ser de los últimos 60 días. Si UISP la marca pagada o
 *        anulada, o el saldo no coincide, no se corta.
 *      - Factura de la plataforma de Jamileth (obligaciones_pago.id_factura):
 *        los pagos de esas facturas los maneja UBB, así que el saldo de
 *        Pagos es el bueno.
 *      - Mensualidad sin factura (por plan): no hay con qué confirmarla y no
 *        se corta.
 *
 * 2. CORTES CON APROBACIÓN. Salvo que el proceso corra con
 *    UBB_CORTES_AUTOMATICOS=1, suspender_vencidos.php no corta solo: deja
 *    cada corte POR_APROBAR en cortes_por_aprobar con el detalle (mensualidad,
 *    factura, pagos). Una persona lo aprueba o lo descarta en Cortes y
 *    reactivaciones, y la siguiente ejecución envía a Grezz solo los
 *    aprobados del día, revisando todo otra vez.
 */

/** Diferencia máxima aceptada entre el saldo de Pagos y el de UISP. */
const UBB_TOLERANCIA_SALDO_UISP = 1.00;

/** Horas máximas desde la última sincronización de una factura de UISP. */
const UBB_HORAS_SINCRONIZACION_UISP = 24;

const UBB_ESTADOS_PROPUESTA = [
    'POR_APROBAR' => 'Por aprobar',
    'APROBADO' => 'Aprobado, se envía en la siguiente ejecución',
    'DESCARTADO' => 'Descartado',
    'ENVIADO' => 'Enviado a Grezz',
    'YA_NO_APLICA' => 'Ya no aplica (pagó o cambió algo)',
    'VENCIDO' => 'No se decidió ese día',
];

function cortesConAprobacion(): bool
{
    return getenv('UBB_CORTES_AUTOMATICOS') !== '1';
}

/**
 * Revisa que cada mensualidad vencida del servicio esté respaldada por su
 * factura.
 *
 * @return array{ok: bool, motivo: ?string, mensualidades: array<int, array>}
 */
function confirmarAdeudoConFacturas(mysqli $conexion, int $idServicio, string $limite, string $desde): array
{
    $stmt = $conexion->prepare("
        SELECT o.id_obligacion, o.fecha_vencimiento, o.monto, o.uisp_invoice_id, o.id_factura,
               COALESCE(a.total_pagado, 0) AS pagado,
               f.numero AS uisp_numero, f.estado AS uisp_estado, f.saldo AS uisp_saldo,
               f.total AS uisp_total, DATE(f.fecha_emision) AS uisp_emision, f.pagos_json AS uisp_pagos
        FROM obligaciones_pago o
        LEFT JOIN (
            SELECT po.id_obligacion, SUM(po.monto_aplicado) AS total_pagado
            FROM pagos_obligaciones po
            INNER JOIN pagos p ON p.id_pago = po.id_pago
            WHERE p.estado_pago = 'PAGADO'
            GROUP BY po.id_obligacion
        ) a ON a.id_obligacion = o.id_obligacion
        LEFT JOIN uisp_facturas f ON f.uisp_invoice_id = o.uisp_invoice_id
        WHERE o.id_servicio = ?
          AND o.concepto = 'MENSUALIDAD'
          AND o.estado = 'PENDIENTE'
          AND o.fecha_vencimiento < ?
          AND o.fecha_vencimiento >= ?
          AND o.monto > COALESCE(a.total_pagado, 0)
        ORDER BY o.fecha_vencimiento
    ");
    $stmt->bind_param('iss', $idServicio, $limite, $desde);
    $stmt->execute();
    $filas = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    // uisp_facturas.sincronizado_en solo cambia cuando la factura cambia, así
    // que lo que se revisa es que la sincronización de facturas haya corrido
    // bien en las últimas horas y que la factura esté dentro de lo que revisa
    // (las emitidas en los últimos UBB_UISP_FACTURAS_DIAS días, 62).
    $ultimaSincronizacion = ultimaSincronizacionFacturasUisp($conexion);
    $sincronizacionVigente = $ultimaSincronizacion !== null
        && $ultimaSincronizacion >= (new DateTimeImmutable('-' . UBB_HORAS_SINCRONIZACION_UISP . ' hours'))->format('Y-m-d H:i:s');
    $diasSincronizados = max(1, (int)(getenv('UBB_UISP_FACTURAS_DIAS') ?: 62)) - 2;
    $emitidaDesde = (new DateTimeImmutable("-$diasSincronizados days"))->format('Y-m-d');
    $mensualidades = [];
    $motivo = null;

    foreach ($filas as $f) {
        $saldo = round((float)$f['monto'] - (float)$f['pagado'], 2);
        $m = [
            'id_obligacion' => (int)$f['id_obligacion'],
            'vencimiento' => (string)$f['fecha_vencimiento'],
            'monto' => (float)$f['monto'],
            'pagado' => (float)$f['pagado'],
            'saldo' => $saldo,
        ];

        if ($f['uisp_invoice_id'] !== null) {
            $numero = (string)($f['uisp_numero'] ?: $f['uisp_invoice_id']);
            $m['factura'] = "UISP $numero";

            if ($f['uisp_estado'] === null) {
                $m['confirmacion'] = 'La factura de UISP no está sincronizada';
            } else {
                $m['factura'] .= " ({$f['uisp_estado']}, saldo $" . number_format((float)$f['uisp_saldo'], 2) . ')';

                if (!in_array($f['uisp_estado'], ['PENDIENTE', 'PARCIAL'], true)) {
                    $m['confirmacion'] = $f['uisp_estado'] === 'PAGADA'
                        ? "UISP marca pagada la factura $numero: falta aplicar el pago en Pagos ("
                            . explicarPagosUisp($conexion, (string)$f['uisp_pagos']) . ')'
                        : "La factura $numero está {$f['uisp_estado']} en UISP";
                } elseif (abs((float)$f['uisp_saldo'] - $saldo) > UBB_TOLERANCIA_SALDO_UISP) {
                    $m['confirmacion'] = sprintf(
                        'El saldo no coincide: Pagos $%s, UISP $%s (factura %s)',
                        number_format($saldo, 2),
                        number_format((float)$f['uisp_saldo'], 2),
                        $numero
                    );
                } elseif (!$sincronizacionVigente) {
                    $m['confirmacion'] = 'Las facturas de UISP no se sincronizan bien desde '
                        . ($ultimaSincronizacion ?? 'nunca') . ' (proceso FACTURAS_UISP)';
                } elseif ((string)$f['uisp_emision'] < $emitidaDesde) {
                    $m['confirmacion'] = "La factura $numero es del {$f['uisp_emision']}, más vieja de lo que se sincroniza con UISP";
                } else {
                    $m['confirmacion'] = null; // Confirmada.
                }
            }
        } elseif ($f['id_factura'] !== null) {
            $m['factura'] = 'Plataforma, factura ' . $f['id_factura'];
            $m['confirmacion'] = null; // Los pagos de estas facturas los maneja UBB.
        } else {
            $m['factura'] = 'Sin factura (mensualidad por plan)';
            $m['confirmacion'] = 'No tiene factura de UISP ni de la plataforma para confirmar el adeudo';
        }

        $motivo ??= $m['confirmacion'];
        $mensualidades[] = $m;
    }

    if (!$filas) {
        $motivo = 'No se encontraron las mensualidades vencidas';
    }

    return ['ok' => $motivo === null, 'motivo' => $motivo, 'mensualidades' => $mensualidades];
}

/**
 * Qué pasó en Pagos con los pagos de UISP que cubren una factura: si están
 * en Revisión UISP (y por qué), si se aplicaron a otra mensualidad o si no
 * se han importado.
 */
function explicarPagosUisp(mysqli $conexion, string $pagosJson): string
{
    $pagos = json_decode($pagosJson, true);

    if (!is_array($pagos) || !$pagos) {
        return 'UISP no indica con qué pago';
    }

    $stmt = $conexion->prepare("
        SELECT estado_aplicacion, motivo_revision, id_pago_ubb
        FROM uisp_pagos_importacion
        WHERE uisp_payment_id = ?
        LIMIT 1
    ");
    $partes = [];

    foreach ($pagos as $p) {
        $idPago = (int)($p['pago'] ?? 0);
        $texto = "pago UISP $idPago por $" . number_format((float)($p['monto'] ?? 0), 2) . ': ';

        $stmt->bind_param('i', $idPago);
        $stmt->execute();
        $fila = $stmt->get_result()->fetch_assoc();

        if (!$fila) {
            $texto .= 'todavía no se importa a Pagos';
        } elseif ($fila['estado_aplicacion'] === 'REVISION') {
            $texto .= 'está en Revisión UISP' . ($fila['motivo_revision'] ? ' (' . $fila['motivo_revision'] . ')' : '');
        } elseif ($fila['estado_aplicacion'] === 'APLICADO') {
            $texto .= 'se aplicó en Pagos (pago ' . $fila['id_pago_ubb'] . '), pero a otra mensualidad o por otro monto';
        } elseif ($fila['estado_aplicacion'] === 'HISTORICO') {
            $texto .= 'quedó como histórico (no se aplicó a mensualidades)';
        } else {
            $texto .= 'importado, sin aplicar todavía';
        }

        $partes[] = $texto;
    }

    $stmt->close();

    return implode('; ', $partes);
}

/** Fin de la última sincronización de facturas de UISP que se guardó sin errores. */
function ultimaSincronizacionFacturasUisp(mysqli $conexion): ?string
{
    static $cache = false;

    if ($cache === false) {
        $r = $conexion->query("
            SELECT MAX(fecha_fin) FROM automatizacion_ejecuciones
            WHERE proceso = 'FACTURAS_UISP' AND modo = 'CONFIRMADO' AND resultado = 'EXITOSA'
        ");
        $cache = $r->fetch_row()[0] ?? null;
    }

    return $cache;
}

/** Últimos pagos del servicio, para que quien aprueba vea qué se ha pagado. */
function ultimosPagosServicio(mysqli $conexion, int $idServicio, int $limite = 4): array
{
    $stmt = $conexion->prepare("
        SELECT id_pago, DATE(fecha_pago) AS fecha, monto, metodo_pago, estado_pago
        FROM pagos
        WHERE id_servicio = ?
        ORDER BY fecha_pago DESC
        LIMIT ?
    ");
    $stmt->bind_param('ii', $idServicio, $limite);
    $stmt->execute();
    $pagos = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    return $pagos;
}

/** Los POR_APROBAR o APROBADO de días anteriores ya no se envían. */
function cerrarPropuestasAnteriores(mysqli $conexion, string $hoy): int
{
    $stmt = $conexion->prepare("
        UPDATE cortes_por_aprobar
        SET estado = 'VENCIDO'
        WHERE fecha < ? AND estado IN ('POR_APROBAR', 'APROBADO')
    ");
    $stmt->bind_param('s', $hoy);
    $stmt->execute();
    $cambiadas = $stmt->affected_rows;
    $stmt->close();

    return $cambiadas;
}

function propuestaDeHoy(mysqli $conexion, int $idServicio, string $hoy): ?array
{
    $stmt = $conexion->prepare("
        SELECT * FROM cortes_por_aprobar WHERE fecha = ? AND id_servicio = ? LIMIT 1
    ");
    $stmt->bind_param('si', $hoy, $idServicio);
    $stmt->execute();
    $fila = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    return $fila ?: null;
}

/** Crea la propuesta del día o actualiza su detalle (sin tocar la decisión). */
function guardarPropuestaCorte(
    mysqli $conexion,
    string $hoy,
    int $idServicio,
    int $idCliente,
    float $saldo,
    string $vencimiento,
    string $referencia,
    string $motivo,
    array $detalle
): void {
    $json = json_encode($detalle, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $stmt = $conexion->prepare("
        INSERT INTO cortes_por_aprobar
            (fecha, id_servicio, id_cliente, saldo_vencido, vencimiento, referencia, motivo, detalle_json)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE
            saldo_vencido = VALUES(saldo_vencido),
            vencimiento = VALUES(vencimiento),
            referencia = VALUES(referencia),
            motivo = VALUES(motivo),
            detalle_json = VALUES(detalle_json),
            estado = IF(estado = 'YA_NO_APLICA', 'POR_APROBAR', estado)
    ");
    $stmt->bind_param('siidssss', $hoy, $idServicio, $idCliente, $saldo, $vencimiento, $referencia, $motivo, $json);
    $stmt->execute();
    $stmt->close();
}

function marcarPropuestaEnviada(mysqli $conexion, int $idPropuesta, ?string $idSolicitud, string $nota): void
{
    $estado = $idSolicitud !== null ? 'ENVIADO' : 'APROBADO';
    $stmt = $conexion->prepare("
        UPDATE cortes_por_aprobar SET estado = ?, id_solicitud = ?, nota = ? WHERE id_propuesta = ?
    ");
    $stmt->bind_param('sssi', $estado, $idSolicitud, $nota, $idPropuesta);
    $stmt->execute();
    $stmt->close();
}

/**
 * Las propuestas de hoy que ya no salieron como candidatas (pagó, ya está
 * cortado, cambió algo) pasan a YA_NO_APLICA.
 *
 * @param int[] $idsVigentes servicios que esta ejecución volvió a proponer o envió
 */
function marcarPropuestasSinEfecto(mysqli $conexion, string $hoy, array $idsVigentes): int
{
    $excluir = $idsVigentes ? ' AND id_servicio NOT IN (' . implode(',', array_map('intval', $idsVigentes)) . ')' : '';
    $stmt = $conexion->prepare("
        UPDATE cortes_por_aprobar
        SET estado = 'YA_NO_APLICA'
        WHERE fecha = ? AND estado IN ('POR_APROBAR', 'APROBADO')$excluir
    ");
    $stmt->bind_param('s', $hoy);
    $stmt->execute();
    $cambiadas = $stmt->affected_rows;
    $stmt->close();

    return $cambiadas;
}

/** Cortes enviados hoy por la suspensión automática (para el máximo diario). */
function cortesEnviadosHoy(mysqli $conexion): int
{
    $r = $conexion->query("
        SELECT COUNT(*) FROM solicitudes_estado_servicio
        WHERE accion = 'SUSPENDER'
          AND usuario_solicitante = 'SUSPENSION_AUTOMATICA'
          AND estado IN ('PENDIENTE', 'COMPLETADA')
          AND fecha_solicitud >= CURDATE()
    ");

    return (int)$r->fetch_row()[0];
}
