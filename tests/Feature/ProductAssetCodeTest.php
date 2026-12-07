<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\EquipmentUnit;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsProductPayload;
use Tests\Concerns\ReadsXlsx;
use Tests\TestCase;

/**
 * Código de activo: va en cada unidad de equipo o maqueta (también desde el alta); los insumos no llevan.
 * `products.codigo_activo` queda solo con códigos antiguos de insumos (se pueden borrar).
 */
class ProductAssetCodeTest extends TestCase
{
    use BuildsProductPayload;
    use DatabaseTransactions;
    use ReadsXlsx;

    protected function setUp(): void
    {
        parent::setUp();

        Sanctum::actingAs(User::factory()->create(['role' => User::ROLE_WAREHOUSE, 'is_active' => true]));
    }

    /** @return array<string, mixed> */
    private function supplyPayload(array $extra = []): array
    {
        return [
            'name' => 'Cable de red',
            'type' => Product::TYPE_SUPPLY,
            'quantity' => 3,
            'barcode' => 'TEST-'.uniqid(),
            'category_id' => Category::factory()->create()->id,
            ...$extra,
        ];
    }

    public function test_product_can_be_created_without_asset_code(): void
    {
        $this->postJson('/api/products', $this->supplyPayload())
            ->assertCreated()
            ->assertJsonPath('data.codigo_activo', null);
    }

    public function test_supplies_do_not_take_an_asset_code(): void
    {
        $this->postJson('/api/products', $this->supplyPayload(['codigo_activo' => 'AF-1']))
            ->assertUnprocessable()->assertJsonValidationErrors('codigo_activo');

        // Un código antiguo de insumo se puede borrar, no cambiar.
        $product = Product::factory()->create(['type' => Product::TYPE_SUPPLY, 'codigo_activo' => 'AF-1']);
        $this->patchJson("/api/products/{$product->id}", ['stock_minimo' => 2])
            ->assertOk()->assertJsonPath('data.codigo_activo', 'AF-1');
        $this->patchJson("/api/products/{$product->id}", ['codigo_activo' => 'AF-2'])
            ->assertUnprocessable()->assertJsonValidationErrors('codigo_activo');
        $this->patchJson("/api/products/{$product->id}", ['codigo_activo' => ''])
            ->assertOk()->assertJsonPath('data.codigo_activo', null);
    }

    public function test_equipment_asset_code_goes_to_each_new_unit_normalized_and_searchable(): void
    {
        $id = $this->postJson('/api/products', [
            ...$this->unitPayload(),
            'name' => 'Notebook de prueba',
            'type' => Product::TYPE_EQUIPMENT,
            'quantity' => 2,
            'codigo_activo' => ' af-90817 ',
        ])->assertCreated()->assertJsonPath('data.codigo_activo', null)->json('data.id');

        $codes = EquipmentUnit::where('product_id', $id)->orderBy('id')->pluck('codigo_activo')->all();
        $this->assertSame(['AF-90817-01', 'AF-90817-02'], $codes);
        $this->getJson('/api/products?search=af-90817')->assertOk()->assertJsonPath('data.0.id', $id);

        // En el producto no se edita: va en cada unidad.
        $this->patchJson("/api/products/{$id}", ['codigo_activo' => 'AF-1'])
            ->assertUnprocessable()->assertJsonValidationErrors('codigo_activo');
    }

    public function test_each_new_scale_model_can_take_its_own_asset_code(): void
    {
        $id = $this->postJson('/api/products', [
            ...$this->unitPayload(),
            'name' => 'Maqueta de prueba',
            'type' => Product::TYPE_SCALE_MODEL,
            'quantity' => 2,
            'stock_minimo' => 0,
            'units' => [['codigo_activo' => 'af-m1'], ['codigo_activo' => null]],
        ])->assertCreated()->json('data.id');

        $this->assertSame(['AF-M1', null], EquipmentUnit::where('product_id', $id)->orderBy('id')->pluck('codigo_activo')->all());
    }

    public function test_asset_code_is_validated(): void
    {
        foreach (['AF 1', str_repeat('A', 31)] as $invalid) {
            $this->postJson('/api/products', [...$this->unitPayload(), 'name' => 'Equipo', 'type' => 'equipo', 'quantity' => 1, 'codigo_activo' => $invalid])
                ->assertUnprocessable()->assertJsonValidationErrors('codigo_activo');
            $this->postJson('/api/products', [...$this->unitPayload(), 'name' => 'Maqueta', 'type' => 'maqueta', 'quantity' => 1, 'units' => [['codigo_activo' => $invalid]]])
                ->assertUnprocessable()->assertJsonValidationErrors('units.0.codigo_activo');
        }
    }

    public function test_export_includes_the_asset_code(): void
    {
        $tag = 'AF-'.uniqid();
        Product::factory()->create(['codigo_activo' => $tag]);

        $response = $this->get("/api/products/export?search={$tag}")->assertOk();

        $this->assertSame([$tag], array_column($this->xlsxRecords($response, 'Productos'), 'Código de activo'));
    }
}
