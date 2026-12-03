-- Cancelar pagos desde Pagos (Historial, expediente del cliente, Pagos de hoy).
--
-- Cada cancelación guarda quién la hizo (sesión de la plataforma), cuándo y
-- por qué, además del estado que tenía el pago y las mensualidades que
-- volvieron a PENDIENTE. Un pago solo se puede cancelar una vez.
--
-- Al cancelar, pagos.estado_pago pasa a CANCELADO; las filas de
-- pagos_obligaciones se conservan (todo el sistema ya cuenta solo los pagos
-- PAGADO), y las mensualidades que ese pago dejaba PAGADAS vuelven a
-- PENDIENTE si sin él ya no quedan cubiertas.
--
-- Solo crea una tabla; no cambia ninguna fila. Mientras no se aplique, el
-- botón "Cancelar" no aparece.
--
--   mariadb ubb_pagos_pruebas < 2026-12-14_pagos_cancelaciones.sql
--   mariadb ubb_pagos < 2026-12-14_pagos_cancelaciones.sql

CREATE TABLE IF NOT EXISTS pagos_cancelaciones (
    id_cancelacion INT UNSIGNED NOT NULL AUTO_INCREMENT,
    id_pago INT NOT NULL,
    estado_anterior VARCHAR(20) NOT NULL
        COMMENT 'Estado del pago antes de cancelarlo (PAGADO o PENDIENTE)',
    motivo VARCHAR(500) NOT NULL,
    id_usuario INT UNSIGNED NULL
        COMMENT 'id_usuario de la plataforma que canceló',
    cancelado_por VARCHAR(160) NULL
        COMMENT 'Nombre y rol de quien canceló, como se veía al cancelar',
    cancelado_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    mensualidades_reabiertas VARCHAR(500) NULL
        COMMENT 'id_obligacion que volvieron a PENDIENTE, separadas por coma',
    PRIMARY KEY (id_cancelacion),
    UNIQUE KEY uq_cancelacion_pago (id_pago),
    KEY idx_cancelacion_fecha (cancelado_en)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
