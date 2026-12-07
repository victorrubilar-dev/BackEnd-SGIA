# Código de activo en productos (`codigo_activo`)

Estado: **reemplazado** (2026-12-06). El código de activo es solo de equipos y maquetas y va en cada unidad (`codigos-unidad.md`, `maqueta-componentes.md`); los insumos ya no llevan. La columna queda con los códigos antiguos de insumos, que se pueden borrar.

## Problema
El producto no tiene dónde registrar su código de activo.

## Decisiones
- Columna `products.codigo_activo`, nombre pedido por el usuario (excepción a «código en inglés»).
- Opcional: `nullable` en la base y en la API.
- Texto de máx. 30; letras, números, `.`, `-`, `_`; sin espacios en los extremos y en mayúsculas; vacío pasa a `null` (igual que `master_code`).
- **No es único**: no se pidió. Si debe serlo, se agrega un índice único en otra migración.
- Es del producto, no de cada unidad (`equipment_units`).

## Contrato
- `POST /api/products` y `PATCH /api/products/{id}` aceptan `codigo_activo`. `null` o `""` lo borran; omitirlo no lo toca.
- `ProductResource` suma `codigo_activo` (string | null).
- `GET /api/products?search=` también busca por este campo.
- El Excel de productos suma la columna «Código de activo».

## Fases
- [x] Backend: migración, modelo, requests, resource, búsqueda, Excel y tests (`ProductAssetCodeTest`).
- [x] Web: tipos, api-client, formulario, alta rápida desde factura y ficha.

## Fuera de alcance
Código de activo por unidad, app móvil, PDFs y etiquetas.
