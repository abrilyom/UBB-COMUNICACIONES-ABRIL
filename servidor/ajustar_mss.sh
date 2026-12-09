#!/bin/bash
#
# PAQUETES MÁS CHICOS HACIA LAS OTRAS OFICINAS
#
# Problema (medido el 09/12/2026): entre el router de la otra oficina
# (192.168.3.1) y el 10.2.0.1 hay un enlace (túnel) que solo deja pasar
# paquetes de ~1476 bytes. El servidor manda paquetes de 1500, se pierden
# y las páginas se quedan cargando (imágenes, estilos y tablas se atoran
# hasta 20 s). En los routers no se puede cambiar.
#
# Arreglo: cuando una computadora de fuera de la red del servidor abre una
# conexión, se le cambia el tamaño máximo (MSS) que anuncia a 1360. Así el
# servidor le manda paquetes que sí caben en el túnel. Las computadoras de
# la red del servidor (192.168.102.0/24) no se tocan.
#
# Corre en dns-server como root. Se puede correr varias veces: si la regla
# ya está, no la repite.
#
# Uso:
#   sudo bash servidor/ajustar_mss.sh            # poner la regla
#   sudo bash servidor/ajustar_mss.sh --quitar   # quitarla
#   sudo bash servidor/ajustar_mss.sh --ver      # ver si está puesta
#
# La regla se pierde al reiniciar el servidor; por eso va en el cron de root
# con @reboot (ver docs/automatizacion.md, sección "Paquetes más chicos").

set -uo pipefail

RED_LOCAL="${UBB_RED_LOCAL:-192.168.102.0/24}"
MSS="${UBB_MSS:-1360}"
COMENTARIO="ubb-mss-oficinas"

if [ "$(id -u)" -ne 0 ]; then
    echo "Correr con sudo." >&2
    exit 1
fi

# Solo el saludo (SYN) de las conexiones TCP que llegan de fuera de la red
# local y que el servidor reenvía a Docker (la página de Pagos).
REGLA=(-p tcp ! -s "$RED_LOCAL" --tcp-flags SYN,RST SYN
       -m comment --comment "$COMENTARIO"
       -j TCPMSS --set-mss "$MSS")

case "${1:-}" in
    --quitar)
        while iptables -t mangle -C FORWARD "${REGLA[@]}" 2>/dev/null; do
            iptables -t mangle -D FORWARD "${REGLA[@]}"
        done
        echo "Regla quitada."
        ;;
    --ver)
        iptables -t mangle -L FORWARD -n -v | grep -E "pkts|$COMENTARIO" || true
        ;;
    "")
        if iptables -t mangle -C FORWARD "${REGLA[@]}" 2>/dev/null; then
            echo "La regla ya estaba puesta (MSS $MSS para fuera de $RED_LOCAL)."
        else
            iptables -t mangle -I FORWARD 1 "${REGLA[@]}"
            echo "Regla puesta: MSS $MSS para conexiones de fuera de $RED_LOCAL."
        fi
        ;;
    *)
        echo "Uso: sudo bash $0 [--quitar | --ver]" >&2
        exit 1
        ;;
esac
