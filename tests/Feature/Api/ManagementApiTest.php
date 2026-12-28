<?php

use App\Models\Account;
use App\Models\Category;
use App\Models\TrackedItem;
use App\Models\User;
use Spatie\Permission\Models\Role;

function managerHeaders(User $user): array
{
    $user->assignRole(Role::findOrCreate('user'));

    return ['Authorization' => 'Bearer '.$user->createToken('iOS')->plainTextToken];
}

it('manages categories with the web rules', function () {
    $user = User::factory()->create();
    $headers = managerHeaders($user);
    $payload = ['name' => 'Casa', 'direction_type' => 'expense', 'group_type' => 'expense'];

    $this->postJson(route('api.v1.categories.store'), $payload, $headers)->assertSuccessful();
    $category = Category::query()->where('user_id', $user->id)->where('name', 'Casa')->firstOrFail();

    $this->postJson(route('api.v1.categories.store'), $payload, $headers)->assertJsonValidationErrors('name');

    $this->patchJson(route('api.v1.categories.update', $category->uuid), [
        ...$payload, 'name' => 'Abitazione', 'slug' => $category->slug, 'is_active' => true, 'is_selectable' => true,
    ], $headers)->assertSuccessful()->assertJsonStructure(['message']);

    $this->patchJson(route('api.v1.categories.toggle-active', $category->uuid), [], $headers)->assertSuccessful();
    expect($category->refresh()->name)->toBe('Abitazione')->and($category->is_active)->toBeFalse();

    $this->getJson(route('api.v1.categories.index'), $headers)
        ->assertSuccessful()
        ->assertJsonPath('categories.flat.0.uuid', $category->uuid);

    $this->deleteJson(route('api.v1.categories.destroy', $category->uuid), [], $headers)->assertSuccessful();
    expect(Category::query()->whereKey($category->id)->exists())->toBeFalse();
});

it('manages accounts and tracked items', function () {
    $user = User::factory()->create();
    $headers = managerHeaders($user);
    $account = createTestAccount($user);
    $user->years()->create(['year' => now()->year]);

    $this->getJson(route('api.v1.accounts.index'), $headers)
        ->assertSuccessful()
        ->assertJsonPath('accounts.data.0.uuid', $account->uuid)
        ->assertJsonStructure(['options' => ['account_types', 'currencies', 'banks']]);

    $this->patchJson(route('api.v1.accounts.set-default', $account->uuid), [], $headers)->assertSuccessful();
    expect($account->refresh()->is_default)->toBeTrue();

    $this->postJson(route('api.v1.accounts.store'), [
        'name' => 'Risparmi',
        'account_type_uuid' => $account->accountType->uuid,
        'currency' => 'EUR',
        'opening_balance' => 100,
        'opening_balance_direction' => 'positive',
        'opening_balance_date' => now()->toDateString(),
    ], $headers)->assertSuccessful();
    expect(Account::query()->where('user_id', $user->id)->where('name', 'Risparmi')->exists())->toBeTrue();

    $this->postJson(route('api.v1.tracked-items.store'), ['name' => 'Auto'], $headers)->assertSuccessful();
    $item = TrackedItem::query()->where('user_id', $user->id)->where('name', 'Auto')->firstOrFail();
    $this->patchJson(route('api.v1.tracked-items.toggle-active', $item->uuid), [], $headers)->assertSuccessful();
    expect($item->refresh()->is_active)->toBeFalse();
    $this->deleteJson(route('api.v1.tracked-items.destroy', $item->uuid), [], $headers)->assertSuccessful();
});

it('never touches the data of another user', function () {
    $other = User::factory()->create();
    $account = createTestAccount($other);
    $category = Category::query()->create([
        'user_id' => $other->id, 'name' => 'Altrui', 'slug' => 'altrui',
        'direction_type' => 'expense', 'group_type' => 'expense', 'is_active' => true, 'is_selectable' => true,
    ]);
    $headers = managerHeaders(User::factory()->create());

    $this->deleteJson(route('api.v1.accounts.destroy', $account->uuid), [], $headers)->assertNotFound();
    $this->patchJson(route('api.v1.categories.toggle-active', $category->uuid), [], $headers)->assertNotFound();
    expect($account->fresh())->not->toBeNull()->and($category->fresh()->is_active)->toBeTrue();
});
