<?php

namespace App\Services\Ocr;

/** Una fila de la tabla de ítems con sus celdas ya convertidas a número. */
final readonly class OcrRow
{
    public function __construct(
        public string $description,
        public ?int $quantity,
        public ?float $price,
        public ?float $total,
        public ?float $discount = null,
        public ?float $discountPercent = null,
    ) {}

    /**
     * Precio unitario si la fila cuadra: cantidad × precio − descuento ≈ total (±1 peso). Con
     * descuento se devuelve el precio efectivo (total / cantidad) para que la suma sea lo facturado.
     */
    public function unitPrice(): ?float
    {
        if (! $this->quantity || ! $this->price || $this->total === null) {
            return null;
        }

        $gross = $this->quantity * $this->price;
        $discount = $this->discountPercent !== null ? $gross * $this->discountPercent / 100 : ($this->discount ?? 0.0);

        if (abs($gross - $discount - $this->total) > 1) {
            return null;
        }

        return $discount > 0 ? round($this->total / $this->quantity, 2) : $this->price;
    }
}
