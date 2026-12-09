<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdatePurchaseRequestRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('manage', $this->route('purchaseRequest')) ?? false;
    }

    public function rules(): array
    {
        return [
            // Solo el presupuesto del año en curso: los de años anteriores quedan como historial.
            'annual_budget_id' => ['sometimes', 'integer', Rule::exists('annual_budgets', 'id')->where('year', now()->year)],
            'notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
            ...PurchaseRequestItemRules::rules(required: false),
        ];
    }

    public function messages(): array
    {
        return [
            'annual_budget_id.exists' => 'El presupuesto no existe o no es del año en curso.',
            ...PurchaseRequestItemRules::messages(),
        ];
    }
}
