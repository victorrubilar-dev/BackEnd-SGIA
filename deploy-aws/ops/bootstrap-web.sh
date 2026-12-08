#!/usr/bin/env bash
# Arranque de una instancia web (nginx + SPA compilada). Lo llama el user data de WebLt: bootstrap-web.sh BUCKET ALB_DNS
set -euxo pipefail
BUCKET=$1 ALB=$2
export DEBIAN_FRONTEND=noninteractive PATH=$PATH:/snap/bin

apt-get update -q
apt-get install -yq nginx
rm -f /etc/nginx/sites-enabled/default

mkdir -p /opt/sgia /etc/sgia/tls /var/www/sgia-web
printf 'BUCKET=%s\nALB=%s\n' "$BUCKET" "$ALB" > /etc/sgia/web.env

release=$(aws s3 cp "s3://$BUCKET/config/release" -)
aws s3 cp "s3://$BUCKET/releases/$release/web.tar.gz" - | tar -xz -C /var/www/sgia-web

for f in sgia-web-tls.sh sgia-alert.sh sgia-mail.sh; do aws s3 cp "s3://$BUCKET/ops/$f" "/opt/sgia/$f"; done
chmod 700 /opt/sgia/*.sh /etc/sgia
(umask 077; aws s3 cp "s3://$BUCKET/config/mail.env" /etc/sgia/mail.env 2>/dev/null) || true
/opt/sgia/sgia-web-tls.sh

cat > /etc/cron.d/sgia-web <<'EOF'
*/5 * * * * root /opt/sgia/sgia-web-tls.sh >> /var/log/sgia-tls.log 2>&1
EOF
# Alerta de disco > 80 % y RAM > 85 % cada 5 min.
printf 'PATH=/usr/sbin:/usr/bin:/sbin:/bin:/snap/bin\n*/5 * * * * root /opt/sgia/sgia-alert.sh %s %s >> /var/log/sgia-alert.log 2>&1\n' "$BUCKET" '' > /etc/cron.d/sgia-alert
