<?php
declare(strict_types=1);

/*
 * Frenos antes de cortar (acordados el 01/12/2026):
 *
 * 1. CONFIRMAR EL ADEUDO CON SU FUENTE. Cada mensualidad vencida se revisa
 *    contra su factura:
 *      - Factura de UISP (obligaciones_pago.uisp_invoice_id): MANDA UISP
 *        (decidido el 01/12/2026). Si UISP la marca PAGADA o ANULADA, no se
 *        debe y no se corta (aunque Pagos no tenga el pago: p. ej. se pagó
 *        por adelantado antes de que existieran las mensualidades). Si está
 *        PENDIENTE o PARCIAL, se debe el saldo que dice UISP. La
 *        sincronización de facturas tiene que haber corrido bien en las
 *        últimas 24 horas y la factura ser de los últimos 60 días; si no, no
 *        se corta.
 *      - Factura de la plataforma de Jamileth (obligaciones_pago.id_factura):
 *        los pagos de esas facturas los maneja UBB, así que el saldo de
 *        Pagos es el bueno.
 *      - Mensualidad sin factura (por plan): no hay con qué confirmarla y no
 *        se corta.
 *
 * 2. CORTES AUTOMÁTICOS (decidido el 02/12/2026): nadie tiene que aprobar.
 *    suspender_vencidos.php --confirmar --enviar, en la madrugada, corta todo
 *    lo que pasa las revisiones (máximo UBB_MAX_SUSPENSIONES por madrugada).
 *    Opcional: con UBB_CORTES_CON_APROBACION=1 (en el proceso y en la
 *    página) vuelve el modo con aprobación: cada corte queda POR_APROBAR en
 *    cortes_por_aprobar y una persona lo aprueba en Cortes y reactivaciones.
 */

/** Horas máximas desde la última sincronización de una factura de UISP. */
const UBB_HORAS_SINCRONIZACION_UISP = 24;

const UBB_ESTADOS_PROPUESTA = [
    'POR_APROBAR' => 'Por aprobar',
    'APROBADO' => 'Aprobado, se envía en la siguiente ejecución',
    'DESCARTADO' => 'Descartado',
    'ENVIADO' => 'Enviado a RADIUS',
    'YA_NO_APLICA' => 'Ya no aplica (pagó o cambió algo)',
    'VENCIDO' => 'No se decidió ese día',
];

/** Por defecto los cortes son automáticos; la aprobación es opcional. */
function cortesConAprobacion(): bool
{
    return getenv('UBB_CORTES_CON_APROBACION') === '1';
}

/**
 * Revisa que cada mensualidad vencida del servicio esté respaldada por su
 * factura.
 *
 * @return array{ok: bool, motivo: ?string, mensualidades: array<int, array>}
 */
function confirmarAdeudoConFacturas(
    mysqli $conexion,
    int $idServicio,
    string $limite,
    string $desde,
    ?mysqli $plataforma = null
): array {
    $stmt = $conexion->prepare("
        SELECT o.id_obligacion, o.fecha_vencimiento, o.monto, o.uisp_invoice_id, o.id_factura,
               o.cargo_reconexion,
               COALESCE(a.total_pagado, 0) AS pagado,
               f.numero AS uisp_numero, f.estado AS uisp_estado, f.saldo AS uisp_saldo,
               f.total AS uisp_total, f.descuento AS uisp_descuento, f.pagado AS uisp_pagado,
               f.conceptos_json AS uisp_conceptos,
               DATE(f.fecha_emision) AS uisp_emision, f.pagos_json AS uisp_pagos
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
    $saldoACortar = 0.0;
    $hayAdeudoConfirmado = false;
    $todasPagadasEnUisp = (bool)$filas;
    $motivoDuda = null;

    foreach ($filas as $f) {
        $saldo = round((float)$f['monto'] - (float)$f['pagado'], 2);
        $m = [
            'id_obligacion' => (int)$f['id_obligacion'],
            'vencimiento' => (string)$f['fecha_vencimiento'],
            'monto' => (float)$f['monto'],
            'pagado' => (float)$f['pagado'],
            'saldo' => $saldo,
            'estado' => 'DUDA', // DEBE, PAGADA_UISP o DUDA
        ];

        if ($f['uisp_invoice_id'] !== null) {
            // Se factura en UISP: manda UISP (decidido el 01/12/2026).
            $numero = (string)($f['uisp_numero'] ?: $f['uisp_invoice_id']);
            $m['factura'] = "UISP $numero";

            if ($f['uisp_estado'] === null) {
                $m['confirmacion'] = "La factura $numero de UISP no está sincronizada";
            } elseif (!$sincronizacionVigente) {
                $m['confirmacion'] = 'Las facturas de UISP no se sincronizan bien desde '
                    . ($ultimaSincronizacion ?? 'nunca') . ' (proceso FACTURAS_UISP)';
            } elseif ((string)$f['uisp_emision'] < $emitidaDesde) {
                $m['confirmacion'] = "La factura $numero es del {$f['uisp_emision']}, más vieja de lo que se sincroniza con UISP";
            } else {
                $m['factura'] .= " ({$f['uisp_estado']}, saldo $" . number_format((float)$f['uisp_saldo'], 2) . ')';

                if (in_array($f['uisp_estado'], ['PAGADA', 'ANULADA'], true)) {
                    $m['estado'] = 'PAGADA_UISP';
                    $m['confirmacion'] = "UISP la marca {$f['uisp_estado']}";
                } elseif (in_array($f['uisp_estado'], ['PENDIENTE', 'PARCIAL'], true) && (float)$f['uisp_saldo'] > 0) {
                    // Solo cuenta la mensualidad (regla del ingeniero, 01/12/2026): lo
                    // pagado se aplica primero al servicio; otros cargos de la factura
                    // (reconexión, cambio de domicilio…) no causan corte.
                    $servicio = mensualidadDeFacturaUisp((string)$f['uisp_conceptos'], (float)$f['uisp_total'])
                        - (float)$f['uisp_descuento'];
                    $saldoServicio = round(min((float)$f['uisp_saldo'], max(0, $servicio - (float)$f['uisp_pagado'])), 2);

                    if ($saldoServicio > 0) {
                        $m['estado'] = 'DEBE';
                        $m['saldo'] = $saldoServicio;
                        $m['confirmacion'] = null;
                    } else {
                        $m['estado'] = 'CUBIERTA';
                        $m['confirmacion'] = 'La mensualidad está pagada; solo debe otros cargos';
                    }
                } else {
                    $m['confirmacion'] = "La factura $numero está {$f['uisp_estado']} en UISP";
                }
            }
        } elseif ($f['id_factura'] !== null) {
            // Factura de la plataforma: los pagos los maneja UBB. La mensualidad
            // es el total menos facturas_cargos (Jamileth, 01/12/2026), y lo pagado
            // se aplica primero a la mensualidad.
            $m['factura'] = 'Plataforma, factura ' . $f['id_factura'];
            $cargos = $plataforma !== null ? cargosFacturaPlataforma($plataforma, (int)$f['id_factura']) : null;

            if ($cargos === null) {
                $m['confirmacion'] = 'No se pudieron leer los cargos de la factura en la plataforma';
            } else {
                $mensualidad = (float)$f['monto'] - (float)$f['cargo_reconexion'] - $cargos;
                $saldoServicio = round(max(0, $mensualidad - (float)$f['pagado']), 2);

                if ($saldoServicio > 0) {
                    $m['estado'] = 'DEBE';
                    $m['saldo'] = $saldoServicio;
                    $m['confirmacion'] = null;
                } else {
                    $m['estado'] = 'CUBIERTA';
                    $m['confirmacion'] = 'La mensualidad está pagada; solo debe otros cargos';
                }
            }
        } else {
            $m['factura'] = 'Sin factura (mensualidad por plan)';
            $m['confirmacion'] = 'No tiene factura de UISP ni de la plataforma para confirmar el adeudo';
        }

        if ($m['estado'] === 'DEBE') {
            $hayAdeudoConfirmado = true;
            $saldoACortar += $m['saldo'];
        } elseif ($m['estado'] === 'DUDA') {
            $motivoDuda ??= $m['confirmacion'];
        }

        if (!in_array($m['estado'], ['PAGADA_UISP', 'CUBIERTA'], true)) {
            $todasPagadasEnUisp = false;
        }

        $mensualidades[] = $m;
    }

    // Se corta si al menos una mensualidad vencida se debe de verdad. Las que
    // UISP da por pagadas, o cuya mensualidad ya está cubierta (solo deben
    // otros cargos), no cuentan. Si alguna está en duda, no se corta.
    if (!$filas) {
        $motivo = 'No se encontraron las mensualidades vencidas';
    } elseif ($todasPagadasEnUisp) {
        $motivo = 'Mensualidad pagada (en UISP, o solo debe otros cargos)';
    } elseif ($motivoDuda !== null) {
        $motivo = $motivoDuda;
    } elseif (!$hayAdeudoConfirmado) {
        $motivo = 'Ninguna mensualidad vencida tiene adeudo confirmado';
    } else {
        $motivo = null;
    }

    return [
        'ok' => $motivo === null,
        'pagado_en_uisp' => $todasPagadasEnUisp,
        'motivo' => $motivo,
        'saldo' => round($saldoACortar, 2),
        'mensualidades' => $mensualidades,
    ];
}

/**
 * Importe de la mensualidad dentro de una factura de UISP: la suma de los
 * conceptos de tipo "service". Si no hay conceptos legibles, el total.
 */
function mensualidadDeFacturaUisp(string $conceptosJson, float $total): float
{
    $conceptos = json_decode($conceptosJson, true);

    if (!is_array($conceptos) || !$conceptos) {
        return $total;
    }

    $servicio = 0.0;
    $hayServicio = false;

    foreach ($conceptos as $c) {
        if (($c['tipo'] ?? null) === 'service') {
            $servicio += (float)($c['total'] ?? 0);
            $hayServicio = true;
        }
    }

    return $hayServicio ? $servicio : $total;
}

/**
 * Suma de los cargos de una factura de la plataforma (facturas_cargos:
 * RECONEXION, CAMBIO_PAQUETE, EQUIPO_DANADO, OTRO). Solo lectura.
 * null si no se pudo consultar.
 */
function cargosFacturaPlataforma(mysqli $plataforma, int $idFactura): ?float
{
    try {
        $stmt = $plataforma->prepare('SELECT COALESCE(SUM(importe), 0) FROM facturas_cargos WHERE id_factura = ?');
        $stmt->bind_param('i', $idFactura);
        $stmt->execute();
        $suma = (float)$stmt->get_result()->fetch_row()[0];
        $stmt->close();

        return $suma;
    } catch (Throwable $e) {
        return null;
    }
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
