<?php

namespace Tests\Feature;

use App\Models\AnnualBudget;
use App\Models\InvoiceIntake;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsProductPayload;
use Tests\TestCase;

/** Facturas de compras anteriores (docs/facturas-anteriores.md). */
class HistoricalInvoiceTest extends TestCase
{
    use BuildsProductPayload;
    use DatabaseTransactions;

    private AnnualBudget $budget;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Sanctum::actingAs(User::factory()->create(['role' => User::ROLE_DIRECTOR, 'is_active' => true]));
        $this->budget = AnnualBudget::factory()->create(['initial_amount' => 1000, 'available_amount' => 1000]);
    }

    private function draft(): InvoiceIntake
    {
        return InvoiceIntake::factory()->create([
            'annual_budget_id' => $this->budget->id,
            'pdf_path' => UploadedFile::fake()->create('f.pdf', 10, 'application/pdf')->store('invoice-intakes', 'local'),
        ]);
    }

    public function test_confirms_without_spending_budget_and_cancel_reverts_only_stocked_items(): void
    {
        $stocked = Product::factory()->supply()->create(['quantity' => 3, 'stock_minimo' => 1]);
        $archived = Product::factory()->supply()->create(['quantity' => 5, 'stock_minimo' => 1]);
        $equipment = Product::factory()->create(array_merge($this->unitPayload(), ['quantity' => 0]));
        $intake = $this->draft();

        // El total (muy sobre el presupuesto) y el equipo sin cajón no importan: no descuenta ni crea unidades.
        $this->postJson("/api/invoice-intakes/{$intake->id}/confirm", [
            'document_number' => 'ANT-1',
            'historical' => true,
            'historical_reason' => 'Compra del año pasado',
            'items' => [
                ['product_id' => $stocked->id, 'quantity' => 10, 'unit_price' => 5000, 'add_to_stock' => true],
                ['product_id' => $archived->id, 'quantity' => 7, 'unit_price' => 5000],
                ['product_id' => $equipment->id, 'quantity' => 2, 'unit_price' => 5000, 'add_to_stock' => false],
            ],
        ])->assertOk()
            ->assertJsonPath('data.is_historical', true)
            ->assertJsonPath('data.annual_budget_id', null)
            ->assertJsonPath('data.items.1.add_to_stock', false);

        $this->assertEquals(1000, $this->budget->fresh()->available_amount);
        $this->assertSame([13, 5, 0], [$stocked->fresh()->quantity, $archived->fresh()->quantity, $equipment->units()->count()]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'invoice_intake.historical']);

        $this->postJson("/api/invoice-intakes/{$intake->id}/cancel", ['reason' => 'Factura duplicada'])->assertOk();

        $this->assertSame([3, 5], [$stocked->fresh()->quantity, $archived->fresh()->quantity]);
        $this->assertEquals(1000, $this->budget->fresh()->available_amount);
    }

    public function test_requires_reason_and_rejects_budget_or_order(): void
    {
        $product = Product::factory()->supply()->create();

        $this->postJson("/api/invoice-intakes/{$this->draft()->id}/confirm", [
            'document_number' => 'ANT-2',
            'historical' => true,
            'annual_budget_id' => $this->budget->id,
            'items' => [['product_id' => $product->id, 'quantity' => 1, 'unit_price' => 1]],
        ])->assertStatus(422)->assertJsonValidationErrors(['historical_reason', 'annual_budget_id']);
    }
}
