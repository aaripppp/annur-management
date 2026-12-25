<?php

namespace App\Services;

use App\Enums\PayrollPaymentStatus;
use App\Enums\PayrollStatus;
use App\Models\ThrItem;
use App\Models\ThrTransaction;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class ThrSlipPublicationService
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
     * @return array{
     *   selected_count:int,
     *   eligible_count:int,
     *   ineligible_count:int,
     *   versions:array<int,string>,
     *   eligible_rows:list<array{transaction_id:int,employee_name:string,employee_number:string,primary_unit_name:string}>,
     *   ineligible_rows:list<array{transaction_id:int,employee_name:string,employee_number:string,primary_unit_name:string,reason:string}>
     * }
     */
    public function preview(User $actor, array $transactionIds): array
    {
        Gate::forUser($actor)->authorize('manage-thr');

        $ids = $this->normalizedIds($transactionIds);
        $preview = [
            'selected_count' => count($ids),
            'eligible_count' => 0,
            'ineligible_count' => 0,
            'versions' => [],
            'eligible_rows' => [],
            'ineligible_rows' => [],
        ];

        foreach (array_chunk($ids, self::CHUNK_SIZE) as $chunk) {
            $transactions = $this->transactions($chunk);
            $items = $this->items($chunk);

            foreach ($chunk as $id) {
                $transaction = $transactions->get($id);

                if (! $transaction instanceof ThrTransaction) {
                    $this->addIneligible($preview, $this->row($id, 'Transaksi THR', '-', '-', 'Transaksi THR tidak tersedia.'));

                    continue;
                }

                $transactionItems = $items->get($id, collect());
                $reason = $this->ineligibilityReason($transaction, $transactionItems);

                if ($reason !== null) {
                    $this->addIneligible($preview, $this->rowFromTransaction($transaction, $reason));

                    continue;
                }

                $preview['eligible_count']++;
                $preview['versions'][$id] = $this->confirmationVersion($transaction, $transactionItems);
                $preview['eligible_rows'][] = $this->rowFromTransaction($transaction);
            }
        }

        return $preview;
    }

    /**
     * @param  list<int|string>  $transactionIds
     * @param  array<int|string,mixed>  $confirmationVersions
     * @return array{
     *   selected_count:int,
     *   eligible_count:int,
     *   ineligible_count:int,
     *   published_count:int,
     *   failed_count:int,
     *   failed_rows:list<array{transaction_id:int,employee_name:string,employee_number:string,primary_unit_name:string,reason:string}>
     * }
     */
    public function publish(User $actor, array $transactionIds, array $confirmationVersions): array
    {
        Gate::forUser($actor)->authorize('manage-thr');

        $ids = $this->normalizedIds($transactionIds);
        $this->validateConfirmationVersions($confirmationVersions);
        $versions = collect($confirmationVersions)
            ->mapWithKeys(fn (mixed $version, int|string $id): array => [(int) $id => (string) $version])
            ->all();
        $result = [
            'selected_count' => count($ids),
            'eligible_count' => 0,
            'ineligible_count' => 0,
            'published_count' => 0,
            'failed_count' => 0,
            'failed_rows' => [],
        ];

        foreach (array_chunk($ids, self::CHUNK_SIZE) as $chunk) {
            $chunkResult = $this->publishChunk($actor, $chunk, $versions);
            $result['eligible_count'] += $chunkResult['eligible_count'];
            $result['ineligible_count'] += $chunkResult['ineligible_count'];
            $result['published_count'] += $chunkResult['published_count'];
            $result['failed_count'] += $chunkResult['failed_count'];
            $result['failed_rows'] = [...$result['failed_rows'], ...$chunkResult['failed_rows']];
        }

        return $result;
    }

    /**
     * @param  list<int>  $ids
     * @param  array<int,string>  $versions
     * @return array{eligible_count:int,ineligible_count:int,published_count:int,failed_count:int,failed_rows:list<array{transaction_id:int,employee_name:string,employee_number:string,primary_unit_name:string,reason:string}>}
     */
    private function publishChunk(User $actor, array $ids, array $versions): array
    {
        return DB::transaction(function () use ($actor, $ids, $versions): array {
            $result = [
                'eligible_count' => 0,
                'ineligible_count' => 0,
                'published_count' => 0,
                'failed_count' => 0,
                'failed_rows' => [],
            ];
            $transactions = $this->transactions($ids, true);
            $items = $this->items($ids, true);
            $eligibleIds = [];

            foreach ($ids as $id) {
                $transaction = $transactions->get($id);

                if (! $transaction instanceof ThrTransaction) {
                    $this->addFailure($result, $this->row($id, 'Transaksi THR', '-', '-', 'Transaksi THR tidak tersedia.'));

                    continue;
                }

                $transactionItems = $items->get($id, collect());
                $reason = $this->ineligibilityReason($transaction, $transactionItems);
                $expectedVersion = $versions[$id] ?? null;

                if ($reason === null
                    && (! is_string($expectedVersion)
                        || ! hash_equals($this->confirmationVersion($transaction, $transactionItems), $expectedVersion))) {
                    $reason = 'Data THR berubah setelah konfirmasi. Periksa kembali sebelum menerbitkan slip.';
                }

                if ($reason !== null) {
                    $this->addFailure($result, $this->rowFromTransaction($transaction, $reason));

                    continue;
                }

                $eligibleIds[] = $id;
            }

            if ($eligibleIds === []) {
                return $result;
            }

            $publishedAt = now();
            $updated = ThrTransaction::query()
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
                throw ValidationException::withMessages([
                    'selectedThrTransactions' => 'Jumlah transaksi THR yang diterbitkan tidak sesuai hasil validasi.',
                ]);
            }

            $result['eligible_count'] = $updated;
            $result['published_count'] = $updated;

            return $result;
        }, attempts: 3);
    }

    private function ineligibilityReason(ThrTransaction $transaction, Collection $items): ?string
    {
        if ($transaction->published_at !== null && $transaction->published_by !== null) {
            return 'Slip THR sudah diterbitkan.';
        }

        if ($transaction->published_at !== null || $transaction->published_by !== null) {
            return 'Status publikasi THR tidak konsisten.';
        }

        if ($transaction->status !== PayrollStatus::Final) {
            return 'Hanya transaksi THR berstatus Final yang dapat diterbitkan.';
        }

        if (! in_array($transaction->payment_status, [PayrollPaymentStatus::Unpaid, PayrollPaymentStatus::Paid], true)) {
            return 'Status pembayaran THR tidak valid.';
        }

        if ($transaction->finalized_at === null || $transaction->finalized_by === null) {
            return 'Metadata finalisasi THR tidak lengkap.';
        }

        if (! $this->hasValidPaymentSnapshot($transaction)) {
            return 'Snapshot metode pembayaran THR tidak valid.';
        }

        return $this->itemConsistencyReason($transaction, $items);
    }

    private function hasValidPaymentSnapshot(ThrTransaction $transaction): bool
    {
        $values = [
            $transaction->bank_name,
            $transaction->bank_account_number,
            $transaction->bank_account_holder_name,
        ];

        if (collect($values)->every(fn (mixed $value): bool => $value === null)) {
            return $transaction->bank_snapshot_at === null;
        }

        return collect($values)->every(fn (mixed $value): bool => is_string($value) && trim($value) !== '')
            && $transaction->bank_snapshot_at !== null;
    }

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

    private function confirmationVersion(ThrTransaction $transaction, Collection $items): string
    {
        $itemPayload = $items
            ->sortBy(fn (ThrItem $item): array => [$item->sort_order, $item->id])
            ->map(fn (ThrItem $item): string => implode(':', [
                $item->id,
                $item->component_key,
                $item->component_name,
                $item->sort_order,
                $this->money($item->amount),
                $item->updated_at?->format('Y-m-d H:i:s.u') ?? '',
            ]))
            ->implode(';');

        $payload = implode('|', [
            $transaction->id,
            $transaction->employee_id,
            $transaction->period_year,
            (string) $transaction->employee_number,
            (string) $transaction->employee_name,
            (string) ($transaction->position ?? ''),
            $transaction->primary_unit_id,
            (string) $transaction->primary_unit_code,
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
            $transaction->published_at?->format('Y-m-d H:i:s.u') ?? '',
            $transaction->published_by === null ? '' : (string) $transaction->published_by,
            $transaction->updated_at?->format('Y-m-d H:i:s.u') ?? '',
            $itemPayload,
        ]);

        return hash_hmac('sha256', $payload, (string) config('app.key'));
    }

    /** @param list<int> $ids @return Collection<int,ThrTransaction> */
    private function transactions(array $ids, bool $forUpdate = false): Collection
    {
        $query = ThrTransaction::query()
            ->whereIn('id', $ids)
            ->select([
                'id',
                'employee_id',
                'period_year',
                'employee_number',
                'employee_name',
                'position',
                'primary_unit_id',
                'primary_unit_code',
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
                'published_at',
                'published_by',
                'updated_at',
            ]);

        if ($forUpdate) {
            $query->lockForUpdate();
        }

        return $query->get()->keyBy('id');
    }

    /** @param list<int> $ids @return Collection<int,Collection<int,ThrItem>> */
    private function items(array $ids, bool $forUpdate = false): Collection
    {
        $query = ThrItem::query()
            ->whereIn('thr_transaction_id', $ids)
            ->whereIn('component_key', self::REQUIRED_COMPONENTS)
            ->select([
                'id',
                'thr_transaction_id',
                'component_key',
                'component_name',
                'sort_order',
                'amount',
                'updated_at',
            ]);

        if ($forUpdate) {
            $query->lockForUpdate();
        }

        return $query->get()->groupBy('thr_transaction_id');
    }

    /** @param array<string,mixed> $result @param array{transaction_id:int,employee_name:string,employee_number:string,primary_unit_name:string,reason:string} $row */
    private function addIneligible(array &$result, array $row): void
    {
        $result['ineligible_count']++;
        $result['ineligible_rows'][] = $row;
    }

    /** @param array<string,mixed> $result @param array{transaction_id:int,employee_name:string,employee_number:string,primary_unit_name:string,reason:string} $row */
    private function addFailure(array &$result, array $row): void
    {
        $result['ineligible_count']++;
        $result['failed_count']++;
        $result['failed_rows'][] = $row;
    }

    /** @return array{transaction_id:int,employee_name:string,employee_number:string,primary_unit_name:string,reason?:string} */
    private function rowFromTransaction(ThrTransaction $transaction, ?string $reason = null): array
    {
        $row = [
            'transaction_id' => (int) $transaction->id,
            'employee_name' => (string) $transaction->employee_name,
            'employee_number' => (string) $transaction->employee_number,
            'primary_unit_name' => (string) $transaction->primary_unit_name,
        ];

        if ($reason !== null) {
            $row['reason'] = $reason;
        }

        return $row;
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

    /** @param list<int|string> $ids @return list<int> */
    private function normalizedIds(array $ids): array
    {
        return collect($ids)
            ->map(function (mixed $id): int {
                if (is_int($id)) {
                    return $id;
                }

                if (is_string($id) && ctype_digit($id)) {
                    return (int) $id;
                }

                throw ValidationException::withMessages([
                    'selectedThrTransactions' => 'Pilihan transaksi THR tidak valid.',
                ]);
            })
            ->tap(function (Collection $normalized): void {
                if ($normalized->contains(fn (int $id): bool => $id < 1)) {
                    throw ValidationException::withMessages([
                        'selectedThrTransactions' => 'Pilihan transaksi THR tidak valid.',
                    ]);
                }
            })
            ->unique()
            ->sort()
            ->values()
            ->all();
    }

    /** @param array<int|string,mixed> $versions */
    private function validateConfirmationVersions(array $versions): void
    {
        foreach ($versions as $id => $version) {
            $validId = (is_int($id) && $id > 0)
                || (is_string($id) && ctype_digit($id) && (int) $id > 0);

            if (! $validId || ! is_string($version) || trim($version) === '') {
                throw ValidationException::withMessages([
                    'selectedThrTransactions' => 'Konfirmasi publikasi tidak valid. Muat ulang dan coba lagi.',
                ]);
            }
        }
    }

    private function money(mixed $value): string
    {
        return bcadd((string) ($value ?? '0'), '0', 2);
    }
}
