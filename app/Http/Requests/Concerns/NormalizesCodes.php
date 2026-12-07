<?php

namespace App\Http\Requests\Concerns;

/**
 * Códigos escritos a mano (`master_code`, `codigo_activo`): sin espacios en los extremos y en
 * mayúsculas; vacío pasa a `null`.
 */
trait NormalizesCodes
{
    protected function normalizeCodes(string ...$fields): void
    {
        foreach ($fields as $field) {
            if (is_string($this->input($field))) {
                $code = mb_strtoupper(trim($this->input($field)));
                $this->merge([$field => $code === '' ? null : $code]);
            }
        }
    }

    /** @return list<string> */
    protected function assetCodeRules(): array
    {
        return ['sometimes', 'nullable', 'string', 'max:30', 'regex:/^[A-Z0-9._\-]+$/'];
    }

    /** @return array<string, string> */
    protected function assetCodeMessages(): array
    {
        return [
            'codigo_activo.max' => 'El código de activo no puede superar los 30 caracteres.',
            'codigo_activo.regex' => 'El código de activo solo admite letras, números, punto, guion y guion bajo.',
            'codigo_activo.prohibited' => 'El código de activo va en cada unidad de equipo o maqueta; los insumos no llevan.',
        ];
    }
}
