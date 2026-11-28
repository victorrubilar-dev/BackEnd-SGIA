### REQ-03 — Alta/edición de productos vía escaneo de facturas (FU-02, DIR-01 y AD-01)
- [x] Endpoint `POST /api/invoices/scan` (alias `/products/scan-invoice`) que recibe la factura y devuelve un borrador de productos.
- [x] Extracción real de la factura con `pdftotext` / Tesseract (`InvoiceOcrService`); heurística, el usuario confirma el borrador.
- [x] Endpoint `POST /api/products` para confirmar el borrador y crear el producto (nombre, cantidad, proveedor, área, foto opcional).
- [x] Endpoint `PATCH /api/products/{id}` para editar y `PATCH /api/products/{id}/status` para activar/desactivar.

### REQ-04 — Alta/edición de productos por Pañol (FU-02, PAN-01)
- [x] Mismo CRUD de REQ-03 pero accesible también a PAN-01.
- [x] Generación automática de **código de barras único** al crear el producto (servicio interno, ej. Code128/EAN).
- [x] Validación: nombre sin caracteres especiales, cantidad positiva, proveedor existente.

### REQ-05 — Ubicación física de productos (FU-02)
- [x] Entidad `Ubicación` (salas, pañoles, talleres, bodegas) con auditoría `created_by`, `updated_by` y timestamps.
- [x] Entidad `Cajón` perteneciente a una `Ubicación` (`location_id`, código único por ubicación, descripción, auditoría `created_by`, `updated_by`).
- [x] Producto asociado a un `Cajón` (`cajon_id`), derivando su ubicación física a través de este compartimiento.
- [x] CRUD de ubicaciones (`/api/locations`) y cajones (`/api/cajones`) accesible para roles `AD-01`, `DIR-01` y `PAN-01`.
- [x] Borrado de cajones con protección de integridad (`422` si tienen productos) y borrado masivo `POST /api/cajones/bulk-delete` con modo `partial` (aporte de Alexis, portado al esquema en inglés).
- [x] Endpoint `GET /api/products/{id}/location` y `PATCH /api/products/{id}/location` para consultar y actualizar el cajón/ubicación física.
- [x] Filtros en `GET /api/products` por `cajon_id`, `location_id`, `sala` y `cajon`.
- [x] Seeder con ubicaciones y cajones precargados para pruebas.

#### Código de activo (plan en `docs/codigo-activo.md`)
- [x] Campo opcional `codigo_activo` en alta, edición, respuesta, búsqueda y Excel de productos (`ProductAssetCodeTest`).

#### Códigos de unidad (plan en `docs/codigos-unidad.md`)
- [x] Unidades de un producto con número compartido y sufijo; renumeración de las existentes (`UnitCodeSuffixTest`).
- [x] Código de activo por unidad con sufijo cuando se repite dentro del producto (`UnitCodeSuffixTest`).

#### Códigos de ubicación (plan en `docs/codigos-ubicacion.md`; Fase 1 backend hecha, tests en `LocationCodeTest`)
- [x] Código corto de sala `locations.code` (`[A-Z0-9]{2,10}`, único), sugerido desde el nombre y no editable una vez creado.
- [x] Código del cajón `{código sala}-{código cajón}` en `cajones.barcode` (reemplaza al `EST-…` aleatorio), recalculado al cambiar código o sala; límite de 12 caracteres y sin choques en la misma sala.
- [x] Migración: códigos de las salas existentes según la tabla aprobada del plan y recálculo de todos los cajones.
- [x] `GET /api/cajones/by-code/{code}` para el escaneo y `GET /api/cajones/{id}/label` (etiqueta 50x30 mm).

### REQ-22 — Mapa de salas: zonas y estantes (FU-02, plan en `docs/mapa-salas.md`, rama `mapa-salas`; fase 1 backend hecha, tests en `RoomMapServiceTest`, `RoomMapTest`, `EstanteCrudTest`, `ZonaCrudTest` y `LocationAndCajonCrudTest`)
- [x] Migraciones: `locations.map_width_cm`/`map_height_cm`, tablas `zonas` y `estantes`, `cajones.estante_id`.
- [x] Modelos `Zona` y `Estante` (relaciones con `Location` y `Cajon`), auditoría `created_by`/`updated_by`.
- [x] `RoomMapService`: límites, superposición (rotación 90, bordes que se tocan no cuentan), primer hueco libre y validación al achicar la sala.
- [x] `GET /api/locations/{id}/map` sin N+1, con conteos de insumos y unidades sin contar dos veces (`RoomMapTest`).
- [x] `PATCH /api/locations/{id}` con medidas y `422` al achicar (`LocationAndCajonCrudTest`).
- [x] CRUD `/api/estantes` y `GET /api/estantes/{id}/contents` (`EstanteCrudTest`).
- [x] CRUD `/api/zonas` (`ZonaCrudTest`).
- [x] `estante_id` en `POST`/`PATCH /api/cajones`, `CajonResource` y filtros `estante_id`/`sin_estante` (`LocationAndCajonCrudTest`).
- [x] `ResourceContractTest`, `ENDPOINTS.md` y `TASKS/front-end.md` actualizados.

#### REQ-22 fase 6 · Datos de prueba del mapa (plan en `docs/mapa-salas.md`)
- [x] `MapaSalasDemoSeeder` repetible: medidas, zonas A/B/C, siete estantes y cajones asignados en cada ubicación; respeta lo existente (`MapaSalasDemoSeederTest`).
- [x] Llamado desde `DatabaseSeeder` fuera de producción (`DatabaseSeederTest`) y corrido en la base de desarrollo.

#### Cajones llenos (plan en `docs/cajones-llenos.md`)
- [x] Migración `cajones.lleno` (boolean, `false` por defecto) y `lleno` en `Cajon::$fillable`/casts.
- [x] `POST`/`PATCH /api/cajones` aceptan `lleno` (`DIR-01`, `PAN-01`; `422` si no es booleano) (`LocationAndCajonCrudTest`).
- [x] `lleno` en `CajonResource`, en `estante.cajones[]` de `/map` y `/api/estantes`, y en `/api/estantes/{id}/contents` (`RoomMapTest`, `EstanteCrudTest`, `ResourceContractTest`).

### REQ-06 — Alertas de stock crítico (FU-02)
- [x] Campo `stock_minimo` por producto.
- [x] La alerta se dispara al llegar a `stock_minimo + 5` y al llegar a `stock_minimo`; se resuelve al recuperar stock.
- [x] Destinatarios: usuarios activos `AD-01`, `DIR-01` y `PAN-01`.
- [x] Registro de la alerta en BD y `GET /api/alerts/critical-stock` para el panel.
- [x] Envío por correo y push móvil (Expo): ver `rework.md`, fase 5.
- [x] Ocultar una alerta solo para el usuario (`stock_alert_dismissals`, `POST /api/alerts/{id}/dismiss`) y `exclude_dismissed=1` en el listado y los totales (`StockAlertDismissTest`).

### Estado operativo del stock (FU-05)
- [x] Contadores `quantity_in_repair` y `quantity_written_off` por producto, y `estado` resumido (`disponible`, `en_reparacion`, `dado_de_baja`, `sin_stock`).
- [x] `PATCH /api/products/{id}/condition`: enviar a taller, reintegrar y dar de baja unidades.

### Unidades de equipo, categorías y códigos (plan `Equipos.md`, fases 2-6)
- [x] `products.type` acepta `maqueta` (`Product::hasUnits()` = `equipo` o `maqueta`); `category_id` obligatorio en el alta, `career_id`, `maintenance_priority` (`A`/`B`/`C`), `requires_calibration`, `maintenance_frequency_months` y `reference_price` (`CodeSequenceTest`).
- [x] Códigos de barra `PREFIJO-CARRERA-000001` (`INS`/`EQP`/`MAQ` × `ISD`/`II`/`IC`/`AP`) con `code_sequences` y `fn_generar_codigo_sgia`; insumo sin `barcode` recibe `INS-{carrera}-…` (`CodeSequenceTest`).
- [x] Unidades (`equipment_units`) con código, serie, cajón y estado; migración de datos desde los contadores (`EquipmentUnitSchemaTest`).
- [x] `GET/POST /api/products/{id}/units`, `GET /api/equipment-units`, `by-code/{code}`, `GET/PATCH/DELETE /api/equipment-units/{id}`, `PATCH …/status`, `GET …/barcode` (`EquipmentUnitTest`).
- [x] Contadores de un equipo derivados de sus unidades; `quantity` y `/condition` bloqueados (`422`) en equipos (`EquipmentUnitTest`).
- [x] Borrado protegido con `422`: producto con unidades, cajón con unidades, ubicación con cajones (`EquipmentUnitSchemaTest`, `CodeSequenceTest`).


### Exportar Excel (`docs/reportes-excel.md`)
- [x] `GET /api/products/export` (`DIR-01`, `PAN-01`): mismos filtros que `GET /api/products`; hojas «Productos» y «Unidades» (`ProductExportTest`).
- [x] `GET /api/alerts/export` (`DIR-01`, `PAN-01`): filtros `alert_type`, `is_resolved`; hoja «Alertas» (`StockAlertExportTest`).

### Exportar Excel: ubicaciones y año (`docs/reportes-excel.md`, ampliación)
- [x] `GET /api/locations/export` (`DIR-01`, `PAN-01`, `AD-01`): hojas «Dónde está cada cosa», «Cajones» y «Salas»; filtros `search`, `tipo`, `storeroom_id`, `location_id`; sin sala, incluye lo que no tiene ubicación (`LocationExportTest`).


### Centro de reportes y vista previa (`docs/centro-reportes.md`)
- [x] `GET /api/products` y `/products/export`: filtros `estado` (`disponible`, `en_reparacion`, `dado_de_baja`, `sin_stock`, regla de `Product::operationalStatus`) y `oracle_category_id` (`ProductExportTest`).
- [x] `GET /api/alerts/critical-stock` y `/alerts/export`: filtro `search` (nombre o código del producto) (`StockAlertExportTest`).

### Rankings del centro de reportes (`docs/reportes-rankings.md`)
- [x] `GET /api/reports/top-suppliers` (`DIR-01`): proveedores con más compras del período (sin canceladas), puesto con empates, `career_id`, `top`, hoja «Órdenes» (`RankingReportsTest`).
- [x] `GET /api/reports/top-teachers` (`DIR-01`, `PAN-01`): profesores con más préstamos del período (rechazados aparte), pañol de PAN-01, `career_id`, `storeroom_id`, `tipo`, `top`, hoja «Préstamos» (`RankingReportsTest`).

### Suscripción de reportes por correo (`docs/suscripcion-reportes.md`)
- [x] Tabla `report_subscriptions` y CRUD `GET/POST /api/me/report-subscriptions`, `PATCH/DELETE /{id}` (`DIR-01`, `PAN-01`, `AD-01`): solo rutas de reporte (lista cerrada), validación con `preview=1`, sin duplicados, máx. 20. (`ReportSubscriptionTest`, `ReportSubscriptionSendTest`, `ReportSubscriptionPeriodTest`).
- [x] Envío por subpetición interna a la misma ruta: `.xlsx` adjunto con resumen, enlace si pasa de 8 MB, datos personales solo con enlace, sin adjunto si no hay filas; auditoría `report.email`. (`ReportSubscriptionTest`, `ReportSubscriptionSendTest`, `ReportSubscriptionPeriodTest`).
- [x] `sgia:send-report-subscriptions` a las 07:00 (semanal lunes, mensual día 1, semestral 1-ene y 1-jul), una vez por período, pausa por `403`/`422`/usuario inactivo, reintentos. (`ReportSubscriptionTest`, `ReportSubscriptionSendTest`, `ReportSubscriptionPeriodTest`).
- [x] `POST /api/me/report-subscriptions/{id}/send` («Enviar ahora», `202`, `throttle:sensitive`). (`ReportSubscriptionTest`, `ReportSubscriptionSendTest`, `ReportSubscriptionPeriodTest`).

## Carga masiva de inventario (`docs/carga-masiva-inventario.md` del backend)

- [ ] Vista previa y carga con cruce de columnas y decisión por coincidencia.
- [ ] Asistente en Inventario (PAN-01 y DIR-01).
