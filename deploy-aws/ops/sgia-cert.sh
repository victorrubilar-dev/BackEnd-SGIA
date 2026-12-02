#!/usr/bin/env bash
# Certificado de Let's Encrypt para $DOMAIN (DuckDNS) por desafío DNS-01. Corre en el primario de BD (un solo
# emisor, sin carreras entre instancias web) dos veces al día: emite o renueva (a 30 días del vencimiento) y
# publica el par en s3://$BUCKET/tls/. Las instancias web lo bajan con sgia-web-tls.sh.
set -euo pipefail
. /etc/sgia/ops.env
[ "$(runuser -u postgres -- psql -tAc 'select pg_is_in_recovery()')" = f ] || exit 0

sub=${DOMAIN%.duckdns.org}
umask 077
cat > /etc/sgia/duckdns-auth.sh <<EOF
#!/bin/sh
curl -fsS "https://www.duckdns.org/update?domains=$sub&token=$DUCKDNS_TOKEN&txt=\$CERTBOT_VALIDATION" && sleep 60
EOF
cat > /etc/sgia/duckdns-clean.sh <<EOF
#!/bin/sh
curl -fsS "https://www.duckdns.org/update?domains=$sub&token=$DUCKDNS_TOKEN&txt=removed&clear=true"
EOF
chmod 700 /etc/sgia/duckdns-*.sh

certbot certonly --non-interactive --agree-tos -m "$LE_EMAIL" --keep-until-expiring \
  --manual --preferred-challenges dns \
  --manual-auth-hook /etc/sgia/duckdns-auth.sh --manual-cleanup-hook /etc/sgia/duckdns-clean.sh \
  -d "$DOMAIN"

live=/etc/letsencrypt/live/$DOMAIN
aws s3 cp "$live/fullchain.pem" "s3://$BUCKET/tls/fullchain.pem" --only-show-errors
aws s3 cp "$live/privkey.pem" "s3://$BUCKET/tls/privkey.pem" --only-show-errors
