-- Método de pago SALDO_UISP: la parte de una factura de UISP que UISP cubrió
-- con dinero que el cliente ya había pagado antes (por ejemplo, un pago por
-- adelantado de octubre que vino en el CSV sin ID de UISP). Lo registra
-- scripts/aplicar_saldo_uisp.php para que la mensualidad quede pagada en
-- Pagos igual que en UISP. No es ingreso nuevo: los totales de ingresos lo
-- excluyen, como a CORTESIA.
-- Solo agrega un valor al final de la lista; no cambia ninguna fila.
--
--   mariadb ubb_pagos_pruebas < 2026-12-13_pago_saldo_uisp.sql
--   mariadb ubb_pagos < 2026-12-13_pago_saldo_uisp.sql

ALTER TABLE pagos
    MODIFY COLUMN metodo_pago
        ENUM('EFECTIVO', 'TRANSFERENCIA', 'DEPOSITO', 'TARJETA', 'OXXO', '3B', 'OTRO', 'CORTESIA', 'SALDO_UISP') NOT NULL;
