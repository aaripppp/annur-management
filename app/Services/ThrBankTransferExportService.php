<?php

namespace App\Services;

use App\Enums\PayrollPaymentStatus;
use App\Enums\PayrollStatus;
use App\Models\ThrTransaction;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class ThrBankTransferExportService
{
    private const CORRUPT_SNAPSHOT_REASON = 'Snapshot metode pembayaran/rekening tidak valid.';

    public const FILTER_UNPAID = 'unpaid';

    public const FILTER_PAID = 'paid';

    public const FILTER_ALL = 'all';

    private const CHUNK_SIZE = 500;

    public function __construct(private readonly ThrBankTransferSpreadsheet $spreadsheet) {}

    /**
     * @param  list<int>  $transactionIds
     * @return array{
     *   selected_count:int,
     *   export_count:int,
     *   ineligible_count:int,
     *   total_amount:string,
     *   unpaid_count:int,
     *   unpaid_total:string,
     *   paid_count:int,
     *   paid_total:string,
     *   includes_paid:bool,
     *   period_year:int|null,
     *   versions:array<int,string>,
     *   ineligible_reasons:list<array{reason:string,count:int}>
     * }
     */
    public function preview(User $actor, array $transactionIds, string $paymentFilter): array
    {
        Gate::forUser($actor)->authorize('manage-thr');
        $ids = $this->normalizedIds($transactionIds);
        $this->validatePaymentFilter($paymentFilter);
        $transactions = $this->transactions($ids);
        $preview = [
            'selected_count' => count($ids),
            'export_count' => 0,
            'ineligible_count' => 0,
            'total_amount' => '0.00',
            'unpaid_count' => 0,
            'unpaid_total' => '0.00',
            'paid_count' => 0,
            'paid_total' => '0.00',
            'includes_paid' => false,
            'period_year' => null,
            'versions' => [],
            'ineligible_reasons' => [],
        ];
        $reasonCounts = [];

        foreach ($ids as $id) {
            $transaction = $transactions->get($id);

            if (! $transaction instanceof ThrTransaction) {
                $this->addReason($reasonCounts, 'Transaksi THR tidak tersedia.');

                continue;
            }

            $preview['versions'][$id] = $this->versionToken($transaction);
            $reason = $this->ineligibilityReason($transaction, $paymentFilter, $preview['period_year']);

            if ($reason !== null) {
                $this->addReason($reasonCounts, $reason);

                continue;
            }

            $preview['period_year'] ??= $transaction->period_year;
            $amount = $this->money($transaction->total_amount);
            $preview['export_count']++;
            $preview['total_amount'] = bcadd($preview['total_amount'], $amount, 2);

            if ($transaction->payment_status === PayrollPaymentStatus::Paid) {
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
     * @param  list<int>  $transactionIds
     * @param  array<int,string>  $versions
     * @return array{path:string,filename:string,row_count:int,total_amount:string}
     */
    public function create(User $actor, array $transactionIds, string $paymentFilter, array $versions): array
    {
        Gate::forUser($actor)->authorize('manage-thr');
        $ids = $this->normalizedIds($transactionIds);
        $this->validatePaymentFilter($paymentFilter);
        $this->validateVersions($versions);
        $transactions = $this->transactions($ids);
        $transferRows = [];
        $cashRows = [];
        $total = '0.00';
        $unpaidCount = 0;
        $unpaidTotal = '0.00';
        $paidCount = 0;
        $paidTotal = '0.00';
        $periodYear = null;

        if ($transactions->count() !== count($ids)) {
            throw ValidationException::withMessages([
                'exportTransfer' => 'Data THR berubah setelah preview. Perbarui preview export dan coba lagi.',
            ]);
        }

        foreach ($transactions as $transaction) {
            $id = (int) $transaction->id;

            $expectedVersion = $versions[$id] ?? null;

            if (! is_string($expectedVersion) || ! hash_equals($this->versionToken($transaction), $expectedVersion)) {
                throw ValidationException::withMessages([
                    'exportTransfer' => 'Data THR berubah setelah preview. Perbarui preview export dan coba lagi.',
                ]);
            }

            $reason = $this->ineligibilityReason($transaction, $paymentFilter, $periodYear);

            if ($reason !== null) {
                continue;
            }

            $periodYear ??= $transaction->period_year;
            $amount = $this->money($transaction->total_amount);
            $isCash = $this->paymentSnapshotType($transaction) === 'cash';
            $row = [
                'employee_number' => (string) $transaction->employee_number,
                'employee_name' => (string) $transaction->employee_name,
                'primary_unit_name' => (string) $transaction->primary_unit_name,
                'bank_name' => $isCash ? 'TUNAI' : (string) $transaction->bank_name,
                'bank_account_number' => $isCash ? '' : (string) $transaction->bank_account_number,
                'bank_account_holder_name' => $isCash ? '' : (string) $transaction->bank_account_holder_name,
                'total_amount' => $amount,
                'payment_status' => $transaction->payment_status === PayrollPaymentStatus::Paid ? 'Sudah Dibayar' : 'Belum Dibayar',
            ];

            if ($isCash) {
                $cashRows[] = $row;
            } else {
                $transferRows[] = $row;
            }

            $total = bcadd($total, $amount, 2);

            if ($transaction->payment_status === PayrollPaymentStatus::Paid) {
                $paidCount++;
                $paidTotal = bcadd($paidTotal, $amount, 2);
            } else {
                $unpaidCount++;
                $unpaidTotal = bcadd($unpaidTotal, $amount, 2);
            }
        }

        $rows = array_merge($transferRows, $cashRows);

        if ($rows === [] || $periodYear === null) {
            throw ValidationException::withMessages([
                'exportTransfer' => 'Tidak ada transaksi THR eligible untuk diexport.',
            ]);
        }

        $report = [
            'period_year' => $periodYear,
            'payment_status_label' => $this->filterLabel($paymentFilter),
            'payment_filter' => $paymentFilter,
            'rows' => $rows,
            'row_count' => count($rows),
            'total_amount' => $total,
            'unpaid_count' => $unpaidCount,
            'unpaid_total' => $unpaidTotal,
            'paid_count' => $paidCount,
            'paid_total' => $paidTotal,
        ];

        return [
            'path' => $this->spreadsheet->create($report),
            'filename' => $this->filename($periodYear, $paymentFilter),
            'row_count' => count($rows),
            'total_amount' => $total,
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

    private function ineligibilityReason(ThrTransaction $transaction, string $paymentFilter, ?int $periodYear): ?string
    {
        if ($transaction->status !== PayrollStatus::Final) {
            return 'Transaksi THR masih Draft.';
        }

        if (! in_array($transaction->payment_status, [PayrollPaymentStatus::Unpaid, PayrollPaymentStatus::Paid], true)) {
            return 'Status pembayaran THR tidak valid.';
        }

        $amount = $this->money($transaction->total_amount);

        if (bccomp($amount, '0.00', 2) === 0) {
            return 'Total THR Rp 0 tidak masuk daftar transfer.';
        }

        if (bccomp($amount, '0.00', 2) === -1) {
            return 'Total THR negatif tidak dapat diexport.';
        }

        if ($transaction->finalized_at === null || $transaction->finalized_by === null) {
            return 'Snapshot finalisasi tidak lengkap.';
        }

        if ($periodYear !== null && $transaction->period_year !== $periodYear) {
            return 'Tahun THR berbeda dalam satu export.';
        }

        if ($paymentFilter === self::FILTER_UNPAID && $transaction->payment_status !== PayrollPaymentStatus::Unpaid) {
            return 'Status pembayaran tidak sesuai filter Belum Dibayar.';
        }

        if ($paymentFilter === self::FILTER_PAID && $transaction->payment_status !== PayrollPaymentStatus::Paid) {
            return 'Status pembayaran tidak sesuai filter Sudah Dibayar.';
        }

        if (! in_array($this->paymentSnapshotType($transaction), ['cash', 'transfer'], true)) {
            return self::CORRUPT_SNAPSHOT_REASON;
        }

        return null;
    }

    private function paymentSnapshotType(ThrTransaction $transaction): string
    {
        $values = [
            $transaction->bank_name,
            $transaction->bank_account_number,
            $transaction->bank_account_holder_name,
        ];

        if (collect($values)->every(fn (mixed $value): bool => $value === null) && $transaction->bank_snapshot_at === null) {
            return 'cash';
        }

        if (collect($values)->every(fn (mixed $value): bool => is_string($value) && trim($value) !== '')
            && $transaction->bank_snapshot_at !== null) {
            return 'transfer';
        }

        return 'corrupt';
    }

    /** @param list<int> $ids @return Collection<int,ThrTransaction> */
    private function transactions(array $ids): Collection
    {
        $transactions = collect();

        foreach (array_chunk($ids, self::CHUNK_SIZE) as $chunk) {
            $transactions = $transactions->merge(ThrTransaction::query()
                ->whereIn('id', $chunk)
                ->orderBy('id')
                ->get([
                    'id',
                    'period_year',
                    'employee_number',
                    'employee_name',
                    'primary_unit_name',
                    'status',
                    'payment_status',
                    'total_amount',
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

        return $transactions
            ->sort(function (ThrTransaction $left, ThrTransaction $right): int {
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

    private function versionToken(ThrTransaction $transaction): string
    {
        $payload = implode('|', [
            $transaction->id,
            $transaction->period_year,
            (string) $transaction->employee_number,
            (string) $transaction->employee_name,
            (string) $transaction->primary_unit_name,
            $transaction->status instanceof PayrollStatus ? $transaction->status->value : (string) $transaction->status,
            $transaction->payment_status instanceof PayrollPaymentStatus ? $transaction->payment_status->value : (string) $transaction->payment_status,
            $this->money($transaction->total_amount),
            (string) ($transaction->bank_name ?? ''),
            (string) ($transaction->bank_account_number ?? ''),
            (string) ($transaction->bank_account_holder_name ?? ''),
            $transaction->bank_snapshot_at?->format('Y-m-d H:i:s.u') ?? '',
            $transaction->finalized_at?->format('Y-m-d H:i:s.u') ?? '',
            $transaction->finalized_by === null ? '' : (string) $transaction->finalized_by,
            $transaction->paid_at?->format('Y-m-d H:i:s.u') ?? '',
            $transaction->paid_by === null ? '' : (string) $transaction->paid_by,
            $transaction->updated_at?->format('Y-m-d H:i:s.u') ?? '',
        ]);

        return hash_hmac('sha256', $payload, (string) config('app.key'));
    }

    /** @param array<string,int> $reasonCounts */
    private function addReason(array &$reasonCounts, string $reason): void
    {
        $reasonCounts[$reason] = ($reasonCounts[$reason] ?? 0) + 1;
    }

    /** @param list<int|string> $ids @return list<int> */
    private function normalizedIds(array $ids): array
    {
        $normalized = collect($ids)->map(function (mixed $id): int {
            if (is_int($id)) {
                return $id;
            }

            if (is_string($id) && ctype_digit($id)) {
                return (int) $id;
            }

            throw ValidationException::withMessages(['exportTransfer' => 'Pilihan transaksi THR tidak valid.']);
        })->values();

        if ($normalized->contains(fn (int $id): bool => $id < 1) || $normalized->unique()->count() !== $normalized->count()) {
            throw ValidationException::withMessages(['exportTransfer' => 'Pilihan transaksi THR tidak valid.']);
        }

        return $normalized->all();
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
        foreach ($versions as $id => $version) {
            $validId = (is_int($id) && $id > 0)
                || (is_string($id) && ctype_digit($id) && (int) $id > 0);

            if (! $validId || ! is_string($version) || $version === '') {
                throw ValidationException::withMessages(['exportTransfer' => 'Preview export tidak valid.']);
            }
        }
    }

    private function filterLabel(string $paymentFilter): string
    {
        return $this->paymentFilters()[$paymentFilter];
    }

    private function filename(int $periodYear, string $paymentFilter): string
    {
        return 'Transfer_THR_'.$periodYear.'_'.str_replace(' ', '_', $this->filterLabel($paymentFilter)).'.xlsx';
    }

    private function money(mixed $value): string
    {
        return bcadd((string) ($value ?? '0'), '0', 2);
    }
}
