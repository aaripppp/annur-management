@php
    use App\Enums\PayrollCalculationMethod;
    use App\Enums\PayrollComponentType;

    $earningComponents = $activePayrollComponents->filter(fn ($component) => $component->type === PayrollComponentType::Earning);
    $deductionComponents = $activePayrollComponents->filter(fn ($component) => $component->type === PayrollComponentType::Deduction);
    $groups = [
        ['label' => 'Pendapatan', 'components' => $earningComponents],
        ['label' => 'Potongan', 'components' => $deductionComponents],
    ];
@endphp

<div class="space-y-4">
    @error('payroll')
        <div class="flex flex-col gap-3 rounded-xl border border-error bg-error-container px-4 py-3 text-body-sm text-on-error-container sm:flex-row sm:items-center sm:justify-between">
            <p>{{ $message }}</p>
            <button type="button" wire:click="reloadPayrollPanel" class="shrink-0 rounded-lg border border-error/40 px-3 py-1.5 text-label-md">Muat Ulang</button>
        </div>
    @enderror

    @if ($activePayrollComponents->isEmpty())
        <p class="rounded-xl bg-surface-container-low px-4 py-3 text-body-sm text-on-surface-variant">Belum ada komponen gaji aktif. Tambahkan komponen melalui Master Komponen Gaji.</p>
    @else
        @foreach ($groups as $group)
            @if ($group['components']->isNotEmpty())
                <section class="overflow-hidden rounded-xl border border-outline-variant">
                    <header class="border-b border-outline-variant bg-surface-container-low px-4 py-3">
                        <h3 class="font-label-lg text-on-surface">{{ $group['label'] }}</h3>
                    </header>
                    <div class="divide-y divide-outline-variant">
                        @foreach ($group['components'] as $payrollComponent)
                            <div class="grid grid-cols-1 gap-3 px-4 py-4 sm:grid-cols-2 sm:items-start" wire:key="payroll-input-{{ $payrollComponent->id }}">
                                <div>
                                    <p class="font-label-md text-on-surface">{{ $payrollComponent->name }}</p>
                                    <p class="text-body-sm text-on-surface-variant">{{ $payrollComponent->calculation_method->label() }}</p>
                                    @if ($payrollComponent->calculation_method === PayrollCalculationMethod::ManualMonthlyAmount)
                                        <p class="mt-1 text-body-sm text-primary">Dapat dikoreksi saat Fix Gaji</p>
                                    @endif
                                </div>
                                <div class="space-y-2">
                                    @switch($payrollComponent->calculation_method)
                                        @case(PayrollCalculationMethod::FixedMonthly)
                                            <x-money-input
                                                model="payrollInputs.{{ $payrollComponent->id }}.fixed_amount"
                                                :value="$payrollInputs[$payrollComponent->id]['fixed_amount'] ?? ''"
                                                label="NOMINAL (RP)"
                                                id="payroll-fixed-amount-{{ $payrollComponent->id }}"
                                            />
                                            @break
                                        @case(PayrollCalculationMethod::AttendanceQuantityXRate)
                                            <x-money-input
                                                model="payrollInputs.{{ $payrollComponent->id }}.rate"
                                                :value="$payrollInputs[$payrollComponent->id]['rate'] ?? ''"
                                                label="TARIF (RP)"
                                                id="payroll-rate-{{ $payrollComponent->id }}"
                                            />
                                            @break
                                        @case(PayrollCalculationMethod::ManualQuantityXRate)
                                            <x-money-input
                                                model="payrollInputs.{{ $payrollComponent->id }}.rate"
                                                :value="$payrollInputs[$payrollComponent->id]['rate'] ?? ''"
                                                label="TARIF (RP)"
                                                id="payroll-rate-{{ $payrollComponent->id }}"
                                            />
                                            @break
                                        @case(PayrollCalculationMethod::ManualMonthlyAmount)
                                            <x-money-input
                                                model="payrollInputs.{{ $payrollComponent->id }}.fixed_amount"
                                                :value="$payrollInputs[$payrollComponent->id]['fixed_amount'] ?? ''"
                                                label="NOMINAL (RP)"
                                                id="payroll-manual-amount-{{ $payrollComponent->id }}"
                                            />
                                            @break
                                    @endswitch
                                </div>
                            </div>
                        @endforeach
                    </div>
                </section>
            @endif
        @endforeach
    @endif

    @if ($inactivePayrollConfigurations->isNotEmpty())
        <section class="overflow-hidden rounded-xl border border-outline-variant bg-surface-container-low">
            <header class="border-b border-outline-variant px-4 py-3">
                <h3 class="font-label-lg text-on-surface">Komponen Nonaktif (Read-only)</h3>
                <p class="mt-0.5 text-body-sm text-on-surface-variant">Tarif dan nominal tersimpan tetap ditampilkan, tetapi komponen tidak dihitung sampai diaktifkan kembali.</p>
            </header>
            <div class="divide-y divide-outline-variant">
                @foreach ($inactivePayrollConfigurations as $configuration)
                    <div class="flex flex-col gap-1 px-4 py-3 sm:flex-row sm:items-center sm:justify-between">
                        <div>
                            <p class="font-label-md text-on-surface">{{ $configuration->payrollComponent->name }}</p>
                            <p class="text-body-sm text-on-surface-variant">{{ $configuration->payrollComponent->calculation_method->label() }}</p>
                        </div>
                        <p class="font-numeric-data text-body-md text-on-surface">
                            @if ($configuration->fixed_amount !== null)
                                Rp {{ number_format((float) $configuration->fixed_amount, 0, ',', '.') }}
                            @elseif ($configuration->rate !== null)
                                Rp {{ number_format((float) $configuration->rate, 0, ',', '.') }}
                            @else
                                —
                            @endif
                        </p>
                    </div>
                @endforeach
            </div>
        </section>
    @endif
</div>
