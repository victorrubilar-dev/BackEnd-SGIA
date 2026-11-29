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

    public function test_stacked_header_and_two_price_columns(): void
    {
        // «Precio / Unitario» apilados; el precio con impuesto no cuadra con el monto, el neto sí.
        $table = $this->table(<<<'TXT'
                                           Precio
        Linea   Articulo                   Unitario    Cantidad   UM       P.UNIT.(C/IMP.)   MONTO
        1       TARJETA DE RED              95.000      1         UNIDAD   113.050           95.000
        TXT);

        $this->assertSame([['TARJETA DE RED', 1, 95000.0]], $this->items($table));
    }

    public function test_misread_header_words_and_quantity_inferred_from_total(): void
    {
        // Tesseract lee «santidad» y «Proco»; la cantidad está tapada por un ticket.
        $table = $this->table(<<<'TXT'
        Codigo   Descripcion            santidad   Proco     Valor
        A-1      Carton corrugado         ~~       12.370    24.740
        TXT);

        $this->assertSame([['Carton corrugado', 2, 12370.0]], $this->items($table));
    }

    public function test_description_spanning_columns_without_product_code(): void
    {
        $table = $this->table(<<<'TXT'
        Cant  /Codigo  /Descripcion          /Precio  /Total
        20    278440                          1.190   23.800
        PILA DURACELL AAA ALKALINA            2400
        30    1-OF450                         1.200   36.000
        PILA DURACELL AA TIRA X 12
        TXT);

        $this->assertSame([
            ['PILA DURACELL AAA ALKALINA 2400', 20, 1190.0],
            ['PILA DURACELL AA TIRA X 12', 30, 1200.0],
        ], $this->items($table));
    }

    public function test_glued_quantity_and_stop_at_references(): void
    {
        $table = $this->table(<<<'TXT'
        Cantidad   Descripcion                      P.Unitario     Total
        50,00GUANTES DE SEGURIDAD                     4.632,00     231.600
        20,00GAFAS RAPTOR                               620,00      12.400
        Referencias:
        1          Orden de compra                      1.000       1.000
        TXT);

        $this->assertSame([['GUANTES DE SEGURIDAD', 50, 4632.0], ['GAFAS RAPTOR', 20, 620.0]], $this->items($table));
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
