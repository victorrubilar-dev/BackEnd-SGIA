<?php

namespace App\Http\Requests;

use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreInvoiceIntakeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null; // el rol y la carrera se validan con la policy en el controlador
    }

    public function rules(): array
    {
        return [
            'file' => ['required', 'file', 'mimes:pdf,png,jpg,jpeg,webp', 'max:10240'],
            'annual_budget_id' => ['nullable', 'integer', 'exists:annual_budgets,id'],
            'purchase_id' => ['nullable', Rule::prohibitedIf(fn () => $this->user()?->role === User::ROLE_WAREHOUSE || $this->boolean('without_purchase')), 'integer', 'exists:purchases,id'],
            // Atajo del flujo nuevo: liga la factura a la OC de la solicitud `SC-AAAA-NNNN`.
            'purchase_request_code' => ['nullable', Rule::prohibitedIf(fn () => $this->user()?->role === User::ROLE_WAREHOUSE || $this->boolean('without_purchase')), 'string', 'max:20'],
            // Factura que llega directo, sin orden de compra: no se asocia sola a una OC al confirmar.
            'without_purchase' => ['sometimes', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return [
            'purchase_id.prohibited' => 'El pañol sube la factura sin asociarla a una compra.',
            'purchase_request_code.prohibited' => 'El pañol sube la factura sin asociarla a una solicitud.',
            'file.required' => 'El archivo de la factura es obligatorio.',
            'file.mimes' => 'El formato del archivo debe ser PDF, imagen (PNG, JPG, WEBP).',
            'file.max' => 'El archivo no puede exceder los 10MB.',
            'annual_budget_id.exists' => 'El presupuesto no existe.',
            'purchase_id.exists' => 'La compra no existe.',
        ];
    }
}
