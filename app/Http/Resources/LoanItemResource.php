<?php

namespace App\Http\Resources;

use App\Models\EquipmentUnit;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Carbon;

class LoanItemResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $product = $this->relationLoaded('product') ? $this->product : null;
        $cajon = $product?->relationLoaded('cajon') ? $product->cajon : null;
        $location = $product?->relationLoaded('location') ? $product->location : null;

        if ($location === null && $cajon !== null && $cajon->relationLoaded('location')) {
            $location = $cajon->location;
        }

        return [
            'id' => $this->id,
            'loan_id' => $this->loan_id,
            'product_id' => $this->product_id,
            'product' => new ProductResource($this->whenLoaded('product')),
            'name' => $this->name,
            'quantity' => (int) $this->quantity,
            'delivered_quantity' => (int) $this->delivered_quantity,
            'returned_quantity' => (int) $this->returned_quantity,
            'consumed_quantity' => (int) $this->consumed_quantity,
            'units' => $this->when($this->relationLoaded('units'), fn () => $this->units->map(fn ($unit) => [
                'id' => $unit->id,
                'code' => $unit->code,
                'serial_number' => $unit->serial_number,
                'status' => $unit->status,
                'returned_at' => $unit->pivot->returned_at ? Carbon::parse($unit->pivot->returned_at)->toIso8601String() : null,
                'return_condition' => $unit->pivot->return_condition,
                // Aviso «tiene un informe de novedades» en la devolución (GET /loans y /loans/{id}).
                ...($unit->relationLoaded('openIncidentReport') ? [
                    'open_incident_report' => $unit->openIncidentReport
                        ? ['id' => $unit->openIncidentReport->id, 'code' => $unit->openIncidentReport->code]
                        : null,
                ] : []),
                // Ubicación física de la unidad (no la del producto), para que el pañol la retire.
                ...$this->unitPlace($unit),
            ])->values()),
            'is_returned' => $this->returned_at !== null,
            'returned_at' => $this->returned_at?->toIso8601String(),
            'return_condition' => $this->return_condition,
            // Disponible y ubicación física se incluyen cuando se precarga el
            // producto (pañol: GET /api/loans/pending, REQ-10).
            'available_stock' => $product !== null ? (int) $product->quantity : null,
            'cajon' => $cajon !== null
                ? [
                    'id' => $cajon->id,
                    'codigo' => $cajon->codigo,
                    // Código completo para comparar con el escaneo (`L206-RACK-R1`).
                    'barcode' => $cajon->barcode,
                    'descripcion' => $cajon->descripcion,
                ]
                : null,
            'location' => $location !== null
                ? [
                    'id' => $location->id,
                    'nombre' => $location->nombre ?? $location->sala,
                    'tipo' => $location->tipo ?? 'sala',
                    'sala' => $location->sala ?? $location->nombre,
                    'cajon' => $cajon?->codigo ?? $location->cajon,
                    'descripcion' => $location->descripcion,
                ]
                : null,
        ];
    }

    /**
     * `cajon` y `location` de una unidad, si se precargó `units.cajon.location`.
     *
     * @return array{cajon: array<string, mixed>|null, location: array<string, mixed>|null}
     */
    private function unitPlace(EquipmentUnit $unit): array
    {
        $cajon = $unit->relationLoaded('cajon') ? $unit->cajon : null;
        $location = $cajon?->relationLoaded('location') ? $cajon->location : null;

        return [
            'cajon' => $cajon !== null
                ? ['id' => $cajon->id, 'codigo' => $cajon->codigo, 'barcode' => $cajon->barcode, 'descripcion' => $cajon->descripcion]
                : null,
            'location' => $location !== null
                ? [
                    'id' => $location->id,
                    'nombre' => $location->nombre ?? $location->sala,
                    'tipo' => $location->tipo ?? 'sala',
                    'storeroom_id' => $location->storeroom_id,
                ]
                : null,
        ];
    }
}
