<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsProductPayload;
use Tests\Concerns\ReadsXlsx;
use Tests\TestCase;

/**
 * Código de activo opcional de los insumos (`products.codigo_activo`).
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

    public function test_asset_code_is_stored_normalized_searchable_and_not_unique(): void
    {
        $id = $this->postJson('/api/products', $this->supplyPayload(['codigo_activo' => ' af-90817 ']))
            ->assertCreated()
            ->assertJsonPath('data.codigo_activo', 'AF-90817')
            ->json('data.id');

        $this->getJson('/api/products?search=af-90817')->assertOk()->assertJsonPath('data.0.id', $id);

        $this->postJson('/api/products', $this->supplyPayload(['codigo_activo' => 'AF-90817']))->assertCreated();
    }

    public function test_asset_code_can_be_changed_cleared_and_left_untouched(): void
    {
        $product = Product::factory()->create(['type' => Product::TYPE_SUPPLY, 'codigo_activo' => 'AF-1']);

        $this->patchJson("/api/products/{$product->id}", ['stock_minimo' => 2])
            ->assertOk()->assertJsonPath('data.codigo_activo', 'AF-1');
        $this->patchJson("/api/products/{$product->id}", ['codigo_activo' => 'af-2'])
            ->assertOk()->assertJsonPath('data.codigo_activo', 'AF-2');
        $this->patchJson("/api/products/{$product->id}", ['codigo_activo' => ''])
            ->assertOk()->assertJsonPath('data.codigo_activo', null);
    }

    public function test_asset_code_is_validated(): void
    {
        $product = Product::factory()->create(['type' => Product::TYPE_SUPPLY]);

        foreach (['AF 1', str_repeat('A', 31)] as $invalid) {
            $this->postJson('/api/products', $this->supplyPayload(['codigo_activo' => $invalid]))
                ->assertUnprocessable()->assertJsonValidationErrors('codigo_activo');
            $this->patchJson("/api/products/{$product->id}", ['codigo_activo' => $invalid])
                ->assertUnprocessable()->assertJsonValidationErrors('codigo_activo');
        }
    }

    public function test_equipment_does_not_take_an_asset_code_on_the_product(): void
    {
        $product = Product::factory()->create(['type' => Product::TYPE_EQUIPMENT]);

        $this->patchJson("/api/products/{$product->id}", ['codigo_activo' => 'AF-1'])
            ->assertUnprocessable()->assertJsonValidationErrors('codigo_activo');
        $this->postJson('/api/products', $this->supplyPayload(['type' => Product::TYPE_EQUIPMENT, 'quantity' => 0, 'codigo_activo' => 'AF-1']))
            ->assertUnprocessable()->assertJsonValidationErrors('codigo_activo');
        $this->patchJson("/api/products/{$product->id}", ['codigo_activo' => null])->assertOk();
    }

    public function test_export_includes_the_asset_code(): void
    {
        $tag = 'AF-'.uniqid();
        Product::factory()->create(['codigo_activo' => $tag]);

        $response = $this->get("/api/products/export?search={$tag}")->assertOk();

        $this->assertSame([$tag], array_column($this->xlsxRecords($response, 'Productos'), 'Código de activo'));
    }
}
