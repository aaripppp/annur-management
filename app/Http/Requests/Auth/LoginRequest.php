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
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class LoginRequest extends FormRequest
{
    private ?string $rateLimitIdentity = null;

    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'email' => [
                'required',
                'string',
                'max:255',
                Rule::when(! $this->identifierIsEmail(), ['max:50']),
            ],
            'password' => ['required', 'string'],
        ];
    }

    /**
     * Attempt to authenticate the request's credentials.
     *
     * @throws ValidationException
     */
    public function authenticate(): void
    {
        $identifier = trim((string) $this->input('email'));
        $user = $this->resolveUser($identifier);

        $this->ensureIsNotRateLimited();

        if ($user === null
            || ! $user->isActive()
            || ($user->isTuUnit() && $user->school_level === null)
            || ($user->isEmployee() && ! app(EmployeeAccessService::class)->allows($user))) {
            $this->failAuthentication();
        }

        if (! Auth::attempt([
            'email' => $user->email,
            'password' => $this->input('password'),
        ], $this->boolean('remember'))) {
            $this->failAuthentication();
        }

        RateLimiter::clear($this->throttleKey());
    }

    /**
     * Ensure the login request is not rate limited.
     *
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
            'email' => trans('auth.throttle', [
                'seconds' => $seconds,
                'minutes' => ceil($seconds / 60),
            ]),
        ]);
    }

    /**
     * Get the rate limiting throttle key for the request.
     */
    public function throttleKey(): string
    {
        $identity = $this->rateLimitIdentity ?? $this->normalizedThrottleIdentity();

        return Str::transliterate(Str::lower($identity).'|'.$this->ip());
    }

    private function resolveUser(string $identifier): ?User
    {
        if (filter_var($identifier, FILTER_VALIDATE_EMAIL) !== false) {
            $user = User::query()->where('email', $identifier)->first();

            if ($user?->isEmployee()) {
                $employeeNumber = $user->employee?->employee_number;
                $this->rateLimitIdentity = $employeeNumber === null
                    ? Str::lower($identifier)
                    : $this->normalizeEmployeeNumber($employeeNumber);

                return null;
            }

            $this->rateLimitIdentity = Str::lower($identifier);

            return $user;
        }

        $employeeNumber = $this->normalizeEmployeeNumber($identifier);
        $this->rateLimitIdentity = $employeeNumber;
        $employee = Employee::query()->with('user')->where('employee_number', $employeeNumber)->first();

        if ($employee?->user === null || ! $employee->user->isEmployee()) {
            return null;
        }

        $employee->user->setRelation('employee', $employee);

        return $employee->user;
    }

    private function normalizedThrottleIdentity(): string
    {
        $identifier = trim((string) $this->input('email'));

        if (filter_var($identifier, FILTER_VALIDATE_EMAIL) === false) {
            return $this->normalizeEmployeeNumber($identifier);
        }

        $user = User::query()->where('email', $identifier)->first();

        if ($user?->isEmployee() && $user->employee !== null) {
            return $this->normalizeEmployeeNumber($user->employee->employee_number);
        }

        return Str::lower($identifier);
    }

    private function normalizeEmployeeNumber(string $employeeNumber): string
    {
        return Str::upper(trim($employeeNumber));
    }

    private function identifierIsEmail(): bool
    {
        return filter_var(trim((string) $this->input('email')), FILTER_VALIDATE_EMAIL) !== false;
    }

    /**
     * @throws ValidationException
     */
    private function failAuthentication(): never
    {
        RateLimiter::hit($this->throttleKey());

        throw ValidationException::withMessages([
            'email' => trans('auth.failed'),
        ]);
    }
}
