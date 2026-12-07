#!/bin/bash
#
# RESTAURAR UN RESPALDO DE UBB PAGOS
#
# Por seguridad, restaura en una base APARTE (ubb_pagos_restaurada) para
# revisarla sin tocar la de producción.
#
# Uso:
#   sudo bash servidor/restaurar_pagos.sh                  (lista los respaldos)
#   sudo bash servidor/restaurar_pagos.sh <archivo.sql.gz>  (restaura en ubb_pagos_restaurada)
#   sudo bash servidor/restaurar_pagos.sh <archivo.sql.gz> --reemplazar-produccion
#       Reemplaza ubb_pagos. Antes saca un respaldo de cómo está ahora y pide
#       escribir SI para continuar.

set -uo pipefail

DESTINO="${UBB_RESPALDOS:-/var/backups/ubb}"
PRODUCCION="ubb_pagos"
APARTE="ubb_pagos_restaurada"
DIR="$(cd "$(dirname "$0")" && pwd)"

if command -v mariadb >/dev/null 2>&1; then CLIENTE=mariadb; else CLIENTE=mysql; fi

if [ $# -eq 0 ]; then
    echo "Respaldos disponibles (el más nuevo al final):"
    ls -1tr "$DESTINO"/diario/*.sql.gz "$DESTINO"/mensual/*.sql.gz 2>/dev/null | while read -r f; do
        echo "  $f  ($(du -h "$f" | cut -f1))"
    done
    echo
    echo "Uso: sudo bash $0 <archivo.sql.gz> [--reemplazar-produccion]"
    exit 0
fi

ARCHIVO="$1"
MODO="${2:-}"

[ -f "$ARCHIVO" ] || { echo "No existe el archivo $ARCHIVO"; exit 1; }
gzip -t "$ARCHIVO" 2>/dev/null || { echo "El archivo está dañado; no se restaura."; exit 1; }

if [ "$MODO" = "--reemplazar-produccion" ]; then
    BASE="$PRODUCCION"
    echo "ATENCIÓN: esto reemplaza TODA la base $PRODUCCION con:"
    echo "  $ARCHIVO"
    echo "Los pagos registrados después de ese respaldo se pierden."
    read -r -p "Escribe SI para continuar: " RESPUESTA
    [ "$RESPUESTA" = "SI" ] || { echo "Cancelado. No se cambió nada."; exit 1; }

    # Copia aparte del archivo elegido: el respaldo de ahora no debe poder pisarlo.
    COPIA="$(mktemp /tmp/ubb_restaurar_XXXXXX.sql.gz)"
    trap 'rm -f "$COPIA"' EXIT
    cp "$ARCHIVO" "$COPIA" || { echo "No se pudo copiar el archivo; no se restaura."; exit 1; }
    ARCHIVO="$COPIA"

    echo "Sacando primero un respaldo de cómo está ahora..."
    bash "$DIR/respaldar_pagos.sh" || { echo "No se pudo respaldar el estado actual; no se restaura."; exit 1; }
elif [ -z "$MODO" ]; then
    BASE="$APARTE"
else
    echo "Opción desconocida: $MODO"
    exit 1
fi

"$CLIENTE" -e "DROP DATABASE IF EXISTS \`$BASE\`; CREATE DATABASE \`$BASE\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;" \
    || { echo "No se pudo preparar la base $BASE"; exit 1; }

zcat "$ARCHIVO" | "$CLIENTE" "$BASE" || { echo "ERROR al restaurar en $BASE"; exit 1; }

echo "Restaurado en $BASE. Conteo rápido:"
"$CLIENTE" "$BASE" -e "
    SELECT 'pagos' AS tabla, COUNT(*) AS filas FROM pagos
    UNION ALL SELECT 'obligaciones_pago', COUNT(*) FROM obligaciones_pago
    UNION ALL SELECT 'pagos_usuarios', COUNT(*) FROM pagos_usuarios;
" 2>/dev/null || true

if [ "$BASE" = "$APARTE" ]; then
    echo
    echo "La base de producción ($PRODUCCION) no se tocó."
    echo "Cuando termines de revisar: sudo $CLIENTE -e 'DROP DATABASE $APARTE'"
fi
