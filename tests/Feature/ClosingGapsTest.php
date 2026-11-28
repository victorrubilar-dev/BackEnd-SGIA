<?php

namespace Tests\Feature;

use App\Models\Career;
use App\Models\Product;
use App\Models\Storeroom;
use App\Models\User;
use App\Notifications\NewLoanRequestNotification;
use App\Services\LoanService;
use App\Services\StockAlertService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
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

    public function test_catalogs_are_deactivated_and_hidden_for_new_records(): void
    {
        Sanctum::actingAs($this->user(User::ROLE_ADMIN));

        $id = $this->postJson('/api/categories', ['name' => 'Categoría de baja E2E'])->assertCreated()->json('data.id');
        $this->patchJson("/api/categories/{$id}", ['is_active' => false])->assertOk()->assertJsonPath('data.is_active', false);

        $listed = fn (string $query) => collect($this->getJson("/api/categories?search=baja E2E{$query}")->assertOk()->json('data'))->pluck('id')->all();
        $this->assertSame([], $listed(''));
        $this->assertSame([$id], $listed('&include_inactive=1'));

        $this->patchJson('/api/storerooms/'.Storeroom::default()->id, ['is_active' => false])->assertStatus(422);

        Sanctum::actingAs($this->user(User::ROLE_WAREHOUSE));
        $this->postJson('/api/products', ['name' => 'X', 'quantity' => 1, 'category_id' => $id])->assertStatus(422)->assertJsonValidationErrors('category_id');
        $this->postJson('/api/categories', ['name' => 'No'])->assertForbidden();
    }

    public function test_admin_configures_alert_margin_and_hours(): void
    {
        $values = ['stock_warning_margin' => 0, 'weekday_open' => '09:00', 'weekday_close' => '18:00', 'saturday_open' => '09:00', 'saturday_close' => '13:00'];
        $product = Product::factory()->supply()->create(['quantity' => 12, 'stock_minimo' => 10]);
        $alerts = app(StockAlertService::class);
        $this->assertNotNull($alerts->levelFor($product));

        Sanctum::actingAs($this->user(User::ROLE_TEACHER));
        $this->getJson('/api/settings')->assertOk()->assertJsonPath('data.stock_warning_margin', 5);
        $this->putJson('/api/settings', $values)->assertForbidden();

        Sanctum::actingAs($this->user(User::ROLE_ADMIN));
        $this->putJson('/api/settings', ['weekday_close' => '07:00'] + $values)->assertStatus(422);
        $this->putJson('/api/settings', $values)->assertOk()->assertJsonPath('data.weekday_close', '18:00');
        $this->assertNull($alerts->levelFor($product));
    }

    public function test_product_photo_upload_and_least_demanded_products(): void
    {
        Storage::fake('local');
        $product = Product::factory()->supply()->create(['name' => 'AAA sin préstamos']);
        Sanctum::actingAs($this->user(User::ROLE_WAREHOUSE));

        $this->getJson("/api/products/{$product->id}/photo")->assertNotFound();
        $this->post("/api/products/{$product->id}/photo", ['photo' => UploadedFile::fake()->create('f.jpg', 20, 'image/jpeg')], ['Accept' => 'application/json'])->assertCreated();
        $this->get("/api/products/{$product->id}/photo")->assertOk();
        $this->getJson("/api/products/{$product->id}")->assertJsonPath('data.has_photo', true);

        $this->getJson('/api/products/least-demanded')->assertOk()->assertJsonPath('data.0.lent', 0);

        Sanctum::actingAs($this->user(User::ROLE_TEACHER));
        $this->post("/api/products/{$product->id}/photo", [], ['Accept' => 'application/json'])->assertForbidden();
    }

    public function test_warehouse_uploads_invoice_draft_without_budget_and_cannot_confirm(): void
    {
        Storage::fake('local');
        $file = UploadedFile::fake()->create('f.pdf', 10, 'application/pdf');
        Sanctum::actingAs($this->user(User::ROLE_WAREHOUSE));

        $response = $this->post('/api/invoice-intakes', ['file' => $file], ['Accept' => 'application/json'])
            ->assertCreated()->assertJsonPath('data.status', 'borrador')->assertJsonMissingPath('data.annual_budget');
        $id = $response->json('data.id');

        $this->getJson("/api/invoice-intakes/{$id}")->assertForbidden();
        $this->postJson("/api/invoice-intakes/{$id}/confirm", [])->assertForbidden();
        $this->post('/api/invoice-intakes', ['file' => $file, 'purchase_request_code' => 'SC-2026-0001'], ['Accept' => 'application/json'])
            ->assertStatus(422);
    }
}
