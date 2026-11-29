<?php

namespace App\Console\Commands;

use App\Models\Supplier;
use App\Services\InvoiceOcrService;
use Illuminate\Console\Command;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Mide el lector local contra documentos reales (docs/plan-pruebas-ocr.md). La carpeta trae las
 * fotos y un `esperado.json` con folio, proveedor e ítems de cada una; no guarda nada.
 */
class EvaluateOcr extends Command
{
    protected $signature = 'sgia:ocr-eval {dir : Carpeta con los documentos y esperado.json} {--only= : Solo este archivo} {--detail : Muestra los ítems leídos}';

    protected $description = 'Compara el OCR local con la lectura esperada de documentos reales.';

    public function handle(InvoiceOcrService $ocr): int
    {
        $dir = rtrim((string) $this->argument('dir'), '/');
        $expected = json_decode((string) @file_get_contents("{$dir}/esperado.json"), true);

        if (! is_array($expected)) {
            $this->error("No encontré {$dir}/esperado.json.");

            return self::FAILURE;
        }

        // Se mide el lector local: Textract queda fuera.
        config(['services.ocr.driver' => 'local']);

        $rows = [];
        $totals = ['folio' => [0, 0], 'supplier' => [0, 0], 'items' => [0, 0], 'false' => 0];

        foreach ($expected as $file => $want) {
            if ($this->option('only') && $this->option('only') !== $file) {
                continue;
            }

            $start = microtime(true);

            try {
                $got = $ocr->extractProductsFromInvoice(new UploadedFile("{$dir}/{$file}", $file, null, null, true));
            } catch (RuntimeException $e) {
                $this->error("{$file}: {$e->getMessage()}");

                continue;
            }

            $seconds = microtime(true) - $start;
            $folioOk = ($got['invoice_number'] ?? null) === $want['invoice_number'];
            $supplierOk = $got['supplier_id'] !== null && Supplier::find($got['supplier_id'])?->name === $want['supplier'];
            [$matched, $false] = $this->compareItems($want['items'], $got['items']);

            $totals['folio'][0] += (int) $folioOk;
            $totals['folio'][1]++;
            $totals['supplier'][0] += (int) $supplierOk;
            $totals['supplier'][1]++;
            $totals['items'][0] += $matched;
            $totals['items'][1] += count($want['items']);
            $totals['false'] += $false;

            $rows[] = [
                $file,
                ($folioOk ? '✓ ' : '✗ ').($got['invoice_number'] ?? '—'),
                ($supplierOk ? '✓ ' : '✗ ').Str::limit((string) ($got['supplier_name'] ?? '—'), 28),
                "{$matched}/".count($want['items']),
                $false,
                sprintf('%.1f s', $seconds),
            ];

            if ($this->option('detail')) {
                foreach ($got['items'] as $item) {
                    $rows[] = ['', '', "  {$item['quantity']} × {$item['unit_price']}", Str::limit($item['name'], 40), '', ''];
                }
            }
        }

        $this->table(['Documento', 'Folio', 'Proveedor', 'Ítems', 'Falsos +', 'Tiempo'], $rows);
        $this->line(sprintf(
            'Folio %d/%d · Proveedor %d/%d · Ítems %d/%d · Falsos positivos %d',
            ...[...$totals['folio'], ...$totals['supplier'], ...$totals['items'], $totals['false']],
        ));

        return self::SUCCESS;
    }

    /**
     * Un ítem leído calza si cantidad y precio son exactos y comparte al menos el 50 % de las palabras
     * del nombre esperado (el nombre es editable y sirve para asociar el producto). Los que no calzan con ninguno son falsos positivos.
     *
     * @param  list<array{quantity: int, unit_price: int|float, name: string}>  $want
     * @param  array<int, array{quantity: int, unit_price: int|float, name: string}>  $got
     * @return array{0: int, 1: int}
     */
    private function compareItems(array $want, array $got): array
    {
        $matched = 0;
        $used = [];

        foreach ($got as $item) {
            foreach ($want as $i => $expected) {
                if (! isset($used[$i]) && (int) $item['quantity'] === $expected['quantity']
                    && abs((float) $item['unit_price'] - $expected['unit_price']) < 1
                    && self::similarity($expected['name'], $item['name']) >= 0.5) {
                    $used[$i] = true;
                    $matched++;

                    continue 2;
                }
            }
        }

        return [$matched, count($got) - $matched];
    }

    public static function similarity(string $expected, string $actual): float
    {
        $words = fn (string $s) => array_values(array_filter(explode(' ', Str::of($s)->ascii()->lower()->replaceMatches('/[^a-z0-9]+/', ' ')->squish()->value())));
        $want = $words($expected);

        return $want === [] ? 0.0 : count(array_intersect($want, $words($actual))) / count($want);
    }
}
