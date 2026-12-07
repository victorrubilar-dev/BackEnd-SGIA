<?php

use App\Models\EquipmentUnit;
use App\Models\Product;
use App\Services\EquipmentUnitService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Reserva por horario (`docs/reserva-por-horario.md`): una solicitud aprobada (`en_proceso`) ya
 * no deja sus unidades `prestado`, solo las reserva. Las que hoy están así vuelven a `disponible`
 * y siguen vinculadas al préstamo; pasan a `prestado` al entregarlo.
 */
return new class extends Migration
{
    public function up(): void
    {
        $unitIds = DB::table('loan_item_units')
            ->join('loan_items', 'loan_items.id', '=', 'loan_item_units.loan_item_id')
            ->join('loans', 'loans.id', '=', 'loan_items.loan_id')
            ->where('loans.status', 'en_proceso')
            ->whereNull('loan_item_units.returned_at')
            ->pluck('loan_item_units.equipment_unit_id');

        $units = EquipmentUnit::whereIn('id', $unitIds)->where('status', EquipmentUnit::STATUS_ON_LOAN);
        $productIds = (clone $units)->distinct()->pluck('product_id');
        $units->update(['status' => EquipmentUnit::STATUS_AVAILABLE]);

        $service = app(EquipmentUnitService::class);
        Product::whereIn('id', $productIds)->each(fn (Product $product) => $service->syncProductCounters($product));
    }

    public function down(): void
    {
        // Sin vuelta atrás: el modelo anterior marcaba `prestado` desde la aprobación.
    }
};
