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
        foreach ($this->units() as $code => $definition) {
            SchoolUnit::query()->updateOrCreate(
                ['code' => $code],
                [
                    'name' => $definition['name'],
                    'sort_order' => $definition['sort_order'],
                ],
            );
        }
    }

    /** @return array<string, array{name: string, sort_order: int}> */
    private function units(): array
    {
        return [
            'YAYASAN' => ['name' => 'Yayasan', 'sort_order' => 1],
            'DIVISI' => ['name' => 'Divisi', 'sort_order' => 2],
            'TU' => ['name' => 'Tata Usaha', 'sort_order' => 3],
            'DAYCARE' => ['name' => 'Daycare', 'sort_order' => 4],
            'TK' => ['name' => 'TKIT Annur', 'sort_order' => 5],
            'SD' => ['name' => 'SDIT Annur', 'sort_order' => 6],
            'SMP' => ['name' => 'SMPIT Annur', 'sort_order' => 7],
            'SMA' => ['name' => 'SMAIT Annur', 'sort_order' => 8],
        ];
    }
}
