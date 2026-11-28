<?php

namespace App\Http\Requests;

use App\Models\Storeroom;

class UpdateStoreroomRequest extends StoreStoreroomRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('update', $this->route('storeroom')) ?? false;
    }

    public function rules(): array
    {
        $rules = parent::rules();
        $rules['name'][0] = 'sometimes';
        $rules['code'][0] = 'sometimes';

        // El pañol por defecto no se puede dar de baja: lo usan préstamos y usuarios sin pañol.
        $rules['is_active'] = ['sometimes', 'boolean', function (string $attribute, mixed $value, \Closure $fail): void {
            if (! filter_var($value, FILTER_VALIDATE_BOOLEAN) && $this->route('storeroom')?->is(Storeroom::default())) {
                $fail('El pañol principal no se puede desactivar.');
            }
        }];

        return $rules;
    }
}
