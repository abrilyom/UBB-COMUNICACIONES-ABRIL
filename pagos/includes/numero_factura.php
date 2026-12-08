<?php
declare(strict_types=1);

/**
 * Número de la factura de cada mensualidad, para mostrarlo y buscarlo:
 *   - plataforma administrativa: el folio (FAC-…), tabla facturas de la plataforma;
 *   - UISP: el número de factura (p. ej. 024691), tabla uisp_facturas.
 *
 * Recibe filas con id_factura y/o uisp_invoice_id y les llena "factura" con
 * "Factura plataforma FAC-…" o "Factura UISP 024691" (vacío si no tiene).
 * Solo lectura. Si una consulta falla, deja la fila sin número.
 */
function numerosDeFactura(array $filas, mysqli $conexion, ?mysqli $plataforma): array
{
    $idsPlataforma = [];
    $idsUisp = [];

    foreach ($filas as $f) {
        if (!empty($f['id_factura'])) {
            $idsPlataforma[(int)$f['id_factura']] = true;
        } elseif (!empty($f['uisp_invoice_id'])) {
            $idsUisp[(int)$f['uisp_invoice_id']] = true;
        }
    }

    $folios = [];
    if ($idsPlataforma && $plataforma !== null) {
        try {
            $r = $plataforma->query('SELECT id_factura, folio FROM facturas WHERE id_factura IN ('
                . implode(',', array_keys($idsPlataforma)) . ')');
            while ($fila = $r->fetch_row()) {
                $folios[(int)$fila[0]] = trim((string)$fila[1]);
            }
        } catch (Throwable $e) {
            error_log('UBB número de factura (plataforma): ' . $e->getMessage());
        }
    }

    $numerosUisp = [];
    if ($idsUisp) {
        try {
            $r = $conexion->query('SELECT uisp_invoice_id, numero FROM uisp_facturas WHERE uisp_invoice_id IN ('
                . implode(',', array_keys($idsUisp)) . ')');
            while ($fila = $r->fetch_row()) {
                $numerosUisp[(int)$fila[0]] = trim((string)$fila[1]);
            }
        } catch (Throwable $e) {
            error_log('UBB número de factura (UISP): ' . $e->getMessage());
        }
    }

    $mismoMesUisp = facturasUispMismoMes($filas, $conexion, $plataforma);

    foreach ($filas as $i => &$f) {
        $f['factura'] = '';
        if (!empty($f['id_factura'])) {
            $folio = $folios[(int)$f['id_factura']] ?? '';
            $f['factura'] = 'Factura plataforma ' . ($folio !== '' ? $folio : '#' . (int)$f['id_factura']);
            // El mismo mes también tiene factura abierta en UISP: ahí se aplica el pago
            // en UISP ("aplicar a ambas", scripts/enviar_pagos_uisp.php).
            if (isset($mismoMesUisp[$i])) {
                $f['factura'] .= ' · en UISP: ' . $mismoMesUisp[$i];
            }
        } elseif (!empty($f['uisp_invoice_id'])) {
            $numero = $numerosUisp[(int)$f['uisp_invoice_id']] ?? '';
            $f['factura'] = 'Factura UISP ' . ($numero !== '' ? $numero : '(id ' . (int)$f['uisp_invoice_id'] . ')');
        }
    }
    unset($f);

    return $filas;
}

/**
 * Mes (AAAA-MM) de una factura buscada por su número, sin saber el mes:
 *   - FAC-000006 (o fac-6): factura de la plataforma administrativa;
 *   - 024691 (o 24691): factura de UISP.
 * Toma el mes de la mensualidad que la cobra; si no tiene (p. ej. la factura de
 * UISP duplicada de un mes que cobra la plataforma), el mes de su periodo.
 * Devuelve null si no existe. Solo lectura.
 */
function mesDeFactura(string $texto, mysqli $conexion, ?mysqli $plataforma): ?string
{
    $texto = trim($texto);
    $aMes = fn(?string $periodo) => ($periodo !== null && preg_match('/^(\d{4})-?(\d{2})/', $periodo, $m)) ? "{$m[1]}-{$m[2]}" : null;

    if (preg_match('/^FAC-?0*([0-9]+)$/i', $texto, $m)) {
        if ($plataforma === null) {
            return null;
        }
        $numero = (int)$m[1];
        $stmt = $plataforma->prepare("
            SELECT id_factura, DATE_FORMAT(periodo_inicio, '%Y-%m') FROM facturas
            WHERE folio LIKE 'FAC-%' AND CAST(SUBSTRING(folio, 5) AS UNSIGNED) = ?
            ORDER BY id_factura DESC LIMIT 1
        ");
        $stmt->bind_param('i', $numero);
        $stmt->execute();
        $fila = $stmt->get_result()->fetch_row();
        $stmt->close();
        if (!$fila) {
            return null;
        }

        $stmt = $conexion->prepare("SELECT periodo FROM obligaciones_pago WHERE id_factura = ? ORDER BY id_obligacion DESC LIMIT 1");
        $idFactura = (int)$fila[0];
        $stmt->bind_param('i', $idFactura);
        $stmt->execute();
        $periodo = $stmt->get_result()->fetch_row()[0] ?? null;
        $stmt->close();

        return $aMes($periodo) ?? $aMes($fila[1]);
    }

    if (preg_match('/^0*([0-9]{3,})$/', $texto, $m)) {
        $numero = $m[1];
        $stmt = $conexion->prepare("
            SELECT o.periodo, DATE_FORMAT(f.periodo_inicio, '%Y-%m')
            FROM uisp_facturas f
            LEFT JOIN obligaciones_pago o ON o.uisp_invoice_id = f.uisp_invoice_id
            WHERE TRIM(LEADING '0' FROM f.numero) = ?
            ORDER BY f.uisp_invoice_id DESC LIMIT 1
        ");
        $stmt->bind_param('s', $numero);
        $stmt->execute();
        $fila = $stmt->get_result()->fetch_row();
        $stmt->close();

        return $fila ? ($aMes($fila[0]) ?? $aMes($fila[1])) : null;
    }

    return null;
}

/**
 * Para las filas de factura de la plataforma (id_factura), la factura de UISP
 * ABIERTA del mismo mes y servicio, con la misma regla que el envío a UISP:
 * por servicio (servicios.uisp_service_id) o, sin ese dato, la única abierta
 * de ese mes del cliente. Necesita en cada fila id_servicio, id_cliente y
 * periodo (AAAAMM).
 *
 * @return array<int|string, string> índice de la fila => número de la factura de UISP
 */
function facturasUispMismoMes(array $filas, mysqli $conexion, ?mysqli $plataforma): array
{
    $buscar = [];
    foreach ($filas as $i => $f) {
        if (!empty($f['id_factura']) && !empty($f['id_servicio'])
            && preg_match('/^(\d{4})(\d{2})$/', (string)($f['periodo'] ?? ''), $p)) {
            $buscar[$i] = ['servicio' => (int)$f['id_servicio'], 'cliente' => (int)($f['id_cliente'] ?? 0), 'mes' => "{$p[1]}-{$p[2]}"];
        }
    }

    if ($buscar === [] || $plataforma === null) {
        return [];
    }

    // Servicio y cliente de UBB → los de UISP (plataforma).
    $servicioUisp = [];
    $clienteUisp = [];
    try {
        $idsServicio = implode(',', array_unique(array_column($buscar, 'servicio')));
        $r = $plataforma->query("SELECT id_servicio, uisp_service_id FROM servicios WHERE id_servicio IN ($idsServicio) AND uisp_service_id IS NOT NULL");
        while ([$id, $uisp] = $r->fetch_row()) {
            $servicioUisp[(int)$id] = (int)$uisp;
        }
        $idsCliente = implode(',', array_unique(array_filter(array_column($buscar, 'cliente')))) ?: '0';
        $r = $plataforma->query("SELECT id_cliente, TRIM(uisp_id) FROM clientes WHERE id_cliente IN ($idsCliente) AND TRIM(COALESCE(uisp_id, '')) <> ''");
        while ([$id, $uisp] = $r->fetch_row()) {
            $clienteUisp[(int)$id] = (string)$uisp;
        }
    } catch (Throwable $e) {
        error_log('UBB factura UISP del mismo mes (plataforma): ' . $e->getMessage());
        return [];
    }

    // Facturas de UISP abiertas de esos meses, una sola consulta.
    $meses = implode(',', array_map(fn($m) => "'" . $conexion->real_escape_string($m) . "'", array_unique(array_column($buscar, 'mes'))));
    $porServicio = [];
    $porCliente = [];
    try {
        $r = $conexion->query("
            SELECT uisp_service_id, uisp_client_id, DATE_FORMAT(periodo_inicio, '%Y-%m') AS mes, numero, uisp_invoice_id
            FROM uisp_facturas
            WHERE proforma = 0 AND estado IN ('PENDIENTE', 'PARCIAL')
              AND DATE_FORMAT(periodo_inicio, '%Y-%m') IN ($meses)
        ");
        while ($f = $r->fetch_assoc()) {
            $numero = trim((string)$f['numero']) !== '' ? trim((string)$f['numero']) : 'id ' . $f['uisp_invoice_id'];
            if ($f['uisp_service_id'] !== null) {
                $porServicio[(int)$f['uisp_service_id'] . '|' . $f['mes']][] = $numero;
            }
            $porCliente[(string)$f['uisp_client_id'] . '|' . $f['mes']][] = $numero;
        }
    } catch (Throwable $e) {
        error_log('UBB factura UISP del mismo mes: ' . $e->getMessage());
        return [];
    }

    $resultado = [];
    foreach ($buscar as $i => $b) {
        $encontradas = isset($servicioUisp[$b['servicio']])
            ? ($porServicio[$servicioUisp[$b['servicio']] . '|' . $b['mes']] ?? [])
            : ($porCliente[($clienteUisp[$b['cliente']] ?? '') . '|' . $b['mes']] ?? []);
        if (count($encontradas) === 1) {
            $resultado[$i] = $encontradas[0];
        }
    }

    return $resultado;
}
