#!/usr/bin/env bash
# Prueba de restauración (cron domingos 03:00; sigue solo el primer domingo del mes, o siempre con --force).
# Descarga el último respaldo, lo restaura en la base temporal sgia_restore_test, compara tablas y filas
# clave, revisa el tar de adjuntos, borra la base temporal y deja el informe en s3://$BUCKET/restore-tests/ y por correo.
set -euo pipefail
. "${SGIA_OPS_ENV:-/etc/sgia/ops.env}"
KEY=${SGIA_BACKUP_KEY:-/etc/sgia/backup.key}
PG=${SGIA_PG-runuser -u postgres --}
DB=${SGIA_DB:-sgia}
TEST_DB=sgia_restore_test

if [ "${1-}" != --force ] && [ "$(date +%-d)" -gt 7 ]; then exit 0; fi
[ "$($PG psql -d "$DB" -tAc 'select pg_is_in_recovery()')" = f ] || { echo "réplica: la prueba la hace el primario"; exit 0; }

dec() { openssl enc -d -aes-256-cbc -pbkdf2 -iter 200000 -pass "file:$KEY"; }
latest() { aws s3 ls "s3://$BUCKET/backups/$1/" | awk '{print $4}' | sort | tail -1; }

tmp=$(mktemp -d)
start=$(date +%s)
result=FALLA dump='' files='' expected='?' restored='?' users='?' migrations='?' entries='?'
finish() {
  local code=$?
  [ "$code" -eq 0 ] && [ "$result" = OK ] || result=FALLA
  $PG dropdb --if-exists "$TEST_DB" || true
  cat > "$tmp/informe.txt" <<EOF
Prueba de restauración SGIA
Fecha: $(date -Is)
Respaldo de la base: ${dump:-no encontrado}
Respaldo de adjuntos: ${files:-no encontrado} ($entries entradas)
Tablas restauradas: $restored de $expected
Usuarios: $users
Migraciones: $migrations
Duración de la restauración: $(( $(date +%s) - start )) s
Resultado: $result
EOF
  cat "$tmp/informe.txt"
  aws s3 cp "$tmp/informe.txt" "s3://$BUCKET/restore-tests/$(date +%F)-$result.txt" || true
  "$(dirname "$0")/sgia-mail.sh" "Prueba de restauración: $result" < "$tmp/informe.txt" || true
  rm -rf "$tmp"
  [ "$result" = OK ] || exit 1
}
trap finish EXIT

dump=$(latest db)
files=$(latest files)
[ -n "$dump" ] && [ -n "$files" ]

aws s3 cp "s3://$BUCKET/backups/db/$dump" - | dec > "$tmp/sgia.dump"
$PG dropdb --if-exists "$TEST_DB"
$PG createdb "$TEST_DB"
$PG pg_restore --no-owner --no-acl --exit-on-error -d "$TEST_DB" < "$tmp/sgia.dump"

expected=$(pg_restore -l "$tmp/sgia.dump" | grep -c ' TABLE DATA public ')
restored=$($PG psql -d "$TEST_DB" -tAc "select count(*) from pg_tables where schemaname = 'public'")
users=$($PG psql -d "$TEST_DB" -tAc 'select count(*) from users')
migrations=$($PG psql -d "$TEST_DB" -tAc 'select count(*) from migrations')
entries=$(aws s3 cp "s3://$BUCKET/backups/files/$files" - | dec | tar -tzf - | wc -l)

[ "$restored" = "$expected" ] && [ "$users" -gt 0 ] && [ "$migrations" -gt 0 ] && [ "$entries" -gt 0 ]
result=OK
