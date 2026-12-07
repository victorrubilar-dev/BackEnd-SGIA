<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\NormalizesCodes;
use App\Models\Product;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreProductRequest extends FormRequest
{
    use NormalizesCodes;

    public function authorize(): bool
    {
        return $this->user()?->can('create', Product::class) ?? false;
    }

    protected function prepareForValidation(): void
    {
        $this->normalizeCodes('master_code', 'codigo_activo');

        // Código de activo por unidad (equipos y maquetas): mismo formato que el general.
        if (is_array($this->input('units'))) {
            $this->merge(['units' => array_map(function ($unit) {
                if (is_array($unit) && is_string($unit['codigo_activo'] ?? null)) {
                    $code = mb_strtoupper(trim($unit['codigo_activo']));
                    $unit['codigo_activo'] = $code === '' ? null : $code;
                }

                return $unit;
            }, $this->input('units'))]);
        }
    }

    public function rules(): array
    {
        return [
            'name' => [
                'required',
                'string',
                'max:255',
                'regex:'.Product::NAME_REGEX,
            ],
            'description' => ['nullable', 'string'],
            // Las maquetas las construye INACAP: sin marca ni modelo.
            'brand' => ['sometimes', 'nullable', 'string', 'max:100', Rule::prohibitedIf(fn () => $this->isScaleModel() && $this->filled('brand'))],
            'model' => ['sometimes', 'nullable', 'string', 'max:100', Rule::prohibitedIf(fn () => $this->isScaleModel() && $this->filled('model'))],
            'barcode' => ['nullable', 'string', 'max:50', 'regex:/^[A-Za-z0-9._-]+$/', 'unique:products,barcode'],
            'type' => ['sometimes', 'string', Rule::in(Product::TYPES)],
            'quantity' => ['required', 'integer', 'min:0'],
            'units' => ['sometimes', 'array', 'max:'.max(0, (int) $this->input('quantity'))],
            'units.*.serial_number' => ['nullable', 'string', 'max:100', 'distinct', 'unique:equipment_units,serial_number'],
            // Maquetas: equipos e insumos de cada unidad (docs/maqueta-componentes.md).
            'units.*.component_unit_ids' => ['sometimes', 'array', 'max:50', Rule::prohibitedIf(fn () => ! $this->isScaleModel())],
            'units.*.component_unit_ids.*' => ['integer', 'exists:equipment_units,id'],
            'units.*.supplies' => ['sometimes', 'array', 'max:50', Rule::prohibitedIf(fn () => ! $this->isScaleModel())],
            'units.*.supplies.*.product_id' => ['required', 'integer', 'exists:products,id'],
            'units.*.supplies.*.quantity' => ['required', 'integer', 'min:1', 'max:100000'],
            'stock_minimo' => ['sometimes', 'integer', 'min:0'],
            'supplier_id' => ['nullable', 'integer', 'exists:suppliers,id'],
            'cajon_id' => ['nullable', 'integer', 'exists:cajones,id'],
            'location_id' => ['nullable', 'integer', 'exists:locations,id'],
            'sala' => ['sometimes', 'nullable', 'string', 'max:50'],
            'cajon' => ['sometimes', 'nullable', 'string', 'max:50'],
            'descripcion' => ['sometimes', 'nullable', 'string', 'max:255'],
            'area' => ['nullable', 'string', 'max:255'],
            'category_id' => ['required', 'integer', Rule::exists('categories', 'id')->where('is_active', true)],
            'master_code' => ['sometimes', 'nullable', 'string', 'max:30', 'regex:/^[A-Z0-9._\-]+$/', Rule::unique('products', 'master_code')],
            // Equipos y maquetas: se asigna a cada unidad creada (se numeran -01, -02 si se repite); los insumos no llevan.
            'codigo_activo' => [...$this->assetCodeRules(), Rule::prohibitedIf(
                fn () => $this->input('type', Product::TYPE_EQUIPMENT) === Product::TYPE_SUPPLY && $this->filled('codigo_activo')
            )],
            'units.*.codigo_activo' => ['nullable', 'string', 'max:30', 'regex:/^[A-Z0-9._\-]+$/'],
            'oracle_category_id' => ['sometimes', 'nullable', 'integer', 'exists:oracle_categories,id'],
            'career_id' => [Rule::requiredIf(fn () => $this->needsGeneratedCode()), 'nullable', 'integer', Rule::exists('careers', 'id')->whereNotNull('code')->where('is_active', true)],
            'maintenance_priority' => ['sometimes', 'string', Rule::in(Product::MAINTENANCE_PRIORITIES)],
            'requires_calibration' => ['sometimes', 'boolean'],
            'maintenance_frequency_months' => ['nullable', 'integer', 'min:1', 'max:240'],
            'reference_price' => ['nullable', 'numeric', 'min:0', 'max:9999999999999'],
            'photo_url' => ['nullable', 'string', 'max:500'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    private function isScaleModel(): bool
    {
        return $this->input('type') === Product::TYPE_SCALE_MODEL;
    }

    /**
     * Insumo sin `barcode`, o equipo/maqueta con unidades por crear: el código se genera
     * con el secuenciador y exige una carrera con código.
     */
    private function needsGeneratedCode(): bool
    {
        $type = $this->input('type', Product::TYPE_EQUIPMENT);

        return ($type === Product::TYPE_SUPPLY && empty($this->input('barcode')))
            || ($type !== Product::TYPE_SUPPLY && (int) $this->input('quantity') > 0);
    }

    public function messages(): array
    {
        return [
            'name.required' => 'El nombre del producto es obligatorio.',
            'name.regex' => 'El nombre del producto no debe contener caracteres especiales.',
            'type.in' => 'El tipo de producto debe ser equipo, insumo o maqueta.',
            'category_id.required' => 'La categoría del producto es obligatoria.',
            'category_id.exists' => 'La categoría seleccionada no existe.',
            'units.*.codigo_activo.regex' => 'El código de activo solo admite letras, números, punto, guion y guion bajo.',
            'units.*.codigo_activo.max' => 'El código de activo no puede superar los 30 caracteres.',
            'brand.prohibited' => 'Una maqueta no lleva marca.',
            'model.prohibited' => 'Una maqueta no lleva modelo.',
            'units.*.component_unit_ids.prohibited' => 'Solo las maquetas llevan equipos.',
            'units.*.supplies.prohibited' => 'Solo las maquetas llevan insumos.',
            'master_code.max' => 'El código maestro no puede superar los 30 caracteres.',
            'master_code.regex' => 'El código maestro solo admite letras, números, punto, guion y guion bajo.',
            'master_code.unique' => 'El código maestro ya está asignado a otro producto.',
            ...$this->assetCodeMessages(),
            'oracle_category_id.exists' => 'La descripción de categoría seleccionada no existe.',
            'career_id.required' => 'La carrera es obligatoria para generar el código de barras.',
            'units.max' => 'No puedes indicar más series que la cantidad de unidades.',
            'units.*.serial_number.unique' => 'Uno de los números de serie ya está registrado.',
            'units.*.serial_number.distinct' => 'Los números de serie no pueden repetirse.',
            'career_id.exists' => 'La carrera seleccionada no existe o no tiene código.',
            'maintenance_priority.in' => 'La prioridad de mantención debe ser A, B o C.',
            'quantity.required' => 'La cantidad de stock es obligatoria.',
            'quantity.integer' => 'La cantidad debe ser un número entero.',
            'quantity.min' => 'La cantidad de producto debe ser positiva o cero.',
            'supplier_id.exists' => 'El proveedor seleccionado no existe en el sistema.',
            'cajon_id.exists' => 'El cajón seleccionado no existe.',
            'location_id.exists' => 'La ubicación seleccionada no es válida.',
            'barcode.unique' => 'El código de barras ya está registrado para otro producto.',
            'barcode.regex' => 'El código de barras solo admite letras, números, punto, guion y guion bajo.',
            'stock_minimo.min' => 'El stock mínimo no puede ser negativo.',
        ];
    }
}
