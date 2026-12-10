# Datos de demostración (`DemoSeeder`)

Estado: implementado (06-12-2026). Es el **único** seeder de demostración: reemplaza a `DemoCasesSeeder`, `SedeTemucoSeeder`,
`DefensaDemoSeeder`, `DemoSupplierSeeder`, `MapaSalasDemoSeeder`, `InvoiceDemoSeeder` y `DemoMetricsSeeder` (eliminados).
Corre con `php artisan migrate:fresh --seed` en `APP_ENV=local` (destruye la BD local); en producción y en tests no corre
(fuera de local, `DatabaseSeeder` solo carga catálogos y las cuentas de prueba). Con la BD ya sembrada,
`php artisan db:seed --class=DemoSeeder` solo vuelve a dejar el caso de la defensa (stock bajo de los 4 insumos).

## La sede
- **129 ubicaciones reales** de la Sede Temuco (códigos de la app institucional): 62 salas de clases (sin pañol) y 67
  laboratorios, talleres y pañoles, cada uno con su plano (zonas A/B/C, siete estantes y cajones asignados).
- **Un pañol por área** con pañolero y director: Informática (`panol@`, `panol2@`, `director@`, `director2@`),
  Automatización (`panol.automatizacion@`, `director.automatizacion@`) y Diseño (`panol.diseno@`, `director.diseno@`).
  Cada carrera (16, de las 3 áreas) sugiere el pañol de su área.
- 23 docentes de las 3 áreas (el docente de presentación y `docente1..22@`, uno inactivo), 30 estudiantes (3 inactivos) y 10 proveedores
  con área (≥3 activos por área). Todas las cuentas con la contraseña `Admin1234!`.
- El correo, nombre y RUN del director de prueba salen de `SEED_DIRECTOR_EMAIL`, `SEED_DIRECTOR_NAME` y `SEED_DIRECTOR_RUN` (por defecto `davidrubilar0106@gmail.com`, «Victor Rubilar» y sin RUN); los del docente de presentación, de `SEED_TEACHER_EMAIL` y `SEED_TEACHER_NAME` (por defecto `alerrsi2005@gmail.com`, «Alexis Salazar»); en el sitio de la
  defensa es un Gmail propio para que sus correos le lleguen directo. El proveedor Systelec usa `systelec070@gmail.com`.

## Inventario
- Equipos con **marca, modelo, serie correlativa, código de activo por unidad** (`AF-año-correlativo`, desde $100.000;
  el NAS comparte uno y queda `-01`, `-02`) y última y próxima mantención según su frecuencia. Lo comprado en 2026
  entra por factura como unidades nuevas, aún sin código de activo.
- **Maquetas armadas por INACAP** (sin proveedor, marca ni modelo), cada unidad con sus propios equipos montados
  (`en_maqueta`) e insumos usados: red LAN (router, switch y access point + cable y conectores), FTTH, SOC, Profinet,
  comandos eléctricos, planta de nivel, banco de motores, subestación, panel domiciliario, domótica IoT y vitrina de
  moda. Una maqueta de red tiene en su historial un insumo gastado y otro devuelto al stock.
- Insumos por pañol con marca y modelo cuando corresponde: stock holgado, justo, bajo el mínimo y agotado; uno
  inactivo y uno sin carrera. **Los insumos no llevan código de activo.**
- Prioridad A, B y C; con y sin calibración; un equipo retirado (inactivo, unidades dadas de baja); fotos, código
  maestro y categoría de Oracle en lo comprado con más frecuencia.
- Dos switches cargados sin cajón en el cajón `SIN-CAJON` del laboratorio de redes (ALNET), sin estante, por
  reubicar (como los deja la carga masiva).

## Presupuesto
| Área | 2025 (cerrado) | 2026 |
|---|---|---|
| Informática, Ciberseguridad y Telecomunicaciones | $44.000.000, quedan $1.250.000 | $48.000.000 |
| Automatización, Electrónica y Robótica | $39.000.000, quedan $820.000 | $42.000.000 |
| Diseño e Industria Digital | $24.000.000, quedan $2.150.000 | $26.000.000 |

El 2026 se consume con 18 compras facturadas de enero a noviembre (PCs, servidores, notebooks, switches, firewalls,
OTDR, PLC, osciloscopios, brazos robóticos, iMac, tabletas, visores VR, insumos), más las facturas de prueba, las OC
en camino (reservadas) y las solicitudes de compra.

## Casos fijos por campo
**Préstamos y devoluciones** (pañol de Informática, por `LoanService`)
1. Alumno con préstamo abierto y un informe que el pañol ingresó a su nombre (la devolución lo avisa).
2. Alumno con préstamo abierto sin informe («Registrar informe»).
3. El docente de presentación (`SEED_TEACHER_EMAIL`) con 3 equipos abiertos (uno es una maqueta FTTH con sus piezas) y un informe con los 4 problemas,
   sugerencia, foto y adjunto.
4. Devolución parcial (vuelve 1 de 2 cámaras IP).
5. Devuelto completo: unidad buena, unidad regular e insumo.
6. Devuelta dañada y enviada a mantención, ligada al informe del docente.
7. Extraviados: unidad (queda dada de baja) e insumo.
8. Insumo devuelto dañado.
Más 240 préstamos de los últimos 6 meses en los tres pañoles: los 4 estados, presenciales y remotos, 3 atrasados.

**Novedades y mantenciones** (por `MaintenanceRecordService`)
- Informes de las tres áreas en los 7 estados; del formulario (con firma) y anteriores (sin `problems`).
- Mantención en curso propia, externa (calibración) y ligada a un informe; finalizada operativa con todo el checklist
  (REV-C, RECF, costo, repuestos, OC) y sin REV-C; en baja; anulada; fichas en papel propia y externa.
- Documentos de los 5 tipos, con vigencia vencida, vigente y sin vigencia.

**Compras**
- Solicitudes de compra en cada etapa (una facturada); historial del flujo antiguo de cotizaciones.
- Facturas en borrador (OC en camino), confirmada con OC, directa sin OC, anulada con su razón e histórica.
- Factura 1 (`pruebas-facturas/prueba1.jpeg`, Electroplus, pilas) sin procesar: su OC queda pendiente.
- **Defensa** (`SGIA/defensa/GUION.md`): 4 insumos del Pañol Informática bajo el mínimo (sensor ultrasónico, relé,
  jumpers y pinza pelacables).

**Monitoreo y Analítica**: accesos de la última semana (fallidos, cuenta inactiva y una ráfaga bloqueada) y paneles
armados para los directores.

`tests/Feature/DemoSeederTest.php` comprueba la sede, el presupuesto y que cada valor tenga su caso;
`tests/Feature/DemoSeederMapTest.php`, el plano de cada sala.
