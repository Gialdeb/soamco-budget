<?php

use App\Models\User;
use App\Notifications\AuthEmailCodeNotification;
use App\Services\Auth\ActiveSessionService;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use Laravel\Fortify\Fortify;
use Laravel\Sanctum\PersonalAccessToken;

function apiLogin(User $user, string $password = 'password'): TestResponse
{
    return test()->postJson(route('api.v1.login'), [
        'email' => $user->email,
        'password' => $password,
        'device_name' => 'iOS',
    ]);
}

function bearer(User $user): array
{
    return ['Authorization' => 'Bearer '.$user->createToken('iOS')->plainTextToken];
}

function sentCode(User $user): string
{
    return Notification::sent($user, AuthEmailCodeNotification::class)->last()->code;
}

it('issues a token that opens the profile and stops working after logout', function () {
    $user = User::factory()->create();

    $token = apiLogin($user)->assertSuccessful()->assertJsonPath('user.email', $user->email)->json('token');
    $headers = ['Authorization' => 'Bearer '.$token];

    $this->getJson(route('api.v1.profile.show'), $headers)->assertSuccessful()->assertJsonPath('first_name', $user->name);
    $this->postJson(route('api.v1.logout'), [], $headers)->assertNoContent();
    app('auth')->forgetGuards();
    $this->getJson(route('api.v1.profile.show'), $headers)->assertUnauthorized();
});

it('refuses wrong credentials and banned accounts', function () {
    apiLogin(User::factory()->create(), 'wrong')->assertUnprocessable()->assertJsonValidationErrors('email');
    apiLogin(User::factory()->create(['status' => 'banned']))->assertUnprocessable()->assertJsonValidationErrors('email');
});

it('ends the session of a user banned after signing in', function () {
    $user = User::factory()->create();
    $headers = bearer($user);
    $user->forceFill(['status' => 'banned'])->save();

    $this->getJson(route('api.v1.profile.show'), $headers)->assertUnauthorized();
    expect($user->tokens()->count())->toBe(0);
});

it('asks for the second factor before issuing a token', function () {
    $user = User::factory()->create([
        'two_factor_secret' => Fortify::currentEncrypter()->encrypt('secret'),
        'two_factor_recovery_codes' => Fortify::currentEncrypter()->encrypt(json_encode(['recovery-1'])),
        'two_factor_confirmed_at' => now(),
    ]);
    $this->mock(TwoFactorAuthenticationProvider::class)
        ->shouldReceive('verify')->andReturnUsing(fn (string $secret, string $code): bool => $code === '123456');

    $pending = apiLogin($user)->assertSuccessful()->assertJsonMissingPath('token')->json('pending_token');
    $payload = ['pending_token' => $pending, 'device_name' => 'iOS'];

    $this->postJson(route('api.v1.two-factor'), [...$payload, 'code' => '000000'])->assertUnauthorized();
    $this->postJson(route('api.v1.two-factor'), [...$payload, 'code' => '123456'])->assertSuccessful()->assertJsonStructure(['token']);
    $this->postJson(route('api.v1.two-factor'), [...$payload, 'code' => '123456'])->assertUnauthorized();

    $pending = apiLogin($user)->json('pending_token');
    $this->postJson(route('api.v1.two-factor'), ['pending_token' => $pending, 'device_name' => 'iOS', 'recovery_code' => 'recovery-1'])
        ->assertSuccessful();
    expect($user->refresh()->recoveryCodes())->not->toContain('recovery-1');
});

it('registers without reCAPTCHA and provisions the user', function () {
    config(['recaptcha.enabled' => true]);

    $this->postJson(route('api.v1.register'), [
        'first_name' => 'Ada',
        'last_name' => 'Lovelace',
        'email' => 'ada@example.com',
        'password' => 'Str0ng-Passw0rd!',
        'device_name' => 'Android',
    ])->assertCreated()->assertJsonPath('user.last_name', 'Lovelace')->assertJsonStructure(['token']);

    expect(User::query()->where('email', 'ada@example.com')->first()->categories()->exists())->toBeTrue();
});

it('resets a forgotten password with an emailed code and signs out every device', function () {
    Notification::fake();
    $user = User::factory()->create();
    $user->createToken('old phone');

    $this->postJson(route('api.v1.password.code'), ['email' => 'nobody@example.com'])->assertNoContent();
    $this->postJson(route('api.v1.password.code'), ['email' => $user->email])->assertNoContent();

    $payload = ['email' => $user->email, 'password' => 'N3w-Passw0rd!', 'password_confirmation' => 'N3w-Passw0rd!'];
    $code = sentCode($user);
    $wrong = $code === '000000' ? '000001' : '000000';

    $this->postJson(route('api.v1.password.reset'), [...$payload, 'code' => $wrong])->assertJsonValidationErrors('code');
    $this->postJson(route('api.v1.password.reset'), [...$payload, 'code' => $code])->assertNoContent();

    expect(Hash::check('N3w-Passw0rd!', $user->refresh()->password))->toBeTrue()
        ->and($user->tokens()->count())->toBe(0);
});

it('verifies the email with a code', function () {
    Notification::fake();
    $user = User::factory()->unverified()->create();
    $headers = bearer($user);

    $this->postJson(route('api.v1.email.code'), [], $headers)->assertNoContent();
    $this->postJson(route('api.v1.email.verify'), ['code' => sentCode($user)], $headers)->assertNoContent();

    expect($user->refresh()->hasVerifiedEmail())->toBeTrue();
});

it('updates the profile with the web rules and asks to verify a new email', function () {
    Notification::fake();
    $user = User::factory()->create();

    $this->putJson(route('api.v1.profile.update'), ['name' => 'Grace', 'email' => 'grace@example.com'], bearer($user))
        ->assertSuccessful()
        ->assertJsonPath('first_name', 'Grace')
        ->assertJsonPath('email_verified', false);

    Notification::assertSentTo($user, AuthEmailCodeNotification::class);
});

it('changes the password keeping only the device that asked', function () {
    $user = User::factory()->create();
    $user->createToken('tablet');
    $headers = bearer($user);

    $this->putJson(route('api.v1.password.update'), [
        'current_password' => 'password',
        'password' => 'N3w-Passw0rd!',
        'password_confirmation' => 'N3w-Passw0rd!',
    ], $headers)->assertNoContent();

    expect($user->tokens()->count())->toBe(1);
});

it('signs out the app when the other sessions are revoked from the web', function () {
    $user = User::factory()->create();
    $user->createToken('phone');

    app(ActiveSessionService::class)->revokeOtherUserSessions($user, 'current-session');

    expect($user->tokens()->count())->toBe(0);
});

it('deletes the account and its tokens after confirming the password', function () {
    $user = User::factory()->create();
    $headers = bearer($user);

    $this->deleteJson(route('api.v1.profile.destroy'), ['password' => 'wrong'], $headers)->assertJsonValidationErrors('password');
    $this->deleteJson(route('api.v1.profile.destroy'), ['password' => 'password'], $headers)->assertNoContent();

    expect($user->fresh())->toBeNull()
        ->and(PersonalAccessToken::query()->count())->toBe(0);
});

it('keeps name and surname apart when the app updates the profile', function () {
    $user = User::factory()->create();

    $this->putJson(route('api.v1.profile.update'), [
        'name' => 'Grace Hopper',
        'first_name' => 'Grace',
        'last_name' => 'Hopper',
        'email' => $user->email,
    ], bearer($user))->assertSuccessful();

    expect($user->refresh()->only('name', 'surname'))->toBe(['name' => 'Grace', 'surname' => 'Hopper']);
});
