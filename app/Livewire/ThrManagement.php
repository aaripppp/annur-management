<?php

namespace App\Livewire;

use App\Enums\PayrollPaymentStatus;
use App\Enums\PayrollStatus;
use App\Models\SchoolUnit;
use App\Models\ThrTransaction;
use App\Models\User;
use App\Services\ThrBankTransferExportService;
use App\Services\ThrFinalizationService;
use App\Services\ThrGenerationService;
use App\Services\ThrSlipPublicationService;
use App\Services\ThrSlipService;
use App\Services\ThrSynchronizationService;
use App\Services\ThrTtmInputService;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithPagination;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

#[Layout('layouts.app')]
class ThrManagement extends Component
{
    use WithPagination;

    public int $year;

    public string $search = '';

    public string $unitFilter = '';

    public string $statusFilter = '';

    /** @var array<int|string,string> */
    public array $ttmInputs = [];

    /** @var array<int|string,string> */
    #[Locked]
    public array $originalTtmInputs = [];

    /** @var array<int|string,string> */
    #[Locked]
    public array $ttmVersions = [];

    #[Locked]
    public bool $hasUnsavedTtmChanges = false;

    #[Locked]
    public array $filterSnapshot = [];

    #[Locked]
    public int $cleanPage = 1;

    private bool $isRestoringNavigation = false;

    public bool $isGenerateConfirmationOpen = false;

    public int $generateYear;

    public string $generateUnitId = '';

    public string $synchronizationConfirmation = '';

    public int $synchronizationYear = 0;

    public ?int $synchronizationUnitId = null;

    public string $synchronizationUnitLabel = '';

    public string $lifecycleConfirmation = '';

    /** @var list<int> */
    #[Locked]
    public array $selectedThrTransactionIds = [];

    public bool $allFilteredThrSelected = false;

    /** @var list<int> */
    #[Locked]
    public array $frozenLifecycleIds = [];

    /** @var array<int,string> */
    #[Locked]
    public array $frozenLifecycleVersions = [];

    /** @var array<string,mixed> */
    public array $lifecyclePreview = [];

    /** @var array<string,mixed> */
    #[Locked]
    public array $lifecycleResult = [];

    public bool $isThrSlipPublicationConfirmationOpen = false;

    /** @var list<int> */
    #[Locked]
    public array $frozenThrSlipPublicationIds = [];

    /** @var array<int,string> */
    #[Locked]
    public array $frozenThrSlipPublicationVersions = [];

    /** @var array<string,mixed> */
    #[Locked]
    public array $thrSlipPublicationPreview = [];

    /** @var array<string,mixed> */
    #[Locked]
    public array $thrSlipPublicationResult = [];

    public bool $isThrBankTransferExportOpen = false;

    public string $thrBankTransferPaymentFilter = ThrBankTransferExportService::FILTER_UNPAID;

    /** @var array<string,mixed> */
    #[Locked]
    public array $thrBankTransferExportPreview = [];

    /** @var list<int> */
    #[Locked]
    public array $frozenThrBankTransferExportIds = [];

    /** @var array<int,string> */
    #[Locked]
    public array $frozenThrBankTransferExportVersions = [];

    public bool $isThrSlipPreviewOpen = false;

    public ?int $thrSlipPreviewId = null;

    /** @var array<string,mixed> */
    #[Locked]
    public array $thrSlipPreview = [];

    /** @var array<string,mixed>|array{} */
    #[Locked]
    public array $generateResult = [];

    public function mount(): void
    {
        $this->authorize('manage-thr');
        $this->year = CarbonImmutable::now(config('app.timezone', 'Asia/Jakarta'))->year;
        $this->generateYear = $this->year;
        $this->filterSnapshot = $this->currentFilterSnapshot();
    }

    public function updatedSearch(): void
    {
        $this->filtersUpdated('search');
    }

    public function updatedYear(): void
    {
        $this->filtersUpdated('year');
    }

    public function updatedUnitFilter(): void
    {
        $this->filtersUpdated('unitFilter');
    }

    public function updatedStatusFilter(): void
    {
        $this->filtersUpdated('statusFilter');
    }

    public function updatedTtmInputs(): void
    {
        $this->refreshUnsavedChangesState();
    }

    public function updatedPaginators(): void
    {
        $this->authorize('manage-thr');

        if ($this->hasPendingTtmChanges()) {
            $this->isRestoringNavigation = true;

            try {
                if ($this->getPage() !== $this->cleanPage) {
                    $this->setPage($this->cleanPage);
                }
            } finally {
                $this->isRestoringNavigation = false;
            }

            $this->unsavedChangesToast();

            return;
        }

        $this->resetTtmState();
    }

    public function openGenerateConfirmation(): void
    {
        $this->authorize('manage-thr');

        if ($this->hasPendingTtmChanges()) {
            $this->unsavedChangesToast();

            return;
        }

        $this->generateYear = $this->year;
        $this->generateUnitId = $this->unitFilter;
        $this->resetValidation();
        $this->isGenerateConfirmationOpen = true;
    }

    public function closeGenerateConfirmation(): void
    {
        $this->authorize('manage-thr');
        $this->isGenerateConfirmationOpen = false;
        $this->resetValidation();
    }

    public function generateThr(ThrGenerationService $service): void
    {
        $this->authorize('manage-thr');

        if ($this->hasPendingTtmChanges()) {
            $this->unsavedChangesToast();

            return;
        }

        $unitId = $this->generateUnitId !== '' && ctype_digit($this->generateUnitId)
            ? (int) $this->generateUnitId
            : null;
        $this->generateResult = $service->generate($this->actor(), $this->generateYear, $unitId);
        $this->isGenerateConfirmationOpen = false;
        $this->year = $this->generateYear;
        $this->unitFilter = $this->generateUnitId;
        $this->filterSnapshot = $this->currentFilterSnapshot();
        $this->resetPage();
        $this->resetTtmState();
        $this->dispatch(
            'annur-toast',
            message: $this->generateResult['created_count'].' transaksi THR berhasil dibuat.',
            type: 'success',
        );
    }

    public function dismissGenerateResult(): void
    {
        $this->authorize('manage-thr');
        $this->generateResult = [];
    }

    public function openConfigurationSyncConfirmation(): void
    {
        $this->openSynchronizationConfirmation('configuration');
    }

    public function openUnitSyncConfirmation(): void
    {
        $this->openSynchronizationConfirmation('unit');
    }

    public function cancelSynchronization(): void
    {
        $this->authorize('manage-thr');
        $this->resetSynchronizationConfirmation();
        $this->resetValidation();
    }

    public function synchronizeConfiguration(ThrSynchronizationService $service): void
    {
        $this->authorize('manage-thr');
        if (! $this->ensureSynchronizationAllowed('configuration')) {
            return;
        }

        $result = $service->synchronizeConfiguration(
            $this->actor(),
            $this->synchronizationYear,
            $this->synchronizationUnitId,
        );
        $this->completeSynchronization($result, 'Konfigurasi');
    }

    public function synchronizeUnits(ThrSynchronizationService $service): void
    {
        $this->authorize('manage-thr');
        if (! $this->ensureSynchronizationAllowed('unit')) {
            return;
        }

        $result = $service->synchronizeUnits(
            $this->actor(),
            $this->synchronizationYear,
            $this->synchronizationUnitId,
        );
        $this->completeSynchronization($result, 'Unit');
    }

    public function saveTtm(ThrTtmInputService $service): void
    {
        $this->authorize('manage-thr');
        $changes = [];

        foreach ($this->ttmInputs as $transactionId => $amount) {
            $id = (int) $transactionId;

            if ($this->normalizeTtmAmount($amount) === $this->normalizeTtmAmount($this->originalTtmInputs[$transactionId] ?? '')) {
                continue;
            }

            $changes[] = [
                'transaction_id' => $id,
                'component_key' => 'TTM',
                'amount' => $amount,
                'version' => $this->ttmVersions[$transactionId] ?? '',
            ];
        }

        $result = $service->save($this->actor(), $changes);
        $this->resetTtmState();
        $this->resetValidation();
        $this->dispatch(
            'annur-toast',
            message: $result['changed_count'].' perubahan TTM berhasil disimpan.',
            type: 'success',
        );
    }

    public function toggleThrSelection(int $transactionId): void
    {
        $this->authorize('manage-thr');
        $selected = $this->allFilteredThrSelected || in_array($transactionId, $this->selectedThrTransactionIds, true);
        $this->setThrSelection($transactionId, ! $selected);
    }

    public function setThrSelection(int $transactionId, bool $selected): void
    {
        $this->authorize('manage-thr');
        $currentlySelected = $this->allFilteredThrSelected || in_array($transactionId, $this->selectedThrTransactionIds, true);

        if ($selected === $currentlySelected) {
            return;
        }

        if ($this->allFilteredThrSelected) {
            $this->selectedThrTransactionIds = $this->filteredQuery()->pluck('id')->map(fn (mixed $id): int => (int) $id)->all();
            $this->allFilteredThrSelected = false;
        }

        $ids = array_values(array_unique(array_map(fn (mixed $id): int => (int) $id, $this->selectedThrTransactionIds)));

        $this->selectedThrTransactionIds = $selected
            ? array_values(array_unique([...$ids, $transactionId]))
            : array_values(array_diff($ids, [$transactionId]));
    }

    public function toggleSelectCurrentThrPage(): void
    {
        $this->authorize('manage-thr');
        $pageIds = $this->currentPageThrIds();

        if ($pageIds === []) {
            return;
        }

        $selected = $this->allFilteredThrSelected ? $pageIds : $this->selectedThrTransactionIds;
        $this->setSelectCurrentThrPage(count(array_diff($pageIds, $selected)) !== 0);
    }

    public function setSelectCurrentThrPage(bool $selected): void
    {
        $this->authorize('manage-thr');
        $pageIds = $this->currentPageThrIds();

        if ($pageIds === []) {
            return;
        }

        if ($this->allFilteredThrSelected) {
            $this->selectedThrTransactionIds = $this->filteredQuery()->pluck('id')->map(fn (mixed $id): int => (int) $id)->all();
            $this->allFilteredThrSelected = false;
        }

        $current = array_values(array_unique(array_map(fn (mixed $id): int => (int) $id, $this->selectedThrTransactionIds)));
        $this->selectedThrTransactionIds = $selected
            ? array_values(array_unique([...$current, ...$pageIds]))
            : array_values(array_diff($current, $pageIds));
    }

    public function selectAllFilteredThrResults(): void
    {
        $this->authorize('manage-thr');
        $this->allFilteredThrSelected = true;
        $this->selectedThrTransactionIds = [];
    }

    public function clearThrSelection(): void
    {
        $this->authorize('manage-thr');
        $this->resetThrSelection();
    }

    public function openFinalizeThrConfirmation(ThrFinalizationService $service): void
    {
        $this->openLifecycleConfirmation('finalize', $service);
    }

    public function openReturnThrConfirmation(ThrFinalizationService $service): void
    {
        $this->openLifecycleConfirmation('return', $service);
    }

    public function openMarkThrPaidConfirmation(ThrFinalizationService $service): void
    {
        $this->openLifecycleConfirmation('paid', $service);
    }

    public function openCancelThrPaymentConfirmation(ThrFinalizationService $service): void
    {
        $this->openLifecycleConfirmation('cancel', $service);
    }

    public function closeLifecycleConfirmation(): void
    {
        $this->authorize('manage-thr');
        $this->resetLifecycleConfirmation();
        $this->resetValidation();
    }

    public function finalizeThr(ThrFinalizationService $service): void
    {
        $this->executeLifecycle('finalize', fn (): array => $service->finalize($this->actor(), $this->frozenLifecycleIds, $this->frozenLifecycleVersions));
    }

    public function returnThrToDraft(ThrFinalizationService $service): void
    {
        $this->executeLifecycle('return', fn (): array => $service->returnToDraft($this->actor(), $this->frozenLifecycleIds, $this->frozenLifecycleVersions));
    }

    public function markThrAsPaid(ThrFinalizationService $service): void
    {
        $this->executeLifecycle('paid', fn (): array => $service->markAsPaid($this->actor(), $this->frozenLifecycleIds, $this->frozenLifecycleVersions));
    }

    public function cancelThrPayment(ThrFinalizationService $service): void
    {
        $this->executeLifecycle('cancel', fn (): array => $service->cancelPayment($this->actor(), $this->frozenLifecycleIds, $this->frozenLifecycleVersions));
    }

    public function openThrSlipPublicationConfirmation(ThrSlipPublicationService $service): void
    {
        $this->authorize('manage-thr');

        if ($this->hasPendingTtmChanges()) {
            $this->unsavedChangesToast();

            return;
        }

        $this->closeLifecycleConfirmation();
        $this->closeThrBankTransferExport();
        $this->closeThrSlipPreview();
        $ids = $this->resolvedSelectedThrTransactionIds();

        if ($ids === []) {
            $this->addError('selectedThrTransactions', 'Pilih minimal satu transaksi THR untuk diterbitkan slipnya.');

            return;
        }

        $preview = $service->preview($this->actor(), $ids);
        $this->frozenThrSlipPublicationIds = $ids;
        $this->frozenThrSlipPublicationVersions = $preview['versions'];
        $this->thrSlipPublicationPreview = $preview;
        $this->isThrSlipPublicationConfirmationOpen = true;
        $this->resetValidation();
    }

    public function closeThrSlipPublicationConfirmation(): void
    {
        $this->authorize('manage-thr');
        $this->isThrSlipPublicationConfirmationOpen = false;
        $this->frozenThrSlipPublicationIds = [];
        $this->frozenThrSlipPublicationVersions = [];
        $this->thrSlipPublicationPreview = [];
        $this->resetValidation();
    }

    public function publishThrSlips(ThrSlipPublicationService $service): void
    {
        $this->authorize('manage-thr');

        if (! $this->isThrSlipPublicationConfirmationOpen || $this->frozenThrSlipPublicationIds === []) {
            $this->addError('selectedThrTransactions', 'Konfirmasi publikasi tidak valid. Muat ulang dan coba lagi.');

            return;
        }

        $result = $service->publish(
            $this->actor(),
            $this->frozenThrSlipPublicationIds,
            $this->frozenThrSlipPublicationVersions,
        );
        $this->thrSlipPublicationResult = $result;
        $this->closeThrSlipPublicationConfirmation();

        if ($result['failed_count'] === 0 && $result['published_count'] > 0) {
            $this->resetThrSelection();
        }

        $this->resetValidation();
        $this->dispatch(
            'annur-toast',
            message: $result['published_count'] > 0
                ? $result['published_count'].' slip THR berhasil diterbitkan.'
                : 'Tidak ada slip THR yang diterbitkan.',
            type: $result['published_count'] > 0 && $result['failed_count'] === 0 ? 'success' : 'warning',
        );
    }

    public function dismissThrSlipPublicationResult(): void
    {
        $this->authorize('manage-thr');
        $this->thrSlipPublicationResult = [];
    }

    public function dismissLifecycleResult(): void
    {
        $this->authorize('manage-thr');
        $this->lifecycleResult = [];
    }

    public function openThrBankTransferExport(ThrBankTransferExportService $service): void
    {
        $this->authorize('manage-thr');

        if ($this->hasPendingTtmChanges()) {
            $this->unsavedChangesToast();

            return;
        }

        $selectedIds = $this->resolvedSelectedThrTransactionIds();

        if ($selectedIds === []) {
            $this->addError('exportTransfer', 'Pilih minimal satu transaksi THR untuk diexport.');

            return;
        }

        $this->thrBankTransferPaymentFilter = ThrBankTransferExportService::FILTER_UNPAID;
        $this->frozenThrBankTransferExportIds = $selectedIds;
        $this->refreshThrBankTransferExportPreview($service);
        $this->isThrBankTransferExportOpen = true;
        $this->resetValidation();
    }

    public function setThrBankTransferPaymentFilter(string $paymentFilter, ThrBankTransferExportService $service): void
    {
        $this->authorize('manage-thr');

        if (! $this->isThrBankTransferExportOpen || $this->frozenThrBankTransferExportIds === []) {
            return;
        }

        $this->thrBankTransferPaymentFilter = $paymentFilter;
        $this->refreshThrBankTransferExportPreview($service);
        $this->resetValidation();
    }

    public function closeThrBankTransferExport(): void
    {
        $this->authorize('manage-thr');
        $this->isThrBankTransferExportOpen = false;
        $this->thrBankTransferExportPreview = [];
        $this->frozenThrBankTransferExportIds = [];
        $this->frozenThrBankTransferExportVersions = [];
        $this->thrBankTransferPaymentFilter = ThrBankTransferExportService::FILTER_UNPAID;
        $this->resetValidation();
    }

    public function downloadThrBankTransferExport(ThrBankTransferExportService $service): BinaryFileResponse
    {
        $this->authorize('manage-thr');

        if (! $this->isThrBankTransferExportOpen || $this->frozenThrBankTransferExportIds === []) {
            throw ValidationException::withMessages([
                'exportTransfer' => 'Preview export tidak valid. Buka kembali dialog export.',
            ]);
        }

        $scopeIds = (clone $this->filteredQuery())
            ->reorder()
            ->whereIn('id', $this->frozenThrBankTransferExportIds)
            ->pluck('id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();

        if (count($scopeIds) !== count($this->frozenThrBankTransferExportIds)) {
            throw ValidationException::withMessages([
                'exportTransfer' => 'Scope transaksi THR berubah setelah preview. Perbarui preview export.',
            ]);
        }

        $export = $service->create(
            $this->actor(),
            $this->frozenThrBankTransferExportIds,
            $this->thrBankTransferPaymentFilter,
            $this->frozenThrBankTransferExportVersions,
        );
        $this->closeThrBankTransferExport();

        return response()->download($export['path'], $export['filename'], [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Cache-Control' => 'no-store, private',
            'Pragma' => 'no-cache',
            'Expires' => '0',
        ])->deleteFileAfterSend(true);
    }

    public function openThrSlipPreview(int $transactionId, ThrSlipService $service): void
    {
        $this->authorize('manage-thr');

        if ($this->hasPendingTtmChanges()) {
            $this->unsavedChangesToast();

            return;
        }

        try {
            $this->thrSlipPreview = $service->preview($this->actor(), $transactionId);
            $this->thrSlipPreviewId = $transactionId;
            $this->isThrSlipPreviewOpen = true;
            $this->resetValidation();
        } catch (ValidationException $exception) {
            $this->dispatch(
                'annur-toast',
                message: $exception->validator->errors()->first('thrSlip') ?: 'Slip THR belum tersedia.',
                type: 'error',
            );
        }
    }

    public function closeThrSlipPreview(): void
    {
        $this->authorize('manage-thr');
        $this->isThrSlipPreviewOpen = false;
        $this->thrSlipPreviewId = null;
        $this->thrSlipPreview = [];
        $this->resetValidation();
    }

    public function render(ThrTtmInputService $ttmService): View
    {
        $this->authorize('manage-thr');
        $query = $this->filteredQuery();
        $summary = $this->summaryFor($query);
        $transactions = (clone $query)
            ->with(['items' => function (HasMany $items): void {
                $items
                    ->whereIn('component_key', [
                        'GAJI_POKOK',
                        'TUNJANGAN_JABATAN',
                        'TUNJANGAN_MASA_KERJA',
                        'TTM',
                    ])
                    ->orderBy('sort_order')
                    ->select([
                        'id',
                        'thr_transaction_id',
                        'payroll_component_id',
                        'component_key',
                        'component_code',
                        'component_name',
                        'sort_order',
                        'amount',
                        'updated_at',
                    ]);
            }])
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate(10);

        foreach ($transactions->getCollection() as $transaction) {
            $ttm = $transaction->items->firstWhere('component_key', 'TTM');
            $this->ttmInputs[$transaction->id] ??= $this->displayAmount($ttm?->amount);
            $this->originalTtmInputs[$transaction->id] ??= $this->displayAmount($ttm?->amount);
            $this->ttmVersions[$transaction->id] ??= $ttmService->versionToken($transaction, $transaction->items);
        }

        $this->cleanPage = $transactions->currentPage();

        return view('livewire.thr-management', [
            'transactions' => $transactions,
            'summary' => $summary,
            'selectionSummary' => $this->thrSelectionSummary($transactions->getCollection()->pluck('id')->map(fn (mixed $id): int => (int) $id)->all()),
            'schoolUnits' => SchoolUnit::query()
                ->orderByDesc('is_active')
                ->ordered()
                ->get(['id', 'code', 'name', 'is_active']),
            'years' => $this->years(),
        ]);
    }

    public function formatMoney(mixed $value): string
    {
        $value = bcadd((string) ($value ?? '0'), '0', 2);
        [$integer, $decimal] = array_pad(explode('.', ltrim($value, '-'), 2), 2, '00');
        $integer = ltrim($integer, '0');
        $integer = $integer === '' ? '0' : $integer;
        $grouped = (string) preg_replace('/\B(?=(\d{3})+(?!\d))/', '.', $integer);
        $decimal = rtrim(str_pad(substr($decimal, 0, 2), 2, '0'), '0');

        return 'Rp '.$grouped.($decimal === '' ? '' : ','.$decimal);
    }

    public function previewTotal(ThrTransaction $transaction): string
    {
        $storedTtm = $transaction->items->firstWhere('component_key', 'TTM')?->amount ?? '0';
        $input = (string) ($this->ttmInputs[$transaction->id] ?? $storedTtm);

        if (! preg_match('/^\d+(?:\.\d{1,2})?$/', $input)) {
            return $this->displayAmount($transaction->total_amount);
        }

        return bcadd(
            bcsub((string) $transaction->total_amount, (string) $storedTtm, 2),
            $input,
            2,
        );
    }

    private function filtersUpdated(string $property): void
    {
        $this->authorize('manage-thr');

        if ($this->isRestoringNavigation) {
            return;
        }

        if ($this->hasPendingTtmChanges()) {
            $this->isRestoringNavigation = true;

            try {
                $snapshotValue = $this->filterSnapshot[$property] ?? $this->{$property};

                if ($this->{$property} !== $snapshotValue) {
                    $this->{$property} = $snapshotValue;
                }
            } finally {
                $this->isRestoringNavigation = false;
            }

            $this->unsavedChangesToast();

            return;
        }

        $this->resetPage();
        $this->resetTtmState();
        $this->closeThrBankTransferExport();
        $this->closeThrSlipPublicationConfirmation();
        $this->filterSnapshot = $this->currentFilterSnapshot();
    }

    private function refreshUnsavedChangesState(): void
    {
        $this->hasUnsavedTtmChanges = $this->hasPendingTtmChanges();
    }

    private function hasPendingTtmChanges(): bool
    {
        foreach ($this->ttmInputs as $id => $amount) {
            if ($this->normalizeTtmAmount($amount) !== $this->normalizeTtmAmount($this->originalTtmInputs[$id] ?? null)) {
                return true;
            }
        }

        return false;
    }

    private function normalizeTtmAmount(mixed $amount): string
    {
        $value = trim((string) ($amount ?? ''));

        if ($value === '') {
            return '0.00';
        }

        if (! preg_match('/^\d+(?:\.\d{1,2})?$/', $value)) {
            return $value;
        }

        return bcadd($value, '0', 2);
    }

    private function resetTtmState(): void
    {
        $this->ttmInputs = [];
        $this->originalTtmInputs = [];
        $this->ttmVersions = [];
        $this->hasUnsavedTtmChanges = false;
    }

    private function openSynchronizationConfirmation(string $type): void
    {
        $this->authorize('manage-thr');

        if (! in_array($type, ['configuration', 'unit'], true)) {
            abort(404);
        }

        if ($this->hasPendingTtmChanges()) {
            $this->unsavedChangesToast();

            return;
        }

        $this->synchronizationConfirmation = $type;
        $this->synchronizationYear = $this->year;
        $this->synchronizationUnitId = $this->unitFilter !== '' && ctype_digit($this->unitFilter)
            ? (int) $this->unitFilter
            : null;
        $this->synchronizationUnitLabel = $this->synchronizationUnitId === null
            ? 'Semua Unit'
            : (SchoolUnit::query()->findOrFail($this->synchronizationUnitId))->displayLabel();
        $this->resetValidation();
    }

    private function ensureSynchronizationAllowed(string $type): bool
    {
        if ($this->hasPendingTtmChanges()) {
            $this->resetSynchronizationConfirmation();
            $this->unsavedChangesToast();

            return false;
        }

        if ($this->synchronizationConfirmation !== $type
            || $this->synchronizationYear < 1
            || ($this->synchronizationUnitId !== null && $this->synchronizationUnitId < 1)) {
            throw ValidationException::withMessages([
                'synchronization' => 'Konfirmasi sinkronisasi tidak valid. Buka kembali dialog sinkronisasi.',
            ]);
        }

        return true;
    }

    /** @param array{updated_count:int,unchanged_count:int,skipped_count:int} $result */
    private function completeSynchronization(array $result, string $type): void
    {
        $this->resetSynchronizationConfirmation();
        $this->resetTtmState();
        $this->resetValidation();
        $this->dispatch(
            'annur-toast',
            message: "Sinkronisasi {$type} selesai: {$result['updated_count']} diperbarui, {$result['unchanged_count']} tidak berubah, {$result['skipped_count']} dilewati.",
            type: 'success',
        );
    }

    private function resetSynchronizationConfirmation(): void
    {
        $this->synchronizationConfirmation = '';
        $this->synchronizationYear = 0;
        $this->synchronizationUnitId = null;
        $this->synchronizationUnitLabel = '';
    }

    private function unsavedChangesToast(): void
    {
        $this->dispatch(
            'annur-toast',
            message: 'Simpan perubahan TTM terlebih dahulu sebelum mengganti filter atau generate.',
            type: 'error',
        );
    }

    private function openLifecycleConfirmation(string $type, ThrFinalizationService $service): void
    {
        $this->authorize('manage-thr');

        if (! in_array($type, ['finalize', 'return', 'paid', 'cancel'], true)) {
            abort(404);
        }

        if ($this->hasPendingTtmChanges()) {
            $this->unsavedChangesToast();

            return;
        }

        $ids = $this->resolvedSelectedThrTransactionIds();

        if ($ids === []) {
            $this->addError('selectedThrTransactions', 'Pilih minimal satu transaksi THR.');

            return;
        }

        $preview = match ($type) {
            'finalize' => $service->preview($this->actor(), $ids),
            'return' => $service->previewReturnToDraft($this->actor(), $ids),
            'paid' => $service->previewMarkAsPaid($this->actor(), $ids),
            'cancel' => $service->previewCancelPayment($this->actor(), $ids),
        };
        $this->frozenLifecycleIds = $ids;
        $this->frozenLifecycleVersions = $preview['versions'];
        $this->lifecyclePreview = $preview;
        $this->lifecycleConfirmation = $type;
        $this->resetValidation();
    }

    private function executeLifecycle(string $type, callable $action): void
    {
        $this->authorize('manage-thr');

        if ($this->hasPendingTtmChanges()) {
            $this->resetLifecycleConfirmation();
            $this->unsavedChangesToast();

            return;
        }

        if ($this->lifecycleConfirmation !== $type || $this->frozenLifecycleIds === []) {
            throw ValidationException::withMessages([
                'selectedThrTransactions' => 'Konfirmasi lifecycle THR tidak valid. Buka kembali dialog.',
            ]);
        }

        $this->lifecycleResult = $action();
        $this->resetLifecycleConfirmation();
        $this->resetThrSelection();
        $this->resetTtmState();
        $this->resetValidation();

        $count = match ($type) {
            'finalize' => $this->lifecycleResult['finalized_count'] ?? 0,
            'return' => $this->lifecycleResult['reverted_count'] ?? 0,
            'paid' => $this->lifecycleResult['paid_count'] ?? 0,
            'cancel' => $this->lifecycleResult['cancelled_count'] ?? 0,
        };
        $message = match ($type) {
            'finalize' => "{$count} transaksi THR berhasil difinalisasi.",
            'return' => "{$count} transaksi THR berhasil dibuka kembali.",
            'paid' => "{$count} transaksi THR berhasil ditandai sudah dibayar.",
            'cancel' => "{$count} pembayaran THR berhasil dibatalkan.",
        };
        $this->dispatch('annur-toast', message: $message, type: $count > 0 ? 'success' : 'warning');
    }

    /** @return list<int> */
    private function currentPageThrIds(): array
    {
        return (clone $this->filteredQuery())
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate(10)
            ->getCollection()
            ->pluck('id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();
    }

    /** @return list<int> */
    private function resolvedSelectedThrTransactionIds(): array
    {
        if ($this->allFilteredThrSelected) {
            return (clone $this->filteredQuery())
                ->reorder()
                ->orderBy('id')
                ->pluck('id')
                ->map(fn (mixed $id): int => (int) $id)
                ->all();
        }

        $ids = collect($this->selectedThrTransactionIds)
            ->map(fn (mixed $id): int => (int) $id)
            ->filter(fn (int $id): bool => $id > 0)
            ->unique()
            ->values();

        return $ids->isEmpty()
            ? []
            : (clone $this->filteredQuery())
                ->reorder()
                ->whereIn('id', $ids->all())
                ->orderBy('id')
                ->pluck('id')
                ->map(fn (mixed $id): int => (int) $id)
                ->all();
    }

    /**
     * @param  list<int>  $pageIds
     * @return array{selected_count:int,selected_amount:string,finalize_eligible_count:int,return_eligible_count:int,paid_eligible_count:int,cancel_payment_eligible_count:int,export_eligible_count:int,publication_eligible_count:int,page_selected_count:int,all_page_selected:bool}
     */
    private function thrSelectionSummary(array $pageIds): array
    {
        $query = clone $this->filteredQuery();

        if (! $this->allFilteredThrSelected) {
            $ids = collect($this->selectedThrTransactionIds)->map(fn (mixed $id): int => (int) $id)->filter(fn (int $id): bool => $id > 0)->unique()->all();
            $query->whereIn('id', $ids === [] ? [0] : $ids);
        }

        $summary = $query->toBase()
            ->selectRaw('COUNT(*) AS selected_count')
            ->selectRaw('COALESCE(SUM(total_amount), 0) AS selected_amount')
            ->selectRaw('COALESCE(SUM(CASE WHEN status = ? AND payment_status = ? THEN 1 ELSE 0 END), 0) AS finalize_eligible_count', [PayrollStatus::Draft->value, PayrollPaymentStatus::Unpaid->value])
            ->selectRaw('COALESCE(SUM(CASE WHEN status = ? AND payment_status = ? THEN 1 ELSE 0 END), 0) AS return_eligible_count', [PayrollStatus::Final->value, PayrollPaymentStatus::Unpaid->value])
            ->selectRaw('COALESCE(SUM(CASE WHEN status = ? AND payment_status = ? THEN 1 ELSE 0 END), 0) AS paid_eligible_count', [PayrollStatus::Final->value, PayrollPaymentStatus::Unpaid->value])
            ->selectRaw('COALESCE(SUM(CASE WHEN status = ? AND payment_status = ? THEN 1 ELSE 0 END), 0) AS cancel_payment_eligible_count', [PayrollStatus::Final->value, PayrollPaymentStatus::Paid->value])
            ->selectRaw('COALESCE(SUM(CASE WHEN status = ? AND total_amount > 0 THEN 1 ELSE 0 END), 0) AS export_eligible_count', [PayrollStatus::Final->value])
            ->selectRaw('COALESCE(SUM(CASE WHEN status = ? AND published_at IS NULL AND published_by IS NULL THEN 1 ELSE 0 END), 0) AS publication_eligible_count', [PayrollStatus::Final->value])
            ->first();
        $pageSelectedCount = $this->allFilteredThrSelected
            ? count($pageIds)
            : count(array_intersect($pageIds, array_map(fn (mixed $id): int => (int) $id, $this->selectedThrTransactionIds)));

        return [
            'selected_count' => (int) ($summary?->selected_count ?? 0),
            'selected_amount' => (string) ($summary?->selected_amount ?? '0.00'),
            'finalize_eligible_count' => (int) ($summary?->finalize_eligible_count ?? 0),
            'return_eligible_count' => (int) ($summary?->return_eligible_count ?? 0),
            'paid_eligible_count' => (int) ($summary?->paid_eligible_count ?? 0),
            'cancel_payment_eligible_count' => (int) ($summary?->cancel_payment_eligible_count ?? 0),
            'export_eligible_count' => (int) ($summary?->export_eligible_count ?? 0),
            'publication_eligible_count' => (int) ($summary?->publication_eligible_count ?? 0),
            'page_selected_count' => $pageSelectedCount,
            'all_page_selected' => $pageIds !== [] && $pageSelectedCount === count($pageIds),
        ];
    }

    private function resetThrSelection(): void
    {
        $this->selectedThrTransactionIds = [];
        $this->allFilteredThrSelected = false;
    }

    private function resetLifecycleConfirmation(): void
    {
        $this->lifecycleConfirmation = '';
        $this->frozenLifecycleIds = [];
        $this->frozenLifecycleVersions = [];
        $this->lifecyclePreview = [];
    }

    private function refreshThrBankTransferExportPreview(ThrBankTransferExportService $service): void
    {
        $preview = $service->preview(
            $this->actor(),
            $this->frozenThrBankTransferExportIds,
            $this->thrBankTransferPaymentFilter,
        );
        $this->thrBankTransferExportPreview = $preview;
        $this->frozenThrBankTransferExportVersions = $preview['versions'];
    }

    private function filteredQuery(): Builder
    {
        $status = PayrollStatus::tryFrom($this->statusFilter);
        $search = trim($this->search);

        return ThrTransaction::query()
            ->where('period_year', $this->year)
            ->when($this->unitFilter !== '' && ctype_digit($this->unitFilter), fn (Builder $query): Builder => $query
                ->where('primary_unit_id', (int) $this->unitFilter))
            ->when($status !== null, fn (Builder $query): Builder => $query->where('status', $status->value))
            ->when($search !== '', function (Builder $query) use ($search): void {
                $query->where(function (Builder $searchQuery) use ($search): void {
                    $searchQuery
                        ->where('employee_name', 'like', '%'.$search.'%')
                        ->orWhere('employee_number', 'like', '%'.$search.'%');
                });
            });
    }

    /** @return array{total_employees:int,total_amount:string,paid_amount:string} */
    private function summaryFor(Builder $query): array
    {
        $summary = (clone $query)
            ->toBase()
            ->selectRaw('COUNT(*) AS total_employees')
            ->selectRaw('COALESCE(SUM(total_amount), 0) AS total_amount')
            ->selectRaw('COALESCE(SUM(CASE WHEN payment_status = ? THEN total_amount ELSE 0 END), 0) AS paid_amount', [PayrollPaymentStatus::Paid->value])
            ->first();

        return [
            'total_employees' => (int) ($summary?->total_employees ?? 0),
            'total_amount' => (string) ($summary?->total_amount ?? '0.00'),
            'paid_amount' => (string) ($summary?->paid_amount ?? '0.00'),
        ];
    }

    /** @return array<string,int> */
    private function years(): array
    {
        $currentYear = CarbonImmutable::now(config('app.timezone', 'Asia/Jakarta'))->year;

        return array_combine(
            range($currentYear + 1, $currentYear - 5),
            range($currentYear + 1, $currentYear - 5),
        );
    }

    /** @return array{search:string,year:int,unitFilter:string,statusFilter:string} */
    private function currentFilterSnapshot(): array
    {
        return [
            'search' => $this->search,
            'year' => $this->year,
            'unitFilter' => $this->unitFilter,
            'statusFilter' => $this->statusFilter,
        ];
    }

    private function displayAmount(mixed $amount): string
    {
        return bcadd((string) ($amount ?? '0'), '0', 2);
    }

    private function actor(): User
    {
        $user = Auth::user();

        abort_unless($user instanceof User, 403);

        return $user;
    }
}
