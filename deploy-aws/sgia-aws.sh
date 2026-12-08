#!/usr/bin/env bash
# Despliegue de SGIA en AWS Academy Learner Lab (us-east-1). Manual: deploy-aws/README.md.
#
#   ./sgia-aws.sh up              crea o actualiza todo (bucket, red, balanceadores, instancias, DNS, HTTPS)
#   ./sgia-aws.sh deploy          respalda la BD, compila y publica una versión nueva (reemplazo gradual, sin corte)
#   ./sgia-aws.sh rollback [rel]  vuelve a la versión anterior (o a la indicada) sin recompilar
#   ./sgia-aws.sh status          estado de instancias, último respaldo y última prueba de restauración
#   ./sgia-aws.sh ssh <destino>   comando o sesión por SSM en db-primary, db-standby o un id i-...
#   ./sgia-aws.sh backup-now      respaldo inmediato
#   ./sgia-aws.sh restore-test    prueba de restauración inmediata
#   ./sgia-aws.sh db-failover     promueve la réplica a primaria y apaga la primaria actual
#   ./sgia-aws.sh perf-test <esc> prueba de rendimiento y calidad desde una EC2 temporal: smoke, carga, estres u ocr
#   ./sgia-aws.sh down            borra el stack (el bucket con respaldos se conserva)
set -euo pipefail

HERE=$(cd "$(dirname "$0")" && pwd)
BACKEND_DIR=$(cd "$HERE/.." && pwd)
FRONTEND_DIR=${FRONTEND_DIR:-$BACKEND_DIR/../FrondEnd-SGIA}
export AWS_DEFAULT_REGION=${AWS_REGION:-us-east-1}
STACK=${SGIA_STACK:-sgia}
CONFIG_DIR=${SGIA_CONFIG_DIR:-$HOME/.config/sgia-aws}
SECRETS=$CONFIG_DIR/secrets.env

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
  # Respaldos y secretos solo viajan por TLS.
  aws s3api put-bucket-policy --bucket "$BUCKET" --policy "{\"Version\":\"2012-10-17\",\"Statement\":[{\"Sid\":\"SoloTLS\",\"Effect\":\"Deny\",\"Principal\":\"*\",\"Action\":\"s3:*\",\"Resource\":[\"arn:aws:s3:::$BUCKET\",\"arn:aws:s3:::$BUCKET/*\"],\"Condition\":{\"Bool\":{\"aws:SecureTransport\":\"false\"}}}]}"
}

# Datos SMTP de api.extra.env (Brevo) + destinatario de los avisos de operación. Vacío si no hay correo configurado.
mail_env() {
  local extra=$CONFIG_DIR/api.extra.env
  grep -q '^MAIL_HOST=' "$extra" 2>/dev/null || return 0
  grep -E '^MAIL_(HOST|PORT|USERNAME|PASSWORD|FROM_ADDRESS)=' "$extra"
  echo "ALERT_EMAIL=${ALERT_EMAIL:-$LE_EMAIL}"
}

# .env de Laravel y configuración de los nodos de BD, en S3 privado (las instancias los leen al arrancar).
# Correo: agrega MAIL_MAILER, MAIL_HOST, etc. en ~/.config/sgia-aws/api.extra.env (sin eso, MAIL_MAILER=log). Los
# mismos datos van a config/mail.env para los avisos de operación de las instancias (ops/sgia-mail.sh).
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
  if [ -n "$(mail_env)" ]; then
    mail_env | s3put config/mail.env
  else
    aws s3 rm "s3://$BUCKET/config/mail.env" --only-show-errors
  fi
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
  # Tag local en ambos repos: la versión estable a la que vuelve un rollback (git checkout deploy-<rel>).
  for d in "$BACKEND_DIR" "$FRONTEND_DIR"; do git -C "$d" tag "deploy-$rel" || echo "AVISO: sin tag en $d"; done
  echo "Versión publicada: $rel (tag deploy-$rel)"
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

# Reemplazo gradual, de a una instancia: el Learner Lab niega autoscaling:StartInstanceRefresh. Termina una instancia
# dentro de su grupo (que lanza otra con la versión vigente de config/release) y espera a que el balanceador vea sanas
# tantas como pide el grupo antes de seguir: siempre queda al menos una sirviendo.
refresh_instances() {
  local asg tg want id healthy i
  for asg in "$(out WebAsg)" "$(out ApiAsg)"; do
    tg=$(aws autoscaling describe-auto-scaling-groups --auto-scaling-group-names "$asg" --query 'AutoScalingGroups[0].TargetGroupARNs[0]' --output text)
    want=$(aws autoscaling describe-auto-scaling-groups --auto-scaling-group-names "$asg" --query 'AutoScalingGroups[0].DesiredCapacity' --output text)
    for id in $(aws autoscaling describe-auto-scaling-groups --auto-scaling-group-names "$asg" --query 'AutoScalingGroups[0].Instances[].InstanceId' --output text); do
      echo "Reemplazando $id ($asg)…"
      aws autoscaling terminate-instance-in-auto-scaling-group --instance-id "$id" --no-should-decrement-desired-capacity >/dev/null
      for i in $(seq 90); do   # hasta 30 min: la API instala paquetes y migra al arrancar
        sleep 20
        healthy=$(aws elbv2 describe-target-health --target-group-arn "$tg" \
          --query "length(TargetHealthDescriptions[?TargetHealth.State=='healthy' && Target.Id!='$id'])" --output text)
        [ "$healthy" -ge "$want" ] && break
        [ "$i" = 90 ] && die "la instancia nueva de $asg no quedó sana en 30 min (revisa /var/log/sgia-bootstrap.log)"
      done
      echo "  $healthy de $want sanas en $asg"
    done
  done
}

# Respaldo antes de publicar: las migraciones corren al arrancar las instancias nuevas (Reactivo 3).
predeploy_backup() {
  [ "${SGIA_SKIP_BACKUP:-0}" = 1 ] && { echo "AVISO: sin respaldo previo (SGIA_SKIP_BACKUP=1)"; return; }
  remote db-primary sudo /opt/sgia/sgia-backup.sh \
    || die "no se pudo respaldar la BD antes de desplegar (SGIA_SKIP_BACKUP=1 para seguir sin respaldo)"
}

instance_of() {
  case $1 in
    db-primary) if [ "$(db_role)" = standby ]; then out DbStandbyId; else out DbPrimaryId; fi ;;
    db-standby) if [ "$(db_role)" = standby ]; then out DbPrimaryId; else out DbStandbyId; fi ;;
    i-*) echo "$1" ;;
    *) die "destino desconocido: $1 (db-primary, db-standby o i-...)" ;;
  esac
}

# Comando como root en una instancia por SSM Run Command: el Learner Lab niega ec2-instance-connect:OpenTunnel.
# Sin comando abre una sesión interactiva (aws ssm start-session, requiere el session-manager-plugin local).
remote() {
  local id cid status
  id=$(instance_of "$1"); shift
  if [ $# -eq 0 ]; then
    command -v session-manager-plugin >/dev/null || die "instala el session-manager-plugin de AWS para una sesión interactiva"
    aws ssm start-session --target "$id"
    return
  fi
  cid=$(aws ssm send-command --instance-ids "$id" --document-name AWS-RunShellScript \
    --parameters "$(php -r 'echo json_encode(["commands" => [implode(" ", array_slice($argv, 1))]]);' -- "$@")" \
    --query Command.CommandId --output text)
  while :; do
    sleep 3
    status=$(aws ssm get-command-invocation --command-id "$cid" --instance-id "$id" --query Status --output text 2>/dev/null || echo Pending)
    case $status in Pending|InProgress|Delayed) ;; *) break ;; esac
  done
  aws ssm get-command-invocation --command-id "$cid" --instance-id "$id" --query StandardOutputContent --output text
  aws ssm get-command-invocation --command-id "$cid" --instance-id "$id" --query StandardErrorContent --output text >&2
  [ "$status" = Success ] || { echo "ERROR: el comando terminó en $status en $id" >&2; return 1; }
}

# Prueba de rendimiento y calidad (PLAN-AWS.md §4): una EC2 temporal en la subred pública corre k6 contra el dominio
# (el mismo camino que un usuario), sube el resultado a S3 y se termina sola. Luego suma CloudWatch y el autoescalado.
# Usuario: PERF_EMAIL / PERF_PASSWORD (por defecto admin@sgia.cl; préstamos y ocr piden DIR-01 o PAN-01 / DIR-01).
perf_test() {
  local scenario=$1 ts prefix id tmp alb api5xx verdict start end k6_exit tls
  [[ $scenario =~ ^(smoke|carga|estres|ocr)$ ]] || die "escenario desconocido: $scenario (smoke, carga, estres u ocr)"
  ts=$(date +%Y%m%d-%H%M%S)-$scenario
  prefix=perf-tests/$ts
  tmp=$(mktemp -d)
  trap 'rm -rf "${tmp:-}"; trap - RETURN' RETURN

  aws s3 cp "$HERE/ops/perf/" "s3://$BUCKET/ops/perf/" --recursive --only-show-errors
  if [ "$scenario" = ocr ]; then
    for f in prueba1 prueba2 prueba3; do
      aws s3 cp "$BACKEND_DIR/pruebas-facturas/$f.jpeg" "s3://$BUCKET/ops/perf/$f.jpeg" --only-show-errors
    done
  fi
  printf 'BASE_URL=https://%s\nPERF_EMAIL=%s\nPERF_PASSWORD=%s\n' \
    "$SGIA_DOMAIN" "${PERF_EMAIL:-admin@sgia.cl}" "${PERF_PASSWORD:-$SEED_ADMIN_PASSWORD}" | s3put config/perf.env

  cat > "$tmp/user-data" <<EOF
#!/bin/bash
shutdown -h +90   # tope: se termina aunque la prueba se cuelgue
export PATH=\$PATH:/snap/bin AWS_DEFAULT_REGION=$AWS_DEFAULT_REGION
until snap install aws-cli --classic; do sleep 10; done
until aws s3 cp s3://$BUCKET/ops/perf/runner.sh /root/runner.sh; do sleep 15; done
bash /root/runner.sh $BUCKET $scenario $prefix > /var/log/sgia-perf.log 2>&1
aws s3 cp /var/log/sgia-perf.log s3://$BUCKET/$prefix/runner.log
shutdown -h now
EOF
  id=$(aws ec2 run-instances \
    --image-id resolve:ssm:/aws/service/canonical/ubuntu/server/24.04/stable/current/amd64/hvm/ebs-gp3/ami-id \
    --instance-type "${PERF_INSTANCE_TYPE:-t3.small}" --iam-instance-profile "Name=${SGIA_INSTANCE_PROFILE:-LabInstanceProfile}" \
    --network-interfaces "DeviceIndex=0,SubnetId=$(out PublicSubnetA),Groups=$(out PerfSg),AssociatePublicIpAddress=true" \
    --instance-initiated-shutdown-behavior terminate --metadata-options HttpTokens=required \
    --tag-specifications 'ResourceType=instance,Tags=[{Key=Name,Value=sgia-perf}]' \
    --user-data "file://$tmp/user-data" --query 'Instances[0].InstanceId' --output text)
  echo "Generador $id corriendo «$scenario» (s3://$BUCKET/$prefix/). Se termina solo; esperando…"
  until [ "$(aws ec2 describe-instances --instance-ids "$id" --query 'Reservations[0].Instances[0].State.Name' --output text)" = terminated ]; do
    sleep 30; printf .
  done
  echo
  aws s3 cp "s3://$BUCKET/$prefix/result.env" "$tmp/result.env" --only-show-errors \
    || die "el generador no dejó resultado: revisa s3://$BUCKET/$prefix/runner.log"
  start=$(sed -n 's/^start=//p' "$tmp/result.env") end=$(sed -n 's/^end=//p' "$tmp/result.env")
  k6_exit=$(sed -n 's/^k6_exit=//p' "$tmp/result.env") tls=$(sed -n 's/^tls=//p' "$tmp/result.env")
  echo "Esperando 3 min a que CloudWatch publique las métricas de la ventana…"
  sleep 180

  # cw ESPACIO MÉTRICA ESTADÍSTICA PERÍODO DIMENSIÓN...: máximo (o suma, o mínimo) de la ventana de la prueba.
  cw() {
    local ns=$1 metric=$2 stat=$3 period=$4 q
    shift 4
    case $stat in
      p95) q='max(Datapoints[].ExtendedStatistics.p95)'; set -- --extended-statistics p95 --dimensions "$@" ;;
      Sum) q='sum(Datapoints[].Sum)'; set -- --statistics Sum --dimensions "$@" ;;
      Minimum) q='min(Datapoints[].Minimum)'; set -- --statistics Minimum --dimensions "$@" ;;
      *) q="max(Datapoints[].$stat)"; set -- --statistics "$stat" --dimensions "$@" ;;
    esac
    aws cloudwatch get-metric-statistics --namespace "$ns" --metric-name "$metric" --start-time "$start" \
      --end-time "$(date -u +%FT%TZ)" --period "$period" "$@" --query "$q" --output text
  }
  alb="Name=LoadBalancer,Value=$(out AlbFullName)"
  api5xx=$(cw AWS/ApplicationELB HTTPCode_Target_5XX_Count Sum 60 "$alb")
  verdict=OK
  [ "$k6_exit" = 0 ] && [ "$tls" = OK ] || verdict=FALLA
  # En estrés los 5XX son parte de buscar el punto de quiebre: se informan, no reprueban.
  [ "$scenario" = estres ] || [ "${api5xx%.*}" = 0 ] || verdict=FALLA
  {
    echo "Prueba de rendimiento y calidad SGIA: $scenario"
    echo "Ventana (UTC): $start a $end · generador $id"
    echo "k6 (umbrales y checks): $([ "$k6_exit" = 0 ] && echo OK || echo "FALLA, código $k6_exit")"
    echo "TLS 1.2 aceptado y 1.1 rechazado: $tls"
    echo
    echo "CloudWatch, ALB interno de la API:"
    echo "  Peticiones: $(cw AWS/ApplicationELB RequestCount Sum 60 "$alb")"
    echo "  Tiempo de respuesta p95 máximo por minuto (s): $(cw AWS/ApplicationELB TargetResponseTime p95 60 "$alb")"
    echo "  Errores 5XX de la API: $api5xx"
    echo "  Instancias de API sanas (mínimo): $(cw AWS/ApplicationELB HealthyHostCount Minimum 60 "$alb" "Name=TargetGroup,Value=$(out ApiTgFullName)")"
    echo "CPU máxima, promedio de 5 min (%):"
    echo "  API: $(cw AWS/EC2 CPUUtilization Average 300 "Name=AutoScalingGroupName,Value=$(out ApiAsg)")"
    echo "  Web: $(cw AWS/EC2 CPUUtilization Average 300 "Name=AutoScalingGroupName,Value=$(out WebAsg)")"
    echo "  BD primaria: $(cw AWS/EC2 CPUUtilization Average 300 "Name=InstanceId,Value=$(instance_of db-primary)")"
    echo "Autoescalado de la API durante la prueba:"
    aws autoscaling describe-scaling-activities --auto-scaling-group-name "$(out ApiAsg)" --max-items 20 \
      --query 'Activities[].[StartTime,StatusCode,Description]' --output text | awk -v s="$start" '$1 >= s' || true
    echo
    echo "Resumen de k6:"
    aws s3 cp "s3://$BUCKET/$prefix/k6.txt" - 2>/dev/null || echo "(sin k6.txt)"
    echo
    echo "Resultado: $verdict"
  } > "$tmp/informe.txt"
  aws s3 cp "$tmp/informe.txt" "s3://$BUCKET/$prefix/informe.txt" --only-show-errors
  cat "$tmp/informe.txt"
  if [ -n "$(mail_env)" ]; then
    (umask 077; mail_env > "$tmp/mail.env")
    SGIA_MAIL_ENV=$tmp/mail.env "$HERE/ops/sgia-mail.sh" "Prueba $scenario: $verdict" < "$tmp/informe.txt" \
      || echo "AVISO: no se pudo enviar el informe por correo"
  fi
  [ "$verdict" = OK ]
}

confirm() { local a; read -r -p "$1 Escribe '$STACK' para confirmar: " a; [ "$a" = "$STACK" ] || die "cancelado"; }

cmd=${1:-}
[ $# -gt 0 ] && shift
case $cmd in
  up)
    init; need curl; load_secrets
    ensure_bucket
    write_config
    existed=0; stack_exists && existed=1
    [ "$existed" = 1 ] && predeploy_backup
    build_release
    aws cloudformation deploy --stack-name "$STACK" --template-file "$HERE/sgia-stack.yaml" \
      --parameter-overrides "Bucket=$BUCKET" ${SGIA_KEY_NAME:+"KeyName=$SGIA_KEY_NAME"} --no-fail-on-empty-changeset
    sync_db_record
    duckdns_update
    [ "$existed" = 1 ] && refresh_instances
    echo "Listo. La primera vez las instancias y el certificado tardan ~15 min: https://$SGIA_DOMAIN"
    ;;
  deploy)
    init; load_secrets
    predeploy_backup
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
  rollback)
    init
    cur=$(aws s3 cp "s3://$BUCKET/config/release" -)
    target=${1:-$(aws s3 ls "s3://$BUCKET/releases/" | awk '{print $2}' | tr -d / | sort | awk -v c="$cur" '$0 == c {print p; exit} {p = $0}')}
    [ -n "$target" ] && [ "$target" != "$cur" ] || die "no hay versión anterior a $cur (indica una: aws s3 ls s3://$BUCKET/releases/)"
    aws s3 ls "s3://$BUCKET/releases/$target/backend.tar.gz" >/dev/null || die "no existe la versión $target"
    confirm "Vuelve de $cur a $target. Las migraciones NO se revierten: si dañaron datos, restaura el respaldo previo al deploy (README)."
    printf '%s' "$target" | s3put config/release
    refresh_instances
    echo "Rollback a $target listo; código fuente en el tag deploy-$target."
    ;;
  perf-test) init; load_secrets; perf_test "${1:-smoke}" ;;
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
  *) sed -n '2,13p' "$0" | sed 's/^# \{0,1\}//'; exit 1 ;;
esac
