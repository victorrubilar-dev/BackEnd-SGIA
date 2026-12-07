<?php

namespace Tests\Feature;

use App\Mail\ReportSubscriptionMail;
use App\Models\AuditLog;
use App\Models\Product;
use App\Models\ReportSubscription;
use App\Models\User;
use App\Reports\ReportRoutes;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** `POST /api/me/reports/email`: «Enviar por correo» junto a «Descargar Excel» en /reportes. */
class ReportEmailTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        Mail::fake();
        $this->travelTo('2026-12-07 18:00:00');
    }

    private function actingAsRole(string $role): User
    {
        $user = User::factory()->create(['role' => $role, 'is_active' => true]);
        Sanctum::actingAs($user);

        return $user;
    }

    private function payload(string $reportId, array $extra = []): array
    {
        return ['report_id' => $reportId, 'title' => 'Reporte', 'path' => ReportRoutes::path($reportId), 'params' => [], 'from' => '2026-11-01', 'to' => '2026-11-30', ...$extra];
    }

    public function test_sends_the_report_now_to_the_user_email_without_saving_a_subscription(): void
    {
        $user = $this->actingAsRole(User::ROLE_DIRECTOR);
        Product::factory()->create(['name' => 'Cable enviado', 'type' => 'insumo']);

        $this->postJson('/api/me/reports/email', $this->payload('inventario', ['params' => ['search' => 'Cable enviado']]))
            ->assertOk()->assertJsonPath('message', "El reporte se envió a {$user->email}.");

        $mail = Mail::sent(ReportSubscriptionMail::class)->sole();
        $mail->assertHasTo($user->email);
        $this->assertSame('attachment', $mail->delivery);
        $this->assertStringContainsString('este es tu reporte solicitado', $mail->render());
        $this->assertSame(0, ReportSubscription::count());
        $audit = AuditLog::where('user_id', $user->id)->where('action', AuditLog::REPORT_EMAIL_ACTION)->sole();
        $this->assertNull($audit->new_values['subscription_id']);
    }

    public function test_period_reports_use_the_period_of_the_screen(): void
    {
        $this->actingAsRole(User::ROLE_DIRECTOR);

        $this->postJson('/api/me/reports/email', $this->payload('informe-periodo', ['from' => '2026-10-05', 'to' => '2026-10-20']))->assertOk();

        $mail = Mail::sent(ReportSubscriptionMail::class)->sole();
        $mail->assertHasSubject('SGIA · Reporte · 05-10-2026 a 20-10-2026');
        $html = $mail->render();
        $this->assertStringContainsString('Período:</strong> 05-10-2026 a 20-10-2026', $html);
        $this->assertStringNotContainsString('Mis suscripciones', $html, 'un envío único no se pausa ni se quita');
    }

    public function test_teacher_cannot_send_reports(): void
    {
        $this->actingAsRole(User::ROLE_TEACHER);

        $this->postJson('/api/me/reports/email', $this->payload('inventario'))->assertForbidden();
        Mail::assertNothingSent();
    }

    public function test_role_without_access_to_the_report_gets_422_and_nothing_is_sent(): void
    {
        $this->actingAsRole(User::ROLE_ADMIN);

        $this->postJson('/api/me/reports/email', $this->payload('inventario'))->assertUnprocessable()->assertJsonValidationErrors('report_id');
        Mail::assertNothingSent();
    }

    public function test_validation(): void
    {
        $this->actingAsRole(User::ROLE_DIRECTOR);

        $this->postJson('/api/me/reports/email', $this->payload('inventario', ['from' => null]))->assertUnprocessable()->assertJsonValidationErrors('from');
        $this->postJson('/api/me/reports/email', $this->payload('inventario', ['to' => '2026-10-01']))->assertUnprocessable()->assertJsonValidationErrors('to');
        $this->postJson('/api/me/reports/email', $this->payload('inventario', ['path' => '/users']))->assertUnprocessable()->assertJsonValidationErrors('path');
        Mail::assertNothingSent();
    }
}
