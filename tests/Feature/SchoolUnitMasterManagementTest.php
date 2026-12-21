<?php

use App\Enums\SchoolLevel;
use App\Livewire\SchoolUnitManagement;
use App\Models\Employee;
use App\Models\EmployeeUnit;
use App\Models\SchoolUnit;
use App\Models\User;
use Illuminate\Support\Facades\Date;
use Livewire\Livewire;

beforeEach(function () {
    Date::setTestNow('2026-11-18 08:00:00');
});

afterEach(function () {
    Date::setTestNow();
});

it('allows admin roles and blocks other actors from school unit master', function (string $actor, string $expected) {
    if ($actor === 'guest') {
        $this->get(route('school-units.index'))->assertRedirect(route('login'));

        return;
    }

    $user = User::factory()->create([
        'role' => $actor,
        'school_level' => $actor === User::ROLE_TU_UNIT ? SchoolLevel::SD : null,
    ]);

    if ($actor === User::ROLE_EMPLOYEE) {
        Employee::factory()->create([
            'user_id' => $user->id,
            'joined_at' => '2025-01-01',
            'is_active' => true,
        ]);
    }

    $response = $this->actingAs($user)->get(route('school-units.index'));

    match ($expected) {
        'ok' => $response->assertOk(),
        'tu' => $response->assertRedirect(route('tu.pending')),
        'employee' => $response->assertRedirect(route('employee.home')),
    };
})->with([
    'super admin' => [User::ROLE_SUPER_ADMIN, 'ok'],
    'admin' => [User::ROLE_ADMIN, 'ok'],
    'TU' => [User::ROLE_TU_UNIT, 'tu'],
    'employee' => [User::ROLE_EMPLOYEE, 'employee'],
    'guest' => ['guest', 'login'],
]);

it('creates and edits an uppercase school unit without touching assignment history', function () {
    $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);

    $component = Livewire::actingAs($admin)
        ->test(SchoolUnitManagement::class)
        ->call('openCreate')
        ->set('code', ' kantor ')
        ->set('name', 'Kantor Yayasan')
        ->call('save')
        ->assertHasNoErrors();

    $unit = SchoolUnit::query()->where('code', 'KANTOR')->firstOrFail();
    $assignment = EmployeeUnit::factory()->create(['school_unit_id' => $unit->id]);

    $component
        ->call('edit', $unit->id)
        ->set('code', 'PUSAT')
        ->set('name', 'Kantor Pusat')
        ->call('save')
        ->assertHasNoErrors();

    expect($unit->refresh())
        ->code->toBe('PUSAT')
        ->name->toBe('Kantor Pusat')
        ->and($assignment->refresh()->school_unit_id)->toBe($unit->id);
});

it('rejects a duplicate school unit code', function () {
    $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
    SchoolUnit::factory()->create(['code' => 'SD']);

    Livewire::actingAs($admin)
        ->test(SchoolUnitManagement::class)
        ->call('openCreate')
        ->set('code', 'sd')
        ->set('name', 'Duplikat')
        ->call('save')
        ->assertHasErrors(['code']);

    expect(SchoolUnit::query()->where('code', 'SD')->count())->toBe(1);
});

it('requires confirmation before deactivating and preserves history', function () {
    $unit = SchoolUnit::factory()->create(['is_active' => true]);
    $assignment = EmployeeUnit::factory()->create(['school_unit_id' => $unit->id]);

    $component = Livewire::actingAs(User::factory()->create(['role' => User::ROLE_ADMIN]))
        ->test(SchoolUnitManagement::class)
        ->call('requestToggleActive', $unit->id)
        ->assertSet('isStatusConfirmationOpen', true)
        ->assertSee('Nonaktifkan Unit Sekolah?');

    expect($unit->refresh()->is_active)->toBeTrue();

    $component
        ->call('confirmToggleActive')
        ->assertSet('isStatusConfirmationOpen', false)
        ->assertDispatched('annur-toast', message: 'Unit sekolah berhasil dinonaktifkan.', type: 'success');

    expect($unit->refresh()->is_active)->toBeFalse()
        ->and($assignment->fresh())->not->toBeNull()
        ->and(SchoolUnit::query()->whereKey($unit->id)->exists())->toBeTrue();
});

it('shows active employee count with search and pagination', function () {
    $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
    $unit = SchoolUnit::factory()->create(['code' => 'TARGET', 'name' => 'Unit Target']);
    $employee = Employee::factory()->create(['is_active' => true]);
    EmployeeUnit::factory()->create([
        'employee_id' => $employee->id,
        'school_unit_id' => $unit->id,
        'effective_from' => '2026-01-01',
        'effective_until' => null,
    ]);
    EmployeeUnit::factory()->create([
        'employee_id' => Employee::factory()->create(['is_active' => false])->id,
        'school_unit_id' => $unit->id,
        'effective_from' => '2026-01-01',
        'effective_until' => null,
    ]);
    SchoolUnit::factory()->count(11)->create();

    $component = Livewire::actingAs($admin)
        ->test(SchoolUnitManagement::class)
        ->set('search', 'TARGET')
        ->assertSee('Unit Target');

    $result = $component->viewData('units');
    expect($result->total())->toBe(1)
        ->and($result->first()->active_employees_count)->toBe(1);

    expect(Livewire::actingAs($admin)->test(SchoolUnitManagement::class)->viewData('units')->perPage())->toBe(10);
});

it('orders school units newest first and numbers rows across pages', function () {
    $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
    $firstNewest = SchoolUnit::factory()->create([
        'code' => 'NEW-LOW',
        'created_at' => '2026-11-18 07:00:00',
    ]);
    $secondNewest = SchoolUnit::factory()->create([
        'code' => 'NEW-HIGH',
        'created_at' => '2026-11-18 07:00:00',
    ]);
    SchoolUnit::factory()->count(8)->create(['created_at' => '2026-11-17 07:00:00']);
    $oldest = SchoolUnit::factory()->create([
        'code' => 'OLD-HIGHEST-ID',
        'created_at' => '2026-11-16 07:00:00',
    ]);

    $component = Livewire::actingAs($admin)->test(SchoolUnitManagement::class);
    $firstPage = $component->viewData('units');

    expect($firstPage->pluck('id')->take(2)->all())->toBe([$secondNewest->id, $firstNewest->id])
        ->and($firstPage->pluck('id'))->not->toContain($oldest->id)
        ->and($component->html())->toMatch('/data-testid="school-unit-row-number-'.$secondNewest->id.'"[^>]*>1<\/td>/');

    $component->call('gotoPage', 2);

    expect($component->viewData('units')->first()->id)->toBe($oldest->id)
        ->and($component->viewData('units')->firstItem())->toBe(11)
        ->and($component->html())->toMatch('/data-testid="school-unit-row-number-'.$oldest->id.'"[^>]*>11<\/td>/');

    $component
        ->set('search', 'unit-that-does-not-exist')
        ->assertSee('Tidak ada unit sekolah ditemukan.');
});

it('rejects manipulated school unit actions for unauthorized users', function () {
    $unit = SchoolUnit::factory()->create();
    $tu = User::factory()->create(['role' => User::ROLE_TU_UNIT, 'school_level' => SchoolLevel::SD]);

    Livewire::actingAs($tu)
        ->test(SchoolUnitManagement::class)
        ->assertForbidden();

    expect($unit->refresh()->is_active)->toBeTrue();
});
