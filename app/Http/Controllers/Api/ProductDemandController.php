<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Productos menos demandados en préstamos (REQ-14, HU-22). */
class ProductDemandController extends Controller
{
    public function least(Request $request): JsonResponse
    {
        $days = (int) ($request->validate(['days' => ['sometimes', 'integer', 'min:1', 'max:730']])['days'] ?? 180);
        $since = now()->subDays($days)->toDateString();

        $lent = DB::table('loan_items')
            ->join('loans', 'loans.id', '=', 'loan_items.loan_id')
            ->where('loans.status', '!=', 'rechazado')
            ->whereDate('loans.loan_date', '>=', $since)
            ->groupBy('loan_items.product_id')
            ->selectRaw('loan_items.product_id, sum(loan_items.quantity) as quantity');

        // Incluye los que nadie pidió (0): son los menos demandados.
        $rows = DB::table('products')
            ->leftJoinSub($lent, 'lent', 'lent.product_id', '=', 'products.id')
            ->where('products.is_active', true)
            ->orderByRaw('coalesce(lent.quantity, 0)')->orderBy('products.name')
            ->limit(10)
            ->get(['products.id', 'products.name', 'products.type', DB::raw('coalesce(lent.quantity, 0) as lent')])
            ->map(fn (object $row) => ['id' => $row->id, 'name' => $row->name, 'type' => $row->type, 'lent' => (int) $row->lent]);

        return response()->json(['data' => $rows, 'days' => $days]);
    }
}
