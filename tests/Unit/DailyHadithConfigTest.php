<?php

use Illuminate\Support\Carbon;
use Tests\TestCase;

uses(TestCase::class);

it('provides a non-empty verified daily hadith config with required fields', function () {
    $hadiths = config('daily_hadiths');

    expect($hadiths)->toBeArray()->not->toBeEmpty();

    $sources = [];

    foreach ($hadiths as $hadith) {
        expect($hadith)->toBeArray()
            ->and($hadith['text'] ?? null)->toBeString()->not->toBeEmpty()
            ->and($hadith['source'] ?? null)->toBeString()->not->toBeEmpty()
            ->and($hadith['source'])->toStartWith('HR. ');

        $sources[] = $hadith['source'];
    }

    expect($sources)->toHaveCount(count(array_unique($sources)));
});

it('selects the same hadith for the same Jakarta date and advances on the next day across year boundary', function () {
    $hadiths = collect(config('daily_hadiths'))
        ->filter(fn ($item) => is_array($item) && filled($item['text'] ?? null) && filled($item['source'] ?? null))
        ->values();

    $select = function (string $date) use ($hadiths): array {
        $anchorDate = Carbon::create(2026, 1, 1, 0, 0, 0, 'Asia/Jakarta')->startOfDay();
        $todayDate = Carbon::parse($date, 'Asia/Jakarta')->startOfDay();
        $dayIndex = (int) $anchorDate->diffInDays($todayDate, false);
        $hadithIndex = (($dayIndex % $hadiths->count()) + $hadiths->count()) % $hadiths->count();

        return $hadiths[$hadithIndex];
    };

    $sameDayMorning = $select('2026-12-18 06:00:00');
    $sameDayNight = $select('2026-12-18 23:59:59');
    $nextDay = $select('2026-12-19 00:00:00');
    $yearEnd = $select('2026-12-31 08:00:00');
    $nextYear = $select('2027-01-01 08:00:00');

    $fullCycle = collect(range(0, $hadiths->count() - 1))
        ->map(fn (int $offset) => $select(Carbon::create(2026, 1, 1, 0, 0, 0, 'Asia/Jakarta')->addDays($offset)->toDateTimeString())['source'])
        ->all();

    expect($sameDayMorning)->toBe($sameDayNight)
        ->and($nextDay)->not->toBe($sameDayMorning)
        ->and($nextYear)->not->toBe($yearEnd)
        ->and($fullCycle)->toHaveCount(count(array_unique($fullCycle)));
});
