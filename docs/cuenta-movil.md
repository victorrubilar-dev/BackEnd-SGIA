# Cuenta y cierre de sesión en la app móvil

Estado: plan, sin implementar.

## Problema
En la app solo se puede cerrar sesión desde «Mis préstamos» (docente) o «Facturas» (director) y no hay cómo gestionar la cuenta.

## Decisiones
- Botón «Cuenta» en Inicio y «Mis préstamos» (docente) y en «Facturas» (director); abre una hoja.
- Contenido: nombre, correo y rol (solo lectura: los edita AD-01), cambio de contraseña, sesiones abiertas, «Cerrar las demás sesiones» y «Cerrar sesión».
- Reemplaza los botones «Salir».

## Contrato
Sin cambios de API: `GET /api/me`, `PUT /api/password` (revoca las demás sesiones), `GET /api/tokens`, `POST /api/tokens/revoke-others`, `POST /api/logout`.

## Fases
- [ ] App: botón, hoja de cuenta, formulario de contraseña y sesiones.
- [ ] Verificado en navegador y en teléfono.

## Fuera de alcance
Editar nombre o correo, foto de perfil, recuperar contraseña olvidada y apariencia.
