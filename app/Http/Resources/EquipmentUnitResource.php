<?php

namespace App\Http\Resources;

use App\Models\EquipmentUnit;
use App\Models\Loan;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin EquipmentUnit
 */
class EquipmentUnitResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $cajonLoaded = $this->relationLoaded('cajon') && $this->cajon !== null;
        $locationLoaded = $cajonLoaded && $this->cajon->relationLoaded('location');
        $storeroomLoaded = $locationLoaded && $this->cajon->location->relationLoaded('storeroom');

        return [
            'id' => $this->id,
            'product_id' => $this->product_id,
            'product' => new ProductResource($this->whenLoaded('product')),
            'code' => $this->code,
            'serial_number' => $this->serial_number,
            'codigo_activo' => $this->codigo_activo,
            'status' => $this->status,
            // Maqueta en la que está montado (equipos `en_maqueta`) y equipos montados (maquetas).
            'parent_unit_id' => $this->parent_unit_id,
            'parent_unit' => $this->whenLoaded('parentUnit', fn () => $this->parentUnit ? [
                'id' => $this->parentUnit->id,
                'code' => $this->parentUnit->code,
                'product_name' => $this->parentUnit->relationLoaded('product') ? $this->parentUnit->product?->name : null,
            ] : null),
            'components' => EquipmentUnitResource::collection($this->whenLoaded('components')),
            'supplies' => ScaleModelSupplyResource::collection($this->whenLoaded('supplies')),
            'cajon_id' => $this->cajon_id,
            'cajon' => new CajonResource($this->whenLoaded('cajon')),
            'location' => $this->when($locationLoaded, fn () => new LocationResource($this->cajon->location)),
            'storeroom' => $this->when($storeroomLoaded, fn () => new StoreroomResource($this->cajon->location->storeroom)),
            'active_loan' => $this->when($this->relationLoaded('loanItems'), fn () => $this->activeLoan($request)),
            'last_maintenance_at' => $this->last_maintenance_at?->toIso8601String(),
            'next_maintenance_at' => $this->next_maintenance_at?->toIso8601String(),
            'created_by' => $this->created_by,
            'updated_by' => $this->updated_by,
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }

    /**
     * Préstamo vigente de la unidad (requiere `loanItems.loan` cargado). El pañolero no ve
     * el préstamo si es de otro pañol.
     *
     * @return array<string, mixed>|null
     */
    private function activeLoan(Request $request): ?array
    {
        $storeroomId = $request->user()?->loanStoreroomId();

        $item = $this->loanItems->first(
            fn ($item) => $item->pivot->returned_at === null
                && in_array($item->loan?->status, [Loan::STATUS_IN_PROGRESS, Loan::STATUS_PROCESSED], true)
                && ($storeroomId === null || (int) $item->loan->storeroom_id === $storeroomId)
        );

        return $item ? [
            'id' => $item->loan->id,
            'code' => $item->loan->code,
            'status' => $item->loan->status,
            'borrower_name' => $item->loan->borrower_name,
            'due_date' => ($item->loan->due_date ?? $item->loan->loan_date)?->toDateString(),
        ] : null;
    }
}
