<?php

namespace App\Services;

use App\Models\PurchaseRequest;
use App\Services\Ocr\OcrTable;
use Illuminate\Http\UploadedFile;
use RuntimeException;

/**
 * Lee una OC de INACAP antes de subirla: su N° (`IP8344`, `IPN614947`) y si trae al proveedor y los
 * productos de la cotización elegida, para no ligar la OC de otra compra. Ante la duda no adivina.
 */
class OrderReader
{
    public function __construct(
        private readonly InvoiceOcrService $ocr,
        private readonly QuotationReader $quotations,
        private readonly SupplierDetector $suppliers,
    ) {}

    /**
     * @return array{order_number: string|null, readable: bool, supplier: array{expected: string|null, detected: string|null, matches: bool|null}, items: list<array{purchase_request_item_id: int, product_name: string, detected_name: string|null}>, matches: bool}
     */
    public function scan(PurchaseRequest $request, UploadedFile $file): array
    {
        try {
            $layout = $this->ocr->readLayout($file);
            [$text, $table] = [$layout->text, $layout->table];
        } catch (RuntimeException $e) {
            report($e);
            [$text, $table] = ['', null];
        }

        return $this->compare($request, $text, $table);
    }

    public function compare(PurchaseRequest $request, string $text, ?OcrTable $table = null): array
    {
        $request->loadMissing(['items.product:id,name', 'selectedQuotation.items', 'selectedQuotation.supplier']);
        $quotation = $request->selectedQuotation;
        // Solo lo cotizado entra a la OC.
        $quoted = $quotation?->items->pluck('purchase_request_item_id')->all() ?? [];
        $items = $request->items->filter(fn ($item) => in_array($item->id, $quoted, true))->values();
        $located = trim($text) === '' ? [] : $this->quotations->locate($text, $items, $table);

        $detected = trim($text) === '' ? null : $this->suppliers->detect($text);
        $supplierMatches = $detected === null || $quotation === null ? null : $detected->id === $quotation->supplier_id;

        $rows = $items->map(fn ($item) => [
            'purchase_request_item_id' => $item->id,
            'product_name' => $item->product->name,
            'detected_name' => $located[$item->id] ?? null,
        ])->all();

        return [
            'order_number' => $this->orderNumber($text),
            'readable' => trim($text) !== '',
            'supplier' => [
                'expected' => $quotation?->supplier?->name,
                'detected' => $detected?->name,
                'matches' => $supplierMatches,
            ],
            'items' => $rows,
            'matches' => $supplierMatches === true && $rows !== [] && collect($rows)->every(fn ($r) => $r['detected_name'] !== null),
        ];
    }

    public function orderNumber(string $text): ?string
    {
        // El OCR suele leer la «I» inicial como «1».
        if (! preg_match('/ORDEN\s+DE\s+COMPRA\s*:?\s*(?:N[°º.]?\s*)?([1I]P[A-Z]?\d{3,})\b/iu', $text, $m)) {
            return null;
        }

        return 'I'.strtoupper(substr($m[1], 1));
    }
}
