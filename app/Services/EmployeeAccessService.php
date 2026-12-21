<?php

namespace App\Services;

use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

class EmployeeAccessService
{
    public function denialMessage(User $user, ?CarbonInterface $today = null): ?string
    {
        if (! $user->isActive()) {
            return 'Akun Anda sedang dinonaktifkan. Hubungi administrator.';
        }

        if (! $user->isEmployee()) {
            return null;
        }

        $employee = $user->employee;

        if ($employee === null) {
            return 'Akun Anda belum terhubung dengan data pegawai. Hubungi administrator.';
        }

        if (! $employee->is_active) {
            return 'Status kepegawaian Anda sedang dinonaktifkan. Hubungi administrator.';
        }

        $currentDate = ($today ?? CarbonImmutable::now($this->timezone()))->toImmutable()->startOfDay();

        if ($employee->joined_at->gt($currentDate)) {
            return 'Masa kerja Anda belum dimulai. Hubungi administrator.';
        }

        if ($employee->ended_at !== null && $employee->ended_at->lt($currentDate)) {
            return 'Masa kerja Anda telah berakhir. Hubungi administrator.';
        }

        return null;
    }

    public function allows(User $user, ?CarbonInterface $today = null): bool
    {
        return $this->denialMessage($user, $today) === null;
    }

    private function timezone(): string
    {
        return (string) config('app.timezone', 'Asia/Jakarta');
    }
}
