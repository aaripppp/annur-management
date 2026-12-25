<?php

namespace App\Livewire;

use App\Enums\PayrollPaymentStatus;
use App\Enums\PayrollStatus;
use App\Models\Payroll;
use App\Models\SchoolUnit;
use App\Models\User;
use App\Services\PayrollBankTransferExportService;
use App\Services\PayrollFinalizationService;
use App\Services\PayrollGenerationService;
use App\Services\PayrollSlipPublicationService;
use App\Services\PayrollSlipService;
use App\Services\PayrollSynchronizationService;
use App\Support\AttendanceRecapPeriod;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;
use Livewire\WithPagination;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

#[Layout('layouts.app')]
class MonthlyPayrollManagement extends Component
{
    use WithPagination;

    public int $month;

    public int $year;

    public string $unitFilter = '';

    public string $payrollStatusFilter = '';

    public string $paymentStatusFilter = '';

    public string $publicationStatusFilter = '';

    public string $search = '';

    public bool $isGenerateConfirmationOpen = false;

    #[Locked]
    public string $bulkSyncConfirmation = '';

    #[Locked]
    public int $bulkSyncYear = 0;

    #[Locked]
    public int $bulkSyncMonth = 0;

    #[Locked]
    public ?int $bulkSyncUnitId = null;

    #[Locked]
    public string $bulkSyncUnitLabel = '';

    #[Locked]
    public string $bulkSyncPeriodLabel = '';

    /** @var array<string,mixed>|array{} */
    #[Locked]
    public array $generateResult = [];

    #[Locked]
    public ?int $payrollFixId = null;

    /** @var list<int> */
    public array $selectedPayrollIds = [];

    public bool $allFilteredSelected = false;

    public bool $isFinalizeConfirmationOpen = false;

    /** @var array<string,mixed>|array{} */
    #[Locked]
    public array $finalizePreview = [];

    /** @var array<string,mixed>|array{} */
    #[Locked]
    public array $finalizeResult = [];

    /** @var list<int> */
    #[Locked]
    public array $frozenFinalizeIds = [];

    /** @var array<int,string> */
    #[Locked]
    public array $frozenFinalizeVersions = [];

    public bool $isReturnToDraftConfirmationOpen = false;

    /** @var array<string,mixed>|array{} */
    #[Locked]
    public array $returnToDraftPreview = [];

    /** @var array<string,mixed>|array{} */
    #[Locked]
    public array $returnToDraftResult = [];

    /** @var list<int> */
    #[Locked]
    public array $frozenReturnToDraftIds = [];

    /** @var array<int,string> */
    #[Locked]
    public array $frozenReturnToDraftVersions = [];

    public bool $isMarkAsPaidConfirmationOpen = false;

    /** @var array<string,mixed>|array{} */
    #[Locked]
    public array $markAsPaidPreview = [];

    /** @var array<string,mixed>|array{} */
    #[Locked]
    public array $markAsPaidResult = [];

    /** @var list<int> */
    #[Locked]
    public array $frozenMarkAsPaidIds = [];

    /** @var array<int,string> */
    #[Locked]
    public array $frozenMarkAsPaidVersions = [];

    public bool $isCancelPaymentConfirmationOpen = false;

    /** @var array<string,mixed>|array{} */
    #[Locked]
    public array $cancelPaymentPreview = [];

    /** @var array<string,mixed>|array{} */
    #[Locked]
    public array $cancelPaymentResult = [];

    /** @var list<int> */
    #[Locked]
    public array $frozenCancelPaymentIds = [];

    /** @var array<int,string> */
    #[Locked]
    public array $frozenCancelPaymentVersions = [];

    public bool $isBankTransferExportOpen = false;

    public string $bankTransferPaymentFilter = PayrollBankTransferExportService::FILTER_UNPAID;

    /** @var array<string,mixed>|array{} */
    #[Locked]
    public array $bankTransferExportPreview = [];

    /** @var list<int> */
    #[Locked]
    public array $frozenBankTransferExportIds = [];

    /** @var array<int,string> */
    #[Locked]
    public array $frozenBankTransferExportVersions = [];

    public bool $isSlipPublicationConfirmationOpen = false;

    /** @var array<string,mixed>|array{} */
    #[Locked]
    public array $slipPublicationPreview = [];

    /** @var array<string,mixed>|array{} */
    #[Locked]
    public array $slipPublicationResult = [];

    /** @var list<int> */
    #[Locked]
    public array $frozenSlipPublicationIds = [];

    /** @var array<int,string> */
    #[Locked]
    public array $frozenSlipPublicationVersions = [];

    public bool $isPayrollSlipPreviewOpen = false;

    /** @var array<string,mixed>|array{} */
    #[Locked]
    public array $payrollSlipPreview = [];

    #[Locked]
    public ?int $payrollSlipPreviewId = null;

    public function mount(): void
    {
        $this->authorize('manage-payroll');
        $today = CarbonImmutable::now(AttendanceRecapPeriod::TIMEZONE);
        $this->month = $today->month;
        $this->year = $today->year;
    }

    public function updatedMonth(): void
    {
        $this->filtersUpdated();
    }

    public function updatedYear(): void
    {
        $this->filtersUpdated();
    }

    public function updatedUnitFilter(): void
    {
        $this->filtersUpdated();
    }

    public function updatedPayrollStatusFilter(): void
    {
        $this->filtersUpdated();
    }

    public function updatedPaymentStatusFilter(): void
    {
        $this->filtersUpdated();
    }

    public function updatedPublicationStatusFilter(): void
    {
        $this->filtersUpdated();
    }

    public function updatedSearch(): void
    {
        $this->filtersUpdated();
    }

    public function openGenerateConfirmation(): void
    {
        $this->authorize('manage-payroll');
        $this->validateGenerationScope();
        $this->isGenerateConfirmationOpen = true;
        $this->resetValidation();
    }

    public function openPayrollSyncConfirmation(): void
    {
        $this->authorize('manage-payroll');
        $this->openBulkSyncConfirmation('payroll');
    }

    public function openUnitSyncConfirmation(): void
    {
        $this->authorize('manage-payroll');
        $this->openBulkSyncConfirmation('unit');
    }

    public function cancelBulkSynchronization(): void
    {
        $this->authorize('manage-payroll');
        $this->resetBulkSyncConfirmation();
        $this->resetValidation();
    }

    public function synchronizePayrollConfiguration(PayrollSynchronizationService $service): void
    {
        $this->authorize('manage-payroll');
        $this->ensureBulkSyncConfirmation('payroll');
        $result = $service->synchronizePayrollConfiguration(
            $this->actor(),
            $this->bulkSyncYear,
            $this->bulkSyncMonth,
            $this->bulkSyncUnitId,
        );
        $this->completeBulkSynchronization($result, 'Payroll');
    }

    public function synchronizeUnits(PayrollSynchronizationService $service): void
    {
        $this->authorize('manage-payroll');
        $this->ensureBulkSyncConfirmation('unit');
        $result = $service->synchronizeUnits(
            $this->actor(),
            $this->bulkSyncYear,
            $this->bulkSyncMonth,
            $this->bulkSyncUnitId,
        );
        $this->resetBulkSyncConfirmation();
        $this->resetValidation();
        $this->dispatch(
            'annur-toast',
            message: "Sinkronisasi Unit selesai: {$result['updated_count']} unit diperbarui, {$result['unchanged_count']} sudah sesuai, {$result['skipped_count']} dilewati.",
            type: 'success',
        );
    }

    public function closeGenerateConfirmation(): void
    {
        $this->isGenerateConfirmationOpen = false;
        $this->resetValidation();
    }

    public function generatePayroll(PayrollGenerationService $service): void
    {
        $this->authorize('manage-payroll');
        $scope = $this->validateGenerationScope();
        $this->generateResult = $service->generate(
            $this->actor(),
            $scope['year'],
            $scope['month'],
            $scope['unitFilter'] === '' ? null : (int) $scope['unitFilter'],
        );
        $this->isGenerateConfirmationOpen = false;
        $this->resetSelection();
        $this->resetPage();
        $this->dispatch('annur-toast', message: 'Generate Gaji selesai.', type: 'success');
    }

    public function dismissGenerateResult(): void
    {
        $this->authorize('manage-payroll');
        $this->generateResult = [];
    }

    public function openPayrollFix(int $payrollId): void
    {
        $this->authorize('manage-payroll');
        $this->closePayrollSlipPreview();
        $this->payrollFixId = Payroll::query()->findOrFail($payrollId)->id;
    }

    public function closePayrollFix(): void
    {
        $this->authorize('manage-payroll');
        $this->payrollFixId = null;
    }

    public function openPayrollSlipPreview(int $payrollId, PayrollSlipService $service): void
    {
        $this->authorize('manage-payroll');
        $this->payrollFixId = null;
        $this->closeFinalizeConfirmation();
        $this->closeReturnToDraftConfirmation();
        $this->closeMarkAsPaidConfirmation();
        $this->closeCancelPaymentConfirmation();
        $this->closeBankTransferExport();
        $this->closeSlipPublicationConfirmation();
        $this->payrollSlipPreview = $service->preview($this->actor(), $payrollId);
        $this->payrollSlipPreviewId = $payrollId;
        $this->isPayrollSlipPreviewOpen = true;
        $this->resetValidation();
    }

    public function closePayrollSlipPreview(): void
    {
        $this->isPayrollSlipPreviewOpen = false;
        $this->payrollSlipPreview = [];
        $this->payrollSlipPreviewId = null;
        $this->resetValidation();
    }

    #[On('payroll-fix-saved')]
    public function payrollFixSaved(): void
    {
        $this->authorize('manage-payroll');
        $this->payrollFixId = null;
    }

    #[On('payroll-fix-closed')]
    public function payrollFixClosed(): void
    {
        $this->closePayrollFix();
    }

    #[On('payroll-fix-synchronized')]
    public function payrollFixSynchronized(): void
    {
        $this->authorize('manage-payroll');
    }

    public function render(): View
    {
        $this->authorize('manage-payroll');
        $period = $this->period();
        $query = $this->filteredQuery();
        $summary = $this->summaryFor($query);
        $payrolls = (clone $query)
            ->with('employee.bankAccount')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate(10);
        $hasPayrollForPeriod = Payroll::query()
            ->where('period_year', $period->year)
            ->where('period_month', $period->month)
            ->exists();
        $currentYear = CarbonImmutable::now(AttendanceRecapPeriod::TIMEZONE)->year;
        $pageIds = $payrolls->getCollection()->pluck('id')->map(fn (mixed $id): int => (int) $id)->all();
        $selectionSummary = $this->selectionSummary($pageIds);
        $filteredTotalCount = (clone $query)->toBase()->count();
        $paymentMethods = $payrolls->getCollection()
            ->mapWithKeys(fn (Payroll $payroll): array => [$payroll->id => $this->paymentMethodFor($payroll)]);

        return view('livewire.monthly-payroll-management', [
            'payrolls' => $payrolls,
            'summary' => $summary,
            'schoolUnits' => SchoolUnit::query()
                ->orderByDesc('is_active')
                ->ordered()
                ->get(['id', 'code', 'name', 'is_active']),
            'months' => $this->months(),
            'years' => range($currentYear + 1, $currentYear - 5),
            'periodLabel' => $this->periodLabel($period),
            'payrollMonthLabel' => CarbonImmutable::create($period->year, $period->month, 1, timezone: AttendanceRecapPeriod::TIMEZONE)
                ->locale('id')
                ->translatedFormat('F Y'),
            'selectedUnitLabel' => $this->selectedUnitLabel(),
            'hasPayrollForPeriod' => $hasPayrollForPeriod,
            'payrollFix' => $this->payrollFixId === null
                ? null
                : Payroll::query()->find($this->payrollFixId),
            'pageIds' => $pageIds,
            'selectionSummary' => $selectionSummary,
            'filteredTotalCount' => $filteredTotalCount,
            'paymentMethods' => $paymentMethods,
            'bankTransferPaymentFilters' => [
                PayrollBankTransferExportService::FILTER_UNPAID => 'Belum Dibayar',
                PayrollBankTransferExportService::FILTER_PAID => 'Sudah Dibayar',
                PayrollBankTransferExportService::FILTER_ALL => 'Semua',
            ],
        ]);
    }

    public function togglePayrollSelection(int $payrollId): void
    {
        $this->authorize('manage-payroll');

        $isSelected = $this->allFilteredSelected || in_array($payrollId, $this->selectedPayrollIds, true);
        $this->setPayrollSelection($payrollId, ! $isSelected);
    }

    public function setPayrollSelection(int $payrollId, bool $selected): void
    {
        $this->authorize('manage-payroll');

        $currentlySelected = $this->allFilteredSelected || in_array((int) $payrollId, $this->selectedPayrollIds, true);

        if ($selected === $currentlySelected) {
            return;
        }

        if ($this->allFilteredSelected) {
            $this->selectedPayrollIds = $this->filteredQuery()->pluck('id')->map(fn (mixed $id): int => (int) $id)->all();
            $this->allFilteredSelected = false;
        }

        $payrollId = (int) $payrollId;
        $selectedIds = array_values(array_unique(array_map(fn (mixed $id): int => (int) $id, $this->selectedPayrollIds)));

        if ($selected) {
            $selectedIds[] = $payrollId;
            $this->selectedPayrollIds = array_values(array_unique($selectedIds));

            return;
        }

        $this->selectedPayrollIds = array_values(array_filter(
            $selectedIds,
            fn (int $id): bool => $id !== $payrollId,
        ));
    }

    public function toggleSelectCurrentPage(): void
    {
        $this->authorize('manage-payroll');
        $pageIds = $this->currentPagePayrollIds();

        if ($pageIds === []) {
            return;
        }

        $selected = $this->allFilteredSelected
            ? $pageIds
            : array_map(fn (mixed $id): int => (int) $id, $this->selectedPayrollIds);
        $allSelected = count(array_diff($pageIds, $selected)) === 0;

        $this->setSelectCurrentPage(! $allSelected);
    }

    public function setSelectCurrentPage(bool $selected): void
    {
        $this->authorize('manage-payroll');
        $pageIds = $this->currentPagePayrollIds();

        if ($pageIds === []) {
            return;
        }

        if ($selected && $this->allFilteredSelected) {
            return;
        }

        if ($this->allFilteredSelected) {
            $this->selectedPayrollIds = $this->filteredQuery()->pluck('id')->map(fn (mixed $id): int => (int) $id)->all();
            $this->allFilteredSelected = false;
        }

        $current = array_values(array_unique(array_map(fn (mixed $id): int => (int) $id, $this->selectedPayrollIds)));

        $this->selectedPayrollIds = $selected
            ? array_values(array_unique([...$current, ...$pageIds]))
            : array_values(array_diff($current, $pageIds));
    }

    public function selectAllFilteredResults(): void
    {
        $this->authorize('manage-payroll');
        $this->allFilteredSelected = true;
        $this->selectedPayrollIds = [];
    }

    public function clearSelection(): void
    {
        $this->authorize('manage-payroll');
        $this->resetSelection();
    }

    public function openFinalizeConfirmation(PayrollFinalizationService $service): void
    {
        $this->authorize('manage-payroll');
        $this->closeReturnToDraftConfirmation();
        $this->closeMarkAsPaidConfirmation();
        $this->closeCancelPaymentConfirmation();
        $this->closeBankTransferExport();
        $this->closeSlipPublicationConfirmation();
        $this->closePayrollSlipPreview();
        $selectedIds = $this->resolvedSelectedPayrollIds();

        if ($selectedIds === []) {
            $this->addError('selectedPayrolls', 'Pilih minimal satu payroll untuk difinalisasi.');

            return;
        }

        $preview = $service->preview($this->actor(), $selectedIds);
        $this->frozenFinalizeIds = $selectedIds;
        $this->frozenFinalizeVersions = $preview['versions'];
        $this->finalizePreview = $preview;
        $this->isFinalizeConfirmationOpen = true;
        $this->resetValidation();
    }

    public function closeFinalizeConfirmation(): void
    {
        $this->isFinalizeConfirmationOpen = false;
        $this->finalizePreview = [];
        $this->frozenFinalizeIds = [];
        $this->frozenFinalizeVersions = [];
        $this->resetValidation();
    }

    public function finalizeSelected(PayrollFinalizationService $service): void
    {
        $this->authorize('manage-payroll');

        if (! $this->isFinalizeConfirmationOpen || $this->frozenFinalizeIds === []) {
            $this->addError('selectedPayrolls', 'Konfirmasi finalisasi tidak valid. Muat ulang dan coba lagi.');

            return;
        }

        $result = $service->finalize($this->actor(), $this->frozenFinalizeIds, $this->frozenFinalizeVersions);
        $this->finalizeResult = $result;
        $this->isFinalizeConfirmationOpen = false;
        $this->finalizePreview = [];
        $this->frozenFinalizeIds = [];
        $this->frozenFinalizeVersions = [];
        $this->resetSelection();
        $this->resetValidation();

        $message = $result['finalized_count'] > 0
            ? $result['finalized_count'].' payroll berhasil difinalisasi.'
            : 'Tidak ada payroll yang difinalisasi.';
        $this->dispatch('annur-toast', message: $message, type: $result['finalized_count'] > 0 ? 'success' : 'warning');
    }

    public function dismissFinalizeResult(): void
    {
        $this->authorize('manage-payroll');
        $this->finalizeResult = [];
    }

    public function openReturnToDraftConfirmation(PayrollFinalizationService $service): void
    {
        $this->authorize('manage-payroll');
        $this->closeFinalizeConfirmation();
        $this->closeMarkAsPaidConfirmation();
        $this->closeCancelPaymentConfirmation();
        $this->closeBankTransferExport();
        $this->closeSlipPublicationConfirmation();
        $this->closePayrollSlipPreview();
        $selectedIds = $this->resolvedSelectedPayrollIds();

        if ($selectedIds === []) {
            $this->addError('selectedPayrolls', 'Pilih minimal satu payroll untuk dikembalikan ke Draft.');

            return;
        }

        $preview = $service->previewReturnToDraft($this->actor(), $selectedIds);
        $this->frozenReturnToDraftIds = $selectedIds;
        $this->frozenReturnToDraftVersions = $preview['versions'];
        $this->returnToDraftPreview = $preview;
        $this->isReturnToDraftConfirmationOpen = true;
        $this->resetValidation();
    }

    public function closeReturnToDraftConfirmation(): void
    {
        $this->isReturnToDraftConfirmationOpen = false;
        $this->returnToDraftPreview = [];
        $this->frozenReturnToDraftIds = [];
        $this->frozenReturnToDraftVersions = [];
        $this->resetValidation();
    }

    public function returnSelectedToDraft(PayrollFinalizationService $service): void
    {
        $this->authorize('manage-payroll');

        if (! $this->isReturnToDraftConfirmationOpen || $this->frozenReturnToDraftIds === []) {
            $this->addError('selectedPayrolls', 'Konfirmasi pengembalian ke Draft tidak valid. Muat ulang dan coba lagi.');

            return;
        }

        $result = $service->returnToDraft($this->actor(), $this->frozenReturnToDraftIds, $this->frozenReturnToDraftVersions);
        $this->returnToDraftResult = $result;
        $this->isReturnToDraftConfirmationOpen = false;
        $this->returnToDraftPreview = [];
        $this->frozenReturnToDraftIds = [];
        $this->frozenReturnToDraftVersions = [];
        $this->resetSelection();
        $this->resetValidation();

        $message = $result['reverted_count'] > 0
            ? $result['reverted_count'].' payroll berhasil dikembalikan ke Draft.'
            : 'Tidak ada payroll yang dikembalikan ke Draft.';
        $this->dispatch('annur-toast', message: $message, type: $result['reverted_count'] > 0 ? 'success' : 'warning');
    }

    public function dismissReturnToDraftResult(): void
    {
        $this->authorize('manage-payroll');
        $this->returnToDraftResult = [];
    }

    public function openMarkAsPaidConfirmation(PayrollFinalizationService $service): void
    {
        $this->authorize('manage-payroll');
        $this->closeFinalizeConfirmation();
        $this->closeReturnToDraftConfirmation();
        $this->closeCancelPaymentConfirmation();
        $this->closeBankTransferExport();
        $this->closeSlipPublicationConfirmation();
        $this->closePayrollSlipPreview();
        $selectedIds = $this->resolvedSelectedPayrollIds();

        if ($selectedIds === []) {
            $this->addError('selectedPayrolls', 'Pilih minimal satu payroll untuk ditandai sudah dibayar.');

            return;
        }

        $preview = $service->previewMarkAsPaid($this->actor(), $selectedIds);
        $this->frozenMarkAsPaidIds = $selectedIds;
        $this->frozenMarkAsPaidVersions = $preview['versions'];
        $this->markAsPaidPreview = $preview;
        $this->isMarkAsPaidConfirmationOpen = true;
        $this->resetValidation();
    }

    public function closeMarkAsPaidConfirmation(): void
    {
        $this->isMarkAsPaidConfirmationOpen = false;
        $this->markAsPaidPreview = [];
        $this->frozenMarkAsPaidIds = [];
        $this->frozenMarkAsPaidVersions = [];
        $this->resetValidation();
    }

    public function markSelectedAsPaid(PayrollFinalizationService $service): void
    {
        $this->authorize('manage-payroll');

        if (! $this->isMarkAsPaidConfirmationOpen || $this->frozenMarkAsPaidIds === []) {
            $this->addError('selectedPayrolls', 'Konfirmasi pembayaran tidak valid. Muat ulang dan coba lagi.');

            return;
        }

        $result = $service->markAsPaid($this->actor(), $this->frozenMarkAsPaidIds, $this->frozenMarkAsPaidVersions);
        $this->markAsPaidResult = $result;
        $this->isMarkAsPaidConfirmationOpen = false;
        $this->markAsPaidPreview = [];
        $this->frozenMarkAsPaidIds = [];
        $this->frozenMarkAsPaidVersions = [];
        $this->resetSelection();
        $this->resetValidation();

        $message = $result['paid_count'] > 0
            ? $result['paid_count'].' payroll berhasil ditandai sudah dibayar.'
            : 'Tidak ada payroll yang ditandai sudah dibayar.';
        $this->dispatch('annur-toast', message: $message, type: $result['paid_count'] > 0 ? 'success' : 'warning');
    }

    public function dismissMarkAsPaidResult(): void
    {
        $this->authorize('manage-payroll');
        $this->markAsPaidResult = [];
    }

    public function openCancelPaymentConfirmation(PayrollFinalizationService $service): void
    {
        $this->authorize('manage-payroll');
        $this->closeFinalizeConfirmation();
        $this->closeReturnToDraftConfirmation();
        $this->closeMarkAsPaidConfirmation();
        $this->closeCancelPaymentConfirmation();
        $this->closeBankTransferExport();
        $this->closeSlipPublicationConfirmation();
        $this->closePayrollSlipPreview();
        $selectedIds = $this->resolvedSelectedPayrollIds();

        if ($selectedIds === []) {
            $this->addError('selectedPayrolls', 'Pilih minimal satu payroll untuk membatalkan pembayarannya.');

            return;
        }

        $preview = $service->previewCancelPayment($this->actor(), $selectedIds);
        $this->frozenCancelPaymentIds = $selectedIds;
        $this->frozenCancelPaymentVersions = $preview['versions'];
        $this->cancelPaymentPreview = $preview;
        $this->isCancelPaymentConfirmationOpen = true;
        $this->resetValidation();
    }

    public function closeCancelPaymentConfirmation(): void
    {
        $this->isCancelPaymentConfirmationOpen = false;
        $this->cancelPaymentPreview = [];
        $this->frozenCancelPaymentIds = [];
        $this->frozenCancelPaymentVersions = [];
        $this->resetValidation();
    }

    public function cancelSelectedPayments(PayrollFinalizationService $service): void
    {
        $this->authorize('manage-payroll');

        if (! $this->isCancelPaymentConfirmationOpen || $this->frozenCancelPaymentIds === []) {
            $this->addError('selectedPayrolls', 'Konfirmasi pembatalan pembayaran tidak valid. Muat ulang dan coba lagi.');

            return;
        }

        $result = $service->cancelPayment(
            $this->actor(),
            $this->frozenCancelPaymentIds,
            $this->frozenCancelPaymentVersions,
        );
        $this->cancelPaymentResult = $result;
        $this->closeCancelPaymentConfirmation();

        if ($result['failed_count'] === 0 && $result['cancelled_count'] > 0) {
            $this->resetSelection();
        }

        $this->resetValidation();
        $message = $result['cancelled_count'] > 0
            ? $result['cancelled_count'].' payroll berhasil dibatalkan pembayarannya.'
            : 'Tidak ada pembayaran payroll yang dibatalkan.';
        $this->dispatch(
            'annur-toast',
            message: $message,
            type: $result['cancelled_count'] > 0 && $result['failed_count'] === 0 ? 'success' : 'warning',
        );
    }

    public function dismissCancelPaymentResult(): void
    {
        $this->authorize('manage-payroll');
        $this->cancelPaymentResult = [];
    }

    public function openBankTransferExport(PayrollBankTransferExportService $service): void
    {
        $this->authorize('manage-payroll');
        $this->closeFinalizeConfirmation();
        $this->closeReturnToDraftConfirmation();
        $this->closeMarkAsPaidConfirmation();
        $this->closeCancelPaymentConfirmation();
        $this->closeSlipPublicationConfirmation();
        $this->closePayrollSlipPreview();
        $selectedIds = $this->resolvedSelectedPayrollIds();

        if ($selectedIds === []) {
            $this->addError('exportTransfer', 'Pilih minimal satu payroll untuk diexport.');

            return;
        }

        $this->bankTransferPaymentFilter = PayrollBankTransferExportService::FILTER_UNPAID;
        $this->frozenBankTransferExportIds = $selectedIds;
        $this->refreshBankTransferExportPreview($service);
        $this->isBankTransferExportOpen = true;
        $this->resetValidation();
    }

    public function setBankTransferPaymentFilter(string $paymentFilter, PayrollBankTransferExportService $service): void
    {
        $this->authorize('manage-payroll');

        if (! $this->isBankTransferExportOpen || $this->frozenBankTransferExportIds === []) {
            return;
        }

        $this->bankTransferPaymentFilter = $paymentFilter;
        $this->refreshBankTransferExportPreview($service);
        $this->resetValidation();
    }

    public function closeBankTransferExport(): void
    {
        $this->isBankTransferExportOpen = false;
        $this->bankTransferExportPreview = [];
        $this->frozenBankTransferExportIds = [];
        $this->frozenBankTransferExportVersions = [];
        $this->bankTransferPaymentFilter = PayrollBankTransferExportService::FILTER_UNPAID;
        $this->resetValidation();
    }

    public function downloadBankTransferExport(PayrollBankTransferExportService $service): BinaryFileResponse
    {
        $this->authorize('manage-payroll');

        if (! $this->isBankTransferExportOpen || $this->frozenBankTransferExportIds === []) {
            throw ValidationException::withMessages([
                'exportTransfer' => 'Preview export tidak valid. Buka kembali dialog export.',
            ]);
        }

        $scopeIds = (clone $this->filteredQuery())
            ->reorder()
            ->whereIn('id', $this->frozenBankTransferExportIds)
            ->pluck('id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();

        if (count($scopeIds) !== count($this->frozenBankTransferExportIds)) {
            throw ValidationException::withMessages([
                'exportTransfer' => 'Scope payroll berubah setelah preview. Perbarui preview export.',
            ]);
        }

        $export = $service->create(
            $this->actor(),
            $this->frozenBankTransferExportIds,
            $this->bankTransferPaymentFilter,
            $this->frozenBankTransferExportVersions,
        );
        $this->closeBankTransferExport();

        return response()->download($export['path'], $export['filename'], [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Cache-Control' => 'no-store, private',
            'Pragma' => 'no-cache',
            'Expires' => '0',
        ])->deleteFileAfterSend(true);
    }

    public function openSlipPublicationConfirmation(PayrollSlipPublicationService $service): void
    {
        $this->authorize('manage-payroll');
        $this->closeFinalizeConfirmation();
        $this->closeReturnToDraftConfirmation();
        $this->closeMarkAsPaidConfirmation();
        $this->closeCancelPaymentConfirmation();
        $this->closeBankTransferExport();
        $this->closePayrollSlipPreview();
        $selectedIds = $this->resolvedSelectedPayrollIds();

        if ($selectedIds === []) {
            $this->addError('selectedPayrolls', 'Pilih minimal satu payroll untuk diterbitkan slipnya.');

            return;
        }

        $preview = $service->preview($this->actor(), $selectedIds);
        $this->frozenSlipPublicationIds = $selectedIds;
        $this->frozenSlipPublicationVersions = $preview['versions'];
        $this->slipPublicationPreview = $preview;
        $this->isSlipPublicationConfirmationOpen = true;
        $this->resetValidation();
    }

    public function closeSlipPublicationConfirmation(): void
    {
        $this->isSlipPublicationConfirmationOpen = false;
        $this->slipPublicationPreview = [];
        $this->frozenSlipPublicationIds = [];
        $this->frozenSlipPublicationVersions = [];
        $this->resetValidation();
    }

    public function publishSelectedSlips(PayrollSlipPublicationService $service): void
    {
        $this->authorize('manage-payroll');

        if (! $this->isSlipPublicationConfirmationOpen || $this->frozenSlipPublicationIds === []) {
            $this->addError('selectedPayrolls', 'Konfirmasi penerbitan slip tidak valid. Muat ulang dan coba lagi.');

            return;
        }

        $result = $service->publish(
            $this->actor(),
            $this->frozenSlipPublicationIds,
            $this->frozenSlipPublicationVersions,
        );
        $this->slipPublicationResult = $result;
        $this->isSlipPublicationConfirmationOpen = false;
        $this->slipPublicationPreview = [];
        $this->frozenSlipPublicationIds = [];
        $this->frozenSlipPublicationVersions = [];
        $this->resetSelection();
        $this->adjustPageAfterSlipPublication();
        $this->resetValidation();

        $message = $result['published_count'] > 0
            ? $result['published_count'].' slip gaji berhasil diterbitkan.'
            : 'Tidak ada slip gaji yang diterbitkan.';
        $this->dispatch('annur-toast', message: $message, type: $result['published_count'] > 0 ? 'success' : 'warning');
    }

    public function dismissSlipPublicationResult(): void
    {
        $this->authorize('manage-payroll');
        $this->slipPublicationResult = [];
    }

    private function filtersUpdated(): void
    {
        $this->authorize('manage-payroll');
        $this->resetPage();
        $this->isGenerateConfirmationOpen = false;
        $this->resetBulkSyncConfirmation();
        $this->generateResult = [];
        $this->resetSelection();
        $this->closeFinalizeConfirmation();
        $this->closeReturnToDraftConfirmation();
        $this->closeMarkAsPaidConfirmation();
        $this->closeBankTransferExport();
        $this->closeSlipPublicationConfirmation();
        $this->closePayrollSlipPreview();
        $this->finalizeResult = [];
        $this->returnToDraftResult = [];
        $this->markAsPaidResult = [];
        $this->cancelPaymentResult = [];
        $this->slipPublicationResult = [];
    }

    private function refreshBankTransferExportPreview(PayrollBankTransferExportService $service): void
    {
        $preview = $service->preview(
            $this->actor(),
            $this->frozenBankTransferExportIds,
            $this->bankTransferPaymentFilter,
        );
        $this->bankTransferExportPreview = $preview;
        $this->frozenBankTransferExportVersions = $preview['versions'];
    }

    private function openBulkSyncConfirmation(string $type): void
    {
        $scope = $this->validateGenerationScope();
        $period = AttendanceRecapPeriod::forMonth((int) $scope['year'], (int) $scope['month']);
        $unitId = $scope['unitFilter'] === '' ? null : (int) $scope['unitFilter'];
        $unit = $unitId === null ? null : SchoolUnit::query()->findOrFail($unitId);

        $this->bulkSyncConfirmation = $type;
        $this->bulkSyncYear = $period->year;
        $this->bulkSyncMonth = $period->month;
        $this->bulkSyncUnitId = $unitId;
        $this->bulkSyncUnitLabel = $unit?->displayLabel() ?? 'Semua Unit';
        $this->bulkSyncPeriodLabel = $this->periodLabel($period);
        $this->resetValidation();
    }

    private function ensureBulkSyncConfirmation(string $type): void
    {
        if ($this->bulkSyncConfirmation !== $type || $this->bulkSyncYear < 1 || $this->bulkSyncMonth < 1) {
            throw ValidationException::withMessages([
                'payroll' => 'Konfirmasi sinkronisasi tidak valid. Buka kembali dialog sinkronisasi.',
            ]);
        }
    }

    /** @param array{updated_count:int,unchanged_count:int,skipped_count:int} $result */
    private function completeBulkSynchronization(array $result, string $type): void
    {
        $this->resetBulkSyncConfirmation();
        $this->resetValidation();
        $this->dispatch(
            'annur-toast',
            message: "Sinkronisasi {$type} selesai: {$result['updated_count']} diperbarui, {$result['unchanged_count']} tidak berubah, {$result['skipped_count']} dilewati.",
            type: 'success',
        );
    }

    private function resetBulkSyncConfirmation(): void
    {
        $this->bulkSyncConfirmation = '';
        $this->bulkSyncYear = 0;
        $this->bulkSyncMonth = 0;
        $this->bulkSyncUnitId = null;
        $this->bulkSyncUnitLabel = '';
        $this->bulkSyncPeriodLabel = '';
    }

    /** @return list<int> */
    private function currentPagePayrollIds(): array
    {
        $payrolls = (clone $this->filteredQuery())
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate(10);

        return $payrolls->getCollection()->pluck('id')->map(fn (mixed $id): int => (int) $id)->all();
    }

    /** @return list<int> */
    private function resolvedSelectedPayrollIds(): array
    {
        if ($this->allFilteredSelected) {
            return (clone $this->filteredQuery())
                ->reorder()
                ->orderBy('id')
                ->pluck('id')
                ->map(fn (mixed $id): int => (int) $id)
                ->all();
        }

        $ids = collect($this->selectedPayrollIds)
            ->map(fn (mixed $id): int => (int) $id)
            ->filter(fn (int $id): bool => $id > 0)
            ->unique()
            ->values();

        if ($ids->isEmpty()) {
            return [];
        }

        return (clone $this->filteredQuery())
            ->reorder()
            ->whereIn('id', $ids->all())
            ->orderBy('id')
            ->pluck('id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();
    }

    /**
     * @param  list<int>  $pageIds
     * @return array{selected_count:int,selected_net_amount:string,eligible_count:int,return_to_draft_eligible_count:int,mark_paid_eligible_count:int,cancel_payment_eligible_count:int,bank_transfer_export_eligible_count:int,publish_eligible_count:int,ineligible_count:int,page_selected_count:int,all_page_selected:bool}
     */
    private function selectionSummary(array $pageIds): array
    {
        $query = $this->selectedPayrollQuery();
        $summary = (clone $query)
            ->toBase()
            ->selectRaw('COUNT(*) AS selected_count')
            ->selectRaw('COALESCE(SUM(net_amount), 0) AS selected_net_amount')
            ->selectRaw(
                'COALESCE(SUM(CASE WHEN status = ? AND payment_status = ? THEN 1 ELSE 0 END), 0) AS eligible_count',
                [PayrollStatus::Draft->value, PayrollPaymentStatus::Unpaid->value],
            )
            ->selectRaw(
                'COALESCE(SUM(CASE WHEN status = ? AND payment_status = ? THEN 1 ELSE 0 END), 0) AS return_to_draft_eligible_count',
                [PayrollStatus::Final->value, PayrollPaymentStatus::Unpaid->value],
            )
            ->selectRaw(
                'COALESCE(SUM(CASE WHEN status = ? AND payment_status = ? THEN 1 ELSE 0 END), 0) AS cancel_payment_eligible_count',
                [PayrollStatus::Final->value, PayrollPaymentStatus::Paid->value],
            )
            ->selectRaw(
                'COALESCE(SUM(CASE WHEN status = ? AND net_amount > 0 THEN 1 ELSE 0 END), 0) AS bank_transfer_export_eligible_count',
                [PayrollStatus::Final->value],
            )
            ->selectRaw(
                'COALESCE(SUM(CASE WHEN status = ? AND published_at IS NULL AND published_by IS NULL THEN 1 ELSE 0 END), 0) AS publish_eligible_count',
                [PayrollStatus::Final->value],
            )
            ->first();

        $selectedCount = (int) ($summary?->selected_count ?? 0);
        $eligibleCount = (int) ($summary?->eligible_count ?? 0);
        $returnToDraftEligibleCount = (int) ($summary?->return_to_draft_eligible_count ?? 0);
        $cancelPaymentEligibleCount = (int) ($summary?->cancel_payment_eligible_count ?? 0);
        $bankTransferExportEligibleCount = (int) ($summary?->bank_transfer_export_eligible_count ?? 0);
        $publishEligibleCount = (int) ($summary?->publish_eligible_count ?? 0);
        $selectedIds = $this->allFilteredSelected
            ? $pageIds // only used for page checkbox state below
            : array_map(fn (mixed $id): int => (int) $id, $this->selectedPayrollIds);
        $pageSelectedCount = $this->allFilteredSelected
            ? count($pageIds)
            : count(array_intersect($pageIds, $selectedIds));

        return [
            'selected_count' => $selectedCount,
            'selected_net_amount' => (string) ($summary?->selected_net_amount ?? '0.00'),
            'eligible_count' => $eligibleCount,
            'return_to_draft_eligible_count' => $returnToDraftEligibleCount,
            'mark_paid_eligible_count' => $returnToDraftEligibleCount,
            'cancel_payment_eligible_count' => $cancelPaymentEligibleCount,
            'bank_transfer_export_eligible_count' => $bankTransferExportEligibleCount,
            'publish_eligible_count' => $publishEligibleCount,
            'ineligible_count' => max(0, $selectedCount - $eligibleCount),
            'page_selected_count' => $pageSelectedCount,
            'all_page_selected' => $pageIds !== [] && $pageSelectedCount === count($pageIds),
        ];
    }

    private function selectedPayrollQuery(): Builder
    {
        $query = clone $this->filteredQuery();

        if ($this->allFilteredSelected) {
            return $query;
        }

        $ids = collect($this->selectedPayrollIds)
            ->map(fn (mixed $id): int => (int) $id)
            ->filter(fn (int $id): bool => $id > 0)
            ->unique()
            ->values()
            ->all();

        if ($ids === []) {
            return $query->whereRaw('1 = 0');
        }

        return $query->whereIn('id', $ids);
    }

    private function resetSelection(): void
    {
        $this->selectedPayrollIds = [];
        $this->allFilteredSelected = false;
    }

    private function adjustPageAfterSlipPublication(): void
    {
        if ($this->publicationStatusFilter !== 'unpublished') {
            return;
        }

        $lastPage = max(1, (int) ceil($this->filteredQuery()->count() / 10));

        if ($this->getPage() > $lastPage) {
            $this->setPage($lastPage);
        }
    }

    private function filteredQuery(): Builder
    {
        $period = $this->period();
        $payrollStatus = PayrollStatus::tryFrom($this->payrollStatusFilter);
        $paymentStatus = PayrollPaymentStatus::tryFrom($this->paymentStatusFilter);
        $search = trim($this->search);

        return Payroll::query()
            ->where('period_year', $period->year)
            ->where('period_month', $period->month)
            ->when($this->unitFilter !== '' && ctype_digit($this->unitFilter), fn (Builder $query): Builder => $query->where('primary_unit_id', (int) $this->unitFilter))
            ->when($payrollStatus !== null, fn (Builder $query): Builder => $query->where('status', $payrollStatus->value))
            ->when($paymentStatus !== null, fn (Builder $query): Builder => $query->where('payment_status', $paymentStatus->value))
            ->when($this->publicationStatusFilter === 'unpublished', fn (Builder $query): Builder => $query
                ->where('status', PayrollStatus::Final->value)
                ->whereNull('published_at'))
            ->when($this->publicationStatusFilter === 'published', fn (Builder $query): Builder => $query
                ->where('status', PayrollStatus::Final->value)
                ->whereNotNull('published_at'))
            ->when($search !== '', function (Builder $query) use ($search): void {
                $query->where(function (Builder $searchQuery) use ($search): void {
                    $searchQuery
                        ->where('employee_name', 'like', '%'.$search.'%')
                        ->orWhere('employee_number', 'like', '%'.$search.'%');
                });
            });
    }

    /**
     * @return array{total_employees:int,total_net_amount:string,draft_count:int,paid_count:int}
     */
    private function summaryFor(Builder $query): array
    {
        $summary = (clone $query)
            ->toBase()
            ->selectRaw('COUNT(*) AS total_employees')
            ->selectRaw('COALESCE(SUM(net_amount), 0) AS total_net_amount')
            ->selectRaw('COALESCE(SUM(CASE WHEN status = ? THEN 1 ELSE 0 END), 0) AS draft_count', [PayrollStatus::Draft->value])
            ->selectRaw('COALESCE(SUM(CASE WHEN payment_status = ? THEN 1 ELSE 0 END), 0) AS paid_count', [PayrollPaymentStatus::Paid->value])
            ->first();

        return [
            'total_employees' => (int) ($summary?->total_employees ?? 0),
            'total_net_amount' => (string) ($summary?->total_net_amount ?? '0.00'),
            'draft_count' => (int) ($summary?->draft_count ?? 0),
            'paid_count' => (int) ($summary?->paid_count ?? 0),
        ];
    }

    public function formatMoney(mixed $value): string
    {
        $value = bcadd((string) ($value ?? '0'), '0', 2);
        $isNegative = str_starts_with($value, '-');
        $absolute = $isNegative ? substr($value, 1) : $value;
        [$integer, $decimal] = array_pad(explode('.', $absolute, 2), 2, '00');
        $integer = ltrim($integer, '0');
        $integer = $integer === '' ? '0' : $integer;
        $grouped = (string) preg_replace('/\B(?=(\d{3})+(?!\d))/', '.', $integer);
        $decimal = rtrim(str_pad(substr($decimal, 0, 2), 2, '0'), '0');

        return ($isNegative ? '-' : '').'Rp '.$grouped.($decimal === '' ? '' : ','.$decimal);
    }

    private function paymentMethodFor(Payroll $payroll): string
    {
        if ($payroll->status === PayrollStatus::Draft) {
            $bankAccount = $payroll->employee?->bankAccount;

            return $bankAccount !== null
                && $bankAccount->is_active
                && trim((string) ($bankAccount->bank_name ?? '')) !== ''
                && trim((string) ($bankAccount->account_number ?? '')) !== ''
                && trim((string) ($bankAccount->account_holder_name ?? '')) !== ''
                    ? 'Transfer Bank'
                    : 'Tunai';
        }

        $snapshotValues = [
            $payroll->bank_name,
            $payroll->bank_account_number,
            $payroll->bank_account_holder_name,
        ];

        if (collect($snapshotValues)->every(fn (mixed $value): bool => $value === null)
            && $payroll->bank_snapshot_at === null) {
            return 'Tunai';
        }

        if (collect($snapshotValues)->every(fn (mixed $value): bool => is_string($value) && trim($value) !== '')
            && $payroll->bank_snapshot_at !== null) {
            return 'Transfer Bank';
        }

        return 'Snapshot Tidak Valid';
    }

    private function period(): AttendanceRecapPeriod
    {
        $month = $this->month >= 1 && $this->month <= 12 ? $this->month : 1;
        $year = $this->year >= 1 && $this->year <= 9999 ? $this->year : 1;

        return AttendanceRecapPeriod::forMonth($year, $month);
    }

    /** @return array{month:int,year:int,unitFilter:string} */
    private function validateGenerationScope(): array
    {
        return $this->validate([
            'month' => ['required', 'integer', 'between:1,12'],
            'year' => ['required', 'integer', 'between:1,9999'],
            'unitFilter' => ['nullable', 'string', Rule::exists('school_units', 'id')],
        ], [
            'month.between' => 'Bulan penggajian tidak valid.',
            'year.between' => 'Tahun penggajian tidak valid.',
            'unitFilter.exists' => 'Unit penggajian tidak tersedia.',
        ]);
    }

    private function actor(): User
    {
        $actor = Auth::user();
        abort_unless($actor instanceof User, 403);

        return $actor;
    }

    /** @return array<int,string> */
    private function months(): array
    {
        $months = [];

        foreach (range(1, 12) as $month) {
            $months[$month] = CarbonImmutable::create(2000, $month, 1, timezone: AttendanceRecapPeriod::TIMEZONE)
                ->locale('id')
                ->translatedFormat('F');
        }

        return $months;
    }

    private function periodLabel(AttendanceRecapPeriod $period): string
    {
        return $period->startDate->locale('id')->translatedFormat('d F Y')
            .' - '
            .$period->endDate->locale('id')->translatedFormat('d F Y');
    }

    private function selectedUnitLabel(): string
    {
        if ($this->unitFilter === '' || ! ctype_digit($this->unitFilter)) {
            return 'seluruh unit';
        }

        $unit = SchoolUnit::query()->find((int) $this->unitFilter);

        return $unit === null ? 'unit terpilih' : $unit->displayLabel();
    }
}
