<?php

namespace Tests\Feature;

use App\Models\Career;
use App\Models\Product;
use App\Models\Storeroom;
use App\Models\User;
use App\Notifications\NewLoanRequestNotification;
use App\Services\LoanService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Brechas de la matriz de trazabilidad (docs/cierre-trazabilidad.md). */
class ClosingGapsTest extends TestCase
{
    use DatabaseTransactions;

    private function user(string $role, array $extra = []): User
    {
        return User::factory()->create(['role' => $role, 'is_active' => true] + $extra);
    }

    public function test_admin_reads_stock_alerts_but_cannot_resolve(): void
    {
        Sanctum::actingAs($this->user(User::ROLE_ADMIN));

        $this->getJson('/api/alerts/critical-stock')->assertOk();
        $this->patchJson('/api/alerts/1/resolve')->assertForbidden();
    }

    public function test_new_loan_request_notifies_the_storeroom_staff(): void
    {
        Notification::fake();
        $storeroom = Storeroom::default();
        $mine = $this->user(User::ROLE_WAREHOUSE, ['storeroom_id' => $storeroom->id]);
        $other = $this->user(User::ROLE_WAREHOUSE, ['storeroom_id' => Storeroom::factory()->create()->id]);
        $service = app(LoanService::class);
        $product = Product::factory()->supply()->create(['quantity' => 5]);
        $career = Career::first() ?? Career::factory()->create();

        $service->createRequest([
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'career_id' => $career->id,
            'subject' => 'Redes',
            'loan_date' => now()->toDateString(),
            'room' => 'Lab 1',
            'storeroom_id' => $storeroom->id,
        ], $this->user(User::ROLE_TEACHER));

        Notification::assertSentTo($mine, NewLoanRequestNotification::class);
        Notification::assertNotSentTo($other, NewLoanRequestNotification::class);
    }
}
