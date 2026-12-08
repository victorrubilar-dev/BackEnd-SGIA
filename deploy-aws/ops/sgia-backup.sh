#!/usr/bin/env bash
# Respaldo diario (cron 23:50, hora de Chile): pg_dump de la base y tar de los adjuntos (EFS), cifrados con
# AES-256 y subidos a s3://$BUCKET/backups/. El ciclo de vida del bucket los borra a los 30 días.
# Corre en los dos nodos de BD; solo actúa en el primario. Si falla deja backups/status/FALLA-<fecha>.txt y avisa
# por correo (sgia-mail.sh). `sgia-aws.sh deploy` también lo corre antes de reemplazar instancias.
set -euo pipefail
. "${SGIA_OPS_ENV:-/etc/sgia/ops.env}"
KEY=${SGIA_BACKUP_KEY:-/etc/sgia/backup.key}
FILES=${SGIA_FILES_DIR:-/mnt/sgia-files}
PG=${SGIA_PG-runuser -u postgres --}   # pruebas locales: SGIA_PG= (vacío) y PGHOST/PGUSER del entorno
DB=${SGIA_DB:-sgia}

[ "$($PG psql -d "$DB" -tAc 'select pg_is_in_recovery()')" = f ] || { echo "réplica: el respaldo lo hace el primario"; exit 0; }

ts=$(date +%Y%m%d-%H%M)
MAIL=$(dirname "$0")/sgia-mail.sh
trap 'echo "$(date -Is) FALLA respaldo $ts" | aws s3 cp - "s3://$BUCKET/backups/status/FALLA-$ts.txt" || true
  echo "Falló el respaldo $ts en $(hostname). Revisa /var/log/sgia-backup.log." | "$MAIL" "Falla del respaldo $ts" || true' ERR
enc() { openssl enc -aes-256-cbc -pbkdf2 -iter 200000 -salt -pass "file:$KEY"; }

$PG pg_dump -Fc "$DB" | enc | aws s3 cp - "s3://$BUCKET/backups/db/sgia-$ts.dump.enc"
tar -C "$FILES" -czf - . | enc | aws s3 cp - "s3://$BUCKET/backups/files/sgia-files-$ts.tar.gz.enc"
echo "$(date -Is) OK respaldo sgia-$ts"
