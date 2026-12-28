<?php

use App\Services\Security\RecaptchaV3Verifier;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    Exceptions::fake();
    config(['recaptcha.enabled' => true, 'recaptcha.secret_key' => 'secret', 'recaptcha.verify_url' => 'https://example.test/verify', 'recaptcha.expected_hostnames' => ['app.test']]);
});

function g7RecaptchaMessage(string $token = 'token'): ?string
{
    try {
        app(RecaptchaV3Verifier::class)->assertValid(Request::create('/', 'POST', ['recaptcha_token' => $token]), 'login');
    } catch (ValidationException $exception) {
        return $exception->errors()['recaptcha_token'][0];
    }

    return null;
}

test('a missing token or secret fails without calling the service', function () {
    Http::fake();
    expect(g7RecaptchaMessage('  '))->toBe(__('auth.recaptcha_required'));
    config(['recaptcha.secret_key' => '']);
    expect(g7RecaptchaMessage())->toBe(__('auth.recaptcha_failed'));
    Http::assertNothingSent();
});

test('transport errors and rejected or hostless responses fail closed', function (Closure $response) {
    Http::fake(['*' => $response]);

    expect(g7RecaptchaMessage())->toBe(__('auth.recaptcha_failed'));
})->with([
    'connection error' => [fn () => fn () => throw new ConnectionException('down')],
    'unsuccessful verification' => [fn () => fn () => Http::response(['success' => false, 'error-codes' => ['invalid-input-response']])],
    'missing hostname' => [fn () => fn () => Http::response(['success' => true, 'action' => 'login', 'score' => 0.9])],
]);
