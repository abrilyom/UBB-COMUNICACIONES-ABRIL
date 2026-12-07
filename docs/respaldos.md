# Respaldos de UBB Pagos

## Qué se respalda

Todos los días, `servidor/respaldar_pagos.sh` guarda en dns-server:

- **La base `ubb_pagos` completa:** pagos, mensualidades, usuarios, avisos, cortes, conciliaciones e importaciones de UISP.
- **Los comprobantes subidos** (`pagos/comprobantes`).

No respalda la base de la plataforma de Jamileth; esa la administra ella.

Los respaldos quedan en `/var/backups/ubb`, en una carpeta que solo puede leer root:

| Carpeta    | Qué guarda                          | Cuánto tiempo |
|------------|-------------------------------------|---------------|
| `diario/`  | Un respaldo por día                 | 7 días        |
| `mensual/` | El respaldo del día 1 de cada mes   | 12 meses      |

## Cómo se revisa cada respaldo

Al terminar, el script comprueba tres cosas:

- que el archivo comprimido no esté dañado;
- que la copia de la base haya llegado hasta el final;
- cuántas tablas tiene.

Si algo falla, no deja el archivo a medias. El resultado queda registrado de dos formas:

- en `automatizacion_ejecuciones`, como el proceso `RESPALDO`, con resultado EXITOSA o ERROR;
- en el archivo `/var/log/ubb/respaldo.log`.

La copia se hace con `--single-transaction`, así que Pagos sigue funcionando mientras se respalda.

## Activarlo (una sola vez)

En dns-server, como dns-root:

1. Probarlo a mano:
   ```bash
   cd ~/UBB-COMUNICACIONES-ABRIL
   sudo bash servidor/respaldar_pagos.sh
   ```
2. Agregarlo al cron de root (`sudo crontab -e`). Corre todos los días a las 3:30, después de los cortes de las 2:00. Cambia la ruta si el repositorio está en otra carpeta (`pwd` dentro del repositorio la muestra):
   ```cron
   30 3 * * * bash /home/dns-root/UBB-COMUNICACIONES-ABRIL/servidor/respaldar_pagos.sh >> /var/log/ubb/respaldo.log 2>&1
   ```

## Restaurar

```bash
sudo bash servidor/restaurar_pagos.sh                       # lista los respaldos
sudo bash servidor/restaurar_pagos.sh <archivo.sql.gz>       # restaura APARTE, en ubb_pagos_restaurada
```

- **Restaurar aparte** no toca producción. Sirve para revisar cómo estaba algo un día anterior, por ejemplo un pago que se borró por error. Al terminar se borra con `sudo mariadb -e 'DROP DATABASE ubb_pagos_restaurada'`.
- **Reemplazar producción** solo si la base se dañó:
  ```bash
  sudo bash servidor/restaurar_pagos.sh <archivo.sql.gz> --reemplazar-produccion
  ```
  Pide escribir `SI` y antes saca un respaldo de cómo está la base en ese momento, por si hay que regresar. Los pagos registrados después del respaldo elegido se pierden: hay que volver a capturarlos (UISP los vuelve a traer solo).
- **Comprobantes:**
  ```bash
  sudo tar -xzf /var/backups/ubb/diario/comprobantes_<fecha>.tar.gz -C ~/UBB-COMUNICACIONES-ABRIL/pagos
  ```

## Recomendación: una copia fuera del servidor

Si se descompone el disco de dns-server, se pierden también los respaldos guardados en él. Conviene copiar cada semana la carpeta `mensual/` o el último `diario/` a otra computadora o a una memoria USB. Por ejemplo, desde una PC conectada por Tailscale:

```bash
scp dns-root@100.81.17.112:/var/backups/ubb/diario/ubb_pagos_*.sql.gz .
```

Antes hay que darle a dns-root permiso de leer la carpeta, o copiar los archivos a su carpeta personal con `sudo cp`.
