<?php

use App\Http\Middleware\HandleInertiaRequests;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Http\Request;
use Inertia\Testing\AssertableInertia as Assert;

test('guests receive none of the user bound shared data', function () {
    $request = Request::create('/dashboard');
    $request->setUserResolver(fn () => null);
    $request->setLaravelSession(app('session.store'));

    $shared = app(HandleInertiaRequests::class)->share($request);
    $middleware = app(HandleInertiaRequests::class);
    $resolve = fn (string $method): mixed => (new ReflectionMethod($middleware, $method))->invoke($middleware, $request);

    expect($resolve('resolveTransactionsNavigation'))->toBeNull()
        ->and($resolve('sharedNotificationInbox'))->toBeNull()
        ->and($resolve('sharedSessionWarning'))->toBeNull()
        ->and($resolve('sharedEntrySearch'))->toBeNull()
        ->and($resolve('hasSharedCategories'))->toBeFalse()
        ->and($shared)->toBeArray();
});

test('admin pages carry no contextual help', function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    $admin = User::factory()->create();
    $admin->assignRole('admin');

    $this->actingAs($admin)->get(route('admin.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->missing('contextualHelp')->missing('entrySearch'));
});
