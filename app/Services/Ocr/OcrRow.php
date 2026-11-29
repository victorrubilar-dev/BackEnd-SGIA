<?php

namespace App\Services\Ocr;

/**
 * Una fila de la tabla de ítems con sus celdas ya convertidas a número. Puede haber varios precios
 * candidatos (columnas de precio con y sin impuesto, o una columna de encabezado ilegible): vale el
 * que cuadra con la cantidad y el total.
 */
final readonly class OcrRow
{
    /**
     * @param  list<float>  $prices  montos en columnas de precio, en orden.
     * @param  list<float>  $otherAmounts  montos en columnas sin encabezado reconocido.
     */
    public function __construct(
        public string $description,
        public ?int $quantity,
        public array $prices,
        public ?float $total,
        public ?float $discount = null,
        public ?float $discountPercent = null,
        public array $otherAmounts = [],
    ) {}

    public function price(): ?float
    {
        return $this->prices[0] ?? null;
    }

    /**
     * Cantidad y precio unitario si la fila cuadra: cantidad × precio − descuento ≈ total (±1 peso).
     * Con descuento el precio es el efectivo (total ÷ cantidad), para que la suma sea lo facturado.
     * Si la cantidad no se lee pero (total + descuento) ÷ precio es entero, esa es la cantidad
     * (docs/plan-pruebas-ocr.md).
     *
     * @return array{quantity: int, unit_price: float}|null
     */
    public function resolve(): ?array
    {
        if ($this->total === null || $this->total <= 0) {
            return null;
        }

        if ($this->quantity) {
            foreach ([...$this->prices, ...$this->otherAmounts] as $price) {
                $gross = $this->quantity * $price;
                $discount = $this->discountPercent !== null ? $gross * $this->discountPercent / 100 : ($this->discount ?? 0.0);

                if ($price > 0 && abs($gross - $discount - $this->total) <= 1) {
                    return [
                        'quantity' => $this->quantity,
                        'unit_price' => $discount > 0 ? round($this->total / $this->quantity, 2) : $price,
                    ];
                }
            }

            return null;
        }

        // Cantidad ilegible (Tesseract omite cifras sueltas): (total + descuento) ÷ precio, si es entero.
        if (! $this->discountPercent) {
            $discount = $this->discount ?? 0.0;

            foreach ($this->prices as $price) {
                $ratio = $price > 0 ? ($this->total + $discount) / $price : 0;

                if ($ratio >= 1 && $ratio <= 10000 && abs($ratio - round($ratio)) < 1e-6) {
                    $quantity = (int) round($ratio);

                    return ['quantity' => $quantity, 'unit_price' => $discount > 0 ? round($this->total / $quantity, 2) : $price];
                }
            }
        }

        return null;
    }

    /** Precio unitario de `resolve()`. */
    public function unitPrice(): ?float
    {
        return $this->resolve()['unit_price'] ?? null;
    }
}
