-- Evita pagos duplicados en Registrar pago.
-- Cada vez que se abre el formulario lleva una ficha de un solo uso
-- (token_registro). Al guardar el pago se guarda la ficha; si el navegador
-- reenvía el mismo formulario (recargar la página, doble clic), el índice
-- único impide registrarlo otra vez y la página muestra el pago ya guardado.
-- Los pagos existentes quedan con NULL (el índice único admite varios NULL).
--
--   mariadb ubb_pagos_pruebas < 2026-12-07_pagos_token_registro.sql
--   mariadb ubb_pagos < 2026-12-07_pagos_token_registro.sql

ALTER TABLE pagos
    ADD COLUMN IF NOT EXISTS token_registro CHAR(32) NULL,
    ADD UNIQUE INDEX IF NOT EXISTS uq_pago_token_registro (token_registro);
