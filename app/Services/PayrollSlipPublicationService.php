<?php

namespace App\Services;

use App\Enums\PayrollPaymentStatus;
use App\Enums\PayrollStatus;
use App\Models\Payroll;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class PayrollSlipPublicationService
{
    public const CHUNK_SIZE = 100;

    /**
     * @param  list<int|string>  $payrollIds
     * @return array{
     *   selected_count:int,
     *   eligible_count:int,
     *   ineligible_count:int,
     *   versions:array<int,string>,
     *   eligible_rows:list<array{payroll_id:int,employee_name:string,employee_number:string,primary_unit_name:string}>,
     *   ineligible_rows:list<array{payroll_id:int,employee_name:string,employee_number:string,primary_unit_name:string,reason:string}>
     * }
     */
    public function preview(User $actor, array $payrollIds): array
    {
        Gate::forUser($actor)->authorize('manage-payroll');

        $normalizedIds = $this->normalizedPayrollIds($payrollIds);
        $preview = [
            'selected_count' => count($normalizedIds),
            'eligible_count' => 0,
            'ineligible_count' => 0,
            'versions' => [],
            'eligible_rows' => [],
            'ineligible_rows' => [],
        ];

        foreach (array_chunk($normalizedIds, self::CHUNK_SIZE) as $chunk) {
            $payrolls = $this->payrollQuery($chunk)->get()->keyBy('id');

            foreach ($chunk as $payrollId) {
                $payroll = $payrolls->get($payrollId);

                if (! $payroll instanceof Payroll) {
                    $preview['ineligible_count']++;
                    $preview['ineligible_rows'][] = $this->row($payrollId, 'Payroll', '-', '-', 'Payroll tidak tersedia.');

                    continue;
                }

                $reason = $this->ineligibilityReason($payroll);

                if ($reason !== null) {
                    $preview['ineligible_count']++;
                    $preview['ineligible_rows'][] = $this->rowFromPayroll($payroll, $reason);

                    continue;
                }

                $preview['eligible_count']++;
                $preview['versions'][$payroll->id] = $this->confirmationVersion($payroll);
                $preview['eligible_rows'][] = [
                    'payroll_id' => (int) $payroll->id,
                    'employee_name' => (string) $payroll->employee_name,
                    'employee_number' => (string) $payroll->employee_number,
                    'primary_unit_name' => (string) $payroll->primary_unit_name,
                ];
            }
        }

        return $preview;
    }

    /**
     * @param  list<int|string>  $payrollIds
     * @param  array<int|string,mixed>  $confirmationVersions
     * @return array{
     *   selected_count:int,
     *   eligible_count:int,
     *   ineligible_count:int,
     *   published_count:int,
     *   failed_count:int,
     *   failed_rows:list<array{payroll_id:int,employee_name:string,employee_number:string,primary_unit_name:string,reason:string}>
     * }
     */
    public function publish(User $actor, array $payrollIds, array $confirmationVersions): array
    {
        Gate::forUser($actor)->authorize('manage-payroll');

        $normalizedIds = $this->normalizedPayrollIds($payrollIds);
        $this->validateConfirmationVersions($confirmationVersions);
        $normalizedVersions = collect($confirmationVersions)
            ->mapWithKeys(fn (mixed $version, int|string $payrollId): array => [(int) $payrollId => (string) $version])
            ->all();
        $result = [
            'selected_count' => count($normalizedIds),
            'eligible_count' => 0,
            'ineligible_count' => 0,
            'published_count' => 0,
            'failed_count' => 0,
            'failed_rows' => [],
        ];

        foreach (array_chunk($normalizedIds, self::CHUNK_SIZE) as $chunk) {
            $chunkResult = $this->publishChunk($actor, $chunk, $normalizedVersions);
            $result['eligible_count'] += $chunkResult['eligible_count'];
            $result['ineligible_count'] += $chunkResult['ineligible_count'];
            $result['published_count'] += $chunkResult['published_count'];
            $result['failed_count'] += $chunkResult['failed_count'];
            $result['failed_rows'] = [...$result['failed_rows'], ...$chunkResult['failed_rows']];
        }

        return $result;
    }

    /**
     * @param  list<int>  $chunk
     * @param  array<int,string>  $confirmationVersions
     * @return array{
     *   eligible_count:int,
     *   ineligible_count:int,
     *   published_count:int,
     *   failed_count:int,
     *   failed_rows:list<array{payroll_id:int,employee_name:string,employee_number:string,primary_unit_name:string,reason:string}>
     * }
     */
    private function publishChunk(User $actor, array $chunk, array $confirmationVersions): array
    {
        return DB::transaction(function () use ($actor, $chunk, $confirmationVersions): array {
            $result = [
                'eligible_count' => 0,
                'ineligible_count' => 0,
                'published_count' => 0,
                'failed_count' => 0,
                'failed_rows' => [],
            ];
            $payrolls = $this->payrollQuery($chunk)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');
            $eligibleIds = [];

            foreach ($chunk as $payrollId) {
                $payroll = $payrolls->get($payrollId);

                if (! $payroll instanceof Payroll) {
                    $this->addFailure($result, $this->row($payrollId, 'Payroll', '-', '-', 'Payroll tidak tersedia.'));

                    continue;
                }

                $reason = $this->ineligibilityReason($payroll);
                $expectedVersion = $confirmationVersions[$payroll->id] ?? null;
                $actualVersion = $this->confirmationVersion($payroll);

                if ($reason === null && (! is_string($expectedVersion) || ! hash_equals($actualVersion, $expectedVersion))) {
                    $reason = 'Data payroll berubah setelah konfirmasi. Periksa kembali sebelum menerbitkan slip.';
                }

                if ($reason !== null) {
                    $this->addFailure($result, $this->rowFromPayroll($payroll, $reason));

                    continue;
                }

                $eligibleIds[] = (int) $payroll->id;
            }

            if ($eligibleIds === []) {
                return $result;
            }

            $publishedAt = now();
            $updated = Payroll::query()
                ->whereIn('id', $eligibleIds)
                ->where('status', PayrollStatus::Final->value)
                ->whereNull('published_at')
                ->whereNull('published_by')
                ->update([
                    'published_at' => $publishedAt,
                    'published_by' => $actor->id,
                    'updated_at' => $publishedAt,
                ]);

            if ($updated !== count($eligibleIds)) {
                throw new RuntimeException('Jumlah payroll yang diterbitkan tidak sesuai dengan hasil validasi.');
            }

            $result['eligible_count'] = $updated;
            $result['published_count'] = $updated;

            return $result;
        }, attempts: 3);
    }

    /** @param array{eligible_count:int,ineligible_count:int,published_count:int,failed_count:int,failed_rows:list<array{payroll_id:int,employee_name:string,employee_number:string,primary_unit_name:string,reason:string}>} $result */
    private function addFailure(array &$result, array $row): void
    {
        $result['ineligible_count']++;
        $result['failed_count']++;
        $result['failed_rows'][] = $row;
    }

    private function ineligibilityReason(Payroll $payroll): ?string
    {
        if ($payroll->published_at !== null) {
            return 'Slip gaji sudah diterbitkan.';
        }

        if ($payroll->published_by !== null) {
            return 'Status publikasi payroll tidak konsisten. Periksa data payroll sebelum melanjutkan.';
        }

        if ($payroll->status !== PayrollStatus::Final) {
            return 'Hanya payroll berstatus Final yang dapat diterbitkan.';
        }

        return null;
    }

    private function confirmationVersion(Payroll $payroll): string
    {
        $payload = implode('|', [
            $payroll->id,
            $payroll->employee_id,
            $payroll->period_year,
            $payroll->period_month,
            $payroll->period_start_date?->format('Y-m-d') ?? '',
            $payroll->period_end_date?->format('Y-m-d') ?? '',
            (string) $payroll->employee_number,
            (string) $payroll->employee_name,
            (string) ($payroll->position ?? ''),
            $payroll->primary_unit_id,
            (string) $payroll->primary_unit_code,
            (string) $payroll->primary_unit_name,
            $payroll->status instanceof PayrollStatus ? $payroll->status->value : (string) $payroll->status,
            $payroll->payment_status instanceof PayrollPaymentStatus ? $payroll->payment_status->value : (string) $payroll->payment_status,
            $this->money($payroll->total_earnings),
            $this->money($payroll->total_deductions),
            $this->money($payroll->net_amount),
            $payroll->finalized_at?->format('Y-m-d H:i:s.u') ?? '',
            $payroll->finalized_by === null ? '' : (string) $payroll->finalized_by,
            $payroll->paid_at?->format('Y-m-d H:i:s.u') ?? '',
            $payroll->paid_by === null ? '' : (string) $payroll->paid_by,
            $payroll->published_at?->format('Y-m-d H:i:s.u') ?? '',
            $payroll->published_by === null ? '' : (string) $payroll->published_by,
            $payroll->updated_at?->format('Y-m-d H:i:s.u') ?? '',
        ]);

        return hash_hmac('sha256', $payload, (string) config('app.key'));
    }

    /** @param list<int> $payrollIds */
    private function payrollQuery(array $payrollIds): Builder
    {
        return Payroll::query()
            ->whereIn('id', $payrollIds)
            ->select([
                'id',
                'employee_id',
                'period_year',
                'period_month',
                'period_start_date',
                'period_end_date',
                'employee_number',
                'employee_name',
                'position',
                'primary_unit_id',
                'primary_unit_code',
                'primary_unit_name',
                'status',
                'payment_status',
                'total_earnings',
                'total_deductions',
                'net_amount',
                'finalized_at',
                'finalized_by',
                'paid_at',
                'paid_by',
                'published_at',
                'published_by',
                'updated_at',
            ]);
    }

    /**
     * @param  list<int|string>  $payrollIds
     * @return list<int>
     */
    private function normalizedPayrollIds(array $payrollIds): array
    {
        $normalized = collect($payrollIds)
            ->map(function (mixed $id): int {
                if (is_int($id)) {
                    return $id;
                }

                if (is_string($id) && ctype_digit($id)) {
                    return (int) $id;
                }

                throw ValidationException::withMessages([
                    'selectedPayrolls' => 'Pilihan payroll tidak valid.',
                ]);
            });

        if ($normalized->contains(fn (int $id): bool => $id < 1)) {
            throw ValidationException::withMessages([
                'selectedPayrolls' => 'Pilihan payroll tidak valid.',
            ]);
        }

        return $normalized
            ->unique()
            ->sort()
            ->values()
            ->all();
    }

    /** @param array<int|string,mixed> $confirmationVersions */
    private function validateConfirmationVersions(array $confirmationVersions): void
    {
        foreach ($confirmationVersions as $payrollId => $version) {
            $isValidId = (is_int($payrollId) && $payrollId > 0)
                || (is_string($payrollId) && ctype_digit($payrollId) && (int) $payrollId > 0);

            if (! $isValidId || ! is_string($version) || trim($version) === '') {
                throw ValidationException::withMessages([
                    'selectedPayrolls' => 'Konfirmasi penerbitan tidak valid. Muat ulang dan coba lagi.',
                ]);
            }
        }
    }

    /** @return array{payroll_id:int,employee_name:string,employee_number:string,primary_unit_name:string,reason:string} */
    private function rowFromPayroll(Payroll $payroll, string $reason): array
    {
        return $this->row(
            (int) $payroll->id,
            (string) $payroll->employee_name,
            (string) $payroll->employee_number,
            (string) $payroll->primary_unit_name,
            $reason,
        );
    }

    /** @return array{payroll_id:int,employee_name:string,employee_number:string,primary_unit_name:string,reason:string} */
    private function row(int $payrollId, string $employeeName, string $employeeNumber, string $primaryUnitName, string $reason): array
    {
        return [
            'payroll_id' => $payrollId,
            'employee_name' => $employeeName,
            'employee_number' => $employeeNumber,
            'primary_unit_name' => $primaryUnitName,
            'reason' => $reason,
        ];
    }

    private function money(mixed $value): string
    {
        return bcadd((string) ($value ?? '0'), '0', 2);
    }
}
