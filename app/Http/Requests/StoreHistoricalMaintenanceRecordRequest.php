<?php

namespace App\Http\Requests;

use App\Models\MaintenanceRecord;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Mantención ya realizada que se pasa desde la ficha en papel (fecha, actividad, empresa, OC y costo).
 */
class StoreHistoricalMaintenanceRecordRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', MaintenanceRecord::class) ?? false;
    }

    public function rules(): array
    {
        return [
            'performed_at' => ['required', 'date', 'before_or_equal:today'],
            'maintenance_type' => ['required', 'string', Rule::in(MaintenanceRecord::TYPES)],
            'execution_mode' => ['sometimes', 'string', Rule::in(MaintenanceRecord::MODES)],
            'external_supplier_id' => ['nullable', 'required_if:execution_mode,'.MaintenanceRecord::MODE_EXTERNAL, 'integer', 'exists:suppliers,id'],
            'activity_description' => ['required', 'string', 'max:2000'],
            'purchase_order_number' => ['nullable', 'string', 'max:50'],
            'repair_cost' => ['nullable', 'numeric', 'min:0', 'max:9999999999999'],
            'technical_notes' => ['nullable', 'string', 'max:5000'],
        ];
    }

    public function messages(): array
    {
        return [
            'performed_at.required' => 'Indica la fecha en que se realizó la mantención.',
            'performed_at.before_or_equal' => 'La fecha de realización no puede ser futura.',
            'activity_description.required' => 'Describe qué se le hizo al equipo.',
            'external_supplier_id.required_if' => 'Una mantención externa necesita la empresa que la realizó.',
        ];
    }
}
