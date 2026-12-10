# Catálogo de Endpoints — SGIA Backend API

> Sistema de Gestión de Inventario y Almacenamiento (INACAP Sede Temuco)  
> Base URL local: `http://localhost:8000/api`  
> Formato de datos: `application/json`  
> Mecanismo de autenticación: `Bearer Token` vía Laravel Sanctum en cabecera `Authorization: Bearer <token>`.

---

## Convenciones y Roles de Usuario

> **Fechas:** la API opera en `America/Santiago`. Los campos de fecha-hora se devuelven en ISO 8601 con zona: `2026-10-28T15:30:00-03:00` o, en los serializados por defecto, en UTC (`2026-10-28T18:30:00.000000Z`). Ambos son el mismo instante; el cliente debe interpretarlos con su zona y mostrarlos en `America/Santiago`. Los campos solo-fecha (p. ej. `loan_date`) vienen como `YYYY-MM-DD`.
>
> **Errores:** siempre `{"message": "..."}` en español; **todos** los `422` (validación y reglas de negocio) añaden `errors` (campo → lista de mensajes), a veces con claves extra como `allowed_transitions`. 404 es `Recurso no encontrado.` y 401 es `No autenticado.`.
>
> **Listados:** paginados con `per_page` (1-100, 15 por defecto) y la estructura `data`, `links`, `meta`.

> Las eliminaciones (`DELETE`) responden `204 No Content` sin cuerpo. La excepción es `DELETE /api/suppliers/{id}` cuando el proveedor tiene productos: se desactiva y responde `200` con el proveedor.

> Límite `throttle:sensitive` (10 solicitudes por minuto por usuario) en cambio de contraseña, escaneo de facturas, escaneo de llegada e informes de novedades; `429` al superarlo.

| Código | Rol | Descripción |
|---|---|---|
| **AD-01** | Administrador | Usuarios, roles, auditoría, pañoles, carreras y monitoreo de seguridad. No opera inventario, préstamos, compras, presupuestos ni dashboards. |
| **DIR-01** | Director de Carrera / Asesor | Subida de facturas, cotizaciones, órdenes de compra, reportes y dashboards. |
| **PAN-01** | Pañolero / Encargado | Altas de productos, códigos de barra, préstamos presenciales/remotos, devoluciones y reporte de novedades. |
| **PRO-01** | Docente / Profesor | Solicitud remota de préstamos de pañol, catálogo y reporte de novedades. |

---

## 🆕 Guía de cambios para el frontend — entrega noviembre 2026 (REQ-15 a REQ-20 y requisitos no funcionales)

> Todo está en `main`. Contrato de cada Resource en `TASKS/front-end.md` (secciones REQ-15, REQ-18/19, REQ-20, Usuarios/pañoles, REQ-NF-01 y Formato de error). Marca cada punto al terminarlo.

### Cambios que rompen o cambian comportamiento

- [ ] **Unidad en mantención:** con una mantención `en_curso`, `PATCH /api/equipment-units/{id}/status` responde `422` (`errors.status`). El estado lo cambian `POST /api/maintenance-records/{id}/finish` y `.../cancel` (§12.1). Ocultar o deshabilitar el selector de estado en ese caso.
- [ ] **Errores `422` con `errors`:** todos los `422` traen ahora `message` + `errors` (antes algunos borrados bloqueados y transiciones inválidas traían solo `message`). Las claves extra se mantienen (`allowed_transitions`, `products_count`, `blocked_ids`…). Si el cliente solo leía `message`, no hay que cambiar nada.
- [ ] **Checkout presencial (§10):** `borrower_name` deja de ser obligatorio cuando se envía `student_id` o `student_rut`. El préstamo trae `student_id` y `student`.

### Endpoints nuevos

| Módulo | Endpoints | Roles | Sección |
|---|---|---|---|
| Estudiantes (REQ-20) | `GET/POST /api/students`, `GET /api/students/by-rut/{rut}`, `GET/PATCH /api/students/{id}`, `PATCH /api/students/{id}/status`, `GET /api/students/{id}/loans` | `PAN-01` (no se borran: se desactivan) | §11.1 |
| Mantenciones (REQ-18) | `GET /api/maintenance-records`, `GET /api/maintenance-records/{id}`, `GET/POST /api/equipment-units/{id}/maintenance-records`, `PATCH /api/maintenance-records/{id}`, `POST .../finish`, `POST .../cancel` | lectura `DIR-01`/`PAN-01`; escritura `PAN-01` | §12.1 |
| Documentos (REQ-19) | `GET/POST /api/equipment-units/{id}/maintenance-documents`, `GET /api/maintenance-documents/{id}/file`, `DELETE /api/maintenance-documents/{id}` | lectura y descarga `DIR-01`/`PAN-01`; subir y borrar `PAN-01` | §12.2 |
| Dashboard personalizado (REQ-15) | `GET /api/chart-templates`, `GET/POST /api/me/charts`, `GET/POST /api/me/dashboard-templates`, `GET/PATCH/DELETE /api/me/dashboard-templates/{id}`, `PUT /api/me/charts/positions`, `GET/PATCH/DELETE /api/me/charts/{id}` | `DIR-01` | §14.1 |
| Roles | `GET /api/roles` | `AD-01` | §2 |
| Pañoles | `GET /api/storerooms`, `GET /api/storerooms/{id}` (todos); `POST/PATCH/DELETE /api/storerooms` | escritura `AD-01` | §2.0a |
| Auditoría (REQ-NF-01) | `GET /api/audit-logs` | `AD-01` | §2.0b |
| Monitoreo de seguridad y salud | `GET /api/monitoring/logins`, `GET /api/monitoring/failed-logins`, `GET /api/monitoring/sessions`, `DELETE /api/monitoring/sessions/{id}`, `GET /api/monitoring/health`; público: `GET /api/health` | `AD-01` (salvo `/api/health`) | §2.0c |

### Campos nuevos en respuestas

| Recurso | Campos nuevos |
|---|---|
| `User` | `storeroom_id`, `careers` (en listado, detalle, alta/edición y `GET /api/me`). `role` sigue siendo el código (`AD-01`…). |
| `Loan` | `student_id`, `student` (detalle, listado y respuesta del checkout) |
| `Storeroom` | `locations_count`, `users_count` (listado/detalle), auditoría y fechas |
| Push / broadcast | Tipos nuevos en `data.type`: `loan_due` (vence hoy), `loan_overdue` (atrasado, una vez), ambos con `loan_id`; `maintenance_due` (a `PAN-01`, con `unit_ids`) |
| Métricas | `MAINTENANCE` acepta `groupBy: maintenance_type` |

### Cuerpos nuevos en endpoints existentes

- `POST/PATCH /api/users`: `run` (opcional, RUN chileno válido, único; se guarda normalizado `12345678-9` y viene en cada usuario), `storeroom_id` (pañol por defecto del usuario; `null` lo quita) y `career_ids` (reemplaza las carreras; si no se envía, no se tocan). `GET /api/users` filtra por `storeroom_id` y `career_id`.
- `POST /api/loans/checkout`: `student_id` **o** `student_rut`.

### Flujos de pantalla sugeridos

1. **Checkout con estudiante:** escanear o digitar el RUT → `GET /api/students/by-rut/{rut}`. Si responde `200`, mostrar el nombre y enviar `student_id`. Si responde `404`, pedir el nombre (opcional) y enviar `student_rut` + `borrower_name`: el backend crea al estudiante.
2. **Ficha del estudiante:** `GET /api/students/{id}` + `GET /api/students/{id}/loans`.
3. **Mantención de una unidad:** desde el detalle de la unidad, "Enviar a mantención" (`POST .../maintenance-records`, con `incident_report_id` si viene de un informe). Pantalla de checklist (`PATCH`, REV-A, REV-B, REV-C con opción "No aplica" = `null`, PFG, costos y repuestos). Cerrar con "Operativa" (`finish` `result: operativo`, exige el checklist; `422` en `checklist` si falta) o "Dar de baja" (`result: baja`). "Anular" (`cancel`) devuelve la unidad y el informe a su estado anterior.
4. **Bandeja de mantenciones:** `GET /api/maintenance-records?status=en_curso` (viene ordenada por prioridad A→C). Las unidades por vencer siguen en `GET /api/equipment-units?maintenance_due=1`.
5. **Documentos de la unidad:** lista con insignia "Vencido" (`is_expired`) y filtro "Vence pronto" (`expiring_within_days=30`). Subir con `multipart` (PDF ≤ 10 MB). Descargar con `getBlob()` y el token: `file_url` no sirve en un `<a href>`.
6. **Mi panel (DIR-01):** `GET /api/chart-templates` → el usuario elige una plantilla → `POST /api/me/charts`. Para dibujar cada gráfico, mandar su `metric_input` como `input` de `customMetric` en `POST /api/metrics`. Para reordenar con arrastrar y soltar, `PUT /api/me/charts/positions` con todos los que cambian. Ocultar con `PATCH {is_active: false}`. Máximo 5 gráficos.
7. **Administración:** el formulario de usuario carga `GET /api/roles`, `GET /api/storerooms` y `GET /api/careers`. La pantalla de auditoría usa `GET /api/audit-logs` con filtros por acción, tipo y autor.

---

## 🔄 Guía de cambios anterior: plan Equipos (unidades de equipo)

> Resumen de lo que cambió respecto de la versión anterior de la API. Detalle por campo en las secciones indicadas; contrato de cada Resource en `TASKS/front-end.md`. Marca cada punto al terminarlo.

### Cambios que rompen (hay que adaptar sí o sí)

- [ ] **Alta de producto** (`POST /api/products`, §3): `category_id` es **obligatorio** (hay que listar/elegir categoría). Un `insumo` sin `barcode` exige `career_id` (carrera con `code`). Un `equipo`/`maqueta` con `quantity > 0` exige `career_id` y cajón (`cajon_id`, o `sala` + `cajon`) y crea las unidades; `units: [{serial_number}]` opcional.
- [ ] **Cantidad de un equipo/maqueta es de solo lectura**: `PATCH /api/products/{id}` con `quantity*` → `422` ("La cantidad de un equipo se calcula a partir de sus unidades."). `quantity`, `quantity_in_repair`, `quantity_written_off` se derivan de las unidades (las `prestado` no suman). Quitar los campos de cantidad del formulario de edición de equipos.
- [ ] **`PATCH /api/products/{id}/condition`** solo vale para `insumo`. En `equipo`/`maqueta` → `422`; usar `PATCH /api/equipment-units/{id}/status`.
- [ ] **Informes de novedades** (`POST /api/equipment/{id}/reports`, §13): si el producto es `equipo`/`maqueta`, `equipment_unit_id` es **obligatorio** (unidad de ese producto). El formulario debe cargar `GET /api/products/{id}/units` para elegirla.
- [ ] **Cambio de `type`**: `equipo` → `insumo` con unidades existentes → `422`; `insumo` → `equipo` genera las unidades desde los contadores.
- [ ] **Borrados con dependencias ahora responden `422`** (mostrar `message`; algunos traen `units_count`/`products_count`): producto (con unidades, ofertas o facturas), cajón y borrado masivo (con productos o unidades), ubicación (con cajones), proveedor (con cotizaciones; desactivarlo), unidad (prestada o con préstamos, mantenciones o informes).
- [ ] **Préstamos** (§9–§11): los productos `equipo`/`maqueta` sin unidades `disponible` no se pueden pedir ni prestar (`422` por stock). `approve`, `checkout` y `deliver` asignan unidades; `checkin` devuelve por unidad.

### Campos nuevos en respuestas (opcionales de leer)

| Recurso | Campos nuevos |
|---|---|
| `Career` | `code` (2 o 3 letras mayúsculas; único, opcional en `POST/PATCH /api/careers`), `area`, `storeroom_id` (pañol sugerido) |
| `Location` | `storeroom_id` (por defecto `PAN-TEMUCO`), `building`, `floor` (opcionales al crear/editar) |
| `Cajon` | `barcode` (`EST-xxxxxxxx`, autogenerado) |
| `Product` | `category_id`, `career_id`, `maintenance_priority` (`A`\|`B`\|`C`), `requires_calibration`, `maintenance_frequency_months`, `reference_price`; `type` acepta `maqueta` |
| `Supplier` | `rut` (normalizado `12345678-5`, único, dígito verificador validado), `address` — ambos opcionales |
| `Quotation` | `career_id`, `title` (opcionales en `POST /api/quotations`, ruta retirada en la Fase 7 del nuevo flujo de compras) |
| `QuotationSupplier` | `quotation_number`, `has_backup_file` |
| `LoanItem` | `delivered_quantity`, `returned_quantity`, `units[]` (`id`, `code`, `serial_number`, `status`, `returned_at`, `return_condition`, `cajon`, `location`) |
| `IncidentReport` | `equipment_unit_id`, `equipment_unit`, `request_type` (`falla`\|`reposicion`\|`mantencion`), `has_evidence_photo` |

### Endpoints nuevos del plan Equipos (todos en la sección 3.1 salvo indicación)

- [ ] Unidades: `GET/POST /api/products/{id}/units`, `GET /api/equipment-units`, `GET /api/equipment-units/by-code/{code}` (escaneo), `GET/PATCH/DELETE /api/equipment-units/{id}`, `PATCH /api/equipment-units/{id}/status`, `GET /api/equipment-units/{id}/barcode`.
- [ ] Hoja de vida por unidad: `GET /api/equipment-units/{id}/technical-sheet` (PDF) y `GET /api/equipment-units/{id}/reports` (JSON o `?format=pdf`).
- [ ] Foto de evidencia: `GET /api/incident-reports/{id}/evidence-photo` (descarga autenticada, enviar el token; no usar URL directa).
- [ ] Préstamos: `POST /api/loans/{id}/deliver` acepta `items: [{item_id, unit_ids}]`; `checkout` y `checkin` aceptan `items.*.unit_ids`; `checkout` acepta `storeroom_id`.
- [ ] Métricas (§14): entidad `SCALE_MODELS` en `customMetric`; `EQUIPMENT`/`SCALE_MODELS` con `groupBy: location` y `physical_condition` cuentan **unidades**.

### Flujos de pantalla sugeridos

1. **Detalle de producto (equipo/maqueta):** tabla de unidades (`/products/{id}/units`, filtros `status`, `cajon_id`, `search`), botón "Agregar unidades" (`POST` con `count` o `serial_numbers[]`), acciones por unidad (estado, mover de cajón, borrar, código de barras, hoja de vida PDF).
2. **Escaneo móvil:** leer el código y llamar `GET /api/equipment-units/by-code/{code}`; `404` si no existe. El detalle trae `active_loan`.
3. **Préstamo presencial / entrega:** mostrar las unidades asignadas por el backend y permitir cambiarlas (`unit_ids`) antes de confirmar; para equipos `quantity` = número de `unit_ids`.
4. **Devolución:** por unidad, con condición (`bueno`/`regular` → disponible, `danado` → en reparación, `extraviado` → baja). Devolución parcial permitida.
5. **Informe de novedades:** selector de unidad (obligatorio en equipos), `request_type`, foto de evidencia opcional (`multipart/form-data`).
6. **Estados de unidad:** `disponible` ↔ `en_reparacion`, cualquiera → `dado_de_baja` (final); `prestado` solo lo cambian los préstamos (intentar a mano → `422`).

---

## 🟢 Endpoints Implementados (Listos para Uso)

### 1. Autenticación y Sesiones (`FU-01` / `REQ-01`)

| Método | Endpoint | Roles Permitidos | Descripción / Parámetros | Estado |
|---|---|---|---|:---:|
| `POST` | `/api/login` | Público | Autenticación con email y password. Rate limit: 5 intentos/min. Retorna Bearer token, expiración según dispositivo (`web` 8h, `mobile` 60d) y datos de usuario. <br>**Body:** `email`, `password`, `device_name` (`web` \| `mobile`). | ✅ Implementado |
| `GET` | `/api/me` | Todos (`auth`) | Retorna el recurso del usuario autenticado (`UserResource`) con rol, área, pañol (`storeroom_id`), carreras (`careers`), estado y último login. | ✅ Implementado |
| `PUT` | `/api/password` | Todos (`auth`) | Cambio de contraseña del usuario autenticado. Valida contraseña actual, complejidad mínima (8 caracteres, letras y números) y revoca automáticamente las demás sesiones remotas.<br>**Body:** `current_password`, `password`, `password_confirmation`. | ✅ Implementado |
| `POST` | `/api/logout` | Todos (`auth`) | Cierra la sesión activa revocando el Bearer token actual. | ✅ Implementado |
| `POST` | `/api/devices` | Todos (`auth`) | Registra el token de push de Expo del dispositivo del usuario (si ya existía, pasa a este usuario).<br>**Body:** `token` (`ExponentPushToken[...]`), `platform` (`ios` \| `android`, opcional). Responde `201` con `id`. | ✅ Implementado |
| `DELETE` | `/api/devices/{id}` | Todos (`auth`) | Elimina un token propio (llamar al cerrar sesión). `204`; `404` si no es suyo. | ✅ Implementado |
| `POST` | `/api/logout-all` | Todos (`auth`) | Revoca todos los tokens activos del usuario autenticado. | ✅ Implementado |
| `GET` | `/api/tokens` | Todos (`auth`) | Lista todos los tokens y dispositivos activos del usuario autenticado con fecha de creación y expiración. | ✅ Implementado |
| `DELETE` | `/api/tokens/{tokenId}` | Todos (`auth`) | Revoca un token o dispositivo específico por ID. | ✅ Implementado |
| `POST` | `/api/tokens/revoke-others` | Todos (`auth`) | Revoca todas las sesiones excepto la que realiza la petición. | ✅ Implementado |

---

### 2. Administración de Usuarios (`FU-01` / `REQ-02`)

> Todos los endpoints de este módulo están restringidos estrictamente al rol **AD-01** (Administrador) y protegidos contra auto-eliminación o auto-desactivación del propio administrador.

| Método | Endpoint | Roles Permitidos | Descripción / Parámetros | Estado |
|---|---|---|---|:---:|
| `GET` | `/api/users` | `AD-01` | Listado paginado de usuarios con sus `careers`.<br>**Query Params:** `role`, `area`, `is_active`, `storeroom_id`, `career_id`, `search` (nombre/email), `linkable=1` (solo OC que aún esperan factura: no canceladas y sin ingreso vigente), `per_page` (1-100). | ✅ Implementado |
| `POST` | `/api/users` | `AD-01` | Crea un nuevo usuario en el sistema.<br>**Body:** `run` (opcional, único), `name`, `email` (único), `role` (`AD-01`, `DIR-01`, `PAN-01`, `PRO-01`), `area` (opcional), `password`, `password_confirmation`, `is_active` (opcional), `storeroom_id` (pañol; **obligatorio** si `role` es `PAN-01`, `422` «Asigna el pañol del pañolero.»), `career_ids` (opcional, lista de carreras). | ✅ Implementado |
| `GET` | `/api/users/{id}` | `AD-01` | Obtiene el detalle de un usuario específico. | ✅ Implementado |
| `PUT / PATCH` | `/api/users/{id}` | `AD-01` | Actualiza los datos de un usuario (nombre, rol, área, email con validación de unicidad ignorando propio ID, contraseña opcional, `storeroom_id`, `career_ids`: si se envía reemplaza las carreras). | ✅ Implementado |
| `DELETE` | `/api/users/{id}` | `AD-01` | Elimina un usuario y borra en cascada sus tokens y registros de sesión. | ✅ Implementado |
| `GET` | `/api/roles` | `AD-01` | Catálogo fijo de roles (`id`, `code`, `name`) para el formulario de usuarios. | ✅ Implementado |
| `PATCH` | `/api/users/{id}/status` | `AD-01` | Activa o desactiva la cuenta sin borrarla. Si se desactiva (`is_active = false`), se revocan de inmediato todas sus sesiones activas.<br>**Body:** `is_active` (`true` \| `false`). | ✅ Implementado |

### 2.0a Pañoles

| Método | Endpoint | Roles Permitidos | Descripción / Parámetros | Estado |
|---|---|---|---|:---:|
| `GET` | `/api/storerooms` | Todos (`auth`) | Listado paginado con `locations_count` y `users_count`.<br>**Query Params:** `search` (nombre o código), `per_page`. | ✅ Implementado |
| `GET` | `/api/storerooms/{id}` | Todos (`auth`) | Detalle del pañol. | ✅ Implementado |
| `POST` | `/api/storerooms` | `AD-01` | **Body:** `name`, `code` (se guarda en mayúsculas; letras, números y guiones; único), `general_location` (opcional). `201`. | ✅ Implementado |
| `PATCH` | `/api/storerooms/{id}` | `AD-01` | Mismos campos, opcionales. | ✅ Implementado |
| `DELETE` | `/api/storerooms/{id}` | `AD-01` | `204`; `422` (`errors.storeroom`) si tiene salas, usuarios o préstamos. | ✅ Implementado |

### 2.0b Auditoría (`REQ-NF-01`)

| Método | Endpoint | Roles Permitidos | Descripción / Parámetros | Estado |
|---|---|---|---|:---:|
| `GET` | `/api/audit-logs` | `AD-01` | Registro de eventos críticos (solo lectura, más reciente primero) con su autor (`user`).<br>**Query Params:** `action` (exacta o prefijo con punto: `user.`), `auditable_type` (`user`, `equipment_unit`, `product`, `purchase`, `invoice_intake`), `auditable_id`, `user_id` (autor), `from`, `to`, `per_page`.<br>Acciones: `user.created`, `user.updated`, `user.role_changed`, `user.activated`, `user.deactivated`, `user.password_changed`, `user.deleted`, `user.session_revoked`, `equipment_unit.written_off`, `product.written_off`, `purchase.created`, `purchase.status_changed`, `purchase.cancelled`, `invoice_intake.confirmed`, `invoice_intake.cancelled`. | ✅ Implementado |

### 2.0c Monitoreo de seguridad y salud (`AD-01`)

> Paneles del administrador. Los intentos rechazados se guardan en `failed_logins` (`reason`: `invalid_credentials`, `inactive`, `throttled`); los exitosos siguen en `login_records`. Cerrar una sesión queda en auditoría como `user.session_revoked`.

| Método | Endpoint | Roles | Descripción | Estado |
|---|---|---|---|---|
| `GET` | `/api/monitoring/logins` | `AD-01` | Resumen de inicios de sesión. **Query Params:** `hours` (1-168, 24 por defecto; `422` fuera de rango). Respuesta `{data: {window_hours, from, to, totals: {successful, failed, throttled}, by_hour: [{hour, successful, failed}], top_ips: [{ip_address, failed, last_attempt_at}] (5), flagged_accounts: [{email, failed, last_attempt_at}] (5 o más fallos en la ventana)}}`. `by_hour` trae todas las horas de la ventana, también las vacías. | ✅ Implementado |
| `GET` | `/api/monitoring/failed-logins` | `AD-01` | Intentos rechazados paginados, más reciente primero: `{id, email, user_id, reason, ip_address, user_agent, attempted_at}`. **Query Params:** `email` (contiene), `ip_address`, `reason`, `per_page`. | ✅ Implementado |
| `GET` | `/api/monitoring/sessions` | `AD-01` | Sesiones vigentes (tokens no vencidos) de todos los usuarios, la usada más recientemente primero: `{id, device_name (web\|mobile), user: {id, name, email, role}, is_current, last_used_at, expires_at, created_at}`. **Query Params:** `per_page`. | ✅ Implementado |
| `DELETE` | `/api/monitoring/sessions/{id}` | `AD-01` | Cierra esa sesión (`204`) y lo registra en auditoría. `422` en `session` si es la sesión propia actual; `404` si no existe. | ✅ Implementado |
| `GET` | `/api/monitoring/health` | `AD-01` | `{data: {status: ok\|degraded, checked_at, checks: {database: {ok, latency_ms}, storage: {ok, disk}, queue: {ok, connection, pending, failed}}}}`. La cola queda `ok: false` si hay trabajos fallidos. | ✅ Implementado |
| `GET` | `/api/health` | Público | Para monitores externos: `{status, checks: {database, storage, queue}}` con `ok`/`fail`, sin detalles. `503` si cae la base de datos o el almacenamiento. Límite 60/min. | ✅ Implementado |

### 2.0 Carreras (`FU-06` / `REQ-14`)

Catálogo de carreras con su nivel. El `area` del usuario se une por nombre exacto con `careers.name`; es lo que alimenta `CAREERS` con `groupBy: "level"` en `/api/metrics`.

| Método | Endpoint | Roles Permitidos | Descripción / Parámetros | Estado |
|---|---|---|---|:---:|
| `GET` | `/api/categories` | `DIR-01`, `PAN-01` | Categorías para elegir `category_id` en el alta de producto.<br>**Query Params:** `search`, `per_page`. Cada una: `id`, `name`, `description`. | ✅ Implementado |
| `GET` | `/api/oracle-categories` | `DIR-01`, `PAN-01` | Descripciones de categoría del maestro de Oracle para elegir `oracle_category_id` en el producto. Lista completa, **sin paginar**, ordenada por nombre (62 iniciales del maestro).<br>**Query Params:** `search`. Cada una: `id`, `name`. | ✅ Implementado |
| `POST` | `/api/oracle-categories` | `DIR-01`, `PAN-01` | Agrega una descripción de categoría. El nombre se guarda en mayúsculas y con espacios simples. `422` si ya existe.<br>**Body:** `name` (obligatorio, máx. 100). Responde `201` con `{id, name}`. | ✅ Implementado |
| `GET` | `/api/careers` | `AD-01`, `DIR-01`, `PAN-01`, `PRO-01` (solo lectura, selector de la solicitud de préstamo) | Listado paginado.<br>**Query Params:** `level`, `search` (nombre), `per_page`. Cada carrera: `id`, `name`, `code`, `level`, `level_label`, `area`, `storeroom_id` (pañol sugerido o `null`), auditoría. | ✅ Implementado |
| `GET` | `/api/careers/{id}` | `AD-01`, `DIR-01`, `PAN-01`, `PRO-01` | Detalle de una carrera. | ✅ Implementado |
| `POST` | `/api/careers` | `AD-01` | Crea una carrera.<br>**Body:** `name` (único), `level` (`tecnico` \| `profesional`), `code` (opcional: 2 o 3 letras mayúsculas, único; crea sus secuenciadores de códigos de barra), `area` (opcional: `Informática, Ciberseguridad y Telecomunicaciones`, `Diseño e Industria Digital` o `Automatización, Electrónica y Robótica`), `storeroom_id` (opcional: pañol activo sugerido al pedir préstamos). | ✅ Implementado |
| `PATCH` | `/api/careers/{id}` | `AD-01` | Cambia nombre, nivel, código, área, pañol sugerido o estado. | ✅ Implementado |
| `DELETE` | `/api/careers/{id}` | `AD-01` | Elimina la carrera (204). Los usuarios conservan su `area`; sus préstamos pasan a "Sin nivel". | ✅ Implementado |

---

### 2.1 Ubicaciones Físicas y Cajones (`FU-02` / `REQ-05`)

> `locations` añade `storeroom_id` (pañol; por defecto `PAN-TEMUCO`), `building` y `floor`; cada sala tiene `code` corto e inmutable (`L206`, `PCENTRAL`) y el `barcode` del cajón es `{code de la sala}-{codigo normalizado}` (`L206-RACK-R1`, ver `docs/codigos-ubicacion.md`). Una ubicación con cajones, o un cajón con productos o unidades, no se puede borrar (`422`).

| Método | Endpoint | Roles Permitidos | Descripción / Parámetros | Estado |
|---|---|---|---|:---:|
| `GET` | `/api/locations` | Todos (`auth`) | Listado paginado de ubicaciones (salas, pañoles, talleres). Soporta filtros por `tipo` (`sala`, `panol`, `taller`, `bodega`), `storeroom_id` (ubicaciones de un pañol) y búsqueda por texto (`search`). Incluye conteo y lista de cajones, más auditoría (`created_by`, `updated_by`). `PAN-01` no recibe las de `tipo` `panol` de otro pañol (tampoco sus cajones, estantes, zonas, productos ni unidades; por ID responden `404`). | ✅ Implementado |
| `POST` | `/api/locations` | `DIR-01`, `PAN-01`, `AD-01` | Crea una nueva ubicación física.<br>**Body:** `nombre`, `tipo` (`sala`, `panol`, `taller`, `bodega`), `descripcion`, `code` (opcional; se pasa a mayúsculas, `[A-Z0-9]{2,10}`, único: `422` en `code`). Sin `code`, se sugiere desde el nombre (`L-206` → `L206`, `Pañol Central` → `PCENTRAL`) con sufijo numérico si ya existe (`PREDES2`). Registra automáticamente `created_by` y `updated_by`. | ✅ Implementado |
| `GET` | `/api/locations/{id}` | Todos (`auth`) | Detalle de ubicación con todos sus cajones registrados y auditoría. | ✅ Implementado |
| `PUT / PATCH` | `/api/locations/{id}` | `DIR-01`, `PAN-01`, `AD-01` | Actualiza nombre, tipo o descripción de la ubicación. Actualiza `updated_by`. El `code` no se puede cambiar: uno distinto al actual → `422` en `code` («El código de la sala no se puede cambiar.»); igual al actual se ignora. | ✅ Implementado |
| `DELETE` | `/api/locations/{id}` | `DIR-01` | Elimina una ubicación y sus cajones asociados. | ✅ Implementado |
| `GET` | `/api/cajones` | Todos (`auth`) | Listado de cajones/gavetas/compartimientos. Soporta filtros por `location_id` y búsqueda por código/descripción (`search`). Incluye relación de ubicación y auditoría. | ✅ Implementado |
| `POST` | `/api/cajones` | `DIR-01`, `PAN-01` | Crea un nuevo cajón dentro de una ubicación.<br>**Body:** `location_id`, `codigo` (opcional), `descripcion`, `estante_id`. Sin `codigo` se genera el siguiente libre de la sala: `{código del estante sin EST-}-{n}` (`EST-A1` → `A1-3`) o `CAJ-{n}` sin estante. Calcula `barcode` = `{code de la sala}-{codigo normalizado}` (sin tildes, mayúsculas, lo que no sea `[A-Z0-9]` pasa a `-`: `Mesa 1 Cajón` → `E301-MESA-1-CAJON`). `422` en `codigo` si el normalizado supera 12 caracteres, queda vacío o ya existe en la sala («Ya existe un cajón con el código {CODIGO} en esta sala.»). Registra `created_by` / `updated_by`. | ✅ Implementado |
| `GET` | `/api/cajones/{id}` | Todos (`auth`) | Detalle del cajón con su ubicación padre y total de productos almacenados. | ✅ Implementado |
| `PUT / PATCH` | `/api/cajones/{id}` | `DIR-01`, `PAN-01` | Actualiza código, descripción o mueve el cajón de ubicación; `barcode` se recalcula si cambia `codigo` o `location_id` (mismas validaciones que el alta). Actualiza `updated_by`. | ✅ Implementado |
| `GET` | `/api/cajones/by-code/{code}` | `DIR-01`, `PAN-01` | Búsqueda exacta por `barcode` (escaneo), sin distinguir mayúsculas. `CajonResource` con `location` (incluye `code`). `404`: «No existe un cajón con el código {code}.» | ✅ Implementado |
| `GET` | `/api/cajones/{id}/label` | `DIR-01`, `PAN-01` | PDF de etiqueta 50x30 mm (código de barras Code128 + código), igual que la de unidades. Archivo `etiqueta-{barcode}.pdf`. Con `?orientation=portrait` devuelve la misma etiqueta girada 90° en página 30x50 (la web la pide así en Firefox). | ✅ Implementado |
| `DELETE` | `/api/cajones/{id}` | `DIR-01` | Elimina un cajón. `422` con `products_count` si tiene productos asignados. | ✅ Implementado |
| `POST` | `/api/cajones/bulk-delete` | `DIR-01` | Borrado masivo.<br>**Body:** `ids` (array), `partial` (opcional). Sin `partial`, si alguno tiene productos responde `422` con `blocked_ids`, `blocked_cajones` y `deletable_ids` y no borra nada. Con `partial: true` borra los libres (`deleted_ids`, `deleted_count`) e informa los bloqueados. | ✅ Implementado |

### 2.2 Mapa de salas: zonas y estantes (`FU-02` / `REQ-22`)

> Plan y contrato en `BackEnd-SGIA/docs/mapa-salas.md`. Medidas y posiciones en **centímetros enteros** desde la esquina superior izquierda de la sala; `width` es el largo del mueble y `depth` su fondo, sin rotar. Con `rotation: 90` el rectángulo ocupado es `(x, y, depth, width)`. El **estante** es el mueble del plano y agrupa **cajones**; no es el alias de cajones que se retiró. Lecturas para todo usuario autenticado; escritura `DIR-01` y `PAN-01`, sin restricción por pañol.

| Método | Endpoint | Roles Permitidos | Descripción / Parámetros | Estado |
|---|---|---|---|:---:|
| `GET` | `/api/locations/{id}/map` | Todos (`auth`) | Plano de la sala en un pedido: `location` (`id`, `code`, `nombre`, `tipo`, `map_width_cm`, `map_height_cm`, `has_dimensions`; sin medidas usa 1000 × 600 y `has_dimensions: false`), `zonas[]` (por `nombre`), `estantes[]` (por `codigo`, con `cajones[]` `{id, codigo, barcode, products_count, units_count}`, `items_count` y `has_critical_stock`) y `cajones_sin_estante_count`. `products_count` cuenta insumos activos; `units_count`, unidades de equipo o maqueta que no están `dado_de_baja` (el producto equipo no se cuenta). | ✅ Implementado |
| `PATCH` | `/api/locations/{id}` | `DIR-01`, `PAN-01` | Además acepta `map_width_cm` y `map_height_cm` (100–10 000), **siempre juntos**. `422` en `map_width_cm` si un estante o zona quedaría afuera: «El estante {CODIGO} quedaría fuera de la sala.» `LocationResource` suma ambos campos (`null` si no se definieron). | ✅ Implementado |
| `GET` | `/api/estantes` | Todos (`auth`) | Paginado (`per_page` 1–200, 50 por defecto). Filtros `location_id` y `search` (código o nombre). Cada estante como en `/map`. | ✅ Implementado |
| `GET` | `/api/estantes/{id}` | Todos (`auth`) | Estante como en `/map`. | ✅ Implementado |
| `POST` | `/api/estantes` | `DIR-01`, `PAN-01` | **Body:** `location_id`, `codigo` (se normaliza como el del cajón: `est a1` → `EST-A1`; ≤ 12, único por sala), `nombre?` (≤ 80), `descripcion?`, `zona_id?` (de la misma sala), `width`, `depth` (20–2000), `rotation?` (0 o 90), `x?`, `y?` (juntos). Sin `x`/`y` lo ubica en el primer hueco libre en una rejilla de 10 cm (dentro de la zona si viene y cabe; si no, en la sala). `422` en `x`: «El estante queda fuera de la sala.», «Se superpone con el estante {CODIGO}.» (bordes que se tocan no cuentan) o «No hay espacio libre en la sala para un estante de esas medidas.» `201`. | ✅ Implementado |
| `PATCH` | `/api/estantes/{id}` | `DIR-01`, `PAN-01` | Parcial: `codigo`, `nombre`, `descripcion`, `zona_id` (`null` lo saca de la zona), `width`, `depth`, `rotation`, `x`, `y`. Valida límites y superposición con los valores resultantes. `location_id` distinto → `422` «Un estante no se puede mover a otra sala.» | ✅ Implementado |
| `DELETE` | `/api/estantes/{id}` | `DIR-01`, `PAN-01` | `204`. `422` en `estante` con `cajones_count` si tiene cajones: «El estante tiene {n} cajones; muévelos antes de eliminarlo.» | ✅ Implementado |
| `GET` | `/api/estantes/{id}/contents` | Todos (`auth`) | Pop-up: `estante` (como en `/map`), `zona` `{id, nombre}` o `null`, `location` `{id, code, nombre}` y `cajones[]` `{id, codigo, barcode, descripcion, productos[], unidades[]}`. `productos`: insumos activos por `name` (`id`, `name`, `type`, `barcode`, `quantity`, `stock_minimo`, `is_critical`). `unidades`: agrupadas por producto, por `product_name` (`product_id`, `product_name`, `type`, `total`, `by_status` con `disponible`, `prestado` y `en_reparacion`, siempre las tres). | ✅ Implementado |
| `GET` | `/api/zonas` | Todos (`auth`) | Sin paginar. Filtro `location_id`. `{id, location_id, nombre, x, y, width, depth}`. | ✅ Implementado |
| `POST` | `/api/zonas` | `DIR-01`, `PAN-01` | **Body:** `location_id`, `nombre` (≤ 60, único por sala sin distinguir mayúsculas), `x`, `y`, `width`, `depth` (50–10 000). Puede superponerse con otras zonas. `422` en `x`: «La zona queda fuera de la sala.» `201`. | ✅ Implementado |
| `PATCH` | `/api/zonas/{id}` | `DIR-01`, `PAN-01` | Parcial (mover y redimensionar), validado con los valores resultantes; `location_id` inmutable. | ✅ Implementado |
| `DELETE` | `/api/zonas/{id}` | `DIR-01`, `PAN-01` | `204`; sus estantes quedan con `zona_id: null`. | ✅ Implementado |
| `POST` / `PATCH` | `/api/cajones` | `DIR-01`, `PAN-01` | Aceptan `estante_id` (nullable, de la misma sala: `422` «El estante no pertenece a la sala del cajón.»). El `barcode` no cambia. Si el cajón cambia de sala sin `estante_id`, queda sin estante. `CajonResource` suma `estante_id` y `estante: {id, codigo}` (en listado, detalle, alta y edición). | ✅ Implementado |
| `GET` | `/api/cajones` | Todos (`auth`) | Filtros nuevos `estante_id` y `sin_estante=1`. | ✅ Implementado |
| `POST` / `PATCH` | `/api/cajones` | `DIR-01`, `PAN-01` | Aceptan `lleno` (`boolean`, opcional; `false` por defecto, `422` si no es booleano). Es informativo: no bloquea asignar productos ni unidades. `CajonResource`, `estante.cajones[]` (en `/api/locations/{id}/map` y `/api/estantes`) y `cajones[]` de `/api/estantes/{id}/contents` suman `lleno` (`docs/cajones-llenos.md`). | ✅ Implementado |

---

### 3. Inventario y Productos (`FU-02` / `REQ-03`, `REQ-04`, `REQ-05`)

| Método | Endpoint | Roles Permitidos | Descripción / Parámetros | Estado |
|---|---|---|---|:---:|
| `GET` | `/api/products` | Todos (`auth`) | Listado paginado de productos con relaciones eager loaded (`supplier`, `location`).<br>**Query Params:** `search` (nombre, código de barras, código maestro o descripción), `type` (`equipo` \| `insumo`), `area`, `is_active`, `supplier_id`, `location_id`, `sala`, `cajon`, `critical_only`, `storeroom_id` (suma `available_in_storeroom` a cada producto; `422` si no existe), `per_page`. | ✅ Implementado |
| `POST` | `/api/products` | `DIR-01`, `PAN-01` | Alta de producto. Si no se envía código de barras, genera automáticamente uno único tipo Code128 (`SGIA-XXXXXXXX`). Si se envían `sala` y `cajon`, crea/asocia la ubicación física automáticamente. **`category_id` es obligatorio.** Un `insumo` sin `barcode` recibe `INS-{carrera}-000001` y exige `career_id` (con código); un `equipo`/`maqueta` con `quantity > 0` exige `career_id` y cajón (`cajon_id` o `sala` + `cajon`) y crea esas unidades (`units: [{serial_number}]` opcional). Campos nuevos: `career_id`, `maintenance_priority` (`A`\|`B`\|`C`), `requires_calibration`, `maintenance_frequency_months`, `reference_price`. Opcionales del maestro de Oracle (también en la edición, se borran con `null`): `master_code` (código `Art`, p. ej. `OF33075`; máx. 30, letras, números, `.`, `-`, `_`; se guarda en mayúsculas; **único**) y `oracle_category_id` (de `GET /api/oracle-categories`). La respuesta suma `master_code`, `oracle_category_id` y `oracle_category` (`{id, name}` o `null`). **Código de activo** (`codigo_activo`, mismo formato que `master_code`, no único): solo equipos y maquetas, y va en cada **unidad**. En el alta, `codigo_activo` se asigna a todas las unidades creadas (`-01`, `-02` si se repite) y `units[i].codigo_activo` da uno propio a cada una; después se cambia con `PATCH /api/equipment-units/{id}` o al agregar unidades (`POST /api/products/{id}/units`). Los insumos no llevan (`422`); `PATCH /api/products/{id}` solo acepta `codigo_activo: null` para borrar uno antiguo de insumo. La respuesta del producto mantiene `codigo_activo` (antiguo o `null`) y `?search=` busca también en las unidades (código de activo y código de unidad). Si el código de activo ya lo tiene otra unidad del producto (p. ej. `AF-9-02`), `422` en `codigo_activo`. Las unidades reciben códigos `EQP-AP-012456-01` (`docs/codigos-unidad.md`). Opcionales en insumos y equipos (también en la edición, se borran con `null`): `brand` (marca) y `model` (modelo), máx. 100; salen en la respuesta, en `?search=` y en las fichas PDF. Una maqueta no los lleva (`422`). **Maquetas:** cada `units[i]` acepta `component_unit_ids` (equipos disponibles que se montan en esa maqueta) y `supplies` (`[{product_id, quantity}]`, insumos que se descuentan del stock); si una pieza falla no se crea nada (`422` en `units.{i}.component_unit_ids` o `units.{i}.supplies`; `docs/maqueta-componentes.md`).<br>**Body:** `type` (opcional: `equipo` \| `insumo`, por defecto `equipo`), `name`, `description`, `barcode` (opcional), `quantity`, `stock_minimo`, `supplier_id`, `sala`, `cajon`, `area`, `photo_url`, `is_active`. | ✅ Implementado |
| `GET` | `/api/products/{id}` | Todos (`auth`) | Detalle de un producto con sus relaciones. | ✅ Implementado |
| `PUT / PATCH` | `/api/products/{id}` | `DIR-01`, `PAN-01` | Edición de producto (incluido `type`, que acepta `maqueta`). En `equipo`/`maqueta` `quantity*` está prohibido (`422`: se calcula desde las unidades); `insumo` → `equipo` genera las unidades desde los contadores; `equipo` con unidades → `insumo` es `422`. Al modificar stock o stock mínimo, evalúa y dispara alertas de stock automáticamente. | ✅ Implementado |
| `PATCH` | `/api/products/{id}/condition` | `DIR-01`, `PAN-01` | Mueve cantidades entre disponible, taller y baja (**solo insumos**; en `equipo`/`maqueta` responde `422` y se usa `PATCH /api/equipment-units/{id}/status`).<br>**Body:** `action` (`send_to_repair`, `repaired`, `write_off`), `quantity`, `source` (`stock` \| `repair`, obligatorio en `write_off`). `422` si no hay unidades suficientes en el origen. | ✅ Implementado |
| `PATCH` | `/api/products/{id}/status` | `DIR-01`, `PAN-01` | Activa o desactiva un producto del inventario. Es la única forma de retirarlo: no existe `DELETE /api/products/{id}` (`405`).<br>**Body:** `is_active` (`true` \| `false`). | ✅ Implementado |
| `GET` | `/api/products/{id}/location` | Todos (`auth`) | Obtiene la sala, cajón y descripción de ubicación física de un producto. | ✅ Implementado |
| `PATCH` | `/api/products/{id}/location` | `DIR-01`, `PAN-01` | Asigna o actualiza la ubicación física.<br>**Body:** `location_id` o combinación de `sala` y `cajon` con `descripcion` opcional. | ✅ Implementado |
| `GET` | `/api/products/{id}/barcode` | Todos (`auth`) | Retorna el código de barras del producto, su representación vectorial en SVG y su formato Data URI / HTML. | ✅ Implementado |
| `GET` | `/api/products/{id}/label` | `DIR-01`, `PAN-01` | PDF de etiqueta 50x30 mm (código de barras + código en texto) para impresora térmica. Solo insumos; `422` para equipo/maqueta (usar la etiqueta por unidad). Con `?orientation=portrait` devuelve la misma etiqueta girada 90° en página 30x50 (la web la pide así en Firefox). | ✅ Implementado |

---

#### 3.1 Unidades de equipo (`equipo` y `maqueta`)

> Los productos `equipo` y `maqueta` se gestionan por **unidades** (`equipment_units`), cada una con su código (`EQP-{carrera}-000001` / `MAQ-{carrera}-000001`), serie opcional y cajón. `quantity`, `quantity_in_repair` y `quantity_written_off` del producto se **derivan** de las unidades (las `prestado` no suman). Lectura: todos; alta/edición/estado: `DIR-01`, `PAN-01`; borrado: `DIR-01`. Estados: `disponible`, `prestado` (solo por préstamos), `en_reparacion`, `dado_de_baja` (final).

| Método | Endpoint | Roles Permitidos | Descripción / Parámetros | Estado |
|---|---|---|---|:---:|
| `GET` | `/api/products/{id}/units` | Todos (`auth`) | Unidades del producto, paginadas.<br>**Query Params:** `status`, `cajon_id`, `location_id`, `search` (código o serie), `per_page`. | ✅ Implementado |
| `POST` | `/api/products/{id}/units` | `DIR-01`, `PAN-01` | Crea una unidad (`code` y `serial_number` opcionales) o varias con `count` (máx. 200, `serial_numbers[]` opcional). `cajon_id` obligatorio; el producto necesita una carrera con código. `422` si es insumo. `201`. | ✅ Implementado |
| `GET` | `/api/equipment-units` | Todos (`auth`) | Listado global.<br>**Query Params:** `product_id`, `product_type` (`equipo` \| `maqueta`), `status` (incluye `en_maqueta`), `cajon_id`, `location_id`, `storeroom_id`, `search`, `maintenance_due` (próxima mantención vencida), `per_page`. | ✅ Implementado |
| `GET` | `/api/equipment-units/by-code/{code}` | Todos (`auth`) | Búsqueda exacta por código (escaneo móvil), sin distinguir mayúsculas. `404` si no existe. | ✅ Implementado |
| `GET` | `/api/equipment-units/{id}` | Todos (`auth`) | Detalle con producto, cajón, sala, pañol, préstamo activo (`active_loan`), `parent_unit` (`{id, code, product_name}` si está montado en una maqueta) `components` (equipos montados) y `supplies` (insumos usados), si es una maqueta. `active_loan` viene `null` para un `PAN-01` si el préstamo es de otro pañol. | ✅ Implementado |
| `PATCH` | `/api/equipment-units/{id}` | `DIR-01`, `PAN-01` | Edita `code`, `serial_number`, `cajon_id`, `last_maintenance_at`, `next_maintenance_at`. `status` y `product_id` prohibidos (`422`). Al mover una maqueta de cajón la siguen sus equipos montados; un equipo montado no cambia de cajón (`422`). | ✅ Implementado |
| `PATCH` | `/api/equipment-units/{id}/status` | `DIR-01`, `PAN-01` | Cambia el estado con la máquina de estados; `prestado` solo por préstamos y `en_maqueta` solo por los endpoints de componentes (`422`). Una maqueta con equipos o insumos no se da de baja (`422`). **Body:** `status`. | ✅ Implementado |
| `POST` | `/api/equipment-units/{id}/components` | `DIR-01`, `PAN-01` | Monta equipos en una unidad de **maqueta** (`docs/maqueta-componentes.md`). **Body:** `unit_ids` (1 a 50). Cada uno debe ser una unidad de `equipo` `disponible` y sin maqueta (`422` en `unit_ids`); quedan `en_maqueta`, en el cajón de la maqueta y fuera del stock prestable. Responde la maqueta con `components`. | ✅ Implementado |
| `DELETE` | `/api/equipment-units/{id}/components/{componentId}` | `DIR-01`, `PAN-01` | Quita el equipo de la maqueta: vuelve a `disponible` en el cajón de la maqueta. Responde `200` con la maqueta y sus `components` (no borra nada). `422` si no está montado en esa maqueta. | ✅ Implementado |
| `POST` | `/api/equipment-units/{id}/supplies` | `DIR-01`, `PAN-01` | Usa un insumo en una unidad de **maqueta**: descuenta `quantity` de su stock (si ya estaba, suma). **Body:** `product_id` (insumo activo), `quantity` (≥ 1). `422` si no es insumo o no alcanza el stock. Responde la maqueta con `supplies` (`id`, `product_id`, `product_name`, `barcode`, `brand`, `model`, `quantity`). | ✅ Implementado |
| `POST` | `/api/equipment-units/{id}/supplies/{supplyId}/remove` | `DIR-01`, `PAN-01` | Quita el insumo de la maqueta. **Body:** `outcome`: `devuelto` (la cantidad vuelve al stock) o `gastado` (se consumió; el stock no cambia). El registro queda con `removed_at` y `removal_outcome` (no se borra) y sale en la hoja de vida. Responde `200` con la maqueta. | ✅ Implementado |
| `DELETE` | `/api/equipment-units/{id}` | `DIR-01` | `204`; `422` si está prestada, tiene préstamos, mantenciones o informes, está montada en una maqueta o tiene (o tuvo) equipos o insumos. | ✅ Implementado |
| `GET` | `/api/equipment-units/{id}/barcode` | Todos (`auth`) | Código de la unidad en SVG, Data URI y HTML. | ✅ Implementado |
| `GET` | `/api/equipment-units/{id}/label` | `DIR-01`, `PAN-01` | PDF de etiqueta 50x30 mm (código de barras + código de la unidad) para impresora térmica. Con `?orientation=portrait` devuelve la misma etiqueta girada 90° en página 30x50 (la web la pide así en Firefox). | ✅ Implementado |
| `GET` | `/api/equipment-units/{id}/technical-sheet` | Todos (`auth`) | PDF con la hoja de vida: producto (con marca y modelo), maqueta en la que está montado o equipos montados (maquetas), ubicación (pañol/sala/estante), mantención, préstamos, mantenciones (con resultado), documentos vigentes e informes. `DIR-01` y `PAN-01` ven todos los informes; el resto, solo los que reportó. | ✅ Implementado |
| `GET` | `/api/equipment-units/{id}/maintenance-sheet` | Todos (`auth`) | **Ficha técnica de la unidad** (`ficha-tecnica-{código}.pdf`): PDF «Ficha de registro de mantenimiento de equipo» con el formulario de INACAP (carta, logo, sin el estilo Trazo): datos del equipo (marca y modelo del producto; código de proyecto en blanco, el sistema no lo guarda), mantenciones finalizadas con fecha `dd/mes/aaaa` en la columna preventiva (preventiva y calibración) o correctiva, actividad = checklist aprobado (`REV-A , REV-B , REV-C , PRFG`) y debajo la actividad realizada (`activity_description`; en registros antiguos sin ella, `technical_notes`), empresa (`Interno` si no hay proveedor externo), OC y costo; filas en blanco y firma para llenar a mano. | ✅ Implementado |
| `GET` | `/api/equipment-units/{id}/reports` | `DIR-01`, `PAN-01` | Informes de la unidad (JSON paginado o `?format=pdf`). | ✅ Implementado |

---

### 4. Escaneo de Facturas vía OCR (`FU-02` / `REQ-03`)

| Método | Endpoint | Roles Permitidos | Descripción / Parámetros | Estado |
|---|---|---|---|:---:|
| `POST` | `/api/invoices/scan` | `DIR-01` | Procesa documento o imagen de factura (PDF, PNG, JPG, WEBP de hasta 10MB) y extrae número de factura, proveedor sugerido y lista de borradores de productos con cantidades y precios para su posterior confirmación. Lectura con AWS Textract (`AnalyzeExpense`); si falla, respaldo local con `pdftotext` (PDF digital) o Tesseract (imagen / PDF escaneado), que es heurístico: el borrador puede venir incompleto (`invoice_number`/`supplier_name` nulos, `draft_products` vacío). `503` si Textract y el lector local fallan. | ✅ Implementado |
| `POST` | `/api/products/scan-invoice` | `DIR-01` | Alias idéntico de `POST /api/invoices/scan`. | ✅ Implementado |

---

### 4.1 Presupuestos anuales (`FU-03` / `REQ-16`)

| Método | Endpoint | Roles Permitidos | Descripción / Parámetros | Estado |
|---|---|---|---|:---:|
| `GET` | `/api/budgets` | `DIR-01` | Lista paginada. Filtros `year`, `career_id`, `per_page`. `DIR-01` (director del Área de Informática) ve todas las carreras. | ✅ Implementado |
| `GET` | `/api/budgets/summary` | `DIR-01` | Ejecución por carrera/año (sin paginar): `initial_amount`, `reserved_amount`, `consumed_amount`, `available_amount`, `free_amount`, `execution_percent`. Filtros `year`, `career_id`. | ✅ Implementado |
| `GET` | `/api/budgets/{id}/movements` | `DIR-01` | Ledger paginado (más reciente primero). Filtros `type`, `from`, `to`, `purchase_id`, `invoice_intake_id`, `per_page`. | ✅ Implementado |
| `GET` | `/api/budgets/{id}/spending` | `DIR-01` | Gasto de ingresos `confirmado` agrupado: `group_by=product` (por defecto) \| `product_type` \| `supplier` (solo ingresos ligados a una compra). `422` si `group_by` es otro. Respuesta `{annual_budget_id, group_by, total, data:[{id, label, quantity, amount}]}`. | ✅ Implementado |
| `GET` | `/api/budgets/{id}/monthly` | `DIR-01` | 12 meses desde el ledger: `{annual_budget_id, year, data:[{month, reserved, consumed, restored}]}`. `year` opcional (año calendario; por defecto el del presupuesto). | ✅ Implementado |
| `GET` | `/api/budgets/{id}` | `DIR-01` | Detalle con `career`, `reserved_amount`, `free_amount` (= `available_amount` − `reserved_amount`, lo gastable), `consumed_amount` e `invoice_intakes` (solo confirmados). | ✅ Implementado |
| `POST` | `/api/budgets` | `DIR-01` | Ingreso manual por carrera: `career_id`, `year`, `initial_amount` (> 0). `available_amount` arranca igual al inicial; registra el movimiento `asignacion_inicial`. `422` si ya existe esa carrera + año. | ✅ Implementado |
| `PATCH` | `/api/budgets/{id}` | `DIR-01` | `initial_amount`; `available_amount = initial − consumido` (la reserva no lo baja). `422` si el nuevo monto no cubre consumido + reservado. Registra un movimiento `ajuste`. | ✅ Implementado |
| `DELETE` | `/api/budgets/{id}` | `DIR-01` | `204`. `422` si tiene ingresos de facturas o compras. | ✅ Implementado |

### 4.2 Ingreso de facturas con descuento de presupuesto (`FU-03` / `REQ-17`)

| Método | Endpoint | Roles Permitidos | Descripción / Parámetros | Estado |
|---|---|---|---|:---:|
| `POST` | `/api/invoice-intakes` | `DIR-01` | `multipart`: `file` (PDF/PNG/JPG/WEBP, 10 MB), `annual_budget_id` (opcional), `purchase_request_code` (opcional, flujo nuevo: `SC-AAAA-NNNN`; liga la factura a la OC vigente de esa solicitud, que debe estar `con_oc`, **aunque su reserva ya se haya liberado** por una factura anterior anulada; `422` en `purchase_request_code` si no; si además viene `purchase_id` y no es esa OC, `422` en `purchase_id`), `purchase_id` (opcional: compra del mismo presupuesto, si se omite el presupuesto se usa el de la compra; no cancelada y con reserva vigente; `422` si no). Si no se envía presupuesto ni compra, el OCR intenta detectar la **carrera** en el texto (nombre o sigla `ISD`/`II`/`IC`/`AP`; si aparecen varias o ninguna, no adivina) y usa el presupuesto de esa carrera del año en curso. Guarda el archivo en disco privado, corre el OCR y crea el ingreso en `borrador`; los ítems detectados quedan en `raw_ocr_payload.items`. Si el OCR no está disponible el borrador queda sin ítems (`raw_ocr_payload.ocr_available = false`). `without_purchase` (opcional, booleano): **factura directa**, llegó sin orden de compra; se guarda en el borrador y prohíbe `purchase_id` y `purchase_request_code` (`422`). Si la carrera detectada no tiene presupuesto propio, se usa el único presupuesto del año de otra carrera de su **área**. Sin OC indicada ni `without_purchase`, si el proveedor leído tiene **una sola** OC asociable (del presupuesto elegido, si viene) queda puesta en el borrador (`purchase_id`, su presupuesto y `raw_ocr_payload.purchase_detected: true`); con varias no se elige ninguna. `201`. Límite 10/min. | ✅ Implementado |
| `GET` | `/api/invoice-intakes` | `DIR-01` | Filtros `status` (`borrador`/`confirmado`/`anulado`), `annual_budget_id`, `from`, `to`, `per_page`. | ✅ Implementado |
| `GET` | `/api/invoice-intakes/{id}` | `DIR-01` | Detalle con `annual_budget` e `items` (con `product`). | ✅ Implementado |
| `GET` | `/api/invoice-intakes/{id}/file` | `DIR-01` | Descarga autenticada del archivo (disco privado). `404` si no tiene. | ✅ Implementado |
| `POST` | `/api/invoice-intakes/{id}/confirm` | `DIR-01` | `document_number`, `purchase_request_code` (opcional, igual que en la subida; resuelve el `purchase_id`). Si la OC ligada viene de una solicitud de compra, la solicitud pasa a `facturada` (y vuelve a `con_oc` si se anula la factura). `annual_budget_id` (**obligatorio si el borrador no tiene presupuesto**, es decir `needs_budget: true`; si viene, reemplaza al del borrador), `items: [{product_id, quantity, unit_price, detected_name?, cajon_id?}]`. En una transacción descuenta el presupuesto e ingresa el stock: `insumo` suma `quantity`; `equipo`/`maqueta` crea `quantity` unidades (`cajon_id` obligatorio). Si el ingreso está ligado a una compra, libera su reserva y consume el monto real (la diferencia vuelve al disponible). `422` en `document_number` si ya hay otra factura vigente con ese número y proveedor. Si el total supera `free_amount` (tras liberar la reserva propia): `422 {message, code:'over_budget', over_by, free_amount, total}`: no se puede confirmar por sobre lo libre, ni siquiera `DIR-01` (`allow_over_budget` se retiró dic 2026 y se ignora). `422` si no está en `borrador`, si falta `cajon_id` o si no hay presupuesto (`errors.annual_budget_id`). Ya no existen facturas confirmadas sin descuento. `without_purchase` (opcional; si se omite, el del borrador): con `true` no se asocia ninguna OC (ni automática) y se descuenta del presupuesto aunque tenga OC pendientes con reserva (sin él, `422` en `purchase_id` pidiendo elegir una); prohíbe `purchase_id` y `purchase_request_code`. El recurso trae `detected_career_id`, `needs_budget` y `without_purchase`. | ✅ Implementado |
| `POST` | `/api/invoice-intakes/{id}/cancel` | `DIR-01` | `reason` (obligatorio, 5 a 500 caracteres; `422` si falta): se guarda en `cancellation_reason` del ingreso y en la auditoría (`invoice_intake.cancelled`, visible para `AD-01`). `borrador` → `anulado`, o `confirmado` → `anulado` con reversa completa (todo o nada): resta stock de insumos, da de baja las unidades creadas y repone el monto (`reposicion`). `422` en `items` si un insumo quedaría bajo 0, una unidad no está `disponible` / tiene préstamos o es anterior a la trazabilidad; `422` en `status` si ya está anulado. La compra ligada no cambia de estado. | ✅ Implementado |

---

### 5. Alertas de Stock Crítico (`FU-02` / `REQ-06`)

| Método | Endpoint | Roles Permitidos | Descripción / Parámetros | Estado |
|---|---|---|---|:---:|
| `GET` | `/api/alerts/critical-stock` | `DIR-01`, `PAN-01` | Listado paginado de alertas activas generadas automáticamente cuando un producto llega a `stock_minimo + 5` (warning) o a `<= stock_minimo` (critical).<br>**Query Params:** `alert_type` (`warning` \ Antes de listar, las alertas abiertas se igualan al stock real del inventario (una por producto activo en umbral, con su tipo y cifras actuales; se cierran las repuestas, duplicadas o de productos inactivos). La respuesta incluye `counts: {active, critical, warning, resolved}` con los totales reales, independientes de filtros y paginación. Una alerta atendida a mano no reaparece hasta que cambie el stock del producto. Cada alerta trae `open_purchase_request: {id, code, status} \| null`: la solicitud de compra del producto que no esté `cancelada` ni `facturada` (la más antigua si hay varias). | `critical`), `is_resolved` (`false` por defecto), `per_page`. | ✅ Implementado |
| `PATCH` | `/api/alerts/{id}/resolve` | `DIR-01`, `PAN-01` | Marca manualmente una alerta de stock como resuelta. | ✅ Implementado |
| `POST` | `/api/alerts/{id}/dismiss` | `DIR-01`, `PAN-01` | Quita la alerta solo de la campana del usuario, sin resolverla (`204`, idempotente; `404` si no existe). Con `GET /api/alerts/critical-stock?exclude_dismissed=1` la lista y `counts.active/critical/warning` excluyen las alertas que ese usuario quitó; sin el parámetro, nada cambia (`docs/exportaciones-y-campana.md`). | ✅ Implementado |

---

### 6. Compras y Adquisiciones (`FU-03` / `REQ-08`)

> Máquina de estados de las órdenes (`App\Services\PurchaseStateMachine`): **`pendiente` → `en_camino` → `completa`**. **Las OC se crean solo desde la solicitud de compra** (`POST /api/purchase-requests/{id}/order`, §6.1). `POST /api/purchases` **se retiró** (Fase 7; respondía con cotizaciones del flujo antiguo): ahora `405`. Las OC históricas conservan `quotation_id`.

| Método | Endpoint | Roles Permitidos | Descripción / Parámetros | Estado |
|---|---|---|---|:---:|
| `GET` | `/api/purchases` | `DIR-01`, `PAN-01` | Listado paginado de órdenes de compra con proveedor e ítems.<br>**Query Params:** `status` (alias `estado`: `pendiente`, `en_camino`, `completa`, `cancelada`), `supplier_id`, `quotation_id`, `search` (código, guía o factura), `per_page` (1-100). | ✅ Implementado |
| `GET` | `/api/purchases/{id}/trace` | `DIR-01`, `PAN-01` | Cadena de auditoría de la OC: `{purchase, purchase_request (o null en compras históricas; con items, areas y quotations), quotations[], invoices[], budget_movements[], stock_entries[{product_id, name, quantity}]}` (stock de facturas confirmadas). | ✅ Implementado |
| `GET` | `/api/purchases/{id}` | `DIR-01`, `PAN-01` | Detalle de la orden de compra, sus ítems adquiridos, la cotización de origen y las transiciones permitidas (`allowed_transitions`). | ✅ Implementado |
| `PATCH` | `/api/purchases/{id}/status` | `DIR-01`, `PAN-01` | Transición de estados según la máquina (`pendiente` → `en_camino` → `completa`); una transición inválida responde `422` con los estados permitidos. Al pasar a `completa` registra `received_at` y notifica al pañolero para el ingreso físico a stock.<br>**Body:** `status` (alias `estado`). | ✅ Implementado |
| `POST` | `/api/purchases/{id}/cancel` | `DIR-01` (compras con presupuesto) | Cancela una compra `pendiente` o `en_camino` y libera su reserva. `422` desde `completa`/`cancelada`, y `422` en `status` si la OC es de una solicitud de compra (se cancela con `POST /api/purchase-requests/{id}/cancel`). `PATCH .../status` no acepta `cancelada`. | ✅ Implementado |
| `POST` | `/api/purchases/{id}/arrival-scan` | `DIR-01`, `PAN-01` | Marca la orden como `completa` al escanear la guía de despacho / factura de llegada: extrae el número de factura vía OCR, guarda el documento escaneado y notifica al pañolero (PAN-01).<br>**Body (multipart o JSON):** `document` (PDF, PNG, JPG o WEBP hasta 10MB), `guide_number`, `invoice_number` (al menos uno de los tres). | ✅ Implementado |
| `GET` | `/api/purchases/{id}/arrival-document` | `DIR-01`, `PAN-01` | Descarga autenticada del documento de llegada (almacenado en disco privado). El recurso de la compra incluye `arrival_document_url`. | ✅ Implementado |

---

### 6.1 Solicitudes de compra (nuevo flujo de compras)

> Plan y decisiones: `NUEVO-FLUJO-COMPRAS.md`. Máquina de estados (`App\Services\PurchaseRequestStateMachine`): **`borrador` → `aprobada` → `enviada` → `cotizada` → `con_oc` → `facturada`**; `cancelada` desde cualquiera salvo `facturada`. Único estado final: `cancelada`. Vueltas automáticas: `cotizada → enviada` (se quitó una cotización y quedan < 3) y `facturada → con_oc` (se anuló la factura). Lectura `DIR-01`, `PAN-01`; **toda escritura solo `DIR-01`** (`AD-01` → `403` también en lectura). Una transición inválida responde `422` en `status`. Claves JSON exactas en `TASKS/front-end.md`.

| Método | Endpoint | Roles Permitidos | Descripción / Parámetros | Estado |
|---|---|---|---|:---:|
| `GET` | `/api/purchase-requests` | `DIR-01`, `PAN-01` | Listado paginado (más nuevas primero) con `items.product`, `annual_budget`, `creator`, `order` y `quotations_count`.<br>**Query Params:** `status`, `code` (parcial), `from`/`to` (fecha de creación), `per_page`. | ✅ Implementado |
| `GET` | `/api/purchase-requests/areas` | `DIR-01`, `PAN-01` | Enum de áreas de proveedor: `{data: [{value, label}]}`. | ✅ Implementado |
| `POST` | `/api/purchase-requests` | `DIR-01` | Crea en `borrador` con código `SC-AAAA-NNNN` (correlativo por año).<br>**Body:** `annual_budget_id` (obligatorio, **del año en curso**; `422` si es de otro año), `items[{product_id, quantity}]` (≥1, producto sin repetir, `quantity` ≥ 1), `notes`. `201` con el detalle. | ✅ Implementado |
| `GET` | `/api/purchase-requests/{id}` | `DIR-01`, `PAN-01` | `annual_budget` trae su `career` (también en el listado). Detalle: `items`, `areas`, `suppliers` (contactados, con estado del correo), `quotations` (con `items` y `supplier`), `order` (OC con `items`, `supplier` e `invoices`), `annual_budget`, `creator`, `approver`. | ✅ Implementado |
| `PATCH` | `/api/purchase-requests/{id}` | `DIR-01` | Solo en `borrador` (`422` en `status` si no). **Body:** `items` (reemplaza todos), `notes`, `annual_budget_id` (del año en curso, igual que al crear). | ✅ Implementado |
| `POST` | `/api/purchase-requests/{id}/approve` | `DIR-01` | `borrador → aprobada`; registra `approved_by`/`approved_at` y notifica a `PAN-01` (broadcast + correo), que recibirá la compra. | ✅ Implementado |
| `POST` | `/api/purchase-requests/{id}/send` | `DIR-01` | **Body:** `areas[]` (≥1, enum, sin repetir). Contacta a **todos los proveedores activos** de esas áreas (uno en varias áreas recibe 1 correo) y envía el correo. `aprobada → enviada`. `422` en `status` si no está aprobada; `422` en `areas` si no hay proveedores activos. Responde `{message, emails_sent, emails_failed, purchase_request}`. Throttle `sensitive`. | ✅ Implementado |
| `POST` | `/api/purchase-requests/{id}/resend` | `DIR-01` | Reintenta solo los correos que no salieron (`enviada` o `cotizada`). Misma respuesta que `send`. | ✅ Implementado |
| `POST` | `/api/purchase-requests/{id}/quotations` | `DIR-01` | `multipart`: `supplier_id` (debe estar entre los contactados), `file` (PDF, PNG, JPG, WEBP, DOC(X), XLS(X); 10 MB; disco privado), `total` (> 0), `received_at` (opcional, por defecto ahora), `items[N][purchase_request_item_id]` + `items[N][unit_price]` (**uno por cada ítem de la solicitud**). Solo en `enviada`/`cotizada`. Una por proveedor (`422` en `supplier_id`). Al llegar a 3 pasa a `cotizada`. Responde `201` `{quotation, purchase_request}`. | ✅ Implementado |
| `GET` | `/api/purchase-requests/{id}/quotations/{q}/file` | `DIR-01`, `PAN-01` | Descarga autenticada del archivo (blob). `404` si la cotización no es de la solicitud. | ✅ Implementado |
| `DELETE` | `/api/purchase-requests/{id}/quotations/{q}` | `DIR-01` | Quita una cotización mal subida, **solo antes de elegir** (`422` en `quotation` si ya hay elegida). Si quedan < 3, `cotizada → enviada`. `204`. | ✅ Implementado |
| `POST` | `/api/purchase-requests/{id}/select-quotation` | `DIR-01` | **Body:** `quotation_id` (de esta solicitud). Elección libre (no tiene que ser la más barata, sin motivo). `422` en `quotation_id` con menos de 3 subidas. Se puede cambiar hasta subir la OC. | ✅ Implementado |
| `POST` | `/api/purchase-requests/{id}/order/scan` | `DIR-01` | `file` (PDF/imagen, 10 MB). Lee la OC y la compara con la cotización elegida; no guarda. 10 por minuto. Devuelve `order_number` (`IP8344`, `IPN614947` o `null`), `readable` (se obtuvo texto), `supplier` `{ expected, detected, matches: bool \| null }` (por RUT o nombre; `null` si no se reconoció), `items[]` `{ purchase_request_item_id, product_name, detected_name: string \| null }` (solo lo cotizado) y `matches` (proveedor y todos los productos encontrados). | ✅ Implementado |
| `POST` | `/api/purchase-requests/{id}/order` | `DIR-01` | `multipart`: `order_number` (número de la OC emitida fuera del sistema), `file` (PDF/imagen, 10 MB). Exige cotización elegida (`422` en `quotation_id`). Crea la `Purchase` (`pendiente`, proveedor y precios de la cotización elegida, `total` = total de la cotización), **reserva** ese total (`422` en `total` si supera lo libre, sin efectos) y pasa a `con_oc`. `201` con el detalle. | ✅ Implementado |
| `GET` | `/api/purchase-requests/{id}/order/file` | `DIR-01`, `PAN-01` | Descarga autenticada del archivo de la OC. `404` si no hay. | ✅ Implementado |
| `POST` | `/api/purchase-requests/{id}/cancel` | `DIR-01` | Cancela desde `borrador`…`con_oc`. Con OC, la cancela y libera la reserva; `422` en `status` si la OC ya está `completa` (llegó por guía). | ✅ Implementado |

---

### 7. Proveedores (`FU-03` / `REQ-07`)

| Método | Endpoint | Roles Permitidos | Descripción / Parámetros | Estado |
|---|---|---|---|:---:|
| `GET` | `/api/suppliers` | `DIR-01`, `PAN-01` | Listado paginado de empresas proveedoras.<br>**Query Params:** `category`, `area` (`informatica` \| `diseno` \| `telecomunicaciones` \| `ciberseguridad`; `422` si no es válida), `is_active`, `search` (nombre, contacto o correo), `per_page` (1-100). Incluye `products_count` y `areas`. | ✅ Implementado |
| `POST` | `/api/suppliers` | `DIR-01` | Crear proveedor.<br>**Body:** `name`, `areas[]` (**obligatorio**, ≥1, sin tope, valores del enum, sin repetir), `contact_name`, `email`, `phone`, `category` (texto libre, en retiro), `is_active`, `rut` (opcional, único, con dígito verificador), `address` (opcional). | ✅ Implementado |
| `GET` | `/api/suppliers/{id}` | `DIR-01`, `PAN-01` | Detalle del proveedor y su historial de productos suministrados. | ✅ Implementado |
| `PUT / PATCH` | `/api/suppliers/{id}` | `DIR-01` | Actualizar información del proveedor. `areas[]` reemplaza las áreas (≥1); si se omite se conservan, salvo que el proveedor aún no tenga ninguna (proveedores anteriores al flujo nuevo): entonces es obligatoria (`422`). | ✅ Implementado |
| `DELETE` | `/api/suppliers/{id}` | `DIR-01` | Eliminar proveedor; si tiene productos asociados solo se desactiva, preservando el historial de inventario. | ✅ Implementado |
| `PATCH` | `/api/suppliers/{id}/status` | `DIR-01` | Activar o suspender proveedor.<br>**Body:** `is_active` (`true` \| `false`). | ✅ Implementado |

---

### 8. Cotizaciones del flujo antiguo — solo lectura (`FU-03` / `REQ-07`)

> **Solo lectura (historial del flujo antiguo).** Las escrituras se retiraron en la Fase 7 del nuevo flujo de compras: `POST /api/quotations` (`405`), `POST /api/quotations/{id}/resend`, `PATCH /api/quotations/{id}/status` y `PATCH /api/quotations/{id}/responses` (`404`). Las tablas `quotations`, `quotation_items`, `quotation_suppliers` y `quotation_offer_items` y sus datos se conservan. Las cotizaciones nuevas se suben en la solicitud de compra (§6.1). `allowed_transitions` viene siempre `[]`.

| Método | Endpoint | Roles Permitidos | Descripción / Parámetros | Estado |
|---|---|---|---|:---:|
| `GET` | `/api/quotations` | `DIR-01` | Historial de cotizaciones emitidas con ítems y proveedores contactados.<br>**Query Params:** `status` (alias `estado`: `pendiente`, `aceptada`, `rechazada`, `convertida`), `search` (código de la cotización o de la OC asociada), `per_page`. Cada fila trae `purchase_code` (código de la OC a la que se convirtió, o `null`). | ✅ Implementado |
| `GET` | `/api/quotations/{id}` | `DIR-01` | Detalle de la cotización (con `responded_suppliers`, `min_quotations` y `meets_min_quotations`): ítems, proveedores contactados con su respuesta (`status`, `offer_total`, `responded_at`), orden de compra generada y transiciones permitidas. | ✅ Implementado |

---

### 9. Préstamos Remotos (Pre-reservas Docente) (`FU-04` / `REQ-09`)

> Máquina de estados de los préstamos (`App\Services\LoanStateMachine`): **`pendiente` → `en_proceso` → `procesado`**, con salida a `rechazado` (operaciones del pañol en la sección 10). El docente solo crea y consulta sus propias solicitudes.

| Método | Endpoint | Roles Permitidos | Descripción / Parámetros | Estado |
|---|---|---|---|:---:|
| `POST` | `/api/loans/requests` | `PRO-01` | Solicita préstamo remoto de insumos/equipos para clases. Genera código único (`REM-<año>-XXXXXX`) y responde **"Solicitud enviada correctamente."** junto al registro creado (claves `data` y `loan`) en estado `pendiente`. Valida que cada producto exista, esté activo y tenga stock suficiente (contra el stock actual: no considera otras solicitudes ni el rango horario; el stock se descuenta al aprobar). En equipos y maquetas solo cuentan las unidades `disponible` del pañol pedido. El profesor es siempre el usuario autenticado (`user_id`/`teacher_id` del cuerpo se ignoran).<br>**Body (cliente nuevo):** `career_id` (obligatorio, cualquier carrera), `subject` (alias `asignatura`, máx. 255), `loan_date` (alias `fecha`, `AAAA-MM-DD`, hoy o futura), `start_time` y `end_time` (`HH:MM`; el término posterior al inicio), `storeroom_id` (pañol que prepara la solicitud), `location_id` (laboratorio: `sala` o `taller` de ese pañol), `items` (array con `product_id` único y `quantity` ≥ 1, mínimo 1), `due_date`, `notes` (opcionales). `room` y `time_block` se rellenan solos (nombre del laboratorio y `HH:MM - HH:MM`).<br>**Cliente antiguo:** sin `location_id` ni `storeroom_id`, con `room` (alias `sala`) y `time_block` en texto libre; si `time_block` es `HH:MM - HH:MM` se derivan las horas; si llegan `start_time`/`end_time`, `time_block` se ignora y se regenera. Cae en el pañol por defecto. Ver `docs/solicitud-prestamo-profesor.md`. | ✅ Implementado |
| `GET` | `/api/loans/requests` | `PRO-01` | Listado paginado de las solicitudes **propias** del docente autenticado.<br>**Query Params:** `estado` (alias `status`: `pendiente`, `en_proceso`, `procesado`, `rechazado`), `storeroom_id`, `career_id`, `loan_date` (`AAAA-MM-DD`), `per_page` (1-100). Cada solicitud trae `career`, `storeroom`, `location`, `start_time`, `end_time`, `teacher` e `items` con `product`. | ✅ Implementado |
| `GET` | `/api/loans/my-requests` | `PRO-01` | Alias idéntico de `GET /api/loans/requests` (referencia del catálogo original). | ✅ Implementado |
| `DELETE` | `/api/loans/requests/{id}` | `PRO-01` | Cancela (elimina) una solicitud **propia** en estado `pendiente`. `204` sin cuerpo; `403` si es ajena; `422` si ya no está pendiente. | ✅ Implementado |

---

### 10. Operación de Préstamos en Pañol (`FU-04` / `REQ-10`)

| Método | Endpoint | Roles Permitidos | Descripción / Parámetros | Estado |
|---|---|---|---|:---:|
| `GET` | `/api/loans/pending` | `PAN-01` | Solicitudes remotas en estado `pendiente` por despachar; cada ítem devuelve la **cantidad solicitada**, el **stock disponible** (`available_stock`) y la **ubicación física** (`location`: `sala`, `cajon`, `descripcion`).<br>**Cola por pañol:** `PAN-01` ve solo las solicitudes de su pañol (`users.storeroom_id`, o el pañol por defecto si no tiene). Cada solicitud trae pañol, laboratorio, horario y carrera.<br>**Query Params:** `per_page` (1-100). | ✅ Implementado |
| `GET` | `/api/loans/{id}/review` | `PAN-01` | Revisión previa a la aprobación, sin reservar nada: por ítem, `has_units`, `available_quantity`, `shortage`, `suggested_units` (las que asignaría el sistema) y `available_units` (todas las disponibles del pañol), cada unidad con `cajon` y `location`; los insumos traen la ubicación del producto. Más `can_approve` y `storeroom`. Pendiente: unidades libres en el horario del préstamo con margen de 30 min (`docs/reserva-por-horario.md`). También sirve antes de entregar una aprobada (`en_proceso`): `suggested_units` son las ya asignadas que están en el pañol (completadas con otras si alguna no ha vuelto), `missing_units` las asignadas que aún no vuelven, `available_units` las entregables y `shortage` cuenta solo equipos y maquetas (cambio de último minuto con `POST /api/loans/{id}/deliver` e `items`). `422` en `status` si no está `pendiente` ni `en_proceso`. Ver `docs/revision-solicitud-prestamo.md`. `PAN-01`: solo de su pañol (`403` si es de otro). | ✅ Implementado |
| `POST` | `/api/loans/{id}/approve` | `PAN-01` | Aprueba la solicitud. **Body opcional:** `items: [{item_id, unit_ids}]` con las unidades elegidas en la revisión (`422` en `items.{i}.item_id` o `items.{i}.unit_ids` si no corresponden; deben ser del pañol del préstamo y estar libres en su horario con margen de 30 min). En los equipos/maquetas no indicados asigna unidades libres automáticas, solo del pañol del préstamo (`422` si no alcanzan). Las unidades quedan **reservadas** para el horario y siguen en su estado; pasan a `prestado` al entregar (`docs/reserva-por-horario.md`). La respuesta trae en `loan.items[].units[]` el `cajon` y la `location` de cada unidad asignada: **descuenta el stock** de los insumos (transacción con bloqueo de filas, 422 si no alcanza) y **notifica al solicitante**. Pasa a `en_proceso` y registra `approved_by` / `approved_at`. Evalúa además las alertas de stock (REQ-06). `PAN-01`: solo de su pañol (`403` si es de otro). | ✅ Implementado |
| `POST` | `/api/loans/{id}/reject` | `PAN-01` | Rechaza la solicitud con **motivo obligatorio** y **notifica al solicitante**. No descuenta stock.<br>**Body:** `rejection_reason` (alias `motivo`, mínimo 5 caracteres). `PAN-01`: solo de su pañol (`403` si es de otro). | ✅ Implementado |
| `POST` | `/api/loans/checkout` | `PAN-01` | Registra un **préstamo presencial directo** (`items.*.unit_ids` opcional para equipos/maquetas, `storeroom_id` opcional; las unidades deben ser del pañol del préstamo: `storeroom_id`, el del pañolero o el por defecto): crea el préstamo `procesado` con código (`PRE-<año>-XXXXXX`), descuenta stock atómicamente y guarda profesor/estudiante, ítems, asignatura, sala y fecha.<br>**Estudiante (REQ-20):** `student_id` **o** `student_rut` (no ambos) liga el préstamo al estudiante y toma de él `borrower_name`/`borrower_document`; si el RUT no existe se crea el estudiante (con `borrower_name` si viene). Un `borrower_document` con RUT válido también crea/reutiliza el estudiante. La respuesta trae `student_id` y `student`.<br>**Body:** `borrower_name` (alias `solicitante`; obligatorio sin `student_id`/`student_rut`), `borrower_document` (alias `credencial`, opcional), `student_id`, `student_rut`, `items` (`product_id` + `quantity`, mínimo 1), `subject` (alias `asignatura`), `career_id` (**obligatorio**), `room` (alias `sala`), `loan_date` (alias `fecha`), `due_date`, `time_block`, `notes` opcionales. `PAN-01`: solo en su pañol (`403` si `storeroom_id` es de otro). Un estudiante desactivado no recibe préstamos (`422` en `student_id`, también si llega por RUT). | ✅ Implementado |
| `POST` | `/api/loans/{id}/deliver` | `PAN-01` | Confirma la entrega material al docente (`en_proceso` → `procesado`; cuerpo opcional `items: [{item_id, unit_ids}]` reemplaza las unidades asignadas por las realmente entregadas; toda unidad entregada debe estar `disponible` en el pañol y libre en el horario, si no `422` en `items` o `items.{i}.unit_ids`), registra `processed_by` / `processed_at` y notifica al solicitante. **Nuevo respecto del catálogo original**, necesario para cerrar el ciclo del préstamo remoto. `PAN-01`: solo de su pañol (`403` si es de otro). | ✅ Implementado |
| `POST` | `/api/loans/checkin` | `PAN-01` | Registra la devolución con escaneo de ítems de un préstamo `procesado` (`docs/codigos-ubicacion.md`); admite devoluciones parciales.<br>**Body:** `loan_id`, `general_notes` (opcional), `items[]` con `item_id` o `product_id`, `condition` (`bueno`, `optimo`, `regular`, `dañado`, `extraviado`, `consumido`) y `damaged` (bool; fuerza `dañado` si el estado era bueno), más:<br>• **Equipo/maqueta:** `units: [{id, cajon_id}]` (obligatorio, ≥1; `unit_ids` ya no existe). Solo se devuelven las enviadas; cada una queda en el cajón escaneado (`bueno`/`regular` → `disponible`, `dañado` → `en_reparacion` en ese cajón). `cajon_id` obligatorio salvo `extraviado` (→ `dado_de_baja`, no cambia de cajón). Varias filas pueden apuntar al mismo ítem con distinta condición; una unidad no puede repetirse. Sin `units`: `422` en `items.{i}.units` («Escanea las unidades que se devuelven.»); sin cajón: `422` en `items.{i}.units.{j}.cajon_id` («Escanea el cajón donde se guarda la unidad {code}.»).<br>• **Insumo:** `cajon_id` obligatorio salvo `extraviado` o todo consumido (`422` en `items.{i}.cajon_id`). Si el producto tiene cajón y se escaneó otro: `422` («{producto} se guarda en el cajón {CODIGO}; escanea ese cajón o reubica el producto.»); si no tenía, queda registrado (`cajon_id` y `location_id`). `bueno`/`regular` reintegran stock; `dañado` suma a `quantity_in_repair`; `extraviado` a `quantity_written_off`; `consumido` (se gastó: pegamento, cinta) con `consumed_quantity` opcional (entero ≥1, por defecto todo lo prestado; más que lo prestado: `422` en `items.{i}.consumed_quantity`): lo consumido no vuelve ni cuenta como baja y el resto reintegra stock, por eso pide `cajon_id` si `consumed_quantity` es menor que lo prestado. El ítem trae `consumed_quantity`. `consumido` en un equipo/maqueta: `422` en `items.{i}.condition`.<br>• **Enviar a mantención** (`send_to_maintenance: true` en la fila, solo equipo/maqueta): las unidades no llevan cajón (conservan el suyo), quedan `en_reparacion` con `return_condition` `danado` y a cada una se le abre una mantención `en_curso` correctiva con medios propios a nombre de quien recibe, ligada a su informe de novedades abierto más reciente (que pasa a `en_reparacion`); `units[].notes` (opcional, máx. 1000) va como nota técnica (si falta: «Devuelta dañada de un préstamo.»). En un insumo: `422` en `items.{i}.send_to_maintenance`.<br>• Todo cajón debe ser de una sala del pañol del préstamo: `422` «El cajón {CODIGO} no pertenece al pañol del préstamo.». Solo aplica a las unidades: el cajón registrado de un insumo puede estar en otro pañol.<br>Cuando todos los ítems volvieron, el préstamo trae `returned_at`. La respuesta trae los ítems con `cajon` (incluye `barcode`) y las unidades con su `cajon` actualizado. `PAN-01`: solo préstamos de su pañol (`403` si es de otro). | ✅ Implementado |

---

### 11. Historial y Auditoría de Préstamos (`FU-04` / `REQ-11`)

> El listado y el detalle devuelven el **campo explícito `status`** junto a los booleanos `is_pending`, `is_in_progress`, `is_processed` y `is_rejected` y el `status_label` correspondiente, para que el cliente aplique su estilo visual y diferencie de un vistazo los préstamos **`procesados`** de los que siguen **`en_proceso`**.

| Método | Endpoint | Roles Permitidos | Descripción / Parámetros | Estado |
|---|---|---|---|:---:|
| `GET` | `/api/loans` | `PAN-01`, `DIR-01` | Historial de préstamos con ítems (stock disponible y ubicación) y solicitante.<br>**Query Params:** `estado` (alias `status`: `pendiente`, `en_proceso`, `procesado`, `rechazado`), `insumo` (alias `product` o `product_id`: nombre/código del producto en los ítems), `profesor` (alias `teacher` / `borrower`: nombre del docente o de quien retira), `sala` (alias `room`), `career_id`, `storeroom_id`, `location_id`, `loan_date`, `tipo` (alias `type`: `remoto` \| `presencial`), `search` (código o asignatura), `atrasado` (alias `overdue`: solo entregados, no devueltos y vencidos), `devuelto` (alias `returned`), `per_page` (1-100). `estado` o `tipo` inválidos responden `422`. Cada unidad trae `open_incident_report` (`{id, code}` del informe de novedades sin cerrar más reciente, o `null`). `PAN-01` ve solo los préstamos de su pañol, también si filtra por otro `storeroom_id`; `DIR-01` ve todos. | ✅ Implementado |
| `GET` | `/api/loans/{id}` | `PAN-01`, `DIR-01` | Detalle de un préstamo (con `subject` y `career`): ítems con producto y ubicación física (en equipos/maquetas, `units[].cajon`, `units[].location` y `units[].open_incident_report` de cada unidad), solicitante, quién aprobó y quién entregó, motivo de rechazo y `allowed_transitions`. `PAN-01`: solo de su pañol (`403` si es de otro). | ✅ Implementado |
| `GET` | `/api/loans/export` | `DIR-01`, `PAN-01` | Exporta el historial en `format=csv` (por defecto), `format=excel` o `xlsx` (libro `.xlsx` real, hoja «Préstamos» con cabecera en negrita, fila congelada y autofiltro; `docs/exportaciones-y-campana.md`) o `format=pdf`. Otro `format` → `422`. Acepta `from`, `to` (fecha del préstamo) y los mismos filtros de `GET /api/loans`. El `.xlsx` suma las hojas «Detalle» (una fila por unidad o insumo prestado) e «Info», con fechas reales de Excel y tope de 10.000 filas (`docs/reportes-excel.md`); CSV y PDF, máximo 5.000 filas. `PAN-01` exporta solo los préstamos de su pañol. | ✅ Implementado |

### 11.1 Estudiantes (`FU-04` / `REQ-20`)

> RUT normalizado `12345678-K` (sin puntos, DV en mayúscula) y único. Lectura y escritura: `PAN-01`. **No se borran** (auditoría): se desactivan con `PATCH /api/students/{id}/status`. `AD-01`, `PRO-01` y `DIR-01` → `403`.

| Método | Endpoint | Roles Permitidos | Descripción / Parámetros | Estado |
|---|---|---|---|:---:|
| `GET` | `/api/students` | `PAN-01` | Listado paginado con `career` y `loans_count`.<br>**Query Params:** `search` (RUT con o sin puntos, o nombre), `career_id`, `is_active` (`1`/`0`), `per_page`. Cada estudiante trae `is_active`. | ✅ Implementado |
| `GET` | `/api/students/by-rut/{rut}` | `PAN-01` | Búsqueda exacta para el checkout; acepta `12.345.678-5`, `12345678-5` o `123456785`. `404` si no existe. | ✅ Implementado |
| `POST` | `/api/students` | `PAN-01` | **Body:** `rut` (obligatorio, dígito verificador validado, único), `full_name`, `email`, `career_id` (opcionales). `201`. | ✅ Implementado |
| `GET` | `/api/students/{id}` | `PAN-01` | Detalle con `career` y `loans_count`. | ✅ Implementado |
| `PATCH` | `/api/students/{id}` | `PAN-01` | Mismos campos que el alta, todos opcionales. | ✅ Implementado |
| `PATCH` | `/api/students/{id}/status` | `PAN-01` | Activa o desactiva sin borrar; conserva su historial de préstamos.<br>**Body:** `is_active` (`true` \| `false`). Responde el estudiante. | ✅ Implementado |
| `GET` | `/api/students/{id}/loans` | `PAN-01` | Historial de préstamos del estudiante (paginado, más reciente primero; mismo formato que `GET /api/loans`). `PAN-01` ve solo los préstamos de su pañol. | ✅ Implementado |

---

### 12. Fichas Técnicas de Equipos (`FU-05` / `REQ-12`)

| Método | Endpoint | Roles Permitidos | Descripción / Parámetros | Estado |
|---|---|---|---|:---:|
| `GET` | `/api/equipment/{id}/technical-sheet` | Todos (`auth`) | Fichas técnicas de **todas las unidades** del producto en un PDF: el formulario INACAP de `/api/equipment-units/{id}/maintenance-sheet`, una hoja por unidad (tope 200); sin unidades, una hoja sin serie. Ya no lleva proveedor, foto ni novedades (siguen en la hoja de vida de la unidad). | ✅ Implementado |
| `GET` | `/api/equipment/{id}/reports` | Todos (`auth`) | Informes de novedades del equipo, paginados en JSON o en PDF con `?format=pdf`.<br>**Query Params:** `severity` (`leve`, `media`, `critica`), `status`, `per_page` (1-100). | ✅ Implementado |

### 12.1 Mantenciones (`FU-05` / `REQ-18`)

> Máquina de estados (`App\Services\MaintenanceRecordStateMachine`): **`en_curso` → `finalizada` | `anulada`** (ambas finales). Lectura `DIR-01`, `PAN-01`; escritura `PAN-01`; `PRO-01` → `403`. Mientras hay una mantención `en_curso`, la unidad está `en_reparacion` y `PATCH /api/equipment-units/{id}/status` responde `422`.

| Método | Endpoint | Roles Permitidos | Descripción / Parámetros | Estado |
|---|---|---|---|:---:|
| `GET` | `/api/maintenance-records` | `DIR-01`, `PAN-01` | Listado paginado, ordenado por prioridad de mantención del producto (`A` primero) y fecha de inicio (reciente primero). Incluye `equipment_unit.product`, `responsible`, `external_supplier`.<br>**Query Params:** `equipment_unit_id`, `product_id`, `career_id` (carrera del producto; `422` si no es entero), `sin_carrera=1` (productos sin carrera), `status`, `maintenance_type`, `execution_mode`, `from`, `to` (fecha de inicio), `per_page`. | ✅ Implementado |
| `GET` | `/api/maintenance-records/summary` | `DIR-01`, `PAN-01` | Mantenciones por carrera del producto. `data` = `{careers: [{career_id, name, code, total, by_status: {en_curso, finalizada, anulada}, units, due}], total: {total, by_status, units, due}}`. Incluye todas las carreras (en cero si no hay) y `Sin carrera` (`career_id` null) solo si hay registros o faltantes. `units` = unidades distintas con mantención. `due` = faltantes: unidades con `next_maintenance_at` vencida que no están `en_reparacion` ni `dado_de_baja` (estado actual, no lo filtran las fechas).<br>**Query Params:** `year`, `from`, `to` (fecha de inicio; `to` ≥ `from`, si no `422`). | ✅ Implementado |
| `GET` | `/api/maintenance-records/{id}` | `DIR-01`, `PAN-01` | Detalle con unidad (cajón, sala, pañol), responsable, proveedor, informe asociado y `documents`. | ✅ Implementado |
| `GET` | `/api/equipment-units/{id}/maintenance-records` | `DIR-01`, `PAN-01` | Historial de la unidad (más reciente primero), con `documents`. | ✅ Implementado |
| `POST` | `/api/equipment-units/{id}/maintenance-records` | `PAN-01` | Abre una mantención `en_curso`; la unidad pasa a `en_reparacion` y el informe asociado a `en_reparacion`.<br>**Body:** `maintenance_type` (`preventiva` \| `correctiva` \| `calibracion`), `execution_mode` (`medios_propios` por defecto \| `externa`), `external_supplier_id` (obligatorio si `externa`), `incident_report_id` (opcional, de la misma unidad y no cerrado), `responsible_id` (opcional, por defecto el usuario autenticado), `technical_notes`. `201`.<br>`422` si la unidad está `prestado` o `dado_de_baja`, o ya tiene una mantención `en_curso` (error en `equipment_unit_id`). | ✅ Implementado |
| `POST` | `/api/equipment-units/{id}/maintenance-records/history` | `PAN-01` | Registra una mantención ya realizada (historia de la ficha en papel): queda `finalizada` / `operativo` con `started_at` = `finished_at` = `performed_at`; **no** cambia el estado de la unidad. Si es más reciente que `last_maintenance_at`, actualiza la última y la próxima mantención (salvo unidad dada de baja).<br>**Body:** `performed_at` (fecha, no futura), `maintenance_type`, `execution_mode` (`medios_propios` por defecto), `external_supplier_id` (obligatorio si `externa`), `activity_description` (obligatorio, máx. 2000), `purchase_order_number` (opcional, máx. 50), `repair_cost` (opcional), `technical_notes`. `201`. | ✅ Implementado |
| `PATCH` | `/api/maintenance-records/{id}` | `PAN-01` | Checklist y cierre técnico (solo `en_curso`; si no, `422` en `status`).<br>**Body:** `rev_a_approved`, `rev_b_approved`, `rev_c_approved` (`null` = no aplica), `pfg_approved`, `requires_additional_maintenance`, `applies_recf`, `repair_cost`, `spare_parts_used`, `technical_notes`, `activity_description` (qué se le hizo, máx. 2000), `purchase_order_number` (OC del servicio, máx. 50). | ✅ Implementado |
| `POST` | `/api/maintenance-records/{id}/finish` | `PAN-01` | **Body:** `result` (`operativo` \| `baja`), `activity_description` (**obligatorio**: qué se le hizo al equipo, en palabras), `performed_at` (opcional: fecha de realización, entre el inicio y hoy; por defecto ahora), `technical_notes` opcional. `operativo` exige REV-A, REV-B y PFG aprobadas (y REV-C si no es `null`; si no, `422` en `checklist`) y deja la unidad `disponible`; `baja` la deja `dado_de_baja`. Fija `finished_at` (= `performed_at`), `last_maintenance_at` y `next_maintenance_at` (según `maintenance_frequency_months`; nula si `baja`), cierra el informe asociado (`reparado` / `dado_de_baja`) y recalcula los contadores del producto. | ✅ Implementado |
| `POST` | `/api/maintenance-records/{id}/cancel` | `PAN-01` | `anulada`. **Body:** `reason` opcional (se agrega a `technical_notes`). La unidad y el informe vuelven al estado que tenían al abrir la mantención. | ✅ Implementado |

### 12.2 Documentos de mantenimiento (`FU-05` / `REQ-19`)

> PDF por unidad en disco privado; descarga solo por endpoint autenticado (usar `getBlob()`). Lectura y descarga `DIR-01`, `PAN-01`; subida y borrado `PAN-01`.

| Método | Endpoint | Roles Permitidos | Descripción / Parámetros | Estado |
|---|---|---|---|:---:|
| `GET` | `/api/equipment-units/{id}/maintenance-documents` | `DIR-01`, `PAN-01` | Documentos de la unidad (más reciente primero).<br>**Query Params:** `document_type`, `expiring_within_days` (vigentes que vencen en N días), `current=1` (vigentes o sin vencimiento), `per_page`. Cada documento trae `is_expired` y `file_url`. | ✅ Implementado |
| `POST` | `/api/equipment-units/{id}/maintenance-documents` | `PAN-01` | `multipart/form-data`: `document_type` (`certificado_calibracion` \| `informe_tecnico` \| `manual` \| `garantia` \| `otro`), `title`, `file` (PDF, máx. 10 MB), `valid_until` (opcional), `maintenance_record_id` (opcional, de la misma unidad). `uploaded_by` = usuario autenticado. `201`. Límite 10/min. | ✅ Implementado |
| `GET` | `/api/maintenance-documents/{id}/file` | `DIR-01`, `PAN-01` | Descarga autenticada del PDF (nombre original). `404` si el archivo no existe. | ✅ Implementado |
| `DELETE` | `/api/maintenance-documents/{id}` | `PAN-01` | `204`; borra también el archivo. | ✅ Implementado |

---

### 13. Informes de Novedades (`FU-05` / `REQ-13`)

| Método | Endpoint | Roles Permitidos | Descripción / Parámetros | Estado |
|---|---|---|---|:---:|
| `POST` | `/api/incident-reports` | **`PRO-01`, `PAN-01`** (otros roles `403`) | Informe de novedades (formulario; `multipart/form-data` si lleva foto). Límite 10/min. Reemplaza a `POST /api/equipment/{id}/reports`, que se retiró. `subject` admite asignatura o actividad.<br>**Body:** `subject` (asignatura, obligatoria), `report_date` (opcional, hoy por defecto; no futura), `location_id` (obligatorio: sala, taller o pañol; una bodega responde `422`), `problems` (lista, mínimo 1: `{type, description}` con `type` ∈ `falla_equipo` \| `falta_equipamiento` \| `falta_insumo` \| `otros`, sin repetir, y `description` obligatoria), `suggestion` (descripción o sugerencia, opcional), `signature` (PNG en base64, con o sin `data:image/png;base64,`, máx. 512 KB; obligatoria), `evidence_photo` (opcional, jpg/png/webp, 10 MB), `equipment_code` (opcional: código de una unidad, o código de barras de un insumo; `422` si no existe o si es el código del modelo de un equipo), `reported_for` (opcional, máx. 150, **solo `PAN-01`**: nombre del alumno por quien informa; otro rol `422` «Solo el pañol puede informar a nombre de otra persona.»). El nombre de quien reporta (`teacher_name`) es `reported_for` o, sin él, el usuario autenticado; `reporter` sigue siendo quien lo ingresó. Nace en `reportado` y avisa a `PAN-01` y `DIR-01`, salvo a quien lo creó. `201`. | ✅ Implementado |
| `GET` | `/api/incident-reports/mine` | `PRO-01` | Informes propios del docente, paginados.<br>**Query Params:** `status`, `per_page`. | ✅ Implementado |
| `GET` | `/api/incident-reports/{id}` | `DIR-01`, `PAN-01`, o `PRO-01` si es el dueño | Detalle con `location`, `problems` (con `label`), `product`, `equipment_unit`, `reporter`, `signature_url` y `pdf_url`. `403` si es de otro docente. | ✅ Implementado |
| `GET` | `/api/incident-reports/{id}/pdf` | igual que el detalle | PDF del formulario (casillas marcadas con X y su descripción, sugerencia, foto y firma). Requiere la extensión PHP `gd` para incrustar las imágenes; sin ella el PDF sale sin ellas. Solo informes del formulario nuevo. | ✅ Implementado |
| `GET` | `/api/incident-reports/{id}/signature` | igual que el detalle | Descarga autenticada de la firma (PNG, disco privado). `404` si no tiene. | ✅ Implementado |
| `GET` | `/api/incident-reports` | `DIR-01`, `PAN-01` | Listado global de informes, paginado, con el equipo y el reportante.<br>**Query Params:** `severity`, `status`, `product_id`, `equipment_unit_id`, `request_type`, `search` (código, título o descripción), `per_page`. | ✅ Implementado |
| `PATCH` | `/api/incident-reports/{id}/status` | `DIR-01`, `PAN-01` | Cambia el estado de atención y avisa a quien reportó, salvo que sea quien hace el cambio. **Informes del formulario nuevo:** `reportado` → `en_revision` \| `resuelto` \| `descartado`; `en_revision` y `en_reparacion` → `resuelto` \| `descartado` (finales). **Informes anteriores (por equipo):**  Transiciones: `reportado` → `en_revision` \| `en_reparacion` \| `dado_de_baja`; `en_revision` → `en_reparacion` \| `reparado` \| `dado_de_baja`; `en_reparacion` → `reparado` \| `dado_de_baja`. `reparado` y `dado_de_baja` son finales. Cada informe trae `allowed_transitions`. `422` si la transición no es válida. | ✅ Implementado |
| `GET` | `/api/incident-reports/{id}/evidence-photo` | `DIR-01`, `PAN-01`, o el docente dueño | Descarga autenticada de la foto de evidencia (disco privado). `404` si no tiene. | ✅ Implementado |
| `GET` | `/api/incident-reports/{id}/attachment` | `DIR-01`, `PAN-01`, o el docente dueño | Descarga autenticada del adjunto del informe (disco privado). Es la `attachment_url` que devuelve el informe. | ✅ Implementado |

---

### 14. Dashboards (`FU-06` / `REQ-14`)

`DIR-01`. Los dashboards usan solo GraphQL: los `GET /api/dashboard/*` (REST) se eliminaron. El período va en `timeRange` (`executiveKpis` usa `LAST_30_DAYS` por defecto y no admite `CUSTOM`) y, en `customMetric`, `limit` y `dateFrom`/`dateTo` con `CUSTOM`. Se aplica a la fecha del préstamo (`loan_date`).

| Método | Endpoint | Descripción | Estado |
|---|---|---|:---:|
| `POST` | `/api/metrics` | **GraphQL** del panel: `executiveKpis(timeRange)` (tarjetas) y `customMetric(input)` (cualquier gráfico del constructor). Cuerpo `{query, variables, operationName}`; respuesta `{data, errors}` con HTTP 200 (los errores de consulta viajan en `errors`). Límites: profundidad 6, complejidad 200, 120 solicitudes por minuto, sin introspección en producción. Matriz de entidades y dimensiones en `TASKS/front-end.md` (C1). | ✅ Implementado |

### 14.1 Dashboard personalizado (`FU-06` / `REQ-15`)

> Hasta 9 gráficos por plantilla (`position` 1–9, una por gráfico). Los gráficos sin `dashboard_template_id` forman el panel principal (también hasta 9); cada plantilla con nombre del usuario tiene los suyos. Roles: `DIR-01`; cada usuario solo ve los suyos (uno ajeno responde `404`). `entity`, `metric`, `period` y `type` aceptan los mismos valores que `customMetric` (enums `MetricEntity`, `MetricAggregation`, `TimeRange`, `ChartType`); `group_by` los de la tabla de entidades de `TASKS/front-end.md` (C1) o vacío. Cada gráfico trae `metric_input`, listo para `customMetric(input:)`.

| Método | Endpoint | Roles Permitidos | Descripción / Parámetros | Estado |
|---|---|---|---|:---:|
| `GET` | `/api/chart-templates` | `DIR-01` | Plantillas sembradas (sin paginar): `code`, `name`, `visualization_type` y la consulta por defecto (`chart_type`, `entity`, `metric`, `group_by`, `period`; nulos en las genéricas `bar`, `line`, `pie`, `kpi`). | ✅ Implementado |
| `GET` | `/api/me/dashboard-templates` | `DIR-01` | Plantillas de dashboard propias (`id`, `name`, `description`, `charts_count`, `max_charts`), ordenadas por nombre. | ✅ Implementado |
| `POST` | `/api/me/dashboard-templates` | `DIR-01` | **Body:** `name` (obligatorio, único por usuario, ≤100), `description`. `201`; `422` si el nombre se repite. | ✅ Implementado |
| `GET` / `PATCH` | `/api/me/dashboard-templates/{id}` | `DIR-01` | Detalle / renombrar. Una ajena responde `404`. | ✅ Implementado |
| `DELETE` | `/api/me/dashboard-templates/{id}` | `DIR-01` | `204`. Borra también los gráficos de la plantilla. | ✅ Implementado |
| `GET` | `/api/me/charts` | `DIR-01` | Gráficos propios ordenados por `position`, con `template`. `?dashboard_template_id=N` los de esa plantilla (sin el parámetro, el panel principal). `?active=1` solo los visibles. | ✅ Implementado |
| `POST` | `/api/me/charts` | `DIR-01` | **Body:** `chart_template_id` (obligatorio), `dashboard_template_id` (plantilla propia; sin ella va al panel principal), `custom_title`, `type`, `position`, `entity`, `metric`, `group_by`, `period`, `date_from`/`date_to` (solo `CUSTOM`), `is_active`. Lo no enviado se hereda de la plantilla; `position` por defecto = primera libre. `201`. `422` si la posición está ocupada, ya tiene 5, la combinación no es válida o el gráfico ya existe. Un usuario no puede tener dos gráficos iguales (mismos `type`, `entity`, `metric`, `group_by`, `period`, `date_from` y `date_to`; el título no cuenta y los ocultos también valen): `422` en `chart`. | ✅ Implementado |
| `PUT` | `/api/me/charts/positions` | `DIR-01` | Reordena en bloque en una transacción (permite intercambiar).<br>**Body:** `positions: [{id, position}]`, `dashboard_template_id` opcional (ámbito del reorden; sin él, el panel principal). `422` si un id no es propio o dos quedarían en la misma posición. Responde la lista ordenada. | ✅ Implementado |
| `GET` | `/api/me/charts/{id}` | `DIR-01` | Detalle de un gráfico propio. | ✅ Implementado |
| `PATCH` | `/api/me/charts/{id}` | `DIR-01` | Edita cualquier campo salvo `user_id` y `dashboard_template_id` (`422`); `is_active: false` lo oculta sin borrarlo. Cambiar `chart_template_id` toma la consulta de la nueva plantilla. Una posición ocupada → `422`. Cambiar la consulta hasta igualarla a otro gráfico propio → `422` en `chart`. | ✅ Implementado |
| `DELETE` | `/api/me/charts/{id}` | `DIR-01` | `204`. | ✅ Implementado |

### 15. Reportes Excel por pantalla (`docs/reportes-excel.md`)

Todos responden un `.xlsx` (`Content-Disposition: attachment; filename="<prefijo>-AAAAMMDD-HHMMSS.xlsx"`) con las hojas de datos y una hoja «Info» final (reporte, usuario, rol, fecha, filtros aplicados en texto, filas por hoja y aviso si se cortó). Aceptan los mismos filtros que su listado (sin `page`/`per_page`); sin filtros sale el reporte completo visible para el rol. Cada hoja de operaciones lleva la columna «Año» junto a su fecha; años e ID van sin separador de miles. Tope de 10.000 filas por hoja: si se corta, `X-Report-Truncated: 1` (expuesta por CORS junto con `Content-Disposition`). `403` por rol, `422` por filtro inválido. Los reportes con datos personales (estudiantes, auditoría, usuarios, monitoreo) dejan un registro `report.export` en `audit_logs` (`auditable_type=report`, filtrable en `GET /api/audit-logs`).

| Método | Endpoint | Roles Permitidos | Descripción / Parámetros | Estado |
|---|---|---|---|:---:|
| `GET` | `/api/products/export` | `DIR-01`, `PAN-01` | Inventario: hojas «Productos» y «Unidades». Filtros de `GET /api/products`: `search`, `type`, `area`, `is_active`, `critical_only`, `sala`, `cajon`, `cajon_id`, `location_id`, `supplier_id`. | ✅ Implementado |
| `GET` | `/api/equipment-units/export` | `DIR-01`, `PAN-01` | Unidades de equipos y maquetas: hoja «Unidades» (producto, categoría, estado, pañol, sala, cajón, mantenciones, préstamos). Filtros de `GET /api/equipment-units`: `search`, `product_id`, `status`, `cajon_id`, `location_id`, `storeroom_id`, `maintenance_due`. | ✅ Implementado |
| `GET` | `/api/alerts/export` | `DIR-01`, `PAN-01` | Alertas de stock: hoja «Alertas» (con la solicitud de compra abierta del producto). `alert_type`, `is_resolved` (sin él, solo abiertas, como la bandeja), `exclude_dismissed`. | ✅ Implementado |
| `GET` | `/api/maintenance-records/export` | `DIR-01`, `PAN-01` | Mantenciones: hoja «Mantenciones». `career_id`, `sin_carrera`, `from`, `to`, `status`, `maintenance_type`, `execution_mode`, `product_id`, `equipment_unit_id`. | ✅ Implementado |
| `GET` | `/api/incident-reports/export` | `DIR-01`, `PAN-01` | Informes de novedades: hoja «Informes» (con los problemas del formulario). `search`, `status`, `severity`, `request_type`, `product_id`, `equipment_unit_id`. | ✅ Implementado |
| `GET` | `/api/students/export` | `PAN-01` | Estudiantes: hoja «Estudiantes» (RUT, correo, préstamos totales y en curso). `search`, `career_id`, `is_active`. Se audita. | ✅ Implementado |
| `GET` | `/api/purchase-requests/export` | `DIR-01` | Solicitudes de compra: hojas «Solicitudes» (fechas por etapa, total, OC) e «Ítems». `status`, `code`, `from`, `to`. | ✅ Implementado |
| `GET` | `/api/purchases/export` | `DIR-01` | Órdenes de compra: hojas «Órdenes» e «Ítems». Filtros de `GET /api/purchases` (`status`/`estado`, `supplier_id`, `quotation_id`, `search`, `linkable`). | ✅ Implementado |
| `GET` | `/api/invoice-intakes/export` | `DIR-01` | Facturas: hojas «Facturas» e «Ítems». `status`, `annual_budget_id`, `from`, `to`, más `purchase_id` y `purchase_request_code`. | ✅ Implementado |
| `GET` | `/api/budgets/export` | `DIR-01` | Presupuestos: hojas «Resumen» (inicial, reservado, gastado, saldo, disponible, % de ejecución) y «Movimientos». `year` (sin año, todos), `career_id`. | ✅ Implementado |
| `GET` | `/api/suppliers/export` | `DIR-01` | Proveedores: hoja «Proveedores». `search`, `area`, `category`, `is_active`. | ✅ Implementado |
| `GET` | `/api/locations/export` | `DIR-01`, `PAN-01`, `AD-01` | Ubicaciones: hojas «Dónde está cada cosa» (una fila por unidad e insumo: pañol, sala, zona, estante, cajón y su código, lleno, código, producto, serie, estado, cantidad), «Cajones» y «Salas». Filtros de `GET /api/locations` (`search`, `tipo`, `storeroom_id`) más `location_id`; sin filtros suma al final los insumos «Sin ubicación». | ✅ Implementado |
| `GET` | `/api/audit-logs/export` | `AD-01` | Auditoría: hoja «Eventos» (cambios «campo: antes → después», IP, navegador). Filtros de `GET /api/audit-logs`. Se audita. | ✅ Implementado |
| `GET` | `/api/users/export` | `AD-01` | Usuarios: hoja «Usuarios». Filtros de `GET /api/users`: `search`, `role`, `area`, `career_id`, `storeroom_id`, `is_active`. Se audita. | ✅ Implementado |
| `GET` | `/api/monitoring/export` | `AD-01` | Monitoreo: hojas «Inicios de sesión» (`hours` 1–168, por defecto 24), «Fallidos» (`email`, `ip_address`, `reason`) y «Sesiones activas». Se audita. | ✅ Implementado |
| `GET` | `/api/me/report-subscriptions` | `DIR-01`, `PAN-01`, `AD-01` | Suscripciones de reportes por correo del usuario, con `meta.mail_enabled`. | ✅ Implementado |
| `POST` | `/api/me/report-subscriptions` | `DIR-01`, `PAN-01`, `AD-01` | Suscribirse a un reporte (`report_id`, `title`, `path`, `params`, `frequency`: `weekly`/`monthly`/`semester`); valida con la vista previa (`403`/`422`), máx. 20, sin duplicados. | ✅ Implementado |
| `PATCH` / `DELETE` | `/api/me/report-subscriptions/{id}` | `DIR-01`, `PAN-01`, `AD-01` | Cambiar frecuencia, pausar/reanudar (`is_active`) o quitar una suscripción propia. | ✅ Implementado |
| `POST` | `/api/me/report-subscriptions/{id}/send` | `DIR-01`, `PAN-01`, `AD-01` | «Enviar ahora» el último período completo (`202`, en cola; `throttle:sensitive`). | ✅ Implementado |
| `POST` | `/api/me/reports/email` | `DIR-01`, `PAN-01`, `AD-01` | «Enviar por correo» el reporte de la pantalla, una vez y ya, al correo del usuario (`report_id`, `title`, `path`, `params`, `from`, `to`); `200 { message }`, `422` si el rol no puede ese reporte o los filtros no valen (`throttle:sensitive`). No crea suscripción. | ✅ Implementado |

---

## 🟡 Endpoints Pendientes (Por Implementar)

| Método | Endpoint Planificado | Roles Previstos | Descripción | Ver |
|---|---|---|---|---|
| `GET` / `PUT` | `/api/equipment/{id}/specs` | Todos / `DIR-01` | Especificaciones técnicas, manual, fecha de compra y vida útil. | REQ-12 |
| `GET` | `/api/products?storeroom_id={id}` | Todos (`auth`) | Parámetro nuevo del listado: cada producto suma `available_in_storeroom` (unidades `disponible` del pañol en equipos y maquetas; `quantity` en insumos). No excluye productos; sin el parámetro, la respuesta no cambia. `422` si `storeroom_id` no es válido. | `docs/disponibilidad-por-panol.md` |
| `GET` | `/api/<recurso>/export?preview=1` | Los de cada export | Vista previa en JSON de las mismas hojas (cabeceras, tipos, 20 filas, total, totales, Info). No se audita. | `docs/centro-reportes.md` |
| `GET` | `/api/reports/period` | `DIR-01`, `PAN-01` | Informe del período: «Resumen general» + préstamos, mantenciones, novedades y alertas (`from`, `to` obligatorios; `career_id`, `storeroom_id`). | `docs/centro-reportes.md` |
| `GET` | `/api/me/report-downloads` | `DIR-01`, `PAN-01`, `AD-01` | Últimas 20 descargas de reportes del usuario (para «Repetir»). | `docs/centro-reportes.md` |
| `GET` | `/api/reports/top-suppliers` | `DIR-01` | Proveedores con más compras: ranking por monto de las órdenes del período (sin canceladas) + hoja «Órdenes» (`from`, `to` obligatorios; `career_id`, `top`). | `docs/reportes-rankings.md` |
| `GET` | `/api/reports/top-teachers` | `DIR-01`, `PAN-01` | Profesores con más préstamos: ranking por préstamos del período (sin rechazados) + hoja «Préstamos»; PAN-01 solo su pañol (`from`, `to` obligatorios; `career_id`, `storeroom_id`, `tipo`, `top`). | `docs/reportes-rankings.md` |
| `GET` | `from`/`to` en `/alerts`, `/incident-reports`, `/purchases`, `/budgets/export`, `/monitoring/export`; `estado`, `oracle_category_id` en `/products`; `search` en `/alerts/critical-stock` | — | Parámetros nuevos (aditivos) en listados y exports. | `docs/centro-reportes.md` |

---

## 📊 Resumen

Fuente de verdad: `php artisan route:list --path=api` (214 rutas, contando las variantes `PUT`/`PATCH`). Las filas con `PUT/PATCH` o alias comparten el mismo controlador. Los endpoints pendientes están listados arriba.

## Carga masiva de inventario (implementado, `docs/carga-masiva-inventario.md`)

| Método | Endpoint | Roles | Descripción |
|---|---|---|---|
| `POST` | `/api/products/import/preview` | `DIR-01`, `PAN-01` | `rows[]` (con `row`) y `assignments`; devuelve por fila estado, errores, avisos (`warnings`), `has_units`, `location_id`, `cajon_id` y coincidencia, y valores desconocidos. No escribe. |
| `POST` | `/api/products/import` | `DIR-01`, `PAN-01` | Igual, con `rows.*.action` (`crear`, `omitir`, `sumar`, `actualizar`). Devuelve contadores y filas con error. 10 por minuto. |

## Lectura de cotizaciones (implementado, `docs/cotizaciones-lectura-comparacion.md`)

| Método | Endpoint | Roles | Descripción |
|---|---|---|---|
| `POST` | `/api/purchase-requests/{id}/quotations/scan` | `DIR-01` | `file` (multipart). Devuelve `supplier_id`, `total`, `received_at`, `items[]` y `warnings[]`; no guarda. 10 por minuto. |
| `POST` | `/api/purchase-requests/{id}/quotations` | `DIR-01` | Cambio: `items` admite de 1 a N precios; lo no cotizado queda fuera de la orden de compra. |

## Compra anterior (implementado, `docs/facturas-anteriores.md`)

| Método | Endpoint | Roles | Descripción |
|---|---|---|---|
| `POST` | `/api/invoice-intakes/{id}/confirm` | `DIR-01` | Con `historical=true` exige `historical_reason`, rechaza presupuesto y orden, y solo suma al inventario los ítems con `add_to_stock`. |

## Cierre de brechas (implementado, `docs/cierre-trazabilidad.md`)

| Método | Endpoint | Roles | Descripción |
|---|---|---|---|
| `GET` | `/api/alerts/critical-stock`, `/api/alerts/export` | `AD-01`, `DIR-01`, `PAN-01` | Cambio: AD-01 las ve; no resuelve. |
| `POST` | `/api/incident-reports` | `PRO-01`, `PAN-01` | Nuevo `attachment` (PDF, Word o imagen, 10 MB). |
| `POST` / `PATCH` | `/api/categories`, `/api/categories/{id}` | `AD-01` | Alta, edición y `is_active`. |
| `GET` | `/api/careers`, `/api/categories`, `/api/storerooms` | según ruta | Ocultan los dados de baja salvo `include_inactive=1`. |
| `DELETE` | `/api/careers/{id}` | `AD-01` | `422` si tiene historial: desactivar. |
| `GET` / `PUT` | `/api/settings` | todos / `AD-01` | Margen de alerta y horarios informativos. |
| `GET` / `POST` | `/api/products/{id}/photo` | autenticado / `DIR-01`, `PAN-01` | Foto **opcional** de cualquier tipo de producto (insumo, equipo, maqueta) para reconocerlo (`photo`: jpg, png o webp, 5 MB); `ProductResource.has_photo`. Si existe, sale arriba de la hoja de vida de cada unidad (`/api/equipment-units/{id}/technical-sheet`); la ficha técnica (formulario INACAP) no lleva foto. |
| `GET` | `/api/products/least-demanded` | `DIR-01`, `PAN-01` | `days` (180). |
| `POST` | `/api/invoice-intakes` | `DIR-01`, `PAN-01` | PAN-01 solo `file`; respuesta reducida. |

