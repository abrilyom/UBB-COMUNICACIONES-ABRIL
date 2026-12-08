-- REVISAR LA CONSISTENCIA DE LOS DATOS DE UBB PAGOS
-- Solo lee: no cambia nada. Cada bloque debería salir vacío o en 0;
-- si algo sale, es un dato que hay que revisar.
--
--   sudo mariadb ubb_pagos < pagos/scripts/revisar_consistencia.sql

SELECT '1. Mensualidades PAGADAS sin cubrir completas (debería salir vacío)' AS revision;
SELECT o.id_obligacion, o.id_cliente, o.id_servicio, o.periodo, o.monto,
       COALESCE(SUM(CASE WHEN p.estado_pago = 'PAGADO' THEN po.monto_aplicado END), 0) AS pagado
FROM obligaciones_pago o
LEFT JOIN pagos_obligaciones po ON po.id_obligacion = o.id_obligacion
LEFT JOIN pagos p ON p.id_pago = po.id_pago
WHERE o.estado = 'PAGADA'
GROUP BY o.id_obligacion
HAVING pagado < o.monto
LIMIT 50;

SELECT '2. Mensualidades PENDIENTES que ya están cubiertas (debería salir vacío)' AS revision;
SELECT o.id_obligacion, o.id_cliente, o.id_servicio, o.periodo, o.monto,
       SUM(CASE WHEN p.estado_pago = 'PAGADO' THEN po.monto_aplicado END) AS pagado
FROM obligaciones_pago o
JOIN pagos_obligaciones po ON po.id_obligacion = o.id_obligacion
JOIN pagos p ON p.id_pago = po.id_pago
WHERE o.estado = 'PENDIENTE'
GROUP BY o.id_obligacion
HAVING pagado >= o.monto
LIMIT 50;

SELECT '3. Pagos aplicados por más de lo que valen (debería salir vacío)' AS revision;
SELECT p.id_pago, p.id_cliente, p.monto, SUM(po.monto_aplicado) AS aplicado
FROM pagos p
JOIN pagos_obligaciones po ON po.id_pago = p.id_pago
GROUP BY p.id_pago
HAVING aplicado > p.monto
LIMIT 50;

SELECT '4. Mensualidades repetidas del mismo servicio y mes (debería salir vacío)' AS revision;
SELECT id_servicio, periodo, COUNT(*) AS cuantas, GROUP_CONCAT(id_obligacion) AS ids
FROM obligaciones_pago
WHERE concepto = 'MENSUALIDAD' AND estado <> 'CANCELADA'
GROUP BY id_servicio, periodo
HAVING cuantas > 1
LIMIT 50;

SELECT '5. Pagos PAGADOS sin servicio (debería salir vacío)' AS revision;
SELECT id_pago, id_cliente, monto, fecha_pago, metodo_pago, referencia
FROM pagos
WHERE estado_pago = 'PAGADO' AND id_servicio IS NULL
LIMIT 50;

SELECT '6. Pagos con el mismo folio de terminal (debería salir vacío)' AS revision;
SELECT TRIM(referencia) AS folio, COUNT(*) AS veces, GROUP_CONCAT(id_pago) AS pagos
FROM pagos
WHERE metodo_pago = 'TARJETA' AND estado_pago IN ('PAGADO', 'PENDIENTE') AND TRIM(COALESCE(referencia, '')) <> ''
GROUP BY TRIM(referencia)
HAVING veces > 1;

SELECT '7. Transferencias por confirmar con más de 7 días' AS revision;
SELECT id_pago, id_cliente, monto, fecha_pago, metodo_pago
FROM pagos
WHERE estado_pago = 'PENDIENTE' AND fecha_pago < NOW() - INTERVAL 7 DAY
ORDER BY fecha_pago
LIMIT 50;

SELECT '8. Cortes o reactivaciones sin respuesta de RADIUS hace más de 1 hora' AS revision;
SELECT id_solicitud, id_servicio, accion, estado, fecha_solicitud
FROM solicitudes_estado_servicio
WHERE estado = 'PENDIENTE' AND fecha_solicitud < NOW() - INTERVAL 1 HOUR
ORDER BY fecha_solicitud
LIMIT 50;

SELECT '9. Procesos automáticos: último resultado de cada uno' AS revision;
SELECT e.proceso, e.modo, e.resultado, e.fecha_fin, LEFT(COALESCE(e.mensaje, ''), 120) AS mensaje
FROM automatizacion_ejecuciones e
JOIN (SELECT proceso, MAX(id_ejecucion) AS ultima FROM automatizacion_ejecuciones GROUP BY proceso) u
  ON u.ultima = e.id_ejecucion
ORDER BY e.proceso;

SELECT '10. Pagos de UISP esperando decisión en Revisión UISP' AS revision;
SELECT COUNT(*) AS en_revision
FROM uisp_pagos_importacion
WHERE estado_aplicacion = 'REVISION';
