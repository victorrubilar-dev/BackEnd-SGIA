<?php

namespace Tests\Feature;

use App\Models\Career;
use App\Models\Product;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class DatabaseSeederTest extends TestCase
{
    use DatabaseTransactions;

    /** Fuera de local solo los catálogos y las cuentas de prueba: la sede de demostración la arma DemoSeeder. */
    public function test_seeder_creates_catalogs_and_test_accounts_without_demo_data(): void
    {
        $this->seed();

        $this->assertDatabaseHas('users', ['email' => 'admin@sgia.cl', 'role_id' => Role::idFor(User::ROLE_ADMIN)]);
        $this->assertDatabaseHas('users', ['email' => 'panol@sgia.cl', 'role_id' => Role::idFor(User::ROLE_WAREHOUSE)]);
        $this->assertDatabaseHas('careers', ['name' => 'Analista Programador', 'level' => Career::LEVEL_TECHNICIAN]);
        $this->assertSame(0, Product::count());
    }

    public function test_director_account_uses_the_configured_email(): void
    {
        config(['sgia.seed_director_email' => 'director.demo@ejemplo.cl']);

        $this->seed();

        $this->assertSame(User::ROLE_DIRECTOR, User::where('email', 'director.demo@ejemplo.cl')->sole()->role);
        $this->assertFalse(User::where('email', 'director@sgia.cl')->exists());
    }

    public function test_seeder_is_idempotent(): void
    {
        $this->seed();
        $users = User::count();
        $careers = Career::count();

        $this->seed();

        $this->assertSame($users, User::count());
        $this->assertSame($careers, Career::count());
    }

    public function test_seeder_creates_nothing_in_production_without_admin_password(): void
    {
        $this->app['env'] = 'production';
        config(['sgia.seed_admin_password' => null]);
        $before = User::where('email', 'admin@sgia.cl')->value('password');

        $this->app->make(DatabaseSeeder::class)->run();

        // No crea ni modifica al administrador sin contraseña explícita.
        $this->assertSame($before, User::where('email', 'admin@sgia.cl')->value('password'));
    }

    public function test_seeder_in_production_creates_only_admin_with_given_password(): void
    {
        $this->app['env'] = 'production';
        config(['sgia.seed_admin_password' => 'Clave-Segura-9']);
        $before = User::count();

        $this->app->make(DatabaseSeeder::class)->run();

        $admin = User::where('email', 'admin@sgia.cl')->firstOrFail();
        $this->assertTrue(Hash::check('Clave-Segura-9', $admin->password));
        $this->assertSame($before + 1, User::count());
        $this->assertSame(0, Product::count());
    }
}
