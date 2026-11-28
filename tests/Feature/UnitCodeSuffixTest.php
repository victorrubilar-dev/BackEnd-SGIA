<?php

namespace Tests\Feature;

use App\Models\Cajon;
use App\Models\EquipmentUnit;
use App\Models\Product;
use App\Models\User;
use App\Services\EquipmentUnitService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsProductPayload;
use Tests\Concerns\ReadsXlsx;
use Tests\TestCase;

/**
 * Códigos de unidad con número compartido y sufijo, y código de activo por unidad
 * (`docs/codigos-unidad.md`).
 */
class UnitCodeSuffixTest extends TestCase
{
    use BuildsProductPayload;
    use DatabaseTransactions;
    use ReadsXlsx;

    private Cajon $cajon;

    protected function setUp(): void
    {
        parent::setUp();

        Sanctum::actingAs(User::factory()->create(['role' => User::ROLE_WAREHOUSE, 'is_active' => true]));
        $this->cajon = Cajon::factory()->create();
    }

    private function product(string $type = Product::TYPE_EQUIPMENT): Product
    {
        return Product::factory()->create([
            'type' => $type,
            'quantity' => 0,
            'career_id' => $this->careerWithCode('AP')->id,
        ]);
    }

    /** @return list<array<string, mixed>> */
    private function addUnits(Product $product, int $count, array $extra = []): array
    {
        return $this->postJson("/api/products/{$product->id}/units", ['cajon_id' => $this->cajon->id, 'count' => $count, ...$extra])
            ->assertCreated()
            ->json('data');
    }

    private function assetCodes(Product $product): array
    {
        return $product->units()->orderBy('id')->pluck('codigo_activo')->all();
    }

    public function test_units_of_a_product_share_the_number_and_get_a_suffix(): void
    {
        $product = $this->product();

        $codes = array_column($this->addUnits($product, 2), 'code');
        $this->assertMatchesRegularExpression('/^EQP-AP-\d{6}-01$/', $codes[0]);
        $base = substr($codes[0], 0, -3);
        $this->assertSame("{$base}-02", $codes[1]);

        // El sufijo de una unidad eliminada no se reutiliza.
        EquipmentUnit::where('code', "{$base}-02")->firstOrFail()->delete();
        $this->assertSame("{$base}-03", $this->addUnits($product, 1)[0]['code']);

        // Otro producto recibe otro número.
        $other = $this->addUnits($this->product(), 1)[0]['code'];
        $this->assertStringEndsWith('-01', $other);
        $this->assertStringStartsNotWith($base, $other);
    }

    public function test_a_taken_code_is_skipped(): void
    {
        $product = $this->product();
        $base = substr($this->addUnits($product, 1)[0]['code'], 0, -3);
        EquipmentUnit::factory()->create(['code' => "{$base}-02"]);

        $this->assertSame("{$base}-03", $this->addUnits($product, 1)[0]['code']);
    }

    public function test_asset_code_gets_a_suffix_only_when_it_repeats_in_the_product(): void
    {
        $product = $this->product();
        [$first, $second, $third] = array_column($this->addUnits($product, 3), 'id');

        $this->patchJson("/api/equipment-units/{$first}", ['codigo_activo' => ' af-9 '])
            ->assertOk()->assertJsonPath('data.codigo_activo', 'AF-9');
        $this->patchJson("/api/equipment-units/{$second}", ['codigo_activo' => 'AF-9'])
            ->assertOk()->assertJsonPath('data.codigo_activo', 'AF-9-02');
        $this->assertSame(['AF-9-01', 'AF-9-02', null], $this->assetCodes($product));

        // Guardar el mismo valor, con o sin sufijo, no lo corre; omitirlo no lo toca.
        $this->patchJson("/api/equipment-units/{$second}", ['codigo_activo' => 'AF-9-02'])->assertOk();
        $this->patchJson("/api/equipment-units/{$first}", ['codigo_activo' => 'AF-9'])->assertOk();
        $this->patchJson("/api/equipment-units/{$first}", ['serial_number' => 'SN-'.uniqid()])->assertOk();
        $this->assertSame(['AF-9-01', 'AF-9-02', null], $this->assetCodes($product));

        // Borrar uno no corre los demás.
        $this->patchJson("/api/equipment-units/{$first}", ['codigo_activo' => ''])->assertOk();
        $this->patchJson("/api/equipment-units/{$third}", ['codigo_activo' => 'AF-9'])->assertOk();
        $this->assertSame([null, 'AF-9-02', 'AF-9-03'], $this->assetCodes($product));

        // En otro producto el mismo código va sin sufijo.
        $other = $this->product();
        $this->assertSame('AF-9', $this->addUnits($other, 1, ['codigo_activo' => 'AF-9'])[0]['codigo_activo']);
    }

    public function test_bulk_creation_numbers_the_asset_code_and_it_is_searchable(): void
    {
        $product = $this->product();
        $tag = 'AF'.random_int(100000, 999999);
        $this->addUnits($product, 2, ['codigo_activo' => $tag]);

        $this->assertSame(["{$tag}-01", "{$tag}-02"], $this->assetCodes($product));
        $this->getJson("/api/equipment-units?search={$tag}")->assertOk()->assertJsonCount(2, 'data');
        $this->getJson("/api/products?search={$tag}")->assertOk()->assertJsonPath('data.0.id', $product->id);

        $response = $this->get("/api/products/export?search={$tag}")->assertOk();
        $this->assertSame(["{$tag}-01", "{$tag}-02"], array_column($this->xlsxRecords($response, 'Unidades'), 'Código de activo'));
    }

    public function test_asset_code_of_a_unit_is_validated(): void
    {
        $product = $this->product();
        $unit = $this->addUnits($product, 1)[0]['id'];

        $this->patchJson("/api/equipment-units/{$unit}", ['codigo_activo' => 'AF 1'])
            ->assertUnprocessable()->assertJsonValidationErrors('codigo_activo');
        $this->postJson("/api/products/{$product->id}/units", ['cajon_id' => $this->cajon->id, 'codigo_activo' => str_repeat('A', 31)])
            ->assertUnprocessable()->assertJsonValidationErrors('codigo_activo');
    }

    public function test_supply_converted_to_equipment_moves_its_asset_code_to_the_units(): void
    {
        $product = $this->product(Product::TYPE_SUPPLY);
        $product->update(['quantity' => 2, 'cajon_id' => $this->cajon->id, 'codigo_activo' => 'AF-7']);

        $this->patchJson("/api/products/{$product->id}", ['type' => Product::TYPE_EQUIPMENT])
            ->assertOk()->assertJsonPath('data.codigo_activo', null);

        $this->assertSame(['AF-7-01', 'AF-7-02'], $this->assetCodes($product));
    }

    public function test_migration_renumbers_existing_system_codes_by_creation_order(): void
    {
        $product = $this->product();
        $number = fn (int $n): string => sprintf('EQP-AP-9%05d', $n);
        $units = collect([1, 2])->map(fn (int $n) => EquipmentUnit::factory()->create(['product_id' => $product->id, 'code' => $number($n)]));
        $manual = EquipmentUnit::factory()->create(['product_id' => $product->id, 'code' => 'MANUAL-'.uniqid()]);

        (require database_path('migrations/2026_11_28_000001_add_unit_code_suffixes_and_unit_asset_codes.php'))->renumber();

        $this->assertSame("{$number(1)}-01", $units[0]->refresh()->code);
        $this->assertSame("{$number(1)}-02", $units[1]->refresh()->code);
        $this->assertSame($manual->code, $manual->fresh()->code);
        $this->assertSame($number(1), $product->refresh()->unit_code_base);
        app(EquipmentUnitService::class)->createUnits($product, 1, ['cajon_id' => $this->cajon->id], null);
        $this->assertDatabaseHas('equipment_units', ['code' => "{$number(1)}-03"]);
    }
}
