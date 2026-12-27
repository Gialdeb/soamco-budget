<?php

use App\Models\DeviceToken;
use App\Models\PushBroadcast;
use App\Models\User;
use App\Services\Admin\AdminTargetedPushBroadcastService;
use Illuminate\Support\Str;
use Kreait\Firebase\Contract\Messaging;
use Kreait\Firebase\Exception\Messaging\InvalidMessage;
use Kreait\Firebase\Exception\Messaging\NotFound;
use Kreait\Firebase\Messaging\MessageTarget;
use Kreait\Firebase\Messaging\MulticastSendReport;
use Kreait\Firebase\Messaging\SendReport;

beforeEach(function () {
    config()->set('features.push_notifications.enabled', true);
});

function g4TargetedBroadcast(array $users, ?string $url = 'https://example.com/news'): PushBroadcast
{
    return PushBroadcast::factory()->create([
        'url' => $url,
        'payload_snapshot' => ['target' => ['mode' => 'single', 'user_uuids' => [...array_map(fn (User $user) => $user->uuid, $users), '', null]]],
    ]);
}

test('a targeted broadcast reaches only the chosen eligible users and retires rejected tokens', function () {
    $target = User::factory()->create();
    $disabled = User::factory()->create();
    $disabled->settings()->create(['base_currency' => 'EUR', 'settings' => ['notifications' => ['push' => ['enabled' => false]]]]);
    $bystander = User::factory()->create();
    foreach (['ok' => $target, 'unknown' => $target, 'invalid' => $target, 'muted' => $disabled, 'other' => $bystander] as $token => $user) {
        DeviceToken::factory()->for($user)->create(['token' => $token]);
    }

    $sent = null;
    $messaging = Mockery::mock(Messaging::class);
    $messaging->shouldReceive('sendMulticast')->once()->andReturnUsing(function ($message, $tokens) use (&$sent) {
        $sent = ['message' => $message->jsonSerialize(), 'tokens' => collect($tokens)->map(fn ($token) => (string) $token)->sort()->values()->all()];

        return MulticastSendReport::withItems([
            SendReport::success(MessageTarget::with(MessageTarget::TOKEN, 'ok'), ['name' => 'm1']),
            SendReport::failure(MessageTarget::with(MessageTarget::TOKEN, 'unknown'), NotFound::becauseTokenNotFound('unknown')),
            SendReport::failure(MessageTarget::with(MessageTarget::TOKEN, 'invalid'), new InvalidMessage('The registration token is not a valid FCM registration token')),
        ]);
    });
    app()->instance(Messaging::class, $messaging);

    config()->set('push-notifications.webpush.notification.icon', null);
    config()->set('push-notifications.webpush.notification.badge', null);
    $broadcast = g4TargetedBroadcast([$target, $disabled]);
    $summary = app(AdminTargetedPushBroadcastService::class)->send($broadcast);

    expect($summary)->toBe(['eligible_users_count' => 1, 'target_tokens_count' => 3, 'sent_count' => 1, 'failed_count' => 2, 'invalidated_count' => 2])
        ->and($sent['tokens'])->toBe(['invalid', 'ok', 'unknown'])
        ->and($sent['message']['data']['url'])->toBe('https://example.com/news')
        ->and($sent['message']['data']['icon'])->toEndWith('pwa/icons/icon-192.png')
        ->and($sent['message']['data']['badge'])->toEndWith('pwa/icons/icon-maskable-192.png')
        ->and(DeviceToken::query()->where('token', 'unknown')->sole()->invalidation_reason)->toBe('firebase_unknown_token')
        ->and(DeviceToken::query()->where('token', 'invalid')->sole()->invalidation_reason)->toBe('firebase_invalid_token')
        ->and(DeviceToken::query()->where('token', 'ok')->sole()->is_active)->toBeTrue();
});

test('configured icons are used and a broadcast without link omits it', function () {
    config()->set('push-notifications.webpush.notification.icon', 'https://cdn.example.com/icon.png');
    config()->set('push-notifications.webpush.notification.badge', 'https://cdn.example.com/badge.png');
    $user = User::factory()->create();
    DeviceToken::factory()->for($user)->create(['token' => 'ok']);
    $data = null;
    $messaging = Mockery::mock(Messaging::class);
    $messaging->shouldReceive('sendMulticast')->once()->andReturnUsing(function ($message) use (&$data) {
        $data = $message->jsonSerialize()['data'];

        return MulticastSendReport::withItems([SendReport::success(MessageTarget::with(MessageTarget::TOKEN, 'ok'), [])]);
    });
    app()->instance(Messaging::class, $messaging);

    app(AdminTargetedPushBroadcastService::class)->send(g4TargetedBroadcast([$user], null));

    expect($data['icon'])->toBe('https://cdn.example.com/icon.png')
        ->and($data['badge'])->toBe('https://cdn.example.com/badge.png')
        ->and($data)->not->toHaveKey('url');
});

test('nothing is sent without eligible tokens and unknown users are not eligible', function () {
    $this->mock(Messaging::class)->shouldNotReceive('sendMulticast');
    $service = app(AdminTargetedPushBroadcastService::class);

    expect($service->send(g4TargetedBroadcast([User::factory()->create()])))->toMatchArray(['eligible_users_count' => 0, 'target_tokens_count' => 0, 'sent_count' => 0])
        ->and($service->findEligibleUserByUuid((string) Str::uuid()))->toBeNull();
});

test('a targeted broadcast is refused while push is disabled', function () {
    config()->set('features.push_notifications.enabled', false);

    app(AdminTargetedPushBroadcastService::class)->send(g4TargetedBroadcast([]));
})->throws(RuntimeException::class);
