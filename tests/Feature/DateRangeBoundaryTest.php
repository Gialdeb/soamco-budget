<?php

use App\Models\User;
use App\Services\Transactions\OperationalLedgerAnalyticsService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\File;

it('includes the last day of the period', function () {
    $user = User::factory()->create(['base_currency_code' => 'EUR']);
    $account = userAccount($user);
    $transaction = userTransaction($user, $account, ['transaction_date' => '2026-01-31', 'value_date' => '2026-01-31']);

    $found = app(OperationalLedgerAnalyticsService::class)->transactionsForPeriod(
        $user,
        CarbonImmutable::parse('2026-01-01'),
        CarbonImmutable::parse('2026-01-31'),
    );

    expect($found->pluck('uuid')->all())->toBe([$transaction->uuid]);
});

/*
 * SQLite stores date casts with a time part, so comparing them with a plain
 * "Y-m-d" upper bound silently drops the last day.
 */
it('never filters date columns with whereBetween', function () {
    $offenders = collect(File::allFiles(app_path()))
        ->filter(fn (SplFileInfo $file): bool => preg_match('/whereBetween\(\s*[\'"][a-z_.]*_date[\'"]/i', $file->getContents()) === 1)
        ->map(fn (SplFileInfo $file): string => $file->getFilename())
        ->values()
        ->all();

    expect($offenders)->toBe([]);
});
