<?php

use App\Models\DeviceToken;
use App\Models\PushBroadcast;
use App\Models\User;
use App\Services\Push\DeviceTokenService;
use App\Services\Push\PushNotificationService;
use Kreait\Firebase\Contract\Messaging;
use Kreait\Firebase\Exception\Messaging\InvalidMessage;
use Kreait\Firebase\Exception\Messaging\NotFound;
use Kreait\Firebase\Messaging\CloudMessage;
use Kreait\Firebase\Messaging\MessageTarget;
use Kreait\Firebase\Messaging\MulticastSendReport;
use Kreait\Firebase\Messaging\SendReport;

beforeEach(function () {
    config()->set('features.push_notifications.enabled', true);
});

function g6Device(User $user, string $token, array $attributes = []): DeviceToken
{
    return DeviceToken::factory()->create(['user_id' => $user->id, 'token' => $token, ...$attributes]);
}

it('toggles single tokens only for their owner', function () {
    [$user, $other] = User::factory()->count(2)->create()->all();
    $service = app(DeviceTokenService::class);
    g6Device($user, 'first');
    g6Device($user, 'second', ['platform' => 'ios']);

    expect($service->markInactive('missing'))->toBeNull()
        ->and($service->touch('missing'))->toBeNull()
        ->and($service->markInactiveForUser($other, 'first'))->toBeNull()
        ->and($service->markInactiveCurrentDevice($other, 'nope'))->toBeNull()
        ->and($service->currentDeviceTokenForUser($user, '  '))->toBeNull()
        ->and($service->invalidateTokens(['', null]))->toBe(0)
        ->and($service->activeTokenForUser($user, 'second', 'web'))->toBeNull()
        ->and($service->activeTokenForUser($user, 'second', 'ios')?->token)->toBe('second')
        ->and($service->activeTokensForUser($user)->pluck('token')->all())->toBe(['first', 'second']);

    expect($service->markInactive('first')->invalidation_reason)->toBe('manually_inactivated')
        ->and($service->activeTokensForUser($user, 'web'))->toBeEmpty();
    expect($service->touch('first', now()->subDay())->is_active)->toBeTrue();
    expect($service->markInactiveForUser($user, 'first')->invalidation_reason)->toBe('user_disabled');
    expect($service->deactivateActiveTokensForUser($user, 'ios'))->toBe(1)
        ->and(DeviceToken::query()->where('token', 'second')->sole()->invalidation_reason)->toBe('bulk_deactivation');
});

it('logs no token hash or device hash for blank values', function () {
    $service = app(DeviceTokenService::class);

    expect((new ReflectionMethod($service, 'redactedDeviceIdentifier'))->invoke($service, ' '))->toBeNull()
        ->and((new ReflectionMethod($service, 'hashToken'))->invoke($service, ''))->toBeNull();
});

it('refuses every delivery while push is disabled', function () {
    config()->set('features.push_notifications.enabled', false);
    $service = app(PushNotificationService::class);
    $user = User::factory()->create();

    expect(fn () => $service->sendBroadcast(PushBroadcast::factory()->make()))->toThrow(RuntimeException::class)
        ->and(fn () => $service->sendToUser($user, 'T', 'B'))->toThrow(RuntimeException::class)
        ->and(fn () => $service->sendToDevice(g6Device($user, 'a'), 'T', 'B'))->toThrow(RuntimeException::class);
});

it('never contacts Firebase without a deliverable device', function () {
    $this->mock(Messaging::class)->shouldNotReceive('sendMulticast');
    $service = app(PushNotificationService::class);
    $user = User::factory()->create();

    expect($service->sendBroadcast(PushBroadcast::factory()->create())['target_tokens_count'])->toBe(0)
        ->and($service->sendToUser($user, 'T', 'B')['eligible_users_count'])->toBe(0)
        ->and($service->sendToDevice(g6Device($user, 'off', ['is_active' => false]), 'T', 'B')['target_tokens_count'])->toBe(0);
});

it('invalidates the rejected token of a single device delivery', function (Closure $error, string $reason) {
    config()->set('push-notifications.webpush.notification.icon', 'https://cdn.test/icon.png');
    config()->set('push-notifications.webpush.notification.badge', 'https://cdn.test/badge.png');
    $device = g6Device(User::factory()->create(), 'gone');
    $sent = null;
    $this->mock(Messaging::class)->shouldReceive('sendMulticast')->once()->andReturnUsing(function (CloudMessage $message) use (&$sent, $error) {
        $sent = $message->jsonSerialize();

        return MulticastSendReport::withItems([SendReport::failure(MessageTarget::with(MessageTarget::TOKEN, 'gone'), $error())]);
    });

    $summary = app(PushNotificationService::class)->sendToDevice($device, 'Title', 'Body', '/dashboard', ['meta' => ['a' => 'è/']]);

    expect($summary)->toMatchArray(['failed_count' => 1, 'invalidated_count' => 1])
        ->and($device->fresh()->invalidation_reason)->toBe($reason)
        ->and(json_decode(json_encode($sent), true)['data'])->toMatchArray(['meta' => '{"a":"è/"}', 'icon' => 'https://cdn.test/icon.png', 'badge' => 'https://cdn.test/badge.png']);
})->with([
    'unknown' => [fn () => new NotFound('Requested entity was not found'), 'firebase_unknown_token'],
    'invalid' => [fn () => new InvalidMessage('The registration token is not a valid FCM registration token'), 'firebase_invalid_token'],
]);

it('describes the Firebase project from its credentials file', function () {
    $path = tempnam(sys_get_temp_dir(), 'g6-firebase-');
    file_put_contents($path, json_encode(['project_id' => 'demo-project', 'client_email' => 'svc@demo.test', 'private_key' => 'secret']));
    config()->set('firebase.default', 'app');
    config()->set('firebase.projects.app.credentials', $path);
    $service = app(PushNotificationService::class);
    $context = new ReflectionMethod($service, 'firebaseProjectContext');

    try {
        expect($context->invoke($service))->toBe([
            'default_project' => 'app', 'credentials_path' => $path,
            'credentials_project_id' => 'demo-project', 'credentials_client_email' => 'svc@demo.test',
        ]);
    } finally {
        unlink($path);
    }

    expect($context->invoke($service)['credentials_project_id'])->toBeNull();
});
