<?php

namespace App\Exceptions;

use Exception;
use Illuminate\Http\JsonResponse;

/** La factura supera lo libre del presupuesto: 422, no se puede confirmar. */
class BudgetExceededException extends Exception
{
    public function __construct(private readonly int $overCents, private readonly int $freeCents, private readonly int $totalCents)
    {
        parent::__construct('El total de la factura supera el presupuesto libre.');
    }

    public function render(): JsonResponse
    {
        $money = fn (int $cents) => number_format($cents / 100, 2, '.', '');

        return response()->json([
            'message' => $this->getMessage(),
            'errors' => ['total' => [$this->getMessage()]],
            'code' => 'over_budget',
            'over_by' => $money($this->overCents),
            'free_amount' => $money($this->freeCents),
            'total' => $money($this->totalCents),
        ], 422);
    }
}
