<?php

return [

    // Contraseña del administrador inicial. En producción no se siembra sin ella.
    'seed_admin_password' => env('SEED_ADMIN_PASSWORD'),
    // Cuenta del director de prueba (DatabaseSeeder y DemoSeeder). En el sitio de la defensa, un Gmail propio para que
    // sus correos (reportes, avisos) le lleguen directo (deploy-aws/README.md).
    'seed_director_email' => env('SEED_DIRECTOR_EMAIL', 'davidrubilar0106@gmail.com'),
    'seed_director_name' => env('SEED_DIRECTOR_NAME', 'Victor Rubilar'),
    'seed_director_run' => env('SEED_DIRECTOR_RUN'),
    // Cuenta del docente de prueba (DatabaseSeeder y DemoSeeder), con correo real para recibir sus avisos.
    'seed_teacher_email' => env('SEED_TEACHER_EMAIL', 'alerrsi2005@gmail.com'),
    'seed_teacher_name' => env('SEED_TEACHER_NAME', 'Alexis Salazar'),

    // Mínimo recomendado de proveedores que responden una cotización antes de comprar (no bloquea: pide un motivo).
    'min_quotations' => (int) env('MIN_QUOTATIONS', 3),

    // URL del panel web, para los enlaces de los correos (docs/suscripcion-reportes.md).
    'frontend_url' => rtrim((string) env('FRONTEND_URL', env('APP_URL', 'http://localhost:5173')), '/'),

];
