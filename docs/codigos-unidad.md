# Códigos de unidad con sufijo y código de activo por unidad

Estado: implementado en backend y web.

## Problema
Cada unidad recibe un número propio del secuenciador, así que las unidades de un mismo producto no se reconocen por su código.

## Decisiones (usuario, 28-11-2026)
- Las unidades de un producto comparten número y llevan sufijo por orden de asignación: `EQP-AP-012456-01`, `-02`.
- **Se renumeran las unidades existentes.** Hay que reimprimir sus etiquetas; los documentos ya emitidos conservan el código antiguo.
- El código de activo también lleva sufijo y pasa a **cada unidad** en equipos y maquetas. En insumos sigue en el producto, sin sufijo.

## Código de unidad
- `products.unit_code_base` (número compartido) y `products.unit_code_last` (último sufijo entregado).
- La base es el `barcode` del producto si es código de sistema (`(EQP|MAQ)-CARRERA-000000`, `Product::UNIT_BASE_REGEX`); si no, se pide al secuenciador. Se fija al crear la primera unidad y no cambia, tampoco si cambia su carrera o tipo.
- Alta de equipo o maqueta por la API con carrera con código: el `barcode` es `EQP-CARRERA-000000` / `MAQ-…`, el mismo número de sus unidades (sin carrera con código, `SGIA-` aleatorio como antes).
- Sufijo de 2 dígitos como mínimo (`-100` si hace falta). El de una unidad eliminada no se reutiliza.
- El código manual (`code`) se respeta y no consume sufijo; uno ya ocupado se salta.
- Los códigos de insumos no cambian.

## Migración de lo existente
Por producto, las unidades con código `(EQP|MAQ|PRO)-CARRERA-000000` se ordenan por creación; la base es el código de la primera y quedan `-01`, `-02`… Otros formatos (manuales o heredados `{barcode}-001`) no se tocan. El `down()` no restaura los códigos antiguos: respaldar antes en producción.

## Número del producto y de sus unidades (05-12-2026)
Antes la base se pedía siempre al secuenciador, así que un equipo `EQP-ISD-000013` quedaba con unidades `EQP-ISD-000014-01`. Decisión del usuario: **renumerar lo existente**. La migración `2026_12_05_000001_align_unit_codes_with_product_code` deja las unidades con el número del producto si su `barcode` es de sistema (conservan el sufijo); si el producto tiene un `SGIA-` aleatorio, el producto toma el número de sus unidades. Un choque con otro código deja ese producto igual. Las etiquetas impresas de las unidades renumeradas hay que reimprimirlas; `down()` no restaura.

## Código de activo por unidad
- `equipment_units.codigo_activo` (valor que se muestra), `codigo_activo_base` (lo escrito) y `codigo_activo_seq` (orden de asignación).
- Mismo formato que en el producto (máx. 30 antes del sufijo, mayúsculas).
- Una sola unidad del producto con ese código: se muestra sin sufijo. Al asignarlo a una segunda, la primera pasa a `-01` y la nueva es `-02`. Los sufijos ya dados no se corren.
- Guardar el mismo valor (con o sin sufijo) no cambia nada; `null` o `""` lo borra.
- Productos distintos pueden repetirlo sin sufijo.

## Contrato
- `POST /api/products/{id}/units` acepta `codigo_activo`, también con `count` (quedan `-01`…`-n`).
- `PATCH /api/equipment-units/{id}` acepta `codigo_activo`.
- `EquipmentUnitResource` suma `codigo_activo`.
- `POST/PATCH /api/products`: `codigo_activo` con valor responde `422` si el producto es equipo o maqueta.
- Un insumo que pasa a equipo o maqueta traslada su código de activo a las unidades.
- Búsqueda de unidades y de productos incluye el código de activo de las unidades. Excel: columna «Código de activo» en las hojas de unidades.

## Fases
- [x] Backend: migración con renumeración, servicio, API, búsqueda, Excel y tests (`UnitCodeSuffixTest`).
- [x] Web: código de activo al agregar unidades, editarlo y verlo en la tabla de unidades; oculto en el producto para equipos y maquetas.

## Fuera de alcance
Código de activo por unidad al dar de alta el producto, app móvil, PDFs y etiquetas del código de activo.
