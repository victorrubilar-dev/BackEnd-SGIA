# Cierre de brechas de la matriz de trazabilidad

Estado: plan en ejecución.

## Decisiones (usuario, 28-11-2026)
- La seguridad web (HTTPS, CSP, análisis activo) se hace al subir a la nube.
- Registrar la llegada no suma stock: entra al confirmar la factura (sin cambios).
- El pañolero sube facturas que quedan en borrador; solo el director confirma.
- Los horarios de atención son informativos.
- La credencial del estudiante entrega el RUT.
- Lo demás de la matriz se implementa ahora.

## Etapas
- [x] 1. AD-01 ve las alertas de stock (solo lectura) y las recibe; el pañol recibe aviso por cada solicitud nueva; novedades admiten adjunto PDF o documento.
- [x] 2. Categorías: crear, editar, desactivar y reactivar. Carreras y pañoles: desactivar en vez de eliminar cuando tienen historial.
- [x] 3. Parámetros del sistema (AD-01): margen de alerta de stock y horarios de atención informativos.
- [ ] 4. Foto de producto con subida; productos menos demandados en analítica.
- [ ] 5. PAN-01 sube facturas en borrador; el mostrador lee el RUT escaneado en cualquier formato; la guía de llegada se lee para proponer el número.
- [ ] 6. Revisión de accesibilidad, medición con usuarios simultáneos en local, matriz y manual actualizados.

## Fuera de alcance
- Dar de baja roles y prefijos de código: son fijos y de ellos dependen los permisos y los códigos ya impresos.
- Push y correo real: requieren una cuenta de Expo (EAS) y credenciales SMTP del usuario.
- Seguridad web de la matriz: al desplegar.
