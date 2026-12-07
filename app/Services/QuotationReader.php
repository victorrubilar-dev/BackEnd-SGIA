<?php

namespace App\Services;

use App\Models\PurchaseRequest;
use App\Models\PurchaseRequestItem;
use App\Models\Supplier;
use App\Services\Ocr\OcrRow;
use App\Services\Ocr\OcrTable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Propone los datos de una cotización recibida (docs/cotizaciones-lectura-comparacion.md). No hay un
 * formato unificado: ante la duda el campo queda vacío y se avisa, no se adivina. No guarda nada.
 * Si se reconoce la tabla (docs/lectura-tablas-ocr.md) el producto se busca en la columna
 * descripción y el precio sale de su columna; si no, por línea de texto.
 */
class QuotationReader
{
    /** Parte de las palabras del producto que deben aparecer en la línea. */
    private const MIN_MATCH = 0.6;

    private const MONTHS = ['enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];

    public function __construct(private readonly InvoiceOcrService $ocr) {}

    /** @return array<string, mixed> */
    public function scan(PurchaseRequest $request, UploadedFile $file): array
    {
        if (! in_array(strtolower($file->getClientOriginalExtension()), ['pdf', 'png', 'jpg', 'jpeg', 'webp'], true)) {
            return $this->empty('Word y Excel no se leen automáticamente: ingresa los datos a mano.');
        }

        try {
            $layout = $this->ocr->readLayout($file);
        } catch (RuntimeException $e) {
            report($e);

            return $this->empty('No se pudo leer el archivo: ingresa los datos a mano.');
        }

        $request->load(['items.product:id,name', 'suppliers.supplier']);

        return $this->parse($layout->text, $request->items, $request->suppliers->pluck('supplier')->filter()->values(), $layout->table);
    }

    /**
     * @param  Collection<int, PurchaseRequestItem>  $items
     * @param  Collection<int, Supplier>  $suppliers
     * @return array{supplier_id: int|null, total: int|null, received_at: string|null, items: list<array<string, mixed>>, warnings: list<string>}
     */
    public function parse(string $text, Collection $items, Collection $suppliers, ?OcrTable $table = null): array
    {
        $lines = array_values(array_filter(array_map('trim', preg_split('/\R/u', $text) ?: [])));
        $warnings = [];
        $supplierId = $this->supplier($text, $suppliers);
        $total = $this->total($lines);
        $found = [];
        $rows = $table->rows ?? [];
        $descriptions = array_map(fn (OcrRow $row) => $row->description, $rows);
        $usedRows = [];
        $usedLines = [];
        $sum = 0;

        foreach ($items as $item) {
            $name = $item->product->name;
            $row = $this->bestLine($name, $descriptions, $usedRows);

            if ($row !== null) {
                $usedRows[] = $row;
                [$detected, $price] = [$descriptions[$row], $this->rowPrice($rows[$row])];
            } elseif (($index = $this->bestLine($name, $lines, $usedLines)) !== null) {
                $usedLines[] = $index;
                [$detected, $price] = [$lines[$index], $this->unitPrice($lines[$index], $item->quantity)];
            } else {
                [$detected, $price] = [null, null];
            }

            if ($price === null) {
                $warnings[] = $detected === null
                    ? "No se encontró «{$name}»."
                    : "No quedó claro el precio de «{$name}».";

                continue;
            }

            $sum += $price * $item->quantity;
            $found[] = ['purchase_request_item_id' => $item->id, 'unit_price' => $price, 'detected_name' => mb_substr($detected, 0, 200)];
        }

        if ($supplierId === null) {
            $warnings[] = 'No se reconoció al proveedor entre los contactados.';
        }

        if ($total === null) {
            $warnings[] = 'No se reconoció el total.';
        } elseif ($found !== [] && count($found) === $items->count() && $sum !== $total) {
            $warnings[] = 'La suma de los productos ($'.number_format($sum, 0, ',', '.').') no coincide con el total ($'
                .number_format($total, 0, ',', '.').'): puede incluir IVA o despacho.';
        }

        return [
            'supplier_id' => $supplierId,
            'total' => $total,
            'received_at' => $this->date($text),
            'items' => $found,
            'warnings' => $warnings,
        ];
    }

    /**
     * Línea del documento donde aparece cada ítem (columna descripción de la tabla o, si no, línea de
     * texto); null si no está o hay dos igual de parecidas.
     *
     * @param  Collection<int, PurchaseRequestItem>  $items
     * @return array<int, string|null> por id de ítem
     */
    public function locate(string $text, Collection $items, ?OcrTable $table = null): array
    {
        $lines = array_values(array_filter(array_map('trim', preg_split('/\R/u', $text) ?: [])));
        $descriptions = array_map(fn (OcrRow $row) => $row->description, $table->rows ?? []);
        [$usedRows, $usedLines, $found] = [[], [], []];

        foreach ($items as $item) {
            $name = $item->product->name;

            if (($row = $this->bestLine($name, $descriptions, $usedRows)) !== null) {
                $usedRows[] = $row;
                $found[$item->id] = mb_substr($descriptions[$row], 0, 200);
            } elseif (($index = $this->bestLine($name, $lines, $usedLines)) !== null) {
                $usedLines[] = $index;
                $found[$item->id] = mb_substr($lines[$index], 0, 200);
            } else {
                $found[$item->id] = null;
            }
        }

        return $found;
    }

    /** @return array{supplier_id: null, total: null, received_at: null, items: array{}, warnings: list<string>} */
    private function empty(string $warning): array
    {
        return ['supplier_id' => null, 'total' => null, 'received_at' => null, 'items' => [], 'warnings' => [$warning]];
    }

    /** @param  Collection<int, Supplier>  $suppliers */
    private function supplier(string $text, Collection $suppliers): ?int
    {
        $haystack = $this->normalize($text);
        $matches = $suppliers->filter(function (Supplier $supplier) use ($haystack) {
            $name = trim((string) preg_replace('/\b(spa|s a|sa|ltda|limitada|eirl|e i r l)\b/', '', $this->normalize($supplier->name)));
            $email = $this->normalize((string) $supplier->email);

            return (mb_strlen($name) >= 3 && str_contains($haystack, $name)) || ($email !== '' && str_contains($haystack, $email));
        });

        return $matches->count() === 1 ? $matches->first()->id : null;
    }

    /** El último «total» que no sea subtotal ni neto: los documentos lo ponen al final. */
    private function total(array $lines): ?int
    {
        $total = null;

        foreach ($lines as $line) {
            $normalized = $this->normalize($line);

            if (preg_match('/\btotal\b/', $normalized) && ! preg_match('/\b(sub ?total|neto|items?|unidades)\b/', $normalized)) {
                $amounts = $this->amounts($line);
                $total = $amounts === [] ? $total : end($amounts);
            }
        }

        return $total;
    }

    /** @param  array<int, int>  $used */
    private function bestLine(string $name, array $lines, array $used): ?int
    {
        $words = array_values(array_filter(explode(' ', $this->normalize($name)), fn (string $w) => mb_strlen($w) > 1));

        if ($words === []) {
            return null;
        }

        $best = null;
        $bestScore = 0.0;
        $tied = false;

        foreach ($lines as $index => $line) {
            if (in_array($index, $used, true)) {
                continue;
            }

            $tokens = explode(' ', $this->normalize($line));
            $score = count(array_intersect($words, $tokens)) / count($words);

            if ($score > $bestScore) {
                [$best, $bestScore, $tied] = [$index, $score, false];
            } elseif ($score === $bestScore) {
                $tied = true;
            }
        }

        // Con dos líneas igual de parecidas no se elige.
        return $bestScore >= self::MIN_MATCH && ! $tied ? $best : null;
    }

    /**
     * Precio de una fila de la tabla: si trae cantidad, precio y total deben cuadrar; sin total (o
     * sin cantidad) vale el precio de su columna.
     */
    private function rowPrice(OcrRow $row): ?int
    {
        $price = $row->quantity !== null && $row->total !== null ? $row->unitPrice() : ($row->unitPrice() ?? $row->price());

        return $price ? (int) round($price) : null;
    }

    private function unitPrice(string $line, int $quantity): ?int
    {
        $amounts = $this->amounts($line);

        // Precio y subtotal en la misma línea: es el que multiplicado por la cantidad da el otro.
        foreach ($amounts as $i => $price) {
            foreach ($amounts as $j => $subtotal) {
                if ($i !== $j && $price * $quantity === $subtotal) {
                    return $price;
                }
            }
        }

        return count($amounts) === 1 ? $amounts[0] : null;
    }

    /**
     * Montos en pesos: con `$` o con separador de miles (los números sueltos pueden ser medidas o
     * cantidades).
     *
     * @return list<int>
     */
    private function amounts(string $line): array
    {
        preg_match_all('/\$\s*(\d{1,3}(?:\.\d{3})+|\d+)|(?<![\d.,])(\d{1,3}(?:\.\d{3})+)(?![\d.,]*\d)/', $line, $matches, PREG_SET_ORDER);

        return array_map(fn (array $m) => (int) str_replace('.', '', ($m[1] ?? '') !== '' ? $m[1] : $m[2]), $matches);
    }

    private function date(string $text): ?string
    {
        if (preg_match('/\b(\d{1,2})[\/\-](\d{1,2})[\/\-](20\d{2})\b/', $text, $m)) {
            [$day, $month, $year] = [(int) $m[1], (int) $m[2], (int) $m[3]];
        } elseif (preg_match('/\b(\d{1,2}) de ('.implode('|', self::MONTHS).') (?:de |del )?(20\d{2})/iu', $text, $m)) {
            [$day, $month, $year] = [(int) $m[1], array_search(mb_strtolower($m[2]), self::MONTHS, true) + 1, (int) $m[3]];
        } else {
            return null;
        }

        if (! checkdate($month, $day, $year)) {
            return null;
        }

        $date = sprintf('%04d-%02d-%02d', $year, $month, $day);

        return $date <= now()->toDateString() ? $date : null;
    }

    private function normalize(string $text): string
    {
        return Str::of($text)->ascii()->lower()->replaceMatches('/[^a-z0-9@]+/', ' ')->squish()->value();
    }
}
