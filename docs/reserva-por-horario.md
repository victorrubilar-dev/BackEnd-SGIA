# Reserva de unidades por horario (margen de 30 minutos)

Estado: implementado en backend y web (dic 2026).

## Regla

Un equipo o maqueta asignado a una clase queda **protegido 30 minutos antes y después** de su horario, para que el pañol alcance a recibirlo y prepararlo para la siguiente. Ejemplo:

| Clase | Horario | Unidades |
|---|---|---|
| 1 | 17:00 – 18:00 | TP-01, TP-02 |
| 2 | 18:10 – 19:10 | TP-03, TP-04 (TP-01 y TP-02 están protegidas hasta las 18:30) |
| 3 | 18:30 – 19:30 | puede llevar TP-02 |

En la práctica una unidad salta un bloque pedagógico entre dos clases. La constante es `LoanReservations::MARGIN_MINUTES`.

## Modelo

- **Aprobar reserva, no presta.** `POST /api/loans/{id}/approve` vincula las unidades al préstamo (`loan_item_units`) sin cambiar su estado. Pasan a `prestado` al **entregar**. Los insumos siguen igual: se descuentan al aprobar.
- **Ocupada** = vinculada (sin `returned_at`) a un préstamo `en_proceso` o `procesado` sin devolver cuyo horario, ampliado 30 minutos a cada lado, se cruza con el pedido. Horario: `loan_date` + `start_time`/`end_time` en hora de Chile; sin horario (presenciales, solicitudes antiguas), los días completos de `loan_date` a `due_date`.
- **Reservable** (solicitud, revisión y aprobación): unidad del pañol en estado `disponible` o `prestado` (en uso ahora, libre a esa hora) y no ocupada. Las `disponible` van primero.
- **Entregable** (entrega y presencial): unidad `disponible` del pañol y no ocupada.
- Se quitó la liberación automática al terminar el horario (`sgia:release-expired-loans`): una unidad sigue `prestado` hasta que el pañol registra la devolución, y el préstamo aparece atrasado si se pasa de `due_date`.
- La migración `2026_12_06_000002_release_units_of_approved_loans` devuelve a `disponible` las unidades de los préstamos ya aprobados.

## Contrato

- `POST /api/loans/requests`: valida la cantidad contra las unidades reservables en el horario pedido (antes, solo las `disponible` de ahora). Mismo `422`.
- `GET /api/loans/{id}/review`:
  - Pendiente: `available_units` y `suggested_units` salen de las reservables en el horario del préstamo.
  - `en_proceso` (antes de entregar): `suggested_units` son las asignadas que están en el pañol, completadas con otras entregables. **Nuevo `items[].missing_units`**: asignadas que aún no están en el pañol (no devueltas o en otro estado), con la misma forma de unidad; la propuesta ya las reemplazó. `shortage` de equipos y maquetas = `max(0, quantity - available_quantity)` también al entregar (antes, siempre `0`); los insumos siguen en `0`.
- `POST /api/loans/{id}/approve`: `422` en `items.{i}.unit_ids` si una unidad elegida está ocupada en ese horario.
- `POST /api/loans/{id}/deliver`: toda unidad entregada (elegida o la ya asignada) debe ser entregable; si no, `422` en `items` o `items.{i}.unit_ids` con los códigos. Las asignadas que no se entregan se sueltan sin cambiar su estado.
- `POST /api/loans/checkout` (presencial): no puede llevarse una unidad reservada para una clase que empieza dentro de los próximos 30 minutos (o en curso); antes de eso sí.

## Frontend

El diálogo de entrega muestra, por ítem, las unidades de `missing_units` («aún no vuelve al pañol») y la propuesta ya trae la unidad de reemplazo; el pañolero confirma con «Entregar préstamo». Si no hay reemplazo, `shortage > 0` deshabilita la entrega.
