<?php

namespace App\Http\Requests;

use Illuminate\Support\Arr;

/** `POST /api/me/reports/email`: como la suscripción, sin frecuencia y con el período elegido en la pantalla. */
class SendReportEmailRequest extends StoreReportSubscriptionRequest
{
    public function rules(): array
    {
        return Arr::except(parent::rules(), 'frequency') + [
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
        ];
    }

    public function messages(): array
    {
        return parent::messages() + [
            'from.required' => 'Indica desde cuándo.',
            'from.date_format' => 'La fecha de inicio no es válida.',
            'to.required' => 'Indica hasta cuándo.',
            'to.date_format' => 'La fecha de término no es válida.',
            'to.after_or_equal' => 'La fecha de término debe ser igual o posterior a la de inicio.',
        ];
    }
}
