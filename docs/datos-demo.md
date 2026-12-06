# Datos de demostración (`DemoCasesSeeder`)

Estado: implementado (05-12-2026). Reemplaza a `RealisticDemoSeeder`. Corre con `php artisan migrate:fresh --seed` en `APP_ENV=local` (destruye la BD local); en producción y en tests no corre.

## Qué se conserva
Los 18 usuarios (`admin@`, `director@`, `director2@`, `panol@`, `panol2@`, `docente@` y `docente1..12@sgia.cl`, uno inactivo), las 9 salas con sus cajones y planos, las 16 carreras de las 3 áreas, las áreas de proveedor y los 10 proveedores, los presupuestos 2026 por área, 30 estudiantes (3 inactivos), las solicitudes de compra en cada etapa, la factura 1 sin procesar y el historial al azar (préstamos, mantenciones, informes, accesos). Al final llama a `DefensaDemoSeeder` (flujo de `SGIA/defensa/GUION.md`).

## Casos fijos por campo
**Inventario** (`catalog`, `inventoryCases`)
- Tipo equipo, maqueta e insumo; prioridad A, B y C; frecuencia de mantención 3, 6, 12 meses o sin frecuencia; con y sin calibración.
- Activo e inactivo (insumo descontinuado sin precio; equipo retirado con sus 2 unidades dadas de baja); un insumo sin carrera (`SGIA-…`).
- Stock holgado, justo en el mínimo, bajo el mínimo y agotado; descripción distinta del nombre; código de activo en insumos.
- Unidades con y sin serie, en los 4 estados; código de activo por unidad y uno repetido (queda `-01`, `-02`); fotos de producto; categoría Oracle.
- El equipo y sus unidades comparten número (`EQP-AP-000007` → `EQP-AP-000007-01`).

**Préstamos y devoluciones** (`loanCases`, por `LoanService`)
1. Alumno con préstamo abierto y un informe que el pañol ingresó a su nombre (la devolución lo avisa).
2. Alumno con préstamo abierto sin informe («Registrar informe»).
3. `docente@sgia.cl` con 3 equipos abiertos («Equipo que pediste») y un informe con los 4 problemas, sugerencia, foto y adjunto.
4. Devolución parcial (vuelve 1 de 2 cámaras).
5. Devuelto completo: unidad buena, unidad regular e insumo.
6. Devuelta dañada y enviada a mantención, ligada al informe del docente.
7. Extraviados: unidad (queda dada de baja) e insumo.
8. Insumo devuelto dañado.
Más los 4 estados (pendiente, en proceso, procesado, rechazado) y 3 atrasados del historial.

**Novedades y mantenciones** (`maintenanceCases`, por `MaintenanceRecordService`)
- Informes en los 7 estados; del formulario (con firma) y anteriores (sin `problems`, `reparado` / `dado_de_baja`).
- Mantención en curso propia, externa (calibración) y ligada a un informe; finalizada operativa con todo el checklist (REV-C, RECF, costo, repuestos, OC) y sin REV-C; en baja; anulada; fichas en papel propia y externa.
- Documentos de los 5 tipos, con vigencia vencida, vigente y sin vigencia.

**Compras** (`invoiceCases`)
- Facturas en borrador (OC en camino, sin confirmar), confirmada con OC, directa sin OC, anulada con su razón e histórica (sin descuento ni stock).
- Presupuesto 2025 cerrado del área de Informática.

`tests/Feature/DemoCasesSeederTest.php` comprueba que cada valor tenga su caso.
