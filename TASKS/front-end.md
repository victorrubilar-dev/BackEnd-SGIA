# Cambios que afectan al frontend

Documento para traspasar al repositorio `sgia-frontend` (panel web y app móvil). Recoge lo que el backend ya cambió, lo que va a cambiar según `rework.md` y los requisitos que no coinciden con lo implementado.

Prioridad: **Urgente** = el cliente se rompe o queda con una falla de seguridad si no se adapta; **Pronto** = conviene antes de la siguiente entrega; **Informativo** = decisión o cambio futuro.

---

## A. Cambios ya hechos en el backend

### A1. Adjuntos y documentos ahora son privados — Informativo
Los archivos subidos (adjunto de informes de novedades y documento de llegada de compras) ya no son públicos. Respuesta del frontend: hoy ninguna pantalla los muestra (`attachment_url` solo existe como tipo en `packages/types/src/equipo.ts`; `arrival_document` no aparece), y las descargas que sí hace (ficha técnica, reportes, exportación) usan `getBlob()` con el token. **No hay impacto actual.**

Para cuando se implementen:
- Informe de novedades: `attachment_url` → `GET /api/incident-reports/{id}/attachment`. Roles: `AD-01`, `DIR-01`, `PAN-01`.
- Compra: `arrival_document_url` → `GET /api/purchases/{id}/arrival-document`. Roles: `AD-01`, `DIR-01`, `PAN-01`.
- Usar siempre `getBlob()`; un `<img src>` o `<a href>` recibirá 401. Responden 403 a otros roles y 404 si no hay archivo.

### A2. Alertas de stock restringidas por rol — Pronto
- `GET /api/alerts/critical-stock` y `PATCH /api/alerts/{id}/resolve`: `AD-01`, `DIR-01`, `PAN-01`. Coincide con los roles que ya entran a `/alertas` en la web, así que **no requiere cambios**.
- El docente (`PRO-01`) recibe **403**. La web no lo deja entrar y el móvil no llama a esos endpoints, pero la campana (`NotificationBell`) se muestra a cualquier rol web: si algún día entra otro rol, ocultarla o filtrarla por rol.

### A3. Límite de solicitudes en endpoints sensibles — Pronto
Máximo **10 por minuto por usuario** en: `PUT /api/password`, `POST /api/invoices/scan` (y `/products/scan-invoice`), `POST /api/purchases/{id}/arrival-scan`, `POST /api/equipment/{id}/reports`.

- Al superarlo responden **429** con header `Retry-After`.
- El cliente debe deshabilitar el botón mientras la solicitud está en curso (evitar doble envío) y mostrar "Demasiados intentos, espera N segundos" usando `Retry-After`. Sin esto, un doble clic o un reintento automático puede bloquear al usuario un minuto.
- El login ya tenía su propio límite (5 por minuto por correo + IP) con el mismo formato de 429.

### A4. CORS sin valores por defecto — Informativo
El backend ya no permite ningún origen si no se configura `CORS_ALLOWED_ORIGINS`. Para producción hay que entregar al equipo de infraestructura el dominio exacto del panel web. La app móvil nativa no usa CORS; sí Expo en modo web (`http://localhost:8081`, `:19006`).

### A4b. Cuenta desactivada: nuevo campo `code` — Pronto
La respuesta 403 de una cuenta desactivada (en el login y con un token ya emitido) ahora incluye `"code": "account_inactive"`. Hoy el cliente solo cierra sesión con 401 y muestra el 403 como "Error 403". Cambio sugerido en `http.ts` (compartido por web y móvil): si el 403 trae `code === "account_inactive"`, borrar el token y volver al login. Un 403 sin ese código sigue siendo "sin permisos".

### A5. Contraseña del administrador sembrado — Informativo
En desarrollo sigue siendo `admin@sgia.cl` / `Admin1234!`. En producción la define `SEED_ADMIN_PASSWORD`. Quitar cualquier credencial fija que haya en el cliente o en sus pruebas e2e.

---

### A6. Etiquetas en vertical para Firefox — Informativo
`GET /api/{products|equipment-units|cajones}/{id}/label?orientation=portrait` devuelve la etiqueta girada 90° en página 30x50 mm. Sin el parámetro no cambia nada. La web lo envía solo en Firefox (`labelQuery()` en `packages/api-client/src/http.ts`), porque ese navegador fija la orientación y la Xprinter XP-420B imprimía la etiqueta girada.

### A7. Recorte del administrador, estudiantes sin borrado y monitoreo — Ya (2026-11-18)

- **`AD-01` ya no opera el negocio.** Conserva usuarios, `GET /api/roles`, auditoría, pañoles, carreras y el monitoreo nuevo. En inventario, préstamos, estudiantes, compras, solicitudes, facturas, presupuestos, proveedores, mantenciones, novedades, alertas y dashboards (`/api/metrics`, `/api/me/charts`) responde `403`. Tampoco recibe los avisos de stock, novedades ni compras. El menú y la pantalla de inicio de `AD-01` deben reflejarlo.
- Lo que solo hacía `AD-01`: borrar proveedores pasa a `DIR-01`; las mantenciones las escribe solo `PAN-01`; aprobar una solicitud de compra avisa a `PAN-01` (antes a `AD-01`).
- **Estudiantes:** `DELETE /api/students/{id}` se retiró (`405`). Se desactivan con `PATCH /api/students/{id}/status {is_active}`. `StudentResource` suma `is_active`; `GET /api/students` acepta `is_active`. Un estudiante desactivado no recibe préstamos (`422` en `student_id`).
- **Monitoreo (`AD-01`):** `GET /api/monitoring/logins?hours=`, `GET /api/monitoring/failed-logins`, `GET/DELETE /api/monitoring/sessions[/{id}]`, `GET /api/monitoring/health`. Formato en `ENDPOINTS.md` §2.0c. Los cambios sensibles salen de `GET /api/audit-logs?action=user.` (nueva acción `user.session_revoked`).
- `GET /api/health` público (sin token).

### A8. Errores sin detalles internos y IDs inválidos como 404 — Ya (2026-11-22)
Auditoría de seguridad (`docs/auditoria-seguridad.md`, H-01, H-03, H-07, H-08, H-09, H-12):
- Cualquier error no controlado de la API responde `500 {"message": "Ocurrió un error inesperado. Intenta nuevamente o contacta al administrador."}` (503 con su propio texto), aunque `APP_DEBUG` esté activo: sin `exception`, `file`, `line` ni `trace`. 429 y 405 responden en español.
- Un ID de ruta no numérico o de más de 18 dígitos (`/api/products/abc`) responde **404** `Recurso no encontrado.` (antes 500 con el SQL).
- `barcode` de productos solo admite `[A-Za-z0-9._-]` (422 `El código de barras solo admite letras, números, punto, guion y guion bajo.`).
- El cliente (`apiErrorToMessage`) ya no muestra el cuerpo de los 5xx ni el texto de errores de JavaScript o de red.
- Un rol sin acceso a una ruta recibe **403** aunque el ID no exista (antes 404): el rol se revisa antes de buscar el recurso.
- Un filtro con arreglo en la query (`?status[]=a`) responde **422** con `errors`.
- Las respuestas de la API llevan `X-Content-Type-Options: nosniff`, `X-Frame-Options: DENY` y `Referrer-Policy: no-referrer`.

### A9. Carreras de las tres áreas, con área y pañol sugerido — Pronto (2026-12-03)
Plan en `docs/panol-por-carrera.md`. Hecho en el backend:
- `CareerResource` agrega `area` (una de `Informática, Ciberseguridad y Telecomunicaciones`, `Diseño e Industria Digital`, `Automatización, Electrónica y Robótica`, o `null`) y `storeroom_id` (pañol sugerido o `null`).
- `POST/PATCH /api/careers` (`AD-01`) aceptan `area` y `storeroom_id`; `code` ya no es una lista fija: 2 o 3 letras mayúsculas (`II`, `IAR`, `DDW`). Al crear una carrera con código se crean sus secuenciadores de códigos de barra.
- `CareerSeeder` carga las 16 carreras reales de las tres áreas (las existentes conservan su nombre).

Pendiente en el frontend: columna y selectores «Área» y «Pañol sugerido» en Administración → Catálogos → Carreras, y rellenar el pañol con el de la carrera en la solicitud del profesor (web y móvil); hecho en web y móvil el 2026-12-03, junto con la confirmación al cambiar el pañol. `POST /api/loans/requests` ya acepta como `location_id` una sala o taller de **cualquier** pañol: el selector de sala busca entre todas (`GET /api/locations?search=`).

### A10. Productos sin borrado — Rompe contrato (2026-12-06)
`DELETE /api/products/{id}` ya no existe (responde `405`): un producto nunca se elimina, solo se desactiva con `PATCH /api/products/{id}/status` (`is_active: false`), para conservar el historial de préstamos, compras y auditoría. Quitar el botón «Eliminar producto» del inventario y `deleteProducto`/`useDeleteProducto` del cliente. Hecho en la web el 2026-12-06.

### A11. Marca, modelo y equipos montados en maquetas — Pronto (2026-12-06)
Plan en `docs/maqueta-componentes.md`.
- `ProductResource` agrega `brand` y `model` (texto o `null`); `POST/PATCH /api/products` los aceptan (opcionales, máx. 100). Salen en las fichas PDF.
- Nuevo estado de unidad `en_maqueta` (y la clave `en_maqueta` en `by_status` del contenido de estantes). `EquipmentUnitResource` agrega `parent_unit_id`; el detalle suma `parent_unit` (`{id, code, product_name}` o `null`) y `components` (unidades montadas).
- `POST /api/equipment-units/{id}/components` (`unit_ids`) y `DELETE /api/equipment-units/{id}/components/{componentId}` (`DIR-01`, `PAN-01`) montan y quitan equipos de una unidad de maqueta. `GET /api/equipment-units` acepta `product_type`.
- Insumos en maquetas: `POST /api/equipment-units/{id}/supplies` (`product_id`, `quantity`, descuenta stock) y `POST /api/equipment-units/{id}/supplies/{supplyId}/remove` (`outcome`: `devuelto` vuelve al stock, `gastado` no). El detalle de la unidad suma `supplies` (`removed_at`, `removal_outcome`).
- **Código de activo solo en equipos y maquetas, por unidad** (rompe contrato): `POST /api/products` lo rechaza en insumos (`422`); en equipos y maquetas `codigo_activo` va a todas las unidades creadas y `units[i].codigo_activo` a una. `PATCH /api/products/{id}` solo acepta `null`. El Excel de carga masiva también lo rechaza en insumos.
- Alta de maqueta: `units[i].component_unit_ids` y `units[i].supplies` en `POST /api/products`; `brand`/`model` prohibidos en maquetas (`422`).

Pendiente en el frontend: formulario de producto por tipo (marca y modelo solo en insumos y equipos; en maquetas, la lista «Maquetas a crear» con equipos e insumos de cada una); etiqueta «En maqueta»; equipos e insumos en las unidades de maqueta. Hecho en la web el 2026-12-06.

### A12. Revisión antes de entregar un préstamo preparado — Informativo (2026-12-06)
`GET /api/loans/{id}/review` ya no responde `422` para un préstamo `en_proceso`: propone las unidades ya asignadas (`suggested_units`), ofrece también las disponibles (`available_units`) y `shortage` es `0`. El cambio de último minuto va en `POST /api/loans/{id}/deliver` con `items[].unit_ids`. Detalle en `docs/revision-solicitud-prestamo.md`. Sin cambios de forma.

### A13. Carga masiva: salas por código, cajón opcional y campos nuevos — Hecho en web (2026-12-09)
- `POST /api/products/import/preview`: cada fila trae además `warnings[]` (no impiden cargar), `has_units`, `location_id` y `cajon_id`.
- Campos nuevos por fila: `brand`, `model`, `serial_number` (solo equipo o maqueta con cantidad 1), `area` y `oracle_category` (catálogo: `assignments.oracle_category`).
- `location` cruza por código (`A403`, también `a-403`), nombre completo o la descripción si no se repite. `cajon` por código en la sala o código completo (`A101-A1-1`, que además fija la sala).
- Cajón que falta o no existe: el insumo queda en la sala sin cajón; las unidades de equipos y maquetas, en el cajón `SIN-CAJON` de la sala (se crea solo, sin estante). Sin sala, error.

### A15. El administrador crea y edita salas — Hecho en web (2026-12-09)
- `POST /api/locations` y `PUT/PATCH /api/locations/{id}` aceptan también `AD-01` (con `storeroom_id` opcional para elegir el pañol de la sala). Eliminar sigue siendo solo `DIR-01`.
- Web: Administración → «Salas y pañoles» (`/panoles`) lista pañoles y salas, crea ambos y muestra los usuarios de cada pañol (`GET /api/users?storeroom_id=`).

### A14. El pañolero solo ve su pañol y las salas — Pronto (2026-12-09)
- `PAN-01` ya no recibe ubicaciones de `tipo` `panol` de otro pañol, ni sus cajones, estantes, zonas, productos o unidades (listados, exportaciones y búsquedas por código). Por ID responden `404`. Salas, talleres y bodegas las ve siempre.
- `POST /api/users` con `role: PAN-01` exige `storeroom_id`; `PATCH /api/users/{id}` no deja a un pañolero sin pañol (`422`). La web ya lo pide en el formulario.

## B. Cambios que vienen (rework)

Avisar al frontend **antes** de aplicarlos; ninguno está hecho todavía.

### B1. Rutas duplicadas retiradas — Informativo (hecho)
Se eliminaron `/user`, `/change-password` y `/tokens/revoke-all`. El frontend ya usaba `/me`, `/password` y `/logout-all`. Solo falta eliminar `revokeAllTokens` del cliente o apuntarlo a `/logout-all`.

### B2. Formato de error — Informativo (hecho)
Todos los errores traen `message` en español; los 422 añaden `errors`. Cambió el texto de 401 (`No autenticado.`), 403 por permisos (`No tienes permisos para realizar esta acción.`) y 404 (`Recurso no encontrado.`), antes en inglés o con el nombre de la clase. El cliente no depende de esos textos, solo del código HTTP.

### B2b. Fechas — Informativo
Las fecha-hora llegan en ISO 8601 con zona (`-03:00`/`-04:00` o `Z`, según el campo); interpretarlas con su zona y mostrarlas en `America/Santiago`. Las fechas sin hora (`loan_date`) llegan como `YYYY-MM-DD` y no deben convertirse de zona.

### B3. Eliminaciones responden 204 — Informativo (hecho)
Todos los `DELETE` (ubicaciones, cajones, productos, usuarios, proveedores y `/tokens/{id}`) responden 204 sin cuerpo. El frontend ya lo tolera. Excepción: `DELETE /api/suppliers/{id}` con productos asociados responde 200 con el proveedor desactivado.

### B3b. Cajones: borrar con productos y borrado masivo — Pronto (hecho en el backend)
`DELETE /api/cajones/{id}` ahora responde `422` (con `products_count`) si el cajón tiene productos; antes los dejaba sin ubicación. Nuevo `POST /api/cajones/bulk-delete` con `{ids: [..], partial?: bool}`; la respuesta `422` trae `blocked_cajones` (`id`, `codigo`, `products_count`) y `deletable_ids`. Una sola ruta: no existen los alias `/estantes/*` ni `DELETE` con cuerpo.

### B4. Notificaciones push (Expo) — Pronto (hecho en el backend)
El backend ya envía push con la API de Expo y también correo. Para recibirlas la app móvil debe:
1. Pedir permiso y obtener el `ExpoPushToken` (`expo-notifications`; en SDK recientes requiere `projectId`).
2. Tras el login, `POST /api/devices` con `{ "token": "ExponentPushToken[...]", "platform": "ios" | "android" }`. Guardar el `id` de la respuesta.
3. Al cerrar sesión, `DELETE /api/devices/{id}` (204).
4. Renovar el registro si cambia el token; es idempotente.

Qué llega: alertas de stock a `AD-01`, `DIR-01`, `PAN-01` (`data.type = "stock_alert"`, con `alert_id` y `product_id`) cambios de estado de préstamos al docente (`data.type = "loan_status"`, con `loan_id` y `status`), aviso diario al docente de préstamo que vence hoy (`data.type = "loan_due"`) o atrasado (`"loan_overdue"`, una sola vez), ambos con `loan_id`, y resumen diario a `PAN-01` de mantenciones vencidas o en los próximos 7 días (`data.type = "maintenance_due"`, con `unit_ids`). Desde dic 2026 también: informe de novedades nuevo a `PAN-01` y `DIR-01`, y cambio de estado del informe a quien lo reportó (`data.type = "incident_report"`, con `incident_report_id` y `status`), y la devolución que cierra un préstamo al docente (`"loan_status"`, con lo dañado o extraviado en el texto). Usar `data` para navegar a la pantalla correspondiente. Los tokens inválidos se borran solos cuando Expo informa `DeviceNotRegistered`.

### B5. Escaneo de facturas — Informativo (fase 5)
`POST /api/invoices/scan` ahora lee la factura de verdad (PDF digital o imagen/escaneo) pero con heurística: `invoice_number` y `supplier_name` pueden venir `null` y `draft_products` vacío, y `area` siempre `null`. La pantalla de confirmación debe permitir editar todo y agregar filas a mano. Ya no acepta `.json` (422) y puede responder `503` si el OCR no está disponible: mostrar el mensaje y dejar ingresar manualmente.

---

## C. Requisitos que no coinciden con lo implementado

### C1. Dashboards: GraphQL `/api/metrics` — Pronto (hecho en el backend)
Implementado con los dos documentos exactos de `packages/api-client/src/services/metrics.ts` (`GetExecutiveKpis` y `GetCustomMetric`), enums idénticos a `packages/types/src/metric.ts` y respuesta `{data, errors}`. **Para activarlo en la web basta con que los hooks de `use-metrics.ts` llamen a los servicios del api-client en lugar del mock.**

- `POST /api/metrics`, roles `DIR-01` y `AD-01`, token Bearer. Errores de consulta o de datos: HTTP 200 con `errors[0].message` en español; 401/403 por token o rol.
- Quitar el *fallback* a datos fijos del api-client cuando el backend falla: hoy ocultaría errores reales (por ejemplo un `groupBy` no soportado) mostrando cifras inventadas.
- `executiveKpis(timeRange)` (por defecto `LAST_30_DAYS`; `CUSTOM` no se admite aquí): `activosDisponibles`, `activosEnPrestamo`, `activosEnTaller`, `activosDeBaja`, `prestamosActivosHoy`, `tasaAtrasosPct`, `alertasCriticasNoResueltas`, `tasaRotacionMensualPct` (esta última se calcula sobre el `timeRange` pedido, no solo el mes).
- `customMetric(input)`: `limit` (1-50, por defecto 10) recorta los rankings; las series de tiempo no se recortan. `CUSTOM` exige `dateFrom` (`YYYY-MM-DD`) y admite `dateTo` (por defecto hoy). El `title` se ignora.

**Qué devuelve cada entidad** (el período filtra por fecha del préstamo, de la alerta o del informe, salvo `EQUIPMENT` por categoría, ubicación y condición, que es una foto del inventario actual):

| Entidad | Sin `groupBy` | `groupBy` válidos |
|---|---|---|
| `LOANS` | serie en el tiempo (`Semana N` hasta 31 días, `YYYY-MM` si es más largo) | `status`, `teacher`, `subject`, `item_type` (categoría del producto) |
| `SUPPLIES` | ranking de productos por consumo; `secondaryValue` = stock restante | `career`, `category`, `turnover` (alta / media / baja / sin movimiento) |
| `EQUIPMENT` | ranking de productos más solicitados; `secondaryValue` = stock | `hardware_category` (alias `category`), `location` (**unidades** por sala del cajón, sin las dadas de baja), `physical_condition` (**unidades** disponible / en taller / dado de baja) |
| `SCALE_MODELS` | igual que `EQUIPMENT`, solo productos `maqueta` | `hardware_category` (alias `category`), `location`, `physical_condition` |
| `ALERTS` | serie en el tiempo | `criticality`, `specialty_area` |
| `MAINTENANCE` | serie en el tiempo | `equipment`, `failure_type` (= gravedad del informe), `workshop` (sala de la unidad del informe, o la del producto si el informe no tiene unidad), `maintenance_type` (registros de mantención por tipo, sin anuladas) |
| `CAREERS` | préstamos por carrera (área del solicitante) | `specialty` |
| `TEACHERS` | ranking de docentes | `subject`, `department` (= área del docente) |

Semántica de la métrica: `COUNT` = registros; `TOTAL` = unidades prestadas; `AVERAGE` = unidades por registro; `RATE` = porcentaje del grupo sobre el total (suma 100). `LOANS` + `RATE` sin `groupBy` devuelve la dona *Devuelto a tiempo / Activo / Atrasado*. En `ALERTS` y `MAINTENANCE` no hay unidades, así que `TOTAL` y `AVERAGE` muestran el conteo y lo avisan en `summary`.

**Desajustes que el frontend debe corregir:**
- `CAREERS.level` y `TEACHERS.department` están en `GROUP_BY_OPTIONS_BY_ENTITY`: ambos funcionan (`level` desde C1b).
- Un `groupBy` fuera de la tabla devuelve error (no cae en datos de ejemplo). Las plantillas de `dashboard-page.tsx` usan `groupBy: 'category'` para `EQUIPMENT`: se acepta como alias de `hardware_category`.
- `EQUIPMENT` y `SUPPLIES` ya filtran por `products.type` (C1b).
- `secondaryValue` y `category` ahora llegan en `points` (el mock nunca los usaba): el gráfico "insumos con proyección de agotamiento" puede usar `secondaryValue` como stock restante.
- Los REST `GET /api/dashboard/*` se eliminaron: los dashboards usan solo GraphQL (`POST /api/metrics`).

### C1b. Tipo de producto y nivel de carrera — Pronto
- `POST` y `PATCH /api/products` aceptan `type` opcional (`equipo` | `insumo`; por defecto `equipo`, otro valor → `422`). Agregar el selector al formulario de alta (web y móvil) y a la confirmación del escaneo de facturas; sin él, todo lo nuevo cuenta como equipo en los dashboards. `ProductResource` trae `type` y `GET /api/products` filtra con `?type=`. Los productos que ya existían quedaron como `equipo`.
- En `/api/metrics`, `EQUIPMENT` solo cuenta productos `equipo` y `SUPPLIES` solo `insumo` (incluida la rotación). Las tarjetas de `executiveKpis` siguen sumando todos los productos.
- `CAREERS` acepta `groupBy: "level"`: etiquetas `Técnico de Nivel Superior`, `Profesional` y `Sin nivel` (el `area` del solicitante no coincide con ninguna carrera del catálogo).
- Nuevo catálogo `GET/POST /api/careers`, `GET/PATCH/DELETE /api/careers/{id}` (lectura `AD-01`/`DIR-01`, escritura `AD-01`): `id`, `name`, `code` (`ISD`|`II`|`IC`|`AP`, nullable; opcional en alta/edición, único), `level` (`tecnico` | `profesional`), `level_label`. El `area` del usuario debe escribirse igual que `name` para que cuente: conviene que el formulario de usuarios ofrezca las carreras como opciones.

### C2. Préstamos: devolución, cancelación, exportación y vencimiento — Pronto (hecho en el backend)
Ya existen, con el contrato que el cliente esperaba:
- `POST /api/loans/checkin` (`PAN-01`, `AD-01`). Body: `loan_id`, `general_notes`, `items[]` con `item_id` o `product_id`, `condition` (`bueno`, `optimo`, `regular`, `dañado`, `extraviado`) y `damaged`. Admite devolución parcial (solo algunos ítems). Respuesta: `{ message, data: <préstamo> }`.
- `DELETE /api/loans/requests/{id}` (`PRO-01`): 204; 403 si no es suyo; 422 si ya no está pendiente.
- `GET /api/loans/export?format=csv|pdf&from=&to=` + filtros del historial. Es una descarga: usar `getBlob()`. `csv` abre en Excel.
- Nombres canónicos de fechas del préstamo: `due_date` (vencimiento, `YYYY-MM-DD`), `returned_at` (ISO 8601; `null` mientras falten ítems) y `loan_date`. Dejar de leer `fechaDevolucion` y `return_date`.
- Campos nuevos: préstamo `is_returned`, `is_overdue`, `return_notes`, `returned_by`; ítem `is_returned`, `returned_at`, `return_condition` (`bueno`, `regular`, `danado`, `extraviado`).
- Filtros nuevos de `GET /api/loans`: `atrasado=1` y `devuelto=0|1`.
- `due_date` es opcional al crear (`POST /loans/requests` y `/loans/checkout`); si falta, vale `loan_date`.

### C3. Estado del activo — Pronto (hecho en el backend)
Los productos traen `quantity_in_repair`, `quantity_written_off` y `estado` (`disponible`, `en_reparacion`, `dado_de_baja` o `sin_stock`). Ojo: el tipo del cliente no conoce `sin_stock` (producto activo con 0 unidades disponibles). `quantity` sigue siendo solo lo disponible; lo que está prestado no se cuenta ahí. Para mover unidades: `PATCH /api/products/{id}/condition` (`send_to_repair`, `repaired`, `write_off` con `source`).

### C4. Informes de novedades — Pronto (hecho en el backend)
- `POST /api/equipment/{id}/reports` (`multipart/form-data`; `description` o `title`, `severity`, `attachment`; roles `PRO-01`, `PAN-01`).
- `GET /api/incident-reports` (`AD-01`, `DIR-01`, `PAN-01`): listado global con `severity`, `status`, `product_id`, `search`, `per_page`. Cada informe trae `product` y `reporter`.
- `PATCH /api/incident-reports/{id}/status` con `{ "status": "en_revision" | "en_reparacion" | "reparado" | "dado_de_baja" }`. Cada informe trae `allowed_transitions`: ofrecer solo esas opciones. 422 si la transición no es válida.
- `GET /api/equipment/{id}/reports` sigue disponible para la hoja de vida de un equipo.
- Adjunto: pdf, jpg, jpeg, png o webp, máximo 10 MB (ver A1 para descargarlo).

### C4b. Cotizaciones: envío de correo — Informativo
La respuesta de `POST /api/quotations` trae `emails_sent` y `emails_failed`; cada proveedor contactado trae `email_sent_at` y `email_error`. Si hay fallos, mostrar un aviso y ofrecer `POST /api/quotations/{id}/resend`, que reenvía solo a los que faltan (solo en cotizaciones `pendiente`).

### C5. Alertas de stock: destinatarios — Informativo
Decidido: se notifica a `AD-01`, `DIR-01` y `PAN-01` (ya implementado). Quien tenga la campana o el push debe esperar alertas también para el Director.

---

## D. Prácticas para que el sistema no colapse

Estas recomendaciones son del lado cliente y evitan sobrecargar la API o dejar al usuario en estados rotos.

1. **Paginar siempre.** Todos los listados aceptan `per_page` (por defecto 15, máximo 100). No pedir 100 por defecto ni recorrer todas las páginas de una vez; paginación o scroll infinito.
2. **Deshabilitar acciones en curso** (envío, escaneo, cambio de contraseña) hasta recibir respuesta, por los límites de A3.
3. **Reintentos con espera.** Reintentar solo errores de red o 5xx, con espera creciente, y solo en `GET`. Nunca reintentar automáticamente un `POST`: puede duplicar préstamos, compras o cotizaciones.
4. **Respetar 401, 403 y 429.**
   - 401: borrar el token y volver al login (los tokens web duran 8 horas, los móviles 60 días).
   - 403: mostrar "sin permisos", no reintentar. Además, ocultar en la interfaz lo que el rol no puede usar.
   - 429: esperar `Retry-After`.
5. **Polling.** Hoy el cliente no hace polling (la campana solo se actualiza al recargar o invalidar caché), y la especificación de REQ-09 pide refetch periódico. Si se añade: mínimo 30 segundos, solo con la pantalla visible, y nunca por usuario sin pausar en segundo plano. El backend aún no tiene tiempo real.
6. **Cuenta desactivada.** Una cuenta desactivada recibe 403 con `code: "account_inactive"`: cerrar sesión (ver A4b), no mostrar "Error 403".
7. **Subidas.** Enviar `multipart/form-data` y validar tamaño (10 MB) y tipo antes de subir. La web ya valida 10 MB en facturas; el móvil aún no sube fotos y, cuando lo haga, debe comprimirlas.
8. **Códigos de rol.** Usar los códigos `AD-01`, `DIR-01`, `PAN-01`, `PRO-01` tal como los devuelve `/api/me`; no deducir permisos del nombre ni del área.

---

## E. Preguntas ya respondidas por el frontend

1. Adjuntos: no usa URL directa (A1). 2. Alertas: web con `AD`/`DIR`/`PAN` (A2). 3. Alias: ya usa los canónicos (B1). 4. Errores: lee `message` y `errors` (B2). 5. `DELETE`: tolera 204 (B3). 6. Dashboards: GraphQL mockeado (C1). 7. Push: no existe (B4). 8. Préstamos: ver C2. 9. Estado: ver C3. 10. Novedades: ver C4. 11. Polling: ninguno. 12. 403: no cierra sesión (A4b). 13. Fotos: el móvil no sube todavía.

## F. Pendiente en el frontend (resumen)

- `http.ts`: cerrar sesión con `403` + `code: "account_inactive"` (A4b).
- Eliminar `revokeAllTokens` o apuntarlo a `/logout-all` (B1).
- Ocultar checkin, cancelación y exportación de préstamos mientras el backend no los tenga (C2).
- Tratar el filtro "De Baja" como no soportado por el backend (C3).
- Dashboards: conectar `use-metrics.ts` al api-client, quitar el *fallback* a datos fijos y ajustar `groupBy` (C1).
- Productos: selector de `type` en el alta (C1b); usuarios: elegir `area` desde `/api/careers` (C1b).
- Push: registrar y borrar el token de Expo (B4).
- Préstamos: usar `checkin`, cancelación, exportación y los campos nuevos (C2); producto: `estado` y `PATCH /products/{id}/condition` (C3).

## Plan Equipos — fase 2 (ubicaciones, categorías y códigos)

- `LocationResource` añade `storeroom_id`, `building`, `floor` (opcionales en `POST/PATCH /api/locations`; `storeroom_id` por defecto el pañol `PAN-TEMUCO`).
- `CajonResource` añade `barcode` (autogenerado `EST-xxxxxxxx`).
- `ProductResource` añade `category_id`, `career_id`, `maintenance_priority` (`A`|`B`|`C`), `requires_calibration`, `maintenance_frequency_months`, `reference_price`. `type` acepta además `maqueta`.
- **422 nuevos:** `POST /api/products` sin `category_id`; insumo sin `barcode` y sin `career_id` (la carrera debe tener `code`); `DELETE /api/locations/{id}` con cajones.
- Insumos sin `barcode` reciben `INS-{carrera}-000001`.

## Plan Equipos — fase 3 (unidades)

- **422 nuevos:** `DELETE /api/products/{id}` con unidades ("El producto tiene equipos registrados; dalos de baja en su lugar.", `units_count`); `DELETE /api/cajones/{id}` y `bulk-delete` con unidades (`units_count`).

## Plan Equipos — fase 4 (finanzas y cotizaciones)

- `SupplierResource` añade `rut` (normalizado `12345678-5`, único, validado con dígito verificador) y `address`; ambos opcionales.
- `QuotationResource` añade `career_id` y `title` (opcionales en `POST /api/quotations`).
- `QuotationSupplierResource` añade `quotation_number` (opcional en la respuesta del proveedor) y `has_backup_file`.
- **422 nuevos:** `DELETE /api/suppliers/{id}` con cotizaciones (desactívalo); `DELETE /api/products/{id}` referenciado por ofertas o facturas.

## Plan Equipos — fase 6 (unidades de equipo)

- Rutas nuevas: `GET/POST /api/products/{id}/units`, `GET /api/equipment-units`, `GET /api/equipment-units/by-code/{code}`, `GET/PATCH/DELETE /api/equipment-units/{id}`, `PATCH /api/equipment-units/{id}/status`, `GET /api/equipment-units/{id}/barcode`.
- `EquipmentUnitResource`: `id`, `product_id`, `product`, `code`, `serial_number`, `status` (`disponible`|`prestado`|`en_reparacion`|`dado_de_baja`), `cajon_id`, `cajon`, `location`, `storeroom`, `active_loan` (solo en el detalle), `last_maintenance_at`, `next_maintenance_at`, auditoría y fechas.
- `POST /api/products` de `equipo`/`maqueta` con `quantity > 0`: exige `career_id` (con código) y `cajon_id` (o `sala` + `cajon`) y crea las unidades con códigos `EQP-{carrera}-000001` / `MAQ-{carrera}-000001`; `units: [{serial_number}]` opcional.
- **422 nuevos:** `PATCH /api/products/{id}` con `quantity` en un equipo ("La cantidad de un equipo se calcula a partir de sus unidades."); `type` → `insumo` con unidades; `PATCH /api/products/{id}/condition` en un equipo (usar `PATCH /api/equipment-units/{id}/status`); cambiar a `prestado` a mano; `DELETE` de una unidad prestada o con historial.
- `products.quantity`, `quantity_in_repair` y `quantity_written_off` de un equipo se derivan de las unidades (las `prestado` no suman).

## Plan Equipos — fase 7 (préstamos con unidades)

- `LoanItemResource` añade `delivered_quantity`, `returned_quantity` y `units` (`id`, `code`, `serial_number`, `status`, `returned_at`, `return_condition`; solo si el ítem es un equipo/maqueta y las unidades vienen cargadas: detalle, historial, pendientes, checkout, checkin, deliver).
- `POST /api/loans/checkout`: `items.*.unit_ids` opcional (prohibido en insumos; debe haber exactamente `quantity` ids, del mismo producto y `disponible`); `storeroom_id` opcional (por defecto el del pañolero). Sin `unit_ids` se asignan unidades automáticas. Si `borrower_document` es un RUT válido se crea/reutiliza el `Student`.
- `POST /api/loans/{id}/approve`: asigna unidades automáticas; desde noviembre 2026 también acepta las elegidas por el pañol (ver "Revisión de la solicitud remota").
- `POST /api/loans/{id}/deliver`: cuerpo opcional `items: [{item_id, unit_ids}]` para reemplazar las unidades asignadas por las realmente entregadas.
- `POST /api/loans/checkin`: `items.*.unit_ids` opcional para devolución parcial por unidad; `bueno`/`regular` → `disponible`, `danado` → `en_reparacion`, `extraviado` → `dado_de_baja`. El ítem queda devuelto cuando todas sus unidades lo están (`return_condition` = la peor).
- Export CSV/PDF: los códigos de las unidades van entre corchetes junto al nombre del ítem.

## Plan Equipos — fase 8 (hoja de vida por unidad)

- `POST /api/equipment/{product}/reports`: `equipment_unit_id` obligatorio si el producto es `equipo`/`maqueta` (debe ser una unidad de ese producto); `request_type` (`falla` por defecto | `reposicion` | `mantencion`); `evidence_photo` opcional (jpg/png/webp, 10 MB, disco privado).
- `IncidentReportResource` añade `equipment_unit_id`, `equipment_unit`, `request_type`, `has_evidence_photo`. Foto: `GET /api/incident-reports/{id}/evidence-photo` (AD/DIR/PAN).
- `GET /api/incident-reports` acepta `equipment_unit_id` y `request_type`.
- Nuevos: `GET /api/equipment-units/{id}/reports` (JSON paginado o `?format=pdf`) y `GET /api/equipment-units/{id}/technical-sheet` (PDF de la hoja de vida: producto, ubicación, mantención, préstamos, mantenciones e informes). La ficha del producto (`/equipment/{id}/technical-sheet`) incluye la tabla de unidades.

## Plan Equipos — fase 9 (métricas)

- Entidad nueva `SCALE_MODELS` en `customMetric` (enum `MetricEntity`): mismas métricas y agrupaciones que `EQUIPMENT`, filtrando `products.type = 'maqueta'`. `EQUIPMENT` sigue sin incluir maquetas.
- `EQUIPMENT`/`SCALE_MODELS` con `groupBy: location` y `physical_condition` cuentan unidades (no productos).
- `MAINTENANCE` con `groupBy: workshop` usa la sala de la unidad cuando el informe tiene `equipment_unit_id`.

## REQ-16 y REQ-17 — presupuestos e ingresos de facturas

- Rutas nuevas: `GET/POST /api/budgets`, `GET/PATCH/DELETE /api/budgets/{id}`, `GET/POST /api/invoice-intakes`, `GET /api/invoice-intakes/{id}`, `GET /api/invoice-intakes/{id}/file`, `POST /api/invoice-intakes/{id}/confirm`, `POST /api/invoice-intakes/{id}/cancel`.
- `AnnualBudgetResource`: `id`, `career_id`, `career` (si viene cargada), `year`, `initial_amount`, `available_amount`, `consumed_amount`, `invoice_intakes` (solo en el detalle, confirmados), auditoría y fechas. Los montos son strings con 2 decimales.
- `InvoiceIntakeResource`: `id`, `user_id`, `document_number`, `status` (`borrador`|`confirmado`|`anulado`), `total_deducted`, `has_file`, `raw_ocr_payload`, `items`, `received_at`, fechas. `InvoiceIntakeItemResource`: `id`, `invoice_intake_id`, `product_id`, `product`, `detected_name`, `quantity`, `unit_price`, `subtotal`.
- Flujo: subir (`multipart`) → el borrador trae lo detectado en `raw_ocr_payload` (`invoice_number`, `supplier_name`, `supplier_id`, `items[{name, quantity, unit_price, area}]`; puede venir vacío y `ocr_available: false`) → la pantalla deja asociar cada fila a un `product_id` existente (y `cajon_id` si es equipo/maqueta) → `confirm`.
- **422 nuevos:** presupuesto duplicado (carrera + año); `PATCH` que dejaría el disponible bajo cero; borrar presupuesto con ingresos; confirmar sobre el disponible (error en `items`); confirmar/anular un ingreso que no está en `borrador` (error en `status`); equipo/maqueta sin `cajon_id` (`items.N.cajon_id`).
- `DIR-01` es director del Área de Informática: opera sobre los presupuestos de **todas** las carreras (ISD, II, IC, AP), igual que `AD-01`. Los listados ya no se filtran por carreras asignadas.
- `POST /api/invoices/scan` (y `/products/scan-invoice`) **se mantiene** hasta que el frontend migre a `invoice-intakes`.

## REQ-21 a REQ-24 — reservas, anulación y reportes de presupuesto

- **Rompe contrato — `POST /api/purchases`:** ahora exige `annual_budget_id` y `unit_price` en todos los ítems. Crear la compra reserva el total del presupuesto. Desde una cotización (`quotation_id` sin `items`) el precio sale de la oferta del proveedor; si falta responde `422` en `items.N.unit_price`. `422` en `total` si no alcanza.
- **Estado nuevo `cancelada`** en compras: `POST /api/purchases/{id}/cancel` (libera la reserva). `PATCH /purchases/{id}/status` **no** acepta `cancelada`. `allowed_transitions` ahora incluye `cancelada` desde `pendiente` y `en_camino`; el filtro `status` del listado la acepta.
- `PurchaseResource`: nuevos `annual_budget_id` y `reserved_amount` (string; `"0.00"` si cancelada o ya facturada).
- `AnnualBudgetResource`: nuevo `reserved_amount`; `consumed_amount` ya no incluye lo reservado; `available_amount = initial − consumido − reservado`.
- `InvoiceIntakeResource`: nuevo `purchase_id`. `POST /api/invoice-intakes` acepta `purchase_id` (misma `annual_budget_id`, compra no cancelada ni ya facturada). Al confirmar libera la reserva y consume el monto real.
- `POST /api/invoice-intakes/{id}/cancel` ahora también anula ingresos `confirmado` (reversa de stock y reposición del monto). `422` en `items` con el motivo (insumo sin stock suficiente, unidad no disponible o con préstamos, ingreso anterior a la trazabilidad); `422` en `status` si ya está anulado.
- **Roles:** `POST/PATCH/DELETE /api/budgets` pasan a `AD-01` y `DIR-01` (todas las carreras del área). Los montos iniciales se ingresan siempre a mano, por carrera y año.
- **Reportes nuevos** (AD-01, DIR-01): `GET /api/budgets/summary` (`BudgetSummaryResource`: `id`, `career_id`, `career`, `year`, `initial_amount`, `reserved_amount`, `consumed_amount`, `available_amount`, `execution_percent` numérico), `GET /api/budgets/{id}/movements` (`BudgetMovementResource`: `id`, `annual_budget_id`, `type`, `amount`, `purchase_id`, `invoice_intake_id`, `user_id`, `user`, `notes`, `created_at`; tipos `asignacion_inicial|ajuste|reserva|liberacion_reserva|consumo|reposicion`), `GET /api/budgets/{id}/spending?group_by=product|product_type|supplier` y `GET /api/budgets/{id}/monthly[?year=]`.

## REQ-20 — estudiantes

- Rutas nuevas (`PAN-01`, `AD-01`): `GET/POST /api/students`, `GET /api/students/by-rut/{rut}` (escaneo o digitación en el checkout; acepta puntos y guion; `404` si no existe), `GET/PATCH /api/students/{id}`, `GET /api/students/{id}/loans`. `DELETE /api/students/{id}` solo `AD-01` (`204`; `422` con `errors.student` si tiene préstamos). `PRO-01` y `DIR-01` reciben `403`.
- `StudentResource`: `id`, `rut` (normalizado `12345678-K`, DV en mayúscula), `full_name`, `email`, `career_id`, `career` (si viene cargada), `loans_count` (en listados y detalle), `registered_at`, fechas.
- `POST /api/loans/checkout` acepta `student_id` **o** `student_rut` (no ambos). Con cualquiera de los dos, `borrower_name` pasa a opcional: el préstamo toma nombre y RUT del estudiante. Si el RUT no existe se crea el estudiante (con `borrower_name` si viene, o solo con el RUT). Sigue funcionando el flujo anterior (`borrower_name` + `borrower_document` con RUT).
- `LoanResource`: nuevo `student_id`; `student` (StudentResource) en el detalle, el listado y la respuesta del checkout.

## REQ-18 y REQ-19 — mantenciones y documentos

- Rutas nuevas, lectura `AD-01`/`DIR-01`/`PAN-01`, escritura `AD-01`/`PAN-01` (`PRO-01` → `403` en todo): `GET /api/maintenance-records`, `GET /api/maintenance-records/{id}`, `GET/POST /api/equipment-units/{id}/maintenance-records`, `PATCH /api/maintenance-records/{id}`, `POST /api/maintenance-records/{id}/finish`, `POST /api/maintenance-records/{id}/cancel`.
- `MaintenanceRecordResource`: `id`, `equipment_unit_id`, `equipment_unit`, `maintenance_type` (`preventiva`|`correctiva`|`calibracion`), `execution_mode` (`medios_propios`|`externa`), `external_supplier_id`, `external_supplier`, `incident_report_id`, `incident_report` (detalle), `responsible_id`, `responsible`, `rev_a_approved`, `rev_b_approved`, `rev_c_approved` (`null` = no aplica), `pfg_approved`, `checklist_complete`, `requires_additional_maintenance`, `applies_recf`, `repair_cost` (string 2 decimales), `spare_parts_used`, `technical_notes`, `status` (`en_curso`|`finalizada`|`anulada`), `result` (`operativo`|`baja`|null), `allowed_transitions`, `documents` (detalle e historial de la unidad), `started_at`, `finished_at`, auditoría y fechas.
- Flujo: abrir (la unidad pasa a `en_reparacion`, el informe asociado también) → editar checklist con `PATCH` → `finish` con `result`. `operativo` exige REV-A, REV-B, PFG (y REV-C si no es `null`): si no, `422` en `checklist`. `baja` deja la unidad `dado_de_baja` sin checklist. `cancel` (`reason` opcional) devuelve unidad e informe a su estado previo.
- `422`: unidad prestada o de baja, ya con mantención en curso, `externa` sin `external_supplier_id`, informe de otra unidad o cerrado (`incident_report_id`), editar/finalizar/anular algo que no está `en_curso` (`status`, con `allowed_transitions`).
- **Rompe flujo:** con una mantención `en_curso`, `PATCH /api/equipment-units/{id}/status` responde `422`; el estado lo cambian `finish`/`cancel`.
- Documentos: `GET/POST /api/equipment-units/{id}/maintenance-documents` (`multipart`: `document_type` `certificado_calibracion`|`informe_tecnico`|`manual`|`garantia`|`otro`, `title`, `file` PDF ≤ 10 MB, `valid_until?`, `maintenance_record_id?` de la misma unidad; límite 10/min), filtros `document_type`, `expiring_within_days`, `current=1`. `GET /api/maintenance-documents/{id}/file` (descarga con token: `getBlob()`), `DELETE /api/maintenance-documents/{id}` (`204`, borra el archivo; solo `AD-01`/`PAN-01`).
- `MaintenanceDocumentResource`: `id`, `equipment_unit_id`, `maintenance_record_id`, `document_type`, `title`, `original_name`, `size_bytes`, `valid_until`, `is_expired`, `file_url`, `uploaded_by`, `uploader`, fechas.
- La hoja de vida PDF de la unidad lista sus documentos vigentes y el resultado de cada mantención.
- Métricas: `MAINTENANCE` acepta `groupBy: maintenance_type`.

## REQ-15 — dashboard personalizado

- Rutas nuevas (`DIR-01`, `AD-01`; `PAN-01` y `PRO-01` → `403`): `GET /api/chart-templates`, `GET/POST /api/me/charts`, `PUT /api/me/charts/positions`, `GET/PATCH/DELETE /api/me/charts/{id}`. Un gráfico de otro usuario responde `404`.
- `ChartTemplateResource`: `id`, `code`, `name`, `description`, `visualization_type` (`bar`|`line`|`pie`|`kpi`), y la consulta por defecto `chart_type`, `entity`, `metric`, `group_by`, `period` (nulos en las genéricas `bar`, `line`, `pie`, `kpi`). Plantillas con consulta: `loans_trend`, `loans_by_status`, `top_supplies`, `equipment_by_condition`, `usage_by_career`, `top_teachers`, `alerts_by_criticality`, `maintenance_by_type`, `equipment_by_category`, `alerts_trend`, `maintenance_trend` y, en área polar (`chart_type: POLAR_AREA`, `visualization_type: pie`), `supplies_by_career`, `loans_by_subject`, `equipment_by_location`.
- `UserChartResource`: `id`, `user_id`, `chart_template_id`, `template`, `custom_title`, `type` (`BAR`|`HORIZONTAL_BAR`|`LINE`|`DOUGHNUT`|`PIE`|`POLAR_AREA`|`TREEMAP`|`GAUGE`; `GAUGE` es velocímetro: parte del total de la categoría mayor; el tipo solo cambia el dibujo, nunca los datos), `position` (1–5), `entity`, `metric`, `group_by` (null = serie en el tiempo), `period` (`TimeRange`), `date_from`, `date_to` (solo con `CUSTOM`), `is_active`, `metric_input` (objeto listo para `customMetric(input:)` de `POST /api/metrics`), fechas.
- **Plantillas de dashboard con nombre** (`DashboardTemplateResource`: `id`, `name`, `description`, `charts_count`, `max_charts` = 9, fechas): `GET/POST /api/me/dashboard-templates`, `GET/PATCH/DELETE .../{id}`. `UserChartResource` suma `dashboard_template_id` (`null` = panel principal). Los gráficos se agregan con `POST /api/me/charts {dashboard_template_id}`, se listan con `GET /api/me/charts?dashboard_template_id=N` y se reordenan con `PUT /api/me/charts/positions {dashboard_template_id, positions}`. Máximo 9 gráficos por plantilla (y 9 en el panel principal); el mismo gráfico puede estar en plantillas distintas; un gráfico no cambia de plantilla (`422`).
- `POST /api/me/charts`: solo `chart_template_id` es obligatorio; lo que no se envía se hereda de la plantilla (`custom_title` = nombre de la plantilla; `position` = primera libre). Con una plantilla genérica hay que enviar `entity`, `metric` y `period` (y `type` en `kpi`). Un usuario no puede tener dos gráficos iguales (mismos `type`, `entity`, `metric`, `group_by`, `period`, `date_from` y `date_to`; el título no cuenta y los ocultos también valen): `422` en `chart`. El panel web asocia cada gráfico a la plantilla cuya consulta coincide con la elegida y, si es una consulta propia, a la genérica de su forma; las sugerencias del menú de configuración son estas plantillas.
- `422`: posición fuera de 1–5 u ocupada, sexto gráfico (todo en `position`), `entity`/`metric`/`period`/`type` fuera de los enums, `group_by` no válido para la entidad, `CUSTOM` sin `date_from`, `user_id` en el `PATCH`.
- `PATCH` cambia cualquier campo salvo `user_id`; `is_active: false` lo oculta sin borrarlo (sigue ocupando su posición). Mover a una posición ocupada → `422`: para intercambiar usar `PUT /api/me/charts/positions` con `positions: [{id, position}]` (todos los que cambian); responde la lista ordenada. `GET /api/me/charts?active=1` trae solo los visibles.

## Usuarios, roles y pañoles

- `GET /api/roles` (`AD-01`): catálogo fijo `[{id, code, name}]` para el selector de rol. La API sigue recibiendo y devolviendo el **código** (`role: "PAN-01"`).
- `POST`/`PATCH /api/users` aceptan `storeroom_id` (pañol por defecto del usuario; `null` lo quita) y `career_ids` (lista; reemplaza las carreras del usuario; si no se envía no se tocan). `GET /api/users` filtra además por `storeroom_id` y `career_id`.
- `UserResource`: nuevos `storeroom_id` y `careers` (CareerResource; en el listado, el detalle, el alta/edición y `GET /api/me`).
- Pañoles: `GET /api/storerooms` (todos los autenticados; paginado, `search`), `GET /api/storerooms/{id}`, `POST`/`PATCH` (`AD-01`: `name`, `code` en mayúsculas con letras, números y guiones, único; `general_location`), `DELETE` (`AD-01`, `204`; `422` con `errors.storeroom` si tiene salas, usuarios o préstamos). `StoreroomResource`: `id`, `name`, `code`, `general_location`, `locations_count`, `users_count` (listado/detalle), auditoría y fechas (también dentro de `EquipmentUnit.storeroom`).
- Informativo: la columna `users.role` se retiró (el rol vive en `role_id`). El contrato no cambia: `role` sigue llegando y enviándose como código (`AD-01`, `DIR-01`, `PAN-01`, `PRO-01`) y `GET /api/users?role=` sigue filtrando por código.

## REQ-NF-01 — auditoría

- `GET /api/audit-logs` (`AD-01`; otros roles `403`): paginado, más reciente primero. Filtros `action` (exacta, o prefijo terminado en punto: `user.`), `auditable_type` (`user`|`equipment_unit`|`product`|`purchase`|`invoice_intake`), `auditable_id`, `user_id` (autor), `from`, `to`.
- `AuditLogResource`: `id`, `action`, `auditable_type`, `auditable_id`, `old_values`, `new_values` (objetos con solo los campos que cambiaron; nunca contraseñas), `user_id`, `user` (autor; `null` = sistema), `ip_address`, `user_agent`, `created_at`.
- Acciones: `user.created`, `user.updated`, `user.role_changed`, `user.activated`, `user.deactivated`, `user.password_changed`, `user.deleted`, `equipment_unit.written_off`, `product.written_off`, `purchase.created`, `purchase.status_changed`, `purchase.cancelled`, `invoice_intake.confirmed`, `invoice_intake.cancelled`.

## Formato de error en reglas de negocio

- Todos los `422` traen ahora `errors` además de `message` (antes algunos solo traían `message`): borrados bloqueados (`errors.location`, `errors.cajon`, `errors.ids` en el borrado masivo, `errors.product`, `errors.supplier`, `errors.equipment_unit`, `errors.storeroom`, `errors.student`), condición de un equipo (`errors.product_id`) y transiciones inválidas de préstamos, compras, cotizaciones, unidades y mantenciones (`errors.status`, junto a `allowed_transitions`). Las claves extra que ya existían (`products_count`, `blocked_ids`, `allowed_transitions`…) se mantienen. Basta con mostrar `message` o el primer error de `errors`.

## Reglas nuevas: carrera en préstamos, cotizaciones y presupuesto de facturas (noviembre 2026)

- **Préstamos** (`POST /api/loans/requests` y `POST /api/loans/checkout`): `career_id` pasa a ser **obligatorio** (selector con `GET /api/careers`). `LoanResource` trae `career_id` y `career` (CareerResource; en listados y detalle), junto a `subject`. `GET /api/loans` y su export filtran por `career_id`. Los préstamos anteriores quedan con `career_id: null`. **Rompe** a los clientes que crean préstamos sin enviarlo.
- **Cotizaciones**: `PATCH /api/quotations/{id}/status` es solo de `DIR-01` (`AD-01` recibe `403`: ocultar los botones de aceptar/rechazar/convertir para el admin). Cada cambio de estado notifica a `AD-01` y `DIR-01`. `QuotationResource` trae `responded_suppliers`, `min_quotations` (3) y `meets_min_quotations`.
- **Compras** (`POST /api/purchases`): `quotation_id` es **obligatorio** (ya no se crean compras desde cero; `supplier_id` e `items` pasan a ser opcionales). El mínimo de 3 proveedores que respondieron es una recomendación: con menos hay que enviar `quotation_justification` (motivo) o responde `422` en ese campo. `PurchaseResource` trae `quotation_justification`, `min_quotations` y, con la cotización cargada (detalle), `responded_suppliers` y `meets_min_quotations` (mostrar un aviso cuando es `false`).
- **Facturas**: el OCR detecta la carrera (nombre o sigla) y, si encuentra una sola, el borrador se crea con el presupuesto de esa carrera del año actual. `InvoiceIntakeResource` trae `detected_career_id` y `needs_budget`. Cuando `needs_budget` es `true` hay que pedir al usuario el presupuesto (`GET /api/budgets`) y enviarlo en `POST /api/invoice-intakes/{id}/confirm` como `annual_budget_id`; si falta responde `422` en ese campo. `POST /api/invoices/scan` devuelve además `career_id` (o `null`).

## Informe de novedades del pañolero (noviembre 2026)

- `POST /api/incident-reports` ahora acepta `PRO-01` y `PAN-01` con el mismo formulario. Esto reemplaza el `403` para `PAN-01` indicado en la sección siguiente: el botón de crear ya puede mostrarse en pañol.
- `teacher_name` guarda el nombre de quien reportó, aunque sea pañolero; la clave no cambia. `GET /api/incident-reports/mine` sigue siendo solo `PRO-01`, porque el pañolero ve sus informes en la bandeja.
- Quien crea un informe no recibe el aviso de creación, y no recibe el de cambio de estado si lo cambia él mismo.
- `location_id` del informe admite salas, talleres y pañoles; una bodega responde `422`. El selector debe filtrar por `tipo`.
- Fichas técnicas (`/equipment/{id}/technical-sheet` y `/equipment-units/{id}/technical-sheet`): siguen abiertas a todos, pero un docente ahora solo ve sus propios informes en el PDF. La ruta y su formato no cambian.

## Ficha de registro de mantenimiento (diciembre 2026)

- Nuevo: `GET /api/equipment-units/{id}/maintenance-sheet` (PDF, todos los autenticados): **ficha técnica de la unidad**, formulario INACAP de mantenciones. La web la muestra en `/equipos` (cada tipo de equipo se despliega con sus unidades y «Ver ficha») y la descarga desde la tabla de unidades de Inventario.
- Cambia: `GET /api/equipment/{id}/technical-sheet` devuelve las fichas INACAP de todas las unidades del producto (una hoja por unidad); ya no trae proveedor, foto ni informes de novedades. Misma ruta y nombre de archivo.

## Informe de novedades del docente (noviembre 2026)

- **Rompe:** `POST /api/equipment/{id}/reports` ya no existe. El informe se crea con `POST /api/incident-reports` y **solo `PRO-01`** puede (`PAN-01` recibe `403`; quitar el botón en pañol).
- Formulario (`multipart/form-data` si lleva foto): `subject`, `report_date` (opcional), `location_id` (selector de salas, `GET /api/locations`), `problems` (casillas marcadas, cada una con su descripción: `falla_equipo` = "Falla de equipos / instrumento / software", `falta_equipamiento`, `falta_insumo`, `otros`), `suggestion`, `signature` (PNG en base64 dibujado en un canvas), `evidence_photo` (opcional) y `equipment_code` (opcional). El nombre del docente lo pone el backend.
- Asociar un equipo: buscar con `GET /api/equipment-units/by-code/{code}` para mostrarlo y enviar ese `code` en `equipment_code`. Para insumos se envía el código de barras del producto; el del modelo de un equipo/maqueta responde `422` (hay que usar el de la unidad).
- Nuevas rutas: `GET /api/incident-reports/mine` (`PRO-01`: seguimiento de sus informes), `GET /api/incident-reports/{id}` (personal o dueño), `/pdf` y `/signature`.
- `IncidentReportResource` suma: `is_legacy`, `teacher_name`, `subject`, `report_date`, `location_id`, `location`, `problems[{type, description, label}]`, `suggestion`, `has_signature`, `signature_url`, `signed_at`, `pdf_url`. Los informes antiguos traen esos campos en `null` y `is_legacy: true`.
- Estados de los informes nuevos: `reportado` → `en_revision` → `resuelto` | `descartado` (usar `allowed_transitions`). Los antiguos conservan `en_reparacion`, `reparado`, `dado_de_baja`. Valores nuevos de `status`: `resuelto`, `descartado`.
- Notificaciones: al crearse un informe se avisa a `PAN-01`, `AD-01` y `DIR-01`; al cambiar el estado, al docente.
- El docente puede descargar la foto y el adjunto de **sus** informes; el PDF necesita la extensión PHP `gd` en el servidor para incrustar firma y foto.

## Solicitud remota ampliada del profesor (noviembre 2026)

Especificación completa: `docs/solicitud-prestamo-profesor.md`.

- `POST /api/loans/requests` (solo `PRO-01`) ahora recibe `career_id`, `subject`, `loan_date` (hoy o futura), `start_time` y `end_time` (`HH:MM`), `storeroom_id`, `location_id` (laboratorio: sala o taller **del pañol elegido**) e `items` (sin `product_id` repetido). El profesor es siempre el usuario del token; `user_id`/`teacher_id` se ignoran. `room` y `time_block` se rellenan solos.
- Selectores: pañol `GET /api/storerooms`; laboratorio `GET /api/locations?tipo=sala|taller&storeroom_id={id}` (filtro nuevo; cargar al elegir el pañol); carrera `GET /api/careers` (**ahora permitido a `PRO-01`**, lectura completa); insumos `GET /api/products?is_active=1`.
- `LoanResource` suma `storeroom_id`/`storeroom {id,name,code}`, `location_id`/`location {id,nombre,tipo}`, `start_time`/`end_time` (`HH:MM`) y `teacher {id,name}`. Los préstamos antiguos traen `null`.
- Filtros nuevos: `GET /api/loans/requests` (`storeroom_id`, `career_id`, `loan_date`); `GET /api/loans` y su exportación (`storeroom_id`, `location_id`, `loan_date`, además de `career_id`).
- La cola del pañol (`GET /api/loans/pending`) muestra solo las solicitudes del pañol del pañolero; `AD-01` ve todas y puede filtrar por `storeroom_id`. Mostrar pañol, laboratorio, horario y carrera en cada fila.
- Clientes antiguos (solo `room` + `time_block`, sin `location_id`/`storeroom_id`) siguen funcionando, pero `career_id` es obligatorio para todos.
- `packages/types`: agregar los campos de `CreatePrestamoPayload` y `Prestamo`; `packages/api-client`: `storeroom_id`, `career_id`, `loan_date` en `LoanRequestQueryParams` y `storeroom_id` en `LocationQueryParams`.
## Etiquetas 50x30 mm (impresora térmica)

- Nuevas rutas, solo `AD-01`, `DIR-01` y `PAN-01` (otro rol → `403`): `GET /api/products/{id}/label` (solo `insumo`; equipo/maqueta → `422`) y `GET /api/equipment-units/{id}/label` (equipos y maquetas, una etiqueta por unidad).
- Responden `application/pdf` (una página de 50x30 mm, código de barras Code128 + código en texto) con `Content-Disposition: attachment`. No es JSON: hay que pedir el binario con el token Bearer (`responseType: 'blob'`), no abrir la URL directo.

- **Facturas sin presupuesto ni compra (nov 2026)**: `POST /api/invoice-intakes` solo recibe `file`; ya no acepta `annual_budget_id` ni `purchase_id`, y `GET /api/invoice-intakes` ya no filtra por `annual_budget_id`. `InvoiceIntakeResource` pierde `annual_budget_id`, `purchase_id` y `annual_budget`. Confirmar una factura solo ingresa stock: no reserva, consume ni libera presupuesto.

## Facturas asociadas a órdenes de compra

- `InvoiceIntakeResource` suma `purchase_id` (null si no hay compra asociada).
- Al asociarse una orden, el confirm también deja la orden `completa`, libera su reserva y consume del presupuesto de la orden el total facturado (puede diferir de lo reservado). Si supera el disponible responde 422 en `items` y no se ingresa nada. Anular la factura repone el presupuesto, pero la orden sigue `completa`.
- `POST /api/invoice-intakes/{id}/confirm` acepta `purchase_id` opcional. Sin él, el backend asocia solo la compra abierta con los mismos productos y cantidades. El front puede mostrar `purchase_id` tras confirmar y ofrecer elegir la compra a mano si vino null.

## Compra desde varias cotizaciones y asociación de facturas (noviembre 2026)

- `POST /api/purchases` acepta además `quotation_ids` (mínimo 3, aceptadas, distintas) + `supplier_id` (contactado en todas): suma los ítems por producto con el precio ofertado por ese proveedor y deja todas `convertida`. Con `quotation_ids` no aplica `quotation_justification`.
- `GET /api/purchases?linkable=1`: órdenes que esperan factura (selector manual).
- `POST /api/invoice-intakes/{id}/confirm` acepta `purchase_id` (manual); sin él usa la del borrador o busca la OC con los mismos productos y cantidades. Con OC se usa su presupuesto, se libera la reserva, se consume lo facturado y la OC queda `completa`. `InvoiceIntakeResource` suma `purchase{code,status}` y `linked`.

- `PATCH /api/quotations/{id}/responses` acepta `items: [{product_id, offered_unit_price}]` (precio por producto de la oferta del proveedor). Sin esos precios, `POST /api/purchases` desde cotización responde 422 en `items.N.unit_price`. Toda OC exige `quotation_id` o `quotation_ids`: no hay modo manual.

## Ronda TASK.md: reserva, exceso, duplicados y trazabilidad

- `AnnualBudgetResource` y `BudgetSummaryResource`: nuevo `free_amount` = `available_amount` − `reserved_amount` (lo gastable). **`available_amount` ya no baja al reservar una OC** (= inicial − consumido); `consumed_amount` = inicial − available. Reservar y consumir validan contra `free_amount`. `available_amount` puede ser negativo si DIR-01 autorizó un exceso.
- `POST /api/invoice-intakes/{id}/confirm`: si lo facturado supera lo libre responde `422 {message, code: "over_budget", over_by, free_amount, total}`. ~~Reenviar con `allow_over_budget: true` solo funciona para `DIR-01`~~ (retirado, ver abajo).
- Factura duplicada (mismo `document_number` y proveedor, vigente): `422` en `document_number`. `linked` indica si quedó asociada a una OC.
- Nuevo `GET /api/purchases/{id}/trace` (AD-01, DIR-01, PAN-01): `{purchase, quotations[], invoices[], budget_movements[], stock_entries[]}`.
- OCR local: detecta el número de factura en `prueba1..3` (`N* 1111`, `Ne208`, `N? 20050`).

## Mantenciones por carrera

- Nueva ruta `GET /api/maintenance-records/summary` (`AD-01`/`DIR-01`/`PAN-01`, `PRO-01` → `403`; query `year`, `from`, `to`; `422` si `to` < `from`). `data`: `careers[]` (`career_id`, `name`, `code`, `total`, `by_status` con `en_curso`/`finalizada`/`anulada`, `units`) y `total` (`total`, `by_status`, `units`). Ruta estática antes de `/maintenance-records/{id}`.

## Revisión de la solicitud remota (noviembre 2026)

Contrato completo en `docs/revision-solicitud-prestamo.md`. Sin cambios incompatibles.

- **Nuevo** `GET /api/loans/{id}/review` (`PAN-01`, `AD-01`): `data` con `loan_id`, `code`, `status`, `storeroom`, `can_approve` e `items[]` (`item_id`, `product_id`, `name`, `quantity`, `has_units`, `available_quantity`, `shortage`, `location`, `cajon`, `suggested_units`, `available_units`). `422` en `status` si la solicitud ya no está `pendiente`.
- `POST /api/loans/{id}/approve`: cuerpo opcional `items: [{item_id, unit_ids}]`. Sin `items` o con `items: []` sigue asignando automáticamente. La forma de la respuesta no cambia: el préstamo viene en `loan`, no en `data`.
- **422 nuevos en `approve`:** `items.{i}.item_id`, `items.{i}.unit_ids` e `items.{i}.unit_ids.{j}`.
- La revisión no reserva unidades: otra operación puede tomarlas antes de aprobar. Ante un `422`, volver a pedir la revisión.

## Préstamos limitados al pañol de `PAN-01` (noviembre 2026) — Pronto

El profesor decide a qué pañol envía la solicitud, y solo ese pañol la atiende. El pañol de un `PAN-01` es `users.storeroom_id` o, si no tiene uno, el pañol por defecto. `DIR-01` y `AD-01` no se limitan.

- `GET /api/loans`, `GET /api/loans/export` y `GET /api/students/{id}/loans`: `PAN-01` recibe solo préstamos de su pañol. Un filtro `storeroom_id` de otro pañol devuelve una lista vacía, así que no conviene ofrecerle ese filtro.
- `GET /api/loans/{id}`, `GET /api/loans/{id}/review` y `POST /api/loans/{id}/approve`, `/reject` y `/deliver`: `403` si el préstamo es de otro pañol.
- `POST /api/loans/checkin`: `403` si `loan_id` es de otro pañol.
- `POST /api/loans/checkout`: `403` si `storeroom_id` es de otro pañol. Sin `storeroom_id` se usa su pañol, como hasta ahora; el mostrador web no lo envía.
- `GET /api/equipment-units/{id}`: `active_loan` viene `null` si el préstamo es de otro pañol, aunque la unidad esté `prestado`.
- `GET /api/equipment-units/{id}/technical-sheet`: el historial de préstamos solo incluye los de su pañol.
- Sin cambios: `GET /api/loans/pending`.

## Disponibilidad por pañol en la solicitud del profesor (ya implementado en el backend) — Pronto

El panel muestra `quantity`, que es el total de todos los pañoles, pero `POST /api/loans/requests` valida solo el pañol elegido. Por eso un producto puede mostrar 8 existencias y rechazarse con "hay 0 disponibles". Plan y contrato completos en `docs/disponibilidad-por-panol.md`. Ya disponible: `GET /api/products?storeroom_id={id}` suma `available_in_storeroom`. Sin cambios incompatibles.

- **Nuevo parámetro** `GET /api/products?storeroom_id={id}`: cada producto suma `available_in_storeroom` (entero). No excluye productos; sin el parámetro, la respuesta no cambia. `422` en `errors.storeroom_id` si no es válido.
- Al elegir el pañol, volver a pedir los productos con `storeroom_id`, mostrar `available_in_storeroom` como existencias y usarlo como máximo de la cantidad.
- Deshabilitar el producto si es `0`; si cambia el pañol, revalidar las cantidades ya agregadas.
- Mantener el manejo del `422` de la solicitud: el dato no reserva unidades.

## Nuevo flujo de compras (solicitud de compra) — rompe contrato
Contrato completo y fases en `NUEVO-FLUJO-COMPRAS.md` §5. Esta sección fija las **claves JSON reales** a medida que se implementan (el backend manda).

### Fase 7 — Flujo antiguo de cotizaciones en solo lectura ✅ (rompe contrato)
Rutas **retiradas** (el frontend debe quitar sus pantallas/llamadas):
- `POST /api/quotations` → `405`.
- `POST /api/quotations/{id}/resend` → `404`.
- `PATCH /api/quotations/{id}/status` → `404`.
- `PATCH /api/quotations/{id}/responses` → `404`.
- `POST /api/purchases` (con o sin `quotation_id`/`quotation_ids`) → `405`. Las OC se crean solo con `POST /api/purchase-requests/{id}/order`.

Se mantienen (historial): `GET /api/quotations`, `GET /api/quotations/{id}`; `QuotationResource` conserva sus claves pero `allowed_transitions` viene siempre `[]`. `GET /api/purchases*` y las acciones sobre OC existentes (`status`, `cancel`, `arrival-scan`, `trace`) no cambian. Las cabeceras `Deprecation` ya no aplican (las rutas no existen).

### Fase 1 — Áreas de proveedor ✅ implementado
- Enum (valor → etiqueta): `informatica` → Informática, `diseno` → Diseño, `telecomunicaciones` → Telecomunicaciones, `ciberseguridad` → Ciberseguridad.
- `SupplierResource` suma `areas: string[]` (siempre presente, ordenado alfabéticamente; `[]` en proveedores anteriores al flujo). Claves: `id, name, contact_name, email, phone, rut, address, category, areas, is_active, created_at, updated_at` (+ `products_count` en el listado, `products` en el detalle).
- `POST /api/suppliers`: `areas[]` **obligatorio** (≥1, sin tope, sin repetir) → `422` en `areas` / `areas.N`.
- `PUT|PATCH /api/suppliers/{id}`: `areas[]` reemplaza; si se omite se conservan. Si el proveedor no tiene áreas (datos viejos), cualquier edición exige `areas` (`422` en `areas`): el formulario debe pedirla.
- `GET /api/suppliers?area=diseno` filtra (proveedores con esa área entre las suyas); valor inválido → `422` en `area`.
- `category` sigue en la respuesta y el body pero queda en retiro: no mostrarlo en formularios nuevos.

### Fases 2–6 — Solicitud de compra ✅ implementado
Rutas y reglas en `ENDPOINTS.md` §6.1. Lectura `AD-01`, `DIR-01`, `PAN-01`; **toda escritura solo `DIR-01`** (a `AD-01` ocultarle los botones: recibe `403`).

**Estados** (`status` → `status_label`): `borrador` Borrador, `aprobada` Aprobada, `enviada` Enviada, `cotizada` Cotizada, `con_oc` Con OC, `facturada` Facturada, `cancelada` Cancelada. Vueltas automáticas: `cotizada → enviada` (se quitó una cotización y quedan < 3) y `facturada → con_oc` (se anuló la factura).

**`PurchaseRequestResource`** (`data` en detalle/listado; `purchase_request` en `send`/`resend`/subida de cotización):
- Siempre: `id, code, status, status_label, annual_budget_id, created_by, approved_by, approved_at, sent_at, selected_quotation_id, notes, min_quotations (3), created_at, updated_at`.
- Banderas por estado (usar para habilitar botones): `can_edit, can_approve, can_send, can_resend, can_upload_quotation, can_remove_quotation, can_select_quotation, can_issue_order, can_cancel`.
- Según carga: `quotations_count` (listado y detalle), `annual_budget` (`AnnualBudgetResource`), `creator`, `approver` (`UserResource`), `items[]`, `areas: string[]` (detalle), `suppliers[]` (detalle), `quotations[]` (detalle), `order` (`PurchaseResource` o `null`).
- Listado: carga `items.product`, `annual_budget`, `creator`, `order`, `quotations_count`. Detalle: además `areas`, `suppliers.supplier`, `quotations.supplier`, `quotations.items`, `order.supplier`, `order.items`, `order.invoices`, `approver`.

**`PurchaseRequestItemResource`**: `id, purchase_request_id, product_id, quantity, product{id, name, type, barcode}`.

**`PurchaseRequestSupplierResource`** (contactado): `id, purchase_request_id, supplier_id, supplier (SupplierResource), email_status ('enviado'|'fallido'|'pendiente'), email_sent_at, email_error`.

**`PurchaseRequestQuotationResource`**: `id, purchase_request_id, supplier_id, supplier, total (number), received_at, uploaded_by, original_name, file_url, created_at, items[{purchase_request_item_id, unit_price (number)}]`. `file_url` es una ruta autenticada: pedirla con `getBlob()` (Bearer), no abrirla directo. "Elegida" = `id === selected_quotation_id`.

**`PurchaseResource`** suma: `purchase_request_id, purchase_request ({id, code, status} si se carga), order_number, has_order_file, order_file_url` (blob, solo OC de solicitud) e `invoices[]` (`InvoiceIntakeResource`, cuando se carga: en `order` del detalle).

**Respuestas especiales**
- `POST …/send` y `…/resend` → `{message, emails_sent, emails_failed, purchase_request}`.
- `POST …/quotations` (`multipart`: `supplier_id`, `file`, `total`, `received_at?`, `items[N][purchase_request_item_id]`, `items[N][unit_price]`, uno por ítem de la solicitud) → `201 {quotation, purchase_request}`.
- `DELETE …/quotations/{q}` → `204`.
- `POST …/order` (`multipart`: `order_number`, `file`) → `201 {data: PurchaseRequestResource}`; `422` en `total` si el presupuesto libre no alcanza.
- `GET /api/purchase-requests/areas` → `{data: [{value, label}]}` (sirve también para el formulario de proveedores).
- Errores de estado: `422` con `errors.status`.

**Facturas (Fase 6)**
- `POST /api/invoice-intakes` y `POST /api/invoice-intakes/{id}/confirm` aceptan `purchase_request_code` (`SC-AAAA-NNNN`): liga la factura a la OC de esa solicitud (debe estar `con_oc`; si no, `422` en `purchase_request_code`). Funciona aunque la reserva de la OC ya se haya liberado (re-facturar tras anular una factura). Para el buscador: `GET /api/purchase-requests?status=con_oc&code=…`.
- Al confirmar, la solicitud pasa a `facturada`; al anular la factura, vuelve a `con_oc`.
- **Corrección a la nota "Facturas sin presupuesto ni compra (nov 2026)" del `front-end.md` del frontend:** el backend **sí** acepta `annual_budget_id` y `purchase_id` en `POST /api/invoice-intakes` (y `InvoiceIntakeResource` mantiene `annual_budget_id`, `purchase_id`, `purchase`, `linked`, `needs_budget`), y confirmar **sí** mueve presupuesto (libera la reserva de la OC y consume lo facturado). Desde el commit `6f2bf77`, confirmar una factura sin OC con un presupuesto que tiene OC con reserva pendiente responde `422` en `purchase_id` pidiendo elegir una de esas OC. Esa nota del frontend está desactualizada: el contrato vigente es el de `ENDPOINTS.md` §4.2.

**Compras**
- `POST /api/purchases/{id}/cancel` sobre una OC de solicitud → `422` en `status`: cancelar desde la solicitud.
- `GET /api/purchases/{id}/trace` suma `purchase_request` (o `null`) con `items`, `areas` y `quotations`.
- `POST /api/quotations` y `POST /api/purchases` se retiraron (ver Fase 7 arriba).

- **2026-11-12 — `PurchaseRequestResource`:** `annual_budget` incluye `career` (`{id, code, name, …}`) en el listado y el detalle de `/api/purchase-requests`; antes llegaba sin carrera y el front rotulaba "Carrera #N". No rompe contrato.

## Código maestro y descripción de categoría de Oracle en productos (noviembre 2026) — Pronto

- `ProductResource` suma `master_code` (string \| null), `oracle_category_id` (int \| null) y `oracle_category` (`{id, name}` \| null; viene en listado, detalle, alta y edición).
- `POST /api/products` y `PATCH /api/products/{id}` aceptan ambos campos, **opcionales**. Enviar `null` (o `master_code: ""`) los borra; omitirlos no los toca.
- `master_code`: código `Art` del maestro de artículos de Oracle (p. ej. `OF33075`). Máx. 30, solo letras, números, `.`, `-`, `_`; el backend lo pasa a mayúsculas. **Único** entre productos (`422` en `errors.master_code`).
- Catálogo: `GET /api/oracle-categories` (lista completa sin paginar, `{id, name}`) y `POST /api/oracle-categories` (`{name}` → `201`; `422` si ya existe). Roles `AD-01`, `DIR-01`, `PAN-01`. El selector debe permitir elegir una existente o agregar una nueva.
- `GET /api/products?search=` también busca por `master_code`.

## Códigos de unidad y código de activo por unidad (noviembre 2026, `docs/codigos-unidad.md`) — Implementado, rompe contrato

- Los códigos de unidad pasan a `EQP-AP-012456-01`; las existentes se renumeran.
- `EquipmentUnitResource` suma `codigo_activo`; `POST /api/products/{id}/units` y `PATCH /api/equipment-units/{id}` lo aceptan.
- `codigo_activo` del producto solo para insumos (`422` en equipos y maquetas).

## Código de activo en productos (noviembre 2026, `docs/codigo-activo.md`) — Implementado

- `ProductResource` suma `codigo_activo` (string \| null).
- `POST /api/products` y `PATCH /api/products/{id}` lo aceptan, **opcional**. `null` o `""` lo borran; omitirlo no lo toca. Máx. 30, letras, números, `.`, `-`, `_`; se guarda en mayúsculas; no es único.
- `GET /api/products?search=` también busca por `codigo_activo`.

## Códigos de ubicación y devolución con escaneo (implementado, noviembre 2026) — Rompe contrato

Plan y contrato completos en `docs/codigos-ubicacion.md`. **Implementado en backend y frontend (fases 1 a 5), verificado de punta a punta.**

Ya disponible (Fase 1):
- `LocationResource` suma `code` (código corto de sala, `[A-Z0-9]{2,10}`, único, no editable). `POST /api/locations` acepta `code` opcional (se pasa a mayúsculas; `422` en `code` si es inválido o está tomado); si no viene, el backend lo sugiere con la regla del plan y sufijo numérico si choca (`PREDES2`). En `PATCH`/`PUT` un `code` distinto al actual responde `422` en `code` («El código de la sala no se puede cambiar.»); igual al actual se ignora.
- `cajones.barcode` pasó de `EST-…` aleatorio a `{code de la sala}-{codigo normalizado}` (`L206-RACK-R1`), calculado al crear y recalculado al cambiar `codigo` o `location_id`. `422` en `codigo` si el normalizado supera 12 caracteres, si queda vacío («El código del cajón debe tener al menos una letra o un número.») o si ya existe en la sala («Ya existe un cajón con el código {CODIGO} en esta sala.»). `CajonResource` trae `location.code` cuando la sala viene cargada.
- Rutas nuevas (`AD-01`, `DIR-01`, `PAN-01`): `GET /api/cajones/by-code/{code}` (sin distinguir mayúsculas; `404` «No existe un cajón con el código {code}.») y `GET /api/cajones/{id}/label` (PDF 50x30 mm, `etiqueta-{barcode}.pdf`).
- Códigos de la base de desarrollo: `PCENTRAL`, `E301`, `T102`, `PREDES`, `BODEGAE`, `L204`, `L206`, `E205`.

Ya disponible (Fase 2, rompe contrato; va junto con la Fase 4 del frontend):
- **`POST /api/loans/checkin` cambia:** equipos/maquetas envían `units: [{id, cajon_id}]` (obligatorio, ≥1) en lugar de `unit_ids` (eliminado: un payload antiguo responde `422` en `items.{i}.units`). Solo se devuelven las unidades enviadas y cada una queda en el cajón escaneado; `extraviado` no lleva cajón ni cambia el de la unidad. Insumos envían `cajon_id` (debe ser su cajón registrado; si el producto no tenía, lo registra). Todo cajón debe ser del pañol del préstamo (solo unidades; el cajón registrado de un insumo puede estar en otro pañol). Mensajes y campos de error en `ENDPOINTS.md` y `docs/codigos-ubicacion.md`.
- `LoanItemResource`: el objeto `cajon` del ítem y el `cajon` de cada unidad suman `barcode` (código completo `L206-RACK-R1`). `GET /api/loans`, `GET /api/loans/{id}` y la respuesta de `checkin` cargan el cajón del producto, así que `items[].cajon` viene con datos cuando el producto tiene cajón. Las claves de primer nivel de `LoanItemResource` no cambian.

## Mapa de salas: zonas y estantes (REQ-22, implementado en backend y frontend, noviembre 2026) — Informativo

Plan y contrato en `docs/mapa-salas.md` (rama `mapa-salas`); la pantalla en `FrondEnd-SGIA/docs/mapa-salas.md`; detalle de cada endpoint en `ENDPOINTS.md` §2.2. No rompe contrato: todo es aditivo.
- Nuevos: `GET /api/locations/{id}/map`, CRUD `/api/estantes` (+ `/{id}/contents`) y CRUD `/api/zonas`.
- `LocationResource` suma `map_width_cm` y `map_height_cm` (`null` si no se definen); `PATCH /api/locations/{id}` los acepta, siempre juntos.
- `CajonResource` suma `estante_id` y `estante: {id, codigo}`; `POST`/`PATCH /api/cajones` aceptan `estante_id`; `GET /api/cajones` filtra por `estante_id` y `sin_estante=1`.
- **`/api/estantes` es una entidad nueva** (el mueble del plano), no el alias de cajones que se retiró en B3b.

## Cajones llenos (implementado en backend y frontend, noviembre 2026) — Informativo

Plan y contrato en `docs/cajones-llenos.md`. No rompe contrato: todo es aditivo.
- `CajonResource` suma `lleno: boolean`; `POST`/`PATCH /api/cajones` aceptan `lleno` (`DIR-01`, `PAN-01`).
- `estante.cajones[]` (en `/api/locations/{id}/map` y `/api/estantes`) y `cajones[]` de `/api/estantes/{id}/contents` suman `lleno`.
- Es informativo: no bloquea asignar productos ni unidades al cajón.

## Exportación Excel real y notificaciones ocultables (implementado en backend y frontend, noviembre 2026) — Informativo

Plan y contrato en `docs/exportaciones-y-campana.md`. No rompe contrato.
- `GET /api/loans/export?format=excel` (o `xlsx`) pasa a devolver un `.xlsx` real; `csv` sigue igual. El export filtra fechas con `from`/`to` (no `from_date`/`to_date`).
- Nuevo `POST /api/alerts/{id}/dismiss` (`DIR-01`, `PAN-01`, `204`): oculta la alerta solo para el usuario. `GET /api/alerts/critical-stock?exclude_dismissed=1` la excluye de `data` y de `counts`.

## PDFs con el estilo de la web (implementado, noviembre 2026) — Informativo

Plan en `docs/pdf-estilo-trazo.md`. No cambia ningún endpoint ni nombre de archivo: solo el diseño de los PDFs (layout común, Geist, estados legibles, número de página; el historial de préstamos pasa a A4 horizontal).

## Mantenciones filtrables por carrera (implementado en backend y frontend, noviembre 2026) — Informativo

Plan en `docs/mantenciones-por-carrera.md`. No rompe contrato: `GET /api/maintenance-records` suma los parámetros `career_id` (carrera del producto de la unidad) y `sin_carrera=1`; `422` si `career_id` no es entero.


## Reportes Excel por pantalla (implementado en backend y frontend, noviembre 2026) — Informativo

Plan y contrato en `docs/reportes-excel.md`. No rompe contrato: todo es aditivo.
- Rutas nuevas `GET /api/<recurso>/export` (productos, unidades, alertas, mantenciones, novedades, estudiantes, solicitudes de compra, órdenes, facturas, presupuestos, proveedores, auditoría, usuarios, monitoreo). Aceptan los mismos filtros que su listado; roles: los de la pantalla con el botón; responden un `.xlsx` (`Content-Disposition` con el nombre) y la cabecera `X-Report-Truncated: 0|1`.
- `GET /api/loans/export?format=xlsx` suma las hojas «Detalle» e «Info» y fechas reales; la hoja «Préstamos» mantiene sus columnas.
- La web envía los filtros activos de cada pantalla con `exportReport` y el botón compartido `ExportExcelButton`; el historial ahora también envía el estado.
- `audit_logs` acepta `auditable_type=report` (exportaciones con datos personales, acción `report.export`).

- Ampliación (2026-11-25, implementada): nuevo `GET /api/locations/export` (`DIR-01`, `PAN-01`, `AD-01`; `search`, `tipo`, `storeroom_id`, `location_id`); todas las hojas de operaciones suman la columna «Año» junto a su fecha, y los años salen sin separador de miles.

## Centro de reportes con vista previa (implementado, noviembre 2026) — Informativo

Plan y contrato en `docs/centro-reportes.md`. No rompe contrato: todo es aditivo.
- `preview=1` en cada `/export`: JSON con hojas, tipos, 20 filas, total, totales e Info.
- `from`/`to` nuevos en alertas, novedades, órdenes, movimientos y monitoreo; `estado` y `oracle_category_id` en productos; `search` en alertas.
- Nuevos `GET /api/reports/period` y `GET /api/me/report-downloads`. Hoja «Resumen», fila de totales y fila «Alcance» en los `.xlsx`.

## Rankings en el centro de reportes (implementado, noviembre 2026) — Informativo

Plan y contrato en `docs/reportes-rankings.md`. Aditivo: `GET /api/reports/top-suppliers` (DIR-01) y `GET /api/reports/top-teachers` (DIR-01, PAN-01), con `from`/`to` obligatorios, `top` y `preview=1`. En el frontend solo se suman al catálogo, en el grupo «Rankings».

## Suscripción de reportes por correo (implementado, noviembre 2026) — Informativo

Contrato en `docs/suscripcion-reportes.md` (implementado también en la web; auditoría suma la acción `report.email`). Aditivo: `GET/POST /api/me/report-subscriptions`, `PATCH/DELETE /api/me/report-subscriptions/{id}` y `POST /api/me/report-subscriptions/{id}/send`. En `/reportes`: botón «Recibir por correo» (frecuencia semanal, mensual o semestral con los filtros elegidos) y panel «Mis suscripciones» (pausar, enviar ahora, quitar; aviso si `meta.mail_enabled` es falso).

## Foto de factura desde la app móvil (`docs/escaneo-factura-movil.md` del backend)

- [x] App móvil: DIR-01 puede ingresar y ve solo «Facturas».
- [x] App móvil: tomar o elegir la foto, enviarla a `POST /api/invoice-intakes` y ver el borrador creado.
- [ ] Verificado con una factura real en un teléfono.

## Cuenta en la app móvil (`docs/cuenta-movil.md` del backend)

- [x] Pestaña «Cuenta»: datos, cambio de contraseña, sesiones y cerrar sesión (docente y director).

## Facturas de compras anteriores y carrera detectada (`docs/facturas-anteriores.md` del backend)

- [x] Revisión web: selector de presupuesto visible con la carrera detectada.
- [x] Confirmar como compra anterior (sin presupuesto, motivo, stock por ítem) y anular.

## Cotizaciones: lectura y comparación (`docs/cotizaciones-lectura-comparacion.md` del backend)

- [x] Matriz de comparación por ítem y proveedor con botón «Elegir».
- [x] Subida múltiple con lectura automática y revisión.

## Carga masiva de inventario (`docs/carga-masiva-inventario.md` del backend)

- [x] Vista previa y carga con cruce de columnas y decisión por coincidencia.
- [x] Asistente en Inventario (PAN-01 y DIR-01).

## Cierre de brechas (`docs/cierre-trazabilidad.md`)

- [x] Etapas 1 a 6 en web y app.

## Lectura de tablas en el OCR local (`docs/lectura-tablas-ocr.md` del backend)

Sin cambios de contrato. `POST /api/invoices/scan`, `POST /api/invoice-intakes` y `POST /api/purchase-requests/{id}/quotations/scan` devuelven las mismas claves, pero el lector local (respaldo de Textract y lectura de cotizaciones) detecta más ítems: descripciones de varias líneas (unidas en `name`) y filas con descuento. Con descuento, `unit_price` es el precio efectivo (total de la fila ÷ cantidad). La pantalla de revisión sigue igual: todo editable.

## OCR con fotos reales (`docs/plan-pruebas-ocr.md` del backend)

Sin cambios de contrato. `supplier_name` ahora trae el nombre **registrado** del proveedor cuando se reconoce por RUT o nombre (junto con `supplier_id`), y `invoice_number` queda `null` si el documento es una orden de compra. Un ítem puede traer la cantidad deducida (total ÷ precio) cuando no se lee.

## Ficha de registro de mantenimiento (diciembre 2026, `docs/mantenciones-por-carrera.md` decisiones 12–15)
- `MaintenanceRecord` suma `activity_description` (qué se le hizo, en palabras) y `purchase_order_number` (OC del servicio). Ambos editables en `PATCH /api/maintenance-records/{id}`.
- **Rompe:** `POST /api/maintenance-records/{id}/finish` exige `activity_description` (`422` si falta). Acepta `performed_at` (fecha de realización, entre el inicio y hoy).
- Nuevo `POST /api/equipment-units/{id}/maintenance-records/history` (`PAN-01`): mantención pasada ya finalizada, sin cambiar el estado de la unidad.
- `GET /api/maintenance-records/summary`: cada carrera y el total suman `due` (faltantes: unidades con mantención vencida, no en taller ni de baja).
- La hoja de vida PDF de la unidad lista las mantenciones como la ficha en papel: fecha de realización, tipo, actividad realizada, empresa (o «Interno»), OC, costo y estado.

## Foto opcional de productos en fichas y PDF (diciembre 2026)
- Sin cambios de contrato: la foto de `POST /api/products/{id}/photo` (opcional, cualquier tipo) ahora sale en la ficha técnica PDF del producto y en la hoja de vida PDF de cada unidad. Sin foto, los PDF quedan como antes.

## Factura directa y presupuesto por área (diciembre 2026)
- `InvoiceIntakeResource` suma `without_purchase` (booleano): la factura llegó sin orden de compra.
- `POST /api/invoice-intakes` acepta `without_purchase` (prohíbe `purchase_id` y `purchase_request_code`). `POST /api/invoice-intakes/{id}/confirm` también; si se omite, vale lo guardado en el borrador. Con `true` no se asocia ninguna OC y se descuenta del presupuesto elegido aunque tenga OC pendientes (antes: `422` en `purchase_id`).
- La carrera detectada por el OCR sin presupuesto propio usa el único presupuesto del año de su área.
- Al subir, si el proveedor leído por el OCR tiene una sola OC asociable, el borrador ya trae esa `purchase_id` y `raw_ocr_payload.purchase_detected: true`. La web la muestra fija con «Elegir otra»; sin OC puesta, exige elegir una o «factura directa» antes de confirmar.
- `RealisticDemoSeeder`: un presupuesto 2026 por área (ligado a II, DDW e IAR). La OC de la factura 1 (Electroplus) sale de la solicitud SC-2026-0005 con los productos y precios de la factura y un PDF de OC generado. El frontend muestra el área como nombre del presupuesto cuando la carrera la trae.

## Razón al anular una factura (diciembre 2026)
- **Rompe:** `POST /api/invoice-intakes/{id}/cancel` exige `reason` (5 a 500 caracteres; `422` en `reason` si falta).
- `InvoiceIntakeResource` suma `cancellation_reason` (`null` si no está anulado). La razón también va en `new_values.cancellation_reason` del registro de auditoría `invoice_intake.cancelled`.

## Mantención desde la devolución y novedades por alumno (diciembre 2026)

- `GET /api/loans` y `GET /api/loans/{id}`: cada unidad trae `open_incident_report` (`{id, code}` o `null`), el informe de novedades sin cerrar más reciente. La devolución lo muestra como aviso.
- `POST /api/loans/checkin`: fila con `send_to_maintenance: true` (solo equipo/maqueta) devuelve las unidades sin cajón, las deja `en_reparacion` y abre por cada una una mantención correctiva ligada a su informe abierto. `units[].notes` (opcional) es la nota técnica. En un insumo, `422` en `items.{i}.send_to_maintenance`.
- `POST /api/incident-reports`: `reported_for` (opcional, solo `PAN-01`) es el nombre del alumno por quien informa el pañol; queda en `teacher_name`. Otro rol `422`.
- Profesor: el selector de «mis equipos prestados» sale de `GET /api/loans/requests` (préstamos `procesado`, unidades sin `returned_at`) y envía el código como `equipment_code`; no hay endpoint nuevo.

## Lectura y comprobación de la OC antes de subirla (dic 2026)

Nuevo `POST /api/purchase-requests/{id}/order/scan` (`DIR-01`, `file` multipart, 10 por minuto; no guarda). Respuesta:

```json
{ "order_number": "IP8344", "readable": true,
  "supplier": { "expected": "Zenner SpA", "detected": "Zenner SpA", "matches": true },
  "items": [{ "purchase_request_item_id": 3, "product_name": "Tarjeta…", "detected_name": "TARJETA DE INTERCONEXION…" }],
  "matches": true }
```

`order_number` y `detected_name` son `null` si no se reconocen; `supplier.matches` es `null` si no se reconoció al proveedor. La web oculta el campo «N° de la orden de compra» hasta elegir el archivo (solo lectura si se leyó, editable si no), muestra la comparación y, si `matches` es `false`, exige confirmar que el archivo es la OC de esta solicitud antes de subirla. `POST …/order` sigue igual.

## Reserva de unidades por horario (dic 2026, `docs/reserva-por-horario.md`)

- Aprobar ya no deja las unidades `prestado`: las reserva para el horario con margen de 30 minutos y pasan a `prestado` al entregar. El conteo «disponible» de un producto ya no baja al aprobar.
- `GET /api/loans/{id}/review` de una `en_proceso`: nuevo `items[].missing_units` (asignadas que aún no vuelven al pañol, misma forma de unidad); `suggested_units` ya trae el reemplazo, y `shortage` de equipos y maquetas puede ser `> 0` si no hay reemplazo. El diálogo de entrega debe mostrar `missing_units` y marcar el reemplazo como cambiado.
- `deliver` responde `422` si una unidad entregada no está en el pañol o está reservada para otra clase.
- Se quitó la liberación automática al terminar el horario: una unidad no devuelta sigue `prestado` y el préstamo aparece atrasado.

## «Enviar por correo» en /reportes (dic 2026)

Aditivo: `POST /api/me/reports/email` con `{ report_id, title, path, params, from, to }` (los mismos `report_id`/`title`/`path`/`params` que la suscripción, más el período elegido en la pantalla; en reportes «foto» y por año, `from`/`to` del día o del año). Manda el reporte una vez y ya al correo del usuario y responde `200 { message: "El reporte se envió a …" }`; `422` (`errors.report_id`) si el rol no puede ese reporte, `429` por `throttle:sensitive`. No crea suscripción ni toca «Mis suscripciones». Contrato en `docs/suscripcion-reportes.md`.

## RUN de usuarios (dic 2026)

Aditivo: `UserResource` (y `GET /api/me`) trae `run` (`12345678-9` o `null`). `POST /api/users` y `PATCH /api/users/{id}` aceptan `run` opcional: RUN chileno válido (con o sin puntos), único; `''` lo quita; `422` en `errors.run` si es inválido o está repetido. El formulario de usuarios de la web ya lo pedía al crear (antes se ignoraba) y no deja editarlo.


## Código automático de cajones (dic 2026)

Aditivo: `POST /api/cajones` acepta `codigo` vacío u omitido y genera el siguiente libre de la sala: `{código del estante sin EST-}-{n}` (`EST-A1` → `A1-3`) o `CAJ-{n}` sin estante. La respuesta trae el `codigo` y `barcode` generados. Con `codigo` todo sigue igual. La web ofrece «Automático / Manual» en «Nuevo cajón / gaveta».


## Solicitud de compra solo con presupuesto del año (dic 2026)

`POST /api/purchase-requests` y `PATCH /api/purchase-requests/{id}` rechazan (`422` en `errors.annual_budget_id`) un presupuesto que no sea del año en curso. La web filtra el selector de presupuesto al año actual en la solicitud y en la factura directa; el filtro de la lista de facturas sigue mostrando todos los años.


## Push de informes de novedades y de devolución (dic 2026)

Aditivo, solo push (sin cambios de rutas ni de recursos):
- `IncidentReportNotification` suma el canal Expo: informe nuevo a `PAN-01` y `DIR-01` (título «Nuevo informe de novedades») y cambio de estado a quien lo reportó (título «Informe NV-…»), con `data = { type: "incident_report", incident_report_id, status }`.
- `POST /api/loans/checkin` avisa al docente solicitante cuando la devolución cierra el préstamo (las parciales no): `LoanStatusNotification` («Se registró la devolución de tu préstamo PR-…», más «N ítem(s) quedaron como dañados/extraviados»), `data.type = "loan_status"`.
- La app móvil registra el dispositivo también para `DIR-01` (`POST /api/devices` ya admitía todos los roles). Al tocar `incident_report`, el docente abre «Novedades».


## Devolución: insumo consumido (dic 2026)

- `POST /api/loans/checkin` acepta `condition: "consumido"` solo en insumos, con `consumed_quantity` opcional (por defecto, todo lo prestado; más que lo prestado: `422` en `items.{i}.consumed_quantity`). Lo consumido no reintegra stock ni suma a `quantity_written_off` (se gastó en clases); el resto vuelve al stock y pide `cajon_id`. Si se consumió todo, no lleva cajón. El ítem del préstamo trae `consumed_quantity` (0 salvo en lo consumido). En un equipo o maqueta responde `422` en `items.{i}.condition`. El ítem queda con `return_condition = "consumido"` y el aviso al docente suma «N insumo(s) se registraron como consumidos».
