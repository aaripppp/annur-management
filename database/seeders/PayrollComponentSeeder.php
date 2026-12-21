<?php

namespace Database\Seeders;

use App\Enums\PayrollCalculationMethod;
use App\Enums\PayrollComponentType;
use App\Models\PayrollComponent;
use Illuminate\Database\Seeder;

/**
 * Seeds the standard ANNUR payroll components from the salary slip.
 *
 * This seeder only fills `payroll_components`. It creates NO employee
 * payroll configurations, NO rates, NO amounts, and NO payroll transactions.
 *
 * It is idempotent: components are matched by `code` and existing rows are
 * never overwritten. Run it explicitly:
 *
 *   php artisan db:seed --class=PayrollComponentSeeder
 */
class PayrollComponentSeeder extends Seeder
{
    public function run(): void
    {
        $created = 0;
        $existing = 0;
        $conflicts = [];

        foreach ($this->components() as $index => $definition) {
            $component = PayrollComponent::query()->firstOrCreate(
                ['code' => $definition['code']],
                [
                    'name' => $definition['name'],
                    'type' => $definition['type'],
                    'calculation_method' => $definition['calculation_method'],
                    'tu_can_input_quantity' => $definition['tu_can_input_quantity'],
                    'sort_order' => $index + 1,
                    'is_active' => true,
                ],
            );

            if ($component->wasRecentlyCreated) {
                $created++;

                continue;
            }

            $existing++;
            $conflicts = array_merge(
                $conflicts,
                $this->describeConflicts($component, $definition, $index + 1),
            );
        }

        $conflicts = array_merge($conflicts, $this->nameConflicts());

        $this->report($created, $existing, $conflicts);
    }

    /**
     * @return list<array{code:string,name:string,type:PayrollComponentType,calculation_method:PayrollCalculationMethod,tu_can_input_quantity:bool}>
     */
    private function components(): array
    {
        return [
            // Pendapatan (sort_order 1-20).
            ['code' => 'GAJI_POKOK', 'name' => 'Gaji Pokok', 'type' => PayrollComponentType::Earning, 'calculation_method' => PayrollCalculationMethod::FixedMonthly, 'tu_can_input_quantity' => false],
            ['code' => 'TUNJANGAN_JABATAN', 'name' => 'Tunjangan Jabatan', 'type' => PayrollComponentType::Earning, 'calculation_method' => PayrollCalculationMethod::FixedMonthly, 'tu_can_input_quantity' => false],
            ['code' => 'TUNJANGAN_MASA_KERJA', 'name' => 'Tunjangan Masa Kerja', 'type' => PayrollComponentType::Earning, 'calculation_method' => PayrollCalculationMethod::FixedMonthly, 'tu_can_input_quantity' => false],
            ['code' => 'TUNJANGAN_WALI_KELAS', 'name' => 'Tunjangan Wali Kelas', 'type' => PayrollComponentType::Earning, 'calculation_method' => PayrollCalculationMethod::FixedMonthly, 'tu_can_input_quantity' => false],
            ['code' => 'TUNJANGAN_KOORDINATOR', 'name' => 'Tunjangan Koordinator', 'type' => PayrollComponentType::Earning, 'calculation_method' => PayrollCalculationMethod::FixedMonthly, 'tu_can_input_quantity' => false],
            ['code' => 'TUNJANGAN_TATAP_MUKA', 'name' => 'Tunjangan Tatap Muka', 'type' => PayrollComponentType::Earning, 'calculation_method' => PayrollCalculationMethod::FixedMonthly, 'tu_can_input_quantity' => false],
            ['code' => 'TUNJANGAN_TATAP_MUKA_PENGGANTI', 'name' => 'Tunjangan Tatap Muka Pengganti', 'type' => PayrollComponentType::Earning, 'calculation_method' => PayrollCalculationMethod::ManualQuantityXRate, 'tu_can_input_quantity' => true],
            ['code' => 'TUNJANGAN_KELUARGA', 'name' => 'Tunjangan Keluarga', 'type' => PayrollComponentType::Earning, 'calculation_method' => PayrollCalculationMethod::FixedMonthly, 'tu_can_input_quantity' => false],
            ['code' => 'TRANSPORT_01', 'name' => 'Transport 01', 'type' => PayrollComponentType::Earning, 'calculation_method' => PayrollCalculationMethod::AttendanceQuantityXRate, 'tu_can_input_quantity' => true],
            ['code' => 'TRANSPORT_02', 'name' => 'Transport 02', 'type' => PayrollComponentType::Earning, 'calculation_method' => PayrollCalculationMethod::ManualQuantityXRate, 'tu_can_input_quantity' => true],
            ['code' => 'TUNJANGAN_MAKAN', 'name' => 'Tunjangan Makan', 'type' => PayrollComponentType::Earning, 'calculation_method' => PayrollCalculationMethod::ManualQuantityXRate, 'tu_can_input_quantity' => true],
            ['code' => 'OVERTIME', 'name' => 'Over Time', 'type' => PayrollComponentType::Earning, 'calculation_method' => PayrollCalculationMethod::ManualQuantityXRate, 'tu_can_input_quantity' => true],
            ['code' => 'INSENTIF_PRAMUKA', 'name' => 'Insentif Pramuka', 'type' => PayrollComponentType::Earning, 'calculation_method' => PayrollCalculationMethod::ManualQuantityXRate, 'tu_can_input_quantity' => true],
            ['code' => 'TUNJANGAN_LAIN', 'name' => 'Tunjangan Lain', 'type' => PayrollComponentType::Earning, 'calculation_method' => PayrollCalculationMethod::FixedMonthly, 'tu_can_input_quantity' => false],
            ['code' => 'INSENTIF_EKSKUL', 'name' => 'Insentif Ekskul', 'type' => PayrollComponentType::Earning, 'calculation_method' => PayrollCalculationMethod::ManualQuantityXRate, 'tu_can_input_quantity' => true],
            ['code' => 'INSENTIF_BIMBEL_PROYEK', 'name' => 'Insentif Bimbel/Proyek', 'type' => PayrollComponentType::Earning, 'calculation_method' => PayrollCalculationMethod::ManualQuantityXRate, 'tu_can_input_quantity' => true],
            ['code' => 'BPJS_KESEHATAN', 'name' => 'BPJS Kesehatan', 'type' => PayrollComponentType::Earning, 'calculation_method' => PayrollCalculationMethod::ManualQuantityXRate, 'tu_can_input_quantity' => false],
            ['code' => 'INSENTIF_PENGURUS_PRAMUKA', 'name' => 'Insentif Pengurus Pramuka', 'type' => PayrollComponentType::Earning, 'calculation_method' => PayrollCalculationMethod::FixedMonthly, 'tu_can_input_quantity' => false],
            ['code' => 'INSENTIF_PENGURUS_EKSKUL', 'name' => 'Insentif Pengurus Ekskul', 'type' => PayrollComponentType::Earning, 'calculation_method' => PayrollCalculationMethod::FixedMonthly, 'tu_can_input_quantity' => false],
            ['code' => 'INSENTIF_PENGURUS_BIMBEL_PROYEK', 'name' => 'Insentif Pengurus Bimbel/Proyek', 'type' => PayrollComponentType::Earning, 'calculation_method' => PayrollCalculationMethod::FixedMonthly, 'tu_can_input_quantity' => false],

            // Potongan (sort_order 21-30).
            ['code' => 'JHT', 'name' => 'Jaminan Hari Tua (JHT)', 'type' => PayrollComponentType::Deduction, 'calculation_method' => PayrollCalculationMethod::ManualMonthlyAmount, 'tu_can_input_quantity' => false],
            ['code' => 'PAJAK_PPH21', 'name' => 'Pajak PPh 21', 'type' => PayrollComponentType::Deduction, 'calculation_method' => PayrollCalculationMethod::ManualMonthlyAmount, 'tu_can_input_quantity' => false],
            ['code' => 'ANGSURAN_PINJAMAN_YAYASAN', 'name' => 'Angsuran Pinjaman Yayasan', 'type' => PayrollComponentType::Deduction, 'calculation_method' => PayrollCalculationMethod::ManualMonthlyAmount, 'tu_can_input_quantity' => false],
            ['code' => 'ANGSURAN_PINJAMAN_KOPERASI', 'name' => 'Angsuran Pinjaman Koperasi', 'type' => PayrollComponentType::Deduction, 'calculation_method' => PayrollCalculationMethod::ManualMonthlyAmount, 'tu_can_input_quantity' => false],
            ['code' => 'DEPOSIT_ANNUR_MART', 'name' => 'Deposit ANNUR MART', 'type' => PayrollComponentType::Deduction, 'calculation_method' => PayrollCalculationMethod::FixedMonthly, 'tu_can_input_quantity' => false],
            ['code' => 'IURAN_WAJIB_KOPERASI', 'name' => 'Iuran Wajib Koperasi', 'type' => PayrollComponentType::Deduction, 'calculation_method' => PayrollCalculationMethod::FixedMonthly, 'tu_can_input_quantity' => false],
            ['code' => 'IURAN_SUKARELA_KOPERASI', 'name' => 'Iuran Sukarela Koperasi', 'type' => PayrollComponentType::Deduction, 'calculation_method' => PayrollCalculationMethod::FixedMonthly, 'tu_can_input_quantity' => false],
            ['code' => 'POTONGAN_UANG_MAKAN', 'name' => 'Potongan Uang Makan', 'type' => PayrollComponentType::Deduction, 'calculation_method' => PayrollCalculationMethod::ManualMonthlyAmount, 'tu_can_input_quantity' => false],
            ['code' => 'POTONGAN_LAIN_LAIN', 'name' => 'Potongan Lain-lain', 'type' => PayrollComponentType::Deduction, 'calculation_method' => PayrollCalculationMethod::ManualMonthlyAmount, 'tu_can_input_quantity' => false],
            ['code' => 'POTONGAN_PENGGANTI', 'name' => 'Potongan Pengganti', 'type' => PayrollComponentType::Deduction, 'calculation_method' => PayrollCalculationMethod::ManualMonthlyAmount, 'tu_can_input_quantity' => false],
        ];
    }

    /**
     * @param  array{code:string,name:string,type:PayrollComponentType,calculation_method:PayrollCalculationMethod,tu_can_input_quantity:bool}  $definition
     * @return list<string>
     */
    private function describeConflicts(PayrollComponent $component, array $definition, int $sortOrder): array
    {
        $conflicts = [];
        $differences = [];

        if ($component->name !== $definition['name']) {
            $differences[] = 'nama "'.$component->name.'" (seeder: "'.$definition['name'].'")';
        }

        if ($component->type !== $definition['type']) {
            $differences[] = 'jenis "'.$component->type->value.'" (seeder: "'.$definition['type']->value.'")';
        }

        if ($component->calculation_method !== $definition['calculation_method']) {
            $differences[] = 'metode "'.$component->calculation_method->value.'" (seeder: "'.$definition['calculation_method']->value.'")';
        }

        if ($component->tu_can_input_quantity !== $definition['tu_can_input_quantity']) {
            $differences[] = 'izin TU "'.($component->tu_can_input_quantity ? 'true' : 'false').'" (seeder: "'.($definition['tu_can_input_quantity'] ? 'true' : 'false').'")';
        }

        if ($component->sort_order !== $sortOrder) {
            $differences[] = 'sort_order '.$component->sort_order.' (seeder: '.$sortOrder.')';
        }

        if ($component->is_active !== true) {
            $differences[] = 'status nonaktif (seeder: aktif)';
        }

        if ($differences !== []) {
            $conflicts[] = 'Kode '.$definition['code'].' sudah ada dengan perbedaan: '.implode(', ', $differences).'. Data existing dibiarkan tanpa perubahan.';
        }

        return $conflicts;
    }

    /** @return list<string> */
    private function nameConflicts(): array
    {
        $conflicts = [];
        $seededCodes = array_column($this->components(), 'code');

        foreach ($this->components() as $definition) {
            $sameName = PayrollComponent::query()
                ->where('name', $definition['name'])
                ->whereNotIn('code', $seededCodes)
                ->get(['id', 'code', 'name']);

            foreach ($sameName as $component) {
                $conflicts[] = 'Nama "'.$definition['name'].'" sudah dipakai kode '.$component->code.' (seeder: '.$definition['code'].'). Tidak ada data yang diubah atau dihapus.';
            }
        }

        return $conflicts;
    }

    /**
     * @param  list<string>  $conflicts
     */
    private function report(int $created, int $existing, array $conflicts): void
    {
        if ($this->command === null) {
            return;
        }

        $this->command->info('PayrollComponentSeeder selesai: '.$created.' komponen baru, '.$existing.' komponen sudah tersedia.');

        foreach ($conflicts as $conflict) {
            $this->command->warn($conflict);
        }
    }
}
