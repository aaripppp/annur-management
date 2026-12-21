<?php

use App\Models\SchoolUnit;
use Database\Seeders\SchoolUnitSeeder;

it('seeds the six initial school units idempotently', function () {
    $this->seed(SchoolUnitSeeder::class);
    $this->seed(SchoolUnitSeeder::class);

    expect(SchoolUnit::query()->count())->toBe(6)
        ->and(SchoolUnit::query()->orderBy('code')->pluck('name', 'code')->all())->toBe([
            'DAYCARE' => 'Daycare',
            'SD' => 'SD',
            'SMA' => 'SMA',
            'SMP' => 'SMP',
            'TK' => 'TK',
            'YAYASAN' => 'Yayasan',
        ]);
});

it('does not delete custom units or reactivate an existing unit', function () {
    $custom = SchoolUnit::factory()->create([
        'code' => 'KANTOR',
        'name' => 'Kantor Pusat',
        'is_active' => true,
    ]);
    $inactive = SchoolUnit::factory()->create([
        'code' => 'TK',
        'name' => 'Nama Lama',
        'is_active' => false,
    ]);

    $this->seed(SchoolUnitSeeder::class);

    expect($custom->fresh())->not->toBeNull()
        ->and($inactive->fresh()->name)->toBe('TK')
        ->and($inactive->fresh()->is_active)->toBeFalse()
        ->and(SchoolUnit::query()->count())->toBe(7);
});
