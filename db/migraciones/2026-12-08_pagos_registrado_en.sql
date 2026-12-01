-- Hora en que se registró cada pago desde "Registrar pago".
-- Sirve para avisar si se intenta guardar un pago igual (mismo cliente,
-- servicio, monto, método y fecha) a otro registrado en los últimos
-- 10 minutos: la página pide confirmar que es otro pago distinto.
-- Los pagos existentes e importados quedan en NULL.
--
--   mariadb ubb_pagos_pruebas < 2026-12-08_pagos_registrado_en.sql
--   mariadb ubb_pagos < 2026-12-08_pagos_registrado_en.sql

ALTER TABLE pagos
    ADD COLUMN IF NOT EXISTS registrado_en DATETIME NULL
        COMMENT 'Fecha y hora en que se registró desde Registrar pago',
    ADD INDEX IF NOT EXISTS idx_pago_registrado_en (registrado_en);
