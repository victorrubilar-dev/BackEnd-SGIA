<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Con varias instancias de la API (deploy-aws/), onOneServer evita que cada tarea corra una vez por instancia.
Schedule::command('sanctum:prune-expired --hours=24')->daily()->onOneServer();

// Avisos de préstamos (vencen hoy / atrasados) y mantenciones próximas, cada mañana en Chile.
Schedule::command('sgia:send-reminders')->dailyAt('08:00')->timezone('America/Santiago')->onOneServer();

// Las unidades quedan `prestado` desde la aprobación y se liberan al terminar el horario del préstamo.
Schedule::command('sgia:release-expired-loans')->everyFiveMinutes()->withoutOverlapping()->onOneServer();

// Reportes suscritos por correo (docs/suscripcion-reportes.md), antes de los recordatorios.
Schedule::command('sgia:send-report-subscriptions')->dailyAt('07:00')->timezone('America/Santiago')->withoutOverlapping()->onOneServer();
