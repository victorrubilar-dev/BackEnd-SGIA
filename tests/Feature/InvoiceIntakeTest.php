<?php

namespace Tests\Feature;

use App\Models\AnnualBudget;
use App\Models\AuditLog;
use App\Models\Cajon;
use App\Models\Career;
use App\Models\EquipmentUnit;
use App\Models\InvoiceIntake;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\PurchaseItem;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsProductPayload;
use Tests\Concerns\CreatesPurchases;
use Tests\TestCase;

class InvoiceIntakeTest extends TestCase
{
    use BuildsProductPayload;
    use CreatesPurchases;
    use DatabaseTransactions;

    private const INVOICE_TEXT = <<<'TXT'
Comercial ElectroChile S.A.            R.U.T.: 76.123.456-7
FACTURA ELECTRONICA N° 4521

Descripcion                     Cant      Precio        Total
Osciloscopio Digital 100MHz        5     250.000    1.250.000
TXT;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->admin = User::factory()->create(['role' => User::ROLE_DIRECTOR, 'is_active' => true]);
    }

    private function user(string $role): User
    {
        return User::factory()->create(['role' => $role, 'is_active' => true]);
    }

    private function draft(?AnnualBudget $budget = null): InvoiceIntake
    {
        return InvoiceIntake::factory()->create([
            'annual_budget_id' => ($budget ?? AnnualBudget::factory()->create())->id,
            'pdf_path' => UploadedFile::fake()->create('f.pdf', 10, 'application/pdf')->store('invoice-intakes', 'local'),
        ]);
    }

    public function test_upload_creates_draft_with_ocr_payload_and_private_file(): void
    {
        Process::fake(['*pdftotext*' => Process::result(self::INVOICE_TEXT)]);
        $budget = AnnualBudget::factory()->create();
        Sanctum::actingAs($this->admin);

        $response = $this->postJson('/api/invoice-intakes', [
            'file' => UploadedFile::fake()->create('factura.pdf', 100, 'application/pdf'),
            'annual_budget_id' => $budget->id,
        ])->assertCreated()
            ->assertJsonPath('data.status', 'borrador')
            ->assertJsonPath('data.document_number', '4521')
            ->assertJsonPath('data.raw_ocr_payload.items.0.name', 'Osciloscopio Digital 100MHz')
            ->assertJsonPath('data.has_file', true);

        $intake = InvoiceIntake::findOrFail($response->json('data.id'));
        Storage::disk('local')->assertExists($intake->pdf_path);
        $this->assertSame($this->admin->id, $intake->user_id);
        $this->assertSame(0, $intake->items()->count());
    }

    public function test_upload_presets_the_only_open_purchase_of_the_detected_supplier(): void
    {
        $supplier = Supplier::factory()->create(['name' => 'Comercial ElectroChile S.A.', 'rut' => '76.123.456-7']);
        $a = Product::factory()->supply()->create();
        $purchase = $this->purchaseFor([[$a, 5]], ['supplier_id' => $supplier->id]);
        $this->purchaseFor([[$a, 5]]); // otro proveedor: no cuenta
        Process::fake(['*pdftotext*' => Process::result(self::INVOICE_TEXT)]);
        Sanctum::actingAs($this->admin);

        $this->postJson('/api/invoice-intakes', ['file' => UploadedFile::fake()->create('factura.pdf', 100, 'application/pdf')])
            ->assertCreated()
            ->assertJsonPath('data.purchase_id', $purchase->id)
            ->assertJsonPath('data.annual_budget_id', $purchase->annual_budget_id)
            ->assertJsonPath('data.raw_ocr_payload.purchase_detected', true);
    }

    public function test_upload_does_not_preset_a_purchase_when_the_supplier_has_several_or_the_invoice_is_direct(): void
    {
        $supplier = Supplier::factory()->create(['name' => 'Comercial ElectroChile S.A.', 'rut' => '76.123.456-7']);
        $a = Product::factory()->supply()->create();
        $one = $this->purchaseFor([[$a, 5]], ['supplier_id' => $supplier->id]);
        Process::fake(['*pdftotext*' => Process::result(self::INVOICE_TEXT)]);
        Sanctum::actingAs($this->admin);

        $this->post('/api/invoice-intakes', [
            'file' => UploadedFile::fake()->create('factura.pdf', 100, 'application/pdf'),
            'annual_budget_id' => $one->annual_budget_id,
            'without_purchase' => true,
        ], ['Accept' => 'application/json'])->assertCreated()->assertJsonPath('data.purchase_id', null);

        $this->purchaseFor([[$a, 2]], ['supplier_id' => $supplier->id]);
        $this->postJson('/api/invoice-intakes', ['file' => UploadedFile::fake()->create('factura.pdf', 100, 'application/pdf')])
            ->assertCreated()->assertJsonPath('data.purchase_id', null);
    }

    public function test_upload_without_ocr_still_creates_empty_draft(): void
    {
        Process::fake(fn () => Process::result('', 'pdftotext: not found', 127));
        Sanctum::actingAs($this->admin);

        $this->postJson('/api/invoice-intakes', [
            'file' => UploadedFile::fake()->create('factura.pdf', 100, 'application/pdf'),
            'annual_budget_id' => AnnualBudget::factory()->create()->id,
        ])->assertCreated()->assertJsonPath('data.status', 'borrador');
    }

    public function test_upload_validation(): void
    {
        Sanctum::actingAs($this->admin);
        $budget = AnnualBudget::factory()->create();

        $this->postJson('/api/invoice-intakes', ['annual_budget_id' => $budget->id])
            ->assertStatus(422)->assertJsonValidationErrors('file');
        $this->postJson('/api/invoice-intakes', [
            'file' => UploadedFile::fake()->create('x.txt', 10, 'text/plain'),
            'annual_budget_id' => $budget->id,
        ])->assertStatus(422)->assertJsonValidationErrors('file');
        $this->postJson('/api/invoice-intakes', [
            'file' => UploadedFile::fake()->create('f.pdf', 10, 'application/pdf'),
            'annual_budget_id' => 999999,
        ])->assertStatus(422)->assertJsonValidationErrors('annual_budget_id');
    }

    public function test_confirm_deducts_budget_and_receives_stock(): void
    {
        $budget = AnnualBudget::factory()->create(['initial_amount' => 1000000, 'available_amount' => 1000000]);
        $intake = $this->draft($budget);
        $supply = Product::factory()->supply()->create(['quantity' => 3, 'stock_minimo' => 1]);
        $equipment = Product::factory()->create(array_merge($this->unitPayload(), ['quantity' => 0]));
        $cajon = Cajon::factory()->create();
        Sanctum::actingAs($this->admin);

        $this->postJson("/api/invoice-intakes/{$intake->id}/confirm", [
            'document_number' => 'F-100',
            'items' => [
                ['product_id' => $supply->id, 'quantity' => 10, 'unit_price' => 1500, 'detected_name' => 'Cable'],
                ['product_id' => $equipment->id, 'quantity' => 2, 'unit_price' => 250000, 'cajon_id' => $cajon->id],
            ],
        ])->assertOk()
            ->assertJsonPath('data.status', 'confirmado')
            ->assertJsonPath('data.total_deducted', '515000.00')
            ->assertJsonCount(2, 'data.items');

        $this->assertSame('485000.00', $budget->fresh()->available_amount);
        $this->assertSame(13, $supply->fresh()->quantity);
        $this->assertSame(2, EquipmentUnit::where('product_id', $equipment->id)->count());
        $this->assertSame(2, $equipment->fresh()->quantity);
        $this->assertDatabaseHas('invoice_intake_items', ['invoice_intake_id' => $intake->id, 'product_id' => $supply->id, 'subtotal' => '15000.00']);
    }

    public function test_invoice_without_budget_or_purchase_uploads_confirms_and_cancels(): void
    {
        Process::fake(['*pdftotext*' => Process::result(self::INVOICE_TEXT)]);
        $supply = Product::factory()->supply()->create(['quantity' => 3, 'stock_minimo' => 1]);
        Sanctum::actingAs($this->admin);

        $id = $this->postJson('/api/invoice-intakes', [
            'file' => UploadedFile::fake()->create('factura.pdf', 100, 'application/pdf'),
        ])->assertCreated()
            ->assertJsonPath('data.annual_budget_id', null)
            ->assertJsonPath('data.annual_budget', null)
            ->json('data.id');

        $this->getJson("/api/invoice-intakes/$id")->assertJsonPath('data.needs_budget', true);

        // Sin carrera detectada ni presupuesto elegido no se puede confirmar.
        $payload = [
            'document_number' => 'F-200',
            'items' => [['product_id' => $supply->id, 'quantity' => 4, 'unit_price' => 1000]],
        ];
        $this->postJson("/api/invoice-intakes/$id/confirm", $payload)
            ->assertStatus(422)->assertJsonValidationErrors('annual_budget_id');
        $this->assertSame(3, $supply->fresh()->quantity);

        $budget = AnnualBudget::factory()->create(['initial_amount' => 100000, 'available_amount' => 100000]);
        $this->postJson("/api/invoice-intakes/$id/confirm", $payload + ['annual_budget_id' => $budget->id])
            ->assertOk()
            ->assertJsonPath('data.status', 'confirmado')
            ->assertJsonPath('data.annual_budget_id', $budget->id);
        $this->assertSame('96000.00', $budget->fresh()->available_amount);
        $this->assertSame(7, $supply->fresh()->quantity);

        $this->postJson("/api/invoice-intakes/$id/cancel", ['reason' => 'Factura duplicada'])->assertOk();
        $this->assertSame(3, $supply->fresh()->quantity);
    }

    public function test_budget_is_assigned_automatically_when_the_career_is_detected_in_the_document(): void
    {
        $career = Career::factory()->create(['name' => 'Ingeniería en Ciberseguridad', 'code' => 'IC']);
        $budget = AnnualBudget::factory()->create(['career_id' => $career->id, 'year' => now()->year, 'initial_amount' => 500000, 'available_amount' => 500000]);
        Process::fake(['*pdftotext*' => Process::result(self::INVOICE_TEXT."\nCarrera: Ingenieria en Ciberseguridad")]);
        $supply = Product::factory()->supply()->create(['quantity' => 3]);
        Sanctum::actingAs($this->admin);

        $id = $this->postJson('/api/invoice-intakes', [
            'file' => UploadedFile::fake()->create('factura.pdf', 100, 'application/pdf'),
        ])->assertCreated()
            ->assertJsonPath('data.annual_budget_id', $budget->id)
            ->assertJsonPath('data.detected_career_id', $career->id)
            ->assertJsonPath('data.needs_budget', false)
            ->json('data.id');

        $this->postJson("/api/invoice-intakes/$id/confirm", [
            'document_number' => 'F-300',
            'items' => [['product_id' => $supply->id, 'quantity' => 2, 'unit_price' => 1000]],
        ])->assertOk();
        $this->assertSame('498000.00', $budget->fresh()->available_amount);
    }

    public function test_detected_career_without_its_own_budget_uses_the_budget_of_its_area(): void
    {
        $owner = Career::factory()->create(['name' => 'Ingeniería en Informática', 'code' => 'XA', 'area' => Career::AREA_INFORMATICA]);
        Career::factory()->create(['name' => 'Ingeniería en Ciberseguridad', 'code' => 'XB', 'area' => Career::AREA_INFORMATICA]);
        $budget = AnnualBudget::factory()->create(['career_id' => $owner->id, 'year' => now()->year]);
        Process::fake(['*pdftotext*' => Process::result(self::INVOICE_TEXT."\nCarrera: Ingenieria en Ciberseguridad")]);
        Sanctum::actingAs($this->admin);

        $this->postJson('/api/invoice-intakes', [
            'file' => UploadedFile::fake()->create('factura.pdf', 100, 'application/pdf'),
        ])->assertCreated()->assertJsonPath('data.annual_budget_id', $budget->id);
    }

    public function test_ambiguous_or_missing_career_leaves_the_budget_to_be_chosen(): void
    {
        Career::factory()->create(['name' => 'Ingeniería en Ciberseguridad', 'code' => 'IC']);
        Career::factory()->create(['name' => 'Analista Programador', 'code' => 'AP']);
        Process::fake(['*pdftotext*' => Process::result(self::INVOICE_TEXT."\nIC y Analista Programador")]);
        Sanctum::actingAs($this->admin);

        $this->postJson('/api/invoice-intakes', [
            'file' => UploadedFile::fake()->create('factura.pdf', 100, 'application/pdf'),
        ])->assertCreated()
            ->assertJsonPath('data.annual_budget_id', null)
            ->assertJsonPath('data.detected_career_id', null)
            ->assertJsonPath('data.needs_budget', true);
    }

    public function test_confirm_fails_when_budget_is_insufficient_and_changes_nothing(): void
    {
        $budget = AnnualBudget::factory()->create(['initial_amount' => 1000, 'available_amount' => 1000]);
        $intake = $this->draft($budget);
        $supply = Product::factory()->supply()->create(['quantity' => 3]);
        Sanctum::actingAs($this->admin);

        $this->postJson("/api/invoice-intakes/{$intake->id}/confirm", [
            'document_number' => 'F-1',
            'items' => [['product_id' => $supply->id, 'quantity' => 10, 'unit_price' => 500]],
        ])->assertStatus(422)->assertJsonPath('code', 'over_budget');

        $this->assertSame('1000.00', $budget->fresh()->available_amount);
        $this->assertSame(3, $supply->fresh()->quantity);
        $this->assertSame('borrador', $intake->fresh()->status);
    }

    public function test_confirm_twice_is_rejected(): void
    {
        $intake = $this->draft();
        $supply = Product::factory()->supply()->create(['quantity' => 3]);
        $payload = ['document_number' => 'F-1', 'items' => [['product_id' => $supply->id, 'quantity' => 1, 'unit_price' => 10]]];
        Sanctum::actingAs($this->admin);

        $this->postJson("/api/invoice-intakes/{$intake->id}/confirm", $payload)->assertOk();
        $this->postJson("/api/invoice-intakes/{$intake->id}/confirm", $payload)->assertStatus(422)->assertJsonValidationErrors('status');
        $this->assertSame(4, $supply->fresh()->quantity);
    }

    public function test_confirm_validation_unknown_product_and_unit_without_cajon(): void
    {
        $intake = $this->draft();
        $equipment = Product::factory()->create($this->unitPayload());
        Sanctum::actingAs($this->admin);

        $this->postJson("/api/invoice-intakes/{$intake->id}/confirm", [
            'document_number' => 'F-1',
            'items' => [['product_id' => 999999, 'quantity' => 1, 'unit_price' => 10]],
        ])->assertStatus(422)->assertJsonValidationErrors('items.0.product_id');

        $this->postJson("/api/invoice-intakes/{$intake->id}/confirm", [
            'document_number' => 'F-1',
            'items' => [['product_id' => $equipment->id, 'quantity' => 1, 'unit_price' => 10]],
        ])->assertStatus(422)->assertJsonValidationErrors('items.0.cajon_id');

        $this->postJson("/api/invoice-intakes/{$intake->id}/confirm", ['document_number' => 'F-1', 'items' => []])
            ->assertStatus(422)->assertJsonValidationErrors('items');

        $this->assertSame('borrador', $intake->fresh()->status);
    }

    public function test_cancel_draft_and_second_cancel_is_rejected(): void
    {
        $intake = $this->draft();
        Sanctum::actingAs($this->admin);

        $this->postJson("/api/invoice-intakes/{$intake->id}/cancel")->assertStatus(422)->assertJsonValidationErrors('reason');
        $this->postJson("/api/invoice-intakes/{$intake->id}/cancel", ['reason' => 'abc'])->assertStatus(422)->assertJsonValidationErrors('reason');
        $this->assertSame('borrador', $intake->fresh()->status);

        $this->postJson("/api/invoice-intakes/{$intake->id}/cancel", ['reason' => '  Factura duplicada  '])->assertOk()
            ->assertJsonPath('data.status', 'anulado')
            ->assertJsonPath('data.cancellation_reason', 'Factura duplicada');
        $this->assertDatabaseHas('audit_logs', ['action' => 'invoice_intake.cancelled', 'auditable_id' => $intake->id]);
        $this->assertSame('Factura duplicada', AuditLog::where('action', 'invoice_intake.cancelled')->latest('id')->first()->new_values['cancellation_reason']);
        $this->postJson("/api/invoice-intakes/{$intake->id}/cancel", ['reason' => 'Factura duplicada'])->assertStatus(422);
    }

    public function test_list_filters_show_and_file_download(): void
    {
        $intake = $this->draft();
        $other = InvoiceIntake::factory()->create(['status' => InvoiceIntake::STATUS_CONFIRMED, 'annual_budget_id' => AnnualBudget::factory()->create()->id]);
        Sanctum::actingAs($this->admin);

        $ids = collect($this->getJson('/api/invoice-intakes?status=borrador')->assertOk()->json('data'))->pluck('id');
        $this->assertTrue($ids->contains($intake->id));
        $this->assertFalse($ids->contains($other->id));

        $this->getJson("/api/invoice-intakes?annual_budget_id={$other->annual_budget_id}")->assertJsonCount(1, 'data');
        $this->getJson("/api/invoice-intakes/{$intake->id}")->assertOk()->assertJsonPath('data.id', $intake->id);
        $this->get("/api/invoice-intakes/{$intake->id}/file", ['Accept' => 'application/json'])->assertOk();
        $this->getJson("/api/invoice-intakes/{$other->id}/file")->assertNotFound();
    }

    public function test_roles_are_enforced_and_area_director_operates(): void
    {
        $intake = $this->draft();
        $file = UploadedFile::fake()->create('f.pdf', 10, 'application/pdf');

        foreach ([User::ROLE_WAREHOUSE, User::ROLE_TEACHER] as $role) {
            Sanctum::actingAs($this->user($role));
            $this->postJson('/api/invoice-intakes', ['file' => $file, 'annual_budget_id' => $intake->annual_budget_id])->assertForbidden();
            $this->getJson('/api/invoice-intakes')->assertForbidden();
            $this->getJson("/api/invoice-intakes/{$intake->id}")->assertForbidden();
            $this->postJson("/api/invoice-intakes/{$intake->id}/cancel", ['reason' => 'Factura duplicada'])->assertForbidden();
        }

        // DIR-01 es director de área: opera sin carreras asignadas.
        Sanctum::actingAs($this->user(User::ROLE_DIRECTOR));
        $this->assertNotEmpty($this->getJson('/api/invoice-intakes')->assertOk()->json('data'));
        $this->getJson("/api/invoice-intakes/{$intake->id}")->assertOk();
        $this->postJson("/api/invoice-intakes/{$intake->id}/cancel", ['reason' => 'Factura duplicada'])->assertOk();
    }

    private function purchaseFor(array $lines, array $attrs = []): Purchase
    {
        $purchase = Purchase::factory()->create($attrs);
        foreach ($lines as [$product, $qty]) {
            PurchaseItem::create(['purchase_id' => $purchase->id, 'product_id' => $product->id, 'name' => $product->name, 'quantity' => $qty, 'unit_price' => 100]);
        }

        return $purchase;
    }

    private function confirmPayload(array $lines, array $extra = []): array
    {
        return $extra + [
            'document_number' => 'F-200',
            'items' => array_map(fn ($l) => ['product_id' => $l[0]->id, 'quantity' => $l[1], 'unit_price' => 100], $lines),
        ];
    }

    public function test_confirm_auto_links_purchase_with_same_products_and_quantities(): void
    {
        [$a, $b] = [Product::factory()->supply()->create(), Product::factory()->supply()->create()];
        $match = $this->purchaseFor([[$a, 5], [$b, 2]]);
        $this->purchaseFor([[$a, 5], [$b, 3]]); // otra cantidad: no coincide
        $intake = $this->draft();
        Sanctum::actingAs($this->admin);

        $this->postJson("/api/invoice-intakes/{$intake->id}/confirm", $this->confirmPayload([[$b, 2], [$a, 5]]))
            ->assertOk()->assertJsonPath('data.purchase_id', $match->id)
            ->assertJsonPath('data.linked', true)
            ->assertJsonPath('data.purchase.code', $match->code)
            ->assertJsonStructure(['data' => ['annual_budget', 'total_deducted']]);

        $this->assertSame(Purchase::STATUS_COMPLETED, $match->fresh()->status);
    }

    public function test_confirm_does_not_link_when_ambiguous(): void
    {
        $a = Product::factory()->supply()->create();
        $this->purchaseFor([[$a, 5]]);
        $this->purchaseFor([[$a, 5]]);
        Sanctum::actingAs($this->admin);

        $this->postJson("/api/invoice-intakes/{$this->draft()->id}/confirm", $this->confirmPayload([[$a, 5]]))
            ->assertOk()->assertJsonPath('data.purchase_id', null)->assertJsonPath('data.linked', false);
    }

    public function test_confirm_without_link_is_rejected_when_the_budget_has_pending_reserved_purchases(): void
    {
        $a = Product::factory()->supply()->create();
        $budget = AnnualBudget::factory()->create();
        $this->purchaseFor([[$a, 5]], ['annual_budget_id' => $budget->id, 'reserved_amount' => 500]);
        $this->purchaseFor([[$a, 5]], ['annual_budget_id' => $budget->id, 'reserved_amount' => 500]);
        Sanctum::actingAs($this->admin);

        $this->postJson("/api/invoice-intakes/{$this->draft($budget)->id}/confirm", $this->confirmPayload([[$a, 5]]))
            ->assertStatus(422)->assertJsonValidationErrors('purchase_id');
    }

    public function test_direct_invoice_skips_pending_purchases_and_deducts_the_chosen_budget(): void
    {
        $a = Product::factory()->supply()->create();
        $budget = AnnualBudget::factory()->create(['initial_amount' => 10_000, 'available_amount' => 10_000]);
        $pending = $this->purchaseFor([[$a, 5]], ['annual_budget_id' => $budget->id, 'reserved_amount' => 500]);
        Sanctum::actingAs($this->admin);

        $id = $this->post('/api/invoice-intakes', [
            'file' => UploadedFile::fake()->create('f.pdf', 10, 'application/pdf'),
            'annual_budget_id' => $budget->id,
            'without_purchase' => true,
        ], ['Accept' => 'application/json'])->assertCreated()->assertJsonPath('data.without_purchase', true)->json('data.id');

        // Mismos productos y cantidades que la OC pendiente: igual no se asocia.
        $this->postJson("/api/invoice-intakes/{$id}/confirm", $this->confirmPayload([[$a, 5]]))
            ->assertOk()->assertJsonPath('data.purchase_id', null)->assertJsonPath('data.without_purchase', true);

        $this->assertSame(Purchase::STATUS_PENDING, $pending->fresh()->status);
        $this->assertEquals(10_000 - 500, (float) $budget->fresh()->available_amount);
    }

    public function test_direct_invoice_cannot_also_name_a_purchase(): void
    {
        $a = Product::factory()->supply()->create();
        $purchase = $this->purchaseFor([[$a, 5]]);
        Sanctum::actingAs($this->admin);

        $this->postJson("/api/invoice-intakes/{$this->draft()->id}/confirm", $this->confirmPayload([[$a, 5]], [
            'without_purchase' => true, 'purchase_id' => $purchase->id,
        ]))->assertStatus(422)->assertJsonValidationErrors('purchase_id');
    }

    public function test_review_can_switch_a_direct_draft_back_to_a_purchase(): void
    {
        $a = Product::factory()->supply()->create();
        $match = $this->purchaseFor([[$a, 5]]);
        $intake = $this->draft();
        $intake->update(['without_purchase' => true]);
        Sanctum::actingAs($this->admin);

        $this->postJson("/api/invoice-intakes/{$intake->id}/confirm", $this->confirmPayload([[$a, 5]], ['without_purchase' => false]))
            ->assertOk()->assertJsonPath('data.purchase_id', $match->id)->assertJsonPath('data.without_purchase', false);
    }

    public function test_confirm_ambiguity_is_resolved_by_invoice_number(): void
    {
        $a = Product::factory()->supply()->create();
        $this->purchaseFor([[$a, 5]]);
        $match = $this->purchaseFor([[$a, 5]], ['invoice_number' => 'F-200']);
        Sanctum::actingAs($this->admin);

        $this->postJson("/api/invoice-intakes/{$this->draft()->id}/confirm", $this->confirmPayload([[$a, 5]]))
            ->assertOk()->assertJsonPath('data.purchase_id', $match->id);
    }

    public function test_confirm_accepts_explicit_purchase_id_and_validates_it(): void
    {
        $a = Product::factory()->supply()->create();
        $purchase = $this->purchaseFor([[$a, 9]]);
        Sanctum::actingAs($this->admin);

        $this->postJson("/api/invoice-intakes/{$this->draft()->id}/confirm", $this->confirmPayload([[$a, 5]], ['purchase_id' => 999999]))
            ->assertStatus(422)->assertJsonValidationErrors('purchase_id');

        $this->postJson("/api/invoice-intakes/{$this->draft()->id}/confirm", $this->confirmPayload([[$a, 5]], ['purchase_id' => $purchase->id]))
            ->assertOk()->assertJsonPath('data.purchase_id', $purchase->id);
    }

    public function test_linking_completes_purchase_and_settles_its_budget(): void
    {
        $budget = AnnualBudget::factory()->create(['initial_amount' => 1000000, 'available_amount' => 1000000]);
        $product = Product::factory()->supply()->create();
        Sanctum::actingAs($this->admin);
        $purchaseId = $this->reservedPurchase($budget, [['product_id' => $product->id, 'name' => 'x', 'quantity' => 5, 'unit_price' => 1000]])->id;
        $this->assertSame('1000000.00', $budget->fresh()->available_amount);

        $intake = $this->draft($budget);
        $this->postJson("/api/invoice-intakes/{$intake->id}/confirm", [
            'document_number' => 'F-9',
            'items' => [['product_id' => $product->id, 'quantity' => 5, 'unit_price' => 1100]],
        ])->assertOk()->assertJsonPath('data.purchase_id', $purchaseId)
            ->assertJsonPath('data.purchase.status', 'completa')
            ->assertJsonPath('data.annual_budget.id', $budget->id)
            ->assertJsonPath('data.annual_budget.reserved_amount', '0.00')
            ->assertJsonPath('data.annual_budget.available_amount', '994500.00');

        $purchase = Purchase::find($purchaseId);
        $this->assertSame(Purchase::STATUS_COMPLETED, $purchase->status);
        $this->assertSame('F-9', $purchase->invoice_number);
        $this->assertSame('0.00', $purchase->reserved_amount);
        $budget->refresh();
        $this->assertSame('994500.00', $budget->available_amount);
        $this->assertSame('0.00', $budget->reserved_amount);

        $this->postJson("/api/invoice-intakes/{$intake->id}/cancel", ['reason' => 'Factura duplicada'])->assertOk();
        $this->assertSame('1000000.00', $budget->fresh()->available_amount);
    }

    public function test_linking_rolls_back_when_invoice_exceeds_budget(): void
    {
        $budget = AnnualBudget::factory()->create(['initial_amount' => 10000, 'available_amount' => 10000]);
        $product = Product::factory()->supply()->create(['quantity' => 0]);
        Sanctum::actingAs($this->admin);
        $purchaseId = $this->reservedPurchase($budget, [['product_id' => $product->id, 'name' => 'x', 'quantity' => 1, 'unit_price' => 5000]])->id;

        $intake = $this->draft();
        $this->postJson("/api/invoice-intakes/{$intake->id}/confirm", [
            'document_number' => 'F-9',
            'items' => [['product_id' => $product->id, 'quantity' => 1, 'unit_price' => 50000]],
        ])->assertStatus(422);

        $this->assertSame(Purchase::STATUS_PENDING, Purchase::find($purchaseId)->status);
        $this->assertSame(InvoiceIntake::STATUS_DRAFT, $intake->fresh()->status);
        $this->assertSame(0, $product->fresh()->quantity);
    }

    public function test_explicit_purchase_must_be_linkable(): void
    {
        $a = Product::factory()->supply()->create();
        $cancelled = $this->purchaseFor([[$a, 1]], ['status' => Purchase::STATUS_CANCELLED]);
        Sanctum::actingAs($this->admin);

        $this->postJson("/api/invoice-intakes/{$this->draft()->id}/confirm", $this->confirmPayload([[$a, 1]], ['purchase_id' => $cancelled->id]))
            ->assertStatus(422)->assertJsonValidationErrors('purchase_id');
    }
}
