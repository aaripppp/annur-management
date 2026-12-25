<?php

namespace App\Services;

use App\Enums\PayrollPaymentStatus;
use App\Enums\PayrollStatus;
use App\Models\Payroll;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class PayrollBankTransferExportService
{
    private const CORRUPT_SNAPSHOT_REASON = 'Snapshot metode pembayaran/rekening tidak valid.';

    public const FILTER_UNPAID = 'unpaid';

    public const FILTER_PAID = 'paid';

    public const FILTER_ALL = 'all';

    private const CHUNK_SIZE = 500;

    public function __construct(private readonly PayrollBankTransferSpreadsheet $spreadsheet) {}

    /**
     * @param  list<int>  $payrollIds
     * @return array{
     *   selected_count:int,
     *   export_count:int,
     *   ineligible_count:int,
     *   total_net_amount:string,
     *   unpaid_count:int,
     *   unpaid_total:string,
     *   paid_count:int,
     *   paid_total:string,
     *   includes_paid:bool,
     *   versions:array<int,string>,
     *   ineligible_reasons:list<array{reason:string,count:int}>
     * }
     */
    public function preview(User $actor, array $payrollIds, string $paymentFilter): array
    {
        Gate::forUser($actor)->authorize('manage-payroll');
        $ids = $this->normalizedPayrollIds($payrollIds);
        $this->validatePaymentFilter($paymentFilter);
        $payrolls = $this->payrolls($ids);
        $preview = [
            'selected_count' => count($ids),
            'export_count' => 0,
            'ineligible_count' => 0,
            'total_net_amount' => '0.00',
            'unpaid_count' => 0,
            'unpaid_total' => '0.00',
            'paid_count' => 0,
            'paid_total' => '0.00',
            'includes_paid' => false,
            'versions' => [],
            'ineligible_reasons' => [],
        ];
        $reasonCounts = [];

        foreach ($ids as $payrollId) {
            $payroll = $payrolls->get($payrollId);

            if (! $payroll instanceof Payroll) {
                $this->addReason($reasonCounts, 'Payroll tidak tersedia.');

                continue;
            }

            $preview['versions'][$payroll->id] = $this->versionToken($payroll);
            $reason = $this->ineligibilityReason($payroll, $paymentFilter);

            if ($reason !== null) {
                $this->addReason($reasonCounts, $reason);

                continue;
            }

            $amount = $this->money($payroll->net_amount);
            $preview['export_count']++;
            $preview['total_net_amount'] = bcadd($preview['total_net_amount'], $amount, 2);

            if ($payroll->payment_status === PayrollPaymentStatus::Paid) {
                $preview['paid_count']++;
                $preview['paid_total'] = bcadd($preview['paid_total'], $amount, 2);
                $preview['includes_paid'] = true;
            } else {
                $preview['unpaid_count']++;
                $preview['unpaid_total'] = bcadd($preview['unpaid_total'], $amount, 2);
            }
        }

        $preview['ineligible_count'] = array_sum($reasonCounts);
        $preview['ineligible_reasons'] = collect($reasonCounts)
            ->map(fn (int $count, string $reason): array => ['reason' => $reason, 'count' => $count])
            ->values()
            ->all();

        return $preview;
    }

    /**
     * @param  list<int>  $payrollIds
     * @param  array<int,string>  $versions
     * @return array{path:string,filename:string,row_count:int,total_net_amount:string}
     */
    public function create(User $actor, array $payrollIds, string $paymentFilter, array $versions): array
    {
        Gate::forUser($actor)->authorize('manage-payroll');
        $ids = $this->normalizedPayrollIds($payrollIds);
        $this->validatePaymentFilter($paymentFilter);
        $this->validateVersions($versions);
        $payrolls = $this->payrolls($ids);
        $transferRows = [];
        $cashRows = [];
        $total = '0.00';
        $unpaidCount = 0;
        $unpaidTotal = '0.00';
        $paidCount = 0;
        $paidTotal = '0.00';
        $periodPayroll = null;

        if ($payrolls->count() !== count($ids)) {
            throw ValidationException::withMessages([
                'exportTransfer' => 'Data payroll berubah setelah preview. Perbarui preview export dan coba lagi.',
            ]);
        }

        foreach ($payrolls as $payroll) {

            $expectedVersion = $versions[$payroll->id] ?? null;

            if (! is_string($expectedVersion) || ! hash_equals($this->versionToken($payroll), $expectedVersion)) {
                throw ValidationException::withMessages([
                    'exportTransfer' => 'Data payroll berubah setelah preview. Perbarui preview export dan coba lagi.',
                ]);
            }

            $reason = $this->ineligibilityReason($payroll, $paymentFilter);

            if ($reason !== null) {
                continue;
            }

            $periodPayroll ??= $payroll;

            if ($payroll->period_year !== $periodPayroll->period_year || $payroll->period_month !== $periodPayroll->period_month) {
                throw ValidationException::withMessages([
                    'exportTransfer' => 'Payroll yang dipilih memiliki periode berbeda.',
                ]);
            }

            $amount = $this->money($payroll->net_amount);
            $isCash = $this->paymentSnapshotType($payroll) === 'cash';
            $row = [
                'employee_number' => (string) $payroll->employee_number,
                'employee_name' => (string) $payroll->employee_name,
                'primary_unit_name' => (string) $payroll->primary_unit_name,
                'bank_name' => $isCash ? 'TUNAI' : (string) $payroll->bank_name,
                'bank_account_number' => $isCash ? '' : (string) $payroll->bank_account_number,
                'bank_account_holder_name' => $isCash ? '' : (string) $payroll->bank_account_holder_name,
                'net_amount' => $amount,
                'payment_status' => $payroll->payment_status === PayrollPaymentStatus::Paid ? 'Sudah Dibayar' : 'Belum Dibayar',
            ];

            if ($isCash) {
                $cashRows[] = $row;
            } else {
                $transferRows[] = $row;
            }

            $total = bcadd($total, $amount, 2);

            if ($payroll->payment_status === PayrollPaymentStatus::Paid) {
                $paidCount++;
                $paidTotal = bcadd($paidTotal, $amount, 2);
            } else {
                $unpaidCount++;
                $unpaidTotal = bcadd($unpaidTotal, $amount, 2);
            }
        }

        $rows = array_merge($transferRows, $cashRows);

        if ($rows === [] || ! $periodPayroll instanceof Payroll) {
            throw ValidationException::withMessages([
                'exportTransfer' => 'Tidak ada payroll eligible untuk diexport.',
            ]);
        }

        $report = [
            'period_label' => $this->periodLabel($periodPayroll),
            'period_date_label' => $this->periodDateLabel($periodPayroll),
            'payment_status_label' => $this->filterLabel($paymentFilter),
            'payment_filter' => $paymentFilter,
            'rows' => $rows,
            'row_count' => count($rows),
            'total_net_amount' => $total,
            'unpaid_count' => $unpaidCount,
            'unpaid_total' => $unpaidTotal,
            'paid_count' => $paidCount,
            'paid_total' => $paidTotal,
        ];

        return [
            'path' => $this->spreadsheet->create($report),
            'filename' => $this->filename($periodPayroll, $paymentFilter),
            'row_count' => count($rows),
            'total_net_amount' => $total,
        ];
    }

    /** @return array<string,string> */
    public function paymentFilters(): array
    {
        return [
            self::FILTER_UNPAID => 'Belum Dibayar',
            self::FILTER_PAID => 'Sudah Dibayar',
            self::FILTER_ALL => 'Semua',
        ];
    }

    private function ineligibilityReason(Payroll $payroll, string $paymentFilter): ?string
    {
        if ($payroll->status !== PayrollStatus::Final) {
            return 'Payroll masih Draft.';
        }

        if (! in_array($payroll->payment_status, [PayrollPaymentStatus::Unpaid, PayrollPaymentStatus::Paid], true)) {
            return 'Status pembayaran payroll tidak valid.';
        }

        $amount = $this->money($payroll->net_amount);

        if (bccomp($amount, '0.00', 2) === 0) {
            return 'Gaji bersih Rp 0 tidak masuk daftar transfer.';
        }

        if (bccomp($amount, '0.00', 2) === -1) {
            return 'Gaji bersih negatif tidak dapat diexport.';
        }

        if ($payroll->finalized_at === null || $payroll->finalized_by === null) {
            return 'Snapshot finalisasi tidak lengkap.';
        }

        if ($paymentFilter === self::FILTER_UNPAID && $payroll->payment_status !== PayrollPaymentStatus::Unpaid) {
            return 'Status pembayaran tidak sesuai filter Belum Dibayar.';
        }

        if ($paymentFilter === self::FILTER_PAID && $payroll->payment_status !== PayrollPaymentStatus::Paid) {
            return 'Status pembayaran tidak sesuai filter Sudah Dibayar.';
        }

        $snapshotType = $this->paymentSnapshotType($payroll);

        if ($snapshotType !== 'cash' && $snapshotType !== 'transfer') {
            return self::CORRUPT_SNAPSHOT_REASON;
        }

        return null;
    }

    private function paymentSnapshotType(Payroll $payroll): string
    {
        $values = [
            $payroll->bank_name,
            $payroll->bank_account_number,
            $payroll->bank_account_holder_name,
        ];

        if (collect($values)->every(fn (mixed $value): bool => $value === null) && $payroll->bank_snapshot_at === null) {
            return 'cash';
        }

        if (collect($values)->every(fn (mixed $value): bool => is_string($value) && trim($value) !== '')
            && $payroll->bank_snapshot_at !== null) {
            return 'transfer';
        }

        return 'corrupt';
    }

    /** @param array<string,int> $reasonCounts */
    private function addReason(array &$reasonCounts, string $reason): void
    {
        $reasonCounts[$reason] = ($reasonCounts[$reason] ?? 0) + 1;
    }

    /** @param list<int> $ids @return Collection<int,Payroll> */
    private function payrolls(array $ids): Collection
    {
        $payrolls = collect();

        foreach (array_chunk($ids, self::CHUNK_SIZE) as $chunk) {
            $payrolls = $payrolls->merge(Payroll::query()
                ->whereIn('id', $chunk)
                ->orderBy('id')
                ->get([
                    'id',
                    'period_year',
                    'period_month',
                    'period_start_date',
                    'period_end_date',
                    'employee_number',
                    'employee_name',
                    'primary_unit_name',
                    'status',
                    'payment_status',
                    'net_amount',
                    'bank_name',
                    'bank_account_number',
                    'bank_account_holder_name',
                    'bank_snapshot_at',
                    'finalized_at',
                    'finalized_by',
                    'paid_at',
                    'paid_by',
                    'updated_at',
                    'created_at',
                ]));
        }

        return $payrolls
            ->sort(function (Payroll $left, Payroll $right): int {
                return [
                    $right->created_at?->getTimestamp() ?? 0,
                    $right->id,
                ] <=> [
                    $left->created_at?->getTimestamp() ?? 0,
                    $left->id,
                ];
            })
            ->values()
            ->keyBy('id');
    }

    private function versionToken(Payroll $payroll): string
    {
        $payload = implode('|', [
            $payroll->id,
            $payroll->period_year,
            $payroll->period_month,
            $payroll->period_start_date?->format('Y-m-d') ?? '',
            $payroll->period_end_date?->format('Y-m-d') ?? '',
            (string) $payroll->employee_number,
            (string) $payroll->employee_name,
            (string) $payroll->primary_unit_name,
            $payroll->status instanceof PayrollStatus ? $payroll->status->value : (string) $payroll->status,
            $payroll->payment_status instanceof PayrollPaymentStatus ? $payroll->payment_status->value : (string) $payroll->payment_status,
            $this->money($payroll->net_amount),
            (string) ($payroll->bank_name ?? ''),
            (string) ($payroll->bank_account_number ?? ''),
            (string) ($payroll->bank_account_holder_name ?? ''),
            $payroll->bank_snapshot_at?->format('Y-m-d H:i:s.u') ?? '',
            $payroll->finalized_at?->format('Y-m-d H:i:s.u') ?? '',
            $payroll->finalized_by === null ? '' : (string) $payroll->finalized_by,
            $payroll->paid_at?->format('Y-m-d H:i:s.u') ?? '',
            $payroll->paid_by === null ? '' : (string) $payroll->paid_by,
            $payroll->updated_at?->format('Y-m-d H:i:s.u') ?? '',
        ]);

        return hash_hmac('sha256', $payload, (string) config('app.key'));
    }

    /** @param list<int> $payrollIds @return list<int> */
    private function normalizedPayrollIds(array $payrollIds): array
    {
        $ids = collect($payrollIds)->map(function (mixed $id): int {
            if (is_int($id)) {
                return $id;
            }

            if (is_string($id) && ctype_digit($id)) {
                return (int) $id;
            }

            throw ValidationException::withMessages(['exportTransfer' => 'Pilihan payroll tidak valid.']);
        })->values();

        if ($ids->contains(fn (int $id): bool => $id < 1) || $ids->unique()->count() !== $ids->count()) {
            throw ValidationException::withMessages(['exportTransfer' => 'Pilihan payroll tidak valid.']);
        }

        return $ids->all();
    }

    private function validatePaymentFilter(string $paymentFilter): void
    {
        if (! array_key_exists($paymentFilter, $this->paymentFilters())) {
            throw ValidationException::withMessages(['exportTransfer' => 'Filter status pembayaran tidak valid.']);
        }
    }

    /** @param array<int|string,mixed> $versions */
    private function validateVersions(array $versions): void
    {
        foreach ($versions as $payrollId => $version) {
            $validId = (is_int($payrollId) && $payrollId > 0)
                || (is_string($payrollId) && ctype_digit($payrollId) && (int) $payrollId > 0);

            if (! $validId || ! is_string($version) || $version === '') {
                throw ValidationException::withMessages(['exportTransfer' => 'Preview export tidak valid.']);
            }
        }
    }

    private function periodLabel(Payroll $payroll): string
    {
        return CarbonImmutable::create($payroll->period_year, $payroll->period_month, 1, timezone: 'Asia/Jakarta')
            ->locale('id')
            ->translatedFormat('F Y');
    }

    private function periodDateLabel(Payroll $payroll): string
    {
        $start = CarbonImmutable::parse($payroll->period_start_date, 'Asia/Jakarta')->locale('id');
        $end = CarbonImmutable::parse($payroll->period_end_date, 'Asia/Jakarta')->locale('id');

        return $start->year === $end->year
            ? $start->translatedFormat('d F').' - '.$end->translatedFormat('d F Y')
            : $start->translatedFormat('d F Y').' - '.$end->translatedFormat('d F Y');
    }

    private function filename(Payroll $payroll, string $paymentFilter): string
    {
        $period = str_replace(' ', '_', $this->periodLabel($payroll));
        $filter = str_replace(' ', '_', $this->filterLabel($paymentFilter));

        return 'Transfer_Gaji_'.$period.'_'.$filter.'.xlsx';
    }

    private function filterLabel(string $paymentFilter): string
    {
        return $this->paymentFilters()[$paymentFilter];
    }

    private function money(mixed $value): string
    {
        return bcadd((string) ($value ?? '0'), '0', 2);
    }
}
