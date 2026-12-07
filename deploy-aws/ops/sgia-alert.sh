#!/usr/bin/env bash
# Alerta temprana (cron cada 5 min en web, API y BD). Si el disco raíz supera el 80 %, la RAM el 85 % o falla la
# sonda de salud (opcional, la API usa /api/health: BD + almacenamiento), deja s3://BUCKET/alerts/<fecha>/<instancia>.txt
# (uno por instancia y día, se sobrescribe con la última lectura). `sgia-aws.sh status` las lista. Además avisa por
# correo (sgia-mail.sh) una vez por instancia y día.
# Uso: sgia-alert.sh BUCKET [URL_DE_SALUD]
set -euo pipefail
BUCKET=$1 HEALTH_URL=${2-}
DISK_MAX=${SGIA_DISK_MAX:-80} RAM_MAX=${SGIA_RAM_MAX:-85}

disk=$(df --output=pcent / | tail -1 | tr -dc 0-9)
ram=$(awk '/^MemTotal:/{t=$2} /^MemAvailable:/{a=$2} END{printf "%d", (t-a)*100/t}' /proc/meminfo)
health=-
if [ -n "$HEALTH_URL" ]; then
  if curl -fsS -m 10 -o /dev/null "$HEALTH_URL"; then health=ok; else health=FALLA; fi
fi

[ "$disk" -gt "$DISK_MAX" ] || [ "$ram" -gt "$RAM_MAX" ] || [ "$health" = FALLA ] || exit 0

host=$(cat /var/lib/cloud/data/instance-id 2>/dev/null || hostname)
msg="$(date -Is) ALERTA $host: disco ${disk}% (máx ${DISK_MAX}%), RAM ${ram}% (máx ${RAM_MAX}%), salud $health"
echo "$msg"
echo "$msg" | aws s3 cp - "s3://$BUCKET/alerts/$(date +%F)/$host.txt" --only-show-errors
mark=${SGIA_STATE_DIR:-/var/tmp}/sgia-alert-mail-$(date +%F)
[ -e "$mark" ] || { echo "$msg" | "$(dirname "$0")/sgia-mail.sh" "Alerta en $host" && touch "$mark"; } || true
