<?php

use App\Models\User;
use App\Models\UserYear;

it('opens, closes, activates and deletes years with the web rules', function () {
    $user = User::factory()->create();
    $headers = managerHeaders($user);
    $previous = now()->year - 1;

    $this->postJson(route('api.v1.years.store'), ['year' => $previous], $headers)->assertSuccessful();
    $this->postJson(route('api.v1.years.store'), ['year' => now()->year], $headers)->assertSuccessful();
    $current = UserYear::query()->where('user_id', $user->id)->where('year', now()->year)->firstOrFail();

    $this->patchJson(route('api.v1.years.activate', $current->uuid), [], $headers)->assertSuccessful();

    $this->getJson(route('api.v1.years.index'), $headers)
        ->assertSuccessful()
        ->assertJsonPath('years.summary.active_year', now()->year)
        ->assertJsonPath('years.data.0.is_deletable', false);

    $first = UserYear::query()->where('user_id', $user->id)->where('year', $previous)->firstOrFail();
    $this->patchJson(route('api.v1.years.update', $first->uuid), ['is_closed' => true], $headers)->assertSuccessful();
    expect($first->refresh()->is_closed)->toBeTrue();

    $this->deleteJson(route('api.v1.years.destroy', $current->uuid), [], $headers)->assertUnprocessable();
    $this->deleteJson(route('api.v1.years.destroy', $first->uuid), [], $headers)->assertSuccessful();
    expect(UserYear::query()->whereKey($first->id)->exists())->toBeFalse();
});

it('hides the years of other users', function () {
    $owner = User::factory()->create();
    $year = $owner->years()->create(['year' => now()->year]);

    $this->deleteJson(route('api.v1.years.destroy', $year->uuid), [], managerHeaders(User::factory()->create()))
        ->assertNotFound();
});
