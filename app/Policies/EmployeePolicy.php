<?php

namespace App\Policies;

use App\Models\Employee;
use App\Models\User;

class EmployeePolicy
{
    /**
     * Determine whether the user can view any models.
     */
    public function viewAny(User $user): bool
    {
        return $this->canManage($user);
    }

    /**
     * Determine whether the user can view the model.
     */
    public function view(User $user, Employee $employee): bool
    {
        return $this->canManage($user);
    }

    /**
     * Determine whether the user can create models.
     */
    public function create(User $user): bool
    {
        return $this->canManage($user);
    }

    /**
     * Determine whether the user can update the model.
     */
    public function update(User $user, Employee $employee): bool
    {
        return $this->canManage($user);
    }

    public function updateOwnBiodata(User $user, Employee $employee): bool
    {
        return $user->isActive()
            && $user->isEmployee()
            && $employee->user_id === $user->id;
    }

    public function import(User $user): bool
    {
        return $user->isActive() && ($user->isSuperAdmin() || $user->isAdminKepegawaian());
    }

    public function bulkUpdate(User $user): bool
    {
        return $user->isActive() && ($user->isSuperAdmin() || $user->isAdminKepegawaian());
    }

    public function export(User $user): bool
    {
        return $user->isActive() && ($user->isSuperAdmin() || $user->isAdminKepegawaian());
    }

    public function manageBiodata(User $user): bool
    {
        return $user->isActive() && ($user->isSuperAdmin() || $user->isAdminKepegawaian());
    }

    public function manageAccount(User $user, Employee $employee): bool
    {
        if (! $user->isActive() || (! $user->isSuperAdmin() && ! $user->isAdminKepegawaian())) {
            return false;
        }

        return $employee->user_id === null || $employee->user?->isEmployee() === true;
    }

    /**
     * Determine whether the user can delete the model.
     */
    public function delete(User $user, Employee $employee): bool
    {
        return false;
    }

    /**
     * Determine whether the user can restore the model.
     */
    public function restore(User $user, Employee $employee): bool
    {
        return false;
    }

    /**
     * Determine whether the user can permanently delete the model.
     */
    public function forceDelete(User $user, Employee $employee): bool
    {
        return $user->isActive() && ($user->isSuperAdmin() || $user->isAdminKepegawaian());
    }

    private function canManage(User $user): bool
    {
        return $user->canManageKepegawaian();
    }
}
