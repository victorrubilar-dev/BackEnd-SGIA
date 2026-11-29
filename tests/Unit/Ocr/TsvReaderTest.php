<?php

namespace Tests\Unit\Ocr;

use App\Services\Ocr\TsvReader;
use PHPUnit\Framework\TestCase;

class TsvReaderTest extends TestCase
{
    public function test_reads_tesseract_words_and_skips_non_word_levels(): void
    {
        $words = TsvReader::parse(file_get_contents(__DIR__.'/../../fixtures/ocr/factura-tesseract.tsv'));

        $this->assertNotEmpty($words);
        $this->assertSame('R.U.T.:', $words[2]->text);
        $this->assertEqualsWithDelta(1904.0, $words[2]->left, 0.01);
        $this->assertSame(1, $words[2]->page);
    }

    public function test_reads_pdftotext_words_without_page_flow_and_line_markers(): void
    {
        $words = TsvReader::parse(file_get_contents(__DIR__.'/../../fixtures/ocr/factura-pdftotext.tsv'));
        $texts = array_map(fn ($w) => $w->text, $words);

        $this->assertSame(['R.U.T.:', '76.123.456-7', 'Comercial'], array_slice($texts, 0, 3));
        $this->assertEmpty(array_filter($texts, fn ($t) => str_starts_with($t, '###')));
        $this->assertEqualsWithDelta(456.47, $words[0]->left, 0.001);
    }

    public function test_plain_text_is_not_tsv(): void
    {
        $this->assertNull(TsvReader::parse("FACTURA ELECTRONICA N° 4521\nNeto 1.000"));
        $this->assertNull(TsvReader::parse(''));
    }
}
