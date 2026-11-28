<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\PurchaseRequestItem;
use App\Models\Supplier;
use App\Services\QuotationReader;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Testing\File;
use Tests\Concerns\BuildsPurchaseRequests;
use Tests\TestCase;

/** Lectura de cotizaciones sin formato unificado (docs/cotizaciones-lectura-comparacion.md). */
class QuotationScanTest extends TestCase
{
    use BuildsPurchaseRequests, DatabaseTransactions;

    private function item(int $id, string $name, int $quantity): PurchaseRequestItem
    {
        $item = new PurchaseRequestItem(['quantity' => $quantity]);
        $item->id = $id;
        $item->setRelation('product', new Product(['name' => $name]));

        return $item;
    }

    public function test_reads_supplier_prices_total_and_date_without_guessing(): void
    {
        $supplier = new Supplier(['name' => 'Redes del Sur SpA', 'email' => 'ventas@redessur.cl']);
        $supplier->id = 7;
        $text = <<<'TXT'
        REDES DEL SUR LTDA.                      Temuco, 12/03/2026
        2   Switch 24 puertos gigabit        $ 85.000      $ 170.000
        10  Cable UTP cat6 5 m                   3.500        35.000
        1   Rack mural 9U              consultar
        Subtotal                                          $ 205.000
        TOTAL                                             $ 243.950
        TXT;

        $result = app(QuotationReader::class)->parse($text, collect([
            $this->item(1, 'Switch 24 puertos gigabit', 2),
            $this->item(2, 'Cable UTP Cat6 5 m', 10),
            $this->item(3, 'Rack mural 9U', 1),
            $this->item(4, 'Patch panel', 1),
        ]), collect([$supplier]));

        $this->assertSame(7, $result['supplier_id']);
        $this->assertSame(243950, $result['total']);
        $this->assertSame('2026-03-12', $result['received_at']);
        $this->assertSame([1 => 85000, 2 => 3500], array_column($result['items'], 'unit_price', 'purchase_request_item_id'));
        $this->assertContains('No quedó claro el precio de «Rack mural 9U».', $result['warnings']);
        $this->assertContains('No se encontró «Patch panel».', $result['warnings']);
    }

    public function test_endpoint_does_not_persist_and_explains_unreadable_formats(): void
    {
        $this->setUpPurchaseFlow();
        [$request] = $this->sentRequest(3);

        $this->post("/api/purchase-requests/{$request->id}/quotations/scan", ['file' => File::fake()->create('c.docx', 20)], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('supplier_id', null)
            ->assertJsonPath('warnings.0', 'Word y Excel no se leen automáticamente: ingresa los datos a mano.');

        $this->assertSame(0, $request->quotations()->count());
    }
}
