<?php

namespace App\Services;

use App\Models\Employee;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class EmployeeAccountService
{
    public function createAutomaticAccount(int $employeeId): User
    {
        return DB::transaction(function () use ($employeeId): User {
            $employee = $this->lockEmployee($employeeId);
            $this->ensureEmployeeHasNoAccount($employee);

            $user = new User([
                'name' => $employee->name,
                'email' => $this->generateInternalEmail($employee),
                'password' => 'password',
                'role' => User::ROLE_EMPLOYEE,
                'school_level' => null,
                'position' => $employee->position,
                'is_active' => true,
            ]);
            $user->must_change_password = false;
            $user->save();

            $employee->update(['user_id' => $user->id]);

            return $user->refresh();
        });
    }

    public function create(int $employeeId, string $email, string $password): User
    {
        return DB::transaction(function () use ($employeeId, $email, $password): User {
            $employee = $this->lockEmployee($employeeId);
            $this->ensureEmployeeHasNoAccount($employee);
            $this->ensureEmailIsAvailable($email);

            $user = User::query()->create([
                'name' => $employee->name,
                'email' => $email,
                'password' => $password,
                'role' => User::ROLE_EMPLOYEE,
                'school_level' => null,
                'position' => $employee->position,
                'is_active' => true,
            ]);

            $employee->update(['user_id' => $user->id]);

            return $user->refresh();
        });
    }

    public function link(int $employeeId, int $userId): User
    {
        return DB::transaction(function () use ($employeeId, $userId): User {
            $employee = $this->lockEmployee($employeeId);
            $this->ensureEmployeeHasNoAccount($employee);
            $user = User::query()->lockForUpdate()->findOrFail($userId);

            if (! $user->isEmployee()) {
                throw ValidationException::withMessages([
                    'existingAccountId' => 'Hanya akun dengan role Pegawai yang dapat dihubungkan.',
                ]);
            }

            if (Employee::query()->where('user_id', $user->id)->lockForUpdate()->first() !== null) {
                throw ValidationException::withMessages([
                    'existingAccountId' => 'Akun tersebut sudah terhubung dengan pegawai lain.',
                ]);
            }

            $user->update([
                'name' => $employee->name,
                'position' => $employee->position,
                'school_level' => null,
            ]);
            $employee->update(['user_id' => $user->id]);

            return $user->refresh();
        });
    }

    public function updateEmail(int $employeeId, string $email): User
    {
        return DB::transaction(function () use ($employeeId, $email): User {
            [$employee, $user] = $this->lockLinkedAccount($employeeId);
            $this->ensureEmailIsAvailable($email, $user->id);
            $user->update(['email' => $email]);

            return $user->refresh();
        });
    }

    public function resetPassword(int $employeeId): User
    {
        $this->ensureTargetedSessionRevocationIsSupported();

        return DB::transaction(function () use ($employeeId): User {
            [$employee, $user] = $this->lockLinkedAccount($employeeId);
            $user->password = 'password';
            $user->must_change_password = false;
            $user->setRememberToken(Str::random(60));
            $user->save();

            $this->revokeSessions($user);

            return $user->refresh();
        });
    }

    public function toggleStatus(int $employeeId): User
    {
        return DB::transaction(function () use ($employeeId): User {
            [$employee, $user] = $this->lockLinkedAccount($employeeId);
            $user->update(['is_active' => ! $user->is_active]);

            return $user->refresh();
        });
    }

    public function detach(int $employeeId): User
    {
        return DB::transaction(function () use ($employeeId): User {
            [$employee, $user] = $this->lockLinkedAccount($employeeId);
            $user->update(['is_active' => false]);
            $employee->update(['user_id' => null]);

            return $user->refresh();
        });
    }

    public function syncIdentity(int $employeeId): void
    {
        DB::transaction(function () use ($employeeId): void {
            $employee = $this->lockEmployee($employeeId);

            if ($employee->user_id === null) {
                return;
            }

            $user = User::query()->lockForUpdate()->findOrFail($employee->user_id);

            if (! $user->isEmployee()) {
                throw ValidationException::withMessages([
                    'employeeNumber' => 'Relasi akun pegawai tidak valid. Hubungi administrator sistem.',
                ]);
            }

            $user->update([
                'name' => $employee->name,
                'position' => $employee->position,
                'school_level' => null,
            ]);
        });
    }

    private function lockEmployee(int $employeeId): Employee
    {
        return Employee::query()->lockForUpdate()->findOrFail($employeeId);
    }

    private function ensureEmployeeHasNoAccount(Employee $employee): void
    {
        if ($employee->user_id !== null) {
            throw ValidationException::withMessages([
                'email' => 'Pegawai ini sudah memiliki akun login.',
            ]);
        }
    }

    private function ensureEmailIsAvailable(string $email, ?int $ignoredUserId = null): void
    {
        $query = User::query()->where('email', $email)->lockForUpdate();

        if ($ignoredUserId !== null) {
            $query->where('id', '!=', $ignoredUserId);
        }

        if ($query->exists()) {
            throw ValidationException::withMessages([
                'email' => 'Email sudah digunakan akun lain.',
            ]);
        }
    }

    private function generateInternalEmail(Employee $employee): string
    {
        $baseLocalPart = 'employee-'.$employee->getKey();
        $email = $baseLocalPart.'@accounts.invalid';

        while (User::query()->where('email', $email)->exists()) {
            $email = $baseLocalPart.'-'.Str::lower(Str::random(12)).'@accounts.invalid';
        }

        return $email;
    }

    public function ensureTargetedSessionRevocationIsSupported(): void
    {
        if (config('session.driver') !== 'database') {
            throw new RuntimeException('Pencabutan session terarah memerlukan database session.');
        }

        $sessionConnection = $this->sessionConnectionName();

        if ($sessionConnection !== config('database.default')) {
            throw new RuntimeException('Session dan akun harus memakai koneksi database yang sama agar pencabutan tetap atomic.');
        }

        $sessionTable = config('session.table');

        if (! is_string($sessionTable)
            || trim($sessionTable) === ''
            || ! Schema::connection($sessionConnection)->hasColumns($sessionTable, ['id', 'user_id', 'payload', 'last_activity'])) {
            throw new RuntimeException('Tabel database session tidak valid untuk pencabutan terarah.');
        }
    }

    public function revokeSessions(User $user): int
    {
        $this->ensureTargetedSessionRevocationIsSupported();

        return DB::connection($this->sessionConnectionName())
            ->table((string) config('session.table'))
            ->where('user_id', $user->id)
            ->delete();
    }

    private function sessionConnectionName(): string
    {
        $sessionConnection = config('session.connection');

        return is_string($sessionConnection) && $sessionConnection !== ''
            ? $sessionConnection
            : (string) config('database.default');
    }

    /** @return array{Employee, User} */
    private function lockLinkedAccount(int $employeeId): array
    {
        $employee = $this->lockEmployee($employeeId);

        if ($employee->user_id === null) {
            throw ValidationException::withMessages([
                'account' => 'Pegawai belum memiliki akun login.',
            ]);
        }

        $user = User::query()->lockForUpdate()->findOrFail($employee->user_id);

        if (! $user->isEmployee()) {
            throw ValidationException::withMessages([
                'account' => 'Relasi akun pegawai tidak valid.',
            ]);
        }

        return [$employee, $user];
    }
}
