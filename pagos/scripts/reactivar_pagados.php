<?php
declare(strict_types=1);

/*
 * REACTIVACIÓN AUTOMÁTICA DE LOS SERVICIOS QUE YA PAGARON
 *
 * conciliar_automatico.php solo reactiva lo que se paga por el banco. Este
 * proceso cubre todo lo demás (Registrar pago en ventanilla, pagos de UISP o
 * cualquier otro origen): busca los servicios que UBB Pagos cortó y que ya
 * pagaron, y le pide a Grezz que los reactive.
 *
 * Un servicio se reactiva solo si se cumplen TODAS estas condiciones:
 *   - Grezz lo reporta SUSPENDIDO y no lo cortaron desde su panel ni desde
 *     UISP (suspendido_por = PAGOS o sin dato).
 *   - La última solicitud de UBB Pagos para ese servicio es una SUSPENDER
 *     COMPLETADA: fue UBB Pagos quien lo cortó.
 *   - Tiene un pago PAGADO (que no sea cortesía) con fecha del día del corte
 *     o posterior. Sin esto no se reactiva: después del corte,
 *     meses_sin_servicio.php cancela los meses anteriores y la mensualidad
 *     del mes actual tarda en vencer, así que "no debe nada vencido" no
 *     basta para saber que pagó.
 *   - No le queda ninguna mensualidad pendiente con saldo que ya haya
 *     vencido (hoy o antes): al reactivar se cobra el mes actual completo,
 *     con su reconexión. Las que UISP da por pagadas o anuladas no cuentan
 *     (manda UISP).
 *   - Es de un tipo habilitado (UBB_TIPOS_AUTOMATICOS), está en el grupo
 *     piloto y no es un servicio protegido (lo revisa solicitarCambioServicio).
 *
 * Si la última solicitud ya es una REACTIVAR (pendiente o rechazada), no se
 * vuelve a enviar: recuperar_pendientes.php reintenta las pendientes y las
 * rechazadas salen en el tablero ("pagaron y siguen cortados"). Después de
 * 24 horas se intenta otra vez.
 *
 * Si Grezz no responde, no se envía nada.
 *
 * Uso:
 *   php reactivar_pagados.php               (simulación, no envía nada)
 *   php reactivar_pagados.php --confirmar   (envía las reactivaciones)
 *   --servicio=N                            (solo ese servicio)
 *
 * Como todo lo de Grezz, es simulación salvo con UBB_GREZZ_REAL=1.
 */

require_once __DIR__ . '/../includes/entorno_cli.php';
require_once __DIR__ . '/../includes/conciliacion.php';
require_once __DIR__ . '/../includes/automatizacion_servicios.php';

const RP_PROCESO = 'REACTIVACION';
const RP_USUARIO = 'REACTIVACION_AUTOMATICA';
const RP_HORAS_REINTENTO = 24;

$opciones = array_slice($argv, 1);
// --servicio=N: solo ese servicio (pruebas, p. ej. el 1339 de Grezz).
$soloServicio = 0;

foreach ($opciones as $opcion) {
    if (str_starts_with($opcion, '--servicio=')) {
        $soloServicio = (int)filter_var(substr($opcion, 11), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($soloServicio === 0) {
            fwrite(STDERR, "--servicio necesita un número de servicio.\n");
            exit(1);
        }
        continue;
    }
    if ($opcion !== '--confirmar') {
        fwrite(STDERR, "Opción desconocida: $opcion\n");
        exit(1);
    }
}

$confirmar = in_array('--confirmar', $opciones, true);
$nombreBloqueo = 'ubb_reactivacion_automatica';
$conexion = null;
$bloqueo = false;
$inicio = new DateTimeImmutable();

$contadores = [
    'suspendidos_grezz' => 0,
    'no_cortados_por_pagos' => 0,
    'sin_pago_despues_del_corte' => 0,
    'con_saldo_vencido' => 0,
    'reactivacion_reciente' => 0,
    'tipo_manual' => 0,
    'solicitadas' => 0,
    'no_registradas' => 0,
];

try {
    $conexion = conectarPagosCli();
    obtenerBloqueoScript($conexion, $nombreBloqueo);
    $bloqueo = true;

    echo $confirmar
        ? "MODO: CONFIRMAR (se enviarán solicitudes a Grezz)\n"
        : "MODO: SIMULACIÓN (no se enviará nada)\n";
    echo 'Grezz: ' . (GREZZ_SIMULAR ? 'simulación' : 'REAL') . "\n\n";
    if ($soloServicio > 0) {
        echo "SOLO EL SERVICIO $soloServicio (--servicio): los demás no se tocan.\n\n";
    }

    $serviciosGrezz = serviciosGrezz();

    if ($serviciosGrezz === null) {
        throw new RuntimeException(
            'No fue posible consultar el estado de los servicios en Grezz. '
            . 'No se envió ninguna reactivación.'
        );
    }

    // Servicios que Grezz reporta suspendidos.
    $suspendidos = [];

    foreach ($serviciosGrezz as $s) {
        $id = filter_var($s['id_servicio'] ?? null, FILTER_VALIDATE_INT);

        if ($soloServicio > 0 && (int)$id !== $soloServicio) {
            continue;
        }

        if ($id && strtoupper((string)($s['estado_actual'] ?? '')) === 'SUSPENDIDO') {
            $suspendidos[(int)$id] = $s;
        }
    }

    $contadores['suspendidos_grezz'] = count($suspendidos);
    echo "Servicios suspendidos en Grezz: " . count($suspendidos) . "\n\n";

    if (!$suspendidos) {
        echo "No hay servicios suspendidos.\n";
        registrarEjecucion($conexion, RP_PROCESO, $confirmar, $inicio, $contadores);
        exit(0);
    }

    // Última solicitud de UBB Pagos por servicio. En modo real no cuentan las
    // SIMULADAS: una reactivación simulada (por ejemplo, la del cron en
    // simulación) no debe frenar la real (prueba del 1339, 02/12/2026).
    $ids = implode(',', array_keys($suspendidos));
    $sinSimuladas = GREZZ_SIMULAR ? '' : "AND estado <> 'SIMULADA'";
    $ultimas = [];
    $r = $conexion->query("
        SELECT s.id_servicio, s.id_cliente, s.accion, s.estado,
               s.fecha_solicitud, s.fecha_respuesta
        FROM solicitudes_estado_servicio s
        INNER JOIN (
            SELECT id_servicio, MAX(fecha_solicitud) AS ultima
            FROM solicitudes_estado_servicio
            WHERE id_servicio IN ($ids) $sinSimuladas
            GROUP BY id_servicio
        ) u ON u.id_servicio = s.id_servicio AND u.ultima = s.fecha_solicitud
        WHERE 1 = 1 " . str_replace('estado', 's.estado', $sinSimuladas) . "
    ");

    while ($f = $r->fetch_assoc()) {
        $ultimas[(int)$f['id_servicio']] = $f;
    }

    // Pago real (no cortesía) con fecha del día del corte o posterior.
    $stmtPago = $conexion->prepare("
        SELECT id_pago, fecha_pago, monto, metodo_pago
        FROM pagos
        WHERE id_servicio = ?
          AND estado_pago = 'PAGADO'
          AND metodo_pago NOT IN ('CORTESIA', 'SALDO_UISP')
          AND DATE(fecha_pago) >= ?
        ORDER BY fecha_pago DESC
        LIMIT 1
    ");

    // Mensualidades con saldo que vencen hoy o antes.
    $hoy = (new DateTimeImmutable('today'))->format('Y-m-d');
    $stmtSaldo = $conexion->prepare("
        SELECT COUNT(*) AS mensualidades,
               COALESCE(SUM(o.monto - COALESCE(a.total_pagado, 0)), 0) AS saldo,
               MIN(o.fecha_vencimiento) AS desde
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
          -- Si UISP da su factura por pagada o anulada, no se debe (manda UISP).
          AND COALESCE(f.estado, '') NOT IN ('PAGADA', 'ANULADA')
          AND o.fecha_vencimiento <= ?
          AND o.monto > COALESCE(a.total_pagado, 0)
    ");

    $limiteReintento = (new DateTimeImmutable('-' . RP_HORAS_REINTENTO . ' hours'))->format('Y-m-d H:i:s');

    foreach ($suspendidos as $idServicio => $servicioGrezz) {
        $ultima = $ultimas[$idServicio] ?? null;
        $suspendidoPor = suspendidoPorGrezz($servicioGrezz);

        // Solo lo que cortó UBB Pagos. Sin solicitud nuestra no se imprime
        // nada: son los cortes de UISP, del panel o anteriores al sistema.
        if ($ultima === null
            || ($suspendidoPor !== null && $suspendidoPor !== 'PAGOS')
        ) {
            $contadores['no_cortados_por_pagos']++;
            continue;
        }

        if ($ultima['accion'] === 'REACTIVAR') {
            // Ya se pidió. Si sigue suspendido, se reintenta pasado el plazo.
            if ($ultima['fecha_solicitud'] >= $limiteReintento) {
                $contadores['reactivacion_reciente']++;
                printf(
                    "— Servicio %d: ya se pidió la reactivación el %s (%s). Se reintenta después de %d horas.\n",
                    $idServicio,
                    $ultima['fecha_solicitud'],
                    $ultima['estado'],
                    RP_HORAS_REINTENTO
                );
                continue;
            }
        } elseif ($ultima['estado'] !== 'COMPLETADA') {
            $contadores['no_cortados_por_pagos']++;
            continue;
        }

        // Fecha del corte: la del último SUSPENDER completado.
        if ($ultima['accion'] === 'SUSPENDER') {
            $fechaCorte = substr((string)($ultima['fecha_respuesta'] ?: $ultima['fecha_solicitud']), 0, 10);
        } else {
            $stmtCorte = $conexion->prepare("
                SELECT COALESCE(fecha_respuesta, fecha_solicitud)
                FROM solicitudes_estado_servicio
                WHERE id_servicio = ? AND accion = 'SUSPENDER' AND estado = 'COMPLETADA'
                ORDER BY fecha_solicitud DESC
                LIMIT 1
            ");
            $stmtCorte->bind_param('i', $idServicio);
            $stmtCorte->execute();
            $fila = $stmtCorte->get_result()->fetch_row();
            $stmtCorte->close();

            if (!$fila) {
                $contadores['no_cortados_por_pagos']++;
                continue;
            }

            $fechaCorte = substr((string)$fila[0], 0, 10);
        }

        $idCliente = (int)$ultima['id_cliente'];
        $tipo = tipoServicioGrezz($servicioGrezz);

        printf(
            "— Servicio %d (cliente %d) | %s | cortado por Pagos el %s\n",
            $idServicio,
            $idCliente,
            $tipo ?? 'sin tipo',
            $fechaCorte
        );

        $stmtPago->bind_param('is', $idServicio, $fechaCorte);
        $stmtPago->execute();
        $pago = $stmtPago->get_result()->fetch_assoc();

        if (!$pago) {
            $contadores['sin_pago_despues_del_corte']++;
            echo "  · Sin pagos desde el corte. Sigue cortado.\n\n";
            continue;
        }

        $stmtSaldo->bind_param('is', $idServicio, $hoy);
        $stmtSaldo->execute();
        $saldo = $stmtSaldo->get_result()->fetch_assoc();

        if ((int)$saldo['mensualidades'] > 0) {
            $contadores['con_saldo_vencido']++;
            printf(
                "  · Pagó %.2f el %s, pero le falta %.2f de %d mensualidad(es) desde %s. Sigue cortado.\n\n",
                (float)$pago['monto'],
                substr((string)$pago['fecha_pago'], 0, 10),
                (float)$saldo['saldo'],
                (int)$saldo['mensualidades'],
                $saldo['desde']
            );
            continue;
        }

        if (!tipoGestionableAutomaticamente($tipo)) {
            $contadores['tipo_manual']++;
            echo "  · Ya pagó, pero la reactivación automática solo aplica a "
                . implode(', ', UBB_TIPOS_AUTOMATICOS) . ". Reactivar a mano.\n\n";
            continue;
        }

        $solicitud = solicitarCambioServicio(
            $conexion,
            $idCliente,
            $idServicio,
            'REACTIVAR',
            sprintf(
                'Pago confirmado: pago %d por %.2f MXN (%s) del %s; sin mensualidades vencidas.',
                (int)$pago['id_pago'],
                (float)$pago['monto'],
                (string)$pago['metodo_pago'],
                substr((string)$pago['fecha_pago'], 0, 10)
            ),
            null,
            RP_USUARIO,
            $confirmar
        );

        echo "  ↻ {$solicitud['mensaje']}\n\n";

        if (!$confirmar || $solicitud['registrada']) {
            $contadores['solicitadas']++;
        } else {
            $contadores['no_registradas']++;
        }
    }

    $stmtPago->close();
    $stmtSaldo->close();

    echo "===== RESUMEN =====\n";
    echo "Suspendidos en Grezz:                 {$contadores['suspendidos_grezz']}\n";
    echo "No los cortó UBB Pagos (se ignoran):  {$contadores['no_cortados_por_pagos']}\n";
    echo "Sin pago desde el corte:              {$contadores['sin_pago_despues_del_corte']}\n";
    echo "Pagaron, pero todavía deben:          {$contadores['con_saldo_vencido']}\n";
    echo "Reactivación ya pedida (< " . RP_HORAS_REINTENTO . " h):      {$contadores['reactivacion_reciente']}\n";
    echo "Pagaron, tipo no automático (manual): {$contadores['tipo_manual']}\n";
    echo ($confirmar ? "Reactivaciones solicitadas:           " : "Reactivaciones que se solicitarían:   ")
        . "{$contadores['solicitadas']}\n";

    if ($confirmar) {
        echo "No registradas:                       {$contadores['no_registradas']}\n";
    } else {
        echo "\nSIMULACIÓN COMPLETADA. Para enviar las solicitudes, agrega --confirmar.\n";
    }

    registrarEjecucion($conexion, RP_PROCESO, $confirmar, $inicio, $contadores);

} catch (Throwable $e) {
    if ($conexion instanceof mysqli) {
        registrarEjecucion($conexion, RP_PROCESO, $confirmar, $inicio, $contadores, $e->getMessage());
    }
    fwrite(STDERR, "\nERROR: " . $e->getMessage() . "\n");
    exit(1);
} finally {
    if ($bloqueo && $conexion instanceof mysqli) {
        liberarBloqueoScript($conexion, $nombreBloqueo);
    }
}
