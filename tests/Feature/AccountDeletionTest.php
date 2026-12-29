<?php

use App\Models\TrackedItem;
use App\Models\User;
use App\Services\Accounts\DeleteUserAccountService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

test('how to delete an account is public and indexable', function () {
    $this->get(route('account-deletion'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('legal/AccountDeletion')
            ->where('publicSeo.canonical_url', route('account-deletion'))
        );

    expect(route('account-deletion', absolute: false))->toBe('/account/delete');
});

test('deleting an account removes its files and leaves those of others', function () {
    Storage::fake('local');
    Storage::fake('public');
    $user = User::factory()->create(['avatar_path' => 'avatars/gone/me.jpg']);
    $other = User::factory()->create();
    Storage::disk('public')->put('avatars/gone/me.jpg', 'x');
    Storage::disk('local')->put("imports/{$user->id}/bank.csv", 'x');
    Storage::disk('local')->put("imports/{$other->id}/bank.csv", 'x');

    app(DeleteUserAccountService::class)->delete($user);

    Storage::disk('public')->assertMissing('avatars/gone/me.jpg');
    Storage::disk('local')->assertMissing("imports/{$user->id}/bank.csv");
    Storage::disk('local')->assertExists("imports/{$other->id}/bank.csv");
});

test('an account with data in every area can be deleted, leaving no row behind', function () {
    $this->seed(DatabaseSeeder::class);
    Storage::fake('local');
    config(['features.credits_debts.enabled' => true]);
    $this->artisan('demo:seed')->assertSuccessful();
    $user = User::query()->where('email', 'demo@soamco.test')->sole();
    $partner = User::query()->where('email', 'partner.demo@soamco.test')->sole();
    $user->createToken('phone');
    $partnerAccounts = DB::table('accounts')->where('user_id', $partner->id)->count();

    app(DeleteUserAccountService::class)->delete($user);

    foreach (Schema::getTableListing(schemaQualified: false) as $table) {
        if (Schema::hasColumn($table, 'user_id')) {
            expect(DB::table($table)->where('user_id', $user->id)->count())->toBe(0, $table);
        }
    }

    expect($user->tokens()->count())->toBe(0)
        ->and(DB::table('accounts')->where('user_id', $partner->id)->count())->toBe($partnerAccounts);
});

test('merged references are erased with their catalog or handed to its owner', function () {
    $owner = User::factory()->create();
    $editor = User::factory()->create();
    $reference = fn (string $name, bool $active): TrackedItem => TrackedItem::query()->create(['user_id' => $owner->id, 'name' => $name, 'slug' => $name, 'is_active' => $active]);
    DB::table('tracked_item_aliases')->insert(['uuid' => (string) Str::uuid(), 'source_tracked_item_id' => $reference('old', false)->id, 'canonical_tracked_item_id' => $reference('new', true)->id, 'created_by_user_id' => $editor->id]);

    app(DeleteUserAccountService::class)->delete($editor);

    expect(DB::table('tracked_item_aliases')->value('created_by_user_id'))->toBe($owner->id)
        ->and(fn () => DB::transaction(fn () => DB::table('tracked_item_aliases')->delete()))->toThrow(QueryException::class, 'immutable');

    app(DeleteUserAccountService::class)->delete($owner);

    expect(DB::table('tracked_item_aliases')->count())->toBe(0);
});
