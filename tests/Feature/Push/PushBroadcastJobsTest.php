<?php

use App\Jobs\SendPushNotificationJob;
use App\Jobs\SendTargetedPushBroadcastJob;
use App\Models\PushBroadcast;
use App\Models\User;
use App\Services\Admin\AdminTargetedPushBroadcastService;
use App\Services\Push\PushNotificationService;
use Spatie\Activitylog\Models\Activity;

dataset('broadcast jobs', [
    'general' => [SendPushNotificationJob::class, PushNotificationService::class, 'sendBroadcast'],
    'targeted' => [SendTargetedPushBroadcastJob::class, AdminTargetedPushBroadcastService::class, 'send'],
]);

function g3Summary(int $failed): array
{
    return ['eligible_users_count' => 2, 'target_tokens_count' => 3, 'sent_count' => 3 - $failed, 'failed_count' => $failed, 'invalidated_count' => 0];
}

test('a delivered broadcast stores its counters and is audited', function (string $job, string $service, string $method, int $failed, string $status) {
    $broadcast = PushBroadcast::factory()->create(['error_message' => 'old']);
    $this->mock($service)->shouldReceive($method)->once()->andReturn(g3Summary($failed));

    app()->call([new $job($broadcast->id), 'handle']);

    expect($broadcast->fresh()->only(['status', 'sent_count', 'failed_count', 'error_message']))
        ->toBe(['status' => $status, 'sent_count' => 3 - $failed, 'failed_count' => $failed, 'error_message' => null])
        ->and(Activity::query()->where('description', 'push.broadcast_completed')->count())->toBe(1);
})->with('broadcast jobs')->with([[0, 'completed'], [1, 'completed_with_failures']]);

test('a broadcast that cannot be sent is marked failed, audited and retried', function (string $job, string $service, string $method) {
    $broadcast = PushBroadcast::factory()->create(['created_by' => User::factory()]);
    $this->mock($service)->shouldReceive($method)->once()->andThrow(new RuntimeException('Firebase down'));

    expect(fn () => app()->call([new $job($broadcast->id), 'handle']))->toThrow(RuntimeException::class, 'Firebase down')
        ->and($broadcast->fresh()->only(['status', 'error_message']))->toBe(['status' => 'failed', 'error_message' => 'Firebase down'])
        ->and($broadcast->fresh()->finished_at)->not->toBeNull()
        ->and(Activity::query()->where('description', 'push.broadcast_failed')->count())->toBe(1);
})->with('broadcast jobs');

test('a missing broadcast is ignored', function (string $job, string $service, string $method) {
    $this->mock($service)->shouldNotReceive($method);

    app()->call([new $job(999999), 'handle']);

    expect(PushBroadcast::query()->count())->toBe(0);
})->with('broadcast jobs');
