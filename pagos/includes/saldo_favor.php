<?php
/*
 * SALDO A FAVOR
 *
 * Lo que un cliente paga de más (o paga sin deber nada) queda en su pago sin
 * aplicar. scripts/aplicar_pagos_uisp.php (cada 15 minutos) lo abona solo a sus
 * siguientes mensualidades pendientes del mismo servicio, de la más antigua a la
 * más nueva. Eso incluye las mensualidades de las facturas de la plataforma de
 * Jamileth (obligaciones_pago.id_factura): su vista vw_estado_facturas suma lo
 * aplicado, así que la factura queda pagada o parcial con ese dinero.
 *
 * De dónde sale el saldo a favor:
 *   - Pagos de UISP (referencia UISP-…): el sobrante que UISP también registró a
 *     favor, o el que el personal aprobó en Revisión → Revisión UISP.
 *   - Pagos de la oficina (Registrar pago), registrados desde
 *     UBB_SALDO_FAVOR_OFICINA_DESDE. Los pagos anteriores no se tocan.
 */

/** En Registrar pago solo se acepta pagar de más en efectivo o tarjeta (la conciliación bancaria no acepta más del saldo). */
const UBB_METODOS_SALDO_FAVOR = ['EFECTIVO', 'TARJETA'];

/** Pagos de la oficina registrados desde esta fecha pueden tener saldo a favor. */
define('UBB_SALDO_FAVOR_OFICINA_DESDE', getenv('UBB_SALDO_FAVOR_OFICINA_DESDE') ?: '2026-12-08 00:00:00');

/** ¿Ya existe pagos.registrado_en (migración 2026-12-08_pagos_registrado_en.sql)? */
function saldoFavorOficinaDisponible(mysqli $conexion): bool
{
    static $existe = null;

    if ($existe === null) {
        $existe = $conexion->query("SHOW COLUMNS FROM pagos LIKE 'registrado_en'")->num_rows > 0;
    }

    return $existe;
}

/**
 * Condición SQL (sobre el alias p de pagos) de los pagos de la oficina cuyo
 * sobrante es saldo a favor. Si falta la columna registrado_en: ninguno.
 */
function condicionSaldoFavorOficina(mysqli $conexion): string
{
    if (!saldoFavorOficinaDisponible($conexion)) {
        return '0';
    }

    return "(COALESCE(p.referencia, '') NOT LIKE 'UISP-%'"
        . " AND p.metodo_pago NOT IN ('CORTESIA', 'SALDO_UISP')"
        . " AND p.registrado_en IS NOT NULL"
        . " AND p.registrado_en >= '" . $conexion->real_escape_string(UBB_SALDO_FAVOR_OFICINA_DESDE) . "')";
}

/**
 * Pagos con saldo a favor sin abonar todavía: id_pago, id_cliente, id_servicio,
 * referencia (folio PAG-…), fecha_pago y disponible (pesos). $filtro es una
 * condición SQL extra sobre p (por ejemplo "p.id_cliente = 15"; ya validada).
 *
 * Pagos de UISP: solo los que el personal aprobó en Revisión UISP (o todos si
 * UBB_UISP_SALDO_FAVOR=1); sin decisión del personal, nunca más de lo que UISP
 * registró a favor (así lo que pagó facturas viejas no se vuelve saldo a favor).
 * Pagos de la oficina: todo lo que sobró.
 */
function consultaSaldoFavor(mysqli $conexion, string $filtro = '1'): string
{
    $uispAutomatico = getenv('UBB_UISP_SALDO_FAVOR') === '1';

    return "
        SELECT p.id_pago, p.id_cliente, p.id_servicio, p.fecha_pago,
               CONCAT('PAG-', LPAD(p.id_pago, 6, '0')) AS referencia,
               IF(MAX(u.decision_revision) = 'SALDO_FAVOR' OR COALESCE(p.referencia, '') NOT LIKE 'UISP-%',
                  p.monto - COALESCE(SUM(po.monto_aplicado), 0),
                  LEAST(p.monto - COALESCE(SUM(po.monto_aplicado), 0), COALESCE(MAX(u.credito_uisp), 0))
               ) AS disponible
        FROM pagos p
        LEFT JOIN pagos_obligaciones po ON po.id_pago = p.id_pago
        LEFT JOIN uisp_pagos_importacion u ON u.id_pago_ubb = p.id_pago
        WHERE p.estado_pago = 'PAGADO'
          AND p.id_servicio IS NOT NULL
          AND ($filtro)
          AND (
                (p.referencia LIKE 'UISP-%'
                 AND (" . ($uispAutomatico ? '1' : "u.decision_revision = 'SALDO_FAVOR'") . "))
             OR " . condicionSaldoFavorOficina($conexion) . "
          )
        GROUP BY p.id_pago, p.id_cliente, p.id_servicio, p.referencia, p.monto, p.fecha_pago
        HAVING disponible > 0
    ";
}
