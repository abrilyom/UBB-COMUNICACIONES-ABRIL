# Automatización de pagos y servicios

Ciclo diario completo, sin intervención manual:

```
Movimientos BBVA (CSV hoy, API después)
        │  importar_movimientos_bancarios.php
        ▼
movimientos_bancarios (PENDIENTE)
        │  conciliar_automatico.php
        ├── referencia válida e importe correcto ──► pago PAGADO ──► REACTIVAR (Grezz) + aviso "pago recibido"
        └── dudas (sin referencia, importe mayor, duplicado…) ──► REVISION (motivo en conciliacion_revisiones)

obligaciones_pago vencidas más de 10 días
        │  suspender_vencidos.php
        ▼
SUSPENDER (Grezz) + aviso "suspensión"

generar_recordatorios.php ──► notificaciones_cola ──► enviar_notificaciones.php (WhatsApp / SMS)
```

## Reglas

| Regla | Valor |
|---|---|
| Periodo de gracia | 10 días después del vencimiento (`UBB_DIAS_GRACIA`) |
| Corte | Día 11 después del vencimiento |
| Recordatorios | 3 días antes, el día del vencimiento y el día 10 (último aviso) |
| Referencia mensual | `UBBC<cliente>S<servicio>M<AAAAMMDD>` → mensualidad exacta |
| Referencia permanente | `UBBC<cliente>S<servicio>` → mensualidad pendiente más antigua |
| Método | Con clave de rastreo = TRANSFERENCIA; sin clave = DEPÓSITO |
| Pagos parciales | Se aplican; la mensualidad sigue PENDIENTE hasta cubrir el saldo |
| Importe mayor al saldo | A revisión manual |
| Reactivación | Solo si el servicio ya no tiene mensualidades fuera de gracia |
| Suspensión | No se envía si el servicio ya está suspendido, si hay una solicitud pendiente o si hay un abono sin conciliar con su referencia |

## Instalación

1. Crear las tablas nuevas (primero en pruebas):

   ```bash
   mysql -u USUARIO -p ubb_pagos_pruebas < db/migraciones/2026-11-25_automatizacion.sql
   ```

2. Probar en simulación (no guarda nada):

   ```bash
   cd /var/www/html/pagos/scripts
   UBB_PAGOS_ENTORNO=pruebas php conciliar_automatico.php
   UBB_PAGOS_ENTORNO=pruebas php suspender_vencidos.php
   UBB_PAGOS_ENTORNO=pruebas php generar_recordatorios.php
   UBB_PAGOS_ENTORNO=pruebas php enviar_notificaciones.php
   ```

3. Cuando los resultados sean correctos, agregar `--confirmar` (o `--enviar` en notificaciones).

## Tareas programadas (cron)

Ejemplo para `crontab -e` dentro del contenedor o servidor donde corre PHP:

```cron
# Conciliar pagos cada 30 minutos (7:00 a 22:00)
*/30 7-22 * * *  cd /var/www/html/pagos/scripts && php conciliar_automatico.php --confirmar >> /var/log/ubb/conciliacion.log 2>&1

# Reintentar solicitudes que Grezz no confirmó
*/10 * * * *     cd /var/www/html/pagos/api && php recuperar_pendientes.php >> /var/log/ubb/grezz.log 2>&1

# Recordatorios diarios a las 9:00 y envío a las 9:05
0 9 * * *        cd /var/www/html/pagos/scripts && php generar_recordatorios.php --confirmar >> /var/log/ubb/notificaciones.log 2>&1
5 9 * * *        cd /var/www/html/pagos/scripts && php enviar_notificaciones.php --enviar >> /var/log/ubb/notificaciones.log 2>&1

# Suspensiones automáticas en la madrugada (2:00), después de conciliar (ver "Cortes automáticos en la madrugada")
0 2 * * *        cd /var/www/html/pagos/scripts && (php conciliar_automatico.php --confirmar && UBB_AUTOMATIZACION_DESDE=2026-12-01 php suspender_vencidos.php --confirmar --enviar) >> /var/log/ubb/suspension.log 2>&1
```

### Frenos de seguridad de la suspensión

- `UBB_AUTOMATIZACION_DESDE` (obligatoria para confirmar): solo se consideran las mensualidades que vencen desde esa fecha, para no cortar por adeudos históricos cobrados fuera del sistema.
- `UBB_MAX_SUSPENSIONES` (20 por defecto): máximo de cortes por madrugada; los demás esperan a la siguiente (`--forzar` quita el máximo).
- Si Grezz no responde, no se suspende a nadie.

### Reactivación de los que pagaron por otro medio

`conciliar_automatico.php` solo reactiva lo que se paga por el banco. `scripts/reactivar_pagados.php` cubre lo demás (ventanilla, UISP o cualquier otro origen). Reactiva un servicio solo si se cumple todo esto:

- Grezz lo reporta `SUSPENDIDO` y no se cortó desde su panel ni desde UISP (`suspendido_por` = `PAGOS` o vacío).
- La última solicitud de UBB Pagos para ese servicio es una `SUSPENDER` `COMPLETADA`, es decir, lo cortó UBB Pagos.
- Tiene un pago `PAGADO` que no es cortesía, con fecha del día del corte o posterior. "No debe nada vencido" no basta: después del corte `meses_sin_servicio.php` cancela los meses anteriores y la mensualidad del mes actual todavía no vence, así que se reactivaría sin haber pagado.
- No le queda ninguna mensualidad con saldo que venza hoy o antes, o sea, pagó el mes actual con su reconexión.
- Es de un tipo habilitado (`UBB_TIPOS_AUTOMATICOS`), está en el grupo piloto y no es un servicio protegido.

Si ya se pidió la reactivación, no se repite en 24 horas: `recuperar_pendientes.php` reintenta las pendientes y las rechazadas aparecen en el tablero ("pagaron y siguen cortados"). Si Grezz no responde, no se envía nada. Se registra como proceso `REACTIVACION` en el monitor de "Suspensiones y reactivaciones".

```bash
sudo docker exec servidor-aviso-yomyom php /var/www/html/pagos/scripts/reactivar_pagados.php               # simulación
sudo docker exec -e UBB_GREZZ_REAL=1 servidor-aviso-yomyom php /var/www/html/pagos/scripts/reactivar_pagados.php --confirmar
```

Cron (cada 5 minutos, en el crontab de root):

```cron
*/5 * * * * docker exec -e UBB_GREZZ_REAL=1 servidor-aviso-yomyom php /var/www/html/pagos/scripts/reactivar_pagados.php --confirmar >> /var/log/ubb/reactivacion.log 2>&1
```

## Notificaciones

La configuración vive en `/etc/ubb-notificaciones.env` (fuera del repositorio). Ver el encabezado de `pagos/scripts/enviar_notificaciones.php`.

- **WhatsApp Cloud API (Meta):** requiere una cuenta de WhatsApp Business verificada y plantillas aprobadas por Meta, porque los mensajes que inicia la empresa solo pueden enviarse con plantilla.
- **SMS (Twilio):** se activa en minutos con una cuenta y número; tiene costo por mensaje.
- **Sin proveedor:** los mensajes quedan en la cola y el personal los envía desde el módulo Notificaciones.

## Pagos registrados en UISP (mientras llega la API de BBVA)

`pagos/scripts/sincronizar_pagos_uisp.php` lee los pagos que el personal captura en el CRM de UISP y los guarda en `uisp_pagos_importacion`, la misma tabla del CSV del 15/10/2026. Así el historial, el panel y los reportes se actualizan solos.

- **Solo lectura sobre UISP**: usa una llave de aplicación de tipo *Lectura*; no cambia nada en el CRM.
- **Sin duplicados**: cada pago guarda su `uisp_payment_id` (índice único). Si el pago ya venía en el CSV (misma fecha/hora, cliente y monto), solo se le asigna el ID a esa fila.
- Guarda además las facturas que cubrió el pago (`facturas_uisp_json`) y el saldo a favor (`credito_uisp`).
- Normaliza el método igual que el CSV: Efectivo, Transferencia bancaria, Depósito y Tarjeta Débito/Crédito; los demás (cortesía, personalizado, cheque…) quedan como `REVISAR`.
- Limitación: si un pago se **borra o edita** en UISP después de sincronizarse, aquí no se refleja.

### Instalación

1. Aplicar la migración (primero en pruebas):

   ```bash
   mariadb ubb_pagos < db/migraciones/2026-11-27_pagos_uisp_api.sql
   ```

2. Guardar la llave del CRM (Sistema → Seguridad → Claves de aplicación, tipo *Lectura*) fuera del repositorio:

   ```bash
   sudo install -m 600 /dev/null /etc/ubb-uisp.token && sudo nano /etc/ubb-uisp.token
   ```

   El archivo debe poder leerlo el usuario que ejecuta PHP.

3. Simular y, si el resumen es correcto, confirmar la carga desde el día del CSV:

   ```bash
   cd /var/www/html/pagos/scripts
   php sincronizar_pagos_uisp.php --desde=2026-10-15
   php sincronizar_pagos_uisp.php --desde=2026-10-15 --confirmar
   ```

4. Programarlo en el crontab de root de **dns-server** (PHP vive en el contenedor `servidor-aviso-yomyom`; revisa los últimos 7 días cada 15 minutos y es seguro repetirlo):

   ```cron
   */15 * * * *  docker exec servidor-aviso-yomyom php /var/www/html/pagos/scripts/sincronizar_pagos_uisp.php --confirmar >> /var/log/ubb/pagos_uisp.log 2>&1
   ```

Variables opcionales: `UBB_UISP_URL`, `UBB_UISP_TOKEN_FILE`, `UBB_UISP_CA` (certificado del CRM para verificar TLS; sin ella no se verifica) y `UBB_UISP_DIAS`.

### Aviso al monitoreo (Telegram) en cortes y reactivaciones

Cuando Grezz confirma un corte o una reactivación real (solicitud `COMPLETADA`), `pagos/api/procesador_grezz.php` avisa al servidor de monitoreo de Christian con `pagos/api/aviso_monitoreo.php`, para que Telegram lo reporte como **corte por pago** y no como falla de antena o fibra:

```http
POST http://192.168.100.224:5000/api/v1/webhook/administrativo
X-API-Key: <llave>
Content-Type: application/json

{"accion": "BAJA_PAGO", "mac": "18:E8:29:D7:46:E9", "motivo": "Adeudo mensual", "ejecutado_por": "Pagos"}
```

`SUSPENDER` → `BAJA_PAGO` y `REACTIVAR` → `REACTIVACION`. La MAC se toma de Grezz. Las solicitudes `SIMULADA` no se avisan. Si el aviso falla, el corte sigue igual y el error queda en el log de PHP.

Para activarlo (sin la llave no se envía nada), en **dns-server**:

1. Guardar la llave fuera del repositorio:

   ```bash
   sudo install -m 600 /dev/null /etc/ubb-monitoreo.key && sudo nano /etc/ubb-monitoreo.key
   ```

2. Copiarla al contenedor, que solo monta la carpeta del proyecto y no ve el `/etc` del servidor. Queda con los mismos permisos que `/etc/ubb-grezz.token` (`root:www-data`, 640):

   ```bash
   sudo docker cp /etc/ubb-monitoreo.key servidor-aviso-yomyom:/etc/ubb-monitoreo.key
   sudo docker exec servidor-aviso-yomyom sh -c 'chown root:www-data /etc/ubb-monitoreo.key && chmod 640 /etc/ubb-monitoreo.key'
   ```

   **Si el contenedor se vuelve a crear** (por ejemplo con `docker compose up` tras un cambio), la copia se pierde, igual que los tokens de Grezz: hay que repetir este paso.

3. Probar con el mismo usuario que usa la página (llega un aviso de prueba a Telegram; avisar antes a Christian). Debe responder `bool(true)`:

   ```bash
   sudo docker exec -u www-data servidor-aviso-yomyom php -r 'require "/var/www/html/pagos/api/aviso_monitoreo.php"; var_dump(avisarMonitoreo("SUSPENDER", 0, "Prueba de integración", ["mac" => "00:11:22:33:44:55"]));'
   ```

`dns-root` no está en el grupo `docker`, por eso los comandos de Docker van con `sudo` (los de `git`, no).

Variables opcionales: `UBB_MONITOREO_URL` y `UBB_MONITOREO_KEY_FILE`.

### Avisos de la plataforma en la campanita

La campanita del encabezado muestra los avisos que la plataforma deja para Pagos (factura nueva, factura vencida, corte por adeudo, cambios de servicio). El contador indica cuántos hay pendientes y cada aviso tiene **Marcar revisado**.

- `pagos/api/cliente_avisos_plataforma.php` consulta la API de la plataforma con la llave de Pagos: `GET …/notificaciones.php` (pendientes) y `POST …/notificaciones.php?revisada=<id>` (marcar revisado), con el encabezado `X-API-Key`.
- `pagos/avisos_plataforma.php` es el puente que usa el navegador (`pagos/avisos-plataforma.js`): la llave nunca llega al navegador.
- La lista se guarda 60 s en caché (también cuando la plataforma falla), para que el encabezado no haga lentas las páginas. **Actualizar** la consulta de nuevo.

Para activarlo, en **dns-server** (sin la llave la campanita dice que no pudo consultar los avisos):

```bash
sudo install -m 600 /dev/null /etc/ubb-plataforma-avisos.key && sudo nano /etc/ubb-plataforma-avisos.key
sudo docker cp /etc/ubb-plataforma-avisos.key servidor-aviso-yomyom:/etc/ubb-plataforma-avisos.key
sudo docker exec servidor-aviso-yomyom sh -c 'chown root:www-data /etc/ubb-plataforma-avisos.key && chmod 640 /etc/ubb-plataforma-avisos.key'
```

Igual que la llave del monitoreo, la copia se pierde si el contenedor se vuelve a crear.

Variables opcionales: `UBB_PLATAFORMA_AVISOS_URL` (por defecto `http://192.168.100.221:8081/api/v1/notificaciones.php`) y `UBB_PLATAFORMA_AVISOS_KEY_FILE`.

### Inicio de sesión desde la plataforma (SSO)

La entrada principal a Pagos es la plataforma de Jamileth. Al dar clic en **Pagos** allá, el navegador llega con un pase de un solo uso que vence en 2 minutos (`/pagos/?sso=<pase>`, o `ver_cliente.php?id=N&sso=<pase>`).

- `pagos/includes/sesion.php` (incluido al inicio de cada página) cambia el pase por el usuario con `POST …/api/v1/sso.php` (campo `sso`, encabezado `X-API-Key`, la misma llave de los avisos) y lo guarda en la sesión: `id_usuario`, `nombre`, `correo`, `rol` (ADMINISTRADOR, OPERADOR o CONSULTA). Después quita el pase de la URL.
- El encabezado muestra el nombre y rol; **Salir** (`?salir=1`) borra la sesión y regresa a la plataforma.
- Al registrar un pago se guarda quién lo registró (`pagos.id_usuario_registro`, `pagos.registrado_por`, migración `2026-12-06_pagos_registrado_por.sql`) y el ticket imprime "Atendió".
- **Rol CONSULTA = solo ve:** `sesion.php` rechaza con 403 cualquier POST y las páginas de captura (`registrar.php`, `subir_comprobante.php`); el menú, los accesos directos, "Registrar pago" en la ficha del cliente, las decisiones de Revisión UISP y "Marcar revisado" de la campanita se esconden.
- **Sin sesión no se entra:** se manda a `login.php`, que tiene el botón **Entrar con la plataforma**. Si el pase venció o la plataforma no respondió, `login.php` lo dice.
- **Usuarios de respaldo:** abajo, en `login.php`, se puede entrar con un usuario propio de Pagos (tabla `pagos_usuarios`, ids desde 1000; se administran en `usuarios.php`). Son para cuando la plataforma no está disponible. Quien entra por la plataforma no cambia contraseña en Pagos (`cuenta.php` lo manda a la plataforma) y al **Salir** regresa a la plataforma.

Variables opcionales: `UBB_PLATAFORMA_SSO_URL` (por defecto la dirección de los avisos con `sso.php`) y `UBB_PLATAFORMA_URL` (la plataforma en el navegador, para Entrar/Salir; por defecto `http://192.168.102.221:8081/`).

### Facturas de UISP

`pagos/scripts/sincronizar_facturas_uisp.php` copia las facturas del CRM en `uisp_facturas` (solo lectura sobre UISP; no cambia pagos ni mensualidades): total, descuento, pagado, saldo, estado, periodo que cobra (leído del concepto, p. ej. *"1 Oct 2026 – 31 Oct 2026"*), conceptos (servicio, reconexión u otros cargos) y los pagos que la cubren.

Base para que "lo que debe el cliente" salga de la factura y no del precio del plan:

- Clientes que se facturan en **UISP** → `uisp_facturas`.
- Clientes nuevos que se facturan en la **plataforma de Jamileth** → `ubb_plataforma.vw_facturas_pendientes` (`total` = importe completo, `saldo` = lo que falta).
- Nunca tomar el mismo mes de un cliente de las dos fuentes.

Cada servicio se asigna a una fuente con `servicios.factura_en_plataforma` (acordado con Jamileth el 26/11/2026, ver *Clientes que se facturan en la plataforma*).

```bash
mariadb ubb_pagos < db/migraciones/2026-12-01_facturas_uisp.sql
docker exec servidor-aviso-yomyom php /var/www/html/pagos/scripts/sincronizar_facturas_uisp.php --desde=2026-10-01               # simulación
docker exec servidor-aviso-yomyom php /var/www/html/pagos/scripts/sincronizar_facturas_uisp.php --desde=2026-10-01 --confirmar
```

En el cron, cada hora (revisa las facturas de los últimos 62 días para actualizar su estado):

```cron
5 * * * *  docker exec servidor-aviso-yomyom php /var/www/html/pagos/scripts/sincronizar_facturas_uisp.php --confirmar >> /var/log/ubb/facturas_uisp.log 2>&1
```

### Aplicar los pagos de UISP a las mensualidades

Sincronizar solo guarda el historial. Para que los módulos (pagos de hoy, próximos, vencidos, suspensiones) los reflejen, `pagos/scripts/aplicar_pagos_uisp.php` registra cada pago en `pagos` y lo aplica a `obligaciones_pago`, igual que la conciliación bancaria:

| Caso | Resultado |
|---|---|
| Cliente UISP ligado a un solo cliente UBB (`clientes.uisp_id`) con adeudo en un solo servicio | Pago `PAGADO` (referencia `UISP-<id>`) aplicado de la mensualidad más antigua a la más nueva; la que llega a 0 queda `PAGADA` |
| Pago parcial | Se aplica; la mensualidad sigue pendiente |
| Paga más de lo que debe (o no debe nada) y UISP registró ese sobrante como saldo a favor del pago | Cubre lo que debe y el resto queda como **saldo a favor**: se abona solo a la siguiente mensualidad del mismo servicio (ahí solo se cobra la diferencia). Visible en la ficha del cliente |
| Paga más de lo que debe en UBB pero UISP no registró saldo a favor | `REVISION`: diferencia de precio o cargo extra entre UISP y UBB |
| Varios servicios con adeudo, cliente sin ligar o sin mensualidades registradas | `REVISION` |
| "Crédito de cortesía" (descuento, p. ej. por falla del servicio) | Se aplica con método `CORTESIA`: cubre la mensualidad, pero los totales de ingresos (panel, Pagos hoy, Historial, Reporte semanal, ficha del cliente) lo excluyen |
| Personalizado o cheque | `REVISION` (no se sabe si es dinero) |
| Pago anterior a la primera mensualidad del cliente en UBB (más de 20 días antes de su vencimiento) | `HISTORICO`: se guarda, no se aplica ni se revisa |
| Pago más de 20 días antes del vencimiento de la mensualidad pendiente más antigua | `REVISION` (puede ser de otro periodo) |

Los 20 días (`UBB_UISP_DIAS_ANTICIPO`) son un mes menos los 10 de gracia: un pago que llega antes de eso suele ser del periodo anterior, pagado con retraso.
| El servicio tiene un pago `PENDIENTE` en UBB o un pago igual `PAGADO` en ±3 días | `REVISION` (evita contar el mismo dinero dos veces) |

El resultado queda en `uisp_pagos_importacion.estado_aplicacion` (`APLICADO` / `REVISION` con `motivo_revision`). El personal los revisa en **Historial UISP** (`reporte_uisp.php`, filtro "Aplicación a mensualidades"). No llama a Grezz ni suspende o reactiva servicios.

```bash
mariadb ubb_pagos < db/migraciones/2026-11-28_aplicar_pagos_uisp.sql
mariadb ubb_pagos < db/migraciones/2026-11-29_pagos_uisp_historico.sql
mariadb ubb_pagos < db/migraciones/2026-11-30_pago_cortesia.sql
docker exec servidor-aviso-yomyom php /var/www/html/pagos/scripts/aplicar_pagos_uisp.php              # simulación
docker exec servidor-aviso-yomyom php /var/www/html/pagos/scripts/aplicar_pagos_uisp.php --confirmar
```

En el cron, después de sincronizar:

```cron
*/15 * * * *  (docker exec servidor-aviso-yomyom php /var/www/html/pagos/scripts/sincronizar_pagos_uisp.php --confirmar && docker exec servidor-aviso-yomyom php /var/www/html/pagos/scripts/aplicar_pagos_uisp.php --confirmar) >> /var/log/ubb/pagos_uisp.log 2>&1
```

**Saldo a favor: automático desde el 09/12/2026.** El ingeniero confirmó que UISP abona solo el saldo a favor a la siguiente factura (las genera a las 3:00 a. m.; si el cliente paga antes, el pago completo es saldo a favor). Por eso el cron corre `aplicar_pagos_uisp.php` con `docker exec -e UBB_UISP_SALDO_FAVOR=1 …`: el sobrante se abona solo, pero nunca más de lo que UISP registró como saldo a favor; si UISP registró menos (diferencia de precio o cargo extra), el pago sigue yendo a revisión. Para volver a confirmarlo a mano, quitar `-e UBB_UISP_SALDO_FAVOR=1` de esa línea del cron (respaldo del cron anterior: `~/crontab_root_respaldo_2026-12-09.txt` de dns-root).

**Módulo Revisión UISP** (`pagos/revision_uisp.php`, en el menú): lista los pagos en revisión agrupados por motivo (sobrante por confirmar, diferencia con UISP, cliente sin mensualidades, método no reconocido, cliente no ligado, varios servicios, pago muy adelantado, posible duplicado). El personal registra una decisión por pago:

| Decisión | Disponible para | Qué hace `aplicar_pagos_uisp.php` en su siguiente corrida |
|---|---|---|
| Abonar como saldo a favor | Sobrante por confirmar, diferencia con UISP | Cubre lo que debe y el sobrante se abona a la siguiente mensualidad |
| Histórico (no aplica) | Todas | Marca el pago como `HISTORICO` |

La página no mueve dinero: solo guarda `decision_revision`. Si al reprocesarlo el pago vuelve a revisión por otro motivo, la decisión se borra y aparece otra vez para decidir. Requiere `db/migraciones/2026-12-02_revision_uisp.sql`.

**Deshacer:** `deshacer_pagos_uisp.php` revierte la aplicación completa en una sola transacción: borra los pagos `UISP-…` y sus aplicaciones, regresa a `PENDIENTE` las mensualidades que ya no quedan cubiertas y limpia `estado_aplicacion`. No toca pagos manuales ni bancarios, ni el historial traído de UISP. Guarda un respaldo JSON en `pagos/reportes/`. Simula por defecto; `--confirmar` para deshacer.

**Cuando llegue la API de BBVA:** el mismo dinero aparecería en UISP y en el banco. Antes de activar ambas fuentes hay que decidir cuál aplica los pagos, para no registrarlos dos veces.

### Mandar los pagos de UBB a UISP (`enviar_pagos_uisp.php`, apagado)

El camino contrario: los pagos registrados en UBB Pagos (oficina y conciliación bancaria) se crean también en el CRM de UISP, para que ahí se vea al cliente como pagado. **Quedó programado pero apagado** (08/12/2026): la llave de UISP que tiene el sistema es de solo lectura, y escribir en UISP es decisión de la empresa.

Qué hace cuando está encendido (cada corrida):

1. Busca los pagos `PAGADO` de UBB desde `UBB_UISP_ENVIO_DESDE` (efectivo, transferencia, depósito, tarjeta; no los `UISP-…`, ni cortesías ni `SALDO_UISP`) que todavía no se mandaron.
2. Los crea en UISP (`POST /payments`) con el cliente (`clientes.uisp_id`), el método (por nombre: Efectivo, Transferencia bancaria, Depósito, Tarjeta Débito/Crédito), la fecha y la nota **`UBB PAG-000123 · método · folio`**.
3. Guarda cada uno en `uisp_pagos_enviados`, para no mandarlo dos veces.
4. Si un pago enviado se cancela en UBB, lo borra en UISP (`DELETE /payments/{id}`).

`sincronizar_pagos_uisp.php` no trae de regreso esos pagos (los reconoce por su ID guardado o por la nota `UBB PAG-`), así no se cuentan dos veces.

Seguridad:

- Sin las tres condiciones de abajo, aun con `--confirmar`, solo muestra lo que mandaría.
- Si UISP no responde, el pago queda `ENVIANDO` y **no se reintenta solo** (podría haberse creado): hay que revisarlo en UISP y luego borrar esa fila de `uisp_pagos_enviados` o ponerle el `uisp_payment_id`.
- Si UISP lo rechaza queda `ERROR` con el mensaje y se reintenta hasta 5 veces.
- Clientes sin ID de UISP o métodos que UISP no tiene: `OMITIDO`, con el motivo.

**A qué factura de UISP va el pago (08/12/2026):** a la misma que se eligió en Pagos; UISP nunca la escoge (`applyToInvoicesAutomatically` siempre en `false`).

| La mensualidad pagada en Pagos viene de… | En UISP |
|---|---|
| Factura de UISP | Se aplica solo a esa factura (`invoiceIds`) |
| Factura de la plataforma administrativa | Se aplica **también** a la factura de UISP abierta del **mismo mes** y servicio ("aplicar a ambas", ingeniero 08/12/2026); si no hay, crédito |
| Sin factura, o pago sin mensualidad (saldo a favor) | Crédito del cliente |

Si los montos no coinciden (p. ej. $300 en la plataforma y $250 en UISP), UISP cubre su factura y el resto queda como crédito. El servicio se liga con `servicios.uisp_service_id` de la plataforma; sin ese dato, se usa la única factura abierta de ese mes del cliente.

Así el pago nunca cae en una factura de otro mes de UISP, como las que se perdonaron por estar sin servicio: `meses_sin_servicio.php` la cancela en Pagos, pero no en UISP. `UBB_UISP_ENVIO_APLICAR_FACTURAS` ya no se usa (antes dejaba que UISP aplicara el pago a su factura abierta más antigua).

**Prueba con un cliente (ingeniero, 08/12/2026):** `UBB_UISP_ENVIO_SOLO_CLIENTES=<id de cliente de UBB>` (varios separados por comas) manda solo los pagos de ese cliente; los demás no se tocan ni se marcan. Así se prueba "aplicar a las dos" (Pagos y facturas de UISP) con un cliente de prueba antes de abrirlo a todos.

Para encenderlo:

```bash
# 1. La migración (solo crea una tabla)
sudo mariadb ubb_pagos < db/migraciones/2026-12-17_uisp_pagos_enviados.sql

# 2. La llave de ESCRITURA que cree el ingeniero en UISP (Sistema → Seguridad → Llaves de aplicación)
sudo install -m 640 -o root -g root llave.txt /etc/ubb-uisp-escritura.token
sudo docker cp /etc/ubb-uisp-escritura.token servidor-aviso-yomyom:/etc/ubb-uisp-escritura.token
sudo docker exec servidor-aviso-yomyom chown root:www-data /etc/ubb-uisp-escritura.token
sudo docker exec servidor-aviso-yomyom chmod 640 /etc/ubb-uisp-escritura.token

# 3. Simular: muestra qué mandaría
sudo docker exec -e UBB_UISP_ENVIO_DESDE=2026-12-15 servidor-aviso-yomyom php /var/www/html/pagos/scripts/enviar_pagos_uisp.php

# 4. Mandar (primero con un solo día y revisar en UISP)
sudo docker exec -e UBB_UISP_ENVIO=1 -e UBB_UISP_ENVIO_DESDE=2026-12-15 servidor-aviso-yomyom php /var/www/html/pagos/scripts/enviar_pagos_uisp.php --confirmar

# 5. En el cron de root, junto a la sincronización de UISP (cada 15 minutos)
*/15 * * * *  docker exec -e UBB_UISP_ENVIO=1 -e UBB_UISP_ENVIO_DESDE=2026-12-15 servidor-aviso-yomyom php /var/www/html/pagos/scripts/enviar_pagos_uisp.php --confirmar >> /var/log/ubb/enviar_pagos_uisp.log 2>&1
```

`UBB_UISP_ENVIO_DESDE` es el día desde el que se mandan pagos: los anteriores ya están en UISP o se capturaron a mano, y mandarlos los duplicaría. La llave se pierde si el contenedor se vuelve a crear: hay que copiarla otra vez (paso 2).

### Red: cómo llega dns-server al CRM

Hay **dos redes distintas numeradas 192.168.102.0/24**: la de dns-server (`192.168.102.222`, router `192.168.102.1`) y la del CRM (`ubb-server6`, `192.168.102.253`). Por eso dns-server no puede usar `192.168.102.253`.

La solución está en el router **MKR-FSL02** (`10.0.1.6`), igual a la que usa el panel de Grezz (`Panel UBB -> UISP`, origen `192.168.102.223`). Se agregaron el 25/11/2026 dos reglas NAT para dns-server:

```
/ip firewall nat add action=dst-nat chain=dstnat comment="Pagos UBB -> UISP" dst-address=10.0.1.6 dst-port=18445 protocol=tcp src-address=192.168.102.222 to-addresses=192.168.102.253 to-ports=8445
/ip firewall nat add action=masquerade chain=srcnat comment="Pagos UBB -> UISP (regreso)" dst-address=192.168.102.253 dst-port=8445 protocol=tcp src-address=192.168.102.222
```

- dns-server se conecta a **`https://10.0.1.6:18445/crm/api/v1.0`** (dirección por defecto del script) y el router lo pasa al CRM.
- El masquerade hace que el CRM vea al router como origen, así contesta por el camino correcto.
- El certificado del CRM no corresponde a esa IP, por eso no se verifica.
- Solo funciona desde dns-server (`192.168.102.222`). No requiere cambios en ubb-server6.
- Quitarlas: `/ip firewall nat remove [find comment~"Pagos UBB"]` (no toca las de Grezz).

Si las reglas se borran o cambia la IP de dns-server, la sincronización falla con *"No se pudo conectar con UISP"* y el panel muestra el error; ningún pago se pierde, se cargan en la siguiente ejecución que funcione (últimos 7 días, o con `--desde`).

## Alcance actual de Grezz

Desde el 26/11/2026 la API de Grezz (RADIUS) expone servicios **DHCP y PPPoE**, con el campo `tipo`. Revisión del 27/11/2026: **926 servicios** (484 PPPoE, 287 DHCP y 155 que no pudo resolver, con `error = SIN_RELACION` y sin estado); por estado, 755 activos y 16 suspendidos. Antes (25/11) solo devolvía 344 servicios DHCP.

El tablero cuenta los dos tipos. Desde el 01/12/2026 la automatización corta y reactiva **DHCP y PPPoE** (`UBB_TIPOS_AUTOMATICOS` en `includes/automatizacion_servicios.php`), después de la prueba real con Grezz en su servicio de prueba PPPoE.

### Verificación de identidad del servicio

`diagnostico_ids_grezz.php` (solo lectura) confirmó el 25/11/2026 que el `id_servicio` de Grezz es el mismo que el de la plataforma: **309 de 311** servicios comparables tienen la misma IP/MAC en Grezz y en `integracion_winbox`. Aun así, antes de cada suspensión el sistema vuelve a comparar la IP/MAC; si no coinciden o no hay datos, el servicio no se corta y queda para revisión manual.

Hallazgo para UBB: la mayoría de los servicios tiene un perfil técnico de velocidad distinto al paquete contratado (por ejemplo, paquete de 25 Mbps con perfil `20M`). No afecta los pagos, pero conviene revisarlo.

Por eso la suspensión automática **solo actúa sobre servicios de un tipo habilitado (DHCP o PPPoE) que Grezz reporta como `ACTIVO`**. Los demás se listan como "no gestionables" para corte manual.

### Alerta "Pagaron y siguen cortados"

El tablero (`index.php`, sección `#cc-reactivar`, función `reactivacionesFallidasTablero()` en `includes/tablero_datos.php`) lista los servicios que deberían tener internet y siguen cortados. Debe quedar vacía cuando la reactivación automática funciona; si tiene casos, el proceso "Suspensiones y reactivaciones" pasa a *Requiere atención*.

- **Cortado sin adeudo:** Grezz lo reporta `SUSPENDIDO`, no tiene mensualidad fuera de gracia y tiene al menos un pago registrado (así no entran los que se cortan a propósito por falta de datos del cliente).
- **Reactivación rechazada / sin confirmar:** su última solicitud a Grezz es una `REACTIVAR` de los últimos 7 días que Grezz rechazó o no confirmó en una hora.

Cada caso sale solo de la lista cuando Grezz lo reporta `ACTIVO`, cuando vuelve a deber o cuando una nueva solicitud lo resuelve.

Tampoco aparecen los que Grezz reporta con `suspendido_por = PANEL`: se cortaron a propósito desde el panel de RADIUS (equipo por revisar) y los reactivan allá.

Límite conocido: los servicios con `SIN_RELACION` llegan sin estado, así que si se pagaron por UISP o a mano (sin solicitud de reactivación) no aparecen. Grezz no puede darles estado (30/11/2026): no se sabe cuál equipo es el del servicio y se podría cortar a otro cliente. Se resuelven solos cuando la plataforma deja un solo equipo por servicio.

### Respuestas de Grezz

Confirmadas el 30/11/2026 (`procesador_grezz.php`):

| `resultado` | HTTP | Estado en UBB Pagos |
|---|---|---|
| `APLICADO` (hizo el cambio) | 200 | `COMPLETADA` + aviso a Telegram |
| `SIN_CAMBIOS` (ya estaba así) | 200 | `COMPLETADA` en real, `SIMULADA` en simulación |
| `SIMULADO` | 200 | `SIMULADA` |
| `REPETIDO` (ese `solicitud_id` ya se usó) | 200 | Lo que diga `resultado_original` |
| `SIN_RELACION`, `NO_APLICADO` | 409 | `RECHAZADA` |
| `DATOS_INVALIDOS`, `NO_AUTORIZADO`, `SOLO_LECTURA`, `NO_EXISTE` | 400, 401, 403, 404 | `RECHAZADA` |
| `ROUTER_SIN_RESPUESTA`, `ERROR_INTERNO` | 502, 500 | `PENDIENTE`: `recuperar_pendientes.php` reintenta con el mismo `solicitud_id` |

- **Cortes del panel:** lo suspendido desde el panel de RADIUS no se reactiva por la API (`NO_APLICADO`). La consulta del servicio trae `suspendido_por` (`PANEL`, `PAGOS` o `UISP`); con `PANEL`, Pagos ni siquiera envía la reactivación.
- **PPPoE:** el corte tira la sesión activa; al reconectarse ve la página de adeudo. En DHCP pasa a la lista de deudores al momento. Al reactivar, vuelve a su plan.
- **MAC:** viene en `mac` (la de la última conexión; `null` si nunca se conectó). Las respuestas de suspender y reactivar también traen `usuario` y `mac`.
- **Grupo piloto:** `UBB_SERVICIOS_PILOTO` en `includes/automatizacion_servicios.php`. Con una lista, solo esos servicios se cortan o reactivan solos; `null` = todos.
- **Telegram:** solo se avisa cuando Grezz responde `APLICADO`. Con `SIN_CAMBIOS` el servicio ya estaba así y el aviso saldría repetido.

### Modo real y variables

`GREZZ_SIMULAR` (en `api/cliente_grezz.php`) es simulación **siempre**, salvo que el proceso se ejecute con `UBB_GREZZ_REAL=1`. Así se puede hacer la prueba real sin cambiar el modo del cron ni de la página.

| Variable | Uso | Por defecto |
|---|---|---|
| `UBB_GREZZ_REAL=1` | Corta y reactiva de verdad | simulación |
| `UBB_GREZZ_TOKEN_FILE` | Llave para suspender y reactivar | `/etc/ubb-grezz.token` |
| `UBB_GREZZ_URL` | Dirección de la API (solo para pruebas locales) | `http://192.168.100.223/api-radius/v1` |

### Prueba real con Grezz

Plan acordado con Grezz el 30/11/2026. La llave de prueba solo funciona para el servicio de prueba, y el script se niega a correr con la llave de producción, sin `UBB_GREZZ_REAL=1` en los pasos reales o con los servicios protegidos.

1. Guardar la llave de prueba (en dns-server, como dns-root):

   ```bash
   sudo install -m 600 /dev/null /etc/ubb-grezz-prueba.token && sudo nano /etc/ubb-grezz-prueba.token
   sudo docker cp /etc/ubb-grezz-prueba.token servidor-aviso-yomyom:/etc/ubb-grezz-prueba.token
   sudo docker exec servidor-aviso-yomyom sh -c 'chown root:www-data /etc/ubb-grezz-prueba.token && chmod 640 /etc/ubb-grezz-prueba.token'
   ```

2. Correr un paso a la vez, coordinado con Grezz (`N` = servicio de prueba). Avisar antes a Christian: los pasos 3 y 6 mandan un aviso real a Telegram.

   ```bash
   P="sudo docker exec -e UBB_GREZZ_TOKEN_FILE=/etc/ubb-grezz-prueba.token servidor-aviso-yomyom php /var/www/html/pagos/scripts/prueba_real_grezz.php --servicio=N"
   R="sudo docker exec -e UBB_GREZZ_TOKEN_FILE=/etc/ubb-grezz-prueba.token -e UBB_GREZZ_REAL=1 servidor-aviso-yomyom php /var/www/html/pagos/scripts/prueba_real_grezz.php --servicio=N"
   $P --paso=1                      # consultar: ACTIVO, tipo, IP y MAC
   $P --paso=2                      # suspender en simulación: SIMULADO
   $R --paso=3                      # suspender real: APLICADO + Telegram (imprime el solicitud_id)
   $R --paso=4 --solicitud=<id>     # mismo solicitud_id: REPETIDO
   $R --paso=5                      # suspender otra vez: SIN_CAMBIOS, sin Telegram
   $R --paso=6                      # reactivar real: APLICADO + Telegram
   $R --paso=7                      # después de que Grezz lo suspende desde su panel: NO_APLICADO
   $P --paso=8 --otro=<otro id>     # la llave de prueba con otro servicio: rechazada
   ```

   Cada paso termina con `PASO k: CORRECTO` o explica qué no salió como se esperaba. Si el script no encuentra el cliente del servicio en la plataforma, pide `--cliente=N`.

3. Al terminar, borrar la llave de prueba del servidor y del contenedor.

**Resultado:** los pasos 1 a 7 se hicieron con Grezz y salieron bien (corte y reactivación reales, con aviso a Telegram); por eso PPPoE quedó habilitado junto con DHCP (`UBB_TIPOS_AUTOMATICOS`, 01/12/2026). **Falta el paso 8**, antes de que Grezz entregue la llave de producción.

## Activar el modo real

### Qué hace cada proceso

| Proceso | Cuándo | Qué pide a Grezz |
|---|---|---|
| `scripts/suspender_vencidos.php` | A las 2:00, después de conciliar (el script no corta en sábado, domingo ni festivo) | `SUSPENDER` **automático**, sin aprobación, a los que pasaron los 10 días de gracia y todas las revisiones (máximo 20 por madrugada) |
| `scripts/conciliar_automatico.php` | Cada 30 min | `REACTIVAR` al conciliar un pago del banco que deja la mensualidad pagada |
| `scripts/reactivar_pagados.php` | Cada 5 min | `REACTIVAR` a los que cortó Pagos y pagaron por otro medio (ventanilla, UISP) |
| `api/recuperar_pendientes.php` | Cada 10 min | Reintenta las solicitudes sin respuesta, con el mismo `solicitud_id`, durante 24 horas; después quedan `PENDIENTE` para revisión |
| `scripts/meses_sin_servicio.php` | Cada 15 min | Nada: no cobra los meses sin servicio y suma la reconexión al mes actual |

Cada solicitud tiene su propio `solicitud_id` (UUID), queda guardada con la respuesta de Grezz en `solicitudes_estado_servicio` y no se envía otra al mismo servicio mientras haya una pendiente. Grezz responde `REPETIDO` si recibe un `solicitud_id` que ya usó.

### Antes de cortar: el adeudo se confirma con su factura

Los pagos de muchos clientes vienen de UISP; si uno no se capturó o no se aplicó bien, Pagos vería un adeudo que no existe. Por eso `suspender_vencidos.php` revisa cada mensualidad vencida contra su factura (`includes/cortes_aprobacion.php`):

| La mensualidad viene de | Se corta solo si |
|---|---|
| Factura de UISP (`uisp_invoice_id`) | **Manda UISP** (decidido el 01/12/2026): la factura está `PENDIENTE` o `PARCIAL` en `uisp_facturas` y se debe el saldo que dice UISP. La sincronización de facturas (`FACTURAS_UISP`) corrió bien en las últimas 24 horas y la factura es de los últimos 60 días |
| Factura de la plataforma de Jamileth (`id_factura`) | Siempre: sus pagos los maneja UBB |
| Mensualidad por plan, sin factura | Nunca: no hay con qué confirmarla |

Si UISP marca la factura **pagada o anulada, no se debe y no se corta**, aunque Pagos no tenga el pago ("Pagado en UISP" en la salida). La reactivación (`reactivar_pagados.php`) tampoco cuenta esas mensualidades como adeudo.

**Solo cuenta la mensualidad** (ingeniero y Jamileth, 01/12/2026): lo pagado se aplica primero a la mensualidad. Si la mensualidad está cubierta, no se corta aunque quede pendiente otro cargo (reconexión, cambio de domicilio, equipo dañado…). En UISP la mensualidad es la suma de los conceptos de servicio de la factura (menos el descuento); en la plataforma es `facturas.total` menos `facturas_cargos` (y menos la reconexión que haya sumado Pagos). **No hay saldo mínimo:** si falta aunque sea $1 de la mensualidad, se propone el corte.

**Mismo equipo en PPPoE:** solo cuenta el usuario PPPoE: el de Grezz debe ser el `integracion_winbox.pppoe_name` de la plataforma (`tipo_fuente = 'PPPOE'`, `estado_vinculacion = 'RELACIONADO'`). La IP y la MAC no se usan en PPPoE (Grezz, 02/12/2026: la columna de MAC de la plataforma viene revuelta en muchos PPPoE); sin usuario en alguno de los dos lados, no se corta. En DHCP sigue la IP/MAC.
**Equipo repetido en varios servicios:** si el mismo usuario PPPoE (o, en DHCP, la misma IP o MAC) está en más de un servicio de la plataforma, ninguno de esos servicios se corta solo, porque cortar uno cortaría también al otro (`equiposRepetidosPlataforma()` en `includes/automatizacion_servicios.php`). La suspensión lo cuenta como "Equipo repetido en otro servicio" y la página Revisión manual lo muestra en el caso `EQUIPO` con el motivo `EQUIPO_REPETIDO` y los servicios que comparten el equipo. Se arregla en la plataforma dejando cada equipo en su servicio. La MAC de los registros PPPoE no cuenta, porque viene revuelta.

**Por qué pasa** (`scripts/diagnostico_pagos_uisp_faltantes.php`, 01/12/2026): muchos clientes pagaron por adelantado antes de que existieran las mensualidades en UBB. Por ejemplo, el servicio 1052 pagó $300 el 12/10 (fila 79 del CSV, sin ID de UISP ni aplicar); UISP usó $273 de ese pago en la factura de noviembre. Pagos solo vio los $27 del pago nuevo.

### Saldo a favor de UISP en Pagos (`aplicar_saldo_uisp.php`)

Para que Adeudos, el tablero, Mensualidades, los avisos y la vista de Jamileth también cuadren con UISP, `scripts/aplicar_saldo_uisp.php` registra esa parte en Pagos como un pago **`SALDO_UISP`** (referencia `UISP-FACTURA-<id>`) aplicado a la mensualidad. **No es ingreso nuevo:** Pagos de hoy, el panel, el historial, el reporte semanal y la ficha del cliente lo excluyen, igual que `CORTESIA`. El ticket dice *Cubierto con saldo a favor*.

Solo lo registra si la factura está `PAGADA` en UISP (con la sincronización al día) y cada pago de UISP que la cubre ya está aplicado en Pagos, es `HISTORICO` o es anterior al CSV (`UBB_UISP_CSV_HASTA`, 2026-10-15) y no está en Pagos con ID. Si un pago está en **Revisión UISP** o es posterior al CSV y no se ha importado, no toca esa factura, para no contar dos veces el mismo dinero. Aplica como máximo lo que esos pagos cubrieron.

```bash
mariadb ubb_pagos_pruebas < db/migraciones/2026-12-13_pago_saldo_uisp.sql
mariadb ubb_pagos < db/migraciones/2026-12-13_pago_saldo_uisp.sql
sudo docker exec servidor-aviso-yomyom php /var/www/html/pagos/scripts/aplicar_saldo_uisp.php               # simulación
sudo docker exec servidor-aviso-yomyom php /var/www/html/pagos/scripts/aplicar_saldo_uisp.php --confirmar
sudo docker exec servidor-aviso-yomyom php /var/www/html/pagos/scripts/aplicar_saldo_uisp.php --deshacer   # simula deshacer; con --confirmar borra los SALDO_UISP
```

Cron: al final de la línea de cada 15 minutos, después de `aplicar_pagos_uisp.php`.

### Cortes automáticos en la madrugada

Decidido el 02/12/2026: **los cortes son automáticos, nadie los aprueba.** El ingeniero pidió cortar en la madrugada.

1. A las 2:00, `suspender_vencidos.php --confirmar --enviar` revisa cada servicio fuera de gracia (factura, equipo, piloto, abonos sin conciliar…) y manda `SUSPENDER` a Grezz de uno en uno a los que pasan.
2. Máximo `UBB_MAX_SUSPENSIONES` (20) por madrugada, empezando por el adeudo más antiguo; los demás esperan a la siguiente. `--forzar` quita el máximo.
3. En sábado, domingo o festivo el script no corta (`motivoDiaSinCortes()`).
4. La página **Cortes y reactivaciones** muestra en *Próximas suspensiones* los que vienen ("Se corta solo en la madrugada") y en *Operaciones* lo que ya se envió.

Cron (todos los días; el script decide si ese día se corta):

```cron
0 2 * * * (docker exec servidor-aviso-yomyom php /var/www/html/pagos/scripts/conciliar_automatico.php --confirmar && docker exec -e UBB_AUTOMATIZACION_DESDE=2026-12-01 servidor-aviso-yomyom php /var/www/html/pagos/scripts/suspender_vencidos.php --confirmar --enviar) >> /var/log/ubb/suspension.log 2>&1
```

**Opcional, con aprobación** (`UBB_CORTES_CON_APROBACION=1` en el proceso y en el contenedor de la página): durante el día `--confirmar` deja cada corte por aprobar en `cortes_por_aprobar` (`db/migraciones/2026-12-12_cortes_por_aprobar.sql`) para la próxima madrugada; una persona lo aprueba o lo descarta en *Cortes y reactivaciones*, y a las 2:00 solo se envían los aprobados.

### Freno del grupo piloto

En modo real, `UBB_SERVICIOS_PILOTO = null` **no** significa todos: ningún servicio se corta ni se reactiva solo hasta que la lista tenga servicios. En simulación, `null` sigue siendo todos.

**Abrir a todos (08/12/2026):** el interruptor es el archivo `config_local/grezz_todos` en la carpeta del proyecto (no se sube a git). Si existe, la suspensión, la reactivación, la conciliación y la página tratan a **todos** los servicios como del piloto; cada uno sigue pasando todas las revisiones (factura, equipo, tipo, protegidos, días sin cortes, máximo por madrugada). Lo leen la página y los procesos, y no se pierde si se vuelve a crear el contenedor. `UBB_GREZZ_TODOS=1` en un proceso hace lo mismo solo para ese proceso.

```bash
mkdir -p ~/UBB-COMUNICACIONES-ABRIL/config_local && touch ~/UBB-COMUNICACIONES-ABRIL/config_local/grezz_todos   # abrir a todos
rm ~/UBB-COMUNICACIONES-ABRIL/config_local/grezz_todos                                                          # regresar al piloto
```

`verificar_grezz.php` muestra si está abierto.

### Página Cortes y reactivaciones

`pagos/cortes_reactivaciones.php` (menú lateral):

- **Cortes por aprobar hoy:** aprobar, descartar (con nota) o regresar a por aprobar. Es lo único que se puede cambiar en la página; lo demás es solo lectura.
- Cuántos se suspendieron y reactivaron automáticamente en 30 días (confirmados por Grezz), las pendientes y las rechazadas.
- **Próximas suspensiones:** servicios cuya gracia terminó en el último mes o termina en los próximos 7 días, con lo que pasará (corte automático, corte manual, protegido, fuera del piloto).
- **Operaciones:** cada solicitud con fecha, cliente, acción, origen (automática o el usuario que la pidió), motivo, estado y respuesta de Grezz.

### Revisión manual (acuerdo con Grezz, 02/12/2026)

Lo automático es solo para los servicios donde la API de Grezz responde bien y el equipo coincide con la plataforma. Se empieza con los 10 del piloto y luego se van agregando los bien relacionados. Un `SIN_RELACION` no se reintenta: queda en la lista de revisión manual, en `pagos/revision_grezz.php` (enlace desde Cortes y reactivaciones). Esa lista separa tres casos:

| Caso | Cuándo | Qué hacer | Quién |
|---|---|---|---|
| `DEBE` | Grezz no lo tiene (`NO_EN_GREZZ` o `SIN_RELACION`) y debe | Nada: casi siempre ya no tiene internet | Nadie |
| `PAGO` | Grezz no lo tiene y está al corriente | Avisar a Grezz para que lo dé de alta o lo reactive desde su panel | Grezz |
| `EQUIPO` | La plataforma no tiene usuario PPPoE, IP ni MAC; Grezz lo tiene pero el equipo no coincide (o no existe en la plataforma); o el mismo equipo está en otro servicio (`EQUIPO_REPETIDO`) | El ingeniero revisa el equipo y Jamileth lo asigna | Ingeniero y Jamileth |

- Los servicios dados de baja (`BAJA`) que Grezz no tiene no aparecen.
- Conforme Jamileth y el ingeniero completan los datos, el servicio pasa a `COINCIDE` y sale de la lista solo.
- Cada caso se puede descargar en CSV desde la página, solo entrando con usuario de la plataforma, porque lleva teléfonos.
- La clasificación está en `includes/relacion_grezz.php` y la usa también `scripts/reporte_mac_grezz.php`, que ahora imprime el conteo por caso y acepta `--caso=DEBE,PAGO,EQUIPO`:

```bash
sudo docker exec servidor-aviso-yomyom php /var/www/html/pagos/scripts/reporte_mac_grezz.php
sudo docker exec servidor-aviso-yomyom php /var/www/html/pagos/scripts/reporte_mac_grezz.php --csv --caso=PAGO > pago.csv
```

### Verificar la conexión con Grezz

`scripts/verificar_grezz.php` (solo lectura): modo, grupo piloto, tipos, llaves (sin mostrarlas), `GET /salud`, `GET /servicios` por estado y tipo, y con `--servicio=N` el detalle de un servicio.

```bash
sudo docker exec servidor-aviso-yomyom php /var/www/html/pagos/scripts/verificar_grezz.php --servicio=N
```

### Acordado con Grezz (01/12/2026)

- **Llave:** `/etc/ubb-grezz.token` es la de prueba y solo sirve para el servicio de prueba (en `/salud` da 401). Grezz hace la de producción **después del paso 8** de la prueba y la entrega en persona. Cuando se borre la llave de prueba de dns-server, él la borra de su lado.
- **Grupo piloto:** Grezz manda 5 a 10 servicios ya revisados.
- **Horario de cortes:** en la madrugada, 2:00 (lo pidió el ingeniero; antes eran las 10:00), **solo de lunes a viernes y sin festivos** (`motivoDiaSinCortes()` en `includes/automatizacion_servicios.php`; días extra en `UBB_DIAS_SIN_CORTE`). Las reactivaciones van cada 5 minutos a cualquier hora.
- **De una en una:** un solo bloqueo (`ubb_grezz_envio`) para todas las solicitudes, así nunca van dos a la vez; con `ROUTER_SIN_RESPUESTA` se reintenta con el mismo `solicitud_id`. Máximo 20 cortes al día.
- **Corte por error:** primero se manda "reactivar" desde Pagos; si no se puede, se le avisa a Grezz y lo reactiva desde su panel. Avisarle también si un corte responde algo distinto de `APLICADO` o `SIN_CAMBIOS` (salen como rechazadas en Cortes y reactivaciones).
- **Primer corte real:** avisarle el día y la hora.

### Pasos

1. ✅ `git pull` en dns-server y `verificar_grezz.php`.
2. ⚠️ **Paso 8 no se hizo** (01/12/2026): la llave de prueba se borró antes. Grezz debe desactivarla de su lado, así ya no sirve para nada. Paso 8 original con Grezz (la llave de prueba con otro servicio debe ser rechazada), en simulación:
   `sudo docker exec -e UBB_GREZZ_TOKEN_FILE=/etc/ubb-grezz-prueba.token servidor-aviso-yomyom php /var/www/html/pagos/scripts/prueba_real_grezz.php --servicio=<prueba> --paso=8 --otro=<otro servicio>`
3. ✅ Grezz entrega la llave de producción: se guarda en `/etc/ubb-grezz.token` (host y contenedor) y `verificar_grezz.php` debe dar HTTP 200 en `/salud` con esa llave. Hecho el 01/12/2026: responde `"token": "produccion"`.
4. ✅ Con la lista de Grezz se llena `UBB_SERVICIOS_PILOTO` (DHCP 15, 37, 47, 99, 137 y PPPoE 6, 7, 9, 10, 11; los PPPoE todavía no pasan la revisión de IP/MAC) y se hace `git pull`. Aplicar `db/migraciones/2026-12-12_cortes_por_aprobar.sql` (primero en pruebas).
5. Simulación de cada proceso con `-e UBB_GREZZ_REAL=1` pero **sin** `--confirmar` (no envía nada) para ver qué haría con el piloto.
6. Revisar que no haya solicitudes `PENDIENTE` de la simulación (página Cortes y reactivaciones): al pasar a real se reintentarían de verdad.
7. Respaldar el crontab y agregar `-e UBB_GREZZ_REAL=1` el mismo día a: suspensión (`0 2 * * *`, ver *Cortes automáticos en la madrugada*), conciliación, reactivación y `recuperar_pendientes.php`. Agregar `meses_sin_servicio.php` a la línea de cada 15 minutos si no está.
8. Avisar a Grezz (día y hora del primer corte), a Christian (avisos reales a Telegram) y al personal.
9. El primer día, revisar la página y los logs; ampliar el piloto poco a poco.
10. ✅ Borrar `/etc/ubb-grezz-prueba.token` del servidor y del contenedor, y avisarle a Grezz.

## Pendiente

- **Grezz en modo real** (ver *Activar el modo real*): falta el paso 8 de la prueba, la llave de producción, la lista del grupo piloto y el cambio del cron.
  Mientras tanto, todo pago que se cobre por fuera debe quedar también en UBB Pagos, para que no se vuelva a cortar.
- **API de BBVA:** cuando esté disponible, sus movimientos se guardan en `movimientos_bancarios` con `fuente_datos = 'API'` y siguen exactamente el mismo proceso.

## Clientes que se facturan en la plataforma (Jamileth)

Acordado con Jamileth el 26/11/2026:

| Servicio | Quién factura | Dónde paga | Lo que debe |
|---|---|---|---|
| `servicios.factura_en_plataforma = 0` (los actuales) | UISP | UISP | Factura de UISP |
| `servicios.factura_en_plataforma = 1` (los nuevos) | Plataforma de Jamileth | **UBB Pagos** | `facturas.saldo` de la plataforma |

- Si un servicio pasa a facturarse en la plataforma, cambia el campo y su primera factura empieza en el periodo siguiente (no se repite el mes). Guiarse por el campo, no por una fecha.
- **Los pagos los maneja solo UBB** (registro, conciliación bancaria, pagos de UISP, cancelaciones). La plataforma de Jamileth **solo muestra** si su factura está pagada: no aplica, no registra ni calcula pagos.
- **Lo que lee la plataforma: vista `ubb_pagos.vw_estado_facturas`** (`db/migraciones/2026-12-11_vista_estado_facturas.sql`), una fila por factura con `pagado`, `saldo`, `estado_cobro` (`PAGADA` / `PARCIAL` / `PENDIENTE` / `CANCELADA`), `fecha_ultimo_pago` y `folios_pago`. Ya cuenta los pagos de UBB, de la conciliación bancaria y de UISP, y deja de contar uno si se cancela. Usuario de la plataforma: `jami_lectura@192.168.100.221` (`GRANT SELECT` sobre la vista). **Pendiente con Jamileth:** mostrar el estado desde esta vista en lugar de buscar los pagos por `pagos.id_factura`.
- `vw_pagos_por_factura` (`2026-12-10_…`) tiene el detalle por pago (cuánto cubrió cada pago de cada factura); es solo informativa.
- Antes la plataforma buscaba los pagos por **`pagos.id_factura`**. Registrar pago lo sigue llenando, pero ya no alcanza: un pago de UISP no lo trae y un pago puede cubrir solo parte de una factura.
- Prepago: el periodo de la factura es el mes que se va a usar; `fecha_limite_pago` = inicio + 10 días de gracia.
- **Desde el 01/12/2026 lo que se cobra en UBB sale siempre de las facturas de Jamileth:** se toman todas sus facturas, esté o no marcado el servicio con `factura_en_plataforma`. Si un mes tiene factura de la plataforma, esa es la que se cobra; la de UISP de ese mes sobra y hay que cancelarla en UISP. Los meses que la plataforma no ha facturado se siguen cobrando con la factura de UISP. (Caso que lo originó: el servicio 1339 tenía en noviembre la factura UISP 024691 por $250 y FAC-000006 por $300; como no estaba marcado, la de la plataforma se ignoraba y el pago se registró contra la de UISP.)

`scripts/sincronizar_facturas_plataforma.php` (solo lectura en `ubb_plataforma`):

1. Crea una mensualidad por cada factura de la plataforma (de cualquier servicio que no sea *sin cobro*) (`obligaciones_pago.id_factura`): monto = total (incluye reconexión y otros cargos), periodo = mes de `periodo_inicio`, vencimiento = `periodo_inicio`, referencia = `UBBC<cliente>S<servicio>M<AAAAMMDD>` como las mensualidades por plan, para que la conciliación bancaria la reconozca (el folio queda en observaciones; las creadas antes del 2026-11-30 conservan el folio `FAC-…`). Si la factura cambia de total, actualiza el monto; si se cancela, la mensualidad pasa a `CANCELADA` (si no tiene pagos).
2. Liga los pagos `PAGADO` con `id_factura` a su mensualidad.
3. Si el pago de una factura se cancela, su mensualidad vuelve a `PENDIENTE`.
4. Avisa (solo reporta, en "Para revisión" y en el contador *Cobro en las dos fuentes*) cuando un servicio tiene en el mismo mes factura de la plataforma y factura de UISP vigente (`uisp_facturas` por `uisp_service_id`): se cobra la de la plataforma; hay que cancelar la de UISP.

Para que no se mezclen:

- `mensualidades_desde_uisp.php` no crea ni ajusta la mensualidad de un mes que ya es de una factura de la plataforma (contador *Mes ya cobrado por la plataforma*).
- `aplicar_pagos_uisp.php` aplica los pagos de UISP también a las mensualidades de factura de la plataforma (de la más antigua a la más nueva, como cualquier mensualidad). Si el pago cubrió en UISP la factura de un mes que ya cobra la plataforma, va a la mensualidad de ese mes. La plataforma lo ve como pagado en `vw_estado_facturas`. Si el mismo pago ya se registró en UBB (mismo monto en ±3 días), va a Revisión UISP para no contarlo dos veces.

Si ya había una mensualidad por plan o de UISP del mismo servicio y mes, **la convierte en la de la factura**: monto = total de la factura, `id_factura`, conserva su referencia, la suelta de su factura de UISP si venía de una (`uisp_invoice_id = NULL`, para que `mensualidades_desde_uisp.php` no la regrese al total de UISP), y los pagos ya aplicados a ella reciben el `id_factura` para que la plataforma los aplique (lo que falte queda como saldo). Solo la reporta para revisión si hay más de una mensualidad ese mes, si ya es de otra factura, si está cancelada o si lo pagado supera el total de la factura. `simular_obligaciones.php` ya no genera mensualidades por plan para estos servicios, y **Registrar pago** llena `id_factura` al elegir la mensualidad. En cualquier mensualidad (de factura o por plan), si no se capturó referencia (en efectivo el campo no se muestra), el pago y el ticket llevan la referencia de la mensualidad.

```bash
mariadb ubb_pagos < db/migraciones/2026-12-03_facturas_plataforma.sql
docker exec servidor-aviso-yomyom php /var/www/html/pagos/scripts/sincronizar_facturas_plataforma.php              # simulación
docker exec servidor-aviso-yomyom php /var/www/html/pagos/scripts/sincronizar_facturas_plataforma.php --confirmar
```

En el cron, junto con los pagos de UISP (cada 15 minutos):

```cron
*/15 * * * * (docker exec servidor-aviso-yomyom php /var/www/html/pagos/scripts/sincronizar_facturas_plataforma.php --confirmar; docker exec servidor-aviso-yomyom php /var/www/html/pagos/scripts/sincronizar_pagos_uisp.php --confirmar && docker exec servidor-aviso-yomyom php /var/www/html/pagos/scripts/aplicar_pagos_uisp.php --confirmar) >> /var/log/ubb/pagos_uisp.log 2>&1
```

**Meses sin servicio:** ver la sección *No cobrar los meses en que el servicio estuvo cortado*.

## Mensualidades desde las facturas de UISP

Igual que con la plataforma de Jamileth, para los servicios que se facturan en UISP la mensualidad sale de **su factura de UISP**, no del precio del plan (la factura puede incluir reconexión u otros cargos).

1. `sincronizar_facturas_uisp.php` copia las facturas del CRM en `uisp_facturas` (solo lectura).
2. `mensualidades_desde_uisp.php` mantiene una mensualidad por factura (`obligaciones_pago.uisp_invoice_id`), para facturas cuyo periodo empieza desde `UBB_MENSUALIDADES_UISP_DESDE` (2026-11-01):
   - Si ya existe la mensualidad de ese servicio y mes (por plan), la **liga** y **ajusta su monto** al total de la factura (no cambia su referencia).
   - Si no existe, la crea con referencia `UBBC<cliente>S<servicio>M<AAAAMMDD>` y vencimiento en el inicio del periodo.
   - Factura anulada → mensualidad cancelada (si no tiene pagos). Total que cambia → se ajusta.
   - En UISP 1,080 de 1,081 clientes tienen un solo servicio: el servicio UBB se identifica por el cliente (`clientes.uisp_id`).
3. `aplicar_pagos_uisp.php` aplica cada pago **a la mensualidad de la factura que cubrió** (dato de UISP). Si cubrió solo facturas de antes de 2026-11-01, el pago es `HISTORICO`. Si no se puede ligar por factura, usa la regla anterior por fechas.

```bash
mariadb ubb_pagos < db/migraciones/2026-12-01_facturas_uisp.sql
mariadb ubb_pagos < db/migraciones/2026-12-04_mensualidades_uisp.sql
docker exec servidor-aviso-yomyom php /var/www/html/pagos/scripts/sincronizar_facturas_uisp.php --desde=2026-10-01 --confirmar
docker exec servidor-aviso-yomyom php /var/www/html/pagos/scripts/mensualidades_desde_uisp.php              # simulación
docker exec servidor-aviso-yomyom php /var/www/html/pagos/scripts/mensualidades_desde_uisp.php --confirmar
```

Cron (cada 15 minutos, en este orden):

```cron
*/15 * * * * (docker exec servidor-aviso-yomyom php /var/www/html/pagos/scripts/sincronizar_facturas_plataforma.php --confirmar; docker exec servidor-aviso-yomyom php /var/www/html/pagos/scripts/sincronizar_pagos_uisp.php --confirmar; docker exec servidor-aviso-yomyom php /var/www/html/pagos/scripts/sincronizar_facturas_uisp.php --confirmar && docker exec servidor-aviso-yomyom php /var/www/html/pagos/scripts/mensualidades_desde_uisp.php --confirmar; docker exec servidor-aviso-yomyom php /var/www/html/pagos/scripts/aplicar_pagos_uisp.php --confirmar) >> /var/log/ubb/pagos_uisp.log 2>&1
```

## No cobrar los meses en que el servicio estuvo cortado

Regla del ingeniero (confirmada el 26/11/2026): **al reactivar se cobra el mes actual + $39 de reconexión**. El mes que provocó el corte y los meses sin servicio no se cobran.

`pagos/scripts/meses_sin_servicio.php`:

1. **Cortes** (`servicios_cortes`), de dos fuentes; si se enciman, cuentan como uno:
   - **UISP**: servicios suspendidos en el CRM (solo lectura, `GET /clients/services`). Si UISP no trae la fecha del corte (`suspensionPeriods`), se toma el día en que se detectó (`inicio_estimado = 1`). Cuando deja de estar suspendido, el corte se cierra ese día.
   - **GREZZ**: suspensiones y reactivaciones `COMPLETADA` que pidió UBB Pagos.
2. **Regla**, con *mes actual* = el mes de hoy (si sigue cortado) o el mes en que se reactivó:

| Caso | Resultado |
|---|---|
| Mensualidad sin pagos de un mes anterior al mes actual | `CANCELADA` con `no_cobro_motivo` = `MES_DEL_CORTE` (vencía antes del corte) o `SERVICIO_CORTADO` |
| Mensualidad anterior con pago parcial | No se toca; a revisión |
| Mensualidad del mes actual con **factura de la plataforma** de Jamileth | **La reconexión la cobra su factura** (`facturas_cargos` tipo `RECONEXION`, acordado el 01/12/2026): Pagos no la suma y quita la que había sumado (si esa mensualidad no tiene pagos). Si la factura no la trae, queda en revisión |
| Mensualidad del mes actual por plan (sin factura), cliente que paga en UBB Pagos | Se le suma la reconexión (`cargo_reconexion`, $39). Si el corte sigue y cambia el mes, la reconexión pasa al mes nuevo |
| Cliente que paga en UISP, mensualidad por plan (sin factura de UISP) que vence durante el corte | `CANCELADA` (`SERVICIO_CORTADO`), aunque sea del mes actual: UISP no factura servicios suspendidos. Si UISP la factura después (el cliente regresó), `mensualidades_desde_uisp.php` la reabre y la liga a su factura |
| Mensualidad del mes actual, cliente que paga en UISP | UBB no suma nada (el pago de UISP no cubriría los $39 y el servicio quedaría con adeudo vencido). **Al reactivarse**, si su factura de UISP no trae reconexión, se lista para que el personal la agregue; mientras sigue cortado no se avisa |
| Mensualidad cancelada ligada a una factura | Se lista: el personal anula la factura en UISP y Jamileth la cancela en la plataforma. UBB no escribe en ninguna |

`mensualidades_desde_uisp.php` y `sincronizar_facturas_plataforma.php` no reabren las mensualidades canceladas por corte (salvo la de plan que UISP sí llegue a facturar), y la plataforma conserva `cargo_reconexion` sobre el total de la factura. Desde el 01/12/2026 la reconexión de las facturas de la plataforma la pone Jamileth, no Pagos.

**Deshacer** un corte mal detectado: `php meses_sin_servicio.php --deshacer=<id_corte> --confirmar` regresa sus mensualidades a `PENDIENTE`, quita la reconexión y lo marca `anulado` para no volver a aplicarlo.

```bash
mariadb ubb_pagos_pruebas < db/migraciones/2026-12-05_meses_sin_servicio.sql
mariadb ubb_pagos < db/migraciones/2026-12-05_meses_sin_servicio.sql
docker exec servidor-aviso-yomyom php /var/www/html/pagos/scripts/meses_sin_servicio.php              # simulación
docker exec servidor-aviso-yomyom php /var/www/html/pagos/scripts/meses_sin_servicio.php --confirmar
```

Antes de confirmar, revisar en la simulación: cuántos servicios suspendidos reporta UISP (debe parecerse a los 231 del 26/11; si sale el total de servicios, UISP ignoró el filtro, pero el script igual revisa el estado de cada uno) y si las fechas de corte salen como "fecha de detección" (UISP no envió `suspensionPeriods`).

Cron: después de las mensualidades y antes de aplicar los pagos de UISP (dentro de la línea de cada 15 minutos):

```cron
... && docker exec servidor-aviso-yomyom php /var/www/html/pagos/scripts/mensualidades_desde_uisp.php --confirmar; docker exec servidor-aviso-yomyom php /var/www/html/pagos/scripts/meses_sin_servicio.php --confirmar; docker exec servidor-aviso-yomyom php /var/www/html/pagos/scripts/aplicar_pagos_uisp.php --confirmar) >> /var/log/ubb/pagos_uisp.log 2>&1
```

Variables opcionales: `UBB_CARGO_RECONEXION` (39) y `UBB_CORTES_DIAS` (62, días que se siguen revisando los cortes ya cerrados).

## Respuestas de Grezz (26/11/2026)

- Modo real: `resultado = "APLICADO"` (ya quedó hecho) o `"SIN_CAMBIOS"` (ya estaba así): las dos son `COMPLETADA`. El POST ejecuta antes de responder. `procesador_grezz.php` ya lo interpreta; el modo sigue en simulación (`GREZZ_SIMULAR` en `api/cliente_grezz.php`).
- PPPoE: la consulta (GET) ya está publicada (confirmado el 27/11: 484 servicios PPPoE); suspender/reactivar PPPoE se habilita después de probarlo.
- Fechas de corte: su API solo guarda cortes desde el 24/11 hechos por su panel o API. **La fuente más completa del historial de suspensiones es UISP** (estado de cada servicio en el CRM: 745 activos, 231 suspendidos, 105 terminados el 26/11). Usarla para la regla de "no cobrar meses sin servicio".

## Zona horaria

El servidor y MariaDB usan la hora de México, pero el contenedor `servidor-aviso-yomyom` venía en UTC: PHP iba 6 horas adelantado y de 6 pm a medianoche creía que ya era el día siguiente.

`docker/php/zona-horaria.ini` fija `date.timezone = America/Mexico_City` para todo PHP (páginas y cron). Como el repositorio ya está montado en el contenedor, se enlaza sin recrearlo:

```bash
sudo docker exec servidor-aviso-yomyom ln -sf /var/www/html/docker/php/zona-horaria.ini /usr/local/etc/php/conf.d/zz-zona-horaria.ini
sudo docker exec servidor-aviso-yomyom apachectl -k graceful
```

Si algún día se recrea el contenedor, `docker-compose.yml` ya monta ese archivo y pone `TZ=America/Mexico_City`.

## Caché del navegador

Desde la otra oficina (enlace de ~10 Mbps reales al servidor, medido el 09/12/2026) cada página tardaba porque el navegador volvía a pedir estilos, scripts e imágenes en cada clic: Apache no decía cuánto tiempo guardarlos. OPcache ya estaba activo.

`docker/apache/cache.conf` (módulo `expires`) guarda estilos y scripts 1 día e imágenes 7 días. Los estilos y scripts de Pagos llevan `?v=<fecha del archivo>`, así que un cambio se ve en seguida. Las páginas PHP no se guardan. Para activarlo sin recrear el contenedor:

```bash
sudo docker exec servidor-aviso-yomyom sh -c 'a2enmod expires && ln -sf /var/www/html/docker/apache/cache.conf /etc/apache2/conf-enabled/zz-ubb-cache.conf && apache2ctl configtest && apache2ctl -k graceful'
```

Para quitarlo: `sudo docker exec servidor-aviso-yomyom sh -c 'rm /etc/apache2/conf-enabled/zz-ubb-cache.conf && apache2ctl -k graceful'`. Si se recrea el contenedor, `docker-compose.yml` ya monta el archivo, pero hay que volver a correr `a2enmod expires` (sin el módulo, Apache ignora el archivo).

## Paquetes más chicos hacia las otras oficinas

El 09/12/2026, desde la oficina 192.168.3.x, las páginas se quedaban cargando: un logo de 6 KB tardaba 0.04 s unas veces y se atoraba 20 s otras. Causa: entre 192.168.3.1 y 10.2.0.1 hay un túnel que solo deja pasar paquetes de ~1476 bytes (ping con `-f -l 1448` pasa, con `-l 1454` no) y el servidor manda de 1500. En los routers no se puede cambiar.

`servidor/ajustar_mss.sh` pone una regla de iptables (tabla mangle, cadena FORWARD) que baja a 1360 el MSS de las conexiones que llegan de fuera de 192.168.102.0/24, así el servidor manda paquetes que sí caben. La red del servidor no se toca.

```bash
sudo bash ~/UBB-COMUNICACIONES-ABRIL/servidor/ajustar_mss.sh          # poner
sudo bash ~/UBB-COMUNICACIONES-ABRIL/servidor/ajustar_mss.sh --ver    # revisar (la columna pkts sube con cada conexión)
sudo bash ~/UBB-COMUNICACIONES-ABRIL/servidor/ajustar_mss.sh --quitar # quitar
```

La regla se pierde al reiniciar; en el crontab de root va la línea:

```
@reboot sleep 60 && bash /home/dns-root/UBB-COMUNICACIONES-ABRIL/servidor/ajustar_mss.sh >> /var/log/ubb/ajustar_mss.log 2>&1
```

## Servicios sin cobro (clientes especiales)

La plataforma marca los servicios que tienen internet pero no pagan (empleados, familiares, cortesías; en UISP están en "SERVICIOS-ESPECIALES") con `ubb_plataforma.servicios.sin_cobro = 1` y `motivo_sin_cobro`. El 30/11/2026 eran 4 servicios activos.

- `scripts/servicios_sin_cobro.php` cancela sus mensualidades pendientes sin pagos (`estado = CANCELADA`, `no_cobro_motivo = SIN_COBRO`): no salen en adeudos, no reciben avisos y no se suspenden. Las que tienen un pago parcial se listan para revisión.
- `simular_obligaciones.php`, `mensualidades_desde_uisp.php` y `sincronizar_facturas_plataforma.php` ya no les generan mensualidades.
- La ficha del cliente muestra la etiqueta **SIN COBRO** con su motivo.

`mensualidades_desde_uisp.php` además liga cada factura de UISP con su servicio UBB por `servicios.uisp_service_id` (exacto, sirve para clientes con varios servicios); si falta ese dato, por el cliente.

```bash
mariadb ubb_pagos < db/migraciones/2026-12-09_servicios_sin_cobro.sql
docker exec servidor-aviso-yomyom php /var/www/html/pagos/scripts/servicios_sin_cobro.php              # simulación
docker exec servidor-aviso-yomyom php /var/www/html/pagos/scripts/servicios_sin_cobro.php --confirmar
```

En el cron va después de las mensualidades de UISP y antes de aplicar los pagos.

### Cancelar pagos (`includes/cancelar_pago.php`, `cancelar_pago.php`)

Botón **Cancelar** en Historial, en el historial de pagos del expediente del cliente y en Pagos de hoy. Pide el motivo (obligatorio) en una ventana de confirmación. En los pagos que vienen de UISP (referencia `UISP-…` o método `SALDO_UISP`) el botón sale desactivado y, al pasar el mouse, dice que se cancelan en UISP.

- Cualquier usuario que no sea de solo consulta; el formulario lleva una ficha de la sesión. Por ahora no exige entrar desde la plataforma (`UBB_CANCELAR_SIN_SESION = true` en `includes/cancelar_pago.php`): sin sesión queda registrado como "Sin sesión". Para volver a exigirla, cambiarlo a `false`.
- Solo pagos `PAGADO` o `PENDIENTE`. Los que vienen de UISP (referencia `UISP-…` o método `SALDO_UISP`) no se cancelan aquí: el proceso automático los volvería a registrar; se cancelan en UISP.
- En una sola transacción: el pago pasa a `CANCELADO` (sus filas de `pagos_obligaciones` se conservan; todo el sistema cuenta solo pagos `PAGADO`), las mensualidades que dejaba `PAGADA` vuelven a `PENDIENTE` si sin él ya no quedan cubiertas, y se guarda en `pagos_cancelaciones` quién, cuándo, por qué y qué mensualidades se reabrieron.
- Historial, el expediente y el comprobante muestran la fecha, quién canceló y el motivo.
- No toca la conciliación bancaria ni el servicio: si el pago venía de un movimiento del banco, el movimiento sigue conciliado con ese pago (revisarlo a mano), y si reactivó el servicio, el corte lo vuelve a evaluar la suspensión automática con las reglas de siempre.

```bash
mariadb ubb_pagos_pruebas < db/migraciones/2026-12-14_pagos_cancelaciones.sql
mariadb ubb_pagos < db/migraciones/2026-12-14_pagos_cancelaciones.sql
```

Mientras no se aplique la migración, el botón no aparece.

### Qué revisa el sistema antes de avisar (2026-12-07)

- **Recordatorios confirmados con UISP:** igual que los cortes, si la mensualidad viene de una factura de UISP y UISP la marca PAGADA o ANULADA, no se avisa; si está PENDIENTE o PARCIAL se avisa por el saldo menor. Si la factura no está sincronizada, no se avisa (no se puede confirmar el adeudo). La página Notificaciones aplica la misma regla.
- **Se revisa otra vez al enviar:** un recordatorio que se pagó entre que se encoló y se envía queda DESCARTADA con su motivo.
- **Avisos viejos:** lo que lleva más de 48 horas en la cola queda DESCARTADA (llegaría tarde). Requiere la migración `db/migraciones/2026-12-16_notificaciones_descartadas.sql`.
- **Pago recibido:** se encola también al registrar un pago en la oficina (`registrar.php`) y al aplicar un pago de UISP (`aplicar_pagos_uisp.php`), solo si es dinero (no cortesía ni saldo de UISP), está PAGADO y es de los últimos 2 días.
- **Página Notificaciones:** muestra por mensualidad el estado de su aviso automático (en espera, enviado, error, sin teléfono, descartado) y los avisos de los últimos 7 días.

Para activar el envío cuando haya proveedor, en el crontab de root de dns-server (el script corre dentro del contenedor):

```cron
0 9 * * * docker exec servidor-aviso-yomyom php /var/www/html/pagos/scripts/generar_recordatorios.php --confirmar >> /var/log/ubb/notificaciones.log 2>&1
5 9 * * * docker exec servidor-aviso-yomyom php /var/www/html/pagos/scripts/enviar_notificaciones.php --enviar >> /var/log/ubb/notificaciones.log 2>&1
```

## Lista de RADIUS siempre lista (velocidad de las páginas)

El tablero, Activos, Suspendidos y Adeudos usan la lista de servicios de Grezz guardada por 5 minutos. Para que ninguna página tenga que esperar a Grezz cuando esa copia vence, el cron la renueva cada 4 minutos. Corre como `www-data` porque la copia es la misma que usa la web:

```cron
*/4 * * * * docker exec -u www-data servidor-aviso-yomyom php /var/www/html/pagos/scripts/refrescar_cache_grezz.php >> /var/log/ubb/cache_grezz.log 2>&1
```

Si Grezz falla, las páginas muestran "RADIUS no respondió" durante 1 minuto sin volver a esperarlo en cada carga.
