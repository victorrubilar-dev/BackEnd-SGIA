<?php

namespace App\Http\Requests;

use App\Models\MaintenanceRecord;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class FinishMaintenanceRecordRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('update', $this->route('maintenanceRecord')) ?? false;
    }

    public function rules(): array
    {
        return [
            'result' => ['required', 'string', Rule::in(MaintenanceRecord::RESULTS)],
            'technical_notes' => ['nullable', 'string', 'max:5000'],
            'activity_description' => ['required', 'string', 'max:2000'],
            // Fecha de realización (ficha de mantenimiento); por defecto, hoy.
            'performed_at' => ['nullable', 'date', 'before_or_equal:today', 'after_or_equal:'.$this->route('maintenanceRecord')?->started_at?->toDateString()],
        ];
    }

    public function messages(): array
    {
        return [
            'result.required' => 'Indica el resultado de la mantención (operativo o baja).',
            'result.in' => 'El resultado debe ser operativo o baja.',
            'activity_description.required' => 'Describe qué se le hizo al equipo.',
            'performed_at.before_or_equal' => 'La fecha de realización no puede ser futura.',
            'performed_at.after_or_equal' => 'La fecha de realización no puede ser anterior al inicio de la mantención.',
        ];
    }
}
