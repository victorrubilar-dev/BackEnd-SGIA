<?php

namespace Tests\Feature;

use App\Models\Cajon;
use App\Models\Career;
use App\Models\Category;
use App\Models\Location;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Carga masiva de inventario (docs/carga-masiva-inventario.md). */
class ProductImportTest extends TestCase
{
    use DatabaseTransactions;

    private Category $category;

    private Cajon $cajon;

    private Location $location;

    protected function setUp(): void
    {
        parent::setUp();
        $this->category = Category::create(['name' => 'Redes de prueba import']);
        Career::firstWhere('code', 'IC') ?? Career::factory()->create(['name' => 'Carrera Import', 'code' => 'IC']);
        $this->location = Location::factory()->create(['nombre' => 'Sala Import', 'sala' => 'Sala Import']);
        $this->cajon = Cajon::factory()->create(['location_id' => $this->location->id, 'codigo' => 'IMP-1']);
        Sanctum::actingAs(User::factory()->create(['role' => User::ROLE_WAREHOUSE, 'is_active' => true]));
    }

    private function row(int $number, array $values): array
    {
        return $values + ['row' => $number, 'category' => 'redes de prueba import', 'career' => 'IC'];
    }

    public function test_preview_reports_new_matching_and_invalid_rows_without_writing(): void
    {
        $existing = Product::factory()->create(['name' => 'Conector RJ45 Import', 'barcode' => 'IMP-0001', 'type' => 'insumo']);
        $before = Product::count();

        $response = $this->postJson('/api/products/import/preview', ['rows' => [
            $this->row(2, ['name' => 'Cable (5 m) "Cat6"', 'type' => 'Insumo', 'quantity' => '1.500']),
            $this->row(3, ['name' => 'Otro nombre', 'type' => 'insumo', 'quantity' => '3', 'barcode' => 'imp-0001']),
            $this->row(4, ['name' => 'conector  rj45 import', 'type' => 'insumo', 'quantity' => '3']),
            $this->row(5, ['name' => '<script>', 'type' => 'cosa', 'quantity' => 'dos', 'category' => 'Inexistente']),
        ]])->assertOk();

        $response->assertJsonPath('rows.0.status', 'nueva')
            ->assertJsonPath('rows.1.status', 'coincide')
            ->assertJsonPath('rows.1.match.id', $existing->id)
            ->assertJsonPath('rows.2.status', 'posible')
            ->assertJsonPath('rows.3.status', 'error')
            ->assertJsonPath('unknown.category.0', 'Inexistente');
        $this->assertSame($before, Product::count());
    }

    public function test_import_creates_supplies_and_equipment_with_units_and_applies_actions(): void
    {
        $supply = Product::factory()->create(['name' => 'Fusible Import', 'barcode' => 'IMP-0002', 'type' => 'insumo', 'quantity' => 4]);

        $this->postJson('/api/products/import', [
            'assignments' => ['category' => ['Redes viejas' => $this->category->id]],
            'rows' => [
                $this->row(2, ['name' => 'Switch Import', 'type' => 'equipo', 'quantity' => '2', 'category' => 'Redes viejas', 'location' => 'Sala Import', 'cajon' => 'imp-1']),
                $this->row(3, ['name' => 'Fusible Import', 'quantity' => '6', 'barcode' => 'IMP-0002', 'type' => 'insumo', 'action' => 'sumar']),
                $this->row(4, ['name' => 'Sin cajón', 'type' => 'equipo', 'quantity' => '1']),
            ],
        ])->assertOk()
            ->assertJsonPath('created', 1)
            ->assertJsonPath('added', 1)
            ->assertJsonPath('errors.0.row', 4);

        $switch = Product::where('name', 'Switch Import')->firstOrFail();
        $this->assertSame(2, $switch->units()->count());
        $this->assertSame($this->cajon->id, $switch->units()->first()->cajon_id);
        $this->assertSame(10, $supply->fresh()->quantity);
        $this->assertDatabaseMissing('products', ['name' => 'Sin cajón']);
    }

    public function test_matches_are_skipped_by_default_and_update_keeps_quantity(): void
    {
        $supply = Product::factory()->create(['name' => 'Cinta Import', 'barcode' => 'IMP-0003', 'type' => 'insumo', 'quantity' => 4, 'stock_minimo' => 1]);
        $row = $this->row(2, ['name' => 'Cinta Import', 'quantity' => '99', 'barcode' => 'IMP-0003', 'type' => 'insumo', 'stock_minimo' => '7']);

        $this->postJson('/api/products/import', ['rows' => [$row]])->assertOk()->assertJsonPath('skipped', 1);
        $this->assertSame(1, $supply->fresh()->stock_minimo);

        $this->postJson('/api/products/import', ['rows' => [$row + ['action' => 'actualizar']]])->assertOk()->assertJsonPath('updated', 1);
        $this->assertSame([4, 7], [$supply->fresh()->quantity, $supply->fresh()->stock_minimo]);
    }

    public function test_asset_code_goes_to_equipment_units_and_not_to_supplies(): void
    {
        $this->postJson('/api/products/import', ['rows' => [
            $this->row(2, ['name' => 'Router Import', 'type' => 'equipo', 'quantity' => '1', 'location' => 'Sala Import', 'cajon' => 'imp-1', 'codigo_activo' => 'af-imp']),
            $this->row(3, ['name' => 'Cable Import', 'type' => 'insumo', 'quantity' => '5', 'codigo_activo' => 'AF-IMP-2']),
        ]])->assertOk()
            ->assertJsonPath('created', 1)
            ->assertJsonPath('errors.0.row', 3);

        $router = Product::where('name', 'Router Import')->firstOrFail();
        $this->assertNull($router->codigo_activo);
        $this->assertSame('AF-IMP', $router->units()->first()->codigo_activo);
        $this->assertDatabaseMissing('products', ['name' => 'Cable Import']);
    }

    public function test_only_warehouse_and_director_can_import(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => User::ROLE_TEACHER]));

        $this->postJson('/api/products/import/preview', ['rows' => [['row' => 1]]])->assertForbidden();
        $this->postJson('/api/products/import', ['rows' => [['row' => 1]]])->assertForbidden();
    }
}
