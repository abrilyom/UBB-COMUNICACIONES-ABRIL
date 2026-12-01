<?php
declare(strict_types=1);

/*
 * DIAGNÓSTICO: FACTURAS QUE UISP DA POR PAGADAS Y PAGOS SIGUE COBRANDO
 *
 * Solo lectura (en UISP y en ubb_pagos). No cambia nada.
 *
 * Busca las mensualidades ligadas a una factura de UISP que UISP marca
 * PAGADA mientras en Pagos todavía tienen saldo, y para cada pago de UISP
 * que cubre esa factura muestra:
 *   - lo que dice UISP del pago (fecha, monto, método, saldo a favor que dejó
 *     y qué facturas cubrió),
 *   - si está en uisp_pagos_importacion (por su ID, o como fila del CSV sin
 *     ID con el mismo cliente y monto) y qué pasó al aplicarlo.
 *
 * Al final agrupa los casos para decidir cómo corregirlos.
 *
 * Uso:
 *   php diagnostico_pagos_uisp_faltantes.php
 *   php diagnostico_pagos_uisp_faltantes.php --servicio=1052
 */

require_once __DIR__ . '/../includes/entorno_cli.php';
require_once __DIR__ . '/../includes/cliente_uisp.php';

$soloServicio = null;

foreach (array_slice($argv, 1) as $opcion) {
    if (preg_match('/^--servicio=([1-9][0-9]*)$/', $opcion, $m)) {
        $soloServicio = (int)$m[1];
    } else {
        fwrite(STDERR, "Opción desconocida: $opcion\n");
        exit(1);
    }
}

$conexion = conectarPagosCli();
$uisp = new ClienteUisp();
$metodos = $uisp->catalogo('/payment-methods', fn($m) => (string)$m['name']);

$filtro = $soloServicio !== null ? 'AND o.id_servicio = ' . $soloServicio : '';
$mensualidades = $conexion->query("
    SELECT o.id_servicio, o.id_cliente, o.id_obligacion, o.fecha_vencimiento, o.monto,
           COALESCE(a.total_pagado, 0) AS pagado,
           f.uisp_invoice_id, f.numero, f.uisp_client_id, f.total AS uisp_total,
           f.pagado AS uisp_pagado, f.pagos_json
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
      $filtro
    ORDER BY o.fecha_vencimiento, o.id_servicio
")->fetch_all(MYSQLI_ASSOC);

echo "Mensualidades con factura PAGADA en UISP y saldo en Pagos: " . count($mensualidades) . "\n\n";

$porId = $conexion->prepare("
    SELECT id_importacion, fecha_original_uisp, monto, estado_aplicacion, motivo_revision,
           id_pago_ubb, credito_uisp, origen
    FROM uisp_pagos_importacion
    WHERE uisp_payment_id = ?
");
$porCsv = $conexion->prepare("
    SELECT id_importacion, fecha_original_uisp, monto, estado_aplicacion, motivo_revision, origen
    FROM uisp_pagos_importacion
    WHERE uisp_payment_id IS NULL AND uisp_client_id = ? AND ABS(monto - ?) < 0.01
    ORDER BY id_importacion
");

$casos = [];

foreach ($mensualidades as $m) {
    $saldo = (float)$m['monto'] - (float)$m['pagado'];
    printf(
        "== Servicio %d (cliente %d) | vence %s | Pagos: monto %.2f, pagado %.2f, falta %.2f | UISP %s: total %.2f, pagado %.2f\n",
        $m['id_servicio'], $m['id_cliente'], $m['fecha_vencimiento'], $m['monto'], $m['pagado'], $saldo,
        $m['numero'] ?: $m['uisp_invoice_id'], $m['uisp_total'], $m['uisp_pagado']
    );

    foreach (json_decode((string)$m['pagos_json'], true) ?: [] as $cubre) {
        $idPago = (int)($cubre['pago'] ?? 0);
        $montoCubre = (float)($cubre['monto'] ?? 0);

        try {
            $p = $uisp->get("/payments/$idPago");
        } catch (Throwable $e) {
            echo "   · Pago UISP $idPago (cubre $montoCubre): no se pudo leer en UISP: {$e->getMessage()}\n";
            $casos['No se pudo leer en UISP'][] = (int)$m['id_servicio'];
            continue;
        }

        $fecha = substr((string)($p['createdDate'] ?? ''), 0, 10);
        $metodo = $metodos[(string)($p['methodId'] ?? '')] ?? 'Desconocido';
        $facturas = implode(', ', array_map(
            fn($c) => 'factura ' . ($c['invoiceId'] ?? '?') . ' $' . number_format((float)($c['amount'] ?? 0), 2),
            $p['paymentCovers'] ?? []
        ));

        printf(
            "   · Pago UISP %d | %s | $%.2f | %s | saldo a favor que dejó $%.2f | cubre %s en esta factura | cubrió: %s\n",
            $idPago, $fecha, (float)($p['amount'] ?? 0), $metodo, (float)($p['creditAmount'] ?? 0),
            number_format($montoCubre, 2), $facturas ?: 'nada'
        );

        $porId->bind_param('i', $idPago);
        $porId->execute();
        $fila = $porId->get_result()->fetch_assoc();

        if ($fila) {
            printf(
                "     En Pagos (ID %d): %s%s%s\n",
                $fila['id_importacion'],
                $fila['estado_aplicacion'] ?? 'sin aplicar',
                $fila['id_pago_ubb'] ? " (pago UBB {$fila['id_pago_ubb']})" : '',
                $fila['motivo_revision'] ? " — {$fila['motivo_revision']}" : ''
            );
            $caso = 'Importado: ' . ($fila['estado_aplicacion'] ?? 'sin aplicar');
        } else {
            $monto = (float)($p['amount'] ?? 0);
            $cliente = (string)$m['uisp_client_id'];
            $porCsv->bind_param('sd', $cliente, $monto);
            $porCsv->execute();
            $csv = $porCsv->get_result()->fetch_all(MYSQLI_ASSOC);

            if ($csv) {
                foreach ($csv as $c) {
                    printf(
                        "     Posible fila del CSV sin ID (%d): %s, $%.2f, %s%s\n",
                        $c['id_importacion'], $c['fecha_original_uisp'], $c['monto'],
                        $c['estado_aplicacion'] ?? 'sin aplicar',
                        $c['motivo_revision'] ? " — {$c['motivo_revision']}" : ''
                    );
                }
                $caso = 'Está en el CSV sin ID de UISP';
            } else {
                echo "     No está en Pagos (ni por ID ni en el CSV).\n";
                $caso = $fecha < '2026-10-15'
                    ? 'No está en Pagos: pago anterior al 15/10'
                    : 'No está en Pagos: pago posterior al 15/10';
            }
        }

        $casos[$caso][] = (int)$m['id_servicio'];
    }

    echo "\n";
}

echo "===== RESUMEN POR CASO (pagos de UISP que cubren estas facturas) =====\n";
foreach ($casos as $caso => $servicios) {
    printf("%-45s %3d  servicios: %s\n", $caso, count($servicios), implode(', ', array_unique($servicios)));
}
