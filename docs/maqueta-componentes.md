# Marca, modelo y equipos montados en maquetas

Implementado en backend (2026-12-06). Contrato en `ENDPOINTS.md` (productos y unidades).

## Marca y modelo

`products.brand` y `products.model`: texto opcional (máx. 100) en insumos y equipos. Las maquetas las construye
INACAP: no llevan marca ni modelo (`422` si se envían con `type: maqueta`). Se envían en
`POST/PATCH /api/products` (se borran con `null`), salen en `ProductResource`, en `?search=` y en las fichas:
la ficha de registro de mantenimiento de INACAP (`MARCA` / `MODELO`) y la hoja de vida de la unidad.

## Equipos dentro de una maqueta

Una maqueta se construye con equipos reales del inventario. Esos equipos se **montan** en una unidad de maqueta:

- `equipment_units.parent_unit_id` apunta a la unidad de maqueta; el equipo pasa al estado `en_maqueta`.
- Solo se montan unidades de `equipo` `disponible` sin maqueta (`POST /api/equipment-units/{id}/components`).
- Montado: queda en el cajón de la maqueta (y la sigue si la maqueta cambia de cajón), no suma al stock
  disponible de su producto (`syncProductCounters` solo cuenta `disponible`), no se presta por separado y no
  cambia de estado ni de cajón por su cuenta (`422`). Si la maqueta sale en préstamo, los equipos van con ella.
- Quitar (`DELETE /api/equipment-units/{id}/components/{componentId}`): vuelve a `disponible` en el cajón de la
  maqueta. No borra nada.
- Una maqueta con equipos montados no se da de baja ni se borra; un equipo montado tampoco se borra.
- La hoja de vida de la maqueta lista sus equipos (código, nombre, marca, modelo, serie); la del equipo dice en
  qué maqueta está.

## Insumos dentro de una maqueta

- `scale_model_supplies` (`equipment_unit_id`, `product_id`, `quantity`, `removed_at`): insumos usados en una unidad de
  maqueta. `POST /api/equipment-units/{id}/supplies` (`product_id`, `quantity`) descuenta la cantidad del stock del
  insumo (activo y con stock suficiente; si ya estaba en la maqueta, suma a esa fila) y evalúa las alertas de stock.
- Quitar (`POST /api/equipment-units/{id}/supplies/{supplyId}/remove`, `outcome`): `devuelto` vuelve la cantidad al
  stock; `gastado` la da por consumida (el stock no cambia). La fila queda con `removed_at` y `removal_outcome`
  (historial) y la hoja de vida de la maqueta lista todos los insumos con su estado (en la maqueta, devuelto o gastado).
- Una maqueta con insumos no se da de baja; una unidad que tuvo insumos no se borra.

## Alta de maquetas con sus piezas

`POST /api/products` con `type: maqueta` acepta, por cada unidad a crear (`units[i]`, misma posición que la unidad):
`component_unit_ids` (unidades de equipo disponibles) y `supplies` (`[{product_id, quantity}]`). Todo va en una
transacción: si una pieza no está disponible o falta stock, no se crea nada y el error sale en
`units.{i}.component_unit_ids` o `units.{i}.supplies`. Así tres maquetas del mismo producto llevan cada una sus PCs.

shortcut: un equipo montado no puede ir a mantención sin quitarlo antes de la maqueta; si se vuelve común,
permitir `en_maqueta` → `en_reparacion` conservando `parent_unit_id`.

## Código de activo

Solo equipos y maquetas, en cada unidad. En el alta de un equipo, `codigo_activo` va a todas sus unidades (`-01`,
`-02`); en el alta de maquetas, `units[i].codigo_activo` da uno a cada maqueta. Los insumos no llevan (`422`, también en
la carga masiva); `products.codigo_activo` queda solo con los códigos antiguos de insumos (se pueden borrar).
