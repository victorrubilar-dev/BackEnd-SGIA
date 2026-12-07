<?php

return [

    // Contraseña del administrador inicial. En producción no se siembra sin ella.
    'seed_admin_password' => env('SEED_ADMIN_PASSWORD'),
    // Cuenta del director de prueba (DatabaseSeeder y DemoSeeder). En el sitio de la defensa, un Gmail propio para que
    // sus correos (reportes, avisos) le lleguen directo (deploy-aws/README.md).
    'seed_director_email' => env('SEED_DIRECTOR_EMAIL', 'director@sgia.cl'),
    'seed_director_name' => env('SEED_DIRECTOR_NAME', 'Claudio Riquelme Fuentes'),
    'seed_director_run' => env('SEED_DIRECTOR_RUN'),

    // Mínimo recomendado de proveedores que responden una cotización antes de comprar (no bloquea: pide un motivo).
    'min_quotations' => (int) env('MIN_QUOTATIONS', 3),

    // URL del panel web, para los enlaces de los correos (docs/suscripcion-reportes.md).
    'frontend_url' => rtrim((string) env('FRONTEND_URL', env('APP_URL', 'http://localhost:5173')), '/'),

];
