<?php

use App\Enums\ExportDatasetEnum;
use App\Enums\ExportFormatEnum;
use App\Enums\ExportPeriodPresetEnum;
use App\Models\Budget;
use App\Models\Category;
use App\Models\RecurringEntry;
use App\Models\User;
use App\Services\Exports\ExportDownloadResponseFactory;
use App\Services\Exports\ExportPeriod;
use App\Services\Exports\UserDataExportManager;
use Carbon\CarbonImmutable;

it('rejects a custom range without both dates', function (?string $start, ?string $end) {
    ExportPeriod::customRange($start, $end);
})->with([[null, '2026-01-31'], ['2026-01-01', null]])->throws(InvalidArgumentException::class);

it('names files after the period they cover', function (ExportPeriodPresetEnum $preset, string $expected) {
    $period = ExportPeriod::fromPreset($preset, referenceDate: CarbonImmutable::parse('2026-03-15'));

    expect($period->filenameToken(CarbonImmutable::parse('2026-07-01')))->toBe($expected);
})->with([
    [ExportPeriodPresetEnum::THIS_MONTH, '2026-03'],
    [ExportPeriodPresetEnum::LAST_MONTH, '2026-02'],
    [ExportPeriodPresetEnum::THIS_YEAR, '2026'],
    [ExportPeriodPresetEnum::ALL_TIME, 'all-time_2026-07-01'],
]);

it('writes array and collection values as json in csv cells', function () {
    $response = app(ExportDownloadResponseFactory::class)->csv('x.csv', ['list', 'bag', 'flag', 'none'], [
        ['list' => ['a' => 1], 'bag' => collect(['b', 'c']), 'flag' => false],
    ]);

    ob_start();
    $response->sendContent();
    $lines = explode("\n", trim((string) ob_get_clean()));

    expect(str_getcsv($lines[1], escape: '\\'))->toBe(['{"a":1}', '["b","c"]', 'false', '']);
});

it('provides csv headers matching the records of every tabular dataset', function () {
    $manager = app(UserDataExportManager::class);
    $user = User::factory()->create();
    createTestAccount($user);

    foreach (ExportDatasetEnum::cases() as $dataset) {
        $headers = $manager->csvHeadersFor($dataset);
        $records = $manager->recordsFor($user, $dataset, ExportPeriod::allTime());

        if ($dataset === ExportDatasetEnum::FULL_EXPORT) {
            expect($headers)->toBe([])->and($records)->toBe([]);

            continue;
        }

        expect($headers)->not->toBeEmpty();

        foreach ($records as $record) {
            expect(array_keys($record))->toBe($headers);
        }
    }

    expect($manager->jsonPayloadFor($user, ExportDatasetEnum::ACCOUNTS, ExportPeriod::allTime())['metadata']['format'])
        ->toBe(ExportFormatEnum::JSON->value);
});

it('limits recurring entries and budgets to the requested period', function () {
    $manager = app(UserDataExportManager::class);
    $user = User::factory()->create();
    $account = createTestAccount($user);
    foreach ([['Open', '2025-01-01', null], ['Ended', '2025-01-01', '2025-12-31'], ['Future', '2026-05-01', null], ['Overlapping', '2025-01-01', '2026-01-15']] as [$title, $start, $end]) {
        RecurringEntry::query()->create(['user_id' => $user->id, 'account_id' => $account->id, 'title' => $title, 'direction' => 'expense', 'currency' => 'EUR', 'entry_type' => 'recurring', 'status' => 'active', 'is_active' => true, 'start_date' => $start, 'end_date' => $end, 'recurrence_type' => 'monthly', 'recurrence_interval' => 1, 'expected_amount' => 10]);
    }
    $category = Category::query()->create(['user_id' => $user->id, 'name' => 'Food', 'slug' => 'food', 'direction_type' => 'expense', 'group_type' => 'expense', 'is_active' => true]);
    foreach ([[2025, 12], [2026, 1], [2026, 2], [2026, 4]] as [$year, $month]) {
        Budget::query()->create(['user_id' => $user->id, 'category_id' => $category->id, 'year' => $year, 'month' => $month, 'amount' => 100]);
    }
    $period = ExportPeriod::customRange('2026-01-01', '2026-02-28');

    expect(array_column($manager->recordsFor($user, ExportDatasetEnum::RECURRING_ENTRIES, $period), 'title'))->toEqualCanonicalizing(['Open', 'Overlapping'])
        ->and(array_column($manager->recordsFor($user, ExportDatasetEnum::BUDGETS, $period), 'period'))->toBe(['2026-01', '2026-02']);
});
