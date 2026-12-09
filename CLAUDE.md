# SGIA Backend

API REST (Laravel 13, PHP ^8.3) del *Sistema de Gestión de Inventario y Activos* para el Área de Informática y Ciberseguridad, INACAP Sede Temuco. Solo backend: el panel web (React/Vite) y la app móvil (React Native/Expo) viven en otro repositorio y consumen esta API en JSON.

Stack: Laravel + Sanctum (tokens Bearer), PostgreSQL 16 (Docker), DomPDF (PDFs), picqer/php-barcode-generator, PHPUnit 12, Pint.

## Comandos

```sh
docker compose up -d db                 # PostgreSQL (db sgia / sgia_testing, user sgia)
php artisan migrate --seed              # admin@sgia.cl + ubicaciones de prueba
php artisan serve                       # http://localhost:8000/api
php artisan test                        # requiere la BD sgia_testing arriba
php artisan test --filter=NombreTest
vendor/bin/pint --dirty                 # formatear solo lo que tocaste
composer analyse                        # Larastan nivel 5 (con baseline)
```

Antes de dar una tarea por terminada: `php artisan test` en verde, `pint --dirty` sin cambios pendientes y `composer analyse` sin errores nuevos.

## Roles (`App\Models\User::ROLE_*`)

| Código | Rol | Puede |
|---|---|---|
| `AD-01` | Administrador | Usuarios, roles, auditoría, pañoles, carreras y monitoreo (`/api/monitoring/*`). **No** opera inventario, préstamos, estudiantes, compras, presupuestos, mantenciones ni dashboards (`403`) ni recibe esos avisos |
| `DIR-01` | Director de Carrera (de área) | Facturas, solicitudes de compra (única escritura del flujo de compras), dashboards; presupuestos de todas las carreras del Área de Informática |
| `PAN-01` | Pañolero | Productos, ubicaciones, préstamos (solo los de su pañol: `users.storeroom_id`, obligatorio al crearlo; inventario y ubicaciones: su pañol y todas las salas, talleres y bodegas, `Location::scopeVisibleTo` + middleware `own-storeroom`), estudiantes (se desactivan, no se borran), mantenciones, crear y atender informes de novedades |
| `PRO-01` | Docente | Solicitar préstamos, informes de novedades |

Los permisos se aplican en dos capas: middleware `role:...` en `routes/api.php` (grueso) y Policies en `app/Policies` (por recurso). `EnsureUserIsActive` (`active`) bloquea tokens de usuarios desactivados.

## Arquitectura

- `routes/api.php`: todas las rutas bajo `auth:sanctum` + `active`; cada grupo comentado con su REQ. Las rutas estáticas (`/loans/pending`) van antes de las `{loan}`.
- `app/Http/Controllers/Api`: delgados; validan con un FormRequest (`app/Http/Requests`), delegan en un Service y responden con un Resource (`app/Http/Resources`).
- `app/Services`: lógica de negocio. Los flujos con estado usan una máquina de estados (`LoanStateMachine`, `PurchaseStateMachine`, `QuotationStateMachine`, `PurchaseRequestStateMachine`) que lanza `app/Exceptions/Invalid*StatusTransition`.
- Flujo de compras (nov 2026, `NUEVO-FLUJO-COMPRAS.md`): `PurchaseRequest` `SC-AAAA-NNNN` (`PurchaseRequestService`): DIR-01 crea y aprueba → envía por áreas de proveedor (`SupplierArea`: `informatica`, `diseno`, `telecomunicaciones`, `ciberseguridad`; correo a todos los activos de esas áreas) → sube ≥3 cotizaciones (archivos) y elige una → sube la OC emitida fuera del sistema (crea la `Purchase` y reserva el total) → la factura (`invoice-intakes`, `purchase_request_code`) la deja `facturada`. El flujo antiguo de cotizaciones quedó en **solo lectura** (`GET /api/quotations*`, tablas `quotation*` conservadas) y `POST /api/purchases` se retiró: las OC se crean solo con `POST /api/purchase-requests/{id}/order` (OC históricas de seeders/tests: `PurchaseService::createReserved`, sin ruta). Proveedores de demo: `DemoSupplierSeeder` (≥3 activos por área).
- Stock: `StockAlertService` / `CheckStockAlertJob` generan alertas al llegar a `stock_minimo + 5` y a `stock_minimo`.
- Unidades: `equipo` y `maqueta` (`Product::hasUnits()`) se gestionan por `equipment_units`; sus contadores (`quantity`, `quantity_in_repair`, `quantity_written_off`) se derivan de las unidades y **solo** los escribe `EquipmentUnitService::syncProductCounters()`. Los insumos siguen por cantidad. Estados de unidad en `EquipmentUnitStateMachine`; `prestado` solo cambia por préstamos (`LoanService`).
- Códigos de barra: `CodeSequenceService` llama a `fn_generar_codigo_sgia` (tabla `code_sequences`); el código va en el producto (insumos) o en cada unidad (equipos/maquetas). Las unidades de un producto comparten número y llevan sufijo (`EQP-AP-012456-01`, `EquipmentUnitService::nextCode`); `codigo_activo` va en cada unidad (`assignAssetCode`) y en el producto solo para insumos.
- Correspondencia con `MODELS.MD` (nombres en inglés): `panoles`→`storerooms`, `salas`→`locations`, `estantes`→`cajones` (ojo: la tabla `estantes` de REQ-22 es otra cosa, el mueble del plano que agrupa cajones; ver `docs/mapa-salas.md`), `productos`→`products`, `equipos`→`equipment_units`, `codigos`→`code_sequences`, `presupuestos_anuales`→`annual_budgets`, `ingresos_ocr`→`invoice_intakes`, `proveedores`→`suppliers`, `procesos_cotizacion`→`quotations`, `cotizaciones`→`quotation_suppliers`, `cotizacion_items`→`quotation_offer_items`, `informes_novedades`→`incident_reports`, `registros_mantencion`→`maintenance_records`, `documentos_mantenimiento`→`maintenance_documents`, `estudiantes`→`students`, `prestamos`→`loans`, `prestamo_detalles`→`loan_items` + `loan_item_units`. Detalle en `TASKS/Equipos.md`.
- Vistas Blade solo para PDFs y el correo de solicitud de cotización (`mail/purchase-request-quotation`). Todo PDF extiende `resources/views/pdf/layout.blade.php` (excepto `equipment/technical-sheet`, la ficha técnica, que copia el formulario de INACAP: una hoja por unidad) (estilo «Trazo», Geist de `resources/fonts`, estados con `App\Support\PdfLabels`) y se genera con `EquipmentPdfService::render()`; los tests leen su texto con `Tests\Concerns\ExtractsPdfText` (requiere `pdftotext`).
- Tests unitarios en `tests/Unit` (máquinas de estado, `StockAlertService`). `ResourceContractTest` fija las claves de cada Resource: si lo tocas, actualiza `TASKS/front-end.md`.
- Tests de integración en `tests/Feature` (uno por módulo, contra PostgreSQL real; casi todos con `DatabaseTransactions`).

## Convenciones

- Código en inglés; textos al usuario (mensajes de error, validación) en español. `APP_LOCALE=es`.
- Auditoría en entidades de dominio: `created_by` / `updated_by`.
- Toda ruta nueva: middleware de rol, FormRequest, Resource y un test Feature (caso feliz, 403 por rol, 422 por validación).
- Una sola ruta por operación: no crear alias. Las eliminaciones responden `204` sin cuerpo.
- Archivos subidos: siempre al disco privado `local` y descarga por endpoint autenticado; nunca al disco `public`.
- No tocar `vendor/`, `storage/` ni `bootstrap/cache/` a mano.
- Errores de la API: nunca devolver `$e->getMessage()` de excepciones ajenas ni detalles internos; el render genérico de `bootstrap/app.php` cubre lo no controlado. Un parámetro de ruta nuevo que sea ID va en `AppServiceProvider::NUMERIC_ROUTE_PARAMETERS`.
- Pint define el estilo; no mezclar reformateos masivos con cambios funcionales.

## Documentación del proyecto

- `ENDPOINTS.md`: catálogo de endpoints. Actualizarlo en el mismo cambio que modifique una ruta.
- `TASKS/`: requisitos (REQ-xx) por módulo con checkboxes; `TASKS/README.md` tiene el índice FU → archivo y la regla: marcar `[x]` solo si está hecho **y** tiene test.
- `docs/codigo-activo.md`: plan y contrato (implementado en backend y web) del campo opcional `products.codigo_activo`.
- `docs/cotizaciones-lectura-comparacion.md`: plan y contrato (implementado) de lectura automática y comparación por ítem de cotizaciones.
- `docs/carga-masiva-inventario.md`: plan y contrato (implementado) de la carga masiva de inventario desde Excel.
- `docs/cierre-trazabilidad.md`: plan y contrato (implementado) del cierre de brechas de la matriz de trazabilidad.
- `docs/facturas-anteriores.md`: plan y contrato (implementado) de facturas de compras anteriores sin descuento y de la carrera detectada en la revisión.
- `docs/cuenta-movil.md`: plan y contrato (implementado) de «Cuenta» y cierre de sesión en la app móvil.
- `docs/escaneo-factura-movil.md`: plan y contrato (implementado; falta probar la lectura con una factura real) de la foto de factura desde la app móvil para DIR-01.
- `docs/lectura-tablas-ocr.md`: plan y contrato (implementado; falta verificar en AWS y con una factura real) de la lectura de tablas en el OCR local: Tesseract y `pdftotext` en TSV (posición por palabra), columnas por encabezado, 300 dpi y la regex actual como respaldo; también para `QuotationReader`. Sin cambios en la API.
- `docs/plan-pruebas-ocr.md`: plan de pruebas (completado: folio 5/5, proveedor 5/5, ítems 4/8 sin falsos positivos en Ubuntu 24.04) del OCR local con 5 fotos reales: referencia en `facturas/pruebas-facturas/esperado.json` (fuera del repo, datos reales), medición con `php artisan sgia:ocr-eval ../facturas/pruebas-facturas`, criterios de aceptación y bitácora de cada cambio.
- `docs/maqueta-componentes.md`: implementado: marca y modelo opcionales (insumos y equipos), equipos montados (`parent_unit_id`, estado `en_maqueta`) e insumos usados (`scale_model_supplies`) en cada unidad de maqueta, también desde el alta.
- `docs/codigos-unidad.md`: plan y contrato (implementado en backend y web) de los códigos de unidad con sufijo (`EQP-AP-012456-01`) y del código de activo por unidad.
- `docs/autenticacion.md`: guía técnica de Sanctum y CORS.
- `docs/solicitud-prestamo-profesor.md`: especificación de la solicitud remota de préstamo del profesor (horario, laboratorio, pañol, cola por pañol).
- `docs/revision-solicitud-prestamo.md`: contrato de la revisión de solicitudes remotas por el pañol y de la elección de unidades al aprobar.
- `docs/reserva-por-horario.md`: implementado: reserva de unidades por horario con margen de 30 minutos (aprobar reserva, entregar presta y cambia las no devueltas, presencial bloqueado 30 min antes de una clase; sin liberación automática).
- `docs/disponibilidad-por-panol.md`: plan y contrato (sin implementar) de la disponibilidad por pañol en `GET /api/products`.
- `docs/codigos-ubicacion.md`: códigos de sala y cajón (`L206-RACK-R1`), etiqueta del cajón y devolución con escaneo de producto y cajón (implementado).
- `docs/mapa-salas.md`: plan y contrato (implementado en backend y frontend, rama `mapa-salas`) del plano por sala con zonas y estantes (`/api/locations/{id}/map`, `/api/estantes`, `/api/zonas`, REQ-22).
- `docs/cajones-llenos.md`: plan y contrato (implementado en backend y frontend) del estado «lleno» de los cajones (`PATCH /api/cajones/{id}` con `lleno`, celda azul en el mapa).
- `docs/exportaciones-y-campana.md`: plan y contrato (implementado en backend y frontend) de la exportación Excel real (`.xlsx`) del historial de préstamos, el arreglo de descargas en la web y las notificaciones de la campana que cada usuario puede ocultar (`POST /api/alerts/{id}/dismiss`).
- `docs/pdf-estilo-trazo.md`: implementado: los PDFs (fichas, hojas de vida, informes, historial de préstamos, etiqueta) usen el estilo «Trazo» de la web: layout común, Geist, colores, estados legibles y número de página.
- `docs/datos-demo.md`: implementado: `DemoSeeder`, el único seeder de demostración de `migrate:fresh --seed` en local: la Sede Temuco completa (129 ubicaciones, pañol por área, inventario y presupuesto realistas), un caso fijo por cada valor de campo y el flujo de la defensa.
- `docs/mantenciones-por-carrera.md`: implementado: pantalla de mantenciones por carrera y del filtro `career_id` / `sin_carrera` en `GET /api/maintenance-records`.
- `docs/reportes-excel.md`: plan y contrato (implementado en backend y frontend, rama `feat/reportes-excel`, con la ampliación de ubicaciones y año) de los reportes Excel por pantalla: `GET /api/<recurso>/export` con los filtros del listado, `App\Reports\*Report` + `ReportExporter` (hoja «Info», tope de 10.000 filas, auditoría de datos personales) y `XlsxWriter` multihoja. Reporte nuevo: una clase `Report` (con `yearOf` en las hojas de operaciones y sin marcar años como `INTEGER`), un FormRequest en `Requests/Export`, el `export` del controlador reutilizando el filtro del `index` y un test con `Tests\Concerns\ReadsXlsx`.
- `docs/centro-reportes.md`: plan y contrato (implementado en backend y frontend, rama `feat/reportes-excel`) de la página `/reportes` con catálogo por rol, selector de período, vista previa (`preview=1` en cada export), hoja «Resumen», totales, «Informe del período» y «Mis descargas».
- `docs/reportes-rankings.md`: plan y contrato (implementado, rama `feat/reportes-excel`) de los rankings del centro de reportes: proveedores con más compras (`GET /api/reports/top-suppliers`, DIR-01) y profesores con más préstamos (`GET /api/reports/top-teachers`, DIR-01 y PAN-01), con período obligatorio y `top`.
- `docs/suscripcion-reportes.md`: plan y contrato (implementado en backend y frontend, rama `feat/reportes-excel`) de la suscripción de reportes por correo: se marca en `/reportes` con frecuencia semanal, mensual o semestral, el `.xlsx` llega adjunto con un resumen (datos personales solo con enlace), envío por subpetición interna a la misma ruta de export, auditoría `report.email`; mailer por decidir (Mailpit en desarrollo).
- `docs/auditoria-seguridad.md`: plan y hallazgos de la auditoría de seguridad de backend y frontend (nov 2026): errores sin SQL ni trazas, IDs de ruta numéricos, pendientes.
- `docs/panol-por-carrera.md`: plan y contrato (implementado en backend: carreras con área y pañol sugerido; pendiente: salas comunes, regla de sala en préstamos y frontend) del pañol sugerido por carrera (el docente puede cambiarlo, con confirmación), la solicitud hacia cualquier sala activa, las salas comunes sin pañol, el administrador en salas y las salas que se desactivan en vez de borrarse.
- `NUEVO-FLUJO-COMPRAS.md`: plan, decisiones (§3) y fases del flujo de compras por solicitud.
- `TASKS/rework.md`: plan de correcciones por fases tras el trabajo previo con opencode. Consultarlo antes de empezar trabajo estructural.
- `TASKS/front-end.md`: cambios del backend que afectan al frontend. Actualizarlo cuando un cambio rompa o modifique el contrato de la API.
- `README.md`: puesta en marcha para humanos.

## Estado conocido (leer antes de confiar en el código)

- Despliegue AWS: `deploy-aws/` (`sgia-aws.sh` + CloudFormation, ver su README). Por eso `bootstrap/app.php` confía en proxies de rangos privados (nginx web + ALB interno), `AppServiceProvider` fuerza https si `APP_URL` lo es y cada tarea de `routes/console.php` lleva `onOneServer()` (dos instancias de API): toda tarea programada nueva también.
- `InvoiceOcrService` lee facturas con AWS Textract `AnalyzeExpense` (`TextractExpenseReader`, `OCR_DRIVER=textract`, credenciales `AWS_ACCESS_KEY_ID`/`AWS_SECRET_ACCESS_KEY`/`AWS_SESSION_TOKEN`/`AWS_DEFAULT_REGION`, o `TEXTRACT_INSTANCE_ROLE=true` para usar el rol de la instancia EC2). Si Textract falla (token temporal vencido, PDF multipágina, WEBP, red) cae al lector local: `pdftotext` (PDF digital) y Tesseract (imágenes y PDF escaneado, vía `pdftoppm`), que requiere `poppler-utils` y `tesseract-ocr` + `tesseract-ocr-spa`. `OCR_DRIVER=local` salta Textract (los tests lo fuerzan en `.env.testing`). El lector local pide TSV (posición por palabra) a Tesseract (`psm 11`, Sauvola; segunda lectura ampliada con GD si la foto es chica) y a `pdftotext -tsv` (`app/Services/Ocr`): endereza, reconoce la tabla de ítems por encabezados y, si no, usa la regex por línea (`docs/lectura-tablas-ocr.md`). El proveedor sale por RUT o nombre registrado (`SupplierDetector`). Medición con fotos reales: `php artisan sgia:ocr-eval ../facturas/pruebas-facturas` (`docs/plan-pruebas-ocr.md`); Textract aún no se probó con facturas reales.
- Las notificaciones (alertas de stock, estado, devolución y vencimiento de préstamos, mantenciones próximas, informes de novedades) van por `broadcast`, correo y push de Expo, en cola: en producción hace falta `php artisan queue:work` y el cron de `php artisan schedule:run` (`sgia:send-report-subscriptions` a las 07:00 y `sgia:send-reminders` a las 08:00 de Chile). Las alertas de stock van a `AD-01`, `DIR-01` y `PAN-01`; las de mantención, a `PAN-01`.
- El rol vive en `users.role_id` (FK a `roles`); `User::role` es un atributo que traduce a/desde el código (`AD-01`…) y `User::withRole()` filtra por código. No existe columna `users.role`.
- Dashboards: siempre GraphQL en `POST /api/metrics` (`app/GraphQL`, `MetricsService`); no hay REST `/api/dashboard/*` (eliminado), no agregar endpoints REST de analítica. `products.type` (`equipo`/`insumo`/`maqueta`) separa `EQUIPMENT`, `SUPPLIES` y `SCALE_MODELS` (ubicación y condición cuentan unidades); el nivel de carrera vive en `careers` y se une por nombre con `users.area` (texto libre: si no coincide, cae en "Sin nivel").


## Codigos de barra para elementos

PREFIJO-CARRERA-CODIGO

MAQ-IC-000001 -> maquetas  
INS-ISD-000002 -> insumos  
EQP-AP-000003 -> equipos

codigo {
id int
nombre varchar(20)
prefijo varchar(3)
carrera varchar(3)
indice int
}

carreras: código de 2 o 3 letras (`careers.code`, 16 carreras de 3 áreas en `CareerSeeder::CAREERS`; p. ej.
II Ingeniería en Informática, ISD Ing. en Telecomunicaciones y Servicios Digitales, IAR Ing. en Automatización y
Robótica, DDW Diseño Digital y Web). Cada carrera con código tiene su fila en `code_sequences` por prefijo.
