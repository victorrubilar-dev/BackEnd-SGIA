<?php

namespace Tests\Feature;

use App\Models\Cajon;
use App\Models\Career;
use App\Models\EquipmentUnit;
use App\Models\Loan;
use App\Models\LoanItem;
use App\Models\Location;
use App\Models\Product;
use App\Models\Storeroom;
use App\Models\User;
use App\Services\EquipmentUnitService;
use App\Services\LoanStateMachine;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Reserva de unidades por horario con margen de 30 minutos (`docs/reserva-por-horario.md`).
 */
class LoanReservationTest extends TestCase
{
    use DatabaseTransactions;

    private Storeroom $storeroom;

    private Product $product;

    /** @var Collection<int, EquipmentUnit> TP-01 … TP-04 */
    private Collection $units;

    private string $day;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        $this->storeroom = Storeroom::default();
        Sanctum::actingAs(User::factory()->create(['role' => User::ROLE_WAREHOUSE, 'is_active' => true]));

        $this->product = Product::factory()->create(['type' => Product::TYPE_EQUIPMENT, 'quantity' => 0, 'stock_minimo' => 0]);
        $location = Location::factory()->create(['storeroom_id' => $this->storeroom->id, 'tipo' => Location::TIPO_SALA]);
        $box = Cajon::factory()->create(['location_id' => $location->id]);
        $this->units = EquipmentUnit::factory()->count(4)->create(['product_id' => $this->product->id, 'cajon_id' => $box->id]);
        app(EquipmentUnitService::class)->syncProductCounters($this->product);
        $this->day = today('America/Santiago')->addDay()->toDateString();
    }

    /**
     * @return array{0: Loan, 1: LoanItem}
     */
    private function classLoan(string $start, string $end, int $quantity = 2): array
    {
        $loan = Loan::factory()->create([
            'storeroom_id' => $this->storeroom->id,
            'loan_date' => $this->day,
            'due_date' => $this->day,
            'start_time' => $start,
            'end_time' => $end,
        ]);
        $item = LoanItem::create(['loan_id' => $loan->id, 'product_id' => $this->product->id, 'name' => $this->product->name, 'quantity' => $quantity]);

        return [$loan, $item];
    }

    /**
     * @param  array<int, int>  $unitIds
     */
    private function approve(Loan $loan, LoanItem $item, array $unitIds)
    {
        return $this->postJson("/api/loans/{$loan->id}/approve", ['items' => [['item_id' => $item->id, 'unit_ids' => $unitIds]]]);
    }

    /** @return array<int, int> */
    private function ids(int ...$positions): array
    {
        return array_map(fn (int $i) => $this->units[$i]->id, $positions);
    }

    public function test_a_unit_is_protected_for_30_minutes_around_another_class(): void
    {
        // Clase 1: 17:00-18:00 con TP-01 y TP-02.
        [$first, $firstItem] = $this->classLoan('17:00', '18:00');
        $this->approve($first, $firstItem, $this->ids(0, 1))->assertOk();

        // Clase 2: 18:10-19:10, solo 10 minutos después: TP-01 y TP-02 no se ofrecen.
        [$second, $secondItem] = $this->classLoan('18:10', '19:10');
        $review = $this->getJson("/api/loans/{$second->id}/review")
            ->assertOk()
            ->assertJsonPath('data.items.0.available_quantity', 2)
            ->assertJsonPath('data.can_approve', true);
        $this->assertSame($this->ids(2, 3), array_column($review->json('data.items.0.suggested_units'), 'id'));

        $this->approve($second, $secondItem, $this->ids(1, 2))->assertUnprocessable();

        // Clase 3: 18:30, justo al terminar el margen, sí puede llevar TP-02.
        [$third, $thirdItem] = $this->classLoan('18:30', '19:30', 1);
        $this->approve($third, $thirdItem, $this->ids(1))->assertOk();
    }

    public function test_approving_only_reserves_and_delivery_swaps_a_unit_that_was_not_returned(): void
    {
        [$first, $firstItem] = $this->classLoan('17:00', '18:00', 1);
        $this->approve($first, $firstItem, $this->ids(1))->assertOk();
        $this->assertSame(EquipmentUnit::STATUS_AVAILABLE, $this->units[1]->fresh()->status);

        [$later, $laterItem] = $this->classLoan('19:00', '20:00', 1);
        $this->approve($later, $laterItem, $this->ids(1))->assertOk();

        // La clase 1 se lleva TP-02 y el profesor aún no lo devuelve.
        $this->postJson("/api/loans/{$first->id}/deliver")->assertOk();
        $this->assertSame(EquipmentUnit::STATUS_ON_LOAN, $this->units[1]->fresh()->status);

        $review = $this->getJson("/api/loans/{$later->id}/review")
            ->assertOk()
            ->assertJsonPath('data.can_approve', true)
            ->assertJsonPath('data.items.0.missing_units.0.id', $this->units[1]->id);
        $proposed = $review->json('data.items.0.suggested_units.0.id');
        $this->assertNotSame($this->units[1]->id, $proposed);

        $this->postJson("/api/loans/{$later->id}/deliver")
            ->assertUnprocessable()
            ->assertJsonValidationErrors('items');

        $this->postJson("/api/loans/{$later->id}/deliver", ['items' => [['item_id' => $laterItem->id, 'unit_ids' => [$proposed]]]])
            ->assertOk();
        $this->assertSame([$proposed], $laterItem->units()->pluck('equipment_units.id')->all());
        $this->assertSame(LoanStateMachine::STATUS_PROCESSED, $later->fresh()->status);
    }

    public function test_a_request_can_count_a_unit_that_is_on_loan_now_but_free_at_that_time(): void
    {
        EquipmentUnit::whereKey($this->ids(0, 1, 2))->update(['status' => EquipmentUnit::STATUS_ON_LOAN]);
        [$loan] = $this->classLoan('10:00', '11:00', 3);

        $this->getJson("/api/loans/{$loan->id}/review")
            ->assertOk()
            ->assertJsonPath('data.items.0.available_quantity', 4)
            // Lo que ya está en el pañol va primero.
            ->assertJsonPath('data.items.0.suggested_units.0.id', $this->units[3]->id);
    }

    public function test_checkout_cannot_take_a_unit_reserved_for_a_class_starting_within_the_margin(): void
    {
        $now = CarbonImmutable::parse("{$this->day} 10:00", 'America/Santiago');
        $this->travelTo($now);
        [$soon, $soonItem] = $this->classLoan('10:20', '11:20', 1);
        $this->approve($soon, $soonItem, $this->ids(0))->assertOk();
        [$later, $laterItem] = $this->classLoan('12:00', '13:00', 1);
        $this->approve($later, $laterItem, $this->ids(1))->assertOk();

        $checkout = fn (array $unitIds) => $this->postJson('/api/loans/checkout', [
            'borrower_name' => 'Pedro Alumno', 'subject' => 'Redes', 'career_id' => Career::factory()->create()->id,
            'room' => 'Lab 1', 'loan_date' => $this->day,
            'items' => [['product_id' => $this->product->id, 'quantity' => 1, 'unit_ids' => $unitIds]],
        ]);

        $checkout($this->ids(0))->assertUnprocessable();
        $checkout($this->ids(1))->assertCreated();
        $this->assertSame(EquipmentUnit::STATUS_ON_LOAN, $this->units[1]->fresh()->status);
    }
}
