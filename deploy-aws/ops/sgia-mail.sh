#!/usr/bin/env bash
# Aviso de operación por correo (Brevo u otro SMTP con STARTTLS en el 587). Uso: sgia-mail.sh "asunto" < cuerpo
# Lee MAIL_HOST, MAIL_PORT, MAIL_USERNAME, MAIL_PASSWORD, MAIL_FROM_ADDRESS y ALERT_EMAIL de /etc/sgia/mail.env
# (sgia-aws.sh lo arma desde ~/.config/sgia-aws/api.extra.env). Sin ese archivo no hace nada: el aviso sigue en S3.
set -euo pipefail
ENV_FILE=${SGIA_MAIL_ENV:-/etc/sgia/mail.env}
[ -f "$ENV_FILE" ] || exit 0
# shellcheck disable=SC1090
. "$ENV_FILE"
[ -n "${MAIL_HOST:-}" ] && [ -n "${ALERT_EMAIL:-}" ] || exit 0

host=$(cat /var/lib/cloud/data/instance-id 2>/dev/null || hostname)
tmp=$(mktemp -d); trap 'rm -rf "$tmp"' EXIT
# La contraseña va en un netrc temporal, no en los argumentos (se verían en `ps`).
(umask 077; printf 'machine %s login %s password %s\n' "$MAIL_HOST" "$MAIL_USERNAME" "$MAIL_PASSWORD" > "$tmp/netrc")
{
  printf 'From: SGIA <%s>\nTo: %s\nSubject: =?UTF-8?B?%s?=\nDate: %s\nMIME-Version: 1.0\nContent-Type: text/plain; charset=UTF-8\n\n' \
    "$MAIL_FROM_ADDRESS" "$ALERT_EMAIL" "$(printf '[SGIA] %s' "$1" | base64 -w0)" "$(LC_ALL=C date -R)"
  cat
  printf '\n-- \nEnviado por %s\n' "$host"
} > "$tmp/msg"

curl -sS -m 30 --url "smtp://$MAIL_HOST:${MAIL_PORT:-587}" --ssl-reqd --netrc-file "$tmp/netrc" --crlf \
  --mail-from "$MAIL_FROM_ADDRESS" --mail-rcpt "$ALERT_EMAIL" -T "$tmp/msg"
