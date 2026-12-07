-- Avisos que ya no deben enviarse (2026-12-07).
--
-- enviar_notificaciones.php marca DESCARTADA, sin enviarla:
--   - la que lleva más de 2 días en la cola (llegaría tarde), y
--   - el recordatorio de una mensualidad que ya se pagó (en Pagos o en UISP).
-- El motivo queda en respuesta_proveedor.

ALTER TABLE notificaciones_cola
    MODIFY estado ENUM('PENDIENTE', 'ENVIADA', 'ERROR', 'SIN_TELEFONO', 'DESCARTADA')
        NOT NULL DEFAULT 'PENDIENTE';

-- Para que la página Notificaciones encuentre rápido el aviso de cada mensualidad.
ALTER TABLE notificaciones_cola
    ADD INDEX IF NOT EXISTS idx_notificacion_obligacion (id_obligacion);
