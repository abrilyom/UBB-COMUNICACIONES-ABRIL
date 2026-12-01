-- Servicios sin cobro (clientes especiales: empleados, familiares, cortesías).
-- La plataforma los marca en ubb_plataforma.servicios.sin_cobro = 1 con su
-- motivo_sin_cobro. Sus mensualidades pendientes quedan CANCELADAS con
-- no_cobro_motivo = 'SIN_COBRO' (scripts/servicios_sin_cobro.php) y ya no se
-- les generan mensualidades nuevas.
-- Requiere antes 2026-12-05_meses_sin_servicio.sql. Solo agrega un valor; no cambia filas.
--
--   mariadb ubb_pagos_pruebas < 2026-12-09_servicios_sin_cobro.sql
--   mariadb ubb_pagos < 2026-12-09_servicios_sin_cobro.sql

ALTER TABLE obligaciones_pago
    MODIFY COLUMN no_cobro_motivo ENUM('MES_DEL_CORTE', 'SERVICIO_CORTADO', 'SIN_COBRO') NULL;
