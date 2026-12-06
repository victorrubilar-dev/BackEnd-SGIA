<?php

namespace Tests\Feature;

use App\Models\Career;
use App\Models\Category;
use App\Models\Product;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsProductPayload;
use Tests\TestCase;

class ProductManagementTest extends TestCase
{
    use BuildsProductPayload;
    use DatabaseTransactions;

    protected User $warehouse;

    protected User $teacher;

    protected Supplier $supplier;

    protected function setUp(): void
    {
        parent::setUp();

        $this->warehouse = User::factory()->create([
            'email' => 'panol_'.uniqid().'@inacap.cl',
            'role' => User::ROLE_WAREHOUSE,
            'is_active' => true,
        ]);

        $this->teacher = User::factory()->create([
            'email' => 'profe_'.uniqid().'@inacap.cl',
            'role' => User::ROLE_TEACHER,
            'is_active' => true,
        ]);

        $this->supplier = Supplier::factory()->create();
    }

    public function test_warehouse_can_create_product_and_barcode_is_generated_automatically(): void
    {
        Sanctum::actingAs($this->warehouse);

        $response = $this->postJson('/api/products', [
            ...$this->unitPayload(),
            'name' => 'Cautin de Soldar 60W Pro',
            'description' => 'Cautín profesional para laboratorio de electrónica',
            'quantity' => 15,
            'stock_minimo' => 5,
            'supplier_id' => $this->supplier->id,
            'area' => 'Electrónica',
        ]);

        $response->assertStatus(201);
        $response->assertJsonStructure([
            'data' => [
                'id',
                'name',
                'barcode',
                'quantity',
                'stock_minimo',
                'supplier_id',
                'area',
                'is_active',
            ],
        ]);

        $barcode = $response->json('data.barcode');
        $this->assertNotEmpty($barcode);
        // Equipo con carrera: código de sistema, el mismo número que sus unidades (`-01`, `-02`…).
        $this->assertMatchesRegularExpression('/^EQP-IC-\d{6}$/', $barcode);

        $this->assertDatabaseHas('products', [
            'name' => 'Cautin de Soldar 60W Pro',
            'barcode' => $barcode,
            'quantity' => 15,
        ]);
    }

    public function test_teacher_cannot_create_or_modify_products(): void
    {
        Sanctum::actingAs($this->teacher);

        $responseCreate = $this->postJson('/api/products', [
            ...$this->unitPayload(),
            'name' => 'Intento Docente',
            'quantity' => 5,
            'supplier_id' => $this->supplier->id,
        ]);
        $responseCreate->assertStatus(403);

        $product = Product::factory()->create();

        $responseUpdate = $this->patchJson('/api/products/'.$product->id, [
            'name' => 'Nombre Modificado',
        ]);
        $responseUpdate->assertStatus(403);

        $responseStatus = $this->patchJson('/api/products/'.$product->id.'/status', [
            'is_active' => false,
        ]);
        $responseStatus->assertStatus(403);
    }

    /** Auditoría de seguridad (docs/auditoria-seguridad.md): el código se imprime en HTML, no admite marcado. */
    public function test_barcode_rejects_html_and_unsafe_characters(): void
    {
        Sanctum::actingAs($this->warehouse);

        foreach (['<img src=x onerror=alert(1)>', 'ABC 123', "A'B", 'A"B'] as $barcode) {
            $this->postJson('/api/products', [
                ...$this->unitPayload(),
                'name' => 'Cable de red',
                'type' => Product::TYPE_SUPPLY,
                'quantity' => 1,
                'stock_minimo' => 0,
                'barcode' => $barcode,
            ])->assertUnprocessable()->assertJsonPath('errors.barcode.0', 'El código de barras solo admite letras, números, punto, guion y guion bajo.');
        }

        $product = Product::factory()->create();
        $this->patchJson("/api/products/{$product->id}", ['barcode' => '<b>x</b>'])
            ->assertUnprocessable()->assertJsonValidationErrors('barcode');
    }

    public function test_warehouse_can_retrieve_barcode_svg_and_image_uri(): void
    {
        Sanctum::actingAs($this->warehouse);

        $product = Product::factory()->create([
            'barcode' => 'SGIA-98765432',
        ]);

        $response = $this->getJson('/api/products/'.$product->id.'/barcode');

        $response->assertStatus(200);
        $response->assertJsonStructure([
            'product_id',
            'product_name',
            'barcode',
            'barcode_svg',
            'barcode_image_uri',
            'barcode_html',
        ]);

        $this->assertEquals('SGIA-98765432', $response->json('barcode'));
        $this->assertStringContainsString('<svg', $response->json('barcode_svg'));
        $this->assertNotEmpty($response->json('barcode_image_uri'));
    }

    public function test_warehouse_can_download_supply_label_pdf(): void
    {
        Sanctum::actingAs($this->warehouse);
        $supply = Product::factory()->supply()->create(['barcode' => 'INS-IC-000001']);

        $response = $this->get('/api/products/'.$supply->id.'/label');

        $response->assertOk();
        $this->assertSame('application/pdf', $response->headers->get('Content-Type'));
        $this->assertStringStartsWith('%PDF', $response->getContent());
    }

    public function test_label_is_forbidden_for_teacher_and_rejected_for_equipment(): void
    {
        $supply = Product::factory()->supply()->create();
        $equipment = Product::factory()->create();

        Sanctum::actingAs($this->teacher);
        $this->getJson('/api/products/'.$supply->id.'/label')->assertStatus(403);

        Sanctum::actingAs($this->warehouse);
        $this->getJson('/api/products/'.$equipment->id.'/label')->assertStatus(422);
    }

    public function test_validations_name_without_special_chars_positive_quantity_and_existing_supplier(): void
    {
        Sanctum::actingAs($this->warehouse);

        // Name with invalid special chars (e.g. $, <>, etc.)
        $resName = $this->postJson('/api/products', [
            ...$this->unitPayload(),
            'name' => 'Multimetro $$$ <script>',
            'quantity' => 5,
            'supplier_id' => $this->supplier->id,
        ]);
        $resName->assertStatus(422);
        $resName->assertJsonValidationErrors(['name']);

        // Negative quantity
        $resNegative = $this->postJson('/api/products', [
            ...$this->unitPayload(),
            'name' => 'Multimetro Digital',
            'quantity' => -3,
            'supplier_id' => $this->supplier->id,
        ]);
        $resNegative->assertStatus(422);
        $resNegative->assertJsonValidationErrors(['quantity']);

        // Non-existing supplier
        $resSupplier = $this->postJson('/api/products', [
            ...$this->unitPayload(),
            'name' => 'Multimetro Digital',
            'quantity' => 10,
            'supplier_id' => 999999,
        ]);
        $resSupplier->assertStatus(422);
        $resSupplier->assertJsonValidationErrors(['supplier_id']);
    }

    public function test_warehouse_can_update_product_and_change_status(): void
    {
        Sanctum::actingAs($this->warehouse);

        $product = Product::factory()->supply()->create([
            'name' => 'Osciloscopio Original',
            'quantity' => 10,
            'is_active' => true,
        ]);

        $updateResponse = $this->patchJson('/api/products/'.$product->id, [
            'name' => 'Osciloscopio Actualizado',
            'quantity' => 12,
        ]);

        $updateResponse->assertStatus(200);
        $this->assertEquals('Osciloscopio Actualizado', $updateResponse->json('data.name'));
        $this->assertEquals(12, $updateResponse->json('data.quantity'));

        $statusResponse = $this->patchJson('/api/products/'.$product->id.'/status', [
            'is_active' => false,
        ]);

        $statusResponse->assertStatus(200);
        $product->refresh();
        $this->assertFalse($product->is_active);
    }

    public function test_product_records_audit_fields_on_create_and_update(): void
    {
        Sanctum::actingAs($this->warehouse);

        $id = $this->postJson('/api/products', [
            ...$this->unitPayload(),
            'name' => 'Multimetro Digital',
            'quantity' => 3,
            'stock_minimo' => 1,
            'supplier_id' => $this->supplier->id,
            'area' => 'Electrónica',
        ])->assertCreated()->json('data.id');

        $this->assertDatabaseHas('products', ['id' => $id, 'created_by' => $this->warehouse->id]);

        $other = User::factory()->create(['role' => User::ROLE_DIRECTOR, 'is_active' => true]);
        Sanctum::actingAs($other);

        $this->patchJson("/api/products/{$id}", ['description' => 'Actualizado'])->assertOk();

        $this->assertDatabaseHas('products', [
            'id' => $id,
            'created_by' => $this->warehouse->id,
            'updated_by' => $other->id,
        ]);
    }

    public function test_product_type_defaults_to_equipment_and_is_validated_filterable_and_editable(): void
    {
        Sanctum::actingAs($this->warehouse);

        $this->postJson('/api/products', [...$this->unitPayload(), 'name' => 'Router Cisco', 'quantity' => 2])
            ->assertCreated()->assertJsonPath('data.type', 'equipo');
        $this->postJson('/api/products', ['category_id' => Category::factory()->create()->id, 'type' => 'herramienta', 'name' => 'Cable UTP', 'quantity' => 10])
            ->assertUnprocessable()->assertJsonValidationErrors('type');

        $id = $this->postJson('/api/products', ['category_id' => Category::factory()->create()->id, 'type' => 'insumo', 'career_id' => Career::where('code', 'IC')->value('id') ?? Career::factory()->create(['code' => 'IC'])->id, 'name' => 'Cable UTP', 'quantity' => 10])
            ->assertCreated()->assertJsonPath('data.type', 'insumo')->json('data.id');
        $equipment = Product::factory()->create();

        $ids = collect($this->getJson('/api/products?type=insumo&per_page=100')->assertOk()->json('data'))->pluck('id');
        $this->assertContains($id, $ids);
        $this->assertNotContains($equipment->id, $ids);

        $this->patchJson("/api/products/{$id}", ['type' => 'equipo'])->assertOk()->assertJsonPath('data.type', 'equipo');
        $this->patchJson("/api/products/{$id}", ['type' => 'otro'])->assertUnprocessable()->assertJsonValidationErrors('type');
    }
}
