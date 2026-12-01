<?php
declare(strict_types=1);

/*
 * SERVICIOS SIN COBRO (clientes especiales)
 *
 * La plataforma marca los servicios que tienen internet pero no pagan
 * (empleados, familiares, cortesías) con servicios.sin_cobro = 1 y su
 * motivo_sin_cobro. Este script deja sin adeudo a esos servicios:
 *
 *   - Sus mensualidades PENDIENTES sin pagos quedan CANCELADAS con
 *     no_cobro_motivo = 'SIN_COBRO'. Así no salen en adeudos, no reciben
 *     avisos y nunca se suspenden en automático.
 *   - Las que tienen un pago parcial no se tocan: se listan para revisión.
 *
 * Las mensualidades nuevas ya no se generan para estos servicios
 * (simular_obligaciones, mensualidades_desde_uisp y sincronizar_facturas_plataforma
 * los saltan). Solo lectura en ubb_plataforma.
 *
 * Uso:
 *   php servicios_sin_cobro.php               (simulación)
 *   php servicios_sin_cobro.php --confirmar
 */

require_once __DIR__ . '/../includes/entorno_cli.php';

const SIN_COBRO_PROCESO = 'SERVICIOS_SIN_COBRO';

$opciones = array_slice($argv, 1);
foreach ($opciones as $opcion) {
    if ($opcion !== '--confirmar') {
        fwrite(STDERR, "Opción desconocida: $opcion\n");
        exit(1);
    }
}
$confirmar = in_array('--confirmar', $opciones, true);

$conexion = null;
$bloqueo = false;
$inicio = new DateTimeImmutable();
$contadores = ['servicios' => 0, 'canceladas' => 0, 'importe_cancelado' => 0.0, 'con_pago_parcial' => 0];

try {
    $conexion = conectarPagosCli();
    obtenerBloqueoScript($conexion, 'ubb_servicios_sin_cobro');
    $bloqueo = true;

    $tipo = (string)($conexion->query("SHOW COLUMNS FROM obligaciones_pago LIKE 'no_cobro_motivo'")->fetch_assoc()['Type'] ?? '');
    if (!str_contains($tipo, "'SIN_COBRO'")) {
        throw new RuntimeException('Falta aplicar db/migraciones/2026-12-09_servicios_sin_cobro.sql.');
    }

    echo $confirmar
        ? "MODO: CONFIRMAR (se guardarán los cambios)\n\n"
        : "MODO: SIMULACIÓN (no se guardará nada)\n\n";

    $plataforma = conectarPlataformaCli();
    $servicios = $plataforma->query("
        SELECT id_servicio, id_cliente, COALESCE(NULLIF(motivo_sin_cobro, ''), 'sin motivo') AS motivo
        FROM servicios
        WHERE sin_cobro = 1
    ")->fetch_all(MYSQLI_ASSOC);
    $plataforma->close();

    $contadores['servicios'] = count($servicios);
    echo "Servicios sin cobro en la plataforma: " . count($servicios) . "\n";

    if ($confirmar) {
        $conexion->begin_transaction();
    }

    foreach ($servicios as $s) {
        $idServicio = (int)$s['id_servicio'];

        $stmt = $conexion->prepare("
            SELECT o.id_obligacion, o.periodo, o.monto,
                   COALESCE((
                       SELECT SUM(po.monto_aplicado)
                       FROM pagos_obligaciones po
                       INNER JOIN pagos p ON p.id_pago = po.id_pago
                       WHERE po.id_obligacion = o.id_obligacion AND p.estado_pago = 'PAGADO'
                   ), 0) AS pagado
            FROM obligaciones_pago o
            WHERE o.id_servicio = ? AND o.estado = 'PENDIENTE'
            FOR UPDATE
        ");
        $stmt->bind_param('i', $idServicio);
        $stmt->execute();
        $pendientes = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();

        echo "  · Servicio $idServicio (cliente {$s['id_cliente']}) — {$s['motivo']}: "
            . count($pendientes) . " mensualidades pendientes\n";

        foreach ($pendientes as $o) {
            if ((float)$o['pagado'] > 0) {
                $contadores['con_pago_parcial']++;
                echo "      ⚠ {$o['periodo']} tiene un pago parcial de \${$o['pagado']}: no se toca, revisar.\n";
                continue;
            }

            $contadores['canceladas']++;
            $contadores['importe_cancelado'] += (float)$o['monto'];
            echo "      ✖ {$o['periodo']} \${$o['monto']} → CANCELADA (sin cobro)\n";

            if ($confirmar) {
                $nota = " | No cobrada: servicio sin cobro ({$s['motivo']}).";
                $stmt = $conexion->prepare("
                    UPDATE obligaciones_pago
                    SET estado = 'CANCELADA', no_cobro_motivo = 'SIN_COBRO',
                        observaciones = CONCAT(COALESCE(observaciones, ''), ?)
                    WHERE id_obligacion = ? AND estado = 'PENDIENTE'
                ");
                $stmt->bind_param('si', $nota, $o['id_obligacion']);
                $stmt->execute();
                $stmt->close();
            }
        }
    }

    if ($confirmar) {
        $conexion->commit();
    }

    $contadores['importe_cancelado'] = round($contadores['importe_cancelado'], 2);

    echo "\n===== RESUMEN =====\n";
    echo "Servicios sin cobro:        {$contadores['servicios']}\n";
    echo "Mensualidades canceladas:   {$contadores['canceladas']} | $" . number_format($contadores['importe_cancelado'], 2) . "\n";
    echo "Con pago parcial (revisar): {$contadores['con_pago_parcial']}\n";

    if (!$confirmar) {
        echo "\nSimulación: no se guardó nada. Agrega --confirmar para guardar.\n";
    }

    registrarEjecucion($conexion, SIN_COBRO_PROCESO, $confirmar, $inicio, $contadores);
} catch (Throwable $e) {
    if ($conexion instanceof mysqli && $confirmar) {
        try {
            $conexion->rollback();
        } catch (Throwable $ignorado) {
        }
    }

    fwrite(STDERR, "ERROR: " . $e->getMessage() . PHP_EOL);

    if ($conexion instanceof mysqli) {
        registrarEjecucion($conexion, SIN_COBRO_PROCESO, $confirmar, $inicio, $contadores, $e->getMessage());
    }

    $codigoSalida = 1;
} finally {
    if ($conexion instanceof mysqli) {
        if ($bloqueo) {
            liberarBloqueoScript($conexion, 'ubb_servicios_sin_cobro');
        }
        $conexion->close();
    }
}

exit($codigoSalida ?? 0);
