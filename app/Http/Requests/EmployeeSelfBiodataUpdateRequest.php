<?php

namespace App\Http\Requests;

use App\Enums\EmployeeEducationLevel;
use App\Enums\EmployeeMaritalStatus;
use App\Models\Employee;
use App\Models\User;
use App\Services\EmployeeAccessService;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class EmployeeSelfBiodataUpdateRequest extends FormRequest
{
    protected $errorBag = 'employeeBiodata';

    public function authorize(): bool
    {
        $user = $this->user();
        $employee = $user?->employee;

        return $user instanceof User
            && $employee instanceof Employee
            && app(EmployeeAccessService::class)->allows($user)
            && Gate::forUser($user)->allows('updateOwnBiodata', $employee);
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $employeeId = $this->user()?->employee?->id;

        return [
            'national_id_number' => [
                'nullable',
                'string',
                'regex:/^\d{16}$/',
                function (string $attribute, mixed $value, Closure $fail) use ($employeeId): void {
                    if (! is_string($value) || preg_match('/^\d{16}$/', $value) !== 1) {
                        return;
                    }

                    $query = Employee::query()
                        ->where('national_id_hash', Employee::nationalIdHash($value));

                    if ($employeeId !== null) {
                        $query->whereKeyNot($employeeId);
                    }

                    if ($query->exists()) {
                        $fail('NIK sudah digunakan oleh pegawai lain.');
                    }
                },
            ],
            'education_level' => ['nullable', Rule::enum(EmployeeEducationLevel::class)],
            'education_major' => ['nullable', 'string', 'max:150'],
            'marital_status' => ['nullable', Rule::enum(EmployeeMaritalStatus::class)],
            'spouse_name' => ['nullable', 'string', 'max:255'],
            'children_count' => ['nullable', 'integer', 'between:0,65535'],
            'personal_phone' => ['nullable', 'string', 'max:25'],
            'personal_email' => ['nullable', 'email:rfc', 'max:254'],
            'domicile_address' => ['nullable', 'string', 'max:2000'],
            'emergency_contact_name' => ['nullable', 'string', 'max:255'],
            'emergency_contact_relationship' => ['nullable', 'string', 'max:50'],
            'emergency_phone' => ['nullable', 'string', 'max:25'],
        ];
    }

    protected function prepareForValidation(): void
    {
        $normalized = [];

        foreach ([
            'national_id_number',
            'education_level',
            'education_major',
            'marital_status',
            'spouse_name',
            'personal_phone',
            'personal_email',
            'domicile_address',
            'emergency_contact_name',
            'emergency_contact_relationship',
            'emergency_phone',
        ] as $field) {
            $value = $this->input($field);

            if (is_string($value)) {
                $value = trim($value);
                $normalized[$field] = $value !== '' ? $value : null;
            }
        }

        if ($this->exists('children_count')) {
            $childrenCount = $this->input('children_count');
            $normalized['children_count'] = is_string($childrenCount) && trim($childrenCount) === ''
                ? null
                : $childrenCount;
        }

        $this->merge($normalized);
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'national_id_number.regex' => 'NIK harus terdiri dari tepat 16 digit.',
            'education_level.enum' => 'Pendidikan terakhir tidak valid.',
            'education_major.max' => 'Jurusan maksimal 150 karakter.',
            'marital_status.enum' => 'Status pernikahan tidak valid.',
            'spouse_name.max' => 'Nama suami/istri maksimal 255 karakter.',
            'children_count.integer' => 'Jumlah anak harus berupa bilangan bulat.',
            'children_count.between' => 'Jumlah anak harus antara 0 dan 65535.',
            'personal_phone.max' => 'Nomor HP maksimal 25 karakter.',
            'personal_email.email' => 'Format email pribadi tidak valid.',
            'personal_email.max' => 'Email pribadi maksimal 254 karakter.',
            'domicile_address.max' => 'Alamat domisili maksimal 2000 karakter.',
            'emergency_contact_name.max' => 'Nama kontak darurat maksimal 255 karakter.',
            'emergency_contact_relationship.max' => 'Hubungan kontak darurat maksimal 50 karakter.',
            'emergency_phone.max' => 'Nomor HP darurat maksimal 25 karakter.',
        ];
    }

    protected function failedValidation(Validator $validator): never
    {
        $response = redirect()
            ->route('employee.profile.edit')
            ->withErrors($validator, $this->errorBag)
            ->withInput($this->safeOldInput())
            ->with('employee_profile_sheet', 'biodata')
            ->with('employee_biodata_editing', true)
            ->with('employee_biodata_errors', $validator->errors()->toArray())
            ->with('profile_notification', [
                'type' => 'error',
                'message' => $validator->errors()->first(),
            ]);

        throw new HttpResponseException($response);
    }

    /** @return array<string, mixed> */
    public function safeOldInput(): array
    {
        return $this->only([
            'education_level',
            'education_major',
            'marital_status',
            'children_count',
            'emergency_contact_relationship',
        ]);
    }
}
