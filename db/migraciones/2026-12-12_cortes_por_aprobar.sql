-- Cortes por aprobar: suspender_vencidos.php ya no corta solo (salvo con
-- UBB_CORTES_AUTOMATICOS=1). Cada día deja aquí los servicios que se
-- cortarían, con el detalle de por qué; una persona los aprueba o descarta
-- en Cortes y reactivaciones y la siguiente ejecución envía a Grezz solo los
-- aprobados del día.
--
-- Solo crea una tabla nueva; no cambia ninguna fila existente.
--
--   mariadb ubb_pagos_pruebas < 2026-12-12_cortes_por_aprobar.sql
--   mariadb ubb_pagos < 2026-12-12_cortes_por_aprobar.sql

CREATE TABLE IF NOT EXISTS cortes_por_aprobar (
    id_propuesta   INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    fecha          DATE NOT NULL COMMENT 'Día en que se propone el corte',
    id_servicio    INT UNSIGNED NOT NULL,
    id_cliente     INT UNSIGNED NOT NULL,
    saldo_vencido  DECIMAL(10,2) NOT NULL,
    vencimiento    DATE NOT NULL COMMENT 'Vencimiento de la mensualidad más antigua',
    referencia     VARCHAR(64) NULL,
    motivo         VARCHAR(500) NOT NULL,
    detalle_json   TEXT NULL COMMENT 'Mensualidades, facturas que las confirman y últimos pagos',
    estado         ENUM('POR_APROBAR', 'APROBADO', 'DESCARTADO', 'ENVIADO', 'YA_NO_APLICA', 'VENCIDO')
                   NOT NULL DEFAULT 'POR_APROBAR',
    decidido_por   VARCHAR(150) NULL,
    decidido_en    DATETIME NULL,
    nota           VARCHAR(255) NULL,
    id_solicitud   CHAR(36) NULL COMMENT 'Solicitud enviada a Grezz',
    creado_en      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    actualizado_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_corte_dia (fecha, id_servicio),
    KEY idx_corte_estado (estado, fecha)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
