<?php

namespace App\Services;

use App\Enums\PayrollComponentType;
use App\Enums\PayrollPaymentStatus;
use App\Enums\PayrollStatus;
use App\Models\EmployeeBankAccount;
use App\Models\Payroll;
use App\Models\PayrollItem;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class PayrollFinalizationService
{
    public function __construct(private readonly PayrollComponentOrderService $componentOrderService) {}

    public const CHUNK_SIZE = 100;

    /**
     * @param  list<int>  $payrollIds
     * @param  array<int,string>  $confirmationVersions
     * @return array{
     *   selected_count:int,
     *   eligible_count:int,
     *   ineligible_count:int,
     *   finalized_count:int,
     *   failed_count:int,
     *   zero_net_count:int,
     *   failed_rows:list<array{payroll_id:int,employee_name:string,employee_number:string,primary_unit_name:string,reason:string}>
     * }
     */
    public function finalize(User $actor, array $payrollIds, array $confirmationVersions = []): array
    {
        Gate::forUser($actor)->authorize('manage-payroll');

        $normalizedIds = $this->normalizedPayrollIds($payrollIds);
        $this->validateConfirmationVersions($confirmationVersions);

        $result = [
            'selected_count' => count($normalizedIds),
            'eligible_count' => 0,
            'ineligible_count' => 0,
            'finalized_count' => 0,
            'failed_count' => 0,
            'zero_net_count' => 0,
            'failed_rows' => [],
        ];

        if ($normalizedIds === []) {
            return $result;
        }

        foreach (array_chunk($normalizedIds, self::CHUNK_SIZE) as $chunk) {
            $this->finalizeChunk($actor, $chunk, $confirmationVersions, $result);
        }

        return $result;
    }

    /**
     * @param  list<int>  $payrollIds
     * @return array{
     *   selected_count:int,
     *   eligible_count:int,
     *   ineligible_count:int,
     *   total_net_amount:string,
     *   zero_net_count:int,
     *   transfer_count:int,
     *   cash_count:int,
     *   versions:array<int,string>,
     *   eligible_rows:list<array{payroll_id:int,employee_name:string,employee_number:string,primary_unit_name:string,net_amount:string,payment_method:string}>,
     *   cash_rows:list<array{payroll_id:int,employee_name:string,employee_number:string,primary_unit_name:string,reason:string}>,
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
            'total_net_amount' => '0.00',
            'zero_net_count' => 0,
            'transfer_count' => 0,
            'cash_count' => 0,
            'versions' => [],
            'eligible_rows' => [],
            'cash_rows' => [],
            'ineligible_rows' => [],
        ];

        if ($normalizedIds === []) {
            return $preview;
        }

        $payrolls = Payroll::query()
            ->whereIn('id', $normalizedIds)
            ->get([
                'id',
                'employee_id',
                'employee_name',
                'employee_number',
                'primary_unit_name',
                'status',
                'payment_status',
                'total_earnings',
                'total_deductions',
                'net_amount',
                'updated_at',
            ])
            ->keyBy('id');
        $totals = $this->itemSnapshots($normalizedIds);
        $bankAccounts = $this->bankAccounts($payrolls->pluck('employee_id')->filter()->map(fn (mixed $id): int => (int) $id)->all());

        foreach ($normalizedIds as $payrollId) {
            $payroll = $payrolls->get($payrollId);

            if (! $payroll instanceof Payroll) {
                $preview['ineligible_count']++;
                $preview['ineligible_rows'][] = $this->row($payrollId, 'Payroll', '-', '-', 'Payroll tidak tersedia.');

                continue;
            }

            $bankAccount = $bankAccounts->get($payroll->employee_id);
            $reason = $this->ineligibilityReason($payroll, $totals->get($payroll->id));
            $version = $this->finalizationConfirmationVersion($payroll, $totals->get($payroll->id), $bankAccount);

            if ($reason !== null) {
                $preview['ineligible_count']++;
                $preview['ineligible_rows'][] = $this->row(
                    $payroll->id,
                    $payroll->employee_name,
                    $payroll->employee_number,
                    $payroll->primary_unit_name,
                    $reason,
                );

                continue;
            }

            $preview['eligible_count']++;
            $preview['total_net_amount'] = bcadd($preview['total_net_amount'], $this->money($payroll->net_amount), 2);
            $preview['versions'][$payroll->id] = $version;
            $isTransfer = $bankAccount instanceof EmployeeBankAccount
                && $bankAccount->is_active
                && $this->hasCompleteBankSnapshot($bankAccount);
            $paymentMethod = $isTransfer ? 'transfer' : 'cash';
            $preview[$isTransfer ? 'transfer_count' : 'cash_count']++;
            $preview['eligible_rows'][] = [
                'payroll_id' => $payroll->id,
                'employee_name' => $payroll->employee_name,
                'employee_number' => $payroll->employee_number,
                'primary_unit_name' => $payroll->primary_unit_name,
                'net_amount' => $this->money($payroll->net_amount),
                'payment_method' => $paymentMethod,
            ];

            if (! $isTransfer) {
                $preview['cash_rows'][] = $this->row(
                    $payroll->id,
                    $payroll->employee_name,
                    $payroll->employee_number,
                    $payroll->primary_unit_name,
                    'Belum memiliki rekening bank aktif dan lengkap. Pembayaran dilakukan secara tunai.',
                );
            }

            if (bccomp($this->money($payroll->net_amount), '0.00', 2) === 0) {
                $preview['zero_net_count']++;
            }
        }

        return $preview;
    }

    /**
     * @param  list<int>  $payrollIds
     * @param  array<int,string>  $confirmationVersions
     * @return array{
     *   selected_count:int,
     *   eligible_count:int,
     *   ineligible_count:int,
     *   reverted_count:int,
     *   failed_count:int,
     *   failed_rows:list<array{payroll_id:int,employee_name:string,employee_number:string,primary_unit_name:string,reason:string}>
     * }
     */
    public function returnToDraft(User $actor, array $payrollIds, array $confirmationVersions = []): array
    {
        Gate::forUser($actor)->authorize('manage-payroll');

        $normalizedIds = $this->normalizedPayrollIds($payrollIds);
        $this->validateConfirmationVersions($confirmationVersions);

        $result = [
            'selected_count' => count($normalizedIds),
            'eligible_count' => 0,
            'ineligible_count' => 0,
            'reverted_count' => 0,
            'failed_count' => 0,
            'failed_rows' => [],
        ];

        if ($normalizedIds === []) {
            return $result;
        }

        foreach (array_chunk($normalizedIds, self::CHUNK_SIZE) as $chunk) {
            $this->returnToDraftChunk($actor, $chunk, $confirmationVersions, $result);
        }

        return $result;
    }

    /**
     * @param  list<int>  $payrollIds
     * @return array{
     *   selected_count:int,
     *   eligible_count:int,
     *   ineligible_count:int,
     *   published_count:int,
     *   total_net_amount:string,
     *   versions:array<int,string>,
     *   eligible_rows:list<array{payroll_id:int,employee_name:string,employee_number:string,primary_unit_name:string,net_amount:string}>,
     *   ineligible_rows:list<array{payroll_id:int,employee_name:string,employee_number:string,primary_unit_name:string,reason:string}>
     * }
     */
    public function previewReturnToDraft(User $actor, array $payrollIds): array
    {
        Gate::forUser($actor)->authorize('manage-payroll');

        $normalizedIds = $this->normalizedPayrollIds($payrollIds);
        $preview = [
            'selected_count' => count($normalizedIds),
            'eligible_count' => 0,
            'ineligible_count' => 0,
            'published_count' => 0,
            'total_net_amount' => '0.00',
            'versions' => [],
            'eligible_rows' => [],
            'ineligible_rows' => [],
        ];

        if ($normalizedIds === []) {
            return $preview;
        }

        $payrolls = Payroll::query()
            ->whereIn('id', $normalizedIds)
            ->get([
                'id',
                'employee_name',
                'employee_number',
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
                'bank_name',
                'bank_account_number',
                'bank_account_holder_name',
                'bank_snapshot_at',
                'updated_at',
            ])
            ->keyBy('id');
        $totals = $this->itemSnapshots($normalizedIds);

        foreach ($normalizedIds as $payrollId) {
            $payroll = $payrolls->get($payrollId);

            if (! $payroll instanceof Payroll) {
                $preview['ineligible_count']++;
                $preview['ineligible_rows'][] = $this->row($payrollId, 'Payroll', '-', '-', 'Payroll tidak tersedia.');

                continue;
            }

            $reason = $this->draftReturnIneligibilityReason($payroll);
            $version = $this->confirmationVersion($payroll, $totals->get($payroll->id));

            if ($reason !== null) {
                $preview['ineligible_count']++;
                $preview['ineligible_rows'][] = $this->row(
                    $payroll->id,
                    $payroll->employee_name,
                    $payroll->employee_number,
                    $payroll->primary_unit_name,
                    $reason,
                );

                continue;
            }

            $preview['eligible_count']++;
            $preview['published_count'] += $payroll->published_at === null ? 0 : 1;
            $preview['total_net_amount'] = bcadd($preview['total_net_amount'], $this->money($payroll->net_amount), 2);
            $preview['versions'][$payroll->id] = $version;
            $preview['eligible_rows'][] = [
                'payroll_id' => $payroll->id,
                'employee_name' => $payroll->employee_name,
                'employee_number' => $payroll->employee_number,
                'primary_unit_name' => $payroll->primary_unit_name,
                'net_amount' => $this->money($payroll->net_amount),
            ];
        }

        return $preview;
    }

    /**
     * @param  list<int>  $payrollIds
     * @param  array<int,string>  $confirmationVersions
     * @return array{
     *   selected_count:int,
     *   eligible_count:int,
     *   ineligible_count:int,
     *   paid_count:int,
     *   failed_count:int,
     *   zero_net_count:int,
     *   total_paid_net_amount:string,
     *   failed_rows:list<array{payroll_id:int,employee_name:string,employee_number:string,primary_unit_name:string,reason:string}>
     * }
     */
    public function markAsPaid(User $actor, array $payrollIds, array $confirmationVersions = []): array
    {
        Gate::forUser($actor)->authorize('manage-payroll');

        $normalizedIds = $this->normalizedPayrollIds($payrollIds);
        $this->validateConfirmationVersions($confirmationVersions);

        $result = [
            'selected_count' => count($normalizedIds),
            'eligible_count' => 0,
            'ineligible_count' => 0,
            'paid_count' => 0,
            'failed_count' => 0,
            'zero_net_count' => 0,
            'total_paid_net_amount' => '0.00',
            'failed_rows' => [],
        ];

        if ($normalizedIds === []) {
            return $result;
        }

        foreach (array_chunk($normalizedIds, self::CHUNK_SIZE) as $chunk) {
            $this->markAsPaidChunk($actor, $chunk, $confirmationVersions, $result);
        }

        return $result;
    }

    /**
     * @param  list<int>  $payrollIds
     * @return array{
     *   selected_count:int,
     *   eligible_count:int,
     *   ineligible_count:int,
     *   total_net_amount:string,
     *   versions:array<int,string>,
     *   eligible_rows:list<array{payroll_id:int,employee_name:string,employee_number:string,primary_unit_name:string,net_amount:string}>,
     *   ineligible_rows:list<array{payroll_id:int,employee_name:string,employee_number:string,primary_unit_name:string,reason:string}>
     * }
     */
    public function previewCancelPayment(User $actor, array $payrollIds): array
    {
        Gate::forUser($actor)->authorize('manage-payroll');

        $normalizedIds = $this->normalizedPayrollIds($payrollIds);
        $preview = [
            'selected_count' => count($normalizedIds),
            'eligible_count' => 0,
            'ineligible_count' => 0,
            'total_net_amount' => '0.00',
            'versions' => [],
            'eligible_rows' => [],
            'ineligible_rows' => [],
        ];

        if ($normalizedIds === []) {
            return $preview;
        }

        $payrolls = Payroll::query()
            ->whereIn('id', $normalizedIds)
            ->get([
                'id',
                'employee_name',
                'employee_number',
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
                'bank_name',
                'bank_account_number',
                'bank_account_holder_name',
                'bank_snapshot_at',
                'updated_at',
            ])
            ->keyBy('id');
        $totals = $this->itemSnapshots($normalizedIds);

        foreach ($normalizedIds as $payrollId) {
            $payroll = $payrolls->get($payrollId);

            if (! $payroll instanceof Payroll) {
                $preview['ineligible_count']++;
                $preview['ineligible_rows'][] = $this->row($payrollId, 'Payroll', '-', '-', 'Payroll tidak tersedia.');

                continue;
            }

            $reason = $this->cancelPaymentIneligibilityReason($payroll);

            if ($reason !== null) {
                $preview['ineligible_count']++;
                $preview['ineligible_rows'][] = $this->row(
                    $payroll->id,
                    $payroll->employee_name,
                    $payroll->employee_number,
                    $payroll->primary_unit_name,
                    $reason,
                );

                continue;
            }

            $preview['eligible_count']++;
            $preview['total_net_amount'] = bcadd($preview['total_net_amount'], $this->money($payroll->net_amount), 2);
            $preview['versions'][$payroll->id] = $this->confirmationVersion($payroll, $totals->get($payroll->id));
            $preview['eligible_rows'][] = [
                'payroll_id' => $payroll->id,
                'employee_name' => $payroll->employee_name,
                'employee_number' => $payroll->employee_number,
                'primary_unit_name' => $payroll->primary_unit_name,
                'net_amount' => $this->money($payroll->net_amount),
            ];
        }

        return $preview;
    }

    /**
     * @param  list<int>  $payrollIds
     * @param  array<int,string>  $confirmationVersions
     * @return array{
     *   selected_count:int,
     *   eligible_count:int,
     *   ineligible_count:int,
     *   cancelled_count:int,
     *   failed_count:int,
     *   total_net_amount:string,
     *   failed_rows:list<array{payroll_id:int,employee_name:string,employee_number:string,primary_unit_name:string,reason:string}>
     * }
     */
    public function cancelPayment(User $actor, array $payrollIds, array $confirmationVersions = []): array
    {
        Gate::forUser($actor)->authorize('manage-payroll');

        $normalizedIds = $this->normalizedPayrollIds($payrollIds);
        $this->validateConfirmationVersions($confirmationVersions);
        $result = [
            'selected_count' => count($normalizedIds),
            'eligible_count' => 0,
            'ineligible_count' => 0,
            'cancelled_count' => 0,
            'failed_count' => 0,
            'total_net_amount' => '0.00',
            'failed_rows' => [],
        ];

        if ($normalizedIds === []) {
            return $result;
        }

        foreach (array_chunk($normalizedIds, self::CHUNK_SIZE) as $chunk) {
            $this->cancelPaymentChunk($chunk, $confirmationVersions, $result);
        }

        return $result;
    }

    /**
     * @param  list<int>  $payrollIds
     * @return array{
     *   selected_count:int,
     *   eligible_count:int,
     *   ineligible_count:int,
     *   total_net_amount:string,
     *   zero_net_count:int,
     *   versions:array<int,string>,
     *   eligible_rows:list<array{payroll_id:int,employee_name:string,employee_number:string,primary_unit_name:string,net_amount:string}>,
     *   ineligible_rows:list<array{payroll_id:int,employee_name:string,employee_number:string,primary_unit_name:string,reason:string}>
     * }
     */
    public function previewMarkAsPaid(User $actor, array $payrollIds): array
    {
        Gate::forUser($actor)->authorize('manage-payroll');

        $normalizedIds = $this->normalizedPayrollIds($payrollIds);
        $preview = [
            'selected_count' => count($normalizedIds),
            'eligible_count' => 0,
            'ineligible_count' => 0,
            'total_net_amount' => '0.00',
            'zero_net_count' => 0,
            'versions' => [],
            'eligible_rows' => [],
            'ineligible_rows' => [],
        ];

        if ($normalizedIds === []) {
            return $preview;
        }

        $payrolls = Payroll::query()
            ->whereIn('id', $normalizedIds)
            ->get([
                'id',
                'employee_name',
                'employee_number',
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
                'bank_name',
                'bank_account_number',
                'bank_account_holder_name',
                'bank_snapshot_at',
                'updated_at',
            ])
            ->keyBy('id');
        $totals = $this->itemSnapshots($normalizedIds);

        foreach ($normalizedIds as $payrollId) {
            $payroll = $payrolls->get($payrollId);

            if (! $payroll instanceof Payroll) {
                $preview['ineligible_count']++;
                $preview['ineligible_rows'][] = $this->row($payrollId, 'Payroll', '-', '-', 'Payroll tidak tersedia.');

                continue;
            }

            $reason = $this->markAsPaidIneligibilityReason($payroll, $totals->get($payroll->id));
            $version = $this->confirmationVersion($payroll, $totals->get($payroll->id));

            if ($reason !== null) {
                $preview['ineligible_count']++;
                $preview['ineligible_rows'][] = $this->row(
                    $payroll->id,
                    $payroll->employee_name,
                    $payroll->employee_number,
                    $payroll->primary_unit_name,
                    $reason,
                );

                continue;
            }

            $preview['eligible_count']++;
            $preview['total_net_amount'] = bcadd($preview['total_net_amount'], $this->money($payroll->net_amount), 2);
            $preview['versions'][$payroll->id] = $version;
            $preview['eligible_rows'][] = [
                'payroll_id' => $payroll->id,
                'employee_name' => $payroll->employee_name,
                'employee_number' => $payroll->employee_number,
                'primary_unit_name' => $payroll->primary_unit_name,
                'net_amount' => $this->money($payroll->net_amount),
            ];

            if (bccomp($this->money($payroll->net_amount), '0.00', 2) === 0) {
                $preview['zero_net_count']++;
            }
        }

        return $preview;
    }

    public function confirmationVersion(Payroll $payroll, ?object $totals): string
    {
        $payload = implode('|', [
            $payroll->id,
            $payroll->status instanceof PayrollStatus ? $payroll->status->value : (string) $payroll->status,
            $payroll->payment_status instanceof PayrollPaymentStatus ? $payroll->payment_status->value : (string) $payroll->payment_status,
            $this->money($payroll->total_earnings),
            $this->money($payroll->total_deductions),
            $this->money($payroll->net_amount),
            $this->money($totals?->earnings_total ?? '0.00'),
            $this->money($totals?->deductions_total ?? '0.00'),
            (string) ((int) ($totals?->item_count ?? 0)),
            (string) ($totals?->item_fingerprint ?? ''),
            $payroll->finalized_at?->format('Y-m-d H:i:s.u') ?? '',
            $payroll->finalized_by === null ? '' : (string) $payroll->finalized_by,
            (string) ($payroll->bank_name ?? ''),
            (string) ($payroll->bank_account_number ?? ''),
            (string) ($payroll->bank_account_holder_name ?? ''),
            $payroll->bank_snapshot_at?->format('Y-m-d H:i:s.u') ?? '',
            $payroll->paid_at?->format('Y-m-d H:i:s.u') ?? '',
            $payroll->paid_by === null ? '' : (string) $payroll->paid_by,
            $payroll->published_at?->format('Y-m-d H:i:s.u') ?? '',
            $payroll->published_by === null ? '' : (string) $payroll->published_by,
            $payroll->updated_at?->format('Y-m-d H:i:s.u') ?? '',
        ]);

        return hash_hmac('sha256', $payload, (string) config('app.key'));
    }

    /**
     * @param  list<int>  $chunk
     * @param  array<int,string>  $confirmationVersions
     * @param  array{
     *   selected_count:int,
     *   eligible_count:int,
     *   ineligible_count:int,
     *   finalized_count:int,
     *   failed_count:int,
     *   zero_net_count:int,
     *   failed_rows:list<array{payroll_id:int,employee_name:string,employee_number:string,primary_unit_name:string,reason:string}>
     * }  $result
     */
    private function finalizeChunk(User $actor, array $chunk, array $confirmationVersions, array &$result): void
    {
        DB::transaction(function () use ($actor, $chunk, $confirmationVersions, &$result): void {
            $payrolls = Payroll::query()
                ->whereIn('id', $chunk)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');
            $totals = $this->itemSnapshots($chunk);
            $employeeIds = $payrolls->pluck('employee_id')->filter()->map(fn (mixed $id): int => (int) $id)->all();
            $bankAccounts = $this->bankAccounts($employeeIds, true);

            foreach ($chunk as $payrollId) {
                $payroll = $payrolls->get($payrollId);

                if (! $payroll instanceof Payroll) {
                    $result['ineligible_count']++;
                    $result['failed_count']++;
                    $result['failed_rows'][] = $this->row($payrollId, 'Payroll', '-', '-', 'Payroll tidak tersedia.');

                    continue;
                }

                $bankAccount = $bankAccounts->get($payroll->employee_id);
                $reason = $this->ineligibilityReason($payroll, $totals->get($payroll->id));
                $expectedVersion = $confirmationVersions[$payroll->id] ?? null;
                $actualVersion = $this->finalizationConfirmationVersion($payroll, $totals->get($payroll->id), $bankAccount);

                if ($reason === null && (! is_string($expectedVersion) || ! hash_equals($actualVersion, $expectedVersion))) {
                    $reason = 'Data payroll berubah setelah konfirmasi. Periksa kembali sebelum finalisasi.';
                }

                if ($reason !== null) {
                    $result['ineligible_count']++;
                    $result['failed_count']++;
                    $result['failed_rows'][] = $this->row(
                        $payroll->id,
                        $payroll->employee_name,
                        $payroll->employee_number,
                        $payroll->primary_unit_name,
                        $reason,
                    );

                    continue;
                }

                $snapshot = $bankAccount instanceof EmployeeBankAccount
                    && $bankAccount->is_active
                    && $this->hasCompleteBankSnapshot($bankAccount)
                        ? $this->bankSnapshot($bankAccount)
                        : $this->cashSnapshot();
                $payroll->forceFill([
                    'status' => PayrollStatus::Final,
                    'finalized_at' => now(),
                    'finalized_by' => $actor->id,
                    'bank_name' => $snapshot['bank_name'],
                    'bank_account_number' => $snapshot['bank_account_number'],
                    'bank_account_holder_name' => $snapshot['bank_account_holder_name'],
                    'bank_snapshot_at' => $snapshot['bank_snapshot_at'],
                ])->save();

                $result['eligible_count']++;
                $result['finalized_count']++;

                if (bccomp($this->money($payroll->net_amount), '0.00', 2) === 0) {
                    $result['zero_net_count']++;
                }
            }
        }, attempts: 3);
    }

    /**
     * @param  list<int>  $chunk
     * @param  array<int,string>  $confirmationVersions
     * @param  array{
     *   selected_count:int,
     *   eligible_count:int,
     *   ineligible_count:int,
     *   reverted_count:int,
     *   failed_count:int,
     *   failed_rows:list<array{payroll_id:int,employee_name:string,employee_number:string,primary_unit_name:string,reason:string}>
     * }  $result
     */
    private function returnToDraftChunk(User $actor, array $chunk, array $confirmationVersions, array &$result): void
    {
        DB::transaction(function () use ($chunk, $confirmationVersions, &$result): void {
            $payrolls = Payroll::query()
                ->whereIn('id', $chunk)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');
            $totals = $this->itemSnapshots($chunk);
            $revertedPayrollIds = [];

            foreach ($chunk as $payrollId) {
                $payroll = $payrolls->get($payrollId);

                if (! $payroll instanceof Payroll) {
                    $result['ineligible_count']++;
                    $result['failed_count']++;
                    $result['failed_rows'][] = $this->row($payrollId, 'Payroll', '-', '-', 'Payroll tidak tersedia.');

                    continue;
                }

                $reason = $this->draftReturnIneligibilityReason($payroll);
                $expectedVersion = $confirmationVersions[$payroll->id] ?? null;
                $actualVersion = $this->confirmationVersion($payroll, $totals->get($payroll->id));

                if ($reason === null && (! is_string($expectedVersion) || ! hash_equals($actualVersion, $expectedVersion))) {
                    $reason = 'Data payroll berubah setelah konfirmasi. Periksa kembali sebelum mengembalikan ke Draft.';
                }

                if ($reason !== null) {
                    $result['ineligible_count']++;
                    $result['failed_count']++;
                    $result['failed_rows'][] = $this->row(
                        $payroll->id,
                        $payroll->employee_name,
                        $payroll->employee_number,
                        $payroll->primary_unit_name,
                        $reason,
                    );

                    continue;
                }

                $payroll->forceFill([
                    'status' => PayrollStatus::Draft,
                    'finalized_at' => null,
                    'finalized_by' => null,
                    'bank_name' => null,
                    'bank_account_number' => null,
                    'bank_account_holder_name' => null,
                    'bank_snapshot_at' => null,
                    'published_at' => null,
                    'published_by' => null,
                ])->save();
                $revertedPayrollIds[] = $payroll->id;

                $result['eligible_count']++;
                $result['reverted_count']++;
            }

            $this->componentOrderService->synchronizeReopenedPayrolls($revertedPayrollIds);
        }, attempts: 3);
    }

    /**
     * @param  list<int>  $chunk
     * @param  array<int,string>  $confirmationVersions
     * @param  array{
     *   selected_count:int,
     *   eligible_count:int,
     *   ineligible_count:int,
     *   paid_count:int,
     *   failed_count:int,
     *   zero_net_count:int,
     *   total_paid_net_amount:string,
     *   failed_rows:list<array{payroll_id:int,employee_name:string,employee_number:string,primary_unit_name:string,reason:string}>
     * }  $result
     */
    private function markAsPaidChunk(User $actor, array $chunk, array $confirmationVersions, array &$result): void
    {
        $chunkResult = DB::transaction(function () use ($actor, $chunk, $confirmationVersions): array {
            $committedResult = [
                'eligible_count' => 0,
                'ineligible_count' => 0,
                'paid_count' => 0,
                'failed_count' => 0,
                'zero_net_count' => 0,
                'total_paid_net_amount' => '0.00',
                'failed_rows' => [],
            ];
            $payrolls = Payroll::query()
                ->whereIn('id', $chunk)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');
            $totals = $this->itemSnapshots($chunk);

            foreach ($chunk as $payrollId) {
                $payroll = $payrolls->get($payrollId);

                if (! $payroll instanceof Payroll) {
                    $committedResult['ineligible_count']++;
                    $committedResult['failed_count']++;
                    $committedResult['failed_rows'][] = $this->row($payrollId, 'Payroll', '-', '-', 'Payroll tidak tersedia.');

                    continue;
                }

                $reason = $this->markAsPaidIneligibilityReason($payroll, $totals->get($payroll->id));
                $expectedVersion = $confirmationVersions[$payroll->id] ?? null;
                $actualVersion = $this->confirmationVersion($payroll, $totals->get($payroll->id));

                if ($reason === null && (! is_string($expectedVersion) || ! hash_equals($actualVersion, $expectedVersion))) {
                    $reason = 'Data payroll berubah setelah konfirmasi. Periksa kembali sebelum menandai dibayar.';
                }

                if ($reason !== null) {
                    $committedResult['ineligible_count']++;
                    $committedResult['failed_count']++;
                    $committedResult['failed_rows'][] = $this->row(
                        $payroll->id,
                        $payroll->employee_name,
                        $payroll->employee_number,
                        $payroll->primary_unit_name,
                        $reason,
                    );

                    continue;
                }

                $payroll->forceFill([
                    'payment_status' => PayrollPaymentStatus::Paid,
                    'paid_at' => now(),
                    'paid_by' => $actor->id,
                ])->save();

                $committedResult['eligible_count']++;
                $committedResult['paid_count']++;
                $committedResult['total_paid_net_amount'] = bcadd($committedResult['total_paid_net_amount'], $this->money($payroll->net_amount), 2);

                if (bccomp($this->money($payroll->net_amount), '0.00', 2) === 0) {
                    $committedResult['zero_net_count']++;
                }
            }

            return $committedResult;
        }, attempts: 3);

        $result['eligible_count'] += $chunkResult['eligible_count'];
        $result['ineligible_count'] += $chunkResult['ineligible_count'];
        $result['paid_count'] += $chunkResult['paid_count'];
        $result['failed_count'] += $chunkResult['failed_count'];
        $result['zero_net_count'] += $chunkResult['zero_net_count'];
        $result['total_paid_net_amount'] = bcadd($result['total_paid_net_amount'], $chunkResult['total_paid_net_amount'], 2);
        $result['failed_rows'] = [...$result['failed_rows'], ...$chunkResult['failed_rows']];
    }

    /**
     * @param  list<int>  $chunk
     * @param  array<int,string>  $confirmationVersions
     * @param  array{
     *   selected_count:int,
     *   eligible_count:int,
     *   ineligible_count:int,
     *   cancelled_count:int,
     *   failed_count:int,
     *   total_net_amount:string,
     *   failed_rows:list<array{payroll_id:int,employee_name:string,employee_number:string,primary_unit_name:string,reason:string}>
     * }  $result
     */
    private function cancelPaymentChunk(array $chunk, array $confirmationVersions, array &$result): void
    {
        $chunkResult = DB::transaction(function () use ($chunk, $confirmationVersions): array {
            $committedResult = [
                'eligible_count' => 0,
                'ineligible_count' => 0,
                'cancelled_count' => 0,
                'failed_count' => 0,
                'total_net_amount' => '0.00',
                'failed_rows' => [],
            ];
            $payrolls = Payroll::query()
                ->whereIn('id', $chunk)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');
            $totals = $this->itemSnapshots($chunk);

            foreach ($chunk as $payrollId) {
                $payroll = $payrolls->get($payrollId);

                if (! $payroll instanceof Payroll) {
                    $committedResult['ineligible_count']++;
                    $committedResult['failed_count']++;
                    $committedResult['failed_rows'][] = $this->row($payrollId, 'Payroll', '-', '-', 'Payroll tidak tersedia.');

                    continue;
                }

                $reason = $this->cancelPaymentIneligibilityReason($payroll);
                $expectedVersion = $confirmationVersions[$payroll->id] ?? null;
                $actualVersion = $this->confirmationVersion($payroll, $totals->get($payroll->id));

                if ($reason === null && (! is_string($expectedVersion) || ! hash_equals($actualVersion, $expectedVersion))) {
                    $reason = 'Data payroll berubah setelah konfirmasi. Periksa kembali sebelum membatalkan pembayaran.';
                }

                if ($reason !== null) {
                    $committedResult['ineligible_count']++;
                    $committedResult['failed_count']++;
                    $committedResult['failed_rows'][] = $this->row(
                        $payroll->id,
                        $payroll->employee_name,
                        $payroll->employee_number,
                        $payroll->primary_unit_name,
                        $reason,
                    );

                    continue;
                }

                $payroll->forceFill([
                    'payment_status' => PayrollPaymentStatus::Unpaid,
                    'paid_at' => null,
                    'paid_by' => null,
                ])->save();

                $committedResult['eligible_count']++;
                $committedResult['cancelled_count']++;
                $committedResult['total_net_amount'] = bcadd(
                    $committedResult['total_net_amount'],
                    $this->money($payroll->net_amount),
                    2,
                );
            }

            return $committedResult;
        }, attempts: 3);

        $result['eligible_count'] += $chunkResult['eligible_count'];
        $result['ineligible_count'] += $chunkResult['ineligible_count'];
        $result['cancelled_count'] += $chunkResult['cancelled_count'];
        $result['failed_count'] += $chunkResult['failed_count'];
        $result['total_net_amount'] = bcadd($result['total_net_amount'], $chunkResult['total_net_amount'], 2);
        $result['failed_rows'] = [...$result['failed_rows'], ...$chunkResult['failed_rows']];
    }

    /**
     * @param  list<int>  $payrollIds
     * @return Collection<int,object{payroll_id:int,earnings_total:string,deductions_total:string,item_count:int,item_fingerprint:string}>
     */
    private function itemSnapshots(array $payrollIds): Collection
    {
        if ($payrollIds === []) {
            return collect();
        }

        $items = PayrollItem::query()
            ->whereIn('payroll_id', $payrollIds)
            ->get([
                'id',
                'payroll_id',
                'payroll_component_id',
                'component_code',
                'component_name',
                'component_type',
                'calculation_method',
                'sort_order',
                'tu_can_input_quantity',
                'quantity',
                'rate',
                'amount',
            ]);

        return $items
            ->groupBy(fn (PayrollItem $item): int => (int) $item->payroll_id)
            ->map(function (Collection $group, int $payrollId): object {
                $earnings = '0.00';
                $deductions = '0.00';
                $fingerprintRows = [];

                foreach ($group as $item) {
                    $amount = $this->money($item->amount);
                    $type = $item->component_type instanceof PayrollComponentType ? $item->component_type->value : (string) $item->component_type;

                    if ($type === PayrollComponentType::Earning->value) {
                        $earnings = bcadd($earnings, $amount, 2);
                    } elseif ($type === PayrollComponentType::Deduction->value) {
                        $deductions = bcadd($deductions, $amount, 2);
                    }

                    $fingerprintRows[] = [
                        'id' => (int) $item->id,
                        'payroll_component_id' => $item->payroll_component_id === null ? null : (int) $item->payroll_component_id,
                        'component_code' => (string) $item->component_code,
                        'component_name' => (string) $item->component_name,
                        'component_type' => $type,
                        'calculation_method' => $item->calculation_method?->value ?? (string) $item->calculation_method,
                        'sort_order' => (int) $item->sort_order,
                        'tu_can_input_quantity' => $item->tu_can_input_quantity ? 1 : 0,
                        'quantity' => $item->quantity === null ? null : $this->money($item->quantity),
                        'rate' => $item->rate === null ? null : $this->money($item->rate),
                        'amount' => $amount,
                    ];
                }

                usort($fingerprintRows, function (array $left, array $right): int {
                    return [$left['sort_order'], $left['id']] <=> [$right['sort_order'], $right['id']];
                });

                return (object) [
                    'payroll_id' => $payrollId,
                    'earnings_total' => $earnings,
                    'deductions_total' => $deductions,
                    'item_count' => $group->count(),
                    'item_fingerprint' => hash('sha256', json_encode($fingerprintRows, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)),
                ];
            });
    }

    /**
     * @param  list<int>  $employeeIds
     * @return Collection<int,EmployeeBankAccount>
     */
    private function bankAccounts(array $employeeIds, bool $forUpdate = false): Collection
    {
        if ($employeeIds === []) {
            return collect();
        }

        $query = EmployeeBankAccount::query()
            ->whereIn('employee_id', $employeeIds)
            ->orderBy('employee_id')
            ->orderBy('id');

        if ($forUpdate) {
            $query->lockForUpdate();
        }

        return $query
            ->get(['id', 'employee_id', 'bank_name', 'account_number', 'account_holder_name', 'is_active', 'updated_at'])
            ->keyBy('employee_id');
    }

    private function ineligibilityReason(Payroll $payroll, ?object $totals): ?string
    {
        if ($payroll->status !== PayrollStatus::Draft || $payroll->payment_status !== PayrollPaymentStatus::Unpaid) {
            return 'Payroll bukan Draft/Belum Dibayar.';
        }

        $earningsTotal = $this->money($totals?->earnings_total ?? '0.00');
        $deductionsTotal = $this->money($totals?->deductions_total ?? '0.00');
        $netAmount = $this->money($payroll->net_amount);
        $expectedNet = bcsub($earningsTotal, $deductionsTotal, 2);

        if (bccomp($this->money($payroll->total_earnings), $earningsTotal, 2) !== 0
            || bccomp($this->money($payroll->total_deductions), $deductionsTotal, 2) !== 0
            || bccomp($netAmount, $expectedNet, 2) !== 0) {
            return 'Total payroll tidak konsisten. Periksa kembali data gaji.';
        }

        if (bccomp($netAmount, '0.00', 2) === -1) {
            return 'Gaji bersih bernilai negatif. Silakan koreksi gaji terlebih dahulu.';
        }

        return null;
    }

    private function draftReturnIneligibilityReason(Payroll $payroll): ?string
    {
        if ($payroll->status === PayrollStatus::Draft && $payroll->payment_status === PayrollPaymentStatus::Unpaid) {
            return 'Payroll sudah berstatus Draft.';
        }

        if ($payroll->status !== PayrollStatus::Final || $payroll->payment_status !== PayrollPaymentStatus::Unpaid) {
            if ($payroll->payment_status === PayrollPaymentStatus::Paid || $payroll->paid_at !== null || $payroll->paid_by !== null) {
                return 'Payroll sudah dibayar dan tidak dapat dikembalikan ke Draft.';
            }

            return 'Hanya payroll Final + Belum Dibayar yang dapat dikembalikan ke Draft.';
        }

        if ($payroll->paid_at !== null || $payroll->paid_by !== null) {
            return 'Status pembayaran payroll tidak konsisten. Periksa data payroll sebelum melanjutkan.';
        }

        if ($payroll->published_at === null && $payroll->published_by !== null) {
            return 'Status publikasi payroll tidak konsisten. Periksa data payroll sebelum melanjutkan.';
        }

        return null;
    }

    private function markAsPaidIneligibilityReason(Payroll $payroll, ?object $totals): ?string
    {
        if ($payroll->status === PayrollStatus::Final && $payroll->payment_status === PayrollPaymentStatus::Paid) {
            return 'Payroll sudah dibayar.';
        }

        if ($payroll->status === PayrollStatus::Draft && $payroll->payment_status === PayrollPaymentStatus::Unpaid) {
            return 'Payroll masih Draft. Finalisasi terlebih dahulu sebelum menandai dibayar.';
        }

        if ($payroll->status !== PayrollStatus::Final || $payroll->payment_status !== PayrollPaymentStatus::Unpaid) {
            if ($payroll->payment_status === PayrollPaymentStatus::Paid || $payroll->paid_at !== null || $payroll->paid_by !== null) {
                return 'Payroll sudah dibayar.';
            }

            return 'Hanya payroll Final + Belum Dibayar yang dapat ditandai sudah dibayar.';
        }

        if ($payroll->paid_at !== null || $payroll->paid_by !== null) {
            return 'Status pembayaran payroll tidak konsisten. Periksa data payroll sebelum melanjutkan.';
        }

        if ($payroll->published_at === null && $payroll->published_by !== null) {
            return 'Status publikasi payroll tidak konsisten. Periksa data payroll sebelum melanjutkan.';
        }

        if ($payroll->finalized_at === null || $payroll->finalized_by === null) {
            return 'Snapshot finalisasi tidak lengkap. Periksa data payroll sebelum menandai dibayar.';
        }

        if (! $this->hasValidFinalPaymentSnapshot($payroll)) {
            return 'Snapshot metode pembayaran tidak valid. Periksa data payroll sebelum menandai dibayar.';
        }

        $earningsTotal = $this->money($totals?->earnings_total ?? '0.00');
        $deductionsTotal = $this->money($totals?->deductions_total ?? '0.00');
        $netAmount = $this->money($payroll->net_amount);
        $expectedNet = bcsub($earningsTotal, $deductionsTotal, 2);

        if (bccomp($this->money($payroll->total_earnings), $earningsTotal, 2) !== 0
            || bccomp($this->money($payroll->total_deductions), $deductionsTotal, 2) !== 0
            || bccomp($netAmount, $expectedNet, 2) !== 0) {
            return 'Total payroll tidak konsisten. Periksa kembali data gaji.';
        }

        if (bccomp($netAmount, '0.00', 2) === -1) {
            return 'Gaji bersih bernilai negatif. Payroll tidak valid untuk dibayar.';
        }

        return null;
    }

    private function cancelPaymentIneligibilityReason(Payroll $payroll): ?string
    {
        if ($payroll->status !== PayrollStatus::Final || $payroll->payment_status !== PayrollPaymentStatus::Paid) {
            return 'Hanya payroll Final + Sudah Dibayar yang dapat dibatalkan pembayarannya.';
        }

        if ($payroll->paid_at === null || $payroll->paid_by === null) {
            return 'Metadata pembayaran payroll tidak lengkap.';
        }

        return null;
    }

    private function hasCompleteBankSnapshot(EmployeeBankAccount $bankAccount): bool
    {
        return trim((string) $bankAccount->bank_name) !== ''
            && trim((string) $bankAccount->account_number) !== ''
            && trim((string) $bankAccount->account_holder_name) !== '';
    }

    /**
     * @return array{bank_name:string,bank_account_number:string,bank_account_holder_name:string,bank_snapshot_at:mixed}
     */
    private function bankSnapshot(EmployeeBankAccount $bankAccount): array
    {
        return [
            'bank_name' => trim((string) $bankAccount->bank_name),
            'bank_account_number' => trim((string) $bankAccount->account_number),
            'bank_account_holder_name' => trim((string) $bankAccount->account_holder_name),
            'bank_snapshot_at' => now(),
        ];
    }

    /** @return array{bank_name:null,bank_account_number:null,bank_account_holder_name:null,bank_snapshot_at:null} */
    private function cashSnapshot(): array
    {
        return [
            'bank_name' => null,
            'bank_account_number' => null,
            'bank_account_holder_name' => null,
            'bank_snapshot_at' => null,
        ];
    }

    private function hasValidFinalPaymentSnapshot(Payroll $payroll): bool
    {
        $values = [
            $payroll->bank_name,
            $payroll->bank_account_number,
            $payroll->bank_account_holder_name,
        ];
        $isCash = collect($values)->every(fn (mixed $value): bool => $value === null)
            && $payroll->bank_snapshot_at === null;
        $isTransfer = collect($values)->every(fn (mixed $value): bool => is_string($value) && trim($value) !== '')
            && $payroll->bank_snapshot_at !== null;

        return $isCash || $isTransfer;
    }

    private function finalizationConfirmationVersion(Payroll $payroll, ?object $totals, ?EmployeeBankAccount $bankAccount): string
    {
        $payrollVersion = $this->confirmationVersion($payroll, $totals);
        $bankPayload = $bankAccount instanceof EmployeeBankAccount
            ? implode('|', [
                $bankAccount->id,
                $bankAccount->is_active ? '1' : '0',
                (string) ($bankAccount->bank_name ?? ''),
                (string) ($bankAccount->account_number ?? ''),
                (string) ($bankAccount->account_holder_name ?? ''),
                $bankAccount->updated_at?->format('Y-m-d H:i:s.u') ?? '',
            ])
            : 'no-bank-account';

        return hash_hmac('sha256', $payrollVersion.'|'.$bankPayload, (string) config('app.key'));
    }

    /**
     * @param  list<int>  $payrollIds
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
            })
            ->values();

        if ($normalized->contains(fn (int $id): bool => $id < 1) || $normalized->unique()->count() !== $normalized->count()) {
            throw ValidationException::withMessages([
                'selectedPayrolls' => 'Pilihan payroll tidak valid.',
            ]);
        }

        return $normalized->all();
    }

    /** @param array<int|string,mixed> $confirmationVersions */
    private function validateConfirmationVersions(array $confirmationVersions): void
    {
        foreach ($confirmationVersions as $payrollId => $version) {
            $isValidId = (is_int($payrollId) && $payrollId > 0) || (is_string($payrollId) && ctype_digit($payrollId) && (int) $payrollId > 0);

            if (! $isValidId || ! is_string($version) || trim($version) === '') {
                throw ValidationException::withMessages([
                    'selectedPayrolls' => 'Konfirmasi finalisasi tidak valid. Muat ulang dan coba lagi.',
                ]);
            }
        }
    }

    /**
     * @return array{payroll_id:int,employee_name:string,employee_number:string,primary_unit_name:string,reason:string}
     */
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
