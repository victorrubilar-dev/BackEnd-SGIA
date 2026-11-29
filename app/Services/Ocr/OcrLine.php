<?php

namespace App\Services\Ocr;

/** Un renglón visual: palabras de la misma página que se solapan en vertical, ordenadas por `left`. */
final class OcrLine
{
    /** @param  list<OcrWord>  $words */
    public function __construct(public readonly int $page, public array $words) {}

    public function centerY(): float
    {
        return array_sum(array_map(fn (OcrWord $w) => $w->centerY(), $this->words)) / count($this->words);
    }

    public function height(): float
    {
        return LayoutBuilder::median(array_map(fn (OcrWord $w) => $w->height, $this->words));
    }

    public function plainText(): string
    {
        return implode(' ', array_map(fn (OcrWord $w) => $w->text, $this->words));
    }
}
