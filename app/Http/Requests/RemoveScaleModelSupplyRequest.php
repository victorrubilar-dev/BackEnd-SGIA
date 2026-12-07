<?php

namespace App\Http\Requests;

use App\Models\ScaleModelSupply;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Quitar un insumo de una maqueta: indica si volvió al stock o se gastó (`docs/maqueta-componentes.md`).
 */
class RemoveScaleModelSupplyRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('update', $this->route('equipmentUnit')) ?? false;
    }

    public function rules(): array
    {
        return [
            'outcome' => ['required', 'string', Rule::in(ScaleModelSupply::OUTCOMES)],
        ];
    }

    public function messages(): array
    {
        return [
            'outcome.required' => 'Indica si el insumo volvió al stock o se gastó.',
            'outcome.in' => 'El insumo vuelve al stock (devuelto) o se gastó (gastado).',
        ];
    }
}
