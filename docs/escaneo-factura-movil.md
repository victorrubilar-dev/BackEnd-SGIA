# Foto de factura desde la app móvil

Estado: implementado; envío desde teléfono verificado. Falta probar la lectura con una factura real.

## Problema
El informe (REQ-03 y sección 4.1.2) dice que la cámara del teléfono se usa para leer facturas. Hoy la factura solo se sube desde la web y la app es solo para docentes.

## Decisiones (usuario, 28-11-2026: «A reducida»)
- El director (DIR-01) fotografía o elige la factura en la app. La revisión y la confirmación siguen en la web.
- La app acepta DIR-01 con una única pantalla, «Facturas». No ve las pantallas del docente y el docente no ve la del director.
- La foto crea un borrador: no ingresa stock ni descuenta presupuesto.
- Sin presupuesto ni compra al subir: el backend toma la carrera detectada; el director lo corrige en la web.
- La foto se reduce a 2400 px de lado mayor en JPEG (más resolución que la evidencia de novedades, para el OCR).
- La app no registra notificaciones push para el director.

## Contrato
Sin cambios en la API:
- `POST /api/login` con `device_name: mobile` (ya admite cualquier rol).
- `POST /api/invoice-intakes` (multipart `file`, máx. 10 MB, DIR-01, 10 por minuto).
- `GET /api/invoice-intakes?status=borrador` para listar los borradores.

## Riesgos
- El token móvil dura 60 días y el del director permite aprobar compras. Un teléfono perdido se resuelve revocando la sesión o desactivando la cuenta. Acortar ese token queda pendiente de decisión.
- La lectura necesita Textract o Tesseract en el servidor. Sin ellos se crea el borrador sin ítems.
- La precisión con fotos de teléfono no está medida.

## Fases
- [x] Documentación.
- [x] App: acceso DIR-01, pantalla «Facturas» (cámara, galería, vista previa, envío, resultado y borradores).
- [x] Verificación en navegador (28-11-2026): envío desde galería, borrador abierto en la web, acceso por rol.
- [x] Envío desde un teléfono con cámara (usuario, 28-11-2026): la foto llega y crea el borrador.
- [ ] Lectura de una factura real fotografiada con el teléfono (la foto de prueba no era una factura).

## Nota de implementación
`(app)/_layout.tsx` decide por rol: DIR-01 ve `InvoicesScreen` sin montar las rutas del docente (un grupo de rutas aparte dejaba `/` sin resolver).

## Fuera de alcance
Revisar o confirmar en la app, elegir presupuesto o compra desde la app, lectura de códigos de barras, notificaciones al director y cambios de backend.
