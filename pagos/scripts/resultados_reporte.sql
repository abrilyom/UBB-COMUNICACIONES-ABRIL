-- Números para el Capítulo IV (Resultados) del reporte de residencia.
-- SOLO LECTURA: únicamente consultas SELECT, no cambia nada.
-- No muestra nombres de clientes ni de usuarios, solo cantidades y montos.
--
-- En dns-server (como dns-root, dentro de la carpeta del repositorio):
--   sudo mariadb -t ubb_pagos < pagos/scripts/resultados_reporte.sql

SELECT '1. Pagos recibidos (sin cortesias, sin SALDO_UISP y sin los 4 de prueba)' AS consulta;
SELECT DATE(MIN(fecha_pago)) AS primer_pago, DATE(MAX(fecha_pago)) AS ultimo_pago,
       COUNT(*) AS pagos, ROUND(SUM(monto), 2) AS ingresos
FROM pagos
WHERE estado_pago = 'PAGADO' AND metodo_pago NOT IN ('CORTESIA', 'SALDO_UISP')
  AND id_pago NOT IN (1, 2, 3, 4);

SELECT '2. Ingresos por origen' AS consulta;
SELECT CASE
           WHEN COALESCE(observaciones, '') LIKE 'Pago registrado en UISP%' THEN 'UISP'
           WHEN COALESCE(observaciones, '') LIKE '%Conciliación bancaria%' THEN 'Banco'
           ELSE 'Captura en la oficina'
       END AS origen,
       COUNT(*) AS pagos, ROUND(SUM(monto), 2) AS ingresos
FROM pagos
WHERE estado_pago = 'PAGADO' AND metodo_pago NOT IN ('CORTESIA', 'SALDO_UISP')
  AND id_pago NOT IN (1, 2, 3, 4)
GROUP BY origen ORDER BY ingresos DESC;

SELECT '3. Ingresos por mes' AS consulta;
SELECT DATE_FORMAT(fecha_pago, '%Y-%m') AS mes, COUNT(*) AS pagos, ROUND(SUM(monto), 2) AS ingresos
FROM pagos
WHERE estado_pago = 'PAGADO' AND metodo_pago NOT IN ('CORTESIA', 'SALDO_UISP')
  AND id_pago NOT IN (1, 2, 3, 4)
GROUP BY mes ORDER BY mes;

SELECT '4. Pagos por estado y metodo (todos)' AS consulta;
SELECT estado_pago, metodo_pago, COUNT(*) AS pagos, ROUND(SUM(monto), 2) AS monto
FROM pagos GROUP BY estado_pago, metodo_pago ORDER BY estado_pago, pagos DESC;

SELECT '5. Pagos de UISP sincronizados y como se aplicaron' AS consulta;
SELECT COALESCE(estado_aplicacion, 'SIN APLICAR') AS estado,
       COALESCE(decision_revision, '-') AS decision,
       SUM(uisp_payment_id IS NOT NULL) AS con_id_uisp,
       COUNT(*) AS pagos, ROUND(SUM(monto), 2) AS monto
FROM uisp_pagos_importacion
GROUP BY estado, decision ORDER BY pagos DESC;

SELECT '6. Mensualidades por estado' AS consulta;
SELECT estado, COUNT(*) AS mensualidades, ROUND(SUM(monto), 2) AS monto
FROM obligaciones_pago WHERE concepto = 'MENSUALIDAD'
GROUP BY estado;

SELECT '7. Cobranza por mes de las mensualidades' AS consulta;
SELECT o.periodo,
       COUNT(*) AS mensualidades,
       SUM(o.estado = 'PAGADA') AS pagadas,
       ROUND(SUM(o.monto), 2) AS esperado,
       ROUND(SUM(LEAST(COALESCE(a.pagado, 0), o.monto)), 2) AS cubierto
FROM obligaciones_pago o
LEFT JOIN (
    SELECT po.id_obligacion, SUM(po.monto_aplicado) AS pagado
    FROM pagos_obligaciones po
    INNER JOIN pagos p ON p.id_pago = po.id_pago AND p.estado_pago = 'PAGADO'
    GROUP BY po.id_obligacion
) a ON a.id_obligacion = o.id_obligacion
WHERE o.concepto = 'MENSUALIDAD' AND o.estado <> 'CANCELADA'
GROUP BY o.periodo ORDER BY o.periodo;

SELECT '8. Saldo de UISP aplicado (no es ingreso nuevo)' AS consulta;
SELECT COUNT(*) AS pagos, ROUND(SUM(monto), 2) AS monto
FROM pagos WHERE metodo_pago = 'SALDO_UISP' AND estado_pago = 'PAGADO';

SELECT '9. Movimientos del banco por estado' AS consulta;
SELECT tipo_movimiento, estado_conciliacion, COUNT(*) AS movimientos, ROUND(SUM(monto), 2) AS monto
FROM movimientos_bancarios
WHERE fuente_datos <> 'PRUEBA'
GROUP BY tipo_movimiento, estado_conciliacion;

SELECT '10. Solicitudes de corte y reactivacion' AS consulta;
SELECT accion, estado, COUNT(*) AS solicitudes,
       DATE(MIN(fecha_solicitud)) AS primera, DATE(MAX(fecha_solicitud)) AS ultima
FROM solicitudes_estado_servicio
GROUP BY accion, estado ORDER BY accion, estado;

SELECT '11. Ejecuciones de los procesos automaticos' AS consulta;
SELECT proceso, modo, resultado, COUNT(*) AS ejecuciones,
       DATE(MIN(fecha_inicio)) AS primera, DATE(MAX(fecha_inicio)) AS ultima
FROM automatizacion_ejecuciones
GROUP BY proceso, modo, resultado ORDER BY proceso, modo, resultado;

SELECT '12. Usuarios por rol' AS consulta;
SELECT rol, SUM(activo = 1) AS activos, SUM(activo = 0) AS inactivos
FROM pagos_usuarios GROUP BY rol;

SELECT '13. Pagos cancelados con motivo' AS consulta;
SELECT COUNT(*) AS cancelaciones FROM pagos_cancelaciones;

SELECT '14. Recordatorios generados' AS consulta;
SELECT tipo, estado, COUNT(*) AS avisos
FROM notificaciones_cola GROUP BY tipo, estado ORDER BY tipo, estado;
