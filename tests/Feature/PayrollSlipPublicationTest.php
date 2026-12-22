<?php

use App\Enums\PayrollPaymentStatus;
use App\Enums\PayrollStatus;
use App\Enums\SchoolLevel;
use App\Livewire\MonthlyPayrollManagement;
use App\Models\Employee;
use App\Models\Payroll;
use App\Models\PayrollItem;
use App\Models\SchoolUnit;
use App\Models\User;
use App\Services\PayrollSlipPublicationService;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

beforeEach(function () {
    config(['app.timezone' => 'Asia/Jakarta']);
    CarbonImmutable::setTestNow('2026-12-16 08:00:00 Asia/Jakarta');
});

afterEach(function () {
    CarbonImmutable::setTestNow();
});

function pspUser(string $role = User::ROLE_SUPER_ADMIN, array $overrides = []): User
{
    return User::factory()->create(array_merge([
        'role' => $role,
        'is_active' => true,
    ], $overrides));
}

function pspPayroll(SchoolUnit $unit, array $overrides = []): Payroll
{
    $employee = Employee::factory()->create([
        'joined_at' => '2025-01-01',
        'ended_at' => null,
        'is_active' => true,
    ]);

    return Payroll::factory()->create(array_merge([
        'employee_id' => $employee->id,
        'period_year' => 2026,
        'period_month' => 12,
        'period_start_date' => '2026-11-26',
        'period_end_date' => '2026-12-25',
        'employee_number' => $employee->employee_number,
        'employee_name' => $employee->name,
        'position' => $employee->position,
        'primary_unit_id' => $unit->id,
        'primary_unit_code' => $unit->code,
        'primary_unit_name' => $unit->name,
        'status' => PayrollStatus::Final,
        'payment_status' => PayrollPaymentStatus::Unpaid,
        'total_earnings' => '100000.00',
        'total_deductions' => '25000.00',
        'net_amount' => '75000.00',
        'finalized_at' => '2026-12-15 08:00:00',
        'published_at' => null,
        'published_by' => null,
    ], $overrides));
}

it('publishes individual and mass final payrolls regardless of payment or zero nominal', function () {
    $actor = pspUser(User::ROLE_ADMIN_PAYROLL);
    $unit = SchoolUnit::factory()->create();
    $unpaid = pspPayroll($unit);
    $paid = pspPayroll($unit, [
        'payment_status' => PayrollPaymentStatus::Paid,
        'paid_at' => '2026-12-16 07:00:00',
        'paid_by' => $actor->id,
    ]);
    $zero = pspPayroll($unit, [
        'total_earnings' => '0.00',
        'total_deductions' => '0.00',
        'net_amount' => '0.00',
    ]);
    $item = PayrollItem::factory()->create(['payroll_id' => $unpaid->id, 'amount' => '100000.00']);
    $unpaid->refresh();
    $item->refresh();
    $payrollBefore = Arr::except($unpaid->getRawOriginal(), ['published_at', 'published_by', 'updated_at']);
    $itemBefore = $item->getRawOriginal();
    $service = app(PayrollSlipPublicationService::class);

    $preview = $service->preview($actor, [$unpaid->id, (string) $paid->id, $zero->id, $unpaid->id]);
    $result = $service->publish($actor, [$unpaid->id, $paid->id, $zero->id], $preview['versions']);

    expect($preview['selected_count'])->toBe(3)
        ->and($preview['eligible_count'])->toBe(3)
        ->and($result['published_count'])->toBe(3)
        ->and($result['failed_count'])->toBe(0);

    foreach ([$unpaid, $paid, $zero] as $payroll) {
        $payroll->refresh();
        expect($payroll->published_at?->format('Y-m-d H:i:s'))->toBe('2026-12-16 08:00:00')
            ->and($payroll->published_by)->toBe($actor->id);
    }

    expect($unpaid->status)->toBe(PayrollStatus::Final)
        ->and($unpaid->payment_status)->toBe(PayrollPaymentStatus::Unpaid)
        ->and($paid->payment_status)->toBe(PayrollPaymentStatus::Paid)
        ->and($zero->net_amount)->toBe('0.00')
        ->and(Arr::except($unpaid->getRawOriginal(), ['published_at', 'published_by', 'updated_at']))->toBe($payrollBefore)
        ->and($item->fresh()->getRawOriginal())->toBe($itemBefore);
});

it('publishes a finalized cash payroll without requiring a bank snapshot', function () {
    $actor = pspUser(User::ROLE_ADMIN_PAYROLL);
    $unit = SchoolUnit::factory()->create();
    $cashPayroll = pspPayroll($unit, [
        'finalized_by' => $actor->id,
        'bank_name' => null,
        'bank_account_number' => null,
        'bank_account_holder_name' => null,
        'bank_snapshot_at' => null,
    ]);
    $service = app(PayrollSlipPublicationService::class);
    $preview = $service->preview($actor, [$cashPayroll->id]);
    $result = $service->publish($actor, [$cashPayroll->id], $preview['versions']);

    expect($preview['eligible_count'])->toBe(1)
        ->and($result['published_count'])->toBe(1)
        ->and($cashPayroll->fresh()->published_at)->not->toBeNull()
        ->and($cashPayroll->fresh()->bank_snapshot_at)->toBeNull();
});

it('supports partial eligibility and reports draft, missing, published, and inconsistent rows', function () {
    $actor = pspUser();
    $publisher = pspUser();
    $unit = SchoolUnit::factory()->create();
    $eligible = pspPayroll($unit);
    $draft = pspPayroll($unit, ['status' => PayrollStatus::Draft]);
    $publishedAt = CarbonImmutable::parse('2026-12-15 09:00:00', 'Asia/Jakarta');
    $published = pspPayroll($unit, ['published_at' => $publishedAt, 'published_by' => $publisher->id]);
    $inconsistent = pspPayroll($unit, ['published_at' => null, 'published_by' => $publisher->id]);
    $missingId = 999999;
    $service = app(PayrollSlipPublicationService::class);
    $ids = [$eligible->id, $draft->id, $published->id, $inconsistent->id, $missingId];

    $preview = $service->preview($actor, $ids);
    $result = $service->publish($actor, $ids, $preview['versions']);

    expect($preview['eligible_count'])->toBe(1)
        ->and($preview['ineligible_count'])->toBe(4)
        ->and($result['published_count'])->toBe(1)
        ->and($result['failed_count'])->toBe(4)
        ->and(collect($result['failed_rows'])->pluck('reason'))->toContain(
            'Hanya payroll berstatus Final yang dapat diterbitkan.',
            'Slip gaji sudah diterbitkan.',
            'Status publikasi payroll tidak konsisten. Periksa data payroll sebelum melanjutkan.',
            'Payroll tidak tersedia.',
        )
        ->and($draft->fresh()->published_at)->toBeNull()
        ->and($published->fresh()->published_at?->equalTo($publishedAt))->toBeTrue()
        ->and($published->fresh()->published_by)->toBe($publisher->id)
        ->and($eligible->fresh()->published_by)->toBe($actor->id);
});

it('keeps publication valid after its actor is deleted and never republishes it', function () {
    $actor = pspUser();
    $publisher = pspUser();
    $unit = SchoolUnit::factory()->create();
    $publishedAt = CarbonImmutable::parse('2026-12-15 09:00:00', 'Asia/Jakarta');
    $payroll = pspPayroll($unit, ['published_at' => $publishedAt, 'published_by' => $publisher->id]);
    $publisher->delete();
    $payroll->refresh();
    $service = app(PayrollSlipPublicationService::class);

    $preview = $service->preview($actor, [$payroll->id]);
    $result = $service->publish($actor, [$payroll->id], []);

    expect($payroll->published_by)->toBeNull()
        ->and($preview['eligible_count'])->toBe(0)
        ->and($preview['ineligible_rows'][0]['reason'])->toBe('Slip gaji sudah diterbitkan.')
        ->and($result['published_count'])->toBe(0)
        ->and($payroll->fresh()->published_at?->equalTo($publishedAt))->toBeTrue();
});

it('is idempotent for duplicate requests and rejects stale confirmation', function () {
    $actor = pspUser();
    $unit = SchoolUnit::factory()->create();
    $duplicate = pspPayroll($unit);
    $stale = pspPayroll($unit);
    $service = app(PayrollSlipPublicationService::class);
    $duplicatePreview = $service->preview($actor, [$duplicate->id]);

    $first = $service->publish($actor, [$duplicate->id], $duplicatePreview['versions']);
    $publishedAt = $duplicate->fresh()->published_at;
    $second = $service->publish($actor, [$duplicate->id], $duplicatePreview['versions']);

    $stalePreview = $service->preview($actor, [$stale->id]);
    $stale->update(['employee_name' => 'Snapshot berubah setelah konfirmasi']);
    $staleResult = $service->publish($actor, [$stale->id], $stalePreview['versions']);

    expect($first['published_count'])->toBe(1)
        ->and($second['published_count'])->toBe(0)
        ->and($second['failed_rows'][0]['reason'])->toBe('Slip gaji sudah diterbitkan.')
        ->and($duplicate->fresh()->published_at?->equalTo($publishedAt))->toBeTrue()
        ->and($staleResult['published_count'])->toBe(0)
        ->and($staleResult['failed_rows'][0]['reason'])->toBe('Data payroll berubah setelah konfirmasi. Periksa kembali sebelum menerbitkan slip.')
        ->and($stale->fresh()->published_at)->toBeNull();
});

it('authorizes only active super admins and payroll admins', function () {
    $superAdmin = pspUser();
    $payrollAdmin = pspUser(User::ROLE_ADMIN_PAYROLL);
    $unit = SchoolUnit::factory()->create();
    $payroll = pspPayroll($unit);
    $service = app(PayrollSlipPublicationService::class);

    expect($service->preview($superAdmin, [$payroll->id])['eligible_count'])->toBe(1)
        ->and($service->preview($payrollAdmin, [$payroll->id])['eligible_count'])->toBe(1);

    foreach ([User::ROLE_TU_UNIT, User::ROLE_ADMIN, User::ROLE_ADMIN_KEPEGAWAIAN, User::ROLE_EMPLOYEE] as $role) {
        $actor = pspUser($role, $role === User::ROLE_TU_UNIT ? ['school_level' => SchoolLevel::SD] : []);
        expect(fn () => $service->preview($actor, [$payroll->id]))->toThrow(AuthorizationException::class)
            ->and(fn () => $service->publish($actor, [$payroll->id], []))->toThrow(AuthorizationException::class);
    }

    $inactive = pspUser(User::ROLE_ADMIN_PAYROLL, ['is_active' => false]);
    expect(fn () => $service->preview($inactive, [$payroll->id]))->toThrow(AuthorizationException::class);
});

it('rolls back the entire publication chunk when its bulk update fails', function () {
    $actor = pspUser();
    $unit = SchoolUnit::factory()->create();
    $first = pspPayroll($unit);
    $second = pspPayroll($unit);
    $service = app(PayrollSlipPublicationService::class);
    $preview = $service->preview($actor, [$first->id, $second->id]);
    $actor->delete();

    expect(fn () => $service->publish($actor, [$first->id, $second->id], $preview['versions']))
        ->toThrow(QueryException::class);

    expect($first->fresh()->published_at)->toBeNull()
        ->and($first->fresh()->published_by)->toBeNull()
        ->and($second->fresh()->published_at)->toBeNull()
        ->and($second->fresh()->published_by)->toBeNull();
});

it('uses constant publication queries per chunk for one, ten, and one hundred payrolls', function (int $count) {
    $actor = pspUser();
    $unit = SchoolUnit::factory()->create();
    $payrolls = collect(range(1, $count))->map(fn (): Payroll => pspPayroll($unit));
    $ids = $payrolls->pluck('id')->map(fn (mixed $id): int => (int) $id)->all();
    $service = app(PayrollSlipPublicationService::class);

    DB::flushQueryLog();
    DB::enableQueryLog();
    $preview = $service->preview($actor, $ids);
    $previewQueries = DB::getQueryLog();
    DB::flushQueryLog();
    $result = $service->publish($actor, $ids, $preview['versions']);
    $publishQueries = DB::getQueryLog();
    DB::disableQueryLog();

    $previewSelects = collect($previewQueries)->filter(fn (array $query): bool => str_starts_with(strtolower(ltrim($query['query'])), 'select'));
    $publishSelects = collect($publishQueries)->filter(fn (array $query): bool => str_starts_with(strtolower(ltrim($query['query'])), 'select'));
    $publishUpdates = collect($publishQueries)->filter(fn (array $query): bool => str_starts_with(strtolower(ltrim($query['query'])), 'update'));

    expect($preview['eligible_count'])->toBe($count)
        ->and($result['published_count'])->toBe($count)
        ->and($previewSelects)->toHaveCount(1)
        ->and($publishSelects)->toHaveCount(1)
        ->and($publishUpdates)->toHaveCount(1)
        ->and(collect([...$previewQueries, ...$publishQueries])->pluck('query')->implode(' '))->not->toContain('payroll_items');
})->with([1, 10, 100]);

it('previews and publishes from frozen Livewire selection while cancel preserves canonical checkboxes', function () {
    $actor = pspUser(User::ROLE_ADMIN_PAYROLL);
    $unit = SchoolUnit::factory()->create();
    $first = pspPayroll($unit);
    $second = pspPayroll($unit, ['payment_status' => PayrollPaymentStatus::Paid]);
    $draft = pspPayroll($unit, ['status' => PayrollStatus::Draft]);

    $component = Livewire::actingAs($actor)
        ->test(MonthlyPayrollManagement::class)
        ->call('setPayrollSelection', $first->id, true)
        ->call('setPayrollSelection', $draft->id, true)
        ->call('openSlipPublicationConfirmation')
        ->assertSet('isSlipPublicationConfirmationOpen', true)
        ->assertSet('slipPublicationPreview.selected_count', 2)
        ->assertSet('slipPublicationPreview.eligible_count', 1)
        ->assertSet('slipPublicationPreview.ineligible_count', 1)
        ->assertSee('Terbitkan Slip Gaji')
        ->assertSee('Hanya payroll berstatus Final yang dapat diterbitkan.')
        ->call('closeSlipPublicationConfirmation')
        ->assertSet('selectedPayrollIds', [$first->id, $draft->id])
        ->assertSet('isSlipPublicationConfirmationOpen', false);

    $component->call('setPayrollSelection', $draft->id, false)
        ->call('openSlipPublicationConfirmation')
        ->assertSet('frozenSlipPublicationIds', [$first->id])
        ->call('setPayrollSelection', $first->id, false)
        ->call('setPayrollSelection', $second->id, true)
        ->call('publishSelectedSlips')
        ->assertHasNoErrors()
        ->assertSet('selectedPayrollIds', [])
        ->assertSet('allFilteredSelected', false)
        ->assertSet('slipPublicationResult.published_count', 1)
        ->assertSee('Penerbitan Slip Gaji Selesai')
        ->assertSeeHtml('data-testid="payroll-publication-status-'.$first->id.'"');

    expect($first->fresh()->published_by)->toBe($actor->id)
        ->and($second->fresh()->published_at)->toBeNull();
});

it('shows stale HMAC publication failure in the Livewire result without publishing', function () {
    $actor = pspUser();
    $unit = SchoolUnit::factory()->create();
    $payroll = pspPayroll($unit);
    $component = Livewire::actingAs($actor)
        ->test(MonthlyPayrollManagement::class)
        ->call('setPayrollSelection', $payroll->id, true)
        ->call('openSlipPublicationConfirmation');

    $payroll->update(['employee_name' => 'Snapshot Berubah']);

    $component->call('publishSelectedSlips')
        ->assertSet('slipPublicationResult.published_count', 0)
        ->assertSet('slipPublicationResult.failed_count', 1)
        ->assertSee('Data payroll berubah setelah konfirmasi. Periksa kembali sebelum menerbitkan slip.');

    expect($payroll->fresh()->published_at)->toBeNull();
});

it('keeps the slip filter and moves pagination only when publication empties the current page', function () {
    $actor = pspUser();
    $unit = SchoolUnit::factory()->create();
    $payrolls = collect(range(1, 11))->map(fn (): Payroll => pspPayroll($unit));
    $lastPayroll = $payrolls->last();
    expect($lastPayroll)->toBeInstanceOf(Payroll::class);

    Livewire::actingAs($actor)
        ->test(MonthlyPayrollManagement::class)
        ->set('publicationStatusFilter', 'unpublished')
        ->call('setPage', 2)
        ->call('setPayrollSelection', $lastPayroll->id, true)
        ->call('openSlipPublicationConfirmation')
        ->call('publishSelectedSlips')
        ->assertSet('publicationStatusFilter', 'unpublished')
        ->assertSet('paginators.page', 1)
        ->assertSet('selectedPayrollIds', []);

    expect($lastPayroll->fresh()->published_at)->not->toBeNull();
});
