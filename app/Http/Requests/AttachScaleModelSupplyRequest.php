<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Insumo que se usa en una unidad de maqueta (`docs/maqueta-componentes.md`).
 */
class AttachScaleModelSupplyRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('update', $this->route('equipmentUnit')) ?? false;
    }

    public function rules(): array
    {
        return [
            'product_id' => ['required', 'integer', 'exists:products,id'],
            'quantity' => ['required', 'integer', 'min:1', 'max:100000'],
        ];
    }

    public function messages(): array
    {
        return [
            'product_id.required' => 'Elige el insumo.',
            'product_id.exists' => 'El insumo no existe.',
            'quantity.min' => 'La cantidad debe ser al menos 1.',
        ];
    }
}
