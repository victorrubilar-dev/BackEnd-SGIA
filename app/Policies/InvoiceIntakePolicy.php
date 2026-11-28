<?php

namespace App\Policies;

use App\Models\AnnualBudget;
use App\Models\InvoiceIntake;
use App\Models\User;

class InvoiceIntakePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->is_active && $user->hasRole([User::ROLE_DIRECTOR]);
    }

    public function view(User $user, InvoiceIntake $intake): bool
    {
        return $this->operatesOn($user);
    }

    /**
     * Subir una factura (presupuesto y compra opcionales): DIR-01 (cualquier carrera del área).
     */
    public function create(User $user, ?AnnualBudget $budget = null): bool
    {
        // El pañol solo deja un borrador, sin elegir presupuesto.
        if ($budget === null && $user->is_active && $user->hasRole([User::ROLE_WAREHOUSE])) {
            return true;
        }

        return $this->operatesOn($user);
    }

    public function update(User $user, InvoiceIntake $intake): bool
    {
        return $this->operatesOn($user);
    }

    private function operatesOn(User $user): bool
    {
        return $this->viewAny($user) && $user->managesBudgets();
    }
}
