<?php

namespace Tests\Unit\Ocr;

use App\Services\Ocr\OcrRow;
use PHPUnit\Framework\TestCase;

class OcrRowTest extends TestCase
{
    public function test_the_price_that_adds_up_wins(): void
    {
        $row = new OcrRow('Válvula', 1, [2844695.0, 2390500.0], 2390500.0);

        $this->assertSame(['quantity' => 1, 'unit_price' => 2390500.0], $row->resolve());
    }

    public function test_an_amount_under_an_unreadable_header_can_be_the_price(): void
    {
        $this->assertSame(['quantity' => 2, 'unit_price' => 12370.0], (new OcrRow('Cartón', 2, [], 24740.0, otherAmounts: [12370.0]))->resolve());
    }

    public function test_quantity_inferred_only_from_an_exact_ratio(): void
    {
        $this->assertSame(['quantity' => 50, 'unit_price' => 4632.0], (new OcrRow('Guantes', null, [4632.0], 231600.0))->resolve());
        $this->assertNull((new OcrRow('Guantes', null, [4632.0], 231601.0))->resolve());
        $this->assertNull((new OcrRow('Guantes', null, [], 231600.0, otherAmounts: [4632.0]))->resolve(), 'sin columna de precio no se deduce');
        $this->assertSame(['quantity' => 4, 'unit_price' => 175000.0], (new OcrRow('Generador', null, [180000.0], 700000.0, discount: 20000.0))->resolve(), '(700.000 + 20.000) ÷ 180.000');
        $this->assertNull((new OcrRow('Generador', null, [180000.0], 648000.0, discountPercent: 10.0))->resolve(), 'con descuento porcentual no se deduce');
    }

    public function test_without_total_or_with_mismatch_there_is_nothing(): void
    {
        $this->assertNull((new OcrRow('Rack', 1, [99000.0], null))->resolve());
        $this->assertNull((new OcrRow('Rack', 1, [99000.0], 199000.0))->resolve());
    }
}
