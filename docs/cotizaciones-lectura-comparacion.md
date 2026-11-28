# Cotizaciones recibidas: subida con lectura automática y comparación

Estado: plan, sin implementar.

## Problema
Las cotizaciones llegan al correo. Hoy se suben de a una y se digitan el proveedor, cada precio y el total; la comparación muestra solo totales.

## Ya existe
Subida manual por solicitud (`POST /api/purchase-requests/{id}/quotations`), mínimo 3, una por proveedor, comparación de totales, elección de una y orden de compra.

## Decisiones (usuario, 28-11-2026)
- Se descargan del correo y se suben al sistema, que propone los datos. El sistema no accede al correo.
- Se elige un solo proveedor por solicitud, con un botón, a partir de los datos comparados en SGIA.

## Decisiones (propuesta, por confirmar)
- Se pueden arrastrar varios archivos; cada uno queda como propuesta editable y nada se guarda sin confirmar.
- Lectura automática solo de PDF e imágenes. Word y Excel se aceptan, pero se digitan a mano.
- El proveedor se propone entre los contactados (nombre, RUT o correo). Los ítems se cruzan por similitud de nombre; lo dudoso queda vacío, no se adivina.
- Se avisa si la suma de ítems no coincide con el total leído (por ejemplo, IVA).
- Comparación: tabla con ítems en filas y proveedores en columnas, precio menor marcado (sin verde ni amarillo), total, fecha, archivo y botón «Elegir» por columna, habilitado con 3 cotizaciones.
- Se mantiene la regla de un precio por cada ítem de la solicitud.

## Contrato (propuesta)
- Nuevo `POST /api/purchase-requests/{id}/quotations/scan` (DIR-01, multipart `file`, 10 MB, límite sensible): devuelve `supplier_id`, `total`, `received_at`, `items[]` (`purchase_request_item_id`, `unit_price`, `detected_name`) y `warnings[]`. No persiste.
- Guardar y elegir usan los endpoints actuales. Sin migración.

## Frontend (web)
Diálogo de subida múltiple con revisión por archivo y matriz de comparación en el detalle de la solicitud.

## Fases
- [ ] 1. Matriz de comparación con los datos que ya existen.
- [ ] 2. Lectura en el backend, con pruebas sobre cotizaciones de ejemplo.
- [ ] 3. Subida múltiple y revisión en la web.
- [ ] 4. Prueba con cotizaciones reales y manual de usuario.

## Riesgos
- Cada proveedor usa su formato: la lectura de tablas puede fallar a menudo. La fase 1 sirve aunque la lectura no funcione bien.
- No está medida la precisión. Se necesitan al menos 3 cotizaciones reales de ejemplo.

## Fuera de alcance
Leer la casilla de correo, adjudicar por ítem, varias órdenes por solicitud.
