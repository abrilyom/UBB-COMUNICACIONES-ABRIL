-- Pagos por factura de la plataforma (Jamileth).
--
-- Un pago puede cubrir una factura de la plataforma completa, una parte, o varias
-- mensualidades a la vez (p. ej. un pago de UISP de $550 que cubre $250 de un mes de
-- UISP y $300 de una factura de la plataforma). Esta vista da el detalle de lo que UBB
-- aplicó a cada factura: una fila por (factura, pago). Es solo informativa: la
-- plataforma no maneja pagos, solo muestra el estado de su factura con
-- vw_estado_facturas (2026-12-11_vista_estado_facturas.sql).
--
--   id_factura       factura de la plataforma (facturas.id_factura)
--   id_pago          pago de UBB; folio_pago = PAG-000123
--   monto_aplicado   lo que ese pago cubre de ESA factura (lo que debe aplicar)
--   monto_pago       monto completo del pago (solo informativo)
--   estado_pago      aplicar solo PAGADO; si un pago aplicado pasa a CANCELADO
--                    (o deja de aparecer), retirarlo
--   metodo_pago      CORTESIA = descuento de UISP, cubre la factura pero no es dinero
--   origen           UBB (registrado en UBB o conciliación bancaria) o UISP (cobrado en UISP)
--
-- Solo crea una vista; no cambia ninguna fila.
--
--   mariadb ubb_pagos_pruebas < 2026-12-10_vista_pagos_por_factura.sql
--   mariadb ubb_pagos < 2026-12-10_vista_pagos_por_factura.sql
--
-- La plataforma lee con su propio usuario: darle permiso solo de lectura sobre la vista
-- (cambiar el usuario y host por los de la plataforma):
--   GRANT SELECT ON ubb_pagos.vw_pagos_por_factura TO 'usuario_plataforma'@'host';

CREATE OR REPLACE VIEW vw_pagos_por_factura AS
SELECT
    o.id_factura,
    p.id_pago,
    CONCAT('PAG-', LPAD(p.id_pago, 6, '0')) AS folio_pago,
    p.id_cliente,
    p.id_servicio,
    o.id_obligacion,
    SUM(po.monto_aplicado) AS monto_aplicado,
    p.monto AS monto_pago,
    p.fecha_pago,
    p.metodo_pago,
    p.referencia,
    p.estado_pago,
    CASE WHEN COALESCE(p.referencia, '') LIKE 'UISP-%' THEN 'UISP' ELSE 'UBB' END AS origen,
    MAX(po.fecha_aplicacion) AS fecha_aplicacion
FROM pagos_obligaciones po
INNER JOIN obligaciones_pago o ON o.id_obligacion = po.id_obligacion
INNER JOIN pagos p ON p.id_pago = po.id_pago
WHERE o.id_factura IS NOT NULL
GROUP BY
    o.id_factura, p.id_pago, p.id_cliente, p.id_servicio, o.id_obligacion,
    p.monto, p.fecha_pago, p.metodo_pago, p.referencia, p.estado_pago;
