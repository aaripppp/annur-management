<?php

namespace App\Services;

use App\Enums\PayrollPaymentStatus;
use App\Enums\PayrollStatus;
use App\Models\EmployeeBankAccount;
use App\Models\ThrItem;
use App\Models\ThrTransaction;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class ThrFinalizationService
{
    public const CHUNK_SIZE = 100;

    /** @var list<string> */
    private const REQUIRED_COMPONENTS = [
        'GAJI_POKOK',
        'TUNJANGAN_JABATAN',
        'TUNJANGAN_MASA_KERJA',
        'TTM',
    ];

    /**
     * @param  list<int|string>  $transactionIds
     * @return array<string,mixed>
     */
    public function preview(User $actor, array $transactionIds): array
    {
        Gate::forUser($actor)->authorize('manage-thr');

        $ids = $this->normalizedIds($transactionIds);
        $preview = $this->emptyPreview($ids);

        if ($ids === []) {
            return $preview;
        }

        $transactions = $this->transactions($ids);
        $items = $this->items($ids);
        $accounts = $this->bankAccounts($transactions->pluck('employee_id')->all());

        foreach ($ids as $id) {
            $transaction = $transactions->get($id);

            if (! $transaction instanceof ThrTransaction) {
                $preview['ineligible_count']++;
                $preview['ineligible_rows'][] = $this->row($id, 'Transaksi THR', '-', '-', 'Transaksi THR tidak tersedia.');

                continue;
            }

            $transactionItems = $items->get($id, collect());
            $reason = $this->finalizationReason($transaction, $transactionItems);

            if ($reason !== null) {
                $preview['ineligible_count']++;
                $preview['ineligible_rows'][] = $this->row(
                    $id,
                    $transaction->employee_name,
                    $transaction->employee_number,
                    $transaction->primary_unit_name,
                    $reason,
                );

                continue;
            }

            $bankAccount = $this->completeActiveAccount($accounts->get($transaction->employee_id, collect()));
            $isTransfer = $bankAccount instanceof EmployeeBankAccount;
            $preview['eligible_count']++;
            $preview['total_amount'] = bcadd($preview['total_amount'], $this->money($transaction->total_amount), 2);
            $preview['versions'][$id] = $this->confirmationVersion($transaction, $transactionItems, $accounts->get($transaction->employee_id, collect()));
            $preview[$isTransfer ? 'transfer_count' : 'cash_count']++;
            $preview['eligible_rows'][] = [
                'transaction_id' => $id,
                'employee_name' => $transaction->employee_name,
                'employee_number' => $transaction->employee_number,
                'primary_unit_name' => $transaction->primary_unit_name,
                'total_amount' => $this->money($transaction->total_amount),
                'payment_method' => $isTransfer ? 'transfer' : 'cash',
            ];
        }

        return $preview;
    }

    /**
     * @param  list<int|string>  $transactionIds
     * @param  array<int|string,string>  $confirmationVersions
     * @return array<string,mixed>
     */
    public function finalize(User $actor, array $transactionIds, array $confirmationVersions = []): array
    {
        Gate::forUser($actor)->authorize('manage-thr');

        $ids = $this->normalizedIds($transactionIds);
        $this->validateConfirmationVersions($confirmationVersions);
        $result = [
            'selected_count' => count($ids),
            'eligible_count' => 0,
            'ineligible_count' => 0,
            'finalized_count' => 0,
            'failed_count' => 0,
            'failed_rows' => [],
        ];

        foreach (array_chunk($ids, self::CHUNK_SIZE) as $chunk) {
            DB::transaction(function () use ($actor, $chunk, $confirmationVersions, &$result): void {
                $transactions = $this->transactions($chunk, true);
                $items = $this->items($chunk, true);
                $accounts = $this->bankAccounts($transactions->pluck('employee_id')->all(), true);

                foreach ($chunk as $id) {
                    $transaction = $transactions->get($id);

                    if (! $transaction instanceof ThrTransaction) {
                        $this->failed($result, $id, 'Transaksi THR', '-', '-', 'Transaksi THR tidak tersedia.');

                        continue;
                    }

                    $transactionItems = $items->get($id, collect());
                    $accountRows = $accounts->get($transaction->employee_id, collect());
                    $reason = $this->finalizationReason($transaction, $transactionItems);
                    $expectedVersion = $confirmationVersions[$id] ?? null;
                    $actualVersion = $this->confirmationVersion($transaction, $transactionItems, $accountRows);

                    if ($reason === null && (! is_string($expectedVersion) || ! hash_equals($actualVersion, $expectedVersion))) {
                        $reason = 'Data THR berubah setelah konfirmasi. Periksa kembali sebelum finalisasi.';
                    }

                    if ($reason !== null) {
                        $this->failed($result, $id, $transaction->employee_name, $transaction->employee_number, $transaction->primary_unit_name, $reason);

                        continue;
                    }

                    $account = $this->completeActiveAccount($accountRows);
                    $snapshot = $account instanceof EmployeeBankAccount
                        ? $this->bankSnapshot($account)
                        : $this->cashSnapshot();

                    $transaction->forceFill([
                        'status' => PayrollStatus::Final,
                        'finalized_at' => now(),
                        'finalized_by' => $actor->id,
                        ...$snapshot,
                    ])->save();
                    $result['eligible_count']++;
                    $result['finalized_count']++;
                }
            }, attempts: 3);
        }

        return $result;
    }

    /**
     * @param  list<int|string>  $transactionIds
     * @return array<string,mixed>
     */
    public function previewReturnToDraft(User $actor, array $transactionIds): array
    {
        Gate::forUser($actor)->authorize('manage-thr');

        $ids = $this->normalizedIds($transactionIds);
        $preview = $this->emptyPreview($ids);
        $preview['transfer_count'] = 0;
        $preview['cash_count'] = 0;
        $items = $this->items($ids);

        foreach ($this->transactions($ids) as $transaction) {
            $reason = $this->returnToDraftReason($transaction);

            if ($reason !== null) {
                $preview['ineligible_count']++;
                $preview['ineligible_rows'][] = $this->row($transaction->id, $transaction->employee_name, $transaction->employee_number, $transaction->primary_unit_name, $reason);

                continue;
            }

            $preview['eligible_count']++;
            $preview['total_amount'] = bcadd($preview['total_amount'], $this->money($transaction->total_amount), 2);
            $preview['versions'][$transaction->id] = $this->confirmationVersion($transaction, $items->get($transaction->id, collect()), collect());
            $preview['eligible_rows'][] = [
                'transaction_id' => $transaction->id,
                'employee_name' => $transaction->employee_name,
                'employee_number' => $transaction->employee_number,
                'primary_unit_name' => $transaction->primary_unit_name,
                'total_amount' => $this->money($transaction->total_amount),
            ];
        }

        return $preview;
    }

    /**
     * @param  list<int|string>  $transactionIds
     * @param  array<int|string,string>  $confirmationVersions
     * @return array<string,mixed>
     */
    public function returnToDraft(User $actor, array $transactionIds, array $confirmationVersions = []): array
    {
        Gate::forUser($actor)->authorize('manage-thr');

        $ids = $this->normalizedIds($transactionIds);
        $this->validateConfirmationVersions($confirmationVersions);
        $result = [
            'selected_count' => count($ids),
            'eligible_count' => 0,
            'ineligible_count' => 0,
            'reverted_count' => 0,
            'failed_count' => 0,
            'failed_rows' => [],
        ];

        foreach (array_chunk($ids, self::CHUNK_SIZE) as $chunk) {
            DB::transaction(function () use ($chunk, $confirmationVersions, &$result): void {
                $transactions = $this->transactions($chunk, true);
                $items = $this->items($chunk, true);

                foreach ($chunk as $id) {
                    $transaction = $transactions->get($id);

                    if (! $transaction instanceof ThrTransaction) {
                        $this->failed($result, $id, 'Transaksi THR', '-', '-', 'Transaksi THR tidak tersedia.');

                        continue;
                    }

                    $reason = $this->returnToDraftReason($transaction);
                    $expectedVersion = $confirmationVersions[$id] ?? null;

                    if ($reason === null && (! is_string($expectedVersion) || ! hash_equals($this->confirmationVersion($transaction, $items->get($id, collect()), collect()), $expectedVersion))) {
                        $reason = 'Data THR berubah setelah konfirmasi. Periksa kembali sebelum membuka kembali.';
                    }

                    if ($reason !== null) {
                        $this->failed($result, $id, $transaction->employee_name, $transaction->employee_number, $transaction->primary_unit_name, $reason);

                        continue;
                    }

                    $transaction->forceFill([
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
                    $result['eligible_count']++;
                    $result['reverted_count']++;
                }
            }, attempts: 3);
        }

        return $result;
    }

    /**
     * @param  list<int|string>  $transactionIds
     * @return array<string,mixed>
     */
    public function previewMarkAsPaid(User $actor, array $transactionIds): array
    {
        Gate::forUser($actor)->authorize('manage-thr');

        $ids = $this->normalizedIds($transactionIds);
        $preview = $this->emptyPreview($ids);
        $transactions = $this->transactions($ids);
        $items = $this->items($ids);

        foreach ($ids as $id) {
            $transaction = $transactions->get($id);

            if (! $transaction instanceof ThrTransaction) {
                $preview['ineligible_count']++;
                $preview['ineligible_rows'][] = $this->row($id, 'Transaksi THR', '-', '-', 'Transaksi THR tidak tersedia.');

                continue;
            }

            $reason = $this->paidReason($transaction, $items->get($id, collect()));

            if ($reason !== null) {
                $preview['ineligible_count']++;
                $preview['ineligible_rows'][] = $this->row($id, $transaction->employee_name, $transaction->employee_number, $transaction->primary_unit_name, $reason);

                continue;
            }

            $preview['eligible_count']++;
            $preview['total_amount'] = bcadd($preview['total_amount'], $this->money($transaction->total_amount), 2);
            $preview['versions'][$id] = $this->confirmationVersion($transaction, $items->get($id, collect()), collect());
            $preview['eligible_rows'][] = [
                'transaction_id' => $id,
                'employee_name' => $transaction->employee_name,
                'employee_number' => $transaction->employee_number,
                'primary_unit_name' => $transaction->primary_unit_name,
                'total_amount' => $this->money($transaction->total_amount),
            ];
        }

        return $preview;
    }

    /**
     * @param  list<int|string>  $transactionIds
     * @param  array<int|string,string>  $confirmationVersions
     * @return array<string,mixed>
     */
    public function markAsPaid(User $actor, array $transactionIds, array $confirmationVersions = []): array
    {
        Gate::forUser($actor)->authorize('manage-thr');

        $ids = $this->normalizedIds($transactionIds);
        $this->validateConfirmationVersions($confirmationVersions);
        $result = [
            'selected_count' => count($ids),
            'eligible_count' => 0,
            'ineligible_count' => 0,
            'paid_count' => 0,
            'failed_count' => 0,
            'total_amount' => '0.00',
            'failed_rows' => [],
        ];

        foreach (array_chunk($ids, self::CHUNK_SIZE) as $chunk) {
            DB::transaction(function () use ($actor, $chunk, $confirmationVersions, &$result): void {
                $transactions = $this->transactions($chunk, true);
                $items = $this->items($chunk, true);

                foreach ($chunk as $id) {
                    $transaction = $transactions->get($id);

                    if (! $transaction instanceof ThrTransaction) {
                        $this->failed($result, $id, 'Transaksi THR', '-', '-', 'Transaksi THR tidak tersedia.');

                        continue;
                    }

                    $transactionItems = $items->get($id, collect());
                    $reason = $this->paidReason($transaction, $transactionItems);
                    $expectedVersion = $confirmationVersions[$id] ?? null;

                    if ($reason === null && (! is_string($expectedVersion) || ! hash_equals($this->confirmationVersion($transaction, $transactionItems, collect()), $expectedVersion))) {
                        $reason = 'Data THR berubah setelah konfirmasi. Periksa kembali sebelum menandai dibayar.';
                    }

                    if ($reason !== null) {
                        $this->failed($result, $id, $transaction->employee_name, $transaction->employee_number, $transaction->primary_unit_name, $reason);

                        continue;
                    }

                    $transaction->forceFill([
                        'payment_status' => PayrollPaymentStatus::Paid,
                        'paid_at' => now(),
                        'paid_by' => $actor->id,
                    ])->save();
                    $result['eligible_count']++;
                    $result['paid_count']++;
                    $result['total_amount'] = bcadd($result['total_amount'], $this->money($transaction->total_amount), 2);
                }
            }, attempts: 3);
        }

        return $result;
    }

    /**
     * @param  list<int|string>  $transactionIds
     * @return array<string,mixed>
     */
    public function previewCancelPayment(User $actor, array $transactionIds): array
    {
        Gate::forUser($actor)->authorize('manage-thr');

        $ids = $this->normalizedIds($transactionIds);
        $preview = $this->emptyPreview($ids);
        $transactions = $this->transactions($ids);

        foreach ($ids as $id) {
            $transaction = $transactions->get($id);

            if (! $transaction instanceof ThrTransaction) {
                $preview['ineligible_count']++;
                $preview['ineligible_rows'][] = $this->row($id, 'Transaksi THR', '-', '-', 'Transaksi THR tidak tersedia.');

                continue;
            }

            $reason = $this->cancelPaymentReason($transaction);

            if ($reason !== null) {
                $preview['ineligible_count']++;
                $preview['ineligible_rows'][] = $this->row($id, $transaction->employee_name, $transaction->employee_number, $transaction->primary_unit_name, $reason);

                continue;
            }

            $preview['eligible_count']++;
            $preview['total_amount'] = bcadd($preview['total_amount'], $this->money($transaction->total_amount), 2);
            $preview['versions'][$id] = $this->basicVersion($transaction);
            $preview['eligible_rows'][] = [
                'transaction_id' => $id,
                'employee_name' => $transaction->employee_name,
                'employee_number' => $transaction->employee_number,
                'primary_unit_name' => $transaction->primary_unit_name,
                'total_amount' => $this->money($transaction->total_amount),
            ];
        }

        return $preview;
    }

    /**
     * @param  list<int|string>  $transactionIds
     * @param  array<int|string,string>  $confirmationVersions
     * @return array<string,mixed>
     */
    public function cancelPayment(User $actor, array $transactionIds, array $confirmationVersions = []): array
    {
        Gate::forUser($actor)->authorize('manage-thr');

        $ids = $this->normalizedIds($transactionIds);
        $this->validateConfirmationVersions($confirmationVersions);
        $result = [
            'selected_count' => count($ids),
            'eligible_count' => 0,
            'ineligible_count' => 0,
            'cancelled_count' => 0,
            'failed_count' => 0,
            'total_amount' => '0.00',
            'failed_rows' => [],
        ];

        foreach (array_chunk($ids, self::CHUNK_SIZE) as $chunk) {
            DB::transaction(function () use ($chunk, $confirmationVersions, &$result): void {
                $transactions = $this->transactions($chunk, true);

                foreach ($chunk as $id) {
                    $transaction = $transactions->get($id);

                    if (! $transaction instanceof ThrTransaction) {
                        $this->failed($result, $id, 'Transaksi THR', '-', '-', 'Transaksi THR tidak tersedia.');

                        continue;
                    }

                    $reason = $this->cancelPaymentReason($transaction);
                    $expectedVersion = $confirmationVersions[$id] ?? null;

                    if ($reason === null && (! is_string($expectedVersion) || ! hash_equals($this->basicVersion($transaction), $expectedVersion))) {
                        $reason = 'Data THR berubah setelah konfirmasi. Periksa kembali sebelum membatalkan pembayaran.';
                    }

                    if ($reason !== null) {
                        $this->failed($result, $id, $transaction->employee_name, $transaction->employee_number, $transaction->primary_unit_name, $reason);

                        continue;
                    }

                    $transaction->forceFill([
                        'payment_status' => PayrollPaymentStatus::Unpaid,
                        'paid_at' => null,
                        'paid_by' => null,
                    ])->save();
                    $result['eligible_count']++;
                    $result['cancelled_count']++;
                    $result['total_amount'] = bcadd($result['total_amount'], $this->money($transaction->total_amount), 2);
                }
            }, attempts: 3);
        }

        return $result;
    }

    /**
     * @param  Collection<int,ThrItem>  $items
     */
    private function finalizationReason(ThrTransaction $transaction, Collection $items): ?string
    {
        if ($transaction->status !== PayrollStatus::Draft || $transaction->payment_status !== PayrollPaymentStatus::Unpaid) {
            return 'Hanya transaksi Draft + Belum Dibayar yang dapat difinalisasi.';
        }

        return $this->itemConsistencyReason($transaction, $items);
    }

    /**
     * @param  Collection<int,ThrItem>  $items
     */
    private function paidReason(ThrTransaction $transaction, Collection $items): ?string
    {
        if ($transaction->payment_status === PayrollPaymentStatus::Paid || $transaction->paid_at !== null || $transaction->paid_by !== null) {
            return 'Transaksi THR sudah dibayar.';
        }

        if ($transaction->status !== PayrollStatus::Final || $transaction->payment_status !== PayrollPaymentStatus::Unpaid) {
            return 'Hanya transaksi Final + Belum Dibayar yang dapat ditandai sudah dibayar.';
        }

        if ($transaction->finalized_at === null || $transaction->finalized_by === null) {
            return 'Metadata finalisasi THR tidak lengkap.';
        }

        if (! $this->hasValidPaymentSnapshot($transaction)) {
            return 'Snapshot metode pembayaran THR tidak valid.';
        }

        return $this->itemConsistencyReason($transaction, $items);
    }

    private function returnToDraftReason(ThrTransaction $transaction): ?string
    {
        if ($transaction->payment_status === PayrollPaymentStatus::Paid || $transaction->paid_at !== null || $transaction->paid_by !== null) {
            return 'Transaksi THR sudah dibayar dan tidak dapat dibuka kembali.';
        }

        if ($transaction->status !== PayrollStatus::Final || $transaction->payment_status !== PayrollPaymentStatus::Unpaid) {
            return 'Hanya transaksi Final + Belum Dibayar yang dapat dibuka kembali.';
        }

        return null;
    }

    private function cancelPaymentReason(ThrTransaction $transaction): ?string
    {
        if ($transaction->status !== PayrollStatus::Final || $transaction->payment_status !== PayrollPaymentStatus::Paid) {
            return 'Hanya transaksi Final + Sudah Dibayar yang dapat dibatalkan pembayarannya.';
        }

        return null;
    }

    /**
     * @param  Collection<int,ThrItem>  $items
     */
    private function itemConsistencyReason(ThrTransaction $transaction, Collection $items): ?string
    {
        $grouped = $items->keyBy('component_key');

        if ($grouped->count() !== count(self::REQUIRED_COMPONENTS)
            || $grouped->keys()->sort()->values()->all() !== collect(self::REQUIRED_COMPONENTS)->sort()->values()->all()) {
            return 'Empat komponen THR wajib belum lengkap.';
        }

        $total = '0.00';

        foreach (self::REQUIRED_COMPONENTS as $key) {
            $amount = $this->money($grouped->get($key)->amount ?? null);

            if (bccomp($amount, '0.00', 2) === -1) {
                return 'Nominal item THR tidak valid.';
            }

            $total = bcadd($total, $amount, 2);
        }

        if (bccomp($total, $this->money($transaction->total_amount), 2) !== 0) {
            return 'Total THR tidak konsisten dengan jumlah item.';
        }

        return null;
    }

    /** @return Collection<int,ThrTransaction> */
    private function transactions(array $ids, bool $forUpdate = false): Collection
    {
        $query = ThrTransaction::query()->whereIn('id', $ids)->orderBy('id');

        if ($forUpdate) {
            $query->lockForUpdate();
        }

        return $query->get()->keyBy('id');
    }

    /** @return Collection<int,Collection<int,ThrItem>> */
    private function items(array $ids, bool $forUpdate = false): Collection
    {
        $query = ThrItem::query()->whereIn('thr_transaction_id', $ids)->orderBy('id');

        if ($forUpdate) {
            $query->lockForUpdate();
        }

        return $query->get()->groupBy('thr_transaction_id');
    }

    /** @return Collection<int,Collection<int,EmployeeBankAccount>> */
    private function bankAccounts(array $employeeIds, bool $forUpdate = false): Collection
    {
        $employeeIds = array_values(array_unique(array_filter(array_map(fn (mixed $id): int => (int) $id, $employeeIds))));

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

        return $query->get([
            'id', 'employee_id', 'bank_name', 'account_number',
            'account_holder_name', 'is_active', 'updated_at',
        ])->groupBy('employee_id');
    }

    private function completeActiveAccount(Collection $accounts): ?EmployeeBankAccount
    {
        return $accounts->first(fn (EmployeeBankAccount $account): bool => $account->is_active
            && trim((string) $account->bank_name) !== ''
            && trim((string) $account->account_number) !== ''
            && trim((string) $account->account_holder_name) !== '');
    }

    /** @return array{bank_name:string,bank_account_number:string,bank_account_holder_name:string,bank_snapshot_at:mixed} */
    private function bankSnapshot(EmployeeBankAccount $account): array
    {
        return [
            'bank_name' => trim((string) $account->bank_name),
            'bank_account_number' => trim((string) $account->account_number),
            'bank_account_holder_name' => trim((string) $account->account_holder_name),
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

    private function hasValidPaymentSnapshot(ThrTransaction $transaction): bool
    {
        $values = [$transaction->bank_name, $transaction->bank_account_number, $transaction->bank_account_holder_name];
        $isCash = collect($values)->every(fn (mixed $value): bool => $value === null) && $transaction->bank_snapshot_at === null;
        $isTransfer = collect($values)->every(fn (mixed $value): bool => is_string($value) && trim($value) !== '') && $transaction->bank_snapshot_at !== null;

        return $isCash || $isTransfer;
    }

    private function confirmationVersion(ThrTransaction $transaction, Collection $items, Collection $accounts): string
    {
        $itemPayload = $items->sortBy('id')->map(fn (ThrItem $item): string => implode('|', [
            $item->id,
            $item->component_key,
            $this->money($item->amount),
            $item->updated_at?->format('Y-m-d H:i:s.u') ?? '',
        ]))->implode(';');
        $accountPayload = $accounts->sortBy('id')->map(fn (EmployeeBankAccount $account): string => implode('|', [
            $account->id,
            $account->is_active ? '1' : '0',
            (string) ($account->bank_name ?? ''),
            (string) ($account->account_number ?? ''),
            (string) ($account->account_holder_name ?? ''),
            $account->updated_at?->format('Y-m-d H:i:s.u') ?? '',
        ]))->implode(';');

        return hash_hmac('sha256', $this->basicVersion($transaction).'|'.$itemPayload.'|'.$accountPayload, (string) config('app.key'));
    }

    private function basicVersion(ThrTransaction $transaction): string
    {
        return hash_hmac('sha256', implode('|', [
            $transaction->id,
            $transaction->status->value,
            $transaction->payment_status->value,
            $this->money($transaction->total_amount),
            $transaction->finalized_at?->format('Y-m-d H:i:s.u') ?? '',
            $transaction->finalized_by ?? '',
            $transaction->paid_at?->format('Y-m-d H:i:s.u') ?? '',
            $transaction->paid_by ?? '',
            $transaction->bank_name ?? '',
            $transaction->bank_account_number ?? '',
            $transaction->bank_account_holder_name ?? '',
            $transaction->bank_snapshot_at?->format('Y-m-d H:i:s.u') ?? '',
            $transaction->updated_at?->format('Y-m-d H:i:s.u') ?? '',
        ]), (string) config('app.key'));
    }

    /** @return array<string,mixed> */
    private function emptyPreview(array $ids): array
    {
        return [
            'selected_count' => count($ids),
            'eligible_count' => 0,
            'ineligible_count' => 0,
            'total_amount' => '0.00',
            'transfer_count' => 0,
            'cash_count' => 0,
            'versions' => [],
            'eligible_rows' => [],
            'ineligible_rows' => [],
        ];
    }

    /** @return list<int> */
    private function normalizedIds(array $ids): array
    {
        $normalized = collect($ids)->map(function (mixed $id): int {
            if (is_int($id) || (is_string($id) && ctype_digit($id))) {
                return (int) $id;
            }

            throw ValidationException::withMessages(['selectedThrTransactions' => 'Pilihan transaksi THR tidak valid.']);
        })->values();

        if ($normalized->contains(fn (int $id): bool => $id < 1) || $normalized->unique()->count() !== $normalized->count()) {
            throw ValidationException::withMessages(['selectedThrTransactions' => 'Pilihan transaksi THR tidak valid.']);
        }

        return $normalized->all();
    }

    private function validateConfirmationVersions(array $versions): void
    {
        foreach ($versions as $id => $version) {
            if ((! is_int($id) && ! (is_string($id) && ctype_digit($id))) || ! is_string($version) || trim($version) === '') {
                throw ValidationException::withMessages(['selectedThrTransactions' => 'Konfirmasi transaksi THR tidak valid.']);
            }
        }
    }

    /** @param array<string,mixed> $result */
    private function failed(array &$result, int $id, string $name, string $number, string $unit, string $reason): void
    {
        $result['ineligible_count']++;
        $result['failed_count']++;
        $result['failed_rows'][] = $this->row($id, $name, $number, $unit, $reason);
    }

    /** @return array{transaction_id:int,employee_name:string,employee_number:string,primary_unit_name:string,reason:string} */
    private function row(int $id, string $name, string $number, string $unit, string $reason): array
    {
        return [
            'transaction_id' => $id,
            'employee_name' => $name,
            'employee_number' => $number,
            'primary_unit_name' => $unit,
            'reason' => $reason,
        ];
    }

    private function money(mixed $value): string
    {
        return bcadd((string) ($value ?? '0'), '0', 2);
    }
}
