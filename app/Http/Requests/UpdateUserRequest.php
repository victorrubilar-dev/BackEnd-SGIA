<?php

namespace App\Http\Requests;

use App\Models\User;
use App\Rules\ChileanRut;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

class UpdateUserRequest extends FormRequest
{
    public function authorize(): bool
    {
        $targetUser = $this->route('user');

        return $this->user()?->can('update', $targetUser) ?? false;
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
        $targetUser = $this->route('user');
        $userId = $targetUser instanceof User ? $targetUser->id : $targetUser;

        return [
            'run' => ['sometimes', 'nullable', 'string', 'max:12', new ChileanRut, Rule::unique('users', 'run')->ignore($userId)],
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'email' => [
                'sometimes',
                'required',
                'string',
                'email',
                'max:255',
                Rule::unique('users', 'email')->ignore($userId),
            ],
            'role' => ['sometimes', 'required', 'string', Rule::in(User::ROLES)],
            'area' => ['nullable', 'string', 'max:255'],
            'password' => [
                'sometimes',
                'nullable',
                'string',
                Password::min(8)->letters()->numbers(),
                'confirmed',
            ],
            'password_confirmation' => ['required_with:password', 'string'],
            'is_active' => ['sometimes', 'boolean'],
            // Un pañolero no puede quedar sin pañol: al pasar a pañolero o al cambiar el pañol de uno.
            'storeroom_id' => [Rule::requiredIf(fn () => $targetUser instanceof User
                && ($this->input('role') ?? $targetUser->role) === User::ROLE_WAREHOUSE
                && ($this->has('storeroom_id') || $targetUser->storeroom_id === null)), 'nullable', 'integer', 'exists:storerooms,id'],
            'career_ids' => ['sometimes', 'array'],
            'career_ids.*' => ['integer', 'distinct', 'exists:careers,id'],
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
            'name.required' => 'El nombre completo es requerido.',
            'email.required' => 'El correo electrónico es requerido.',
            'email.email' => 'El correo electrónico debe ser una dirección válida.',
            'email.unique' => 'Este correo electrónico ya está registrado por otro usuario.',
            'role.required' => 'El rol de usuario es requerido.',
            'role.in' => 'El rol seleccionado no es válido.',
            'password.confirmed' => 'La confirmación de la contraseña no coincide.',
            'password_confirmation.required_with' => 'Debes confirmar la contraseña al actualizarla.',
        ];
    }
}
