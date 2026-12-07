#!/usr/bin/env bash
# EC2 generadora de carga (temporal): instala k6, revisa TLS, corre el escenario y sube el resultado a S3.
# Lo lanza `sgia-aws.sh perf-test`: runner.sh BUCKET ESCENARIO PREFIJO_S3. La instancia se termina al salir.
set -euo pipefail
BUCKET=$1 SCENARIO=$2 PREFIX=$3
# shortcut: versión fija de k6 sin verificar su checksum; fijar el sha256 si la prueba pasa a CI.
K6_VERSION=${K6_VERSION:-v1.0.0}

cd "$(mktemp -d)"
aws s3 cp "s3://$BUCKET/ops/perf/" . --recursive --only-show-errors
aws s3 cp "s3://$BUCKET/config/perf.env" perf.env --only-show-errors
set -a; . ./perf.env; set +a   # BASE_URL, PERF_EMAIL, PERF_PASSWORD
host=${BASE_URL#https://}

curl -fsSL "https://github.com/grafana/k6/releases/download/$K6_VERSION/k6-$K6_VERSION-linux-amd64.tar.gz" \
  | tar -xz --strip-components=1 -C /usr/local/bin "k6-$K6_VERSION-linux-amd64/k6"

# Calidad TLS: 1.2 se acepta y 1.1 se rechaza (SECLEVEL=0 para que el rechazo sea del servidor y no de este cliente).
tls=OK
openssl s_client -connect "$host:443" -servername "$host" -tls1_2 </dev/null >/dev/null 2>&1 || tls=FALLA
if openssl s_client -connect "$host:443" -servername "$host" -tls1_1 -cipher 'DEFAULT@SECLEVEL=0' </dev/null >/dev/null 2>&1; then
  tls=FALLA
fi

start=$(date -u +%FT%TZ)
k6_exit=0
SCENARIO=$SCENARIO k6 run -q --summary-export summary.json sgia-k6.js > k6.txt 2>&1 || k6_exit=$?
printf 'start=%s\nend=%s\nk6_exit=%s\ntls=%s\n' "$start" "$(date -u +%FT%TZ)" "$k6_exit" "$tls" > result.env

for f in summary.json k6.txt result.env; do
  if [ -f "$f" ]; then aws s3 cp "$f" "s3://$BUCKET/$PREFIX/$f" --only-show-errors; fi
done
