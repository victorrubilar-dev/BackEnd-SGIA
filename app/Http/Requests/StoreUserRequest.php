<?php

namespace App\Http\Requests;

use App\Models\User;
use App\Rules\ChileanRut;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

class StoreUserRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', User::class) ?? false;
    }

    /** El RUN se guarda normalizado (`12345678-9`): así la unicidad no depende del formato. */
    protected function prepareForValidation(): void
    {
        $run = $this->input('run');
        if (is_string($run) && ChileanRut::isValid($run)) {
            $this->merge(['run' => ChileanRut::normalize($run)]);
        } elseif ($run === '') {
            $this->merge(['run' => null]);
        }
    }

    public function rules(): array
    {
        return [
            'run' => ['nullable', 'string', 'max:12', new ChileanRut, Rule::unique('users', 'run')],
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', 'unique:users,email'],
            'role' => ['required', 'string', Rule::in(User::ROLES)],
            'area' => ['nullable', 'string', 'max:255'],
            'password' => [
                'required',
                'string',
                Password::min(8)->letters()->numbers(),
                'confirmed',
            ],
            'password_confirmation' => ['required', 'string'],
            'is_active' => ['sometimes', 'boolean'],
            // El pañolero ve y opera solo su pañol (y las salas): se le asigna uno al crearlo.
            'storeroom_id' => [Rule::requiredIf(fn () => $this->input('role') === User::ROLE_WAREHOUSE), 'nullable', 'integer', Rule::exists('storerooms', 'id')->where('is_active', true)],
            'career_ids' => ['sometimes', 'array'],
            'career_ids.*' => ['integer', 'distinct', Rule::exists('careers', 'id')->where('is_active', true)],
        ];
    }

    public function messages(): array
    {
        return [
            'storeroom_id.exists' => 'El pañol seleccionado no existe.',
            'storeroom_id.required' => 'Asigna el pañol del pañolero.',
            'career_ids.array' => 'career_ids debe ser una lista de carreras.',
            'career_ids.*.exists' => 'Una de las carreras seleccionadas no existe.',
            'career_ids.*.distinct' => 'Las carreras no pueden repetirse.',
            'run.unique' => 'Este RUN ya está registrado.',
            'name.required' => 'El nombre completo es requerido.',
            'email.required' => 'El correo electrónico es requerido.',
            'email.email' => 'El correo electrónico debe ser una dirección válida.',
            'email.unique' => 'Este correo electrónico ya está registrado.',
            'role.required' => 'El rol de usuario es requerido.',
            'role.in' => 'El rol seleccionado no es válido.',
            'password.required' => 'La contraseña es requerida.',
            'password.confirmed' => 'La confirmación de la contraseña no coincide.',
            'password_confirmation.required' => 'Debes confirmar la contraseña.',
        ];
    }
}
