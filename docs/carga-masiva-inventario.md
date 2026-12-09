# Carga masiva de inventario desde Excel con cruce de columnas

Estado: implementado; falta probar con planillas reales del pañol.

## Problema
Las planillas del pañol tienen columnas distintas entre sí y hoy los productos se crean de a uno.

## Decisiones (usuario, 28-11-2026)
- El usuario cruza las columnas del archivo con los campos del sistema.
- Ante una coincidencia con un producto existente se decide al revisar.
- Los archivos son planillas propias del pañol; los cargan pañolero y director.

## Decisiones confirmadas (usuario, 28-11-2026)
- El nombre de producto admite además paréntesis, comillas y otros signos comunes de planillas (`( ) " ' + # % & : ; _ ° º ª × * = [ ]`). Se siguen rechazando `<` y `>`.
- Aún no hay planillas de ejemplo: se desarrolla con archivos ficticios.
- Roles PAN-01 y DIR-01. Formatos `.xlsx` y `.csv` (no `.xls`). Máximo 1.000 filas, una hoja a elegir.
- Pasos: archivo, cruce de columnas, vista previa, confirmación, resultado.
- El navegador lee el archivo y envía las filas ya cruzadas; el backend valida todo. Así no depende de la extensión zip de PHP. La librería se elige en la fase 1.
- Campos: nombre*, tipo*, cantidad*, categoría*, carrera (obligatoria cuando se genera código), código de barras, descripción, stock mínimo, proveedor, sala, cajón, código maestro, código de activo, precio de referencia; desde el 09-12-2026 también marca, modelo, número de serie, área académica y descripción de categoría.
- Un valor fijo para toda la carga puede reemplazar a una columna ausente (por ejemplo categoría o carrera).
- Categorías, carreras, proveedores y salas deben existir; los valores desconocidos se asignan a uno existente en la vista previa. No se crean solos.
- Coincidencia por código de barras o código maestro; si no, por nombre normalizado (marcada como «posible»).
- Por coincidencia: omitir (por defecto), sumar stock o actualizar datos. «Actualizar» no toca la cantidad.
- Equipos y maquetas: la cantidad crea unidades con sus códigos; «sumar stock» agrega unidades.
- Las filas con error no se cargan y se pueden descargar con el motivo. Las válidas se cargan en una sola transacción.
- Se pueden guardar cruces de columnas con nombre para reutilizarlos (en el navegador).

## Contrato (propuesta)
- `POST /api/products/import/preview`: filas cruzadas; devuelve estado por fila (`nueva`, `coincide`, `posible`, `error`), errores y valores sin asignar. No persiste.
- `POST /api/products/import`: filas con la acción elegida; revalida; devuelve creados, sumados, actualizados, omitidos y errores.
- Reutiliza las reglas y servicios del alta de productos. Queda en auditoría. Sin migración en esta versión.

## Frontend (web)
Botón «Importar Excel» en Inventario y asistente de cuatro pasos.

## Detalles de implementación
`ProductImportService`; el alta se movió a `ProductService::register` (lo usan formulario y carga). El cajón debe existir en la sala. Hasta 200 unidades por fila. Auditoría: la de cada producto (observers).

La web lee `.xlsx` con `read-excel-file` y `.csv` con un lector propio (máx. 5 MB). Los cruces guardados quedan en el navegador.

## Revisión con dataset de prueba (usuario, 09-12-2026)
- Las salas no cruzaban: en la BD se llaman `A403 - Sala de Clases` y solo se comparaba el nombre completo. Ahora cruzan por código (`A403`, `a-403`), nombre completo o la descripción si no se repite (`Leica`; `Gastronomía` no, porque hay dos).
- Cajón opcional: se busca por código en la sala o por código completo (`A101-A1-1`, que además fija la sala). Si falta o no existe, es un aviso: el insumo queda en la sala sin cajón y las unidades de equipos y maquetas en el cajón `SIN-CAJON` de la sala (`EquipmentUnitService::looseCajon`, sin estante). En la revisión se puede elegir el cajón por estante. Sin sala, error.
- Campos nuevos para igualar el alta: marca, modelo (no en maquetas), número de serie (solo equipo o maqueta con cantidad 1), área académica y descripción de categoría (Oracle, debe existir).
- La sala desconocida se asigna con el buscador de salas (son más de 100).
- Dataset de prueba: `pruebas-carga-masiva/dataset-salas.xlsx` (fuera de los repos).

## Fases
- [x] 1. Backend: vista previa y validación, con pruebas.
- [x] 2. Backend: carga transaccional, coincidencias, unidades y auditoría.
- [x] 3. Web: lectura, cruce, revisión y resultado.
- [ ] 4. Prueba con planillas reales y manual de usuario.

## Riesgos
- Sin planillas reales, el cruce de columnas queda por validar.
- Una carga errónea no tiene «deshacer». Respaldar antes de la primera carga real.

## Fuera de alcance
Maestro institucional (Oracle), fotos, actualizar cantidades por reemplazo y app móvil.
