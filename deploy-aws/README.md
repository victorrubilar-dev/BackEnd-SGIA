# Despliegue de SGIA en AWS (Learner Lab)

`sgia-aws.sh` levanta SGIA con dominio y HTTPS, red con subredes públicas y privadas, balanceadores con instancias de recuperación, BD primaria con réplica, respaldos diarios en S3 con prueba de restauración mensual, avisos por correo (Brevo), rollback y pruebas de rendimiento y calidad. Plan completo: `../../PLAN-AWS.md` (fuera de los repos). Infraestructura: `sgia-stack.yaml` (CloudFormation). Scripts de las instancias: `ops/`.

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
          (web, API y BD: alerta de disco/RAM cada 5 min → S3 alerts/ y correo por Brevo)
                       │
                       ▼
          S3 privado (versiones, cifrado, solo TLS): releases/, config/, backups/ (30 días), restore-tests/ y perf-tests/ (1 año)
```

| Capa | Subred | Acepta solo |
|---|---|---|
| NLB | pública 10.20.0–1.0/24 | 80 y 443 desde internet |
| Web | privada 10.20.10–11.0/24 | 80/443 desde el NLB |
| ALB interno | privada de aplicación | 80 desde web |
| API | privada de aplicación | 80 desde el ALB |
| PostgreSQL | privada de datos 10.20.20–21.0/24 + ACL | 5432 (`hostssl`) desde la API; replicación entre nodos |
| EFS | privada de datos | 2049 desde API y BD |

Ninguna instancia tiene IP pública. La administración va por **SSM Run Command** (`sgia-aws.sh ssh`, `backup-now`, `restore-test`, `db-failover`): el Learner Lab niega `ec2-instance-connect:OpenTunnel` (probado el 2026-12-07), así que el EC2 Instance Connect Endpoint del stack queda sin uso. Las instancias salen a internet por un NAT, y S3 se alcanza por un endpoint de la VPC.

## Requisitos (en tu equipo)

- AWS CLI v2 con las credenciales de **AWS Details** del Learner Lab en `~/.aws/credentials`. Vencen en unas 4 horas: cópialas de nuevo en cada sesión.
- `php`, `composer`, `pnpm`, `git` y `curl` (los mismos del desarrollo).
- Para una sesión interactiva (`./sgia-aws.sh ssh db-primary` sin comando), el [session-manager-plugin](https://docs.aws.amazon.com/systems-manager/latest/userguide/session-manager-working-with-install-plugin.html) de AWS. Los comandos sueltos no lo necesitan.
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

## Datos de demostración (defensa)

En producción solo se siembran los catálogos base y `admin@sgia.cl`; `DemoSeeder` se niega a correr con `APP_ENV=production`. Para el sitio de la defensa se siembra a mano, una vez, desde una instancia de la API (`./sgia-aws.sh status` da los id):

```sh
./sgia-aws.sh ssh i-<api> "cd /var/www/sgia && sudo -u www-data php artisan config:clear && \
  E='env APP_ENV=demo QUEUE_CONNECTION=sync MAIL_MAILER=log BROADCAST_CONNECTION=log' && \
  sudo -u www-data \$E php artisan db:seed --force && \
  sudo -u www-data \$E php artisan db:seed --class=DemoSeeder --force; \
  sudo -u www-data php artisan config:cache"
```

- `APP_ENV=demo` solo en ese proceso: `DatabaseSeeder` crea `panol@sgia.cl`, el director (`SEED_DIRECTOR_*`, por defecto Victor Rubilar `davidrubilar0106@gmail.com`) y el docente (`SEED_TEACHER_*`, por defecto Alexis Salazar `alerrsi2005@gmail.com`) y `DemoSeeder` la Sede Temuco completa (unos 70 s).
- El correo y la cola van al log en ese proceso: la siembra pasa por los servicios reales (alertas de stock, préstamos, compras), que si no mandarían correos de verdad por Brevo a las direcciones de demostración.
- Todas las cuentas quedan con `SEED_ADMIN_PASSWORD` (en `~/.config/sgia-aws/secrets.env`): nadie sin esa clave entra. En la web, «Cambiar rol» la pide una vez al administrador (`FrondEnd-SGIA/docs/accesos-demo.md`).
- Con productos ya cargados, `DemoSeeder` solo vuelve a dejar los 4 insumos de la defensa bajo el stock mínimo (repetible antes de presentar).
- **Con la demo sembrada, agrega `MAIL_TO_ADDRESS=<tu correo>` (y, si quieres, `MAIL_TO_ALLOW=<casillas propias separadas por coma>`, que reciben directo) en `api.extra.env`**: todo correo de la app (reportes por suscripción, alertas de stock, recordatorios, solicitudes a proveedores) llega solo a esa casilla. Los proveedores de demostración tienen direcciones reales de empresas y las cuentas y estudiantes usan `@sgia.cl` e `@inacapmail.cl`: sin esa línea les escribiría de verdad. Si no la pones, deja `MAIL_MAILER=log`.

## Correo (Brevo)

Crea `~/.config/sgia-aws/api.extra.env` (`chmod 600`, nunca en el repo) y ejecuta `./sgia-aws.sh deploy`. Sin ese archivo queda `MAIL_MAILER=log` y no hay avisos por correo.

```ini
MAIL_MAILER=smtp
MAIL_HOST=smtp-relay.brevo.com
MAIL_PORT=587
MAIL_USERNAME=<usuario SMTP de Brevo>
MAIL_PASSWORD=<SMTP key de Brevo>
MAIL_FROM_ADDRESS=<remitente verificado en Brevo>
MAIL_FROM_NAME="SGIA INACAP Temuco"
```

Con el 587 y `MAIL_SCHEME` vacío, Laravel negocia STARTTLS solo. El remitente debe estar verificado en Brevo (**Senders**). Los mismos datos van a `config/mail.env` para los avisos de operación de las instancias (`ops/sgia-mail.sh`, por `curl` con STARTTLS y la clave en un netrc temporal), dirigidos a `ALERT_EMAIL` (por defecto `LE_EMAIL`; defínelo al correr `up` o `deploy` para cambiarlo).

## Operación

| Comando | Qué hace |
|---|---|
| `deploy` | Respalda la BD (snapshot previo a la migración; `SGIA_SKIP_BACKUP=1` lo salta), compila HEAD de ambos repos (lo que no está commiteado no viaja), lo sube, etiqueta ambos repos con `deploy-<versión>` (tag local, súbelo con `git push --tags` si quieres) y reemplaza las instancias de a una: termina una dentro de su grupo y espera a que el balanceador vea sana a la nueva antes de seguir (el Learner Lab niega `StartInstanceRefresh`; unos 30 min en total). Las migraciones corren en el arranque de la API, de a una instancia |
| `rollback [versión]` | Vuelve a la versión anterior (o a la indicada, ver `aws s3 ls s3://<bucket>/releases/`) sin recompilar y reemplaza las instancias de a una. **No revierte migraciones**: si dañaron datos, restaura el respaldo que hizo `deploy` antes de publicar (sección Respaldos) |
| `perf-test smoke\|carga\|estres\|ocr` | Prueba de rendimiento y calidad desde una EC2 temporal (sección Pruebas) |
| `status` | Salud de instancias, primario vigente, últimos respaldos, fallas y última prueba de restauración |
| `ssh db-primary [comando]` / `ssh i-… [comando]` | Correr un comando como root por SSM (con su salida) o, sin comando, abrir una sesión |
| `backup-now` / `restore-test` | Respaldo o prueba de restauración inmediata |
| `db-failover` | Promueve la réplica, apaga la primaria y mueve `db.sgia.internal` (TTL 30 s) |
| `down` | Respaldo final y borrado del stack; el bucket con respaldos se conserva |

Logs: `/var/log/sgia-bootstrap.log` (arranque), `/var/www/sgia/storage/logs/laravel.log` (API), `/var/log/sgia-backup.log`, `/var/log/sgia-restore-test.log` y `/var/log/sgia-cert.log` (BD); `/var/log/sgia-alert.log` en todas.

## Respaldos (SLA-03, RPO 24 h)

- **Diario a las 23:50 hora de Chile** (la instancia está en `America/Santiago`, así el horario de verano no lo corre). `pg_dump -Fc` de la base y `tar` de los adjuntos, cifrados con **AES-256** (`openssl -pbkdf2`) antes de salir de la instancia, a `s3://sgia-<cuenta>-us-east-1/backups/`. Si falla, queda `backups/status/FALLA-<fecha>.txt`.
- **Retención de 30 días** por ciclo de vida del bucket (`lifecycle.json`).
- **Prueba de restauración el primer domingo del mes a las 03:00** (ventana de mantención). Restaura el último respaldo en `sgia_restore_test` y compara las tablas restauradas con las del respaldo. También revisa que haya usuarios y migraciones, abre el tar de adjuntos y mide la duración (evidencia de RTO). El informe queda en `restore-tests/AAAA-MM-DD-OK.txt` o `-FALLA.txt` por un año.
- Si el respaldo falla o termina la prueba de restauración (OK o FALLA), llega un correo a `ALERT_EMAIL`.
- Autoprueba local de los scripts (S3 y SMTP simulados): `PGPASSWORD=… ./test-ops.sh`.

Restaurar en producción (pérdida de la base):

```sh
aws s3 cp s3://<bucket>/backups/db/sgia-<fecha>.dump.enc - \
  | openssl enc -d -aes-256-cbc -pbkdf2 -iter 200000 -pass file:/etc/sgia/backup.key \
  | sudo -u postgres pg_restore --clean --if-exists --no-owner -d sgia
```

## Alertas (disco, RAM y salud)

`ops/sgia-alert.sh` corre cada 5 minutos en las instancias web, API y BD. Si el disco raíz supera el 80 %, la RAM el 85 % o, en la API, `GET /api/health` no responde 200 (BD o almacenamiento caídos), deja `s3://<bucket>/alerts/<fecha>/<instancia>.txt` con la última lectura del día y manda **un correo por instancia y día** a `ALERT_EMAIL`. `./sgia-aws.sh status` muestra las últimas cinco; el ciclo de vida las borra a los 30 días.

Web y API toman scripts y correo nuevos en cada `deploy` (se reemplazan). Los nodos de BD no se recrean: bajan a diario (23:40) los `ops/sgia-*.sh` y `config/mail.env` de S3, pero sus líneas de cron solo se escriben al crearse. Si cambias un cron en `ops/bootstrap-db.sh`, cópialo a mano con `ssh db-primary` / `ssh db-standby`.

## Pruebas de rendimiento y calidad

```sh
./sgia-aws.sh perf-test smoke     # 1 usuario, 1 min + revisión de calidad (HTTPS, cabeceras, TLS, 401, salud)
./sgia-aws.sh perf-test carga     # 30 usuarios, 11 min (hora punta del pañol)
./sgia-aws.sh perf-test estres    # hasta 150 usuarios, 17 min (punto de quiebre y autoescalado)
./sgia-aws.sh perf-test ocr       # escáner de facturas con pruebas-facturas/prueba1..3, 3 min (usuario DIR-01)
```

Lanza una EC2 `t3.small` temporal (`sgia-perf`) en la subred pública que instala k6, corre `ops/perf/sgia-k6.js` contra `https://<dominio>` (el camino de un usuario real) y se termina sola (tope de 90 min). Solo lee: el escáner devuelve el borrador sin guardarlo. Al terminar, el script espera 3 min y suma las métricas de CloudWatch de la ventana (peticiones, p95, 5XX y API sanas del ALB; CPU de web, API y BD) y las actividades del autoescalado. El informe queda en `s3://<bucket>/perf-tests/<fecha>-<escenario>/informe.txt` (con `k6.txt`, `summary.json` y `runner.log`), llega por correo y el comando sale con error si el resultado es FALLA.

Umbrales: p95 de la API < 1,5 s (SLA-03), préstamos e inventario < 2 s (SLA-01), OCR < 5 s (SLA-02), menos de 1 % de errores, más de 99 % de checks y 0 errores 5XX. En `estres` no se exigen: se informan.

Usuario: `PERF_EMAIL` y `PERF_PASSWORD` (por defecto `admin@sgia.cl` y `SEED_ADMIN_PASSWORD`). El administrador no ve préstamos, así que `/api/loans` solo entra con un PAN-01 o DIR-01, y `ocr` exige DIR-01: crea un usuario de pruebas con ese rol, por ejemplo `PERF_EMAIL=director.pruebas@sgia.cl PERF_PASSWORD=… ./sgia-aws.sh perf-test carga`. La prueba inicia sesión una sola vez (el login limita a 5 por minuto) y no llama a `/api/health` en el ciclo de carga (limita a 60 por minuto por IP).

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
- **Avisos por correo con remitente Gmail**: Brevo envía en nombre de `gmail.com`, que publica DMARC; pueden caer en spam. Para producción real, un dominio propio con SPF y DKIM en Brevo. El plan gratuito tiene unos 300 correos diarios.
- **k6 sin checksum**: la generadora baja k6 `v1.0.0` de los releases oficiales de GitHub sin verificar su sha256.
- **Por verificar en AWS**: que el Learner Lab permita EFS, zonas privadas de Route 53, la política del bucket y `run-instances` con `LabInstanceProfile` (generadora), y que `LabRole` cubra Textract y CloudWatch. La CSP de nginx también hay que probarla en el navegador.
