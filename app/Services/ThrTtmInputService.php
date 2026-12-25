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

class ThrTtmInputService
{
    private const MAX_MONEY = '9999999999999.99';

    /**
     * @param  list<array{transaction_id:int,component_key:string,amount:mixed,version:string}>  $changes
     * @return array{changed_count:int}
     */
    public function save(User $actor, array $changes): array
    {
        Gate::forUser($actor)->authorize('manage-thr');

        if ($changes === []) {
            return ['changed_count' => 0];
        }

        $this->validatePayload($changes);
        $transactionIds = collect($changes)->pluck('transaction_id')->map(fn (mixed $id): int => (int) $id);
        $changesByTransaction = collect($changes)->keyBy(fn (array $change): int => (int) $change['transaction_id']);

        return DB::transaction(function () use ($transactionIds, $changesByTransaction): array {
            $transactions = ThrTransaction::query()
                ->whereIn('id', $transactionIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');
            $items = ThrItem::query()
                ->whereIn('thr_transaction_id', $transactionIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->groupBy('thr_transaction_id');
            $changedCount = 0;

            if ($transactions->count() !== $transactionIds->count()) {
                throw ValidationException::withMessages([
                    'ttm' => 'Transaksi THR tidak tersedia.',
                ]);
            }

            foreach ($transactionIds as $transactionId) {
                $transaction = $transactions->get($transactionId);
                $change = $changesByTransaction->get($transactionId);
                $transactionItems = $items->get($transactionId, collect());

                if (! $transaction instanceof ThrTransaction || ! is_array($change)) {
                    throw ValidationException::withMessages([
                        'ttm' => 'Data input TTM tidak valid.',
                    ]);
                }

                $this->authorizeTransaction($transaction);

                if (! hash_equals($this->versionToken($transaction, $transactionItems), $change['version'])) {
                    throw ValidationException::withMessages([
                        'ttm' => 'Data THR telah berubah. Muat ulang halaman sebelum menyimpan kembali.',
                    ]);
                }

                $ttm = $transactionItems->firstWhere('component_key', 'TTM');

                if (! $ttm instanceof ThrItem || $ttm->payroll_component_id !== null) {
                    throw ValidationException::withMessages([
                        'ttm' => 'Komponen TTM tidak tersedia atau tidak valid.',
                    ]);
                }

                $amount = $this->validatedAmount($change['amount']);

                if (bccomp($amount, $this->normalizeStoredDecimal($ttm->amount), 2) === 0) {
                    continue;
                }

                $ttm->update(['amount' => $amount]);
                $this->recalculateTotal($transaction, $transactionItems);
                $changedCount++;
            }

            return ['changed_count' => $changedCount];
        }, attempts: 3);
    }

    /** @param  Collection<int,ThrItem>  $items */
    public function versionToken(ThrTransaction $transaction, Collection $items): string
    {
        $itemPayload = $items
            ->sortBy('component_key')
            ->map(fn (ThrItem $item): string => implode(':', [
                $item->component_key,
                $this->normalizeStoredDecimal($item->amount),
                $item->updated_at?->format('Y-m-d H:i:s.u') ?? '',
            ]))
            ->implode('|');
        $payload = implode('|', [
            $transaction->id,
            $transaction->status->value,
            $transaction->payment_status->value,
            $this->normalizeStoredDecimal($transaction->total_amount),
            $transaction->updated_at?->format('Y-m-d H:i:s.u') ?? '',
            $itemPayload,
        ]);

        return hash_hmac('sha256', $payload, (string) config('app.key'));
    }

    /**
     * @param  list<array{transaction_id:int,component_key:string,amount:mixed,version:string}>  $changes
     */
    private function validatePayload(array $changes): void
    {
        $ids = [];

        foreach ($changes as $change) {
            if (array_diff(array_keys($change), ['transaction_id', 'component_key', 'amount', 'version']) !== []
                || ! is_int($change['transaction_id'] ?? null)
                || $change['transaction_id'] < 1
                || ($change['component_key'] ?? null) !== 'TTM'
                || ! is_string($change['version'] ?? null)
                || $change['version'] === '') {
                throw ValidationException::withMessages([
                    'ttm' => 'Payload input TTM tidak valid.',
                ]);
            }

            $ids[] = $change['transaction_id'];
        }

        if (count($ids) !== count(array_unique($ids))) {
            throw ValidationException::withMessages([
                'ttm' => 'Transaksi TTM dikirim lebih dari satu kali.',
            ]);
        }
    }

    private function authorizeTransaction(ThrTransaction $transaction): void
    {
        if ($transaction->status !== PayrollStatus::Draft
            || $transaction->payment_status !== PayrollPaymentStatus::Unpaid) {
            throw ValidationException::withMessages([
                'ttm' => 'Hanya transaksi THR Draft dan Belum Dibayar yang dapat diubah.',
            ]);
        }
    }

    private function validatedAmount(mixed $value): string
    {
        $amount = is_int($value) || is_string($value) ? trim((string) $value) : '';

        if (! preg_match('/^\d+(?:\.\d{1,2})?$/', $amount)
            || bccomp($amount, self::MAX_MONEY, 2) === 1) {
            throw ValidationException::withMessages([
                'ttm' => 'Nominal TTM harus berupa angka non-negatif dengan maksimal 2 desimal.',
            ]);
        }

        return bcadd($amount, '0', 2);
    }

    /** @param  Collection<int,ThrItem>  $items */
    private function recalculateTotal(ThrTransaction $transaction, Collection $items): void
    {
        $total = '0.00';

        foreach ($items as $item) {
            $total = bcadd($total, $this->normalizeStoredDecimal($item->amount), 2);
        }

        $transaction->update(['total_amount' => $total]);
    }

    private function normalizeStoredDecimal(mixed $value): string
    {
        return bcadd((string) ($value ?? '0'), '0', 2);
    }
}
