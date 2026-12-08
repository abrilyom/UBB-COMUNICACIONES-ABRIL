-- Pagos de UBB Pagos que se mandan al CRM de UISP (scripts/enviar_pagos_uisp.php).
-- Una fila por pago de UBB: así nunca se manda dos veces y, si el pago se
-- cancela en UBB, se sabe qué pago de UISP hay que borrar. También sirve para
-- que sincronizar_pagos_uisp.php no traiga de regreso como "pago nuevo de UISP"
-- un pago que salió de UBB.
--
-- estado:
--   ENVIANDO   se está mandando (si se queda así, UISP no respondió: revisar a mano
--              en UISP antes de reintentar, para no duplicarlo)
--   ENVIADO    UISP lo guardó (uisp_payment_id)
--   OMITIDO    no se puede mandar (cliente sin ID de UISP, método sin equivalente…)
--   ERROR      UISP lo rechazó (mensaje); se reintenta en la siguiente ejecución
--   ELIMINADO  el pago se canceló en UBB y se borró en UISP
--
-- Solo crea una tabla; no cambia ninguna fila.
--
--   mariadb ubb_pagos_pruebas < 2026-12-17_uisp_pagos_enviados.sql
--   mariadb ubb_pagos < 2026-12-17_uisp_pagos_enviados.sql

CREATE TABLE IF NOT EXISTS uisp_pagos_enviados (
    id_pago          INT NOT NULL PRIMARY KEY COMMENT 'Pago de UBB (pagos.id_pago)',
    uisp_client_id   VARCHAR(20) NULL,
    uisp_payment_id  INT UNSIGNED NULL COMMENT 'Pago creado en UISP',
    estado           ENUM('ENVIANDO', 'ENVIADO', 'OMITIDO', 'ERROR', 'ELIMINADO') NOT NULL,
    mensaje          VARCHAR(500) NULL,
    intentos         SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    enviado_en       DATETIME NULL,
    actualizado_en   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_uisp_payment (uisp_payment_id),
    KEY idx_estado (estado)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
