<?php

namespace Tests\Feature;

use App\Models\Cajon;
use App\Models\Estante;
use App\Models\Location;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class LocationAndCajonCrudTest extends TestCase
{
    use DatabaseTransactions;

    protected User $admin;

    protected User $warehouse;

    protected User $teacher;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create([
            'email' => 'admin_loc_'.uniqid().'@inacap.cl',
            'role' => User::ROLE_DIRECTOR,
            'is_active' => true,
        ]);

        $this->warehouse = User::factory()->create([
            'email' => 'panol_loc_'.uniqid().'@inacap.cl',
            'role' => User::ROLE_WAREHOUSE,
            'is_active' => true,
        ]);

        $this->teacher = User::factory()->create([
            'email' => 'profe_loc_'.uniqid().'@inacap.cl',
            'role' => User::ROLE_TEACHER,
            'is_active' => true,
        ]);
    }

    public function test_can_list_and_filter_locations(): void
    {
        Sanctum::actingAs($this->teacher);

        $loc = Location::factory()->create([
            'nombre' => 'Sala Multimedia 404',
            'tipo' => Location::TIPO_SALA,
        ]);

        $response = $this->getJson('/api/locations?search=Multimedia');

        $response->assertStatus(200);
        $response->assertJsonFragment(['nombre' => 'Sala Multimedia 404']);
    }

    public function test_warehouse_can_create_location_with_audit(): void
    {
        Sanctum::actingAs($this->warehouse);

        $response = $this->postJson('/api/locations', [
            'nombre' => 'Pañol de Automatización',
            'tipo' => 'panol',
            'descripcion' => 'Sector de PLC y neumática',
        ]);

        $response->assertStatus(201);
        $response->assertJson([
            'data' => [
                'nombre' => 'Pañol de Automatización',
                'tipo' => 'panol',
                'created_by' => $this->warehouse->id,
                'updated_by' => $this->warehouse->id,
            ],
        ]);

        $this->assertDatabaseHas('locations', [
            'nombre' => 'Pañol de Automatización',
            'tipo' => 'panol',
            'created_by' => $this->warehouse->id,
        ]);
    }

    public function test_warehouse_can_create_cajon_inside_location_with_audit(): void
    {
        Sanctum::actingAs($this->warehouse);

        $location = Location::factory()->create(['nombre' => 'Pañol B']);

        $response = $this->postJson('/api/cajones', [
            'location_id' => $location->id,
            'codigo' => 'Gaveta-PLC1',
            'descripcion' => 'Módulos Siemens S7-1200',
        ]);

        $response->assertStatus(201);
        $response->assertJson([
            'data' => [
                'codigo' => 'Gaveta-PLC1',
                'location_id' => $location->id,
                'created_by' => $this->warehouse->id,
                'updated_by' => $this->warehouse->id,
            ],
        ]);

        $this->assertDatabaseHas('cajones', [
            'location_id' => $location->id,
            'codigo' => 'Gaveta-PLC1',
            'created_by' => $this->warehouse->id,
        ]);
    }

    public function test_cajon_without_codigo_gets_next_automatic_code(): void
    {
        Sanctum::actingAs($this->warehouse);

        $location = Location::factory()->create();
        $estante = Estante::factory()->create(['location_id' => $location->id, 'codigo' => 'EST-A1']);
        Cajon::factory()->create(['location_id' => $location->id, 'estante_id' => $estante->id, 'codigo' => 'a1 2']);
        Cajon::factory()->create(['location_id' => $location->id, 'codigo' => 'CAJ-1']);

        $this->postJson('/api/cajones', ['location_id' => $location->id, 'estante_id' => $estante->id])
            ->assertCreated()->assertJsonPath('data.codigo', 'A1-3');
        $this->postJson('/api/cajones', ['location_id' => $location->id, 'codigo' => ''])
            ->assertCreated()->assertJsonPath('data.codigo', 'CAJ-2');

        $other = Location::factory()->create();
        $this->postJson('/api/cajones', ['location_id' => $other->id])
            ->assertCreated()->assertJsonPath('data.codigo', 'CAJ-1');
    }

    public function test_duplicate_cajon_code_in_same_location_is_rejected(): void
    {
        Sanctum::actingAs($this->warehouse);

        $location = Location::factory()->create();
        Cajon::factory()->create([
            'location_id' => $location->id,
            'codigo' => 'Cajon-X',
        ]);

        $response = $this->postJson('/api/cajones', [
            'location_id' => $location->id,
            'codigo' => 'Cajon-X',
        ]);

        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['codigo']);
    }

    public function test_admin_can_create_and_update_location_but_not_delete(): void
    {
        Sanctum::actingAs(User::factory()->create([
            'email' => 'ad_loc_'.uniqid().'@inacap.cl',
            'role' => User::ROLE_ADMIN,
            'is_active' => true,
        ]));

        $id = $this->postJson('/api/locations', ['nombre' => 'Sala Admin', 'tipo' => 'sala'])
            ->assertCreated()->json('data.id');
        $this->patchJson("/api/locations/{$id}", ['nombre' => 'Sala Admin 2'])
            ->assertOk()->assertJsonPath('data.nombre', 'Sala Admin 2');
        $this->deleteJson("/api/locations/{$id}")->assertForbidden();
    }

    public function test_teacher_cannot_create_locations_or_cajones(): void
    {
        Sanctum::actingAs($this->teacher);

        $this->postJson('/api/locations', [
            'nombre' => 'Sala Hack',
        ])->assertStatus(403);

        $location = Location::factory()->create();

        $this->postJson('/api/cajones', [
            'location_id' => $location->id,
            'codigo' => 'Cajon-Hack',
        ])->assertStatus(403);
    }

    public function test_warehouse_can_update_location_and_cajon(): void
    {
        Sanctum::actingAs($this->warehouse);

        $location = Location::factory()->create(['nombre' => 'Sala Vieja']);
        $cajon = Cajon::factory()->create(['location_id' => $location->id, 'codigo' => 'Cajon-Viejo']);

        $resLoc = $this->patchJson('/api/locations/'.$location->id, [
            'nombre' => 'Sala Renovada',
        ]);
        $resLoc->assertStatus(200);
        $this->assertEquals('Sala Renovada', $location->fresh()->nombre);
        $this->assertEquals($this->warehouse->id, $location->fresh()->updated_by);

        $resCajon = $this->patchJson('/api/cajones/'.$cajon->id, [
            'codigo' => 'Cajon-Nuevo',
        ]);
        $resCajon->assertStatus(200);
        $this->assertEquals('Cajon-Nuevo', $cajon->fresh()->codigo);
        $this->assertEquals($this->warehouse->id, $cajon->fresh()->updated_by);
    }

    public function test_cajon_with_products_cannot_be_deleted(): void
    {
        Sanctum::actingAs($this->admin);
        $cajon = Cajon::factory()->create();
        Product::factory()->create(['cajon_id' => $cajon->id]);

        $this->deleteJson('/api/cajones/'.$cajon->id)->assertStatus(422)->assertJsonPath('products_count', 1);
        $this->assertDatabaseHas('cajones', ['id' => $cajon->id]);
    }

    public function test_bulk_delete_rejects_blocked_cajones_unless_partial(): void
    {
        Sanctum::actingAs($this->admin);
        [$free, $busy] = [Cajon::factory()->create(), Cajon::factory()->create()];
        Product::factory()->create(['cajon_id' => $busy->id]);

        $this->postJson('/api/cajones/bulk-delete', ['ids' => [$free->id, $busy->id]])
            ->assertStatus(422)
            ->assertJsonPath('blocked_ids', [$busy->id])
            ->assertJsonPath('deletable_ids', [$free->id]);
        $this->assertDatabaseHas('cajones', ['id' => $free->id]);

        $this->postJson('/api/cajones/bulk-delete', ['ids' => [$free->id, $busy->id], 'partial' => true])
            ->assertOk()
            ->assertJsonPath('deleted_count', 1)
            ->assertJsonPath('partial', true);
        $this->assertDatabaseMissing('cajones', ['id' => $free->id]);
        $this->assertDatabaseHas('cajones', ['id' => $busy->id]);
    }

    public function test_bulk_delete_validates_and_is_restricted_by_role(): void
    {
        Sanctum::actingAs($this->admin);
        $this->postJson('/api/cajones/bulk-delete', ['ids' => []])->assertStatus(422);
        $this->postJson('/api/cajones/bulk-delete', ['ids' => [999999]])->assertStatus(422);

        $cajon = Cajon::factory()->create();
        Sanctum::actingAs($this->warehouse);
        $this->postJson('/api/cajones/bulk-delete', ['ids' => [$cajon->id]])->assertStatus(403);
        Sanctum::actingAs($this->teacher);
        $this->postJson('/api/cajones/bulk-delete', ['ids' => [$cajon->id]])->assertStatus(403);
    }

    public function test_cajon_can_be_assigned_to_an_estante_of_the_same_room_without_changing_barcode(): void
    {
        Sanctum::actingAs($this->warehouse);
        $location = Location::factory()->create();
        $estante = Estante::factory()->create(['location_id' => $location->id, 'codigo' => 'EST-A1']);
        $cajon = Cajon::factory()->create(['location_id' => $location->id, 'codigo' => 'R1']);
        $barcode = $cajon->fresh()->barcode;

        $this->patchJson("/api/cajones/{$cajon->id}", ['estante_id' => $estante->id])
            ->assertOk()
            ->assertJsonPath('data.estante_id', $estante->id)
            ->assertJsonPath('data.estante', ['id' => $estante->id, 'codigo' => 'EST-A1'])
            ->assertJsonPath('data.barcode', $barcode);

        $this->postJson('/api/cajones', ['location_id' => $location->id, 'codigo' => 'R2', 'estante_id' => $estante->id])
            ->assertCreated()
            ->assertJsonPath('data.estante.codigo', 'EST-A1');

        $this->patchJson("/api/cajones/{$cajon->id}", ['estante_id' => null])
            ->assertOk()
            ->assertJsonPath('data.estante_id', null);
    }

    public function test_cajon_rejects_estante_of_another_room(): void
    {
        Sanctum::actingAs($this->admin);
        $location = Location::factory()->create();
        $cajon = Cajon::factory()->create(['location_id' => $location->id]);
        $otherEstante = Estante::factory()->create();

        $this->patchJson("/api/cajones/{$cajon->id}", ['estante_id' => $otherEstante->id])
            ->assertUnprocessable()
            ->assertJsonPath('errors.estante_id.0', 'El estante no pertenece a la sala del cajón.');
        $this->postJson('/api/cajones', ['location_id' => $location->id, 'codigo' => 'R9', 'estante_id' => $otherEstante->id])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('estante_id');
        $this->patchJson("/api/cajones/{$cajon->id}", ['estante_id' => 999999])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('estante_id');
    }

    public function test_moving_cajon_to_another_room_clears_its_estante(): void
    {
        Sanctum::actingAs($this->warehouse);
        $location = Location::factory()->create();
        $estante = Estante::factory()->create(['location_id' => $location->id]);
        $cajon = Cajon::factory()->create(['location_id' => $location->id, 'estante_id' => $estante->id]);
        $target = Location::factory()->create();
        $targetEstante = Estante::factory()->create(['location_id' => $target->id]);

        $this->patchJson("/api/cajones/{$cajon->id}", ['location_id' => $target->id])
            ->assertOk()
            ->assertJsonPath('data.estante_id', null);

        // Con estante de la sala nueva en el mismo pedido, queda asignado.
        $this->patchJson("/api/cajones/{$cajon->id}", ['location_id' => $location->id, 'estante_id' => $estante->id])
            ->assertOk()
            ->assertJsonPath('data.estante_id', $estante->id);
        $this->assertNotSame($targetEstante->id, $cajon->fresh()->estante_id);
    }

    public function test_cajones_can_be_filtered_by_estante_or_without_estante(): void
    {
        Sanctum::actingAs($this->teacher);
        $location = Location::factory()->create();
        $estante = Estante::factory()->create(['location_id' => $location->id]);
        Cajon::factory()->create(['location_id' => $location->id, 'estante_id' => $estante->id, 'codigo' => 'EN-ESTANTE']);
        Cajon::factory()->create(['location_id' => $location->id, 'codigo' => 'SUELTO']);

        $this->getJson("/api/cajones?estante_id={$estante->id}")
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.codigo', 'EN-ESTANTE');
        $this->getJson("/api/cajones?location_id={$location->id}&sin_estante=1")
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.codigo', 'SUELTO');
    }

    public function test_warehouse_and_director_can_mark_a_cajon_as_full_and_back(): void
    {
        $cajon = Cajon::factory()->create();
        $this->assertFalse($cajon->fresh()->lleno);

        foreach ([$this->warehouse, $this->admin] as $user) {
            Sanctum::actingAs($user);
            $this->patchJson("/api/cajones/{$cajon->id}", ['lleno' => true])
                ->assertOk()->assertJsonPath('data.lleno', true);
            $this->assertTrue($cajon->fresh()->lleno);
            $this->assertEquals($user->id, $cajon->fresh()->updated_by);

            $this->patchJson("/api/cajones/{$cajon->id}", ['lleno' => false])
                ->assertOk()->assertJsonPath('data.lleno', false);
            $this->assertFalse($cajon->fresh()->lleno);
        }
    }

    public function test_marking_full_keeps_code_barcode_and_estante(): void
    {
        Sanctum::actingAs($this->warehouse);
        $location = Location::factory()->create();
        $estante = Estante::factory()->create(['location_id' => $location->id]);
        $cajon = Cajon::factory()->create(['location_id' => $location->id, 'estante_id' => $estante->id, 'codigo' => 'R1']);
        $barcode = $cajon->fresh()->barcode;

        $this->patchJson("/api/cajones/{$cajon->id}", ['lleno' => true])->assertOk();

        $fresh = $cajon->fresh();
        $this->assertSame('R1', $fresh->codigo);
        $this->assertSame($barcode, $fresh->barcode);
        $this->assertSame($estante->id, $fresh->estante_id);
    }

    public function test_full_state_validation_roles_and_default(): void
    {
        $cajon = Cajon::factory()->create();

        Sanctum::actingAs($this->warehouse);
        $this->patchJson("/api/cajones/{$cajon->id}", ['lleno' => 'quizas'])
            ->assertStatus(422)->assertJsonValidationErrors(['lleno']);

        $created = $this->postJson('/api/cajones', ['location_id' => $cajon->location_id, 'codigo' => 'NUEVO-1'])
            ->assertCreated()->assertJsonPath('data.lleno', false);
        $this->postJson('/api/cajones', ['location_id' => $cajon->location_id, 'codigo' => 'NUEVO-2', 'lleno' => true])
            ->assertCreated()->assertJsonPath('data.lleno', true);
        $this->getJson("/api/cajones/{$created->json('data.id')}")->assertOk()->assertJsonPath('data.lleno', false);

        $adminUser = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_active' => true]);
        foreach ([$this->teacher, $adminUser] as $user) {
            Sanctum::actingAs($user);
            $this->patchJson("/api/cajones/{$cajon->id}", ['lleno' => true])->assertForbidden();
        }
        $this->assertFalse($cajon->fresh()->lleno);
    }
}
