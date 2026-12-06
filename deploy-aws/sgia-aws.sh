#!/usr/bin/env bash
# Despliegue de SGIA en AWS Academy Learner Lab (us-east-1). Manual: deploy-aws/README.md.
#
#   ./sgia-aws.sh up              crea o actualiza todo (bucket, red, balanceadores, instancias, DNS, HTTPS)
#   ./sgia-aws.sh deploy          compila y publica una versión nueva (reemplazo gradual, sin corte)
#   ./sgia-aws.sh status          estado de instancias, último respaldo y última prueba de restauración
#   ./sgia-aws.sh ssh <destino>   SSH por EC2 Instance Connect: db-primary, db-standby o un id i-...
#   ./sgia-aws.sh backup-now      respaldo inmediato
#   ./sgia-aws.sh restore-test    prueba de restauración inmediata
#   ./sgia-aws.sh db-failover     promueve la réplica a primaria y apaga la primaria actual
#   ./sgia-aws.sh down            borra el stack (el bucket con respaldos se conserva)
set -euo pipefail

HERE=$(cd "$(dirname "$0")" && pwd)
BACKEND_DIR=$(cd "$HERE/.." && pwd)
FRONTEND_DIR=${FRONTEND_DIR:-$BACKEND_DIR/../FrondEnd-SGIA}
export AWS_DEFAULT_REGION=${AWS_REGION:-us-east-1}
STACK=${SGIA_STACK:-sgia}
CONFIG_DIR=${SGIA_CONFIG_DIR:-$HOME/.config/sgia-aws}
SECRETS=$CONFIG_DIR/secrets.env
SSH_KEY=${SSH_KEY:-$HOME/.ssh/labsuser.pem}

die() { echo "ERROR: $*" >&2; exit 1; }
need() { for c; do command -v "$c" >/dev/null || die "falta el comando '$c'"; done; }
rand_hex() { php -r 'echo bin2hex(random_bytes(24));'; }
out() { aws cloudformation describe-stacks --stack-name "$STACK" --query "Stacks[0].Outputs[?OutputKey=='$1'].OutputValue" --output text; }
stack_exists() { aws cloudformation describe-stacks --stack-name "$STACK" >/dev/null 2>&1; }
s3put() { aws s3 cp - "s3://$BUCKET/$1" --only-show-errors; }
db_role() { aws s3 cp "s3://$BUCKET/config/db-role" - 2>/dev/null || echo primary; }

init() {
  need aws php
  aws sts get-caller-identity >/dev/null 2>&1 || die "sin credenciales AWS: copia las de «AWS Details» del Learner Lab a ~/.aws/credentials"
  BUCKET=sgia-$(aws sts get-caller-identity --query Account --output text)-$AWS_DEFAULT_REGION
}

# Secretos generados una vez y guardados fuera del repo (chmod 600). Perderlos = no poder descifrar respaldos.
load_secrets() {
  if [ ! -f "$SECRETS" ]; then
    : "${SGIA_DOMAIN:?Define SGIA_DOMAIN, ej. sgia-inacap.duckdns.org}"
    : "${DUCKDNS_TOKEN:?Define DUCKDNS_TOKEN (token de tu cuenta en duckdns.org)}"
    : "${LE_EMAIL:?Define LE_EMAIL (avisos de vencimiento del certificado)}"
    : "${SEED_ADMIN_PASSWORD:?Define SEED_ADMIN_PASSWORD (clave inicial de admin@sgia.cl)}"
    [[ $SGIA_DOMAIN == *.duckdns.org ]] || die "SGIA_DOMAIN debe terminar en .duckdns.org"
    [[ $SEED_ADMIN_PASSWORD =~ ^[^\"\'\\\$\ ]{10,}$ ]] || die "SEED_ADMIN_PASSWORD: 10 o más caracteres, sin comillas, \\, \$ ni espacios"
    mkdir -p "$CONFIG_DIR"
    (umask 077; cat > "$SECRETS" <<EOF
SGIA_DOMAIN=$SGIA_DOMAIN
DUCKDNS_TOKEN=$DUCKDNS_TOKEN
LE_EMAIL=$LE_EMAIL
SEED_ADMIN_PASSWORD='$SEED_ADMIN_PASSWORD'
APP_KEY=base64:$(php -r 'echo base64_encode(random_bytes(32));')
DB_PASSWORD=$(rand_hex)
REPL_PASSWORD=$(rand_hex)
BACKUP_KEY=$(rand_hex)$(rand_hex)
EOF
    )
    echo "Secretos nuevos en $SECRETS: respáldalos fuera de este equipo (sin BACKUP_KEY los respaldos no se pueden abrir)."
  fi
  # shellcheck disable=SC1090
  . "$SECRETS"
}

ensure_bucket() {
  if ! aws s3api head-bucket --bucket "$BUCKET" 2>/dev/null; then
    if [ "$AWS_DEFAULT_REGION" = us-east-1 ]; then
      aws s3api create-bucket --bucket "$BUCKET" >/dev/null
    else
      aws s3api create-bucket --bucket "$BUCKET" --create-bucket-configuration "LocationConstraint=$AWS_DEFAULT_REGION" >/dev/null
    fi
  fi
  aws s3api put-public-access-block --bucket "$BUCKET" --public-access-block-configuration \
    BlockPublicAcls=true,IgnorePublicAcls=true,BlockPublicPolicy=true,RestrictPublicBuckets=true
  aws s3api put-bucket-versioning --bucket "$BUCKET" --versioning-configuration Status=Enabled
  aws s3api put-bucket-encryption --bucket "$BUCKET" --server-side-encryption-configuration \
    '{"Rules":[{"ApplyServerSideEncryptionByDefault":{"SSEAlgorithm":"AES256"}}]}'
  aws s3api put-bucket-lifecycle-configuration --bucket "$BUCKET" --lifecycle-configuration "file://$HERE/lifecycle.json"
}

# .env de Laravel y configuración de los nodos de BD, en S3 privado (las instancias los leen al arrancar).
# Correo: agrega MAIL_MAILER, MAIL_HOST, etc. en ~/.config/sgia-aws/api.extra.env (sin eso, MAIL_MAILER=log).
write_config() {
  local extra=$CONFIG_DIR/api.extra.env
  {
    cat <<EOF
APP_NAME=SGIA
APP_ENV=production
APP_KEY=$APP_KEY
APP_DEBUG=false
APP_TIMEZONE=America/Santiago
APP_URL=https://$SGIA_DOMAIN
APP_LOCALE=es
APP_FALLBACK_LOCALE=es
APP_FAKER_LOCALE=es_CL
LOG_CHANNEL=stack
LOG_STACK=single
LOG_LEVEL=warning
DB_CONNECTION=pgsql
DB_HOST=db.sgia.internal
DB_PORT=5432
DB_DATABASE=sgia
DB_USERNAME=sgia
DB_PASSWORD=$DB_PASSWORD
DB_SSLMODE=require
SESSION_DRIVER=database
SESSION_ENCRYPT=true
SESSION_SECURE_COOKIE=true
QUEUE_CONNECTION=database
CACHE_STORE=database
FILESYSTEM_DISK=local
CORS_ALLOWED_ORIGINS=https://$SGIA_DOMAIN
FRONTEND_URL=https://$SGIA_DOMAIN
OCR_DRIVER=textract
TEXTRACT_INSTANCE_ROLE=true
AWS_DEFAULT_REGION=$AWS_DEFAULT_REGION
SEED_ADMIN_PASSWORD="$SEED_ADMIN_PASSWORD"
EOF
    if [ -f "$extra" ]; then cat "$extra"; else echo MAIL_MAILER=log; fi
  } | s3put config/api.env
  printf 'DOMAIN=%s\nDUCKDNS_TOKEN=%s\nLE_EMAIL=%s\nDB_PASSWORD=%s\nREPL_PASSWORD=%s\n' \
    "$SGIA_DOMAIN" "$DUCKDNS_TOKEN" "$LE_EMAIL" "$DB_PASSWORD" "$REPL_PASSWORD" | s3put config/ops.env
  printf '%s' "$BACKUP_KEY" | s3put config/backup.key
}

# Compila desde HEAD de cada repo (git archive): no viajan .env, .env.local ni cambios sin commit.
build_release() {
  need git composer pnpm tar
  local rel tmp d
  for d in "$BACKEND_DIR" "$FRONTEND_DIR"; do
    [ -z "$(git -C "$d" status --porcelain)" ] || echo "AVISO: $d tiene cambios sin commit; se despliega solo HEAD."
  done
  rel=$(date +%Y%m%d-%H%M%S)-$(git -C "$BACKEND_DIR" rev-parse --short HEAD)-$(git -C "$FRONTEND_DIR" rev-parse --short HEAD)
  tmp=$(mktemp -d)
  trap 'rm -rf "${tmp:-}"; trap - RETURN' RETURN
  mkdir "$tmp/api" "$tmp/web"

  git -C "$BACKEND_DIR" archive HEAD | tar -x -C "$tmp/api"
  rm -rf "$tmp/api/deploy-aws" "$tmp/api/tests" "$tmp/api/pruebas-facturas"
  composer install -d "$tmp/api" --no-dev --optimize-autoloader --no-interaction --no-progress
  tar -C "$tmp/api" -czf "$tmp/backend.tar.gz" .

  git -C "$FRONTEND_DIR" archive HEAD | tar -x -C "$tmp/web"
  # Nunca hornear claves de acceso rápido/demo en el JS público.
  (cd "$tmp/web" && env -u VITE_DEMO_LOGIN_PASSWORD -u VITE_DEV_QUICK_LOGIN_PASSWORD sh -c \
    'pnpm install --frozen-lockfile && pnpm --filter @sgia/web build')
  tar -C "$tmp/web/apps/web/dist" -czf "$tmp/web.tar.gz" .

  aws s3 cp "$tmp/backend.tar.gz" "s3://$BUCKET/releases/$rel/backend.tar.gz" --only-show-errors
  aws s3 cp "$tmp/web.tar.gz" "s3://$BUCKET/releases/$rel/web.tar.gz" --only-show-errors
  aws s3 cp "$HERE/ops/" "s3://$BUCKET/ops/" --recursive --only-show-errors
  printf '%s' "$rel" | s3put config/release
  echo "Versión publicada: $rel"
}

# db.sgia.internal -> primario vigente (config/db-role en S3 sobrevive a los redespliegues).
sync_db_record() {
  local ip action=${1:-UPSERT}
  if [ "$(db_role)" = standby ]; then ip=$(out DbStandbyIp); else ip=$(out DbPrimaryIp); fi
  aws route53 change-resource-record-sets --hosted-zone-id "$(out InternalZoneId)" --change-batch \
    "{\"Changes\":[{\"Action\":\"$action\",\"ResourceRecordSet\":{\"Name\":\"db.sgia.internal\",\"Type\":\"A\",\"TTL\":30,\"ResourceRecords\":[{\"Value\":\"$ip\"}]}}]}" >/dev/null
  echo "db.sgia.internal -> $ip"
}

duckdns_update() {
  local ip answer
  ip=$(out NlbIpA)
  answer=$(curl -fsS "https://www.duckdns.org/update?domains=${SGIA_DOMAIN%.duckdns.org}&token=$DUCKDNS_TOKEN&ip=$ip")
  [ "$answer" = OK ] || die "DuckDNS rechazó la actualización (revisa SGIA_DOMAIN y DUCKDNS_TOKEN)"
  echo "$SGIA_DOMAIN -> $ip"
}

refresh_instances() {
  local asg
  for asg in "$(out WebAsg)" "$(out ApiAsg)"; do
    aws autoscaling start-instance-refresh --auto-scaling-group-name "$asg" \
      --preferences '{"MinHealthyPercentage":50,"InstanceWarmup":600}' >/dev/null \
      && echo "Reemplazo gradual iniciado en $asg" \
      || echo "AVISO: no se pudo iniciar el reemplazo en $asg (¿hay uno en curso?)"
  done
}

instance_of() {
  case $1 in
    db-primary) if [ "$(db_role)" = standby ]; then out DbStandbyId; else out DbPrimaryId; fi ;;
    db-standby) if [ "$(db_role)" = standby ]; then out DbPrimaryId; else out DbStandbyId; fi ;;
    i-*) echo "$1" ;;
    *) die "destino desconocido: $1 (db-primary, db-standby o i-...)" ;;
  esac
}

remote() {
  local id
  id=$(instance_of "$1"); shift
  [ -f "$SSH_KEY" ] || die "falta la llave $SSH_KEY (descárgala desde «AWS Details» > Download PEM)"
  ssh -i "$SSH_KEY" -o StrictHostKeyChecking=accept-new \
    -o ProxyCommand="aws ec2-instance-connect open-tunnel --instance-id %h" "ubuntu@$id" "$@"
}

confirm() { local a; read -r -p "$1 Escribe '$STACK' para confirmar: " a; [ "$a" = "$STACK" ] || die "cancelado"; }

cmd=${1:-}
[ $# -gt 0 ] && shift
case $cmd in
  up)
    init; need curl; load_secrets
    ensure_bucket
    write_config
    build_release
    existed=0; stack_exists && existed=1
    aws cloudformation deploy --stack-name "$STACK" --template-file "$HERE/sgia-stack.yaml" \
      --parameter-overrides "Bucket=$BUCKET" ${SGIA_KEY_NAME:+"KeyName=$SGIA_KEY_NAME"} --no-fail-on-empty-changeset
    sync_db_record
    duckdns_update
    [ "$existed" = 1 ] && refresh_instances
    echo "Listo. La primera vez las instancias y el certificado tardan ~15 min: https://$SGIA_DOMAIN"
    ;;
  deploy)
    init; load_secrets
    write_config
    build_release
    refresh_instances
    ;;
  status)
    init
    aws autoscaling describe-auto-scaling-groups --auto-scaling-group-names "$(out WebAsg)" "$(out ApiAsg)" \
      --query 'AutoScalingGroups[].Instances[].[InstanceId,AvailabilityZone,LifecycleState,HealthStatus]' --output table
    echo "Primario de BD: $(db_role) ($(instance_of db-primary))"
    echo "Últimos respaldos:"; aws s3 ls "s3://$BUCKET/backups/db/" | tail -3
    echo "Respaldos fallidos:"; aws s3 ls "s3://$BUCKET/backups/status/" | tail -3 || true
    echo "Última prueba de restauración:"; aws s3 ls "s3://$BUCKET/restore-tests/" | tail -1 || true
    echo "Alertas de disco, RAM o salud (últimas):"; aws s3 ls "s3://$BUCKET/alerts/" --recursive | tail -5 || true
    ;;
  ssh) init; remote "${1:?destino}" "${@:2}" ;;
  backup-now) init; remote db-primary sudo /opt/sgia/sgia-backup.sh ;;
  restore-test) init; remote db-primary sudo /opt/sgia/sgia-restore-test.sh --force ;;
  db-failover)
    init
    confirm "Promueve la réplica y APAGA la primaria actual ($(instance_of db-primary))."
    old=$(instance_of db-primary)
    remote db-standby "sudo -u postgres psql -tAc 'select pg_promote()'"
    aws ec2 stop-instances --instance-ids "$old" >/dev/null   # evita dos primarias (split brain)
    if [ "$(db_role)" = standby ]; then printf primary | s3put config/db-role; else printf standby | s3put config/db-role; fi
    sync_db_record
    echo "Failover hecho: la API usa la nueva primaria en ~30 s. Reconstruye la réplica (README, «Después de un failover»)."
    ;;
  down)
    init
    confirm "Borra red, balanceadores e instancias (la BD incluida). El bucket $BUCKET con respaldos se conserva."
    remote db-primary sudo /opt/sgia/sgia-backup.sh || echo "AVISO: no se pudo hacer el respaldo final"
    sync_db_record DELETE || true   # la zona privada no se borra con registros propios
    aws cloudformation delete-stack --stack-name "$STACK"
    aws cloudformation wait stack-delete-complete --stack-name "$STACK"
    aws s3 rm "s3://$BUCKET/config/db-role" --only-show-errors || true
    echo "Stack borrado."
    ;;
  *) sed -n '2,12p' "$0" | sed 's/^# \{0,1\}//'; exit 1 ;;
esac
