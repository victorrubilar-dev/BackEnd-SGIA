<?php

namespace App\Services;

use App\Models\EquipmentUnit;
use App\Models\Loan;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Reserva de unidades por horario (`docs/reserva-por-horario.md`).
 *
 * Una unidad asignada a un préstamo aprobado (`en_proceso`) o entregado sin devolver queda
 * ocupada durante el horario del préstamo más un margen antes y después, para que el pañol
 * alcance a recibirla y prepararla. Fuera de ese rango la misma unidad se puede reservar para
 * otra clase.
 */
class LoanReservations
{
    public const MARGIN_MINUTES = 30;

    private const TIMEZONE = 'America/Santiago';

    /**
     * Horario del préstamo en hora de Chile. Sin `start_time`/`end_time` (presenciales y
     * solicitudes antiguas) ocupa los días completos de `loan_date` a `due_date`.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    public function window(CarbonInterface|string $loanDate, ?string $start, ?string $end, CarbonInterface|string|null $dueDate = null): array
    {
        $date = CarbonImmutable::parse($loanDate instanceof CarbonInterface ? $loanDate->toDateString() : $loanDate, self::TIMEZONE)->startOfDay();

        if ($start !== null && $end !== null) {
            return [$date->setTimeFromTimeString($start), $date->setTimeFromTimeString($end)];
        }

        $due = $dueDate === null
            ? $date
            : CarbonImmutable::parse($dueDate instanceof CarbonInterface ? $dueDate->toDateString() : $dueDate, self::TIMEZONE);

        return [$date, $due->endOfDay()];
    }

    /** @return array{0: CarbonImmutable, 1: CarbonImmutable} */
    public function loanWindow(Loan $loan): array
    {
        return $this->window($loan->loan_date ?? today(self::TIMEZONE), $loan->start_time, $loan->end_time, $loan->due_date);
    }

    /**
     * Unidades de los productos indicados ocupadas por otro préstamo (aprobado o entregado sin
     * devolver) cuyo horario, ampliado por el margen, se cruza con `[$from, $to]`.
     *
     * @param  array<int, int>  $productIds
     * @return array<int, int>
     */
    public function busyUnitIds(array $productIds, CarbonInterface $from, CarbonInterface $to, ?int $exceptLoanId = null): array
    {
        if ($productIds === []) {
            return [];
        }

        $rows = DB::table('loan_item_units')
            ->join('loan_items', 'loan_items.id', '=', 'loan_item_units.loan_item_id')
            ->join('loans', 'loans.id', '=', 'loan_items.loan_id')
            ->whereNull('loan_item_units.returned_at')
            ->whereNull('loans.returned_at')
            ->whereIn('loans.status', [LoanStateMachine::STATUS_IN_PROGRESS, LoanStateMachine::STATUS_PROCESSED])
            ->whereIn('loan_items.product_id', $productIds)
            ->when($exceptLoanId !== null, fn ($q) => $q->where('loans.id', '!=', $exceptLoanId))
            ->get(['loan_item_units.equipment_unit_id', 'loans.loan_date', 'loans.start_time', 'loans.end_time', 'loans.due_date']);

        $busy = [];

        foreach ($rows as $row) {
            [$start, $end] = $this->window($row->loan_date, $row->start_time, $row->end_time, $row->due_date);

            if ($start->subMinutes(self::MARGIN_MINUTES) < $to && $from < $end->addMinutes(self::MARGIN_MINUTES)) {
                $busy[] = (int) $row->equipment_unit_id;
            }
        }

        return array_values(array_unique($busy));
    }

    /**
     * Unidades que se pueden reservar para un horario: guardadas en el pañol, `disponible` o
     * `prestado` (en uso ahora, pero libres a esa hora) y sin otra reserva que se cruce. Las
     * `disponible` van primero para preferir lo que ya está en el pañol.
     *
     * @param  array<int, int>  $productIds
     * @return Builder<EquipmentUnit>
     */
    public function reservable(array $productIds, int $storeroomId, CarbonInterface $from, CarbonInterface $to, ?int $exceptLoanId = null): Builder
    {
        return EquipmentUnit::whereIn('product_id', $productIds)
            ->whereIn('status', [EquipmentUnit::STATUS_AVAILABLE, EquipmentUnit::STATUS_ON_LOAN])
            ->inStoreroom($storeroomId)
            ->whereNotIn('id', $this->busyUnitIds($productIds, $from, $to, $exceptLoanId))
            ->orderByRaw('case when status = ? then 0 else 1 end', [EquipmentUnit::STATUS_AVAILABLE])
            ->orderBy('id');
    }

    /**
     * Unidades que se pueden entregar ahora para el horario indicado: en el pañol (`disponible`)
     * y sin otra reserva que se cruce.
     *
     * @param  array<int, int>  $productIds
     * @return Builder<EquipmentUnit>
     */
    public function deliverable(array $productIds, int $storeroomId, CarbonInterface $from, CarbonInterface $to, ?int $exceptLoanId = null): Builder
    {
        return EquipmentUnit::whereIn('product_id', $productIds)
            ->availableInStoreroom($storeroomId)
            ->whereNotIn('id', $this->busyUnitIds($productIds, $from, $to, $exceptLoanId))
            ->orderBy('id');
    }
}
