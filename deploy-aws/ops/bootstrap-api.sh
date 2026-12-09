#!/usr/bin/env bash
# Arranque de una instancia de la API (nginx + PHP-FPM + Laravel, cola y planificador).
# Lo llama el user data de ApiLt: bootstrap-api.sh BUCKET EFS_ID
set -euxo pipefail
BUCKET=$1 EFS=$2
APP=/var/www/sgia
export DEBIAN_FRONTEND=noninteractive PATH=$PATH:/snap/bin

apt-get update -q
apt-get install -yq nginx nfs-common php8.3-fpm php8.3-cli php8.3-pgsql php8.3-mbstring php8.3-xml \
  php8.3-curl php8.3-zip php8.3-gd php8.3-intl php8.3-bcmath tesseract-ocr tesseract-ocr-spa poppler-utils
rm -f /etc/nginx/sites-enabled/default
timedatectl set-timezone America/Santiago

release=$(aws s3 cp "s3://$BUCKET/config/release" -)
mkdir -p "$APP"
aws s3 cp "s3://$BUCKET/releases/$release/backend.tar.gz" - | tar -xz -C "$APP"
aws s3 cp "s3://$BUCKET/config/api.env" "$APP/.env"
chown root:www-data "$APP/.env"
chmod 640 "$APP/.env"

# Adjuntos en EFS: las dos instancias ven los mismos archivos (disco `local` = storage/app/private).
mkdir -p "$APP/storage/app"
echo "$EFS.efs.$AWS_DEFAULT_REGION.amazonaws.com:/ $APP/storage/app nfs4 nfsvers=4.1,rsize=1048576,wsize=1048576,hard,timeo=600,retrans=2,noresvport,_netdev 0 0" >> /etc/fstab
until mount "$APP/storage/app"; do sleep 10; done
mkdir -p "$APP/storage/app/private"
chown -R www-data:www-data "$APP/storage" "$APP/bootstrap/cache"

cat > /etc/php/8.3/fpm/conf.d/99-sgia.ini <<'EOF'
upload_max_filesize = 25M
post_max_size = 26M
expose_php = Off
EOF

cd "$APP"
sudo -u www-data php artisan optimize

# Migraciones y siembra inicial una instancia a la vez (lock en EFS). Reintenta mientras la BD o el registro
# db.sgia.internal no estén listos (primer despliegue).
for try in $(seq 60); do
  if flock storage/app/.deploy.lock sudo -u www-data php artisan migrate --force; then break; fi
  [ "$try" = 60 ] && exit 1
  sleep 20
  # systemd-resolved guarda el NXDOMAIN de antes de que sync_db_record cree el registro (visto el 2026-12-08).
  resolvectl flush-caches || true
done
# Siembra solo con la BD vacía: DatabaseSeeder reescribe la clave del admin y no debe correr en cada arranque.
mkdir -p /opt/sgia
cat > /opt/sgia/count-users.php <<'EOF'
<?php
require '/var/www/sgia/vendor/autoload.php';
$app = require '/var/www/sgia/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
echo App\Models\User::count();
EOF
flock storage/app/.deploy.lock bash -c \
  '[ "$(sudo -u www-data php /opt/sgia/count-users.php)" != 0 ] || sudo -u www-data php artisan db:seed --force'

cat > /etc/nginx/sites-enabled/sgia.conf <<'EOF'
server {
    listen 80 default_server;
    server_tokens off;
    root /var/www/sgia/public;
    index index.php;
    client_max_body_size 25m;

    location / { try_files $uri $uri/ /index.php?$query_string; }
    location ~ \.php$ {
        include snippets/fastcgi-php.conf;
        fastcgi_pass unix:/run/php/php8.3-fpm.sock;
        fastcgi_read_timeout 120s;
    }
    location ~ /\.(?!well-known) { deny all; }
}
EOF

cat > /etc/systemd/system/sgia-queue.service <<'EOF'
[Unit]
Description=SGIA queue worker
After=network-online.target

[Service]
User=www-data
WorkingDirectory=/var/www/sgia
ExecStart=/usr/bin/php artisan queue:work --sleep=3 --tries=3 --max-time=3600
Restart=always
RestartSec=5

[Install]
WantedBy=multi-user.target
EOF

# Ambas instancias corren el planificador; cada tarea usa onOneServer (routes/console.php).
echo '* * * * * www-data cd /var/www/sgia && php artisan schedule:run >> /dev/null 2>&1' > /etc/cron.d/sgia-schedule

# Alerta de disco > 80 %, RAM > 85 % o /api/health caído (BD o almacenamiento), cada 5 min.
for f in sgia-alert.sh sgia-mail.sh; do aws s3 cp "s3://$BUCKET/ops/$f" "/opt/sgia/$f"; done
chmod 700 /opt/sgia/*.sh
mkdir -p /etc/sgia && chmod 700 /etc/sgia
(umask 077; aws s3 cp "s3://$BUCKET/config/mail.env" /etc/sgia/mail.env 2>/dev/null) || true
printf 'PATH=/usr/sbin:/usr/bin:/sbin:/bin:/snap/bin\n*/5 * * * * root /opt/sgia/sgia-alert.sh %s %s >> /var/log/sgia-alert.log 2>&1\n' "$BUCKET" http://127.0.0.1/api/health > /etc/cron.d/sgia-alert

systemctl daemon-reload
systemctl enable --now sgia-queue
systemctl restart php8.3-fpm nginx cron
