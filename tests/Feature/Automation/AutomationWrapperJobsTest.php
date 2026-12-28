<?php

use App\Enums\AutomationRunStatusEnum;
use App\Jobs\Automation\RunHorizonSnapshotJob;
use App\Jobs\Automation\RunImportsPruneOldJob;
use App\Jobs\Automation\RunRecurringMonthlySummaryJob;
use App\Jobs\Automation\RunRecurringWeeklySummaryJob;
use App\Models\AutomationRun;
use App\Services\Automation\AutomationAlertService;
use App\Services\Automation\AutomationPipelineRunner;
use App\Services\Recurring\RecurringSummaryNotificationService;
use Illuminate\Support\Facades\Artisan;

test('a failing command marks the run failed with its output', function (string $job, string $output, string $expected) {
    Artisan::shouldReceive('call')->once()->andReturn(1);
    Artisan::shouldReceive('output')->once()->andReturn($output);
    $this->mock(AutomationAlertService::class)->shouldIgnoreMissing();

    try {
        (new $job)->handle(app(AutomationPipelineRunner::class));
    } catch (RuntimeException) {
    }

    $run = AutomationRun::query()->sole();
    expect($run->status)->toBe(AutomationRunStatusEnum::FAILED)
        ->and($run->error_message)->toBe($expected);
})->with([
    [RunHorizonSnapshotJob::class, "boom\n", 'boom'],
    [RunHorizonSnapshotJob::class, '', 'horizon:snapshot failed.'],
    [RunImportsPruneOldJob::class, 'disk error', 'disk error'],
    [RunImportsPruneOldJob::class, '', 'imports:prune-old failed.'],
]);

test('summary jobs record counts and flag partial failures', function (string $job, string $method, int $errors, AutomationRunStatusEnum $status) {
    $this->mock(RecurringSummaryNotificationService::class)
        ->shouldReceive($method)
        ->once()
        ->withArgs(fn ($date): bool => $date?->toDateString() === '2026-05-04')
        ->andReturn(['processed_count' => 3, 'success_count' => 3 - $errors, 'warning_count' => 0, 'error_count' => $errors]);

    app()->call([new $job(referenceDate: '2026-05-04'), 'handle']);

    $run = AutomationRun::query()->sole();
    expect($run->status)->toBe($status)
        ->and($run->processed_count)->toBe(3)
        ->and($run->error_count)->toBe($errors)
        ->and($run->context['reference_date'])->toBe('2026-05-04');
})->with([
    'weekly' => [RunRecurringWeeklySummaryJob::class, 'sendWeeklySummary'],
    'monthly' => [RunRecurringMonthlySummaryJob::class, 'sendMonthlySummary'],
])->with([
    'clean' => [0, AutomationRunStatusEnum::SUCCESS],
    'partial' => [1, AutomationRunStatusEnum::WARNING],
]);

test('summary jobs without a reference date leave the period to the service', function (string $job, string $method) {
    $this->mock(RecurringSummaryNotificationService::class)
        ->shouldReceive($method)->once()->with(null)->andReturn([]);

    app()->call([new $job, 'handle']);

    $run = AutomationRun::query()->sole();
    expect($run->status)->toBe(AutomationRunStatusEnum::SUCCESS)
        ->and($run->context)->not->toHaveKey('reference_date');
})->with([
    'weekly' => [RunRecurringWeeklySummaryJob::class, 'sendWeeklySummary'],
    'monthly' => [RunRecurringMonthlySummaryJob::class, 'sendMonthlySummary'],
]);
