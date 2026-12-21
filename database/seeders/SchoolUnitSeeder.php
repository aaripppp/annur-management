<?php

namespace Database\Seeders;

use App\Models\SchoolUnit;
use Illuminate\Database\Seeder;

class SchoolUnitSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        foreach ($this->units() as $code => $name) {
            SchoolUnit::query()->updateOrCreate(
                ['code' => $code],
                ['name' => $name],
            );
        }
    }

    /** @return array<string, string> */
    private function units(): array
    {
        return [
            'TK' => 'TK',
            'SD' => 'SD',
            'SMP' => 'SMP',
            'SMA' => 'SMA',
            'YAYASAN' => 'Yayasan',
            'DAYCARE' => 'Daycare',
        ];
    }
}
