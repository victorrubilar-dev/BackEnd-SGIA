<?php

namespace App\Services\Ocr;

/** Tabla de ítems reconocida por su fila de encabezados. */
final readonly class OcrTable
{
    /** @param  list<OcrRow>  $rows */
    public function __construct(public array $rows) {}

    /**
     * Filas que cuadran, en el formato de `InvoiceOcrService`.
     *
     * @return list<array{name: string, quantity: int, unit_price: float, area: null}>
     */
    public function items(): array
    {
        $items = [];

        foreach ($this->rows as $row) {
            $price = $row->unitPrice();

            if ($price !== null && $row->description !== '') {
                $items[] = ['name' => $row->description, 'quantity' => (int) $row->quantity, 'unit_price' => $price, 'area' => null];
            }
        }

        return $items;
    }
}
