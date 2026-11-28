# Facturas de compras anteriores y carrera detectada

Estado: implementado en backend y web; falta probarlo con facturas reales. Propuestas confirmadas por el usuario el 28-11-2026.

## Problema
1. Toda factura sin orden de compra descuenta presupuesto del año actual: una factura antigua altera los montos de hoy.
2. Cuando el lector detecta la carrera, la revisión no muestra el selector de presupuesto: no se ve qué detectó ni se puede corregir.

## Decisiones
Usuario (28-11-2026):
- Una factura de compra anterior se guarda como documento de auditoría y no sigue el proceso de compra.
- Sus productos pueden agregarse al inventario, según estén o no ya registrados.
- La carrera detectada debe verse en el menú de la revisión.

(Propuesta):
- En la revisión, casilla «Compra anterior: no descontar presupuesto», con motivo obligatorio.
- Con ella, cada ítem tiene «Sumar al inventario», desmarcada por defecto para no contar dos veces.
- No pide presupuesto ni orden de compra y no la bloquean las órdenes pendientes. Se guarda la carrera.
- Solo DIR-01. Queda en auditoría con usuario y motivo.
- Los ítems siguen exigiendo un producto del catálogo (se puede crear desde la revisión).
- Sin presupuesto ni compra, el selector se muestra siempre, con la carrera detectada ya elegida y rotulada «Detectada por el lector». Si no hay presupuesto de este año para ella, se indica.

## Contrato (propuesta)
- `POST /api/invoice-intakes/{id}/confirm` suma `historical` (bool), `historical_reason` (texto, obligatorio si `historical`), `career_id` (opcional) e `items.*.add_to_stock` (bool).
- Con `historical`: `422` si llega `annual_budget_id`, `purchase_id` o `purchase_request_code`.
- `InvoiceIntakeResource` suma `is_historical`, `historical_reason`, `career_id` e `items.*.add_to_stock`. `detected_career_id` ya existe.
- Se mantiene el control de número de factura duplicado.
- Anular revierte solo el stock que esa factura sumó.

## Migración
`invoice_intakes`: `is_historical` (false), `historical_reason`, `career_id`. `invoice_intake_items`: `add_to_stock` (true).

## Frontend (web)
Revisión de factura: selector con carrera detectada, casilla de compra anterior, motivo y «Sumar al inventario» por ítem. Listado: etiqueta «Compra anterior». La app móvil no cambia.

## Implementación
Los ítems no suman al inventario salvo que se marquen. `total_deducted` queda en 0. Auditoría: `invoice_intake.historical`. El Excel de facturas suma el motivo.

## Fases
- [x] 1. Carrera detectada visible en la revisión (web).
- [x] 2. Compra anterior en el backend: migración, servicio, anulación, Excel y pruebas.
- [x] 3. Compra anterior en la web.
- [x] 4. Manual de usuario y documentos.

## Riesgos
La casilla permite ingresar productos sin presupuesto ni las 3 cotizaciones. Se mitiga con motivo obligatorio, auditoría y etiqueta visible; no lo impide.

## Fuera de alcance
Presupuestos de años anteriores, carga masiva e ítems sin producto.
