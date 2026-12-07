<?php

namespace Tests\Feature;

use App\Models\Cajon;
use App\Models\EquipmentUnit;
use App\Models\Product;
use App\Models\ScaleModelSupply;
use App\Models\User;
use App\Services\EquipmentPdfService;
use App\Services\EquipmentUnitService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsProductPayload;
use Tests\TestCase;

/**
 * Marca y modelo del producto, y equipos montados en una maqueta (docs/maqueta-componentes.md).
 */
class ScaleModelComponentsTest extends TestCase
{
    use BuildsProductPayload;
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        Sanctum::actingAs(User::factory()->create(['role' => User::ROLE_WAREHOUSE, 'is_active' => true]));
    }

    public function test_brand_and_model_are_optional_and_searchable(): void
    {
        $id = $this->postJson('/api/products', [
            ...$this->unitPayload(),
            'type' => 'insumo',
            'name' => 'Multímetro digital',
            'brand' => 'Fluke',
            'model' => '117',
            'quantity' => 3,
        ])->assertCreated()
            ->assertJsonPath('data.brand', 'Fluke')
            ->assertJsonPath('data.model', '117')
            ->json('data.id');

        $this->patchJson("/api/products/{$id}", ['brand' => null])->assertOk()->assertJsonPath('data.brand', null);
        $this->getJson('/api/products?search=117')->assertOk()->assertJsonFragment(['id' => $id]);

        $this->postJson('/api/products', [...$this->unitPayload(), 'type' => 'insumo', 'name' => 'Sin marca', 'quantity' => 1])
            ->assertCreated()->assertJsonPath('data.brand', null);
    }

    public function test_equipment_units_are_mounted_and_released_from_a_scale_model(): void
    {
        $scaleModel = EquipmentUnit::factory()->create(['product_id' => Product::factory()->scaleModel()]);
        $equipment = Product::factory()->create(['brand' => 'Arduino', 'model' => 'Uno R3']);
        [$a, $b] = EquipmentUnit::factory()->count(2)->create(['product_id' => $equipment->id])->all();
        app(EquipmentUnitService::class)->syncProductCounters($equipment);
        $this->assertSame(2, $equipment->fresh()->quantity);

        $this->postJson("/api/equipment-units/{$scaleModel->id}/components", ['unit_ids' => [$a->id, $b->id]])
            ->assertOk()
            ->assertJsonCount(2, 'data.components');

        $this->assertDatabaseHas('equipment_units', ['id' => $a->id, 'status' => 'en_maqueta', 'parent_unit_id' => $scaleModel->id, 'cajon_id' => $scaleModel->cajon_id]);
        $this->assertSame(0, $equipment->fresh()->quantity);
        $this->getJson("/api/equipment-units/{$a->id}")->assertJsonPath('data.parent_unit.code', $scaleModel->code);

        // La hoja de vida de la maqueta lista los equipos con su marca y modelo.
        $html = app(EquipmentPdfService::class)->unitTechnicalSheetView($scaleModel->fresh())->render();
        $this->assertStringContainsString($a->code, $html);
        $this->assertStringContainsString('Uno R3', $html);

        // El equipo montado no cambia de estado ni de cajón por su cuenta; sigue a la maqueta.
        $this->patchJson("/api/equipment-units/{$a->id}/status", ['status' => 'en_reparacion'])->assertUnprocessable();
        $this->patchJson("/api/equipment-units/{$a->id}", ['cajon_id' => Cajon::factory()->create()->id])->assertUnprocessable();
        $newCajon = Cajon::factory()->create();
        $this->patchJson("/api/equipment-units/{$scaleModel->id}", ['cajon_id' => $newCajon->id])->assertOk();
        $this->assertSame($newCajon->id, $b->fresh()->cajon_id);

        // La maqueta con equipos no se da de baja.
        $this->patchJson("/api/equipment-units/{$scaleModel->id}/status", ['status' => 'dado_de_baja'])->assertUnprocessable();

        $this->deleteJson("/api/equipment-units/{$scaleModel->id}/components/{$a->id}")
            ->assertOk()
            ->assertJsonCount(1, 'data.components');
        $this->assertDatabaseHas('equipment_units', ['id' => $a->id, 'status' => 'disponible', 'parent_unit_id' => null]);
        $this->assertSame(1, $equipment->fresh()->quantity);

        $this->deleteJson("/api/equipment-units/{$scaleModel->id}/components/{$a->id}")->assertUnprocessable();
    }

    public function test_only_available_equipment_goes_into_a_scale_model(): void
    {
        $scaleModel = EquipmentUnit::factory()->create(['product_id' => Product::factory()->scaleModel()]);
        $equipment = EquipmentUnit::factory()->create();

        $this->postJson("/api/equipment-units/{$equipment->id}/components", ['unit_ids' => [$scaleModel->id]])
            ->assertUnprocessable()->assertJsonValidationErrors('unit_ids');

        $otherScaleModel = EquipmentUnit::factory()->create(['product_id' => Product::factory()->scaleModel()]);
        $this->postJson("/api/equipment-units/{$scaleModel->id}/components", ['unit_ids' => [$otherScaleModel->id]])
            ->assertUnprocessable()->assertJsonValidationErrors('unit_ids');

        $onLoan = EquipmentUnit::factory()->onLoan()->create();
        $this->postJson("/api/equipment-units/{$scaleModel->id}/components", ['unit_ids' => [$onLoan->id]])
            ->assertUnprocessable()->assertJsonValidationErrors('unit_ids');

        $this->assertDatabaseHas('equipment_units', ['id' => $onLoan->id, 'parent_unit_id' => null]);
    }

    public function test_supplies_are_taken_from_stock_and_returned_when_removed(): void
    {
        $scaleModel = EquipmentUnit::factory()->create(['product_id' => Product::factory()->scaleModel()]);
        $cable = Product::factory()->supply()->create(['quantity' => 10, 'stock_minimo' => 0, 'is_active' => true]);

        $this->postJson("/api/equipment-units/{$scaleModel->id}/supplies", ['product_id' => $cable->id, 'quantity' => 4])->assertOk();
        $supplyId = $this->postJson("/api/equipment-units/{$scaleModel->id}/supplies", ['product_id' => $cable->id, 'quantity' => 2])
            ->assertOk()
            ->assertJsonCount(1, 'data.supplies')
            ->assertJsonPath('data.supplies.0.quantity', 6)
            ->json('data.supplies.0.id');
        $this->assertSame(4, $cable->fresh()->quantity);

        $this->postJson("/api/equipment-units/{$scaleModel->id}/supplies", ['product_id' => $cable->id, 'quantity' => 5])
            ->assertUnprocessable()->assertJsonValidationErrors('quantity');
        $equipment = Product::factory()->create();
        $this->postJson("/api/equipment-units/{$scaleModel->id}/supplies", ['product_id' => $equipment->id, 'quantity' => 1])
            ->assertUnprocessable()->assertJsonValidationErrors('product_id');

        $this->patchJson("/api/equipment-units/{$scaleModel->id}/status", ['status' => 'dado_de_baja'])->assertUnprocessable();

        $remove = fn (int $id, ?string $outcome) => $this->postJson("/api/equipment-units/{$scaleModel->id}/supplies/{$id}/remove", ['outcome' => $outcome]);
        $remove($supplyId, null)->assertUnprocessable()->assertJsonValidationErrors('outcome');
        $remove($supplyId, 'devuelto')->assertOk()->assertJsonCount(0, 'data.supplies');
        $this->assertSame(10, $cable->fresh()->quantity);
        $this->assertDatabaseHas('scale_model_supplies', ['id' => $supplyId, 'quantity' => 6, 'removal_outcome' => 'devuelto']);
        $this->assertNotNull(ScaleModelSupply::find($supplyId)->removed_at);
        $remove($supplyId, 'devuelto')->assertUnprocessable();

        // Gastado: queda registrado y el stock no vuelve; la hoja de vida muestra ambos.
        $spentId = $this->postJson("/api/equipment-units/{$scaleModel->id}/supplies", ['product_id' => $cable->id, 'quantity' => 3])->json('data.supplies.0.id');
        $remove($spentId, 'gastado')->assertOk();
        $this->assertSame(7, $cable->fresh()->quantity);
        $this->assertDatabaseHas('scale_model_supplies', ['id' => $spentId, 'removal_outcome' => 'gastado']);
        $html = app(EquipmentPdfService::class)->unitTechnicalSheetView($scaleModel->fresh())->render();
        $this->assertStringContainsString('Devuelto al stock', $html);
        $this->assertStringContainsString('Gastado', $html);

        // Con historial de insumos la unidad no se borra: se da de baja.
        Sanctum::actingAs(User::factory()->create(['role' => User::ROLE_DIRECTOR, 'is_active' => true]));
        $this->deleteJson("/api/equipment-units/{$scaleModel->id}")->assertUnprocessable();
    }

    public function test_each_new_scale_model_gets_its_own_equipment_and_supplies(): void
    {
        $pcs = EquipmentUnit::factory()->count(2)->create()->all();
        $cable = Product::factory()->supply()->create(['quantity' => 10, 'stock_minimo' => 0, 'is_active' => true]);

        $id = $this->postJson('/api/products', [
            ...$this->unitPayload(),
            'type' => 'maqueta',
            'name' => 'Maqueta de red de prueba',
            'quantity' => 2,
            'stock_minimo' => 0,
            'units' => [
                ['component_unit_ids' => [$pcs[0]->id], 'supplies' => [['product_id' => $cable->id, 'quantity' => 3]]],
                ['component_unit_ids' => [$pcs[1]->id]],
            ],
        ])->assertCreated()->json('data.id');

        $units = EquipmentUnit::where('product_id', $id)->orderBy('id')->get();
        $this->assertCount(2, $units);
        $this->assertSame($units[0]->id, $pcs[0]->fresh()->parent_unit_id);
        $this->assertSame($units[1]->id, $pcs[1]->fresh()->parent_unit_id);
        $this->assertSame(3, $units[0]->supplies()->sum('quantity'));
        $this->assertSame(7, $cable->fresh()->quantity);
    }

    public function test_scale_model_creation_is_rolled_back_when_a_part_is_not_available(): void
    {
        $onLoan = EquipmentUnit::factory()->onLoan()->create();
        $payload = [...$this->unitPayload(), 'type' => 'maqueta', 'name' => 'Maqueta fallida', 'quantity' => 1, 'stock_minimo' => 0];

        $this->postJson('/api/products', [...$payload, 'units' => [['component_unit_ids' => [$onLoan->id]]]])
            ->assertUnprocessable()->assertJsonValidationErrors('units.0.component_unit_ids');
        $this->assertDatabaseMissing('products', ['name' => 'Maqueta fallida']);

        // Una maqueta no lleva marca ni modelo; un equipo no lleva piezas.
        $this->postJson('/api/products', [...$payload, 'brand' => 'INACAP'])->assertUnprocessable()->assertJsonValidationErrors('brand');
        $this->postJson('/api/products', [...$payload, 'type' => 'equipo', 'units' => [['component_unit_ids' => [$onLoan->id]]]])
            ->assertUnprocessable()->assertJsonValidationErrors('units.0.component_unit_ids');
    }
}
