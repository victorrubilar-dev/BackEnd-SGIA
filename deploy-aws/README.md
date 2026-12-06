# Despliegue de SGIA en AWS (Learner Lab)

`sgia-aws.sh` levanta SGIA con dominio y HTTPS, red con subredes públicas y privadas, balanceadores con instancias de recuperación, BD primaria con réplica y respaldos diarios en S3 con prueba de restauración mensual. Infraestructura: `sgia-stack.yaml` (CloudFormation). Scripts de las instancias: `ops/`.

## Arquitectura

```
Internet ──443/80──> NLB público (2 IP elásticas, subredes públicas A/B)
                       │  (TCP; el TLS termina en nginx)
                       ▼
          Web: autoescalado 2–4 × t3.micro (subredes privadas de aplicación A/B)
          nginx: SPA React + HTTPS (Let's Encrypt) + cabeceras/CSP; /api → ALB interno
                       │
                       ▼
          ALB interno ──> API: autoescalado 2–4 × t3.small (privadas de aplicación A/B)
                          Laravel + PHP-FPM, cola, planificador (onOneServer), Tesseract, Textract (rol)
                       │                        │
          db.sgia.internal:5432 (SSL)          EFS cifrado: adjuntos compartidos
                       ▼
          PostgreSQL 16 primario (datos A) ──streaming──> réplica (datos B)
          cron: respaldo 23:50, restauración 1er domingo 03:00, VACUUM, certificado
          (web, API y BD: alerta de disco/RAM cada 5 min → S3 alerts/)
                       │
                       ▼
          S3 privado (versiones, cifrado): releases/, config/, backups/ (30 días), restore-tests/ (1 año)
```

| Capa | Subred | Acepta solo |
|---|---|---|
| NLB | pública 10.20.0–1.0/24 | 80 y 443 desde internet |
| Web | privada 10.20.10–11.0/24 | 80/443 desde el NLB |
| ALB interno | privada de aplicación | 80 desde web |
| API | privada de aplicación | 80 desde el ALB |
| PostgreSQL | privada de datos 10.20.20–21.0/24 + ACL | 5432 (`hostssl`) desde la API; replicación entre nodos |
| EFS | privada de datos | 2049 desde API y BD |

Ninguna instancia tiene IP pública. El SSH de administración pasa por EC2 Instance Connect Endpoint, con la llave `vockey` del laboratorio. Las instancias salen a internet por un NAT, y S3 se alcanza por un endpoint de la VPC.

## Requisitos (en tu equipo)

- AWS CLI v2 con las credenciales de **AWS Details** del Learner Lab en `~/.aws/credentials`. Vencen en unas 4 horas: cópialas de nuevo en cada sesión.
- `php`, `composer`, `pnpm`, `git` y `curl` (los mismos del desarrollo).
- La llave del laboratorio (**AWS Details → Download PEM**) en `~/.ssh/labsuser.pem` con `chmod 400`.
- Un subdominio en [duckdns.org](https://www.duckdns.org) y su token.

## Primer despliegue

```sh
cd BackEnd-SGIA/deploy-aws
SGIA_DOMAIN=sgia-inacap.duckdns.org DUCKDNS_TOKEN=xxxx LE_EMAIL=tu@correo.cl \
SEED_ADMIN_PASSWORD='ClaveSegura2026' ./sgia-aws.sh up
```

La primera vez genera `~/.config/sgia-aws/secrets.env` con la clave de la app, las de la BD y la de cifrado de respaldos. **Copia ese archivo a un lugar seguro**: sin `BACKUP_KEY` los respaldos no se pueden abrir.

Tarda unos 15 minutos: el stack, la instalación de paquetes, la réplica y el certificado. Mientras no hay certificado, el sitio responde 503, nunca el login por HTTP. Con `./sgia-aws.sh status` ves el avance.

Al correr el script aceptas los términos de Let's Encrypt (`certbot --agree-tos`) para tu dominio.

Correo real: crea `~/.config/sgia-aws/api.extra.env` con `MAIL_MAILER=smtp`, `MAIL_HOST`, `MAIL_PORT`, `MAIL_USERNAME`, `MAIL_PASSWORD` y `MAIL_FROM_ADDRESS`, y ejecuta `./sgia-aws.sh deploy`. Sin ese archivo queda `MAIL_MAILER=log`.

## Operación

| Comando | Qué hace |
|---|---|
| `deploy` | Compila HEAD de ambos repos (lo que no está commiteado no viaja), lo sube y reemplaza las instancias de a una (50 % siempre en servicio). Las migraciones corren en el arranque de la API, de a una instancia |
| `status` | Salud de instancias, primario vigente, últimos respaldos, fallas y última prueba de restauración |
| `ssh db-primary` / `ssh i-…` | Entrar a una instancia |
| `backup-now` / `restore-test` | Respaldo o prueba de restauración inmediata |
| `db-failover` | Promueve la réplica, apaga la primaria y mueve `db.sgia.internal` (TTL 30 s) |
| `down` | Respaldo final y borrado del stack; el bucket con respaldos se conserva |

Logs: `/var/log/sgia-bootstrap.log` (arranque), `/var/www/sgia/storage/logs/laravel.log` (API), `/var/log/sgia-backup.log`, `/var/log/sgia-restore-test.log` y `/var/log/sgia-cert.log` (BD); `/var/log/sgia-alert.log` en todas.

## Respaldos (SLA-03, RPO 24 h)

- **Diario a las 23:50 hora de Chile** (la instancia está en `America/Santiago`, así el horario de verano no lo corre). `pg_dump -Fc` de la base y `tar` de los adjuntos, cifrados con **AES-256** (`openssl -pbkdf2`) antes de salir de la instancia, a `s3://sgia-<cuenta>-us-east-1/backups/`. Si falla, queda `backups/status/FALLA-<fecha>.txt`.
- **Retención de 30 días** por ciclo de vida del bucket (`lifecycle.json`).
- **Prueba de restauración el primer domingo del mes a las 03:00** (ventana de mantención). Restaura el último respaldo en `sgia_restore_test` y compara las tablas restauradas con las del respaldo. También revisa que haya usuarios y migraciones, abre el tar de adjuntos y mide la duración (evidencia de RTO). El informe queda en `restore-tests/AAAA-MM-DD-OK.txt` o `-FALLA.txt` por un año.
- Autoprueba local de ambos scripts (S3 simulado): `PGPASSWORD=… ./test-ops.sh`.

Restaurar en producción (pérdida de la base):

```sh
aws s3 cp s3://<bucket>/backups/db/sgia-<fecha>.dump.enc - \
  | openssl enc -d -aes-256-cbc -pbkdf2 -iter 200000 -pass file:/etc/sgia/backup.key \
  | sudo -u postgres pg_restore --clean --if-exists --no-owner -d sgia
```

## Alertas (disco, RAM y salud)

`ops/sgia-alert.sh` corre cada 5 minutos en las instancias web, API y BD. Si el disco raíz supera el 80 %, la RAM el 85 % o, en la API, `GET /api/health` no responde 200 (BD o almacenamiento caídos), deja `s3://<bucket>/alerts/<fecha>/<instancia>.txt` con la última lectura del día. `./sgia-aws.sh status` muestra las últimas cinco; el ciclo de vida las borra a los 30 días. No envía correo: hay que mirar `status`.

Las instancias de BD solo toman el cron al crearse: en un stack ya levantado, entra con `ssh db-primary` / `ssh db-standby` y copia la línea de `/etc/cron.d/sgia-alert` de `ops/bootstrap-db.sh` (web y API lo toman en el siguiente `deploy`).

## Después de un failover

La antigua primaria queda apagada. Para tener réplica otra vez, enciéndela y conviértela en réplica de la nueva:

```sh
sudo systemctl stop postgresql
sudo rm -rf /var/lib/postgresql/16/main
echo "*:*:*:replicator:<REPL_PASSWORD>" | sudo -u postgres tee /var/lib/postgresql/.pgpass >/dev/null
sudo chmod 600 /var/lib/postgresql/.pgpass
sudo -u postgres pg_basebackup -d "host=<IP nueva primaria> user=replicator sslmode=require" \
  -D /var/lib/postgresql/16/main -R -X stream -c fast
sudo systemctl start postgresql
```

La IP de la nueva primaria sale en `./sgia-aws.sh status`, y `REPL_PASSWORD` está en tu `secrets.env`.

## Límites conocidos

- **Costo**: el NAT, los dos balanceadores y las IP elásticas cobran aunque el laboratorio apague las instancias. Son unos 2 USD diarios, unos 60 USD al mes. Ejecuta `down` cuando no lo uses.
- **Réplica asíncrona**: el RPO real ante la caída del primario son segundos, no 0. Con `synchronous_commit` sería 0, pero la escritura se detendría si cae la réplica.
- **Failover manual** (`db-failover`), como dice el informe. RTO de unos minutos más la reconstrucción de la réplica.
- **DuckDNS** apunta a una de las dos IP del NLB: si cae ese nodo del NLB (zona A), el dominio no responde aunque las instancias de la zona B sigan bien.
- **Un solo NAT** (zona A): si cae, las instancias no instalan paquetes ni llaman a Textract o al correo, pero el sitio sigue sirviendo.
- **SSL a la BD** con `sslmode=require`: el tráfico va cifrado, pero no se verifica el certificado (autofirmado de Ubuntu).
- **Alertas sin aviso activo**: las de disco, RAM y salud, y las fallas de respaldo o restauración, quedan en S3 y se ven con `status`; no hay correo, CloudWatch ni SNS.
- **Por verificar en AWS**: que el Learner Lab permita EC2 Instance Connect Endpoint, EFS, zonas privadas de Route 53 y que `LabRole` cubra Textract. La CSP de nginx también hay que probarla en el navegador.
