<?php

namespace Tests\Feature;

use App\Models\Cajon;
use App\Models\Location;
use App\Models\Product;
use App\Models\Storeroom;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** El pañolero ve su pañol y todas las salas, talleres y bodegas, pero no los pañoles de otro pañol. */
class StoreroomVisibilityTest extends TestCase
{
    use DatabaseTransactions;

    private Storeroom $mine;

    private Location $myPanol;

    private Location $otherPanol;

    private Location $classroom;

    private Product $mySupply;

    private Product $otherSupply;

    private Product $classroomSupply;

    protected function setUp(): void
    {
        parent::setUp();
        $this->mine = Storeroom::factory()->create(['name' => 'Pañol propio vis']);
        $other = Storeroom::factory()->create(['name' => 'Pañol ajeno vis']);
        $this->myPanol = Location::factory()->create(['nombre' => 'Pañol propio vis', 'tipo' => Location::TIPO_PANOL, 'storeroom_id' => $this->mine->id]);
        $this->otherPanol = Location::factory()->create(['nombre' => 'Pañol ajeno vis', 'tipo' => Location::TIPO_PANOL, 'storeroom_id' => $other->id]);
        // Una sala de clases del otro pañol: se ve igual.
        $this->classroom = Location::factory()->create(['nombre' => 'Sala vis', 'tipo' => Location::TIPO_SALA, 'storeroom_id' => $other->id]);

        $this->mySupply = $this->supply('Insumo propio vis', $this->myPanol);
        $this->otherSupply = $this->supply('Insumo ajeno vis', $this->otherPanol);
        $this->classroomSupply = $this->supply('Insumo sala vis', $this->classroom);
    }

    private function supply(string $name, Location $location): Product
    {
        $cajon = Cajon::factory()->create(['location_id' => $location->id]);

        return Product::factory()->create(['name' => $name, 'type' => Product::TYPE_SUPPLY, 'location_id' => $location->id, 'cajon_id' => $cajon->id]);
    }

    private function actingAsWarehouse(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => User::ROLE_WAREHOUSE, 'is_active' => true, 'storeroom_id' => $this->mine->id]));
    }

    public function test_warehouse_lists_only_its_storeroom_and_rooms(): void
    {
        $this->actingAsWarehouse();

        $names = collect($this->getJson('/api/products?search=vis&per_page=100')->assertOk()->json('data'))->pluck('name');
        $this->assertEqualsCanonicalizing(['Insumo propio vis', 'Insumo sala vis'], $names->all());

        $locations = collect($this->getJson('/api/locations?search=vis&per_page=100')->assertOk()->json('data'))->pluck('id');
        $this->assertEqualsCanonicalizing([$this->myPanol->id, $this->classroom->id], $locations->all());

        $cajones = collect($this->getJson('/api/cajones?per_page=100&location_id='.$this->otherPanol->id)->assertOk()->json('data'));
        $this->assertCount(0, $cajones);
    }

    public function test_warehouse_gets_404_for_items_of_another_storeroom(): void
    {
        $this->actingAsWarehouse();

        $this->getJson("/api/products/{$this->otherSupply->id}")->assertNotFound();
        $this->patchJson("/api/products/{$this->otherSupply->id}", ['name' => 'Cambiado'])->assertNotFound();
        $this->getJson("/api/locations/{$this->otherPanol->id}")->assertNotFound();
        $this->getJson("/api/cajones/{$this->otherSupply->cajon_id}")->assertNotFound();
        $this->getJson('/api/cajones/by-code/'.$this->otherSupply->cajon->barcode)->assertNotFound();

        $this->getJson("/api/products/{$this->mySupply->id}")->assertOk();
        $this->getJson("/api/products/{$this->classroomSupply->id}")->assertOk();
        $this->getJson("/api/locations/{$this->classroom->id}")->assertOk();
    }

    public function test_director_still_sees_every_storeroom(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => User::ROLE_DIRECTOR, 'is_active' => true]));

        $this->assertCount(3, $this->getJson('/api/products?search=vis&per_page=100')->assertOk()->json('data'));
        $this->getJson("/api/products/{$this->otherSupply->id}")->assertOk();
    }

    public function test_new_warehouse_user_needs_a_storeroom(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => User::ROLE_ADMIN, 'is_active' => true]));
        $user = ['name' => 'Pañolero vis', 'email' => 'panol.vis@sgia.cl', 'role' => User::ROLE_WAREHOUSE, 'password' => 'Clave1234', 'password_confirmation' => 'Clave1234'];

        $this->postJson('/api/users', $user)->assertUnprocessable()->assertJsonValidationErrors('storeroom_id');
        $this->postJson('/api/users', $user + ['storeroom_id' => $this->mine->id])->assertCreated();
    }
}
