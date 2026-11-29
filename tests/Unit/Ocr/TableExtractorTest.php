<?php

namespace Tests\Unit\Ocr;

use App\Services\Ocr\OcrLayout;
use App\Services\Ocr\OcrTable;
use App\Services\Ocr\TableExtractor;
use PHPUnit\Framework\TestCase;
use Tests\Concerns\FakesOcrTsv;

class TableExtractorTest extends TestCase
{
    use FakesOcrTsv;

    private function table(string $text): ?OcrTable
    {
        return OcrLayout::fromOutput($this->ocrTsv($text))->table;
    }

    /** @return list<array{0: string, 1: int, 2: float}> */
    private function items(?OcrTable $table): array
    {
        return array_map(fn (array $i) => [$i['name'], $i['quantity'], $i['unit_price']], $table?->items() ?? []);
    }

    public function test_real_tesseract_output_with_code_discount_and_two_line_description(): void
    {
        $table = OcrLayout::fromOutput(file_get_contents(__DIR__.'/../../fixtures/ocr/factura-tesseract.tsv'))->table;
        $items = $this->items($table);

        $this->assertCount(3, $items);
        // La descripción del osciloscopio queda arriba y abajo de los números; Tesseract la lee mal, pero entera.
        $this->assertStringEndsWith('2 canales con sondas', $items[0][0]);
        $this->assertSame([5, 250000.0], [$items[0][1], $items[0][2]]);
        // 4 × 180.000 − 20.000 = 700.000: precio efectivo.
        $this->assertSame(['Generador de Funciones 25MHz', 4, 175000.0], $items[1]);
        $this->assertSame(['Cable HDMI 2m', 10, 3990.0], $items[2]);
    }

    public function test_real_pdftotext_output(): void
    {
        $items = $this->items(OcrLayout::fromOutput(file_get_contents(__DIR__.'/../../fixtures/ocr/factura-pdftotext.tsv'))->table);

        $this->assertSame([
            ['Osciloscopio Digital 100MHz 2 canales con sondas', 5, 250000.0],
            ['Generador de Funciones 25MHz', 4, 175000.0],
            ['Cable HDMI 2m', 10, 3990.0],
        ], $items);
    }

    public function test_header_synonyms_item_number_and_percent_discount(): void
    {
        $table = $this->table(<<<'TXT'
        Item   Descripción          Cant.    P. Unit.    Desc.     Valor
        1      Mouse óptico USB       3       5.990       10%     16.173
        2      Teclado                2      12.000         0     24.000
        Neto                                                      40.173
        TXT);

        $this->assertSame([['Mouse óptico USB', 3, 5391.0], ['Teclado', 2, 12000.0]], $this->items($table));
    }

    public function test_description_below_the_numbers_and_ocr_confusions(): void
    {
        $table = $this->table(<<<'TXT'
        Cant     Código     Detalle              Precio      Total
        2,00     1001                            1O.OOO      2O.000
                            Cable UTP cat6
        l        1002       Patch panel 24p      $45.000     $45.000
        TOTAL                                                65.000
        5        1003       Fuera de la tabla     1.000       5.000
        TXT);

        $this->assertSame([['Cable UTP cat6', 2, 10000.0], ['Patch panel 24p', 1, 45000.0]], $this->items($table));
    }

    public function test_rows_that_do_not_add_up_are_dropped(): void
    {
        $table = $this->table(<<<'TXT'
        Descripcion        Cantidad     Precio Unitario     Total
        Switch 24p            2              85.000        170.000
        Rack 9U               1              99.000        199.000
        TXT);

        $this->assertCount(2, $table->rows);
        $this->assertSame([['Switch 24p', 2, 85000.0]], $this->items($table));
    }

    public function test_without_a_full_header_there_is_no_table(): void
    {
        $this->assertNull($this->table("Osciloscopio Digital   5   250.000   1.250.000\nNeto   1.250.000"));
        $this->assertNull($this->table("Descripcion   Cant   Precio\nCable   2   3.500"));
    }

    public function test_amount_and_quantity_formats(): void
    {
        $this->assertSame(180000.0, TableExtractor::amount('$ 180.000'));
        $this->assertSame(3990.0, TableExtractor::amount('3.990,00'));
        $this->assertSame(1250000.0, TableExtractor::amount('1,250,000'));
        $this->assertSame(450.0, TableExtractor::amount('45O'));
        $this->assertNull(TableExtractor::amount('12.5'));
        $this->assertNull(TableExtractor::amount('consultar'));
        $this->assertSame(2, TableExtractor::quantity('2,00'));
        $this->assertSame(10, TableExtractor::quantity('1O'));
        $this->assertNull(TableExtractor::quantity('2,5'));
    }
}
