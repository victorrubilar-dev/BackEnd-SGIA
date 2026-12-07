<?php

namespace App\Http\Resources;

use App\Models\ScaleModelSupply;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin ScaleModelSupply
 */
class ScaleModelSupplyResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'product_id' => $this->product_id,
            'product_name' => $this->whenLoaded('product', fn () => $this->product?->name),
            'barcode' => $this->whenLoaded('product', fn () => $this->product?->barcode),
            'brand' => $this->whenLoaded('product', fn () => $this->product?->brand),
            'model' => $this->whenLoaded('product', fn () => $this->product?->model),
            'quantity' => $this->quantity,
            'removed_at' => $this->removed_at?->toIso8601String(),
            'removal_outcome' => $this->removal_outcome,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
