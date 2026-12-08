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

    foreach ($filas as &$f) {
        $f['factura'] = '';
        if (!empty($f['id_factura'])) {
            $folio = $folios[(int)$f['id_factura']] ?? '';
            $f['factura'] = 'Factura plataforma ' . ($folio !== '' ? $folio : '#' . (int)$f['id_factura']);
        } elseif (!empty($f['uisp_invoice_id'])) {
            $numero = $numerosUisp[(int)$f['uisp_invoice_id']] ?? '';
            $f['factura'] = 'Factura UISP ' . ($numero !== '' ? $numero : '(id ' . (int)$f['uisp_invoice_id'] . ')');
        }
    }
    unset($f);

    return $filas;
}
