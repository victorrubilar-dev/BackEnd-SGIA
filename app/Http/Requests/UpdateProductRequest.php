<?php

namespace App\Http\Requests;

use App\Models\Product;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateProductRequest extends FormRequest
{
    public function authorize(): bool
    {
        $product = $this->route('product');

        return $this->user()?->can('update', $product) ?? false;
    }

    /**
     * `master_code` y `codigo_activo` se guardan sin espacios en los extremos y en mayúsculas; vacío pasa a `null`.
     */
    protected function prepareForValidation(): void
    {
        foreach (['master_code', 'codigo_activo'] as $field) {
            if (is_string($this->input($field))) {
                $code = mb_strtoupper(trim($this->input($field)));
                $this->merge([$field => $code === '' ? null : $code]);
            }
        }
    }

    public function rules(): array
    {
        $product = $this->route('product');
        $productId = $product instanceof Product ? $product->id : $product;

        return [
            'name' => [
                'sometimes',
                'required',
                'string',
                'max:255',
                'regex:/^[a-zA-Z0-9\sáéíóúÁÉÍÓÚñÑüÜ\-\.\,\/]+$/u',
            ],
            'description' => ['nullable', 'string'],
            'barcode' => [
                'sometimes',
                'string',
                'max:50',
                'regex:/^[A-Za-z0-9._-]+$/',
                Rule::unique('products', 'barcode')->ignore($productId),
            ],
            'type' => ['sometimes', 'required', 'string', Rule::in(Product::TYPES)],
            'quantity' => ['sometimes', 'required', 'integer', 'min:0'],
            'stock_minimo' => ['sometimes', 'integer', 'min:0'],
            'supplier_id' => ['nullable', 'integer', 'exists:suppliers,id'],
            'cajon_id' => ['nullable', 'integer', 'exists:cajones,id'],
            'location_id' => ['nullable', 'integer', 'exists:locations,id'],
            'sala' => ['sometimes', 'nullable', 'string', 'max:50'],
            'cajon' => ['sometimes', 'nullable', 'string', 'max:50'],
            'descripcion' => ['sometimes', 'nullable', 'string', 'max:255'],
            'area' => ['nullable', 'string', 'max:255'],
            'category_id' => ['sometimes', 'integer', 'exists:categories,id'],
            'master_code' => ['sometimes', 'nullable', 'string', 'max:30', 'regex:/^[A-Z0-9._\-]+$/', Rule::unique('products', 'master_code')->ignore($productId)],
            'codigo_activo' => ['sometimes', 'nullable', 'string', 'max:30', 'regex:/^[A-Z0-9._\-]+$/'],
            'oracle_category_id' => ['sometimes', 'nullable', 'integer', 'exists:oracle_categories,id'],
            'career_id' => ['nullable', 'integer', 'exists:careers,id'],
            'maintenance_priority' => ['sometimes', 'string', Rule::in(Product::MAINTENANCE_PRIORITIES)],
            'requires_calibration' => ['sometimes', 'boolean'],
            'maintenance_frequency_months' => ['nullable', 'integer', 'min:1', 'max:240'],
            'reference_price' => ['nullable', 'numeric', 'min:0', 'max:9999999999999'],
            'photo_url' => ['nullable', 'string', 'max:500'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return [
            'name.regex' => 'El nombre del producto no debe contener caracteres especiales.',
            'type.in' => 'El tipo de producto debe ser equipo, insumo o maqueta.',
            'category_id.exists' => 'La categoría seleccionada no existe.',
            'master_code.max' => 'El código maestro no puede superar los 30 caracteres.',
            'master_code.regex' => 'El código maestro solo admite letras, números, punto, guion y guion bajo.',
            'master_code.unique' => 'El código maestro ya está asignado a otro producto.',
            'codigo_activo.max' => 'El código de activo no puede superar los 30 caracteres.',
            'codigo_activo.regex' => 'El código de activo solo admite letras, números, punto, guion y guion bajo.',
            'oracle_category_id.exists' => 'La descripción de categoría seleccionada no existe.',
            'career_id.exists' => 'La carrera seleccionada no existe.',
            'maintenance_priority.in' => 'La prioridad de mantención debe ser A, B o C.',
            'quantity.min' => 'La cantidad de producto debe ser positiva o cero.',
            'supplier_id.exists' => 'El proveedor seleccionado no existe en el sistema.',
            'cajon_id.exists' => 'El cajón seleccionado no existe.',
            'barcode.unique' => 'El código de barras ya está registrado para otro producto.',
            'barcode.regex' => 'El código de barras solo admite letras, números, punto, guion y guion bajo.',
            'stock_minimo.min' => 'El stock mínimo no puede ser negativo.',
        ];
    }
}
