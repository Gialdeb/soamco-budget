<?php

use App\DTO\Automation\AutomationAlertData;
use App\Enums\AutomationRunStatusEnum;
use App\Jobs\Automation\CheckAutomationHealthJob;
use App\Models\AutomationRun;
use App\Services\Automation\AutomationAlertService;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->travelTo('2026-06-01 12:00:00');
    $this->alerts = [];
    $this->alertService = Mockery::mock(AutomationAlertService::class);
    $this->alertService->shouldReceive('send')->andReturnUsing(function (AutomationAlertData $alert): void {
        $this->alerts[] = $alert;
    });
});

function g3Pipeline(array $config = []): void
{
    config(['automation.pipelines' => [
        'sample' => ['enabled' => true, 'alert_on_failure' => true, 'max_expected_interval_minutes' => 60, ...$config],
        'off' => ['enabled' => false, 'max_expected_interval_minutes' => 60],
    ]]);
}

function g3Run(AutomationRunStatusEnum $status, array $attributes = []): AutomationRun
{
    $run = new AutomationRun;
    $run->forceFill([
        'uuid' => (string) Str::uuid(), 'automation_key' => 'sample', 'pipeline' => 'sample', 'trigger_type' => 'scheduled',
        'status' => $status, 'started_at' => now(), 'finished_at' => now(), 'created_at' => now(), ...$attributes,
    ])->save();

    return $run;
}

function g3CheckHealth(AutomationAlertService $service): void
{
    (new CheckAutomationHealthJob)->handle($service);
}

test('a pipeline that never ran is reported only after the grace period', function () {
    g3Pipeline();

    g3CheckHealth($this->alertService);
    expect($this->alerts)->toBeEmpty();

    $this->travel(30)->minutes();
    g3CheckHealth($this->alertService);
    expect($this->alerts)->toBeEmpty();

    $this->travel(31)->minutes();
    g3CheckHealth($this->alertService);

    expect($this->alerts)->toHaveCount(1)
        ->and($this->alerts[0]->type)->toBe('missing_run')
        ->and($this->alerts[0]->pipeline)->toBe('sample');
});

test('without a grace multiplier a missing run is reported immediately', function () {
    g3Pipeline();
    config(['automation.health.missing_run_grace_multiplier' => 0]);

    g3CheckHealth($this->alertService);

    expect(array_column(array_map(fn ($alert) => $alert->toArray(), $this->alerts), 'type'))->toBe(['missing_run']);
});

test('local environments can silence missing run alerts', function () {
    g3Pipeline();
    config(['automation.health.missing_run_grace_multiplier' => 0]);
    $this->app['env'] = 'local';

    g3CheckHealth($this->alertService);

    expect($this->alerts)->toBeEmpty();
});

test('pipelines without an expected interval are not checked for freshness or failures', function () {
    g3Pipeline(['max_expected_interval_minutes' => 0, 'alert_on_failure' => false]);

    g3CheckHealth($this->alertService);

    expect($this->alerts)->toBeEmpty();
});

test('a failing pipeline that never ran raises no failure alert', function () {
    g3Pipeline(['max_expected_interval_minutes' => 0]);

    g3CheckHealth($this->alertService);

    expect($this->alerts)->toBeEmpty();
});

test('an old run is reported as stale with its timings', function () {
    g3Pipeline();
    g3Run(AutomationRunStatusEnum::SUCCESS, ['created_at' => now()->subDays(2), 'started_at' => now()->subDays(2), 'finished_at' => now()->subDays(2)]);

    g3CheckHealth($this->alertService);

    expect($this->alerts)->toHaveCount(1)
        ->and($this->alerts[0]->type)->toBe('stale_run')
        ->and($this->alerts[0]->context['last_status'])->toBe('success')
        ->and($this->alerts[0]->context['max_expected_interval_minutes'])->toBe(60);
});

test('a run stuck in running state is reported', function () {
    g3Pipeline();
    $run = g3Run(AutomationRunStatusEnum::RUNNING, ['started_at' => now()->subMinutes(45), 'finished_at' => null]);

    g3CheckHealth($this->alertService);

    expect(collect($this->alerts)->firstWhere('type', 'running_too_long')?->context['run_uuid'])->toBe($run->uuid);
});

test('the latest failed run is reported with its error', function (?string $error) {
    g3Pipeline();
    g3Run(AutomationRunStatusEnum::FAILED, ['error_message' => $error, 'context' => ['environment' => 'staging']]);

    g3CheckHealth($this->alertService);

    expect($this->alerts)->toHaveCount(1)
        ->and($this->alerts[0]->type)->toBe('failed_run')
        ->and($this->alerts[0]->message)->toBe($error ?? __('automation.errors.latest_run_failed_without_message'))
        ->and($this->alerts[0]->context['environment'])->toBe('staging');
})->with(['Disk full', null]);
