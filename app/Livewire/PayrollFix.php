<?php

namespace App\Livewire;

use App\Enums\PayrollComponentType;
use App\Enums\PayrollPaymentStatus;
use App\Enums\PayrollStatus;
use App\Models\Payroll;
use App\Models\PayrollItem;
use App\Models\User;
use App\Services\AttendanceRecapService;
use App\Services\PayrollFixService;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

#[Layout('layouts.app')]
class PayrollFix extends Component
{
    #[Locked]
    public int $payrollId;

    #[Locked]
    public bool $isModal = false;

    #[Locked]
    public string $syncConfirmation = '';

    #[Locked]
    public bool $syncDiscardsUnsavedChanges = false;

    /** @var array<int,string> */
    public array $quantityInputs = [];

    /** @var array<int,string> */
    public array $rateInputs = [];

    /** @var array<int,string> */
    public array $amountInputs = [];

    /** @var array<int,string> */
    #[Locked]
    public array $itemVersions = [];

    /** @var array{hadir:int,izin:int,sakit:int,alfa:int} */
    #[Locked]
    public array $attendanceSummary = [
        'hadir' => 0,
        'izin' => 0,
        'sakit' => 0,
        'alfa' => 0,
    ];

    #[Locked]
    public string $attendanceUnit = 'Hari';

    #[Locked]
    public bool $attendanceIsSatpam = false;

    #[Locked]
    public bool $attendanceSummaryAvailable = false;

    public function mount(
        Payroll $payroll,
        PayrollFixService $service,
        AttendanceRecapService $attendanceRecapService,
        bool $modal = false,
    ): void {
        $this->authorize('manage-payroll');
        $this->payrollId = $payroll->id;
        $this->isModal = $modal;
        $this->initializeInputs($this->itemsFor($payroll->id), $service);
        $this->initializeAttendanceSummary($payroll, $attendanceRecapService);
    }

    public function updatedQuantityInputs(mixed $value, int|string $key): void
    {
        $this->recalculateAmount((int) $key);
    }

    public function recalculateAmount(int $itemId): void
    {
        $this->authorize('manage-payroll');
        $item = $this->editableItem($itemId);

        if ($item === null || ! $item->calculation_method->usesQuantity()) {
            return;
        }

        $amount = app(PayrollFixService::class)->previewAmount(
            $this->quantityInputs[$item->id] ?? null,
            $this->rateInputs[$item->id] ?? null,
        );

        if ($amount !== null) {
            $this->amountInputs[$item->id] = $amount;
        }
    }

    public function refreshTotals(): void
    {
        $this->authorize('manage-payroll');
    }

    public function openAttendanceSyncConfirmation(): void
    {
        $this->authorize('manage-payroll');
        $this->syncConfirmation = 'attendance';
        $this->syncDiscardsUnsavedChanges = $this->hasUnsavedChanges();
        $this->resetValidation();
    }

    public function openPayrollSyncConfirmation(): void
    {
        $this->authorize('manage-payroll');
        $this->syncConfirmation = 'payroll';
        $this->syncDiscardsUnsavedChanges = $this->hasUnsavedChanges();
        $this->resetValidation();
    }

    public function cancelSynchronization(): void
    {
        $this->authorize('manage-payroll');
        $this->resetSyncConfirmation();
        $this->resetValidation();
    }

    public function synchronizeAttendance(PayrollFixService $service): void
    {
        $this->authorize('manage-payroll');

        if ($this->syncConfirmation !== 'attendance') {
            throw ValidationException::withMessages([
                'payroll' => 'Konfirmasi sinkronisasi Absensi diperlukan.',
            ]);
        }

        $result = $service->synchronizeAttendance($this->actor(), $this->payrollId, $this->itemVersions);
        $this->applyAttendanceProjection($service->attendanceSummaryProjection());
        $this->refreshAfterSynchronization($service);
        $message = $result['synced_count'] === 0
            ? 'Tidak ada komponen berbasis absensi pada payroll ini.'
            : 'Absensi payroll berhasil disinkronkan.';
        $this->dispatch(
            'annur-toast',
            message: $message,
            type: $result['synced_count'] === 0 ? 'info' : 'success',
        );
    }

    public function synchronizePayrollConfiguration(PayrollFixService $service): void
    {
        $this->authorize('manage-payroll');

        if ($this->syncConfirmation !== 'payroll') {
            throw ValidationException::withMessages([
                'payroll' => 'Konfirmasi sinkronisasi Payroll diperlukan.',
            ]);
        }

        $service->synchronizePayrollConfiguration($this->actor(), $this->payrollId, $this->itemVersions);
        $this->applyAttendanceProjection($service->attendanceSummaryProjection());
        $this->refreshAfterSynchronization($service);
        $this->dispatch(
            'annur-toast',
            message: 'Konfigurasi Payroll berhasil disinkronkan.',
            type: 'success',
        );
    }

    public function save(PayrollFixService $service): void
    {
        $this->authorize('manage-payroll');
        $changes = [];

        foreach ($this->itemVersions as $itemId => $version) {
            $change = [
                'item_id' => (int) $itemId,
                'version' => $version,
            ];

            if (array_key_exists($itemId, $this->quantityInputs)) {
                $change['quantity'] = $this->quantityInputs[$itemId];
            }

            if (array_key_exists($itemId, $this->rateInputs)) {
                $change['rate'] = $this->rateInputs[$itemId];
            }

            $change['amount'] = $this->amountInputs[$itemId] ?? null;
            $changes[] = $change;
        }

        $result = $service->save($this->actor(), $this->payrollId, $changes);
        $this->initializeInputs($this->itemsFor($this->payrollId), $service);
        $this->resetValidation();
        $message = $result['changed_count'] > 0
            ? $result['changed_count'].' komponen payroll berhasil disimpan.'
            : 'Tidak ada perubahan komponen payroll.';
        $this->dispatch('annur-toast', message: $message, type: 'success');

        if ($this->isModal) {
            $this->dispatch('payroll-fix-saved');
        }
    }

    public function render(): View
    {
        $this->authorize('manage-payroll');
        $payroll = Payroll::query()
            ->with('items')
            ->findOrFail($this->payrollId);
        $items = $payroll->items
            ->sortBy([['sort_order', 'asc'], ['id', 'asc']])
            ->values();
        $summary = $this->summaryFor($items);
        $isEditable = $this->isEditable($payroll);
        $period = $payroll->period_start_date->locale('id')->translatedFormat('d F Y')
            .' - '
            .$payroll->period_end_date->locale('id')->translatedFormat('d F Y');

        return view('livewire.payroll-fix', [
            'payroll' => $payroll,
            'itemSections' => [
                [
                    'label' => PayrollComponentType::Earning->label(),
                    'testId' => 'earning',
                    'items' => $items->filter(fn (PayrollItem $item): bool => $item->component_type === PayrollComponentType::Earning)->values(),
                ],
                [
                    'label' => PayrollComponentType::Deduction->label(),
                    'testId' => 'deduction',
                    'items' => $items->filter(fn (PayrollItem $item): bool => $item->component_type === PayrollComponentType::Deduction)->values(),
                ],
            ],
            'isEditable' => $isEditable,
            'periodLabel' => $period,
            'summaryLabels' => [
                'earnings' => $this->formatMoney($summary['earnings']),
                'deductions' => $this->formatMoney($summary['deductions']),
                'net' => $this->formatMoney($summary['net']),
            ],
        ]);
    }

    /** @return EloquentCollection<int,PayrollItem> */
    private function itemsFor(int $payrollId): EloquentCollection
    {
        return PayrollItem::query()
            ->where('payroll_id', $payrollId)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();
    }

    /** @param EloquentCollection<int,PayrollItem> $items */
    private function initializeInputs(EloquentCollection $items, PayrollFixService $service): void
    {
        $this->quantityInputs = [];
        $this->rateInputs = [];
        $this->amountInputs = [];
        $this->itemVersions = [];

        foreach ($items as $item) {
            $this->itemVersions[$item->id] = $service->versionToken($item);
            $this->amountInputs[$item->id] = $this->storedDecimal($item->amount);

            if ($item->calculation_method->usesQuantity()) {
                $this->quantityInputs[$item->id] = $this->displayQuantity($item->quantity);
                $this->rateInputs[$item->id] = $this->storedDecimal($item->rate);
            }
        }
    }

    private function initializeAttendanceSummary(Payroll $payroll, AttendanceRecapService $service): void
    {
        $projection = $service->employeeProjection(
            $this->actor(),
            $payroll->employee_id,
            $payroll->period_year,
            $payroll->period_month,
        );

        $this->applyAttendanceProjection($projection);
    }

    /** @param array<string,mixed>|null $projection */
    private function applyAttendanceProjection(?array $projection): void
    {
        if ($projection === null) {
            return;
        }

        $this->attendanceSummary = [
            'hadir' => max(0, (int) ($projection['report_total_hadir'] ?? 0)),
            'izin' => max(0, (int) ($projection['report_total_izin'] ?? 0)),
            'sakit' => max(0, (int) ($projection['report_total_sakit'] ?? 0)),
            'alfa' => max(0, (int) ($projection['report_total_alfa'] ?? 0)),
        ];
        $this->attendanceIsSatpam = ($projection['is_satpam'] ?? false) === true;
        $this->attendanceUnit = $this->attendanceIsSatpam ? 'Sesi' : 'Hari';
        $this->attendanceSummaryAvailable = true;
    }

    private function editableItem(int $itemId): ?PayrollItem
    {
        $payroll = Payroll::query()->find($this->payrollId);

        if (! $payroll instanceof Payroll || ! $this->isEditable($payroll)) {
            return null;
        }

        return PayrollItem::query()
            ->where('payroll_id', $payroll->id)
            ->whereKey($itemId)
            ->first();
    }

    private function hasUnsavedChanges(): bool
    {
        foreach ($this->itemsFor($this->payrollId) as $item) {
            if (! $this->decimalInputMatches($this->amountInputs[$item->id] ?? null, $item->amount)) {
                return true;
            }

            if (! $item->calculation_method->usesQuantity()) {
                continue;
            }

            if (! $this->decimalInputMatches($this->quantityInputs[$item->id] ?? null, $item->quantity)
                || ! $this->decimalInputMatches($this->rateInputs[$item->id] ?? null, $item->rate)) {
                return true;
            }
        }

        return false;
    }

    private function decimalInputMatches(mixed $input, mixed $stored): bool
    {
        if (! is_int($input) && ! is_string($input)) {
            return false;
        }

        $value = trim((string) $input);

        return preg_match('/^(?:0|[1-9]\d*)(?:\.\d{1,2})?$/', $value) === 1
            && bccomp($value, $this->storedDecimal($stored), 2) === 0;
    }

    private function refreshAfterSynchronization(PayrollFixService $service): void
    {
        $this->initializeInputs($this->itemsFor($this->payrollId), $service);
        $this->resetSyncConfirmation();
        $this->resetValidation();
        $this->dispatch('payroll-fix-synchronized');
    }

    private function resetSyncConfirmation(): void
    {
        $this->syncConfirmation = '';
        $this->syncDiscardsUnsavedChanges = false;
    }

    private function isEditable(Payroll $payroll): bool
    {
        return $payroll->status === PayrollStatus::Draft
            && $payroll->payment_status === PayrollPaymentStatus::Unpaid;
    }

    /**
     * @param  Collection<int,PayrollItem>  $items
     * @return array{earnings:string,deductions:string,net:string}
     */
    private function summaryFor(Collection $items): array
    {
        $earnings = '0.00';
        $deductions = '0.00';

        foreach ($items as $item) {
            $amount = $this->displayAmount($item);

            if ($item->component_type === PayrollComponentType::Earning) {
                $earnings = bcadd($earnings, $amount, 2);
            } else {
                $deductions = bcadd($deductions, $amount, 2);
            }
        }

        return [
            'earnings' => $earnings,
            'deductions' => $deductions,
            'net' => bcsub($earnings, $deductions, 2),
        ];
    }

    private function displayAmount(PayrollItem $item): string
    {
        $value = $this->amountInputs[$item->id] ?? null;

        if ((is_int($value) || is_string($value))
            && preg_match('/^\d+(?:\.\d{1,2})?$/', trim((string) $value))) {
            return bcadd(trim((string) $value), '0', 2);
        }

        return $this->storedDecimal($item->amount);
    }

    private function displayQuantity(mixed $quantity): string
    {
        $value = $this->storedDecimal($quantity);

        return str_contains($value, '.')
            ? rtrim(rtrim($value, '0'), '.')
            : $value;
    }

    private function storedDecimal(mixed $value): string
    {
        return bcadd((string) ($value ?? '0'), '0', 2);
    }

    public function formatMoney(mixed $value): string
    {
        $value = $this->storedDecimal($value);
        $isNegative = str_starts_with($value, '-');
        $absolute = $isNegative ? substr($value, 1) : $value;
        [$integer, $decimal] = array_pad(explode('.', $absolute, 2), 2, '00');
        $integer = ltrim($integer, '0');
        $integer = $integer === '' ? '0' : $integer;
        $grouped = (string) preg_replace('/\B(?=(\d{3})+(?!\d))/', '.', $integer);
        $decimal = rtrim(str_pad(substr($decimal, 0, 2), 2, '0'), '0');

        return ($isNegative ? '-' : '').'Rp '.$grouped.($decimal === '' ? '' : ','.$decimal);
    }

    private function actor(): User
    {
        $actor = Auth::user();
        abort_unless($actor instanceof User, 403);

        return $actor;
    }
}
