<?php

namespace App\Services;

use App\Models\Supplier;
use App\Services\Ocr\OcrLayout;
use App\Services\Ocr\OcrTable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use RuntimeException;

/**
 * Lee facturas chilenas (DTE). Con OCR_DRIVER=textract usa AWS Textract
 * (AnalyzeExpense) y, si falla o no admite el archivo, cae al lector local:
 * texto embebido del PDF (pdftotext) y, si no hay, Tesseract. Ambos se leen en TSV
 * (posición de cada palabra) para reconocer la tabla de ítems (docs/lectura-tablas-ocr.md).
 * El resultado es un borrador que el usuario confirma, no una fuente de verdad.
 */
class InvoiceOcrService
{
    public function __construct(
        private readonly TextractExpenseReader $textract,
        private readonly CareerDetector $careers,
        private readonly SupplierDetector $suppliers,
    ) {}

    /**
     * @return array{
     *     invoice_number: string|null,
     *     supplier_name: string|null,
     *     supplier_id: int|null,
     *     career_id: int|null,
     *     items: array<int, array{name: string, quantity: int, unit_price: float, area: string|null}>
     * }
     *
     * @throws RuntimeException si el binario de lectura no está disponible.
     */
    public function extractProductsFromInvoice(UploadedFile $file): array
    {
        if ($this->textract->isConfigured()) {
            try {
                $result = $this->textract->read(File::get($file->getRealPath()));
                $text = $result['text'];
                unset($result['text']);

                // Textract a veces no entrega el folio: se busca en su texto y, si no, con el lector local.
                $result['invoice_number'] ??= $this->invoiceNumber($text) ?? $this->localInvoiceNumber($file);

                $supplier = $this->suppliers->detect($text);
                $result['supplier_name'] ??= $supplier?->name;

                return $result + [
                    'supplier_id' => $supplier->id ?? $this->supplierId($result['supplier_name']),
                    'career_id' => $this->careers->detect($text)?->id,
                ];
            } catch (RuntimeException $e) {
                // Credenciales vencidas, red caída, PDF multipágina o WEBP: se lee en local.
                report($e);
            }
        }

        $layout = $this->readLayout($file);
        $parsed = $this->parse($layout->text, $layout->table);

        if (! $this->isPurchaseOrder($layout->text)) {
            $parsed['invoice_number'] ??= $this->localInvoiceNumber($file, retryOnly: true);
        }

        return $parsed;
    }

    /**
     * Folio con Tesseract. La segmentación de página por defecto (psm 3) lee mejor los encabezados con
     * recuadro que psm 6; con `$retryOnly` se omite el psm 6 porque `parse` ya lo intentó.
     */
    private function localInvoiceNumber(UploadedFile $file, bool $retryOnly = false): ?string
    {
        if (strtolower($file->getClientOriginalExtension()) === 'pdf') {
            return $retryOnly ? null : $this->invoiceNumber($this->readText($file));
        }

        return ($retryOnly ? null : $this->invoiceNumber($this->tesseract($file->getRealPath())->text))
            ?? $this->invoiceNumber($this->tesseract($file->getRealPath(), '3')->text);
    }

    public function readText(UploadedFile $file): string
    {
        return $this->readLayout($file)->text;
    }

    /** Texto con columnas alineadas y, si se reconoce, la tabla de ítems. */
    public function readLayout(UploadedFile $file): OcrLayout
    {
        $path = $file->getRealPath();

        if (strtolower($file->getClientOriginalExtension()) !== 'pdf') {
            return $this->image($path);
        }

        $layout = $this->pdfText($path);
        if (mb_strlen(trim($layout->text)) >= 40) {
            return $layout;
        }

        // PDF escaneado: se rasterizan las primeras páginas y se pasan por OCR.
        $dir = sys_get_temp_dir().'/sgia-ocr-'.uniqid();
        File::makeDirectory($dir);

        try {
            $this->run(['pdftoppm', '-r', '300', '-l', '3', '-png', $path, $dir.'/p']);
            $pages = File::glob($dir.'/p*.png');
            natsort($pages);

            return OcrLayout::merge(...array_map(fn (string $png) => $this->tesseract($png), array_values($pages)));
        } finally {
            File::deleteDirectory($dir);
        }
    }

    /**
     * Foto o imagen. Si la tabla no da ningún ítem que cuadre y la foto es chica (WhatsApp la deja en
     * 1200×1600), se lee otra vez ampliada al doble y vale la tabla de esa lectura si saca ítems. Como
     * cada ítem exige cantidad × precio = total, quedarse con la que más saca no inventa filas
     * (docs/plan-pruebas-ocr.md). El texto (folio, proveedor) sigue siendo el de la primera lectura.
     */
    private function image(string $path): OcrLayout
    {
        $layout = $this->tesseract($path);

        if (($layout->table?->items() ?? []) !== [] || ($enlarged = $this->enlarge($path)) === null) {
            return $layout;
        }

        try {
            $second = $this->tesseract($enlarged);
        } finally {
            @unlink($enlarged);
        }

        return ($second->table?->items() ?? []) !== [] ? new OcrLayout($layout->text, $second->table) : $layout;
    }

    /** Copia en gris ampliada (hasta 2×, sin pasar de 3200 px) o `null` si no hace falta o no hay GD. */
    private function enlarge(string $path): ?string
    {
        if (! config('services.tesseract.enlarge') || ! function_exists('imagescale')) {
            return null;
        }

        [$width, $height] = @getimagesize($path) ?: [0, 0];
        $factor = min(2.0, 3200 / max($width, $height, 1));
        $source = $factor >= 1.3 ? @imagecreatefromstring((string) file_get_contents($path)) : false;

        if ($source === false) {
            return null;
        }

        [$newWidth, $newHeight] = [(int) round($width * $factor), (int) round($height * $factor)];
        // Con la libgd del sistema (2.3.3: Fedora, Ubuntu) IMG_BICUBIC devuelve false; Catmull-Rom también es bicúbica.
        $image = imagescale($source, $newWidth, $newHeight, IMG_BICUBIC) ?: imagescale($source, $newWidth, $newHeight, IMG_CATMULLROM);

        if ($image === false) {
            return null;
        }

        imagefilter($image, IMG_FILTER_GRAYSCALE);
        $target = (string) tempnam(sys_get_temp_dir(), 'sgia-ocr-');
        imagepng($image, $target);

        return $target;
    }

    /** `pdftotext -tsv`; si esta versión de poppler no lo admite, `-layout` (texto sin tabla). */
    private function pdfText(string $path): OcrLayout
    {
        try {
            return OcrLayout::fromOutput($this->run(['pdftotext', '-tsv', $path, '-']));
        } catch (RuntimeException) {
            return new OcrLayout($this->run(['pdftotext', '-layout', $path, '-']));
        }
    }

    /**
     * @return array{invoice_number: string|null, supplier_name: string|null, supplier_id: int|null, career_id: int|null, items: array<int, array<string, mixed>>}
     */
    public function parse(string $text, ?OcrTable $table = null): array
    {
        // El proveedor registrado (por RUT o nombre) manda; si no hay, la razón social que se lea.
        $supplier = $this->suppliers->detect($text);
        $supplierName = $supplier->name ?? $this->supplierName($text);

        return [
            'invoice_number' => $this->invoiceNumber($text),
            'supplier_name' => $supplierName,
            'supplier_id' => $supplier->id ?? $this->supplierId($supplierName),
            'career_id' => $this->careers->detect($text)?->id,
            'items' => $table?->items() ?: $this->items($text),
        ];
    }

    private function supplierId(?string $name): ?int
    {
        return $name ? Supplier::where('name', 'ilike', $name)->value('id') : null;
    }

    /**
     * Tesseract lee "N°" como "N*", "N?", "Ne" o "No"; el número va junto a "FACTURA ELECTRONICA" o en
     * las líneas siguientes (docs/plan-pruebas-ocr.md). Una orden de compra no tiene folio de factura,
     * y un "N°" de una dirección («Luis Durán N° 02150») no es un folio: los folios no empiezan con 0.
     */
    private function invoiceNumber(string $text): ?string
    {
        if ($this->isPurchaseOrder($text)) {
            return null;
        }

        if (preg_match('/FACTURA[^\n\d]*?N\s*[°º.o*?e]*\s*:?\s*([1-9]\d*)/iu', $text, $m)
            || preg_match('/FOLIO\s*:?\s*([1-9]\d*)/iu', $text, $m)) {
            return $m[1];
        }

        $lines = preg_split('/\R/u', $text) ?: [];

        foreach ($lines as $i => $line) {
            if (! preg_match('/\bFACTURA\b/iu', $line)) {
                continue;
            }

            foreach (array_slice($lines, $i + 1, 3) as $next) {
                if (preg_match('/(?:^|\s)N\s*[°º.o*?e]{0,2}\s*:?\s*([1-9]\d{1,})\b(?!\s*,)/u', $next, $m)) {
                    return $m[1];
                }
            }
        }

        foreach ($lines as $line) {
            if (! preg_match('/DIRECCI[OÓ]N/iu', $line)
                && preg_match('/(?:^|\s)N\s*[°º*?e]\s*:?\s*([1-9]\d{2,})\b(?!\s*,)/u', $line, $m)) {
                return $m[1];
            }
        }

        return null;
    }

    /** «Orden de Compra …» en el encabezado y sin «Factura electrónica»: no se busca folio. */
    private function isPurchaseOrder(string $text): bool
    {
        $head = implode("\n", array_slice(array_values(array_filter(array_map('trim', preg_split('/\R/u', $text) ?: []))), 0, 6));

        return (bool) preg_match('/ORDEN\s+DE\s+COMPRA/iu', $head) && ! preg_match('/FACTURA\s+ELECTR/iu', $text);
    }

    /**
     * Proveedor no registrado: la primera razón social (LTDA, SPA, S.A.…) que no sea el cliente
     * (INACAP) y, si no hay, la primera línea con letras que no sea un RUT ni el título.
     */
    private function supplierName(string $text): ?string
    {
        foreach (preg_split('/\R/u', $text) as $line) {
            foreach (preg_split('/\s{2,}/u', trim($line)) ?: [] as $segment) {
                if (preg_match('/\b(LTDA|LIMITADA|SPA|S\.\s?A|EIRL)\b\.?/iu', $segment)
                    && ! preg_match('/INACAP|CORPORACI[OÓ]N|INSTITUTO|R\.?U\.?T|FACTURA/iu', $segment)) {
                    return trim($segment, " \t|:;,");
                }
            }
        }

        foreach (preg_split('/\R/u', $text) as $line) {
            $line = trim(preg_replace('/\s{2,}.*/u', '', trim($line)));

            if ($line !== '' && preg_match('/\pL{3}/u', $line)
                && ! preg_match('/R\.?U\.?T|FACTURA|S\.?I\.?I|^N\s*[°º]/iu', $line)) {
                return $line;
            }
        }

        return null;
    }

    /**
     * Respaldo sin tabla reconocida: líneas "descripción  cantidad  precio  total". Se exige que
     * cantidad × precio ≈ total para descartar encabezados y texto suelto.
     *
     * @return array<int, array{name: string, quantity: int, unit_price: float, area: string|null}>
     */
    private function items(string $text): array
    {
        $items = [];

        $lines = preg_split('/\R/u', $text);

        foreach ($lines as $i => $line) {
            if (preg_match('/^\s*(\d+)\s+\d+\s+\$?\s*([\d.]+)\s+\$?\s*([\d.]+)\s*$/u', $line, $c) && ! empty($lines[$i + 1])) {
                // Formato "cant código precio total" con la descripción en la línea siguiente.
                $line = trim($lines[$i + 1])." $c[1] $c[2] $c[3]";
            }

            if (! preg_match('/^\s*(.+?)\s+(\d+)\s+\$?\s*([\d.]+)\s+\$?\s*([\d.]+)\s*$/u', $line, $m)) {
                continue;
            }

            [$quantity, $price, $total] = [(int) $m[2], (float) str_replace('.', '', $m[3]), (float) str_replace('.', '', $m[4])];

            if ($quantity > 0 && $price > 0 && abs($quantity * $price - $total) <= 1) {
                $items[] = ['name' => trim($m[1]), 'quantity' => $quantity, 'unit_price' => $price, 'area' => null];
            }
        }

        return $items;
    }

    private function tesseract(string $path, ?string $psm = null): OcrLayout
    {
        return OcrLayout::fromOutput($this->run([
            'tesseract', $path, 'stdout', '-l', config('services.tesseract.lang'),
            '--psm', $psm ?? (string) config('services.tesseract.psm'),
            '-c', 'thresholding_method='.config('services.tesseract.thresholding'),
            'tsv',
        ]));
    }

    /**
     * @param  array<int, string>  $command
     */
    private function run(array $command): string
    {
        $result = Process::timeout(60)->run($command);

        if ($result->failed()) {
            throw new RuntimeException("Falló {$command[0]}: ".trim($result->errorOutput()));
        }

        return $result->output();
    }
}
