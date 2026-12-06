#!/usr/bin/env bash
# Autoprueba local de sgia-backup.sh + sgia-restore-test.sh (y sgia-alert.sh) contra la BD de desarrollo, con S3 simulado en una
# carpeta (aws falso). Uso: PGPASSWORD=... ./test-ops.sh   (PGHOST/PGUSER por defecto 127.0.0.1/sgia, BD sgia)
# shortcut: si no hay openssl local se reemplaza por `cat` (se prueba el flujo, no el cifrado); en Ubuntu sí está.
set -euo pipefail
HERE=$(cd "$(dirname "$0")" && pwd)
tmp=$(mktemp -d); trap 'rm -rf "$tmp"' EXIT
mkdir -p "$tmp/bin" "$tmp/s3" "$tmp/files/private"
echo factura > "$tmp/files/private/f1.pdf"

cat > "$tmp/bin/aws" <<EOF
#!/usr/bin/env bash
# aws falso: s3 cp (archivo o -) y s3 ls sobre $tmp/s3
p() { echo "$tmp/s3/\${1#s3://}"; }
case "\$1 \$2" in
  "s3 cp") src=\$3 dst=\$4
    if [ "\$src" = - ]; then mkdir -p "\$(dirname "\$(p "\$dst")")"; cat > "\$(p "\$dst")"
    elif [ "\$dst" = - ]; then cat "\$(p "\$src")"
    else mkdir -p "\$(dirname "\$(p "\$dst")")"; cp "\$src" "\$(p "\$dst")"; fi ;;
  "s3 ls") ls -1 "\$(p "\$3")" 2>/dev/null | awk '{print "2026-12-01 23:50:00 1 " \$0}' ;;
  *) echo "aws falso: \$*" >&2; exit 1 ;;
esac
EOF
chmod +x "$tmp/bin/aws"
if ! command -v openssl >/dev/null; then
  printf '#!/bin/sh\ncat\n' > "$tmp/bin/openssl"; chmod +x "$tmp/bin/openssl"
  echo "AVISO: sin openssl local, el cifrado se simula con cat"
fi

echo BUCKET=prueba > "$tmp/ops.env"
echo clave-de-prueba > "$tmp/backup.key"
export PATH=$tmp/bin:$PATH SGIA_OPS_ENV=$tmp/ops.env SGIA_BACKUP_KEY=$tmp/backup.key SGIA_FILES_DIR=$tmp/files SGIA_PG=
export PGHOST=${PGHOST:-127.0.0.1} PGUSER=${PGUSER:-sgia}

"$HERE/ops/sgia-backup.sh"
ls "$tmp/s3/prueba/backups/db/" | grep -q '^sgia-.*\.dump\.enc$'
ls "$tmp/s3/prueba/backups/files/" | grep -q '^sgia-files-.*\.tar\.gz\.enc$'

"$HERE/ops/sgia-restore-test.sh" --force
grep -q 'Resultado: OK' "$tmp"/s3/prueba/restore-tests/*-OK.txt

# Un respaldo dañado debe dejar el informe en FALLA y salir con error.
rm "$tmp"/s3/prueba/restore-tests/*
for f in "$tmp"/s3/prueba/backups/db/*; do echo basura > "$f"; done
if "$HERE/ops/sgia-restore-test.sh" --force >/dev/null 2>&1; then echo "ERROR: aceptó un respaldo dañado"; exit 1; fi
ls "$tmp"/s3/prueba/restore-tests/*-FALLA.txt >/dev/null

# Alertas: sin umbral superado no sube nada; con umbral 0 o la sonda caída deja alerts/<fecha>/<instancia>.txt.
SGIA_DISK_MAX=100 SGIA_RAM_MAX=100 "$HERE/ops/sgia-alert.sh" prueba
[ ! -d "$tmp/s3/prueba/alerts" ] || { echo "ERROR: alerta sin umbral superado"; exit 1; }
SGIA_DISK_MAX=100 SGIA_RAM_MAX=100 "$HERE/ops/sgia-alert.sh" prueba http://127.0.0.1:9/ >/dev/null 2>&1
grep -q 'salud FALLA' "$tmp"/s3/prueba/alerts/*/*.txt
rm -r "$tmp/s3/prueba/alerts"
SGIA_DISK_MAX=0 "$HERE/ops/sgia-alert.sh" prueba >/dev/null
grep -q 'ALERTA .*disco' "$tmp"/s3/prueba/alerts/*/*.txt

echo "test-ops: OK"
