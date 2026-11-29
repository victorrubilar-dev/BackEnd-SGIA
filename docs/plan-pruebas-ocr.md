# Plan de pruebas del OCR local con facturas reales

Estado: completado (29-11-2026). Resultado en Ubuntu 24.04 (como el servidor): folio 5/5, proveedor 5/5, ítems 4/8 y 0 falsos positivos; los 4 ítems que faltan no los lee Tesseract (ver «Resultado»).

## Problema
La lectura de tablas (`docs/lectura-tablas-ocr.md`) pasó sus pruebas con una factura generada, pero con 5 fotos reales tomadas con teléfono (WhatsApp, 1200×1600) da el mismo resultado que la versión anterior:

| Foto | Documento | Folio | Proveedor | Ítems |
|---|---|---|---|---|
| prueba1 | Factura Electroplus N° 1111 | ✗ | ✗ («Nam») | 2/2, por la regex de respaldo |
| prueba2 | Factura Árbolvisual N° 208 | ✓ | ✗ | 0/1 |
| prueba3 | Factura Systelec N° 20050 | ✓ | ✗ | 0/3 |
| prueba4 | OC INACAP IP8344 (Zenner) | ✗ «02150» de una dirección | ✗ | 0/1 |
| prueba5 | OC INACAP IPN614947 (Microtec) | ✗ | ✗ | 0/1 |

prueba1 es la factura que la demo de la defensa sube en vivo (`RealisticDemoSeeder` la deja sin procesar).

## Método
1. **Verdad de referencia** en `facturas/pruebas-facturas/esperado.json`, junto a las fotos y **fuera de los repositorios**: las fotos traen RUT, nombres y correos reales. Por eso tampoco se usan como fixtures de tests.
2. **Comando de medición** `php artisan sgia:ocr-eval {carpeta}`: lee cada foto con el lector local (sin Textract) y compara con la referencia:
   - folio: exacto. En una OC se espera `null`: no es una factura, y un folio inventado es peor que uno vacío;
   - proveedor: `supplier_id` del proveedor esperado;
   - ítems: cantidad y precio exactos, más la similitud del nombre (palabras en común ≥ 50 %: el nombre es editable y solo sirve para asociar el producto). Cada ítem que no existe en el documento cuenta como **falso positivo**;
   - tiempo por documento.
3. **Ciclo**: medir → cambiar una cosa → medir de nuevo → registrar en la bitácora de abajo. Un cambio que empeora un documento se revierte.
4. **Regresión**: cada patrón corregido gana un test unitario o Feature con datos sintéticos (giro, encabezado en varias líneas, descripción que cruza columnas, dos columnas de precio, cantidad pegada a la descripción, RUT con errores de lectura). `php artisan test`, Pint y Larastan en verde antes de cada commit.
5. **Cierre**: prueba contra la API y la web (subida como DIR-01) con las 5 fotos.

## Criterios de aceptación
- **Proveedor**: 5/5. Los 5 emisores están registrados con RUT en `DemoSupplierSeeder`.
- **Folio**: 3/3 en las facturas y ningún folio inventado en las OC.
- **Ítems**: **cero falsos positivos**. prueba1 2/2 por el lector de tablas, no por la regex. En las demás, todo lo que Tesseract permita leer. Lo que siga sin salir se documenta con la causa (fila ilegible, cantidad tapada…).
- Tiempo: menos de 15 s por documento, dentro del timeout de 60 s.

## Mejoras a probar (en este orden)
1. **Proveedor por RUT**: buscar en el texto los RUT (tolerando puntos, espacios y confusiones de OCR) y compararlos con los proveedores registrados, aceptando un dígito distinto si el resto calza con uno solo. Sin RUT, buscar el nombre registrado (también aproximado). Sin coincidencia, la heurística mejorada: la primera línea con razón social (`LTDA`, `SPA`, `S.A.`, `LIMITADA`, `EIRL`) que no sea el cliente (INACAP).
2. **Folio**: el número junto a «FACTURA ELECTRONICA» (misma línea o las 2 siguientes), descartando el «N°» de una dirección (precedido de calle o número). En una orden de compra no se busca folio.
3. **Renglones con giro**: estimar la inclinación con las líneas nativas de Tesseract y corregir las coordenadas antes de agrupar.
4. **Encabezado en varias líneas** («Precio / Unitario / Neto»), roles por prefijo (`P.UNIT.(C/IMP.)`, `CANTIDAD”`) y varias columnas de precio: vale la que cuadra con el total.
5. **Descripción que cruza columnas**: una línea sin cantidad y con letras es descripción completa de la fila más cercana (a menos de 2,5 renglones). Nuevas frases de corte: `referencias`, `forma de pago`, `cuenta de cargos`, `tipo moneda`.
6. **Cantidad deducida**: si la cantidad no se lee pero precio y total sí, y total ÷ precio es entero, esa es la cantidad. Sigue siendo una comprobación cruzada.
7. **Cantidad pegada** («50,00GUANTES»): separar un número con decimales pegado a letras.
8. **Imagen**: probar parámetros de Tesseract (`thresholding_method`, `--psm`) y, si mejora, ampliar la imagen con GD (instalado en el servidor) antes del OCR.

## Bitácora
| # | Cambio | Folio | Proveedor | Ítems ok | Falsos positivos | Nota |
|---|---|---|---|---|---|---|
| 0 | Línea base (lector de tablas sin ajustes) | 2/3 facturas, 1 inventado en OC | 0/5 | 2/8 | 0 | prueba1 por regex |
| 1 | Proveedor por RUT (con errores de OCR) y por nombre (también dentro del correo); razón social que no sea INACAP | = | 5/5 | 2/8 | 0 | prueba2: RUT leído «A.UT:77.003292:5» |
| 2 | Folio en las líneas bajo «FACTURA ELECTRONICA»; sin folio en OC; un N° de dirección (empieza con 0, seguido de coma o en «Dirección») no es folio | 5/5 | 5/5 | 2/8 | 0 | prueba1 lo lee en el reintento psm 3 («No 1111») |
| 3 | Medición de Tesseract: cuántos números clave aparecen por `--psm` y `thresholding_method` | — | — | — | — | `psm 6` (el que se usaba) es el peor: 9 números; `psm 11` + Sauvola (2): 15 |
| 4 | Enderezar por perfil de proyección; encabezado apilado y mal leído («santidad», «Proco»); varias columnas de precio; descripción que cruza columnas; recorte de cajas anchas; sin códigos en el nombre; `psm 11` + Sauvola por defecto | 5/5 | 5/5 | 3/8 | 0 | prueba1 sale por la tabla; prueba2 2 × 12.370 |
| 5 | Segunda lectura ampliada 2× con GD si la primera no saca ítems (se queda la que más filas verificadas da) | 5/5 | 5/5 | 4/8 en Ubuntu (3/8 sin GD) | 0 | prueba5 1 × 2.390.500; 12,4 s |
| 6 | Cantidad deducida también con descuento: (total + descuento) ÷ precio | 5/5 | 5/5 | 4/8 | 0 | Tesseract 5.3.4 con `psm 11` omite cifras sueltas («5», «4») |

## Resultado
Medido con `sgia:ocr-eval` en un contenedor Ubuntu 24.04 (Tesseract 5.3.4, poppler 24.02, PHP 8.3 con GD), igual al servidor AWS:

| Foto | Folio | Proveedor | Ítems | Tiempo | Lo que falta y por qué |
|---|---|---|---|---|---|
| prueba1 Electroplus | ✓ 1111 | ✓ por RUT | 2/2 | 0,8 s | — (nombre «PILADURACELL» pegado) |
| prueba2 Árbolvisual | ✓ 208 | ✓ por el correo | 1/1 | 0,9 s | — (nombre con ruido: «CORRUGADO! 2x6») |
| prueba3 Systelec | ✓ 20050 | ✓ por RUT | 0/3 | 4,7 s | Tesseract no lee el encabezado ni la columna de precios (matriz de puntos, foto girada), y los tickets a mano tapan las cantidades |
| prueba4 OC Zenner | ✓ sin folio | ✓ por RUT | 0/1 | 4,9 s | La fila se lee solo a 3× y sin cantidad ni total: no hay cómo verificarla |
| prueba5 OC Microtec | ✓ sin folio | ✓ por RUT | 1/1 | 12,4 s | — (segunda lectura ampliada) |

Sin GD (equipo de desarrollo) prueba5 no sale: 3/8. Los ítems que faltan no se inventan: el borrador queda con lo que se pudo verificar y el usuario agrega el resto en la revisión. Para fotos como prueba3 y prueba4 el lector adecuado es Textract (lector principal), o una foto con más resolución (la app móvil envía 2400 px, el doble que WhatsApp).

Configuración (`config/services.php`): `TESSERACT_PSM=11`, `TESSERACT_THRESHOLDING=2`, `TESSERACT_ENLARGE=true`.

## Cierre: API y web (29-11-2026)
API levantada en el contenedor Ubuntu 24.04 (`OCR_DRIVER=local`) y web como DIR-01. `POST /api/invoices/scan` con las 5 fotos dio lo mismo que la medición. prueba1 (la de la demo) subida por «Subir factura» en `/compras/facturas`: borrador con folio 1111 ya cargado, proveedor «Soc. Electroplus Ltda.», 2 ítems asociados solos a sus productos y total $59.800. El borrador de prueba se borró.

## Fuera de alcance
Enviar las fotos a Textract (requiere autorización explícita), guardar las fotos en el repositorio y entrenar Tesseract.
