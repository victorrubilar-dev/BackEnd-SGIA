<?php

namespace App\Services\Ocr;

/** Una palabra leída con su caja en la página (píxeles en Tesseract, puntos en pdftotext). */
final readonly class OcrWord
{
    public function __construct(
        public string $text,
        public float $left,
        public float $top,
        public float $width,
        public float $height,
        public int $page = 1,
    ) {}

    public function right(): float
    {
        return $this->left + $this->width;
    }

    public function centerX(): float
    {
        return $this->left + $this->width / 2;
    }

    public function centerY(): float
    {
        return $this->top + $this->height / 2;
    }
}
