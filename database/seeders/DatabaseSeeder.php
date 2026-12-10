<?php

namespace Database\Seeders;

use App\Models\Product;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class DatabaseSeeder extends Seeder
{
    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        // Catálogos base: también en producción y antes de crear usuarios.
        $this->call([
            RoleSeeder::class,
            StoreroomSeeder::class,
            CareerSeeder::class,
            CodeSequenceSeeder::class,
            ChartTemplateSeeder::class,
        ]);

        $password = config('sgia.seed_admin_password')
            ?? (app()->isProduction() ? null : 'Admin1234!');

        if ($password === null) {
            $this->command?->warn('Producción: define SEED_ADMIN_PASSWORD para crear el administrador inicial.');

            return;
        }

        User::updateOrCreate(
            ['email' => 'admin@sgia.cl'],
            [
                'name' => 'Administrador SGIA',
                'password' => Hash::make($password),
                'role' => User::ROLE_ADMIN,
                'area' => 'Informática',
                'is_active' => true,
            ]
        );

        // Datos de demostración: nunca en producción.
        if (app()->isProduction()) {
            return;
        }

        // Un usuario de prueba por rol (misma contraseña que el admin)
        foreach ([
            config('sgia.seed_director_email') => ['Director de Carrera', User::ROLE_DIRECTOR],
            'panol@sgia.cl' => ['Pañolero', User::ROLE_WAREHOUSE],
            config('sgia.seed_teacher_email') => [config('sgia.seed_teacher_name'), User::ROLE_TEACHER],
        ] as $email => [$name, $role]) {
            User::updateOrCreate(
                ['email' => $email],
                [
                    'name' => $name,
                    'password' => Hash::make($password),
                    'role' => $role,
                    'area' => 'Informática',
                    'is_active' => true,
                ]
            );
        }

        // Sede Temuco completa para la demostración (DemoSeeder), solo en local y con la BD sin productos (no en tests).
        if (app()->environment('local') && ! Product::exists()) {
            $this->call(DemoSeeder::class);
        }
    }
}
