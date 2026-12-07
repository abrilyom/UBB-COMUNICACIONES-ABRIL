#!/bin/bash
#
# RESPALDO DE UBB PAGOS
#
# Corre en dns-server como root (desde el cron). Guarda:
#   - la base ubb_pagos completa (pagos, mensualidades, usuarios, avisos...)
#   - los comprobantes que se subieron (pagos/comprobantes)
#
# Dónde: /var/backups/ubb (o la carpeta en UBB_RESPALDOS)
#   diario/   uno por día, se guardan los últimos 7 días
#   mensual/  el del día 1 de cada mes, se guardan 12 meses
#
# Cada respaldo se revisa al terminar (que el archivo esté completo) y el
# resultado queda en automatizacion_ejecuciones (proceso RESPALDO) y en
# /var/log/ubb/respaldo.log.
#
# Uso:
#   sudo bash servidor/respaldar_pagos.sh
#
# Para restaurar: servidor/restaurar_pagos.sh (ver docs/respaldos.md).

set -uo pipefail

BASE="${UBB_BASE:-ubb_pagos}"
DESTINO="${UBB_RESPALDOS:-/var/backups/ubb}"
DIAS_DIARIOS=7
DIAS_MENSUALES=370
REPO="$(cd "$(dirname "$0")/.." && pwd)"
FECHA="$(TZ=America/Mexico_City date +%F_%H%M%S)"

if command -v mariadb-dump >/dev/null 2>&1; then
    DUMP=mariadb-dump
    CLIENTE=mariadb
else
    DUMP=mysqldump
    CLIENTE=mysql
fi

# Hora de inicio con el reloj de la base, igual que fecha_fin (NOW()).
INICIO="$("$CLIENTE" -N -e "SELECT NOW()" 2>/dev/null || date "+%F %T")"

# Guarda el resultado en la tabla de ejecuciones (si falla, solo queda en el log).
registrar() {
    local resultado="$1" mensaje="$2" resumen="$3"
    local msg_sql="NULL"
    if [ -n "$mensaje" ]; then
        msg_sql="'$(printf '%s' "$mensaje" | sed "s/'/''/g" | cut -c1-500)'"
    fi
    "$CLIENTE" "$BASE" -e "
        INSERT INTO automatizacion_ejecuciones
            (proceso, modo, resultado, resumen_json, mensaje, fecha_inicio, fecha_fin)
        VALUES ('RESPALDO', 'CONFIRMADO', '$resultado', '$resumen', $msg_sql, '$INICIO', NOW())
    " 2>/dev/null || echo "Aviso: no se registró la ejecución en la base."
}

fallar() {
    echo "ERROR: $1"
    rm -f "$DESTINO/diario/.${BASE}_${FECHA}.sql.gz.tmp" "$DESTINO/diario/.comprobantes_${FECHA}.tar.gz.tmp"
    registrar 'ERROR' "$1" '{}'
    exit 1
}

echo "===== Respaldo $FECHA ====="

mkdir -p "$DESTINO/diario" "$DESTINO/mensual" || fallar "No se pudo crear $DESTINO"
chmod 700 "$DESTINO" "$DESTINO/diario" "$DESTINO/mensual"
umask 077

# 1. Base de datos. --single-transaction: copia consistente sin detener Pagos.
ARCHIVO_BD="$DESTINO/diario/${BASE}_${FECHA}.sql.gz"
TEMPORAL="$DESTINO/diario/.${BASE}_${FECHA}.sql.gz.tmp"

"$DUMP" --single-transaction --routines --triggers --events \
    --default-character-set=utf8mb4 "$BASE" | gzip -9 > "$TEMPORAL" \
    || fallar "Falló la copia de la base $BASE"

gzip -t "$TEMPORAL" 2>/dev/null || fallar "El archivo comprimido de la base está dañado"
zcat "$TEMPORAL" | tail -n 1 | grep -q "Dump completed" \
    || fallar "La copia de la base quedó incompleta"
mv "$TEMPORAL" "$ARCHIVO_BD"

TABLAS="$(zcat "$ARCHIVO_BD" | grep -c '^CREATE TABLE' || true)"
TAMANO_BD="$(du -h "$ARCHIVO_BD" | cut -f1)"
echo "Base $BASE: $ARCHIVO_BD ($TAMANO_BD, $TABLAS tablas)"

# 2. Comprobantes subidos (si hay).
ARCHIVO_COMP=""
if [ -d "$REPO/pagos/comprobantes" ]; then
    ARCHIVO_COMP="$DESTINO/diario/comprobantes_${FECHA}.tar.gz"
    TEMPORAL_COMP="$DESTINO/diario/.comprobantes_${FECHA}.tar.gz.tmp"
    tar -czf "$TEMPORAL_COMP" -C "$REPO/pagos" comprobantes \
        || fallar "Falló la copia de los comprobantes"
    gzip -t "$TEMPORAL_COMP" 2>/dev/null || fallar "El archivo de comprobantes está dañado"
    mv "$TEMPORAL_COMP" "$ARCHIVO_COMP"
    echo "Comprobantes: $ARCHIVO_COMP ($(du -h "$ARCHIVO_COMP" | cut -f1))"
fi

# 3. El día 1 de cada mes se guarda también como respaldo mensual.
if [ "$(TZ=America/Mexico_City date +%d)" = "01" ]; then
    cp "$ARCHIVO_BD" "$DESTINO/mensual/"
    [ -n "$ARCHIVO_COMP" ] && cp "$ARCHIVO_COMP" "$DESTINO/mensual/"
    echo "Copiado también a mensual/"
fi

# 4. Borrar los viejos.
BORRADOS="$(find "$DESTINO/diario" -maxdepth 1 -type f -name '*.gz' -mtime +$DIAS_DIARIOS -print -delete | wc -l)"
BORRADOS_MES="$(find "$DESTINO/mensual" -maxdepth 1 -type f -name '*.gz' -mtime +$DIAS_MENSUALES -print -delete | wc -l)"
echo "Respaldos viejos borrados: $BORRADOS diarios, $BORRADOS_MES mensuales"

ESPACIO="$(df -h "$DESTINO" | awk 'NR==2 {print $4}')"
echo "Espacio libre en el disco: $ESPACIO"

registrar 'EXITOSA' '' "{\"archivo\":\"$(basename "$ARCHIVO_BD")\",\"tamano\":\"$TAMANO_BD\",\"tablas\":$TABLAS,\"espacio_libre\":\"$ESPACIO\"}"
echo "Respaldo terminado."
