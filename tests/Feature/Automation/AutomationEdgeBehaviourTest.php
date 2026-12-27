<?php

use App\DTO\Automation\AutomationAlertData;
use App\Enums\AutomationRunStatusEnum;
use App\Enums\AutomationTriggerTypeEnum;
use App\Jobs\Automation\CheckAutomationHealthJob;
use App\Jobs\Automation\RunFullBackupJob;
use App\Jobs\Automation\RunRecurringMonthlySummaryJob;
use App\Models\AutomationRun;
use App\Services\Automation\AutomationAlertService;
use App\Services\Automation\AutomationDispatcher;
use App\Services\Automation\AutomationPipelineRegistry;
use App\Services\Automation\AutomationPipelineRunner;
use App\Services\Automation\AutomationRunFreshness;
use App\Services\Automation\AutomationRunRecorder;
use App\Services\Automation\AutomationStatusService;
use App\Services\Automation\Channels\TelegramAutomationAlertChannel;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

beforeEach(function () {
    config()->set('automation.alerts.enabled', true);
    config()->set('automation.alerts.telegram.enabled', true);
    config()->set('automation.alerts.telegram.bot_token', 'token');
    config()->set('automation.alerts.telegram.chat_id', '1');
    Http::fake();
});

function g4Run(array $attributes = []): AutomationRun
{
    return AutomationRun::query()->create([
        'automation_key' => 'recurring_pipeline', 'pipeline' => 'recurring_pipeline',
        'status' => AutomationRunStatusEnum::SUCCESS, 'trigger_type' => AutomationTriggerTypeEnum::SCHEDULED,
        ...$attributes,
    ]);
}

/** A stream wrapper whose files open but cannot be locked. */
class G4UnlockableStream
{
    public $context;

    public function stream_open(): bool
    {
        return true;
    }

    public function stream_lock(): bool
    {
        return false;
    }

    public function stream_close(): void {}

    public function url_stat(): array|false
    {
        return false;
    }
}

test('runs that did not fail raise neither failure nor backup alerts while still running', function () {
    $service = app(AutomationAlertService::class);
    $service->sendFailureAlertForRun(g4Run());
    $service->sendBackupAlertForRun(g4Run(['pipeline' => 'full_backup', 'status' => AutomationRunStatusEnum::RUNNING]));

    Http::assertNothingSent();
});

test('a failed user backup raises its dedicated telegram alert every time when deduplication is off', function () {
    config()->set('automation.alerts.dedupe_ttl_minutes', 0);
    $run = g4Run(['pipeline' => 'user_backup', 'status' => AutomationRunStatusEnum::FAILED, 'error_message' => 'disk full']);

    app(AutomationAlertService::class)->sendBackupAlertForRun($run);
    app(AutomationAlertService::class)->sendBackupAlertForRun($run);

    Http::assertSentCount(2);
    Http::assertSent(fn ($request) => str_contains($request['text'], 'disk full'));
});

test('telegram needs credentials, renders every backup detail and a generic fallback', function () {
    $channel = app(TelegramAutomationAlertChannel::class);
    config()->set('automation.alerts.telegram.chat_id', '');
    $channel->send(new AutomationAlertData('other', 'p', 'T', 'm'));
    Http::assertNothingSent();

    config()->set('automation.alerts.telegram.chat_id', '1');
    $channel->send(new AutomationAlertData('full_backup_success', 'full_backup', 'Done', 'ok', [
        'subject' => 'everyone', 'user_count' => 3, 'size_human' => '2 MB', 'duration_human' => '1.00s', 'path' => 'backups/a.zip',
    ]));
    $channel->send(new AutomationAlertData('stale_run', 'recurring_pipeline', 'Stale <run>', 'late'));

    $texts = collect(Http::recorded())->map(fn (array $pair): string => $pair[0]['text'])->all();
    expect($texts[0])->toContain('everyone', '<code>3</code>', '2 MB', '1.00s', 'backups/a.zip')
        ->and($texts[1])->toBe("ℹ️ <b>Stale &lt;run&gt;</b>\n<b>Pipeline:</b> <code>recurring_pipeline</code>\nlate");
});

test('a telegram transport failure is reported rather than thrown', function () {
    Http::swap(new Factory);
    Http::fake(fn () => throw new ConnectionException('offline'));
    Exceptions::fake();

    app(TelegramAutomationAlertChannel::class)->send(new AutomationAlertData('stale_run', 'p', 'T', 'm'));

    Exceptions::assertReported(ConnectionException::class);
});

test('disabled pipelines cannot be dispatched and known pipelines map to their job', function () {
    config()->set('automation.pipelines.recurring_pipeline.enabled', false);
    $registry = app(AutomationPipelineRegistry::class);

    expect($registry->jobClassFor('recurring_monthly_summary'))->toBe(RunRecurringMonthlySummaryJob::class)
        ->and($registry->jobClassFor('automation_health_check'))->toBe(CheckAutomationHealthJob::class)
        ->and(fn () => app(AutomationDispatcher::class)->dispatchPipeline('recurring_pipeline', AutomationTriggerTypeEnum::MANUAL))
        ->toThrow(InvalidArgumentException::class, 'is disabled');
});

test('full backup execution tracking rejects foreign pipelines, concurrent runs and bad identifiers', function () {
    Storage::fake('local');
    $runner = app(AutomationPipelineRunner::class);
    $id = (string) Str::uuid();
    $run = fn (string $key, string $executionId, Closure $callback) => $runner->run($key, $key, AutomationTriggerTypeEnum::MANUAL, $callback, RunFullBackupJob::class, fullBackupExecutionId: $executionId);

    expect(fn () => $run('user_backup', $id, fn () => []))->toThrow(RuntimeException::class, 'only available for full backups')
        ->and(fn () => $run('full_backup', 'nope', fn () => []))->toThrow(RuntimeException::class, 'Invalid full backup execution identifier');

    $nested = null;
    $run('full_backup', $id, function () use ($run, $id, &$nested): array {
        try {
            $run('full_backup', $id, fn () => []);
        } catch (RuntimeException $exception) {
            $nested = $exception->getMessage();
        }

        return [];
    });

    expect($nested)->toBe('This full backup execution is still active.');
});

test('full backup lock filesystem failures are explicit', function (string $case, string $message) {
    config()->set('automation.backups.disk', 'local');
    $directory = sys_get_temp_dir().'/g4-lock-'.bin2hex(random_bytes(6));
    mkdir($directory);
    $id = (string) Str::uuid();
    $path = match ($case) {
        'open' => $directory,
        'lock' => 'g4lock://file',
        default => $directory.'/unused',
    };
    if ($case === 'lock') {
        stream_wrapper_register('g4lock', G4UnlockableStream::class);
    }
    $disk = Mockery::mock();
    $disk->shouldReceive('makeDirectory')->andReturn($case !== 'directory');
    $disk->shouldReceive('path')->andReturn($path);
    Storage::shouldReceive('disk')->andReturn($disk);
    $level = error_reporting(error_reporting() & ~E_WARNING);

    try {
        expect(fn () => app(AutomationPipelineRunner::class)->run('full_backup', 'full_backup', AutomationTriggerTypeEnum::MANUAL, fn () => [], RunFullBackupJob::class, fullBackupExecutionId: $id))
            ->toThrow(RuntimeException::class, $message);
    } finally {
        error_reporting($level);
        rmdir($directory);
        if ($case === 'lock') {
            stream_wrapper_unregister('g4lock');
        }
    }
})->with([
    ['directory', 'Unable to create the full backup lock directory.'],
    ['open', 'Unable to open the full backup execution lock.'],
    ['lock', 'Unable to acquire the full backup execution lock.'],
]);

test('freshness ignores pipelines without cadence and runs without activity', function () {
    $freshness = app(AutomationRunFreshness::class);
    $unsaved = new AutomationRun;
    $dated = (new AutomationRun)->forceFill(['finished_at' => now()->subHour()]);

    expect($freshness->effectiveStaleThresholdMinutes([]))->toBe(0)
        ->and($freshness->effectiveStaleThresholdMinutes(['max_expected_interval_minutes' => 10, 'stale_grace_minutes' => 5]))->toBe(15)
        ->and($freshness->isStale($unsaved, []))->toBeFalse()
        ->and($freshness->isStale($unsaved, ['max_expected_interval_minutes' => 10]))->toBeFalse()
        ->and($freshness->lastActivityAt($dated)->equalTo($dated->finished_at))->toBeTrue();
});

test('a timed out run records when it ended, how long it took and why', function () {
    $this->freezeSecond();
    $run = g4Run(['status' => AutomationRunStatusEnum::RUNNING, 'started_at' => now()->subSeconds(3)]);

    $run = app(AutomationRunRecorder::class)->markTimedOut($run, 'took too long', ['step' => 2]);

    expect($run->fresh())->status->toBe(AutomationRunStatusEnum::TIMED_OUT)
        ->duration_ms->toBe(3000)
        ->error_message->toBe('took too long')
        ->result->toBe(['step' => 2]);
});

test('pipeline status distinguishes every run state', function (array $attributes, bool $enabled, string $state) {
    config()->set('automation.pipelines', ['recurring_pipeline' => ['enabled' => $enabled, 'max_expected_interval_minutes' => 90]]);
    config()->set('automation.health.running_stale_after_minutes', 30);
    g4Run(array_map(fn ($value) => $value === 'long ago' ? now()->subHour() : ($value === 'now' ? now() : $value), $attributes));

    expect(app(AutomationStatusService::class)->pipelineStatuses()[0]['state'])->toBe($state);
})->with([
    'disabled' => [[], false, 'disabled'],
    'running' => [['status' => AutomationRunStatusEnum::RUNNING, 'started_at' => 'now'], true, 'running'],
    'stuck' => [['status' => AutomationRunStatusEnum::RUNNING, 'started_at' => 'long ago'], true, 'stuck'],
    'timed out' => [['status' => AutomationRunStatusEnum::TIMED_OUT], true, 'timed_out'],
    'warning' => [['status' => AutomationRunStatusEnum::WARNING, 'finished_at' => 'now'], true, 'warning'],
    'pending' => [['status' => AutomationRunStatusEnum::PENDING], true, 'unknown'],
]);
