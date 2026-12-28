<?php

use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Laravel\Fortify\Features;
use Spatie\Permission\PermissionRegistrar;

beforeEach(function () {
    app()[PermissionRegistrar::class]->forgetCachedPermissions();
    $this->seed(RolesAndPermissionsSeeder::class);
});

test('json sign in answers without content and keeps the user language', function () {
    $user = User::factory()->create(['locale' => 'en']);

    $this->postJson(route('login.store'), ['email' => $user->email, 'password' => 'password'])
        ->assertNoContent()
        ->assertSessionHas('locale', 'en');

    $this->assertAuthenticatedAs($user);
});

test('json registration answers created', function () {
    $this->skipUnlessFortifyFeature(Features::registration());

    $this->postJson(route('register.store'), [
        'name' => 'Test', 'surname' => 'User', 'email' => 'json-register@example.com',
        'password' => 'Sup3r-Secret-Pa55!', 'password_confirmation' => 'Sup3r-Secret-Pa55!',
    ])->assertCreated();

    $this->assertAuthenticated();
});
