<?php
declare(strict_types=1);

/*
 * DIAGNÓSTICO: ¿POR QUÉ UN SERVICIO NO TIENE SU FACTURA DE UISP LIGADA?
 *
 * Solo lectura (ubb_plataforma y ubb_pagos). No cambia nada.
 *
 * mensualidades_desde_uisp.php liga cada factura de UISP con su servicio UBB
 * por servicios.uisp_service_id o, si falta, por clientes.uisp_id (cuando el
 * cliente tiene un solo servicio que se factura en UISP). Si no lo logra, el
 * servicio se queda con una mensualidad por plan sin factura y no se corta.
 *
 * Para cada servicio muestra:
 *   - lo que tiene la plataforma: uisp_id del cliente, uisp_service_id,
 *     factura_en_plataforma, sin_cobro y cuántos servicios tiene el cliente;
 *   - las facturas de UISP de ese cliente o servicio (desde octubre) y a qué
 *     mensualidad están ligadas;
 *   - sus mensualidades en Pagos;
 *   - y la causa probable.
 *
 * Uso:
 *   php diagnostico_sin_factura.php --servicios=289,488,843,222
 */

require_once __DIR__ . '/../includes/entorno_cli.php';

$ids = [];
foreach (array_slice($argv, 1) as $opcion) {
    if (preg_match('/^--servicios=([0-9,]+)$/', $opcion, $m)) {
        $ids = array_values(array_filter(array_map('intval', explode(',', $m[1]))));
    } else {
        fwrite(STDERR, "Opción desconocida: $opcion\n");
        exit(1);
    }
}

if (!$ids) {
    fwrite(STDERR, "Uso: php diagnostico_sin_factura.php --servicios=289,488\n");
    exit(1);
}

// Primer mes con mensualidades en Pagos (igual que mensualidades_desde_uisp.php).
$desdeMensualidades = getenv('UBB_MENSUALIDADES_UISP_DESDE') ?: '2026-11-01';

$pagos = conectarPagosCli();
$plataforma = conectarPlataformaCli();
$lista = implode(',', $ids);

$servicios = [];
$r = $plataforma->query("
    SELECT s.id_servicio, s.id_cliente, s.estado, s.uisp_service_id,
           COALESCE(s.factura_en_plataforma, 0) AS en_plataforma, COALESCE(s.sin_cobro, 0) AS sin_cobro,
           TRIM(c.uisp_id) AS uisp_id,
           CONCAT_WS(' ', c.nombre, c.apellido_paterno, c.apellido_materno) AS cliente
    FROM servicios s
    INNER JOIN clientes c ON c.id_cliente = s.id_cliente
    WHERE s.id_servicio IN ($lista)
");
while ($f = $r->fetch_assoc()) {
    $servicios[(int)$f['id_servicio']] = $f;
}

$facturasPorCliente = $pagos->prepare("
    SELECT f.uisp_invoice_id, f.numero, f.uisp_service_id, f.periodo_inicio, f.estado, f.total, f.proforma,
           o.id_obligacion, o.id_servicio AS ligada_a_servicio
    FROM uisp_facturas f
    LEFT JOIN obligaciones_pago o ON o.uisp_invoice_id = f.uisp_invoice_id
    WHERE (f.uisp_client_id = ? OR f.uisp_service_id = ?)
      AND f.fecha_emision >= '2026-10-01'
    ORDER BY f.fecha_emision
");
$mensualidades = $pagos->prepare("
    SELECT id_obligacion, periodo, monto, estado, uisp_invoice_id, id_factura
    FROM obligaciones_pago
    WHERE id_servicio = ? AND concepto = 'MENSUALIDAD'
    ORDER BY fecha_vencimiento
");
$serviciosDelCliente = $plataforma->prepare("
    SELECT COUNT(*) FROM servicios
    WHERE id_cliente = ? AND COALESCE(factura_en_plataforma, 0) = 0 AND COALESCE(sin_cobro, 0) = 0
");

foreach ($ids as $id) {
    $s = $servicios[$id] ?? null;
    echo "== Servicio $id ==\n";

    if ($s === null) {
        echo "   No existe en la plataforma.\n\n";
        continue;
    }

    $idCliente = (int)$s['id_cliente'];
    $serviciosDelCliente->bind_param('i', $idCliente);
    $serviciosDelCliente->execute();
    $cuantos = (int)$serviciosDelCliente->get_result()->fetch_row()[0];

    printf(
        "   Plataforma: cliente %d (%s) | uisp_id %s | uisp_service_id %s | factura_en_plataforma %d | sin_cobro %d | estado %s | servicios del cliente que se facturan en UISP: %d\n",
        $idCliente, trim((string)$s['cliente']), $s['uisp_id'] ?: 'VACÍO', $s['uisp_service_id'] ?: 'VACÍO',
        $s['en_plataforma'], $s['sin_cobro'], $s['estado'], $cuantos
    );

    $uispId = (string)($s['uisp_id'] ?? '');
    $uispServicio = (int)($s['uisp_service_id'] ?? 0);
    $facturasPorCliente->bind_param('si', $uispId, $uispServicio);
    $facturasPorCliente->execute();
    $facturas = $facturasPorCliente->get_result()->fetch_all(MYSQLI_ASSOC);
    if ($uispId === '' && $uispServicio === 0) {
        $facturas = [];
    }

    if (!$facturas) {
        echo "   Facturas de UISP desde octubre: ninguna\n";
    }
    foreach ($facturas as $f) {
        printf(
            "   Factura UISP %s | servicio UISP %s | periodo desde %s | %s | $%.2f%s | %s\n",
            $f['numero'] ?: $f['uisp_invoice_id'],
            $f['uisp_service_id'] ?? '?',
            $f['periodo_inicio'] ?? 'sin periodo legible',
            $f['estado'],
            $f['total'],
            $f['proforma'] ? ' (proforma)' : '',
            $f['id_obligacion'] ? "ligada a la mensualidad {$f['id_obligacion']} del servicio {$f['ligada_a_servicio']}" : 'SIN LIGAR'
        );
    }

    $mensualidades->bind_param('i', $id);
    $mensualidades->execute();
    foreach ($mensualidades->get_result()->fetch_all(MYSQLI_ASSOC) as $o) {
        printf(
            "   Mensualidad %d | %s | $%.2f | %s | %s\n",
            $o['id_obligacion'], $o['periodo'], $o['monto'], $o['estado'],
            $o['uisp_invoice_id'] ? "factura UISP id {$o['uisp_invoice_id']}"
                : ($o['id_factura'] ? "factura plataforma {$o['id_factura']}" : 'por plan (sin factura)')
        );
    }

    // Causa probable.
    $sinLigar = array_filter($facturas, fn($f) => !$f['id_obligacion'] && !$f['proforma']);
    $sinPeriodo = array_filter($sinLigar, fn($f) => $f['periodo_inicio'] === null);

    if ($uispId === '' && !$uispServicio) {
        $causa = 'El cliente no tiene uisp_id ni el servicio uisp_service_id en la plataforma: Pagos no puede encontrar sus facturas de UISP. Jamileth debe capturarlos.';
    } elseif (!$facturas) {
        $causa = 'UISP no tiene facturas de este cliente desde octubre (o no se han sincronizado). Revisar en UISP si se le facturó.';
    } elseif ($sinPeriodo) {
        $causa = 'Tiene factura en UISP, pero sin periodo legible en el concepto: mensualidades_desde_uisp.php no sabe de qué mes es.';
    } elseif ($sinLigar && !array_filter($sinLigar, fn($f) => (string)$f['periodo_inicio'] >= $desdeMensualidades)) {
        $causa = "Sus facturas de UISP sin ligar son de periodos anteriores a $desdeMensualidades (historia, no se cobran en Pagos). "
            . 'UISP no tiene factura para el periodo que cobra la mensualidad de Pagos: revisar en UISP por qué no se generó.';
    } elseif ($sinLigar && !$uispServicio && $cuantos !== 1) {
        $causa = "Tiene factura en UISP sin ligar: al servicio le falta uisp_service_id y el cliente tiene $cuantos servicios que se facturan en UISP, así que no se sabe de cuál es. Jamileth debe capturar uisp_service_id.";
    } elseif ($sinLigar) {
        $causa = 'Tiene factura en UISP sin ligar. Correr mensualidades_desde_uisp.php en simulación y buscar el servicio en "Para revisión".';
    } else {
        $causa = 'Sus facturas de UISP están ligadas a otras mensualidades; revisar si son de otro servicio del mismo cliente.';
    }

    echo "   → $causa\n\n";
}
