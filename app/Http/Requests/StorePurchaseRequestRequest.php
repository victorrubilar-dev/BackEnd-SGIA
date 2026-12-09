<?php

namespace App\Http\Requests;

use App\Models\PurchaseRequest;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StorePurchaseRequestRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', PurchaseRequest::class) ?? false;
    }

    public function rules(): array
    {
        return [
            // Solo el presupuesto del año en curso: los de años anteriores quedan como historial.
            'annual_budget_id' => ['required', 'integer', Rule::exists('annual_budgets', 'id')->where('year', now()->year)],
            'notes' => ['nullable', 'string', 'max:2000'],
            ...PurchaseRequestItemRules::rules(required: true),
        ];
    }

    public function messages(): array
    {
        return [
            'annual_budget_id.required' => 'Selecciona el presupuesto (carrera y año) de la solicitud.',
            'annual_budget_id.exists' => 'El presupuesto no existe o no es del año en curso.',
            ...PurchaseRequestItemRules::messages(),
        ];
    }
}
