<?php

namespace App\Policies;

use App\Models\AttendanceLocation;
use App\Models\User;

class AttendanceLocationPolicy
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
    public function view(User $user, AttendanceLocation $attendanceLocation): bool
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
    public function update(User $user, AttendanceLocation $attendanceLocation): bool
    {
        return $this->canManage($user);
    }

    /**
     * Determine whether the user can delete the model.
     */
    public function delete(User $user, AttendanceLocation $attendanceLocation): bool
    {
        return false;
    }

    /**
     * Determine whether the user can restore the model.
     */
    public function restore(User $user, AttendanceLocation $attendanceLocation): bool
    {
        return false;
    }

    /**
     * Determine whether the user can permanently delete the model.
     */
    public function forceDelete(User $user, AttendanceLocation $attendanceLocation): bool
    {
        return false;
    }

    private function canManage(User $user): bool
    {
        return $user->isActive()
            && ($user->isSuperAdmin() || $user->isAdminKepegawaian());
    }
}
