# Cuenta y cierre de sesión en la app móvil

Estado: implementado y probado en navegador; falta probarlo en un teléfono.

## Problema
En la app solo se puede cerrar sesión desde «Mis préstamos» (docente) o «Facturas» (director) y no hay cómo gestionar la cuenta.

## Decisiones
- «Cuenta» es una pestaña del menú inferior de iconos (`/cuenta`). El director tiene su menú: Facturas y Cuenta (usuario, 28-11-2026).
- «Cerrar sesión» va arriba, junto a los datos. Los campos de contraseña aparecen solo al pulsar «Cambiar contraseña».
- Contenido: nombre, correo y rol (solo lectura: los edita AD-01), cambio de contraseña, sesiones abiertas, «Cerrar las demás sesiones» y «Cerrar sesión».
- Reemplaza los botones «Salir» y «Cuenta» de las cabeceras.

## Contrato
Sin cambios de API: `GET /api/me`, `PUT /api/password` (revoca las demás sesiones), `GET /api/tokens`, `POST /api/tokens/revoke-others`, `POST /api/logout`.

## Fases
- [x] App: pestaña de cuenta, formulario de contraseña y sesiones.
- [x] Verificado en navegador (docente y director; contraseña errónea y cierre de sesión). No se probó un cambio real de contraseña ni cerrar las demás sesiones.
- [ ] Verificado en teléfono.

## Fuera de alcance
Editar nombre o correo, foto de perfil, recuperar contraseña olvidada y apariencia.
