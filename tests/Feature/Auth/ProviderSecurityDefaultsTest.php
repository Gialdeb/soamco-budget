<?php

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\Rules\Password;
use Laravel\Fortify\Fortify;

test('production requires strong passwords while other environments use the framework default', function () {
    expect(Password::default()->appliedRules()['min'])->toBe(8);

    app()->detectEnvironment(fn () => 'production');

    expect(Password::default()->appliedRules())->toMatchArray([
        'min' => 12, 'mixedCase' => true, 'letters' => true, 'numbers' => true, 'symbols' => true, 'uncompromised' => true,
    ]);
});

test('signing in with an unknown email resolves no user', function () {
    $callback = Fortify::$authenticateUsingCallback;

    expect($callback(Request::create('/login', 'POST', ['email' => 'nobody@example.com', 'password' => 'secret'])))->toBeNull();
});

test('two factor attempts are limited per pending login', function () {
    $request = Request::create('/two-factor-challenge', 'POST');
    $request->setLaravelSession(app('session.store'));
    $request->session()->put('login.id', 42);

    $limit = RateLimiter::limiter('two-factor')($request);

    expect($limit->maxAttempts)->toBe(5)->and($limit->key)->toBe(42);
});

test('horizon is open locally and otherwise restricted to administrators', function () {
    $plain = User::factory()->create();

    expect(Gate::forUser(null)->allows('viewHorizon'))->toBeFalse()
        ->and(Gate::forUser($plain)->allows('viewHorizon'))->toBeFalse();

    app()->detectEnvironment(fn () => 'local');
    expect(Gate::forUser(null)->allows('viewHorizon'))->toBeTrue();
});
