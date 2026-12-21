<?php

namespace App\Http\Requests\Auth;

use App\Models\Employee;
use App\Models\User;
use App\Services\EmployeeAccessService;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class EmployeeLoginRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'employee_number' => ['required', 'string', 'max:50'],
            'password' => ['required', 'string'],
            'remember' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * @throws ValidationException
     */
    public function authenticate(EmployeeAccessService $employeeAccessService): void
    {
        $this->ensureIsNotRateLimited();

        $employeeNumber = $this->normalizedEmployeeNumber();
        $employee = Employee::query()
            ->with('user')
            ->where('employee_number', $employeeNumber)
            ->first();
        $user = $employee?->user;

        if ($user instanceof User && $employee instanceof Employee) {
            $user->setRelation('employee', $employee);
        }

        if (! $user instanceof User
            || ! $user->isEmployee()
            || ! $employeeAccessService->allows($user)) {
            $this->failAuthentication();
        }

        $guard = Auth::guard('web');
        $provider = $guard->getProvider();
        $credentials = ['password' => (string) $this->input('password')];

        if (! $provider->validateCredentials($user, $credentials)) {
            $this->failAuthentication();
        }

        $provider->rehashPasswordIfRequired($user, $credentials);
        $guard->login($user, $this->boolean('remember'));
        RateLimiter::clear($this->throttleKey());
    }

    /**
     * @throws ValidationException
     */
    public function ensureIsNotRateLimited(): void
    {
        if (! RateLimiter::tooManyAttempts($this->throttleKey(), 5)) {
            return;
        }

        event(new Lockout($this));

        $seconds = RateLimiter::availableIn($this->throttleKey());

        throw ValidationException::withMessages([
            'employee_number' => trans('auth.throttle', [
                'seconds' => $seconds,
                'minutes' => ceil($seconds / 60),
            ]),
        ]);
    }

    public function throttleKey(): string
    {
        return Str::transliterate(Str::lower($this->normalizedEmployeeNumber()).'|'.$this->ip());
    }

    private function normalizedEmployeeNumber(): string
    {
        return Str::upper(trim((string) $this->input('employee_number')));
    }

    /**
     * @throws ValidationException
     */
    private function failAuthentication(): never
    {
        RateLimiter::hit($this->throttleKey());

        throw ValidationException::withMessages([
            'employee_number' => trans('auth.failed'),
        ]);
    }
}
