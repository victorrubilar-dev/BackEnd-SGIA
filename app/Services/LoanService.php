<?php

namespace App\Services;

use App\Exceptions\InvalidLoanStatusTransition;
use App\Models\Cajon;
use App\Models\EquipmentUnit;
use App\Models\Loan;
use App\Models\LoanItem;
use App\Models\Location;
use App\Models\MaintenanceRecord;
use App\Models\Product;
use App\Models\Storeroom;
use App\Models\Student;
use App\Models\User;
use App\Notifications\LoanStatusNotification;
use App\Notifications\NewLoanRequestNotification;
use App\Rules\ChileanRut;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

/**
 * Servicio de la entidad Loan (FU-04).
 *
 * REQ-09: creación de la solicitud remota del docente con validación de
 * disponibilidad de stock. REQ-10: operaciones del pañol (aprobar, rechazar,
 * entregar y préstamo presencial directo) con descuento atómico de stock y
 * notificación al solicitante.
 */
class LoanService
{
    public function __construct(
        private readonly StockAlertService $stockAlertService,
        private readonly EquipmentUnitService $equipmentUnits,
        private readonly MaintenanceRecordService $maintenance,
        private readonly LoanReservations $reservations,
    ) {}

    /**
     * Crea la solicitud remota de préstamo del docente en estado `pendiente`.
     *
     * @param  array<string, mixed>  $validated  datos validados por StoreLoanRequest
     */
    public function createRequest(array $validated, User $creator): Loan
    {
        $items = $validated['items'];
        // Cliente antiguo sin `storeroom_id`: pañol por defecto, como hace Loan al crearse.
        $storeroom = ! empty($validated['storeroom_id']) ? Storeroom::findOrFail($validated['storeroom_id']) : Storeroom::default();

        // Disponibilidad: en equipos y maquetas, las unidades del pañol libres en ese horario (con
        // el margen de reserva); en insumos, el stock actual. No cuenta otras solicitudes pendientes:
        // se reserva recién cuando el pañol aprueba (`approve`), que vuelve a validar.
        $this->assertItemsAvailable($items, $storeroom, $this->reservations->window(
            $validated['loan_date'],
            $validated['start_time'] ?? null,
            $validated['end_time'] ?? null,
            $validated['due_date'] ?? null,
        ));

        $location = ! empty($validated['location_id']) ? Location::find($validated['location_id']) : null;
        $start = $validated['start_time'] ?? null;
        $end = $validated['end_time'] ?? null;

        $loan = DB::transaction(function () use ($validated, $creator, $items, $storeroom, $location, $start, $end) {
            $loan = Loan::create([
                'code' => Loan::generateUniqueCode(Loan::TYPE_REMOTE),
                'type' => Loan::TYPE_REMOTE,
                'requested_by' => $creator->id,
                'borrower_name' => $creator->name,
                'subject' => $validated['subject'],
                'career_id' => $validated['career_id'],
                'storeroom_id' => $storeroom->id,
                'location_id' => $location?->id,
                // `room` y `time_block` siguen alimentando la cola del pañol y las exportaciones.
                'room' => $location ? ($location->nombre ?? $location->sala) : $validated['room'],
                'loan_date' => $validated['loan_date'],
                'start_time' => $start,
                'end_time' => $end,
                'due_date' => $validated['due_date'] ?? $validated['loan_date'],
                'time_block' => $start && $end ? "{$start} - {$end}" : ($validated['time_block'] ?? null),
                'status' => LoanStateMachine::STATUS_PENDING,
                'notes' => $validated['notes'] ?? null,
            ]);

            $this->attachItems($loan, $items);

            return $loan;
        });

        $this->notifyWarehouse($loan);

        return $loan;
    }

    /**
     * Datos de la revisión de una solicitud pendiente o, antes de entregarla, de una aprobada
     * (`en_proceso`): carga en cada ítem la relación `availableUnits`. Al aprobar, las unidades
     * que se pueden reservar en el horario del préstamo (`LoanReservations::reservable`). Al
     * entregar, las que están en el pañol y libres: primero las ya asignadas, que pasan a ser la
     * propuesta; las asignadas que aún no vuelven al pañol van en `missingUnits` y la propuesta
     * las cambia por otras. No reserva nada.
     *
     * @throws InvalidLoanStatusTransition si la solicitud ya no se puede aprobar ni entregar
     */
    public function review(Loan $loan): Loan
    {
        $delivering = $loan->status === LoanStateMachine::STATUS_IN_PROGRESS;

        if (! $delivering && ! LoanStateMachine::canTransition($loan->status, LoanStateMachine::STATUS_IN_PROGRESS)) {
            throw new InvalidLoanStatusTransition($loan->status, LoanStateMachine::STATUS_IN_PROGRESS);
        }

        $items = LoanItem::where('loan_id', $loan->id)
            ->with(['product.location', 'product.cajon.location', ...($delivering ? ['units.cajon.location'] : [])])
            ->orderBy('id')
            ->get();

        [$from, $to] = $this->reservations->loanWindow($loan);
        $productIds = $items->filter(fn (LoanItem $item) => $item->product?->hasUnits())->pluck('product_id')->unique()->values()->all();
        $pool = $delivering
            ? $this->reservations->deliverable($productIds, $loan->storeroom_id, $from, $to, $loan->id)
            : $this->reservations->reservable($productIds, $loan->storeroom_id, $from, $to, $loan->id);
        $unitsByProduct = $productIds === [] ? collect() : $pool->with('cajon.location')->get()->groupBy('product_id');

        foreach ($items as $item) {
            if (! in_array($item->product_id, $productIds, true)) {
                $item->setRelation('availableUnits', new EloquentCollection);

                continue;
            }

            $available = $unitsByProduct->get($item->product_id, new EloquentCollection);

            if ($delivering) {
                $assigned = $item->units->sortBy('id')->values();
                $ready = $assigned->filter(fn (EquipmentUnit $unit) => $available->contains('id', $unit->id));
                $item->setRelation('missingUnits', $assigned->reject(fn (EquipmentUnit $unit) => $ready->contains('id', $unit->id))->values());
                // Las asignadas que están en el pañol primero: `suggested_units` toma las primeras `quantity`.
                $available = $ready->concat($available->reject(fn (EquipmentUnit $unit) => $ready->contains('id', $unit->id)))->values();
            }

            $item->setRelation('availableUnits', $available);
        }

        return $loan->load('storeroom')->setRelation('items', $items);
    }

    /**
     * Aprueba la solicitud remota: descuenta el stock de los insumos, reserva las unidades de
     * equipos y maquetas para el horario del préstamo (siguen en su estado: pasan a `prestado` al
     * entregar), deja el préstamo `en_proceso` y notifica al solicitante (REQ-10).
     *
     * `$assignments` (`[['item_id' => 1, 'unit_ids' => [..]]]`) indica las unidades elegidas por
     * el pañol en la revisión; los ítems no indicados se asignan automáticamente.
     *
     * @param  array<int, array{item_id: int, unit_ids: array<int, int>}>  $assignments
     *
     * @throws InvalidLoanStatusTransition|ValidationException
     */
    public function approve(Loan $loan, User $approver, array $assignments = []): Loan
    {
        $loan = DB::transaction(function () use ($loan, $approver, $assignments) {
            $loan->loadMissing('items');

            // Valida la máquina de estados antes de tocar el stock.
            if (! LoanStateMachine::canTransition($loan->status, LoanStateMachine::STATUS_IN_PROGRESS)) {
                throw new InvalidLoanStatusTransition($loan->status, LoanStateMachine::STATUS_IN_PROGRESS);
            }

            // Las elegidas van primero para que la asignación automática no las tome.
            $assignedItemIds = $this->assignChosenUnits($loan, $assignments);

            $this->deductStock($loan, skipItemIds: $assignedItemIds);

            $this->transition($loan, LoanStateMachine::STATUS_IN_PROGRESS, [
                'approved_by' => $approver->id,
                'approved_at' => now(),
            ]);

            return $loan;
        });

        $this->notifyRequester(
            $loan,
            "Tu solicitud de préstamo {$loan->code} fue aprobada y el material quedó separado en {$loan->room}."
        );

        return $loan;
    }

    /**
     * Rechaza la solicitud remota indicando el motivo obligatorio y notifica
     * al solicitante (REQ-10).
     *
     * @throws InvalidLoanStatusTransition
     */
    public function reject(Loan $loan, User $rejector, string $reason): Loan
    {
        $this->transition($loan, LoanStateMachine::STATUS_REJECTED, [
            'rejection_reason' => $reason,
        ]);

        $this->notifyRequester($loan, "Tu solicitud de préstamo {$loan->code} fue rechazada. Motivo: {$reason}");

        return $loan;
    }

    /**
     * Confirma la entrega material al docente: `en_proceso` -> `procesado`.
     *
     * `$assignments` (`[['item_id' => 1, 'unit_ids' => [..]]]`) reemplaza la asignación
     * automática por las unidades realmente entregadas, que deben estar en el pañol del préstamo;
     * las anteriores vuelven a `disponible`.
     *
     * @param  array<int, array{item_id: int, unit_ids: array<int, int>}>  $assignments
     *
     * @throws InvalidLoanStatusTransition|ValidationException
     */
    public function deliver(Loan $loan, User $processor, array $assignments = []): Loan
    {
        DB::transaction(function () use ($loan, $processor, $assignments) {
            if (! LoanStateMachine::canTransition($loan->status, LoanStateMachine::STATUS_PROCESSED)) {
                throw new InvalidLoanStatusTransition($loan->status, LoanStateMachine::STATUS_PROCESSED);
            }

            $loan->load('items.product');
            $storeroom = Storeroom::findOrFail($loan->storeroom_id);
            $chosen = [];

            foreach ($assignments as $index => $assignment) {
                $item = $loan->items->firstWhere('id', (int) $assignment['item_id']);

                if ($item === null || ! $item->product?->hasUnits()) {
                    throw ValidationException::withMessages([
                        "items.{$index}.item_id" => 'El ítem no pertenece a este préstamo o no se gestiona por unidades.',
                    ]);
                }

                $chosen[$item->id] = [$index, array_map('intval', $assignment['unit_ids'])];
            }

            // Toda unidad entregada debe estar en el pañol, también las reservadas sin cambio.
            foreach ($loan->items as $item) {
                if (! $item->product?->hasUnits()) {
                    continue;
                }

                [$index, $unitIds] = $chosen[$item->id] ?? [null, $item->units()->pluck('equipment_units.id')->all()];
                $this->replaceUnits($loan, $item, $storeroom, $unitIds, $index);
            }

            $loan->items()->update(['delivered_quantity' => DB::raw('quantity')]);

            $this->transition($loan, LoanStateMachine::STATUS_PROCESSED, [
                'processed_by' => $processor->id,
                'processed_at' => now(),
            ]);
        });

        $this->notifyRequester(
            $loan,
            "Tu préstamo {$loan->code} fue entregado: {$loan->room} el {$loan->loan_date?->toDateString()}."
        );

        return $loan;
    }

    /**
     * Registra un préstamo presencial directo en el pañol: crea el préstamo
     * `procesado` y descuenta el stock atómicamente (REQ-10).
     *
     * @param  array<string, mixed>  $validated  datos validados por StoreLoanCheckoutRequest
     *
     * @throws ValidationException
     */
    public function checkout(array $validated, User $operator): Loan
    {
        $items = $validated['items'];
        $storeroomId = $validated['storeroom_id'] ?? $operator->storeroom_id;
        $storeroom = $storeroomId ? Storeroom::findOrFail($storeroomId) : Storeroom::default();

        // Se entrega ahora: no puede salir una unidad reservada para una clase que empieza dentro del margen.
        $now = now();
        $this->assertItemsAvailable($items, $storeroom, [$now, $now], deliverNow: true);

        return DB::transaction(function () use ($validated, $operator, $items, $storeroom) {
            $student = $this->resolveStudent($validated);

            $loan = Loan::create([
                'code' => Loan::generateUniqueCode(Loan::TYPE_DIRECT),
                'type' => Loan::TYPE_DIRECT,
                'requested_by' => null,
                'borrower_name' => $student?->full_name ?? $validated['borrower_name'] ?? $student?->rut,
                'borrower_document' => $student?->rut ?? $validated['borrower_document'] ?? null,
                'storeroom_id' => $storeroom->id,
                'student_id' => $student?->id,
                'subject' => $validated['subject'],
                'career_id' => $validated['career_id'],
                'room' => $validated['room'],
                'loan_date' => $validated['loan_date'],
                'due_date' => $validated['due_date'] ?? $validated['loan_date'],
                'time_block' => $validated['time_block'] ?? null,
                'status' => LoanStateMachine::STATUS_PROCESSED,
                'processed_by' => $operator->id,
                'processed_at' => now(),
                'notes' => $validated['notes'] ?? null,
            ]);

            $this->attachItems($loan, $items);
            $loan->load('items');

            // Las unidades pedidas se asocian a cada ítem por posición (los ítems se crean en orden).
            $requested = [];
            foreach ($loan->items->sortBy('id')->values() as $index => $item) {
                $requested[$item->id] = $items[$index]['unit_ids'] ?? null;
            }

            $this->deductStock($loan, $requested, delivered: true);

            return $loan;
        });
    }

    /**
     * Transiciona el préstamo a otro estado respetando la máquina de estados
     * y persiste los datos complementarios (aprobador, motivo, entrega...).
     *
     * @param  array<string, mixed>  $attributes
     *
     * @throws InvalidLoanStatusTransition
     */
    public function transition(Loan $loan, string $toStatus, array $attributes = []): Loan
    {
        if (! LoanStateMachine::canTransition($loan->status, $toStatus)) {
            throw new InvalidLoanStatusTransition($loan->status, $toStatus);
        }

        $loan->forceFill($attributes + ['status' => $toStatus])->save();

        return $loan;
    }

    /**
     * Descuenta el stock de los productos del préstamo dentro de la transacción.
     *
     * Insumos: bloquea el producto y resta la cantidad. Equipos y maquetas: asigna las
     * unidades indicadas en `$requestedUnits[item_id]` o, si no vienen, unidades `disponible`
     * automáticas; en ambos casos, solo del pañol del préstamo (se bloquean primero las unidades
     * y luego el producto). Evalúa las alertas (REQ-06).
     *
     * @param  array<int, array<int, int>|null>  $requestedUnits  unit_ids por id de ítem
     * @param  array<int, int>  $skipItemIds  ítems que ya tienen sus unidades asignadas
     *
     * @throws ValidationException
     */
    private function deductStock(Loan $loan, array $requestedUnits = [], bool $delivered = false, array $skipItemIds = []): void
    {
        $storeroom = Storeroom::findOrFail($loan->storeroom_id);
        $window = $delivered ? [now(), now()] : $this->reservations->loanWindow($loan);

        foreach ($loan->items->whereNotIn('id', $skipItemIds) as $item) {
            if ($item->product_id === null) {
                continue;
            }

            $peek = Product::find($item->product_id);

            if ($peek === null) {
                throw ValidationException::withMessages([
                    'items' => "El producto \"{$item->name}\" ya no existe en el inventario.",
                ]);
            }

            if ($peek->hasUnits()) {
                $this->assignUnits($loan, $item, $peek, $storeroom, $window, $requestedUnits[$item->id] ?? null, $delivered);

                continue;
            }

            $product = Product::whereKey($item->product_id)->lockForUpdate()->first();

            if ($product->quantity < $item->quantity) {
                throw ValidationException::withMessages([
                    'items' => "Stock insuficiente para \"{$product->name}\": "
                        ."se requieren {$item->quantity} y hay {$product->quantity} disponibles.",
                ]);
            }

            $product->quantity -= $item->quantity;
            $product->save();

            $item->forceFill(['delivered_quantity' => $delivered ? $item->quantity : 0])->save();

            $this->stockAlertService->checkStock($product);
        }
    }

    /**
     * Asigna las unidades elegidas por el pañol al aprobar y devuelve los ítems atendidos.
     *
     * @param  array<int, array{item_id: int, unit_ids: array<int, int>}>  $assignments
     * @return array<int, int>
     *
     * @throws ValidationException
     */
    private function assignChosenUnits(Loan $loan, array $assignments): array
    {
        $assignedItemIds = [];

        if ($assignments === []) {
            return $assignedItemIds;
        }

        $storeroom = Storeroom::findOrFail($loan->storeroom_id);

        foreach ($assignments as $index => $assignment) {
            $item = LoanItem::whereKey((int) $assignment['item_id'])->where('loan_id', $loan->id)->first();
            $product = $item !== null ? Product::find($item->product_id) : null;

            if ($product === null || ! $product->hasUnits() || in_array($item->id, $assignedItemIds, true)) {
                throw ValidationException::withMessages([
                    "items.{$index}.item_id" => 'El ítem no pertenece a este préstamo, no se gestiona por unidades o está repetido.',
                ]);
            }

            $this->assignUnits($loan, $item, $product, $storeroom, $this->reservations->loanWindow($loan), $assignment['unit_ids'], false, "items.{$index}.unit_ids");
            $assignedItemIds[] = $item->id;
        }

        return $assignedItemIds;
    }

    /**
     * Vincula las unidades del ítem en `loan_item_units`. Al aprobar las reserva para el horario
     * del préstamo (`LoanReservations::reservable`, el estado no cambia); en el presencial
     * (`$delivered`) toma unidades del pañol libres ahora y las pasa a `prestado`.
     *
     * @param  array{0: CarbonInterface, 1: CarbonInterface}  $window
     * @param  array<int, int>|null  $unitIds
     *
     * @throws ValidationException
     */
    private function assignUnits(Loan $loan, LoanItem $item, Product $product, Storeroom $storeroom, array $window, ?array $unitIds, bool $delivered, string $errorKey = 'items'): void
    {
        [$from, $to] = $window;
        $available = ($delivered
            ? $this->reservations->deliverable([$product->id], $storeroom->id, $from, $to)
            : $this->reservations->reservable([$product->id], $storeroom->id, $from, $to))
            // Lo ya asignado a otro ítem del mismo préstamo no se repite (aún no cuenta como reserva).
            ->whereNotIn('id', DB::table('loan_item_units')
                ->join('loan_items', 'loan_items.id', '=', 'loan_item_units.loan_item_id')
                ->where('loan_items.loan_id', $loan->id)
                ->select('loan_item_units.equipment_unit_id'));

        if ($unitIds) {
            $unitIds = array_values(array_unique(array_map('intval', $unitIds)));

            if (count($unitIds) !== (int) $item->quantity) {
                throw ValidationException::withMessages([
                    $errorKey => "Debes indicar exactamente {$item->quantity} unidad(es) para \"{$product->name}\".",
                ]);
            }

            $units = $available->whereIn('id', $unitIds)->lockForUpdate()->get();

            if ($units->count() !== count($unitIds)) {
                throw ValidationException::withMessages([
                    $errorKey => "Alguna de las unidades indicadas para \"{$product->name}\" no existe, no pertenece al producto, no está en {$storeroom->name} o está reservada para otra clase en ese horario.",
                ]);
            }
        } else {
            $units = $available->limit($item->quantity)->lockForUpdate()->get();

            if ($units->count() < $item->quantity) {
                throw ValidationException::withMessages([
                    $errorKey => "Stock insuficiente para \"{$product->name}\" en {$storeroom->name} en ese horario: "
                        ."se requieren {$item->quantity} y hay {$units->count()} libres.",
                ]);
            }
        }

        $item->units()->attach($units->pluck('id')->all());
        $item->forceFill(['delivered_quantity' => $delivered ? $item->quantity : 0])->save();

        if ($delivered) {
            EquipmentUnit::whereIn('id', $units->pluck('id'))->update(['status' => EquipmentUnit::STATUS_ON_LOAN]);
            $this->equipmentUnits->syncProductCounters($product);
        }
    }

    /**
     * Entrega las unidades del ítem: deben estar en el pañol (`disponible`) y libres en el horario
     * del préstamo. Las reservadas que no se entregan se sueltan (sin cambiar su estado) y las
     * entregadas pasan a `prestado`.
     *
     * @param  array<int, int>  $unitIds
     *
     * @throws ValidationException
     */
    private function replaceUnits(Loan $loan, LoanItem $item, Storeroom $storeroom, array $unitIds, ?int $index): void
    {
        $unitIds = array_values(array_unique($unitIds));
        $key = $index === null ? 'items' : "items.{$index}.unit_ids";

        if (count($unitIds) !== (int) $item->quantity) {
            throw ValidationException::withMessages([
                $key => "Debes indicar exactamente {$item->quantity} unidad(es) para \"{$item->name}\".",
            ]);
        }

        [$from, $to] = $this->reservations->loanWindow($loan);
        $ready = $this->reservations->deliverable([(int) $item->product_id], $storeroom->id, $from, $to, $loan->id)
            ->whereIn('id', $unitIds)
            ->lockForUpdate()
            ->pluck('id')
            ->all();
        $missing = array_diff($unitIds, $ready);

        if ($missing !== []) {
            $codes = EquipmentUnit::whereIn('id', $missing)->orderBy('code')->pluck('code')->implode(', ');

            throw ValidationException::withMessages([
                $key => "No se pueden entregar {$codes} de \"{$item->name}\": no están en {$storeroom->name} (aún no se devuelven o cambiaron de estado) "
                    .'o están reservadas para otra clase en ese horario. Cámbialas por otras unidades disponibles.',
            ]);
        }

        $current = $item->units()->pluck('equipment_units.id')->all();
        $toRelease = array_values(array_diff($current, $unitIds));
        $toTake = array_values(array_diff($unitIds, $current));

        if ($toRelease !== []) {
            $item->units()->detach($toRelease);
        }

        if ($toTake !== []) {
            $item->units()->attach($toTake);
        }

        EquipmentUnit::whereIn('id', $unitIds)->update(['status' => EquipmentUnit::STATUS_ON_LOAN]);
        $this->equipmentUnits->syncProductCounters(Product::findOrFail($item->product_id));
    }

    /**
     * Estudiante del préstamo presencial (REQ-20): por `student_id`, por `student_rut` (si no
     * existe se crea con `borrower_name`) o, como antes, por un `borrower_document` que sea RUT.
     *
     * @param  array<string, mixed>  $validated
     */
    private function resolveStudent(array $validated): ?Student
    {
        if (! empty($validated['student_id'])) {
            return $this->ensureActiveStudent(Student::findOrFail($validated['student_id']));
        }

        $rut = $validated['student_rut'] ?? $validated['borrower_document'] ?? null;

        if (! is_string($rut) || ! ChileanRut::isValid($rut)) {
            return null;
        }

        $student = Student::firstOrCreate(
            ['rut' => ChileanRut::normalize($rut)],
            ['full_name' => $validated['borrower_name'] ?? null]
        );

        // Completa el nombre de un estudiante registrado solo con su RUT.
        if ($student->full_name === null && ! empty($validated['borrower_name'])) {
            $student->update(['full_name' => $validated['borrower_name']]);
        }

        return $this->ensureActiveStudent($student);
    }

    private function ensureActiveStudent(Student $student): Student
    {
        if (! $student->is_active) {
            throw ValidationException::withMessages(['student_id' => 'El estudiante está desactivado y no puede recibir préstamos.']);
        }

        return $student;
    }

    /** Avisa a los pañoleros activos del pañol de la solicitud (o sin pañol asignado). */
    private function notifyWarehouse(Loan $loan): void
    {
        $recipients = User::withRole([User::ROLE_WAREHOUSE])
            ->where('is_active', true)
            ->where(fn ($q) => $q->whereNull('storeroom_id')->orWhere('storeroom_id', $loan->storeroom_id))
            ->get();

        Notification::send($recipients, new NewLoanRequestNotification($loan));
    }

    /**
     * Notifica al docente solicitante, si tiene usuario en el sistema.
     */
    private function notifyRequester(Loan $loan, string $message): void
    {
        $requester = $loan->requested_by !== null
            ? User::find($loan->requested_by)
            : null;

        if ($requester !== null && $requester->is_active) {
            Notification::send($requester, new LoanStatusNotification($loan, $message));
        }
    }

    /**
     * Valida que cada producto exista, esté activo y tenga stock suficiente para la cantidad
     * solicitada: en insumos, la cantidad del producto; en equipos y maquetas, las unidades del
     * pañol libres en `$window` (`LoanReservations`). Con `$deliverNow` (presencial) además deben
     * estar en el pañol; si no, sirve una unidad que hoy está prestada y vuelve a tiempo.
     *
     * @param  array<int, array<string, mixed>>  $items
     * @param  array{0: CarbonInterface, 1: CarbonInterface}  $window
     *
     * @throws ValidationException
     */
    public function assertItemsAvailable(array $items, Storeroom $storeroom, array $window, bool $deliverNow = false): void
    {
        [$from, $to] = $window;

        foreach ($items as $index => $item) {
            $product = Product::find($item['product_id'] ?? 0);

            if ($product === null) {
                throw ValidationException::withMessages([
                    "items.{$index}.product_id" => 'El producto solicitado no existe en el inventario.',
                ]);
            }

            if (! $product->is_active) {
                throw ValidationException::withMessages([
                    "items.{$index}.product_id" => "El producto \"{$product->name}\" está inactivo y no puede prestarse.",
                ]);
            }

            $requested = (int) $item['quantity'];

            if (! empty($item['unit_ids']) && ! $product->hasUnits()) {
                throw ValidationException::withMessages([
                    "items.{$index}.unit_ids" => "El producto \"{$product->name}\" es un insumo y no tiene unidades.",
                ]);
            }

            if (! empty($item['unit_ids']) && count(array_unique($item['unit_ids'])) !== $requested) {
                throw ValidationException::withMessages([
                    "items.{$index}.unit_ids" => "Debes indicar exactamente {$requested} unidad(es) para \"{$product->name}\".",
                ]);
            }

            $available = $product->hasUnits()
                ? ($deliverNow
                    ? $this->reservations->deliverable([$product->id], $storeroom->id, $from, $to)
                    : $this->reservations->reservable([$product->id], $storeroom->id, $from, $to))->count()
                : (int) $product->quantity;

            if ($available < $requested) {
                $where = $product->hasUnits() ? " en {$storeroom->name}" : '';

                throw ValidationException::withMessages([
                    "items.{$index}.quantity" => "Stock insuficiente para \"{$product->name}\"{$where}: "
                        ."se solicitaron {$requested} y hay {$available} disponibles.",
                ]);
            }
        }
    }

    /**
     * Crea los ítems del préstamo tomando el nombre actual del producto.
     *
     * @param  array<int, array<string, mixed>>  $items
     */
    public function attachItems(Loan $loan, array $items): Loan
    {
        foreach ($items as $item) {
            $product = Product::find($item['product_id']);

            LoanItem::create([
                'loan_id' => $loan->id,
                'product_id' => $product?->id,
                'name' => $product?->name ?? ('Producto #'.$item['product_id']),
                'quantity' => (int) $item['quantity'],
            ]);
        }

        return $loan;
    }

    /**
     * Registra la devolución de uno o más ítems de un préstamo entregado.
     *
     * Por ítem: `bueno`/`regular` reintegran el stock; `danado` suma a
     * `quantity_in_repair`; `extraviado` suma a `quantity_written_off`; `consumido` (solo insumos)
     * se gastó en clases: `consumed_quantity` (por defecto, todo lo prestado) sale del inventario sin
     * contar como baja y el resto vuelve al stock, a su cajón. Cuando
     * todos los ítems fueron devueltos el préstamo queda con `returned_at`.
     *
     * Devolución con escaneo (`docs/codigos-ubicacion.md`): equipos y maquetas envían
     * `units: [{id, cajon_id}]` (solo se devuelven esas; la unidad queda en el cajón
     * escaneado) e insumos `cajon_id` (debe ser su cajón registrado o, si no tenía, se
     * registra). `extraviado` y lo consumido por completo no llevan cajón. El cajón debe ser del pañol del préstamo.
     * `send_to_maintenance` (solo equipos y maquetas): las unidades quedan `danado`, sin cajón, con
     * una mantención correctiva abierta y ligada a su informe de novedades abierto, si lo hay.
     *
     * @param  array<string, mixed>  $validated  datos validados por StoreLoanCheckinRequest
     *
     * @throws ValidationException
     */
    public function checkin(array $validated, User $operator): Loan
    {
        $loan = DB::transaction(function () use ($validated, $operator) {
            $loan = Loan::whereKey($validated['loan_id'])->lockForUpdate()->firstOrFail();
            $loan->load('items.product');

            if (! $loan->isProcessed()) {
                throw ValidationException::withMessages([
                    'loan_id' => 'Solo se pueden devolver préstamos entregados (estado procesado).',
                ]);
            }

            $seen = [];
            $seenUnits = [];
            $touchedProducts = [];
            $cajones = $this->scannedCajones($validated['items']);

            foreach ($validated['items'] as $index => $row) {
                $item = isset($row['item_id'])
                    ? $loan->items->firstWhere('id', (int) $row['item_id'])
                    : $loan->items->firstWhere('product_id', (int) $row['product_id']);

                if ($item === null) {
                    throw ValidationException::withMessages([
                        "items.{$index}" => 'El ítem no pertenece a este préstamo.',
                    ]);
                }

                $toMaintenance = (bool) ($row['send_to_maintenance'] ?? false);
                $condition = $toMaintenance
                    ? LoanItem::CONDITION_DAMAGED
                    : $this->normalizeCondition($row['condition'], (bool) ($row['damaged'] ?? false));

                if ($toMaintenance && ! $item->product?->hasUnits()) {
                    throw ValidationException::withMessages([
                        "items.{$index}.send_to_maintenance" => "Solo los equipos y maquetas se envían a mantención; \"{$item->name}\" es un insumo.",
                    ]);
                }

                if ($condition === LoanItem::CONDITION_CONSUMED && $item->product?->hasUnits()) {
                    throw ValidationException::withMessages([
                        "items.{$index}.condition" => "Solo los insumos se marcan como consumidos; \"{$item->name}\" es un equipo o maqueta.",
                    ]);
                }

                if ($item->product?->hasUnits()) {
                    $this->checkinUnits($loan, $item, $row['units'] ?? [], $condition, $operator, $index, $seenUnits, $cajones, $toMaintenance);
                    $touchedProducts[$item->product_id] = $item->product;

                    continue;
                }

                if ($item->returned_at !== null || in_array($item->id, $seen, true)) {
                    throw ValidationException::withMessages([
                        "items.{$index}" => "El ítem \"{$item->name}\" ya fue devuelto.",
                    ]);
                }

                $seen[] = $item->id;

                $consumed = $this->consumedQuantity($item, $row, $condition, $index);
                $cajon = $consumed === (int) $item->quantity ? null : $this->supplyCajon($item, $row, $condition, $index, $cajones);

                $this->restoreItem($item, $condition, $cajon, $consumed);

                $item->forceFill([
                    'returned_at' => now(),
                    'return_condition' => $condition,
                    'returned_quantity' => $item->quantity,
                    'consumed_quantity' => $consumed,
                ])->save();
            }

            foreach ($touchedProducts as $product) {
                $this->equipmentUnits->syncProductCounters($product);
            }

            $attributes = [];

            if (! empty($validated['general_notes'])) {
                $attributes['return_notes'] = $validated['general_notes'];
            }

            if ($loan->items()->whereNull('returned_at')->doesntExist()) {
                $attributes += ['returned_at' => now(), 'returned_by' => $operator->id];
            }

            $loan->forceFill($attributes)->save();

            return $loan->load(['items.product.cajon.location', 'items.product.location', 'items.units.cajon.location']);
        });

        // Avisa al docente solo cuando esta devolución cierra el préstamo (las parciales no).
        if ($loan->wasChanged('returned_at')) {
            $this->notifyRequester($loan, $this->returnMessage($loan));
        }

        return $loan;
    }

    private function returnMessage(Loan $loan): string
    {
        $message = "Se registró la devolución de tu préstamo {$loan->code}.";
        $damaged = $loan->items->where('return_condition', LoanItem::CONDITION_DAMAGED)->count();
        $lost = $loan->items->where('return_condition', LoanItem::CONDITION_LOST)->count();
        $consumed = $loan->items->where('return_condition', LoanItem::CONDITION_CONSUMED)->count();

        if ($damaged > 0) {
            $message .= " {$damaged} ítem(s) quedaron como dañados.";
        }
        if ($lost > 0) {
            $message .= " {$lost} ítem(s) quedaron como extraviados.";
        }
        if ($consumed > 0) {
            $message .= " {$consumed} insumo(s) se registraron como consumidos.";
        }

        return $message;
    }

    /**
     * Devuelve unidades de un ítem: las indicadas en `unit_ids` o todas las pendientes.
     * El ítem queda devuelto cuando todas sus unidades lo están (condición = la peor).
     *
     * @param  array<int, int>|null  $unitIds
     * @param  array<int, int>  $seenUnits  unidades ya devueltas en esta operación
     *
     * @throws ValidationException
     */
    /**
     * Cajones escaneados en la devolución, con su sala (para validar el pañol y armar mensajes).
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @return EloquentCollection<int, Cajon>
     */
    private function scannedCajones(array $rows): EloquentCollection
    {
        $ids = collect($rows)
            ->flatMap(fn (array $row) => [$row['cajon_id'] ?? null, ...array_column($row['units'] ?? [], 'cajon_id')])
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();

        return Cajon::with('location')->whereKey($ids)->get()->keyBy('id');
    }

    /**
     * El cajón escaneado debe estar en una sala del pañol del préstamo (si el préstamo tiene pañol).
     *
     * @throws ValidationException
     */
    private function assertCajonInLoanStoreroom(Loan $loan, Cajon $cajon, string $field): void
    {
        if ($loan->storeroom_id !== null && (int) $cajon->location?->storeroom_id !== (int) $loan->storeroom_id) {
            throw ValidationException::withMessages([
                $field => "El cajón {$cajon->barcode} no pertenece al pañol del préstamo.",
            ]);
        }
    }

    /**
     * Cajón escaneado para un insumo: obligatorio salvo `extraviado` (o todo consumido, ver checkin) y, si el producto ya tiene
     * cajón, debe ser ese (para guardarlo en otro lado se usa «Reubicar»). Los insumos no se
     * controlan por pañol: su cajón registrado puede estar en otro pañol que el del préstamo.
     *
     * @param  array<string, mixed>  $row
     * @param  EloquentCollection<int, Cajon>  $cajones
     *
     * @throws ValidationException
     */
    private function supplyCajon(LoanItem $item, array $row, string $condition, int $index, EloquentCollection $cajones): ?Cajon
    {
        if ($condition === LoanItem::CONDITION_LOST || $item->product === null) {
            return null;
        }

        $field = "items.{$index}.cajon_id";
        $name = $item->product->name ?? $item->name;
        $cajon = isset($row['cajon_id']) ? $cajones->get((int) $row['cajon_id']) : null;

        if ($cajon === null) {
            throw ValidationException::withMessages([$field => "Escanea el cajón donde se guarda {$name}."]);
        }

        $registered = $item->product->cajon_id;

        if ($registered !== null && $registered !== $cajon->id) {
            $code = Cajon::whereKey($registered)->value('barcode');

            throw ValidationException::withMessages([
                $field => "{$name} se guarda en el cajón {$code}; escanea ese cajón o reubica el producto.",
            ]);
        }

        return $cajon;
    }

    /**
     * Devuelve las unidades escaneadas del ítem (`units: [{id, cajon_id}]`); las demás siguen
     * pendientes. Cada unidad queda en el cajón escaneado, salvo la extraviada y la que va a
     * mantención, que no lo cambian.
     *
     * @param  array<int, array{id: int|string, cajon_id?: int|string|null, notes?: string|null}>  $units
     * @param  array<int, int>  $seenUnits
     * @param  EloquentCollection<int, Cajon>  $cajones
     *
     * @throws ValidationException
     */
    private function checkinUnits(Loan $loan, LoanItem $item, array $units, string $condition, User $operator, int $index, array &$seenUnits, EloquentCollection $cajones, bool $toMaintenance = false): void
    {
        $pending = DB::table('loan_item_units')
            ->where('loan_item_id', $item->id)
            ->whereNull('returned_at')
            ->lockForUpdate()
            ->pluck('equipment_unit_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        if ($pending === []) {
            throw ValidationException::withMessages([
                "items.{$index}" => "El ítem \"{$item->name}\" ya fue devuelto.",
            ]);
        }

        if ($units === []) {
            throw ValidationException::withMessages([
                "items.{$index}.units" => 'Escanea las unidades que se devuelven.',
            ]);
        }

        $ids = array_map(fn (array $unit) => (int) $unit['id'], $units);
        $codes = EquipmentUnit::whereKey($ids)->pluck('code', 'id');
        $placement = [];

        foreach ($units as $j => $unit) {
            $id = (int) $unit['id'];

            if (in_array($id, $seenUnits, true)) {
                throw ValidationException::withMessages([
                    "items.{$index}.units.{$j}.id" => 'Una unidad no puede devolverse dos veces en la misma operación.',
                ]);
            }

            if (! in_array($id, $pending, true)) {
                throw ValidationException::withMessages([
                    "items.{$index}.units.{$j}.id" => "La unidad {$codes->get($id, $id)} no está pendiente de devolución en el ítem \"{$item->name}\".",
                ]);
            }

            $seenUnits[] = $id;

            if ($condition === LoanItem::CONDITION_LOST || $toMaintenance) {
                continue;
            }

            $field = "items.{$index}.units.{$j}.cajon_id";
            $cajon = isset($unit['cajon_id']) ? $cajones->get((int) $unit['cajon_id']) : null;

            if ($cajon === null) {
                throw ValidationException::withMessages([
                    $field => "Escanea el cajón donde se guarda la unidad {$codes->get($id, $id)}.",
                ]);
            }

            $this->assertCajonInLoanStoreroom($loan, $cajon, $field);
            $placement[$cajon->id][] = $id;
        }

        $status = match ($condition) {
            LoanItem::CONDITION_DAMAGED => EquipmentUnit::STATUS_IN_REPAIR,
            LoanItem::CONDITION_LOST => EquipmentUnit::STATUS_WRITTEN_OFF,
            default => EquipmentUnit::STATUS_AVAILABLE,
        };

        EquipmentUnit::whereIn('id', $ids)->update(['status' => $status, 'updated_by' => $operator->id]);

        foreach ($placement as $cajonId => $unitIds) {
            EquipmentUnit::whereIn('id', $unitIds)->update(['cajon_id' => $cajonId]);
        }
        DB::table('loan_item_units')
            ->where('loan_item_id', $item->id)
            ->whereIn('equipment_unit_id', $ids)
            ->update(['returned_at' => now(), 'return_condition' => $condition, 'updated_at' => now()]);

        if ($toMaintenance) {
            foreach ($units as $unit) {
                $this->openReturnMaintenance((int) $unit['id'], $unit['notes'] ?? null, $operator);
            }
        }

        $returned = (int) $item->returned_quantity + count($ids);
        $attributes = ['returned_quantity' => $returned];

        if ($returned >= $item->quantity) {
            $attributes += ['returned_at' => now(), 'return_condition' => $this->worstCondition($item)];
        }

        $item->forceFill($attributes)->save();
    }

    /**
     * Mantención correctiva de una unidad devuelta dañada, ligada a su informe de novedades abierto.
     *
     * @throws ValidationException
     */
    private function openReturnMaintenance(int $unitId, ?string $notes, User $operator): void
    {
        $unit = EquipmentUnit::with('openIncidentReport')->findOrFail($unitId);

        $this->maintenance->start($unit, [
            'maintenance_type' => MaintenanceRecord::TYPE_CORRECTIVE,
            'execution_mode' => MaintenanceRecord::MODE_OWN,
            'incident_report_id' => $unit->openIncidentReport?->id,
            'technical_notes' => filled($notes) ? trim((string) $notes) : 'Devuelta dañada de un préstamo.',
        ], $operator);
    }

    /**
     * La peor condición entre las unidades devueltas: extraviado > danado > regular > bueno.
     */
    private function worstCondition(LoanItem $item): string
    {
        $order = [LoanItem::CONDITION_GOOD, LoanItem::CONDITION_REGULAR, LoanItem::CONDITION_DAMAGED, LoanItem::CONDITION_LOST];

        $conditions = DB::table('loan_item_units')
            ->where('loan_item_id', $item->id)
            ->whereNotNull('return_condition')
            ->pluck('return_condition')
            ->all();

        $worst = array_reduce(
            $conditions,
            fn (int $carry, string $c) => max($carry, (int) array_search($c, $order, true)),
            0
        );

        return $order[$worst];
    }

    /**
     * Cancela (elimina) una solicitud remota que sigue pendiente. No tocó stock.
     *
     * @throws ValidationException
     */
    public function cancelRequest(Loan $loan): void
    {
        if (! $loan->isPending()) {
            throw ValidationException::withMessages([
                'loan' => 'Solo se pueden cancelar solicitudes en estado pendiente.',
            ]);
        }

        $loan->delete();
    }

    private function normalizeCondition(string $condition, bool $damaged): string
    {
        $normalized = match (mb_strtolower($condition)) {
            'optimo', 'bueno' => LoanItem::CONDITION_GOOD,
            'regular' => LoanItem::CONDITION_REGULAR,
            'dañado', 'danado' => LoanItem::CONDITION_DAMAGED,
            'consumido' => LoanItem::CONDITION_CONSUMED,
            default => LoanItem::CONDITION_LOST,
        };

        $usable = [LoanItem::CONDITION_GOOD, LoanItem::CONDITION_REGULAR];

        return $damaged && in_array($normalized, $usable, true) ? LoanItem::CONDITION_DAMAGED : $normalized;
    }

    /**
     * Cuántos insumos se gastaron: 0 salvo `consumido` (por defecto, todo lo prestado).
     *
     * @param  array<string, mixed>  $row
     *
     * @throws ValidationException si supera lo prestado
     */
    private function consumedQuantity(LoanItem $item, array $row, string $condition, int $index): int
    {
        if ($condition !== LoanItem::CONDITION_CONSUMED) {
            return 0;
        }

        $consumed = (int) ($row['consumed_quantity'] ?? $item->quantity);

        if ($consumed > $item->quantity) {
            throw ValidationException::withMessages([
                "items.{$index}.consumed_quantity" => "Se prestaron {$item->quantity} de \"{$item->name}\"; no se pueden consumir {$consumed}.",
            ]);
        }

        return $consumed;
    }

    /**
     * Devuelve el ítem al inventario según su condición; lo consumido ya salió del stock al entregarse.
     */
    private function restoreItem(LoanItem $item, string $condition, ?Cajon $cajon = null, int $consumed = 0): void
    {
        if ($item->product_id === null || $consumed === (int) $item->quantity) {
            return;
        }

        $product = Product::whereKey($item->product_id)->lockForUpdate()->first();

        if ($product === null) {
            return;
        }

        match ($condition) {
            LoanItem::CONDITION_DAMAGED => $product->quantity_in_repair += $item->quantity,
            LoanItem::CONDITION_LOST => $product->quantity_written_off += $item->quantity,
            default => $product->quantity += $item->quantity - $consumed,
        };

        // Insumo sin cajón registrado: queda en el cajón escaneado al devolverlo.
        if ($cajon !== null && $product->cajon_id === null) {
            $product->cajon_id = $cajon->id;
            $product->location_id = $cajon->location_id;
        }

        $product->save();

        // Al reintegrarse stock se resuelven las alertas que ya no aplican.
        $this->stockAlertService->checkStock($product);
    }

    /**
     * Filtros del historial de préstamos (REQ-11): estado, tipo, sala,
     * profesor, insumo y búsqueda libre. Acepta los alias en español e inglés.
     *
     * @throws ValidationException si `estado` o `tipo` no son válidos
     */
    public function applyHistoryFilters(Builder $query, Request $request): Builder
    {
        $status = $request->input('estado', $request->input('status'));

        if ($status !== null && ! LoanStateMachine::isValidStatus((string) $status)) {
            throw ValidationException::withMessages([
                'estado' => 'El estado debe ser: pendiente, en_proceso, procesado o rechazado.',
            ]);
        }

        if ($status !== null) {
            $query->where('status', $status);
        }

        $type = $request->input('tipo', $request->input('type'));

        if ($type !== null && ! in_array($type, [Loan::TYPE_REMOTE, Loan::TYPE_DIRECT], true)) {
            throw ValidationException::withMessages([
                'tipo' => 'El tipo debe ser: remoto o presencial.',
            ]);
        }

        if ($type !== null) {
            $query->where('type', $type);
        }

        if ($request->filled('career_id')) {
            $query->where('career_id', $request->integer('career_id'));
        }

        foreach (['storeroom_id', 'location_id'] as $column) {
            if ($request->filled($column)) {
                $query->where($column, $request->integer($column));
            }
        }

        if ($request->filled('loan_date')) {
            $query->whereDate('loan_date', $request->date('loan_date'));
        }

        $room = $request->input('sala') ?? $request->input('room');

        if ($room !== null && $room !== '') {
            $query->where('room', 'ilike', '%'.$room.'%');
        }

        if ($request->boolean('atrasado', $request->boolean('overdue'))) {
            $query->overdue();
        }

        if ($request->filled('devuelto') || $request->filled('returned')) {
            $returned = $request->boolean('devuelto', $request->boolean('returned'));
            $returned ? $query->whereNotNull('returned_at') : $query->whereNull('returned_at');
        }

        $teacher = $request->input('profesor')
            ?? $request->input('teacher')
            ?? $request->input('borrower');

        if ($teacher !== null && $teacher !== '') {
            $like = '%'.$teacher.'%';
            $query->where(function ($q) use ($like) {
                $q->where('borrower_name', 'ilike', $like)
                    ->orWhereHas('requester', fn ($qq) => $qq->where('name', 'ilike', $like));
            });
        }

        if ($request->filled('product_id')) {
            $query->whereHas(
                'items',
                fn ($q) => $q->where('product_id', $request->integer('product_id'))
            );
        } else {
            $product = $request->input('insumo') ?? $request->input('product');

            if ($product !== null && $product !== '') {
                $like = '%'.$product.'%';
                $query->whereHas('items', function ($q) use ($like) {
                    $q->where('name', 'ilike', $like)
                        ->orWhereHas('product', fn ($qq) => $qq->where('name', 'ilike', $like));
                });
            }
        }

        if ($request->filled('search')) {
            $like = '%'.$request->string('search').'%';
            $query->where(fn ($q) => $q->where('code', 'ilike', $like)
                ->orWhere('subject', 'ilike', $like));
        }

        return $query;
    }
}
