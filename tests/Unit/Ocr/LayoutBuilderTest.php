<?php

namespace Tests\Unit\Ocr;

use App\Services\Ocr\LayoutBuilder;
use App\Services\Ocr\OcrWord;
use App\Services\Ocr\TsvReader;
use PHPUnit\Framework\TestCase;

class LayoutBuilderTest extends TestCase
{
    public function test_groups_words_by_vertical_overlap_even_across_tesseract_blocks(): void
    {
        // La misma fila en dos bloques de Tesseract, con 3 px de diferencia de altura.
        $lines = LayoutBuilder::lines([
            new OcrWord('1.250.000', 900, 103, 90, 20),
            new OcrWord('Osciloscopio', 100, 100, 120, 20),
            new OcrWord('5', 500, 101, 10, 20),
            new OcrWord('Neto', 100, 160, 40, 20),
        ]);

        $this->assertCount(2, $lines);
        $this->assertSame('Osciloscopio 5 1.250.000', $lines[0]->plainText());
        $this->assertSame('Neto', $lines[1]->plainText());
    }

    public function test_drops_tiny_marks_without_letters_or_digits(): void
    {
        $lines = LayoutBuilder::lines([
            new OcrWord('Comercial', 100, 100, 90, 26),
            new OcrWord(',', 150, 118, 6, 5),
            new OcrWord('ElectroChile', 200, 100, 120, 26),
        ]);

        $this->assertSame('Comercial ElectroChile', $lines[0]->plainText());
    }

    public function test_text_keeps_columns_apart_and_phrases_together(): void
    {
        $text = LayoutBuilder::text(LayoutBuilder::lines(TsvReader::parse(file_get_contents(__DIR__.'/../../fixtures/ocr/factura-pdftotext.tsv'))));
        $lines = explode("\n", $text);

        // pdftotext entrega el recuadro del RUT antes que el emisor: el orden visual lo corrige.
        $this->assertSame('R.U.T.: 76.123.456-7', $lines[0]);
        $this->assertSame('Comercial ElectroChile S.A.', $lines[1]);
        $this->assertMatchesRegularExpression('/^GEN-25\s{2,}Generador de Funciones 25MHz\s{2,}4\s{2,}\$180\.000\s{2,}20\.000\s{2,}\$700\.000$/', $lines[12]);
    }

    public function test_pages_are_kept_in_order(): void
    {
        $lines = LayoutBuilder::lines([new OcrWord('segunda', 0, 0, 70, 20, 2), new OcrWord('primera', 0, 500, 70, 20, 1)]);

        $this->assertSame(['primera', 'segunda'], array_map(fn ($l) => $l->plainText(), $lines));
    }
}
