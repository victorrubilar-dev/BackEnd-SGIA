# Pañol por carrera y salas comunes

Plan y contrato (3 dic 2026). **Hecho en backend:** carreras con `area` y `storeroom_id`, códigos de 2 o 3 letras y las 16 carreras de las tres áreas (§ Carreras y áreas). Hecho también: la solicitud acepta salas de cualquier pañol, y en web y móvil la carrera rellena el pañol (con confirmación al cambiarlo) y la sala se busca escribiendo entre todas. **Pendiente:** salas comunes sin pañol, salas activas/inactivas, salas para `AD-01` y la pantalla de carreras (área y pañol). Cruza backend y frontend (web y móvil): se sube a la vez en ambos repos. Reemplaza la idea de un catálogo de materias, que se descartó: el ramo sigue siendo texto libre.

## Problema

- El docente elige el pañol a mano y no sabe cuál guarda el material de su carrera.
- Toda sala tiene pañol obligatorio (`locations.storeroom_id NOT NULL`, por defecto `PAN-TEMUCO`) y la solicitud exige que la sala sea del pañol elegido: una clase de Informática en una sala común (A305) no puede pedir al Pañol Informática.
- Las salas solo se pueden borrar, y el administrador no puede crearlas ni editarlas.

## Decisiones

| # | Decisión |
|---|---|
| D1 | Cada carrera tiene un **pañol sugerido** (`careers.storeroom_id`), que define el administrador junto con la carrera. Ingeniería en Informática va siempre al Pañol Informática, sin importar el ramo. |
| D2 | El docente elige la carrera, escribe el nombre del ramo (texto libre, como hoy) y el pañol se rellena con el de la carrera. |
| D3 | El docente **puede cambiar** el pañol. Si elige uno distinto al de su carrera, la app le pide confirmar antes de enviar («Ingeniería en Informática se atiende en el Pañol Informática. ¿Seguro que quieres solicitar al Pañol Automatización?»). La confirmación es solo de la interfaz: la API acepta cualquier pañol activo. |
| D4 | La sala puede ser **cualquier** sala o taller activo; se quita la regla «la sala debe ser del pañol». |
| D5 | Las salas comunes quedan **sin pañol** (`storeroom_id` nulo) y sin inventario: solo las salas con pañol pueden tener cajones (y por lo tanto unidades). |
| D6 | El administrador también crea, edita y desactiva salas (además de `DIR-01` y `PAN-01`). |
| D7 | Las salas no se borran: se desactivan (`locations.is_active`), porque préstamos e informes las nombran. Una sala inactiva no aparece al pedir préstamos. |

## Carreras y áreas

Tres áreas, cada una con su pañol (los nombres de pañol son provisionales en los datos de demostración):

| Área | Carreras (código) | Pañol sugerido |
|---|---|---|
| Informática, Ciberseguridad y Telecomunicaciones | Analista Programador (AP), Ing. en Ciberseguridad (IC), Ing. en IA Aplicada a la Transformación Empresarial (IIA), Ing. en Informática (II), Ing. en Telecomunicaciones y Servicios Digitales (ISD), Técnico en Telecomunicaciones y Servicios Digitales (TSD) | Pañol Informática (`PAN-TEMUCO`, el pañol por defecto renombrado), Edificio A piso 2 |
| Automatización, Electrónica y Robótica | Electrónica (ELE), Ing. en Automatización y Robótica (IAR), Ing. en Electrónica y Sistemas Inteligentes (IES), Técnico en Automatización y Robótica (TAR) | Pañol Automatización (`PAN-AUT`), Edificio A piso 4 |
| Diseño e Industria Digital | Animación Digital y Videojuegos (ADV), Diseño de Moda Profesional (DMP), Diseño Digital Profesional (DDP), Diseño Digital y Web (DDW), Producción de Moda y Tecnología (PMT), Videojuegos y Diseño Inmersivo (VDI) | Pañol Diseño (`PAN-DIS`), Edificio A piso 3 (provisional) |

- `careers.area`: una de `Career::AREAS`. `careers.code`: 2 o 3 letras (`CHECK` en `careers` y `code_sequences`); al guardar una carrera con código se crean sus secuenciadores (`EQP-IAR-000001`).
- `CareerSeeder` (catálogo base, también en producción) crea las que faltan; las existentes conservan su nombre (los usuarios la nombran en `users.area`) y solo completan `area`.
- `DemoSeeder` (demostración; antes `SedeTemucoSeeder`) asigna el pañol de cada área a sus carreras y crea pañolero y director por área: `panol.automatizacion@`, `director.automatizacion@`, `panol.diseno@`, `director.diseno@` (`Admin1234!`); `director@` queda con las 6 carreras de Informática. Los niveles de las carreras nuevas son aproximados.

## Modelo

- `careers.storeroom_id`: FK nula a `storerooms` (`restrictOnDelete`) (hecho). Nula = la carrera no sugiere pañol y el docente lo elige sin confirmación.
- `locations.storeroom_id`: pasa a nulo. Las salas existentes conservan su pañol; nulo = sala común. El pañol por defecto solo se asigna si el campo no viene; si viene `null` explícito, queda sin pañol.
- `locations.is_active`: bool, por defecto `true`.
- `loans` no cambia: `subject` (texto), `career_id`, `storeroom_id` y `location_id` ya existen.

## API

### Carreras

- `POST /api/careers` y `PATCH /api/careers/{career}` (`AD-01`): nuevo campo `storeroom_id` (opcional, nulo, pañol activo). `422` «El pañol seleccionado no existe.»
- `CareerResource`: agrega `storeroom_id` y `storeroom` (`{id, name, code}` o `null`).

### Solicitud remota (`POST /api/loans/requests`)

| Campo | Antes | Después |
|---|---|---|
| `career_id` | obligatorio | sin cambios |
| `subject` | texto obligatorio | sin cambios |
| `storeroom_id` | obligatorio | sin cambios (el cliente lo rellena con el de la carrera) |
| `location_id` | sala o taller **del pañol** | cualquier sala o taller (hecho); falta exigir que esté **activa** (`422` «La sala seleccionada no está activa.») |

El préstamo presencial (`POST /api/loans/checkout`) solo suma la regla de sala activa.

### Ubicaciones

- `POST/PATCH /api/locations`: roles `AD-01`, `DIR-01` y `PAN-01`; `storeroom_id` acepta `null` (sala común); `PATCH` acepta `is_active`.
- `DELETE /api/locations/{location}` se retira (D7): desactivar es `PATCH` con `is_active: false`.
- `GET /api/locations`: `?storeroom_id=none` lista las salas comunes; `?is_active=true|false` filtra. `PRO-01` solo recibe las activas.
- `POST /api/cajones` y mover un cajón a una sala sin pañol: `422` «Las salas sin pañol no guardan inventario.»
- `LocationResource`: agrega `is_active`; `storeroom` puede ser `null`.

Actualizar `ENDPOINTS.md`, `TASKS/front-end.md` y `ResourceContractTest`.

## Permisos

| Qué | `AD-01` | `DIR-01` | `PAN-01` | `PRO-01` |
|---|---|---|---|---|
| Carreras y su pañol sugerido: crear, editar | ✅ | — | — | — |
| Salas: ver | ✅ | ✅ | ✅ | ✅ (solo activas) |
| Salas: crear, editar, desactivar | ✅ | ✅ | ✅ | — |
| Cajones, estantes y mapa de una sala | — | ✅ | ✅ | — |
| Pedir préstamo (pañol sugerido por la carrera) | — | — | — | ✅ |
| Atender la solicitud | — | — | ✅ (solo su pañol) | — |

## Frontend

- **Administración → Catálogos → Carreras**: columna y selector «Pañol sugerido».
- **Administración**: acceso a Ubicaciones para `AD-01`.
- **Ubicaciones**: el selector de pañol ofrece «Sin pañol (sala común)»; «Desactivar»/«Activar» en vez de «Eliminar»; las salas comunes no muestran cajones ni mapa.
- **Solicitud del profesor** (web `features/profesor/components/loan-request-form.tsx`, móvil `src/app/(app)/solicitar.tsx`):
  1. Carrera → el pañol se rellena con el de la carrera (el docente lo puede cambiar).
  2. Ramo: texto libre (sin cambios).
  3. Sala: todas las salas y talleres activos, agrupados por edificio; ya no se filtran por pañol.
  4. Al enviar, si el pañol no es el de la carrera, diálogo de confirmación (D3) con «Cambiar al Pañol X» y «Enviar igual».
  5. El catálogo y la disponibilidad siguen siendo los del pañol elegido (como hoy).
- `packages/types` y `packages/api-client`: `storeroom_id`/`storeroom` en `Career`; `is_active` y pañol nulo en `Location`; filtros nuevos de ubicaciones; sin `deleteLocation`. Rutas en `FrondEnd-SGIA/ENDPOINTS.md`.

## Datos de demostración

- `DemoSeeder`: salas de clases y laboratorios de otras áreas sin pañol y sin mobiliario (se quitan pupitres, escritorios, pizarras y proyectores de techo); los laboratorios de Informática y Automatización conservan su pañol y equipos.
- Pañol sugerido por carrera: el de su área (§ Carreras y áreas).

## Desglose del trabajo

| # | Repo | Tarea |
|---|---|---|
| 1 | Backend | Migración: `careers.storeroom_id` y `careers.area` (hecho), `locations.storeroom_id` nulo, `locations.is_active` |
| 2 | Backend | Carreras: `storeroom_id` y `area` en FormRequests y `CareerResource`; códigos abiertos; tests (hecho) |
| 3 | Backend | Salas: `AD-01` en escritura, `is_active` en vez de `DELETE`, pañol nulo, cajón rechazado en sala común, filtros; tests |
| 4 | Backend | Préstamos: sala de cualquier pañol, sala inactiva rechazada; tests |
| 5 | Backend | Seeders: 16 carreras, pañol por área y `SedeTemucoSeeder` sin mobiliario (hecho); falta dejar las salas comunes sin pañol |
| 6 | Backend | `ENDPOINTS.md`, `TASKS/front-end.md`, `ResourceContractTest`; `php artisan test`, `pint --dirty`, `composer analyse` |
| 7 | Frontend | `packages/types` y `packages/api-client` |
| 8 | Frontend | Web: pañol sugerido en Carreras; Ubicaciones para `AD-01`, sin pañol, activar/desactivar |
| 9 | Frontend | Web y móvil: solicitud del profesor (pañol de la carrera, confirmación, salas sin filtrar) |
| 10 | Frontend | `ENDPOINTS.md`; typecheck, lint y `vitest` |

## Fuera de alcance

- Catálogo de materias y materias por docente.
- Horarios por sala y choque de reservas.

## Pruebas

- `CareerTest`: `AD-01` asigna y quita el pañol sugerido; `422` con pañol inexistente; `CareerResource` con `storeroom`.
- `LoanRequestTest`: sala de otro pañol y sala común aceptadas; pañol distinto al de la carrera aceptado; sala inactiva `422`.
- `LocationTest` / `CajonTest`: `AD-01` crea y edita; sala sin pañol; cajón rechazado en sala común; desactivar en vez de borrar; `PRO-01` solo ve activas.
- Frontend: formulario del profesor (pañol rellenado por la carrera, diálogo al cambiarlo, salas de todos los pañoles) y selector de pañol en carreras.
