<?php

use App\Models\DeviceToken;
use App\Models\User;
use App\Services\Push\PushNotificationService;
use Kreait\Firebase\Contract\Messaging;
use Kreait\Firebase\Messaging\CloudMessage;
use Kreait\Firebase\Messaging\MulticastSendReport;
use Laravel\Sanctum\Sanctum;

beforeEach(function () {
    config(['features.push_notifications.enabled' => true]);
    $this->user = User::factory()->create();
    Sanctum::actingAs($this->user);
    $this->payload = ['token' => 'phone-token', 'platform' => 'android', 'device_identifier' => 'phone-1'];
});

it('registers the token of a phone and turns it off again', function () {
    $this->postJson(route('api.v1.push-tokens.store'), [...$this->payload, 'timezone' => 'Europe/Rome'])
        ->assertNoContent();

    $token = DeviceToken::query()->sole();
    expect($token->platform)->toBe('android')
        ->and($token->is_active)->toBeTrue()
        ->and($token->user_id)->toBe($this->user->id);

    $this->deleteJson(route('api.v1.push-tokens.destroy'), $this->payload)->assertNoContent();

    expect($token->refresh()->is_active)->toBeFalse();
});

it('keeps the account preference on the automatic registration only', function () {
    $this->user->settings()->create([
        'base_currency' => $this->user->base_currency_code,
        'settings' => ['notifications' => ['push' => ['enabled' => false]]],
    ]);

    $this->postJson(route('api.v1.push-tokens.store'), [...$this->payload, 'automatic' => true])->assertNoContent();
    expect($this->user->refresh()->pushNotificationsEnabled())->toBeFalse();

    $this->postJson(route('api.v1.push-tokens.store'), $this->payload)->assertNoContent();
    expect($this->user->refresh()->pushNotificationsEnabled())->toBeTrue();
});

it('rejects web tokens', function () {
    $this->postJson(route('api.v1.push-tokens.store'), [...$this->payload, 'platform' => 'web'])
        ->assertJsonValidationErrorFor('platform');
});

it('is not there when push is disabled', function () {
    config(['features.push_notifications.enabled' => false]);

    $this->postJson(route('api.v1.push-tokens.store'), $this->payload)->assertNotFound();
});

it('sends to phones with a system banner and the path to open', function () {
    $this->postJson(route('api.v1.push-tokens.store'), $this->payload)->assertNoContent();
    DeviceToken::factory()->for($this->user)->create([
        'token' => 'browser-token', 'platform' => 'web', 'device_identifier' => 'browser', 'is_active' => true,
    ]);

    $messaging = Mockery::mock(Messaging::class);
    $messaging->shouldReceive('sendMulticast')->once()->withArgs(function (CloudMessage $message, array $tokens) {
        $sent = json_decode((string) json_encode($message), true);

        return collect($tokens)->sort()->values()->all() === ['browser-token', 'phone-token']
            && ! isset($sent['notification'])
            && $sent['android']['notification']['title'] === 'Title'
            && $sent['apns']['payload']['aps']['alert']['body'] === 'Body'
            && $sent['data']['destination'] === '/transactions';
    })->andReturn(MulticastSendReport::withItems([]));
    app()->instance(Messaging::class, $messaging);

    app(PushNotificationService::class)->sendToUser($this->user->refresh(), 'Title', 'Body', '/transactions');
});
