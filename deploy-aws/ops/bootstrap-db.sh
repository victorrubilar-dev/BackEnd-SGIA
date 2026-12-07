#!/usr/bin/env bash
# Arranque de un nodo PostgreSQL 16. Lo llama el user data de DbPrimary / DbStandby:
#   bootstrap-db.sh BUCKET EFS_ID primary -
#   bootstrap-db.sh BUCKET EFS_ID standby IP_DEL_PRIMARIO
# Los dos nodos quedan con el cron de respaldo, prueba de restauración, VACUUM y certificado; cada script
# actúa solo si su nodo es el primario, así el failover no exige reconfigurar nada.
set -euxo pipefail
BUCKET=$1 EFS=$2 ROLE=$3 PRIMARY=$4
export DEBIAN_FRONTEND=noninteractive PATH=$PATH:/snap/bin

timedatectl set-timezone America/Santiago
apt-get update -q
apt-get install -yq postgresql-16 nfs-common certbot

mkdir -p /opt/sgia /etc/sgia
chmod 700 /etc/sgia
aws s3 cp "s3://$BUCKET/config/ops.env" /etc/sgia/ops.env
aws s3 cp "s3://$BUCKET/config/backup.key" /etc/sgia/backup.key
echo "BUCKET=$BUCKET" >> /etc/sgia/ops.env
chmod 600 /etc/sgia/ops.env /etc/sgia/backup.key
for f in sgia-backup.sh sgia-restore-test.sh sgia-cert.sh sgia-alert.sh sgia-mail.sh; do aws s3 cp "s3://$BUCKET/ops/$f" "/opt/sgia/$f"; done
# Correo de avisos (Brevo): solo si sgia-aws.sh lo configuró.
(umask 077; aws s3 cp "s3://$BUCKET/config/mail.env" /etc/sgia/mail.env 2>/dev/null) || true
chmod 700 /opt/sgia/*.sh
. /etc/sgia/ops.env

# Adjuntos (EFS) en solo lectura, para respaldarlos junto con la base.
mkdir -p /mnt/sgia-files
echo "$EFS.efs.$AWS_DEFAULT_REGION.amazonaws.com:/ /mnt/sgia-files nfs4 ro,nfsvers=4.1,hard,timeo=600,retrans=2,noresvport,_netdev 0 0" >> /etc/fstab
until mount /mnt/sgia-files; do sleep 10; done

conf=/etc/postgresql/16/main
cat > "$conf/conf.d/sgia.conf" <<'EOF'
listen_addresses = '*'
ssl = on
password_encryption = scram-sha-256
wal_keep_size = '1GB'
hot_standby = on
EOF
# Solo SSL y solo desde las subredes de la API (10.20.10.0/23) y de datos (réplica).
cat >> "$conf/pg_hba.conf" <<'EOF'
hostssl sgia        sgia       10.20.10.0/23 scram-sha-256
hostssl replication replicator 10.20.20.0/23 scram-sha-256
EOF

if [ "$ROLE" = primary ]; then
  systemctl restart postgresql
  runuser -u postgres -- psql -v ON_ERROR_STOP=1 \
    -c "CREATE ROLE sgia LOGIN PASSWORD '$DB_PASSWORD'" \
    -c "CREATE ROLE replicator REPLICATION LOGIN PASSWORD '$REPL_PASSWORD'"
  runuser -u postgres -- createdb -O sgia sgia
else
  echo "*:*:*:replicator:$REPL_PASSWORD" > /var/lib/postgresql/.pgpass
  chown postgres:postgres /var/lib/postgresql/.pgpass
  chmod 600 /var/lib/postgresql/.pgpass
  systemctl stop postgresql
  data=/var/lib/postgresql/16/main
  until rm -rf "$data" && runuser -u postgres -- pg_basebackup -d "host=$PRIMARY user=replicator sslmode=require" \
      -D "$data" -R -X stream -c fast; do
    sleep 20
  done
  systemctl start postgresql
fi

cat > /etc/cron.d/sgia-ops <<'EOF'
PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin:/snap/bin
# Respaldo diario a las 23:50 (la instancia está en America/Santiago).
50 23 * * * root /opt/sgia/sgia-backup.sh >> /var/log/sgia-backup.log 2>&1
# Prueba de restauración los domingos 03:00; el script sigue solo el primer domingo del mes.
0 3 * * 0 root /opt/sgia/sgia-restore-test.sh >> /var/log/sgia-restore-test.log 2>&1
# VACUUM ANALYZE semanal en la ventana de mantención del domingo (solo el primario).
30 2 * * 0 root [ "$(runuser -u postgres -- psql -tAc 'select pg_is_in_recovery()')" = f ] && runuser -u postgres -- vacuumdb --analyze sgia >> /var/log/sgia-vacuum.log 2>&1
# Certificado HTTPS: emite o renueva y lo publica en S3 para las instancias web.
17 4,16 * * * root /opt/sgia/sgia-cert.sh >> /var/log/sgia-cert.log 2>&1
# Los nodos de BD no se recrean en cada deploy: actualiza a diario los scripts de operación y el correo de avisos.
40 23 * * * root . /etc/sgia/ops.env && aws s3 cp "s3://$BUCKET/ops/" /opt/sgia/ --recursive --exclude '*' --include 'sgia-*.sh' --only-show-errors && chmod 700 /opt/sgia/*.sh; (umask 077; aws s3 cp "s3://$BUCKET/config/mail.env" /etc/sgia/mail.env --only-show-errors) >/dev/null 2>&1
EOF
# Alerta de disco > 80 % y RAM > 85 % cada 5 min (en los dos nodos).
printf 'PATH=/usr/sbin:/usr/bin:/sbin:/bin:/snap/bin\n*/5 * * * * root /opt/sgia/sgia-alert.sh %s %s >> /var/log/sgia-alert.log 2>&1\n' "$BUCKET" '' > /etc/cron.d/sgia-alert
systemctl restart cron

if [ "$ROLE" = primary ]; then /opt/sgia/sgia-cert.sh >> /var/log/sgia-cert.log 2>&1 || true; fi
