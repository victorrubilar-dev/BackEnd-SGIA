# Lectura de tablas en el OCR local

Estado: implementado (29-11-2026) y ajustado con fotos reales en `docs/plan-pruebas-ocr.md`. Verificado en un contenedor Ubuntu 24.04 como el servidor; falta probarlo en la instancia AWS misma.

## Problema
El lector local (respaldo de Textract y único lector con `OCR_DRIVER=local`) pierde la tabla de la factura:

- `tesseract … --psm 6` devuelve texto plano, sin posiciones (`InvoiceOcrService::tesseract`).
- `InvoiceOcrService::items()` busca, línea por línea, el patrón `descripción cantidad precio total` con una regex. Si la descripción ocupa dos líneas, si hay columnas extra (código, unidad, descuento) o si Tesseract junta o separa columnas, la fila **se descarta sin avisar**.
- `QuotationReader` toma «la línea más parecida» al producto (`bestLine`) y saca el precio de ahí, con los mismos problemas.
- Los PDF escaneados se rasterizan a 200 dpi, poco para letra de factura.

Esto pesa en la demo de AWS: Textract usa credenciales temporales y, si vencen, todo cae al lector local.

## Decisiones (aprobadas por el usuario, 29-11-2026)
1. **Leer con posiciones.** Tesseract con salida `tsv` (posición y confianza de cada palabra). Los PDF digitales usan `pdftotext -tsv`, que entrega el mismo formato, para pasar por el mismo parser.
2. **Rasterizar a 300 dpi** los PDF escaneados (`pdftoppm -r 300`).
3. **Columnas por encabezado.** Se busca la fila de encabezados (cantidad, descripción, precio, total y variantes) y sus posiciones definen las columnas. Sin encabezado reconocible no se adivina: se usa la regex actual.
4. **Validación igual que hoy.** Una fila se acepta solo si `cantidad × precio ≈ total` (±1 peso), restando el descuento cuando hay columna de descuento.
5. **El texto plano se sigue entregando**, reconstruido desde el TSV con los espacios proporcionales a la distancia (como `pdftotext -layout`). Folio, proveedor, carrera, fecha y total siguen usando sus regex sin cambios.
6. **Sin cambios en la API.** `POST /api/invoices/scan`, `POST /api/invoice-intakes` y la lectura de cotizaciones devuelven las mismas claves; solo cambia cuántos ítems se detectan.
7. **Sin preprocesamiento de imagen** (binarizar, enderezar) en esta etapa: se decide después de medir con fotos reales.

## Diseño

### Componentes nuevos (`app/Services/Ocr/`)
- `OcrWord` (valor): `text`, `left`, `top`, `width`, `height`, `conf`, `page`.
- `TsvReader::parse(string $tsv): list<OcrWord>`: lee el TSV de Tesseract o pdftotext (columnas `level … left top width height conf text`). Descarta palabras vacías, `conf < 0` y las de pdftotext con `###PAGE###`/`###FLOW###`/`###LINE###`.
- `LayoutBuilder`:
  - `lines(list<OcrWord>): list<OcrLine>`: agrupa palabras en renglones por **solapamiento vertical**, no por `block/par/line` de Tesseract, porque Tesseract a veces corta una fila de la tabla en varios bloques. Ordena por `left`.
  - `text(list<OcrLine>): string`: texto con espacios según la distancia horizontal (un espacio por cada ancho medio de carácter, mínimo uno) para que las regex actuales sigan funcionando.
- `TableExtractor::extract(list<OcrLine>): ?OcrTable`:
  1. **Encabezado**: primer renglón con al menos «cantidad» y «total/precio» entre los sinónimos, sin tildes ni mayúsculas:
     - cantidad: `cant`, `cant.`, `cantidad`, `qty`
     - descripción: `descripcion`, `detalle`, `producto`, `item`, `glosa`
     - precio: `precio`, `p. unit`, `p.unit`, `valor unitario`, `precio unitario`, `unitario`
     - total: `total`, `monto`, `valor`, `subtotal`, `importe`
     - opcionales: `codigo`/`cod`, `unidad`/`u.m.`/`um`, `dcto`/`desc.`/`descuento`
     Un encabezado de dos palabras («Precio Unitario») se toma como una sola columna.
  2. **Columnas**: cada columna va desde el centro entre su encabezado y el anterior hasta el centro con el siguiente. Una palabra se asigna a la columna que contiene su centro horizontal.
  3. **Filas**: renglones bajo el encabezado hasta el primero que empiece con `subtotal`, `neto`, `iva`, `total`, `exento` o `son:`.
  4. **Descripción en varias líneas**: un renglón sin números en las columnas numéricas se pega a la descripción de la fila anterior. Si la fila anterior no tiene descripción (formato «cant código precio total» con la descripción debajo, que ya maneja la regex actual), pasa a ser su descripción.
  5. **Números**: solo en columnas numéricas se corrigen las confusiones típicas (`O`→`0`, `l`/`I`→`1`, `S`→`5`, `B`→`8`), se quitan `$` y los puntos de miles, y la coma decimal de la cantidad (`2,00`) se acepta solo si el decimal es cero.
- `OcrTable`: `columns` y `rows` (`list<array<column, string>>`), más `itemRows()`, que aplica la validación de la decisión 4 y devuelve `name`, `quantity`, `unit_price`.

### Cambios en servicios existentes
- `InvoiceOcrService`:
  - `tesseract()` pide `tsv` y devuelve palabras. `readText()` pasa a `readLayout()`, que devuelve `{text, table}`. Se mantiene `readText()` como envoltorio (lo usa `QuotationReader`).
  - PDF digital: `pdftotext -tsv`. Si la versión de poppler no lo admite (falla o sale vacío) se usa `pdftotext -layout` como hoy, sin tabla.
  - `items()`: primero `table?->itemRows()` y, si no hay tabla o no sale ninguna fila válida, la regex actual sobre el texto reconstruido.
  - `localInvoiceNumber()` (reintento con `psm 3`) sigue igual, pero lee el texto reconstruido.
- `QuotationReader::parse()`: con tabla, compara el nombre del producto contra la **columna descripción** (misma puntuación `MIN_MATCH` y misma regla de empate) y toma el precio de la columna precio, comprobándolo con cantidad × precio = total. Sin tabla, `bestLine` como hoy. Los avisos («No se encontró…», «No quedó claro el precio…») no cambian.

### Lo que no cambia
- Textract (`TextractExpenseReader`) y el orden Textract → local.
- Formas de respuesta, `raw_ocr_payload` y Resources (`ResourceContractTest` sin cambios).
- Timeout de 60 s por proceso. A 300 dpi y con un máximo de 3 páginas, Tesseract tarda más (alrededor del doble), pero sigue bajo el límite.

## Pruebas
- **Unitarias** (`tests/Unit/Ocr/`), sin binarios, con TSV escritos a mano en `tests/fixtures/ocr/*.tsv`:
  - `TsvReaderTest`: formato Tesseract y formato pdftotext; descarta marcas y `conf -1`.
  - `LayoutBuilderTest`: agrupa una fila que Tesseract partió en dos bloques; el texto reconstruido mantiene las columnas.
  - `TableExtractorTest`: encabezado con sinónimos y tildes; «Precio Unitario» en dos palabras; columnas código, unidad y descuento; descripción en dos líneas; descripción debajo de la fila; corte en «Neto»/«Total»; `O`/`l` en montos; cantidad `2,00`; fila que no cuadra se descarta; sin encabezado → `null`.
- **Feature** (`InvoiceScanTest`, `InvoiceIntakeTest`, lectura de cotizaciones): hoy hacen `Process::fake` de `tesseract`/`pdftotext` con texto plano. Un nuevo trait `Tests\Concerns\FakesOcrTsv` convierte ese texto en TSV con coordenadas sintéticas (una palabra por token, x según la columna del carácter). Así los tests actuales siguen describiendo la misma factura. Casos nuevos:
  - Imagen con descripción en dos líneas y columna de descuento → ítems correctos.
  - `pdftotext -tsv` falla → cae a `-layout` y la regex sigue funcionando.
  - Cotización con tabla: precio por columna aunque la línea tenga otros montos (medidas, códigos).
- **Integración con binarios reales** (grupo `ocr-real`; se salta si no hay `tesseract`): una factura de ejemplo generada con DomPDF, rasterizada con `pdftoppm` y leída con Tesseract, comprueba que salgan los ítems. No reemplaza a una factura real.

## Riesgos
- Las facturas chilenas no tienen un formato único: el encabezado puede no reconocerse. Mitigación: la regex actual sigue como respaldo, así que no debería empeorar lo que hoy funciona.
- Con fotos torcidas los renglones se inclinan y el agrupamiento vertical puede mezclar filas. Se mide con fotos reales antes de decidir si se endereza la imagen.
- `pdftotext -tsv` en Ubuntu 24.04 (poppler 24.02): verificar en el servidor; si no está, queda el respaldo `-layout`.
- Sigue sin probarse con facturas reales (pendiente también en `docs/escaneo-factura-movil.md`).

## Fases
- [x] Documentación: este plan, `CLAUDE.md`, `TASKS/Compra.md`, `TASKS/Cotizaciones.md`.
- [x] Fase 1: `TsvReader`, `LayoutBuilder` y `tesseract`/`pdftotext` en TSV con texto reconstruido; 300 dpi; `FakesOcrTsv` y tests actuales en verde.
- [x] Fase 2: `TableExtractor` y su uso en `InvoiceOcrService::items()` con la regex de respaldo; tests unitarios y Feature.
- [x] Fase 3: `QuotationReader` por columnas con respaldo `bestLine`; tests.
- [x] Fase 4a: test `ocr-real` con factura generada (`InvoiceOcrRealTest`: PDF digital e imagen a 300 dpi con Tesseract 5.5 y poppler 25.03).
- [x] Fase 4b: Ubuntu 24.04 en contenedor (poppler 24.02 admite `-tsv`, Tesseract 5.3.4, tests del OCR en verde). Falta repetirlo en la instancia AWS.
- [x] Fase 5: 5 fotos reales de teléfono (`docs/plan-pruebas-ocr.md`). Falta un PDF escaneado real.

## Notas de implementación
- Clases en `app/Services/Ocr/`: `TsvReader`, `LayoutBuilder`, `TableExtractor`, `OcrWord`, `OcrLine`, `OcrRow`, `OcrTable`, `OcrLayout` (`fromOutput`, `merge`). `InvoiceOcrService::readLayout()` devuelve `OcrLayout`; `readText()` es su texto.
- Si la salida no es TSV (por ejemplo, un `Process::fake` con texto plano) se toma como texto sin tabla: los tests antiguos siguen válidos sin cambios.
- Además de las fronteras por punto medio: la columna descripción llega hasta 1,5 caracteres antes de la columna siguiente (las descripciones pasan de su encabezado), y una palabra con letras que no es un monto («100MHz», «consultar») va a la descripción aunque caiga en una columna numérica.
- Con descuento, `unit_price` es el precio efectivo (total ÷ cantidad) para que la suma sea lo facturado.
- En cotizaciones, si el producto está en la tabla pero su fila no cuadra, se avisa «No quedó claro el precio…» sin volver a la búsqueda por línea.
- Tests: `tests/Unit/Ocr/*` (con la salida real de Tesseract y pdftotext en `tests/fixtures/ocr/`), `InvoiceScanTest`, `QuotationScanTest`, `InvoiceOcrRealTest` (grupo `ocr-real`, se salta sin binarios). `Tests\Concerns\FakesOcrTsv` arma TSV desde texto.

## Ajustes tras las fotos reales (docs/plan-pruebas-ocr.md)
- Tesseract con `--psm 11` (texto disperso) y umbralizado Sauvola (`thresholding_method=2`), configurables: el parser arma los renglones por posición y en fotos de teléfono lee más que `psm 6`.
- `LayoutBuilder` endereza la foto (perfil de proyección entre −5° y 5°) y recorta cajas desproporcionadas.
- `TableExtractor`: encabezado en hasta 3 líneas apiladas, palabras de encabezado por prefijo o aproximadas («santidad» ≈ cantidad), varias columnas de precio, montos bajo encabezados ilegibles como precio candidato, cantidad pegada («50,00GUANTES»), renglones de descripción que cruzan columnas (sin el código del producto) y más frases de corte (`referencias`, `forma de pago`, `cuenta de cargos`).
- `OcrRow::resolve()`: vale el precio que cuadra; si la cantidad no se lee, (total + descuento) ÷ precio exacto.
- Fotos chicas: si la primera lectura no saca ítems, una segunda ampliada 2× con GD (`TESSERACT_ENLARGE`).
- Proveedor por RUT o nombre registrado (`SupplierDetector`) y folio más estricto (sin folio en órdenes de compra).

## Fuera de alcance
Preprocesamiento de imagen, cambios en Textract, lectura de Word/Excel en cotizaciones, cambios en la API o en el frontend, y aprendizaje por proveedor (plantillas por emisor).
