<?php

use App\Enums\PayrollCalculationMethod;
use App\Enums\PayrollComponentType;
use App\Models\EmployeePayrollComponent;
use App\Models\PayrollComponent;
use Database\Seeders\PayrollComponentSeeder;

it('seeds the standard annur payroll components without employee configurations', function () {
    $this->seed(PayrollComponentSeeder::class);

    expect(PayrollComponent::query()->count())->toBe(30)
        ->and(PayrollComponent::query()->where('type', PayrollComponentType::Earning)->count())->toBe(20)
        ->and(PayrollComponent::query()->where('type', PayrollComponentType::Deduction)->count())->toBe(10)
        ->and(PayrollComponent::query()->where('is_active', true)->count())->toBe(30)
        ->and(EmployeePayrollComponent::query()->count())->toBe(0);

    $first = PayrollComponent::query()->where('code', 'GAJI_POKOK')->firstOrFail();
    $seventh = PayrollComponent::query()->where('code', 'TUNJANGAN_TATAP_MUKA_PENGGANTI')->firstOrFail();
    $mealAllowance = PayrollComponent::query()->where('code', 'TUNJANGAN_MAKAN')->firstOrFail();
    $seventeenth = PayrollComponent::query()->where('code', 'BPJS_KESEHATAN')->firstOrFail();
    $twentyFirst = PayrollComponent::query()->where('code', 'JHT')->firstOrFail();
    $thirtieth = PayrollComponent::query()->where('code', 'POTONGAN_PENGGANTI')->firstOrFail();

    expect($first)
        ->name->toBe('Gaji Pokok')
        ->type->toBe(PayrollComponentType::Earning)
        ->calculation_method->toBe(PayrollCalculationMethod::FixedMonthly)
        ->tu_can_input_quantity->toBeFalse()
        ->sort_order->toBe(1)
        ->and($seventh->calculation_method)->toBe(PayrollCalculationMethod::ManualQuantityXRate)
        ->and($seventh->tu_can_input_quantity)->toBeTrue()
        ->and($seventeenth->calculation_method)->toBe(PayrollCalculationMethod::ManualQuantityXRate)
        ->and($seventeenth->tu_can_input_quantity)->toBeFalse()
        ->and($mealAllowance->calculation_method)->toBe(PayrollCalculationMethod::ManualQuantityXRate)
        ->and(PayrollComponent::query()->where('calculation_method', PayrollCalculationMethod::AttendanceQuantityXRate)->pluck('code')->all())->toBe(['TRANSPORT_01'])
        ->and($twentyFirst->type)->toBe(PayrollComponentType::Deduction)
        ->and($twentyFirst->calculation_method)->toBe(PayrollCalculationMethod::ManualMonthlyAmount)
        ->and($twentyFirst->sort_order)->toBe(21)
        ->and($thirtieth->sort_order)->toBe(30)
        ->and(PayrollComponent::query()->orderBy('sort_order')->pluck('code')->all())->toBe([
            'GAJI_POKOK',
            'TUNJANGAN_JABATAN',
            'TUNJANGAN_MASA_KERJA',
            'TUNJANGAN_WALI_KELAS',
            'TUNJANGAN_KOORDINATOR',
            'TUNJANGAN_TATAP_MUKA',
            'TUNJANGAN_TATAP_MUKA_PENGGANTI',
            'TUNJANGAN_KELUARGA',
            'TRANSPORT_01',
            'TRANSPORT_02',
            'TUNJANGAN_MAKAN',
            'OVERTIME',
            'INSENTIF_PRAMUKA',
            'TUNJANGAN_LAIN',
            'INSENTIF_EKSKUL',
            'INSENTIF_BIMBEL_PROYEK',
            'BPJS_KESEHATAN',
            'INSENTIF_PENGURUS_PRAMUKA',
            'INSENTIF_PENGURUS_EKSKUL',
            'INSENTIF_PENGURUS_BIMBEL_PROYEK',
            'JHT',
            'PAJAK_PPH21',
            'ANGSURAN_PINJAMAN_YAYASAN',
            'ANGSURAN_PINJAMAN_KOPERASI',
            'DEPOSIT_ANNUR_MART',
            'IURAN_WAJIB_KOPERASI',
            'IURAN_SUKARELA_KOPERASI',
            'POTONGAN_UANG_MAKAN',
            'POTONGAN_LAIN_LAIN',
            'POTONGAN_PENGGANTI',
        ]);
});

it('is idempotent and never overwrites existing components', function () {
    $this->seed(PayrollComponentSeeder::class);

    $existing = PayrollComponent::query()->where('code', 'GAJI_POKOK')->firstOrFail();
    $existing->update([
        'name' => 'Gaji Pokok Kustom',
        'is_active' => false,
        'sort_order' => 99,
    ]);

    $dummy = PayrollComponent::factory()->create([
        'code' => 'KOMPONEN_DUMMY',
        'name' => 'Komponen Dummy User',
    ]);

    $this->seed(PayrollComponentSeeder::class);

    expect(PayrollComponent::query()->count())->toBe(31)
        ->and(PayrollComponent::query()->where('code', 'GAJI_POKOK')->count())->toBe(1)
        ->and(PayrollComponent::query()->where('code', 'KOMPONEN_DUMMY')->exists())->toBeTrue();

    $untouched = PayrollComponent::query()->where('code', 'GAJI_POKOK')->firstOrFail();

    expect($untouched)
        ->name->toBe('Gaji Pokok Kustom')
        ->is_active->toBeFalse()
        ->sort_order->toBe(99)
        ->and($dummy->refresh()->name)->toBe('Komponen Dummy User');
});
