<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\SystemSetting;
use App\Services\AuditLogger;
use App\Services\StockAlertService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Parámetros del sistema: todos los leen, AD-01 los cambia (HU-11). */
class SystemSettingController extends Controller
{
    public function show(): JsonResponse
    {
        return response()->json(['data' => $this->data()]);
    }

    public function update(Request $request, StockAlertService $alerts): JsonResponse
    {
        $values = $request->validate([
            'stock_warning_margin' => ['required', 'integer', 'min:0', 'max:1000'],
            'weekday_open' => ['required', 'date_format:H:i'],
            'weekday_close' => ['required', 'date_format:H:i', 'after:weekday_open'],
            'saturday_open' => ['required', 'date_format:H:i'],
            'saturday_close' => ['required', 'date_format:H:i', 'after:saturday_open'],
        ], [
            'weekday_close.after' => 'El cierre debe ser posterior a la apertura.',
            'saturday_close.after' => 'El cierre debe ser posterior a la apertura.',
        ]);

        DB::transaction(function () use ($values) {
            foreach ($values as $key => $value) {
                SystemSetting::updateOrCreate(['key' => $key], ['value' => (string) $value]);
            }
        });

        AuditLogger::record('settings.updated', $request->user(), null, $values);
        // Con otro margen cambian las alertas abiertas.
        $alerts->reconcile();

        return response()->json(['data' => $this->data()]);
    }

    /** @return array<string, int|string> */
    private function data(): array
    {
        $values = SystemSetting::values();

        return ['stock_warning_margin' => (int) $values[SystemSetting::WARNING_MARGIN]] + $values;
    }
}
