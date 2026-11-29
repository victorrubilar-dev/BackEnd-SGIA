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

                return $result + [
                    'supplier_id' => $this->supplierId($result['supplier_name']),
                    'career_id' => $this->careers->detect($text)?->id,
                ];
            } catch (RuntimeException $e) {
                // Credenciales vencidas, red caída, PDF multipágina o WEBP: se lee en local.
                report($e);
            }
        }

        $layout = $this->readLayout($file);
        $parsed = $this->parse($layout->text, $layout->table);
        $parsed['invoice_number'] ??= $this->localInvoiceNumber($file, retryOnly: true);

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
            return $this->tesseract($path);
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
        $supplierName = $this->supplierName($text);

        return [
            'invoice_number' => $this->invoiceNumber($text),
            'supplier_name' => $supplierName,
            'supplier_id' => $this->supplierId($supplierName),
            'career_id' => $this->careers->detect($text)?->id,
            'items' => $table?->items() ?: $this->items($text),
        ];
    }

    private function supplierId(?string $name): ?int
    {
        return $name ? Supplier::where('name', 'ilike', $name)->value('id') : null;
    }

    private function invoiceNumber(string $text): ?string
    {
        // Tesseract lee "N°" como "N*", "N?", "Ne" o "No"; el número suele ir bajo "FACTURA ELECTRONICA".
        if (preg_match('/FACTURA[^\n\d]*?N\s*[°º.o*?e]*\s*:?\s*(\d+)/iu', $text, $m)
            || preg_match('/FOLIO\s*:?\s*(\d+)/iu', $text, $m)
            || preg_match('/(?:^|\s)N\s*[°º*?e]\s*:?\s*(\d{3,})\b/mu', $text, $m)) {
            return $m[1];
        }

        return null;
    }

    /**
     * El emisor es la primera línea con letras que no sea un RUT ni el título.
     */
    private function supplierName(string $text): ?string
    {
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

    private function tesseract(string $path, string $psm = '6'): OcrLayout
    {
        return OcrLayout::fromOutput(
            $this->run(['tesseract', $path, 'stdout', '-l', config('services.tesseract.lang'), '--psm', $psm, 'tsv']),
        );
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
