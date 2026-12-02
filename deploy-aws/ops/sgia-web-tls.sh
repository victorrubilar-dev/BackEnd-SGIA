#!/usr/bin/env bash
# Instancias web (cron cada 5 min): baja el certificado de S3 y escribe la configuración de nginx.
# Sin certificado todavía, el puerto 80 solo responde /healthz y un 503: nunca se sirve el login por HTTP.
set -euo pipefail
. /etc/sgia/web.env   # BUCKET, ALB
export PATH=$PATH:/snap/bin
tls=/etc/sgia/tls conf=/etc/nginx/sites-enabled/sgia.conf
tmp=$(mktemp -d); trap 'rm -rf "$tmp"' EXIT
changed=0

if aws s3 cp "s3://$BUCKET/tls/fullchain.pem" "$tmp/" --only-show-errors 2>/dev/null \
  && aws s3 cp "s3://$BUCKET/tls/privkey.pem" "$tmp/" --only-show-errors 2>/dev/null \
  && ! cmp -s "$tmp/fullchain.pem" "$tls/fullchain.pem"; then
  install -m 644 "$tmp/fullchain.pem" "$tls/fullchain.pem"
  install -m 600 "$tmp/privkey.pem" "$tls/privkey.pem"
  changed=1
fi

mode=http
[ -s "$tls/fullchain.pem" ] && mode=https
if [ "$changed" = 0 ] && grep -q "# mode=$mode" "$conf" 2>/dev/null; then exit 0; fi

if [ "$mode" = http ]; then
  cat > "$conf" <<'EOF'
# mode=http
server {
    listen 80 default_server;
    server_tokens off;
    location = /healthz { access_log off; return 200 "ok\n"; }
    location / { return 503 "SGIA: configurando HTTPS, intenta en unos minutos.\n"; }
}
EOF
else
  cat > "$conf" <<'EOF'
# mode=https
resolver 169.254.169.253 valid=30s ipv6=off;
server {
    listen 80 default_server;
    server_tokens off;
    location = /healthz { access_log off; return 200 "ok\n"; }
    location / { return 301 https://$host$request_uri; }
}
server {
    listen 443 ssl http2 default_server;
    server_tokens off;
    ssl_certificate /etc/sgia/tls/fullchain.pem;
    ssl_certificate_key /etc/sgia/tls/privkey.pem;
    ssl_protocols TLSv1.2 TLSv1.3;
    ssl_session_cache shared:SSL:10m;

    add_header Strict-Transport-Security "max-age=31536000" always;
    add_header X-Content-Type-Options nosniff always;
    add_header X-Frame-Options DENY always;
    add_header Referrer-Policy strict-origin-when-cross-origin always;
    add_header Content-Security-Policy "default-src 'self'; img-src 'self' data: blob:; style-src 'self' 'unsafe-inline'; font-src 'self' data:; connect-src 'self'; frame-src 'self' blob:; object-src 'none'; base-uri 'self'; frame-ancestors 'none'" always;

    root /var/www/sgia-web;
    location / { try_files $uri /index.html; }
    location /assets/ { expires 1y; }

    # Variable + resolver: las IP del ALB interno cambian y nginx debe volver a resolverlas.
    location /api/ {
        set $api http://__ALB__;
        proxy_pass $api;
        proxy_set_header Host $host;
        proxy_set_header X-Forwarded-For $remote_addr;
        proxy_set_header X-Forwarded-Proto https;
        client_max_body_size 25m;
        proxy_read_timeout 120s;
    }
}
EOF
  sed -i "s|__ALB__|$ALB|" "$conf"
fi

nginx -t
systemctl reload-or-restart nginx
echo "$(date -Is) nginx en modo $mode"
