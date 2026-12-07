<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Equipos que se montan en una unidad de maqueta (`docs/maqueta-componentes.md`).
 */
class AttachEquipmentUnitComponentsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('update', $this->route('equipmentUnit')) ?? false;
    }

    public function rules(): array
    {
        return [
            'unit_ids' => ['required', 'array', 'min:1', 'max:50'],
            'unit_ids.*' => ['integer', 'distinct', 'exists:equipment_units,id'],
        ];
    }

    public function messages(): array
    {
        return [
            'unit_ids.required' => 'Elige al menos un equipo.',
            'unit_ids.*.exists' => 'Una de las unidades elegidas no existe.',
        ];
    }
}
