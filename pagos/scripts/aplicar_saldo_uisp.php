<?php
declare(strict_types=1);

/*
 * FACTURAS QUE UISP CUBRIÓ CON DINERO QUE PAGOS NO TIENE APLICADO
 *
 * Caso (diagnóstico del 01/12/2026): el cliente pagó por adelantado antes de
 * que existieran las mensualidades en UBB (p. ej. el servicio 1052 pagó $300
 * el 12/10; ese pago vino en el CSV sin ID de UISP y nunca se aplicó). UISP
 * usó ese dinero en la factura de noviembre y la marca PAGADA, pero en Pagos
 * la mensualidad sigue con saldo: Adeudos, el tablero y los avisos lo cuentan
 * como deudor.
 *
 * Este proceso registra en Pagos esa parte como un pago SALDO_UISP aplicado a
 * la mensualidad (referencia UISP-FACTURA-<id de la factura>). No es ingreso
 * nuevo: los totales de ingresos lo excluyen, igual que CORTESIA.
 *
 * Solo lo hace si TODO esto se cumple:
 *   - La factura de UISP está PAGADA y la sincronización de facturas
 *     (FACTURAS_UISP) corrió bien en las últimas 24 horas.
 *   - Cada pago de UISP que cubre la factura es de uno de estos tipos:
 *       · ya aplicado en Pagos (APLICADO): se respeta lo que ya cubrió;
 *       · HISTORICO en Pagos, o anterior al CSV (UBB_UISP_CSV_HASTA,
 *         2026-10-15) y sin ID en Pagos: es el dinero que falta y se aplica.
 *     Si alguno está en Revisión UISP o es posterior al CSV y todavía no se
 *     importa, NO se toca: esa decisión o esa importación lo resolverán (así
 *     no se cuenta dos veces el mismo dinero).
 *   - Se aplica como máximo lo que esos pagos cubrieron y lo que le falta a
 *     la mensualidad.
 *
 * No escribe en UISP. Solo agrega pagos SALDO_UISP y sus aplicaciones.
 *
 * Uso:
 *   php aplicar_saldo_uisp.php                          (simulación)
 *   php aplicar_saldo_uisp.php --confirmar
 *   php aplicar_saldo_uisp.php --servicio=1052          (solo un servicio)
 *   php aplicar_saldo_uisp.php --deshacer [--confirmar] (borra los SALDO_UISP y
 *                                                        regresa sus mensualidades a PENDIENTE)
 */

require_once __DIR__ . '/../includes/entorno_cli.php';
require_once __DIR__ . '/../includes/cliente_uisp.php';
require_once __DIR__ . '/../includes/cortes_aprobacion.php';

const SALDO_UISP_PROCESO = 'SALDO_UISP';

$confirmar = false;
$deshacer = false;
$soloServicio = null;

foreach (array_slice($argv, 1) as $opcion) {
    if ($opcion === '--confirmar') {
        $confirmar = true;
    } elseif ($opcion === '--deshacer') {
        $deshacer = true;
    } elseif (preg_match('/^--servicio=([1-9][0-9]*)$/', $opcion, $m)) {
        $soloServicio = (int)$m[1];
    } else {
        fwrite(STDERR, "Opción desconocida: $opcion\n");
        exit(1);
    }
}

$csvHasta = getenv('UBB_UISP_CSV_HASTA') ?: '2026-10-15';
$conexion = null;
$bloqueo = false;
$nombreBloqueo = 'ubb_aplicar_saldo_uisp';
$inicio = new DateTimeImmutable();
$contadores = [
    'facturas' => 0,
    'aplicadas' => 0,
    'monto' => 0.0,
    'en_revision' => 0,
    'sin_importar' => 0,
    'sin_dinero_faltante' => 0,
    'deshechos' => 0,
];

try {
    $conexion = conectarPagosCli();
    obtenerBloqueoScript($conexion, $nombreBloqueo);
    $bloqueo = true;

    $tipo = (string)($conexion->query("SHOW COLUMNS FROM pagos LIKE 'metodo_pago'")->fetch_assoc()['Type'] ?? '');
    if (!str_contains($tipo, 'SALDO_UISP')) {
        throw new RuntimeException('Falta aplicar db/migraciones/2026-12-13_pago_saldo_uisp.sql.');
    }

    echo $confirmar
        ? "MODO: CONFIRMAR (se guardarán los cambios)\n"
        : "MODO: SIMULACIÓN (no se guardará nada)\n";

    $filtroServicio = $soloServicio !== null ? ' AND p.id_servicio = ' . $soloServicio : '';

    /* ===================== Deshacer ===================== */
    if ($deshacer) {
        $pagos = $conexion->query("
            SELECT p.id_pago, p.id_servicio, p.monto, p.referencia
            FROM pagos p
            WHERE p.metodo_pago = 'SALDO_UISP' $filtroServicio
            ORDER BY p.id_pago
        ")->fetch_all(MYSQLI_ASSOC);

        echo "Pagos SALDO_UISP a deshacer: " . count($pagos) . "\n";

        if ($confirmar && $pagos) {
            $conexion->begin_transaction();
            foreach ($pagos as $p) {
                $id = (int)$p['id_pago'];
                $conexion->query("
                    UPDATE obligaciones_pago SET estado = 'PENDIENTE'
                    WHERE estado = 'PAGADA'
                      AND id_obligacion IN (SELECT id_obligacion FROM pagos_obligaciones WHERE id_pago = $id)
                ");
                $conexion->query("DELETE FROM pagos_obligaciones WHERE id_pago = $id");
                $conexion->query("DELETE FROM pagos WHERE id_pago = $id");
                $contadores['deshechos']++;
            }
            $conexion->commit();
        }

        foreach ($pagos as $p) {
            printf("  - Pago %d | servicio %d | $%.2f | %s\n", $p['id_pago'], $p['id_servicio'], $p['monto'], $p['referencia']);
        }

        registrarEjecucion($conexion, SALDO_UISP_PROCESO, $confirmar, $inicio, $contadores);
        exit(0);
    }

    /* ===================== Aplicar ===================== */
    $ultima = ultimaSincronizacionFacturasUisp($conexion);
    if ($ultima === null || $ultima < (new DateTimeImmutable('-' . UBB_HORAS_SINCRONIZACION_UISP . ' hours'))->format('Y-m-d H:i:s')) {
        throw new RuntimeException('Las facturas de UISP no se sincronizan bien desde ' . ($ultima ?? 'nunca') . '. No se aplicó nada.');
    }

    $filtroMensualidad = $soloServicio !== null ? ' AND o.id_servicio = ' . $soloServicio : '';
    $mensualidades = $conexion->query("
        SELECT o.id_obligacion, o.id_cliente, o.id_servicio, o.fecha_vencimiento, o.monto,
               COALESCE(a.total_pagado, 0) AS pagado,
               f.uisp_invoice_id, f.numero, f.pagos_json
        FROM obligaciones_pago o
        INNER JOIN uisp_facturas f ON f.uisp_invoice_id = o.uisp_invoice_id
        LEFT JOIN (
            SELECT po.id_obligacion, SUM(po.monto_aplicado) AS total_pagado
            FROM pagos_obligaciones po
            INNER JOIN pagos p ON p.id_pago = po.id_pago
            WHERE p.estado_pago = 'PAGADO'
            GROUP BY po.id_obligacion
        ) a ON a.id_obligacion = o.id_obligacion
        WHERE o.concepto = 'MENSUALIDAD'
          AND o.estado = 'PENDIENTE'
          AND f.estado = 'PAGADA'
          AND o.monto > COALESCE(a.total_pagado, 0)
          $filtroMensualidad
        ORDER BY o.fecha_vencimiento, o.id_servicio
    ")->fetch_all(MYSQLI_ASSOC);

    $contadores['facturas'] = count($mensualidades);
    echo "Mensualidades con factura PAGADA en UISP y saldo en Pagos: " . count($mensualidades) . "\n\n";

    $porId = $conexion->prepare("
        SELECT estado_aplicacion FROM uisp_pagos_importacion WHERE uisp_payment_id = ? LIMIT 1
    ");
    $existe = $conexion->prepare("SELECT 1 FROM pagos WHERE referencia = ? LIMIT 1");
    $insertarPago = $conexion->prepare("
        INSERT INTO pagos (id_cliente, id_servicio, monto, fecha_pago, metodo_pago,
                           referencia, estado_pago, observaciones)
        VALUES (?, ?, ?, NOW(), 'SALDO_UISP', ?, 'PAGADO', ?)
    ");
    $insertarAplicacion = $conexion->prepare("
        INSERT INTO pagos_obligaciones (id_pago, id_obligacion, monto_aplicado, fecha_aplicacion)
        VALUES (?, ?, ?, NOW())
    ");
    $marcarPagada = $conexion->prepare("
        UPDATE obligaciones_pago SET estado = 'PAGADA' WHERE id_obligacion = ? AND estado = 'PENDIENTE'
    ");
    $uisp = null;

    foreach ($mensualidades as $m) {
        $numero = (string)($m['numero'] ?: $m['uisp_invoice_id']);
        $referencia = 'UISP-FACTURA-' . (int)$m['uisp_invoice_id'];
        $saldo = round((float)$m['monto'] - (float)$m['pagado'], 2);

        printf(
            "— Servicio %d | vence %s | factura UISP %s | falta en Pagos $%.2f\n",
            $m['id_servicio'], $m['fecha_vencimiento'], $numero, $saldo
        );

        $existe->bind_param('s', $referencia);
        $existe->execute();
        if ($existe->get_result()->num_rows > 0) {
            echo "  · Ya tiene un pago $referencia. Se revisa a mano.\n\n";
            continue;
        }

        $disponible = 0.0;
        $motivoNoTocar = null;
        $origen = [];

        foreach (json_decode((string)$m['pagos_json'], true) ?: [] as $cubre) {
            $idPago = (int)($cubre['pago'] ?? 0);
            $monto = (float)($cubre['monto'] ?? 0);

            $porId->bind_param('i', $idPago);
            $porId->execute();
            $fila = $porId->get_result()->fetch_assoc();

            if ($fila) {
                $estado = $fila['estado_aplicacion'];
                if ($estado === 'APLICADO') {
                    continue; // Ya está en Pagos; lo que cubrió ya cuenta.
                }
                if ($estado === 'HISTORICO') {
                    $disponible += $monto;
                    $origen[] = "pago UISP $idPago (histórico) $" . number_format($monto, 2);
                    continue;
                }
                $motivoNoTocar = "el pago UISP $idPago está en Revisión UISP: se resuelve allá";
                $contadores['en_revision']++;
                break;
            }

            $uisp ??= new ClienteUisp();
            $pagoUisp = $uisp->get("/payments/$idPago");
            $fecha = substr((string)($pagoUisp['createdDate'] ?? ''), 0, 10);

            if ($fecha !== '' && $fecha <= $csvHasta) {
                $disponible += $monto;
                $origen[] = "pago UISP $idPago del $fecha (anterior al CSV) $" . number_format($monto, 2);
            } else {
                $motivoNoTocar = "el pago UISP $idPago del $fecha todavía no se importa a Pagos "
                    . "(sincronizar_pagos_uisp.php --desde=$fecha --confirmar)";
                $contadores['sin_importar']++;
                break;
            }
        }

        if ($motivoNoTocar !== null) {
            echo "  · No se toca: $motivoNoTocar.\n\n";
            continue;
        }

        $aplicar = round(min($saldo, $disponible), 2);

        if ($aplicar <= 0) {
            $contadores['sin_dinero_faltante']++;
            echo "  · Ningún pago de UISP explica lo que falta. Se revisa a mano.\n\n";
            continue;
        }

        $liquida = $aplicar >= $saldo - 0.005;
        printf(
            "  ✔ Se aplica $%.2f como saldo a favor de UISP (%s)%s.\n\n",
            $aplicar,
            implode('; ', $origen),
            $liquida ? ' y queda pagada' : sprintf(' y le quedan $%.2f', $saldo - $aplicar)
        );

        $contadores['aplicadas']++;
        $contadores['monto'] += $aplicar;

        if (!$confirmar) {
            continue;
        }

        $observaciones = mb_substr(
            "Factura UISP $numero pagada en UISP con dinero que el cliente pagó antes: "
            . implode('; ', $origen) . '. No es ingreso nuevo.',
            0,
            500
        );
        $montoTexto = number_format($aplicar, 2, '.', '');
        $idCliente = (int)$m['id_cliente'];
        $idServicio = (int)$m['id_servicio'];
        $idObligacion = (int)$m['id_obligacion'];

        $conexion->begin_transaction();
        try {
            $insertarPago->bind_param('iisss', $idCliente, $idServicio, $montoTexto, $referencia, $observaciones);
            $insertarPago->execute();
            $idNuevo = (int)$conexion->insert_id;

            $insertarAplicacion->bind_param('iis', $idNuevo, $idObligacion, $montoTexto);
            $insertarAplicacion->execute();

            if ($liquida) {
                $marcarPagada->bind_param('i', $idObligacion);
                $marcarPagada->execute();
            }
            $conexion->commit();
        } catch (Throwable $e) {
            $conexion->rollback();
            throw $e;
        }
    }

    echo "===== RESUMEN =====\n";
    echo "Mensualidades revisadas:            {$contadores['facturas']}\n";
    echo ($confirmar ? "Cubiertas con saldo de UISP:        " : "Se cubrirían con saldo de UISP:     ")
        . "{$contadores['aplicadas']} ($" . number_format($contadores['monto'], 2) . ")\n";
    echo "Esperan Revisión UISP:              {$contadores['en_revision']}\n";
    echo "Con pagos de UISP sin importar:     {$contadores['sin_importar']}\n";
    echo "Sin pago que explique el faltante:  {$contadores['sin_dinero_faltante']}\n";

    if (!$confirmar) {
        echo "\nSIMULACIÓN COMPLETADA. Para guardar, agrega --confirmar.\n";
    }

    registrarEjecucion($conexion, SALDO_UISP_PROCESO, $confirmar, $inicio, $contadores);
} catch (Throwable $e) {
    if ($conexion instanceof mysqli) {
        registrarEjecucion($conexion, SALDO_UISP_PROCESO, $confirmar, $inicio, $contadores, $e->getMessage());
    }
    fwrite(STDERR, "\nERROR: " . $e->getMessage() . "\n");
    exit(1);
} finally {
    if ($bloqueo && $conexion instanceof mysqli) {
        liberarBloqueoScript($conexion, $nombreBloqueo);
    }
}
