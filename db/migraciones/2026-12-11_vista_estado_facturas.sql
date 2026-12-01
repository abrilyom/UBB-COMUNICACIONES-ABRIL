-- Estado de cobro de cada factura de la plataforma (Jamileth), ya calculado por UBB.
--
-- Los pagos los maneja solo UBB (registro, conciliación bancaria, pagos de UISP,
-- cancelaciones). La plataforma no aplica ni calcula nada: solo muestra lo que dice
-- esta vista, una fila por factura.
--
--   id_factura          factura de la plataforma (facturas.id_factura)
--   monto_cobrado       lo que UBB cobra por esa factura (su total; más reconexión si UBB la sumó)
--   pagado              lo cubierto por pagos PAGADO (incluye descuentos de cortesía)
--   saldo               lo que falta
--   estado_cobro        PAGADA | PARCIAL | PENDIENTE | CANCELADA
--   fecha_ultimo_pago   fecha del último pago PAGADO
--   folios_pago         pagos de UBB que la cubren (PAG-000123, …), solo para mostrar
--
-- Si un pago se cancela en UBB, la vista lo deja de contar sola.
-- El detalle por pago está en vw_pagos_por_factura (2026-12-10_…), solo informativo.
--
-- Solo crea una vista; no cambia ninguna fila.
--
--   mariadb ubb_pagos_pruebas < 2026-12-11_vista_estado_facturas.sql
--   mariadb ubb_pagos < 2026-12-11_vista_estado_facturas.sql
--   GRANT SELECT ON ubb_pagos.vw_estado_facturas TO 'jami_lectura'@'192.168.100.221';

CREATE OR REPLACE VIEW vw_estado_facturas AS
SELECT
    o.id_factura,
    o.id_cliente,
    o.id_servicio,
    o.periodo,
    o.monto AS monto_cobrado,
    COALESCE(SUM(CASE WHEN p.estado_pago = 'PAGADO' THEN po.monto_aplicado END), 0) AS pagado,
    GREATEST(o.monto - COALESCE(SUM(CASE WHEN p.estado_pago = 'PAGADO' THEN po.monto_aplicado END), 0), 0) AS saldo,
    CASE
        WHEN o.estado = 'CANCELADA' THEN 'CANCELADA'
        WHEN COALESCE(SUM(CASE WHEN p.estado_pago = 'PAGADO' THEN po.monto_aplicado END), 0) >= o.monto THEN 'PAGADA'
        WHEN COALESCE(SUM(CASE WHEN p.estado_pago = 'PAGADO' THEN po.monto_aplicado END), 0) > 0 THEN 'PARCIAL'
        ELSE 'PENDIENTE'
    END AS estado_cobro,
    MAX(CASE WHEN p.estado_pago = 'PAGADO' THEN p.fecha_pago END) AS fecha_ultimo_pago,
    GROUP_CONCAT(
        DISTINCT CASE WHEN p.estado_pago = 'PAGADO' THEN CONCAT('PAG-', LPAD(p.id_pago, 6, '0')) END
        ORDER BY p.id_pago SEPARATOR ', '
    ) AS folios_pago
FROM obligaciones_pago o
LEFT JOIN pagos_obligaciones po ON po.id_obligacion = o.id_obligacion
LEFT JOIN pagos p ON p.id_pago = po.id_pago
WHERE o.id_factura IS NOT NULL
GROUP BY o.id_obligacion, o.id_factura, o.id_cliente, o.id_servicio, o.periodo, o.monto, o.estado;
