#!/usr/bin/env bash
# Autoprueba local de sgia-backup.sh + sgia-restore-test.sh (y sgia-alert.sh y sgia-mail.sh) contra la BD de desarrollo, con S3 simulado en una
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

# curl falso solo para SMTP: guarda el mensaje y los argumentos en $tmp/mail/; el resto va al curl real.
real_curl=$(command -v curl)
mkdir -p "$tmp/mail"
cat > "$tmp/bin/curl" <<EOF
#!/usr/bin/env bash
case " \$* " in *" smtp://"*) ;; *) exec "$real_curl" "\$@" ;; esac
n=\$(ls "$tmp/mail" | wc -l)
echo "\$*" > "$tmp/mail/\$n.args"
while [ \$# -gt 0 ]; do [ "\$1" = -T ] && cp "\$2" "$tmp/mail/\$n.eml"; shift; done
EOF
chmod +x "$tmp/bin/curl"
if ! command -v openssl >/dev/null; then
  printf '#!/bin/sh\ncat\n' > "$tmp/bin/openssl"; chmod +x "$tmp/bin/openssl"
  echo "AVISO: sin openssl local, el cifrado se simula con cat"
fi

echo BUCKET=prueba > "$tmp/ops.env"
echo clave-de-prueba > "$tmp/backup.key"
printf 'MAIL_HOST=smtp.prueba\nMAIL_PORT=587\nMAIL_USERNAME=u@prueba\nMAIL_PASSWORD=clave-smtp-secreta\nMAIL_FROM_ADDRESS=sgia@prueba\nALERT_EMAIL=ops@prueba\n' > "$tmp/mail.env"
export PATH=$tmp/bin:$PATH SGIA_OPS_ENV=$tmp/ops.env SGIA_BACKUP_KEY=$tmp/backup.key SGIA_FILES_DIR=$tmp/files SGIA_PG=
export SGIA_MAIL_ENV=$tmp/mail.env SGIA_STATE_DIR=$tmp
mails() { ls "$tmp"/mail/*.eml 2>/dev/null | wc -l; }
export PGHOST=${PGHOST:-127.0.0.1} PGUSER=${PGUSER:-sgia}

# Correo: sin configuración no envía; con ella, STARTTLS al 587, sin la clave en los argumentos y asunto en UTF-8.
SGIA_MAIL_ENV=$tmp/no-existe "$HERE/ops/sgia-mail.sh" "Prueba" <<< cuerpo
[ "$(mails)" = 0 ] || { echo "ERROR: envió correo sin configuración"; exit 1; }
"$HERE/ops/sgia-mail.sh" "Prueba de restauración" <<< cuerpo
grep -q -- '--ssl-reqd' "$tmp/mail/0.args" && grep -q 'smtp://smtp.prueba:587' "$tmp/mail/0.args"
! grep -q clave-smtp-secreta "$tmp/mail/0.args" || { echo "ERROR: la clave SMTP quedó en los argumentos"; exit 1; }
grep -q "^Subject: =?UTF-8?B?$(printf '[SGIA] Prueba de restauración' | base64 -w0)?=" "$tmp/mail/0.eml"
grep -q '^To: ops@prueba' "$tmp/mail/0.eml" && grep -q '^cuerpo' "$tmp/mail/0.eml"
rm "$tmp"/mail/*

# Un respaldo fallido (adjuntos ilegibles) avisa por correo.
if SGIA_FILES_DIR=$tmp/no-existe "$HERE/ops/sgia-backup.sh" >/dev/null 2>&1; then echo "ERROR: respaldo sin adjuntos aceptado"; exit 1; fi
grep -q 'Falló el respaldo' "$tmp"/mail/*.eml
rm -r "$tmp"/mail/* "$tmp/s3/prueba/backups"

"$HERE/ops/sgia-backup.sh"
ls "$tmp/s3/prueba/backups/db/" | grep -q '^sgia-.*\.dump\.enc$'
ls "$tmp/s3/prueba/backups/files/" | grep -q '^sgia-files-.*\.tar\.gz\.enc$'
[ "$(mails)" = 0 ] || { echo "ERROR: correo con un respaldo correcto"; exit 1; }

"$HERE/ops/sgia-restore-test.sh" --force
grep -q 'Resultado: OK' "$tmp"/s3/prueba/restore-tests/*-OK.txt
grep -q 'Resultado: OK' "$tmp"/mail/*.eml   # el informe mensual también llega por correo
rm "$tmp"/mail/*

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
rm -r "$tmp/s3/prueba/alerts" "$tmp"/mail/* "$tmp"/sgia-alert-mail-*
SGIA_DISK_MAX=0 "$HERE/ops/sgia-alert.sh" prueba >/dev/null
grep -q 'ALERTA .*disco' "$tmp"/s3/prueba/alerts/*/*.txt
SGIA_DISK_MAX=0 "$HERE/ops/sgia-alert.sh" prueba >/dev/null
[ "$(grep -l 'ALERTA .*disco' "$tmp"/mail/*.eml | wc -l)" = 1 ] || { echo "ERROR: la alerta debe avisar una vez al día"; exit 1; }

echo "test-ops: OK"
