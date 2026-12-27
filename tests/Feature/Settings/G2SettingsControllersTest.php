<?php

use App\Enums\AccountBalanceNatureEnum;
use App\Enums\AccountMembershipRoleEnum;
use App\Enums\AccountMembershipStatusEnum;
use App\Enums\NotificationAudienceEnum;
use App\Enums\NotificationPreferenceModeEnum;
use App\Models\Account;
use App\Models\AccountMembership;
use App\Models\AccountType;
use App\Models\Bank;
use App\Models\Budget;
use App\Models\Category;
use App\Models\CommunicationCategory;
use App\Models\DeviceToken;
use App\Models\TrackedItem;
use App\Models\TrackedItemAlias;
use App\Models\User;
use App\Models\UserBank;
use App\Services\Categories\CategoryFoundationService;
use App\Services\TrackedItems\TrackedItemResolver;
use Database\Seeders\CommunicationCategorySeeder;
use Database\Seeders\CommunicationTemplateSeeder;
use Database\Seeders\NotificationTopicSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Support\ViewErrorBag;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\PermissionRegistrar;

beforeEach(function () {
    app()[PermissionRegistrar::class]->forgetCachedPermissions();
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->user = User::factory()->create(['email_verified_at' => now(), 'locale' => 'it']);
    $this->actingAs($this->user);
});

function g2Category(User $user, ?Category $parent = null, array $attributes = []): Category
{
    return Category::query()->create([
        'user_id' => $user->id,
        'parent_id' => $parent?->id,
        'name' => 'Cat '.Str::random(8),
        'slug' => Str::lower(Str::random(12)),
        'direction_type' => 'expense',
        'group_type' => 'expense',
        'is_active' => true,
        'is_selectable' => true,
        ...$attributes,
    ]);
}

function g2CategoryPayload(Category $category, array $overrides = []): array
{
    return [
        'name' => $category->name,
        'slug' => $category->slug,
        'direction_type' => 'expense',
        'group_type' => 'expense',
        'is_active' => true,
        'is_selectable' => true,
        ...$overrides,
    ];
}

function g2Item(User $user, ?TrackedItem $parent = null, array $attributes = []): TrackedItem
{
    return TrackedItem::query()->create([
        'user_id' => $user->id,
        'parent_id' => $parent?->id,
        'name' => 'Item '.Str::random(8),
        'slug' => Str::lower(Str::random(12)),
        'is_active' => true,
        ...$attributes,
    ]);
}

function g2Errors(): string
{
    $errors = session('errors');

    return $errors instanceof ViewErrorBag ? implode(' ', $errors->all()) : implode(' ', Arr::flatten((array) $errors));
}

/* Categories */

it('returns the category catalog as json', function () {
    g2Category($this->user, null, ['name' => 'Viaggi']);

    $this->getJson(route('categories.edit'))->assertOk()->assertJsonPath('categories.flat.0.name', 'Viaggi');
});

it('keeps the classification of system categories locked', function () {
    $system = g2Category($this->user, null, ['is_system' => true]);
    $url = route('categories.update', $system->uuid);

    $this->patch($url, g2CategoryPayload($system, ['group_type' => 'bill']))->assertSessionHasErrors('group_type');
    $this->patch($url, g2CategoryPayload($system, ['is_selectable' => false]))->assertSessionHasErrors('is_selectable');

    expect($system->fresh())->group_type->value->toBe('expense')->is_selectable->toBeTrue();
});

it('moves the budgets of a category that becomes a parent to its first child', function () {
    $parent = g2Category($this->user);
    $child = g2Category($this->user);
    $budget = Budget::query()->create(['user_id' => $this->user->id, 'category_id' => $parent->id, 'year' => 2026, 'month' => 1, 'amount' => 50, 'budget_type' => 'limit']);

    $this->patch(route('categories.update', $child->uuid), g2CategoryPayload($child, ['parent_uuid' => $parent->uuid]))
        ->assertSessionHasNoErrors();

    expect($child->fresh()->parent_id)->toBe($parent->id)
        ->and($budget->fresh()->category_id)->toBe($child->id);
});

it('cascades deactivation and requires the parent to be active before a child', function () {
    $root = g2Category($this->user);
    $child = g2Category($this->user, $root);

    $this->patch(route('categories.update', $root->uuid), g2CategoryPayload($root, ['is_active' => false]))->assertSessionHasNoErrors();
    expect($child->fresh()->is_active)->toBeFalse();

    $this->patch(route('categories.toggle-active', $child->uuid))->assertSessionHasErrors('toggle');
    $this->patch(route('categories.toggle-active', $root->uuid))->assertSessionHas('success', __('categories.flash.activated'));
});

it('marks restored default names as not custom', function (string $column) {
    $root = CategoryFoundationService::definitions('it')[0];
    $child = collect(CategoryFoundationService::defaultChildDefinitions('it'))->flatten(1)->first();
    [$attributes, $default] = $column === 'foundation_key'
        ? [['foundation_key' => $root['foundation_key']], CategoryFoundationService::localizedRootName($root['foundation_key'], 'it')]
        : [['slug' => $child['slug']], CategoryFoundationService::localizedChildName($child['slug'], 'it')];
    $category = g2Category($this->user, null, [...$attributes, 'name' => 'Personalizzata', 'name_is_custom' => true]);

    $this->patch(route('categories.update', $category->uuid), g2CategoryPayload($category, ['name' => $default]))->assertSessionHasNoErrors();

    expect($category->fresh())->name->toBe($default)->name_is_custom->toBeFalse();
})->with(['foundation_key', 'slug']);

it('reports children and repeated usage as deletion blockers', function (int $children, string $key) {
    $root = g2Category($this->user);
    foreach (range(1, $children) as $ignored) {
        g2Category($this->user, $root);
    }
    foreach ([1, 2] as $month) {
        Budget::query()->create(['user_id' => $this->user->id, 'category_id' => $root->id, 'year' => 2026, 'month' => $month, 'amount' => 1, 'budget_type' => 'limit']);
    }

    $this->delete(route('categories.destroy', $root->uuid))
        ->assertSessionHasErrors('delete');
    $error = g2Errors();

    expect($error)->toContain(__($key, ['count' => $children]))->toContain('2')
        ->and($root->fresh())->not->toBeNull();
})->with([[1, 'categories.blocking_reasons.child_one'], [2, 'categories.blocking_reasons.child_many']]);

it('validates the parent reference and sibling names of categories', function () {
    $root = g2Category($this->user);
    $sibling = g2Category($this->user, $root, ['name' => 'Gemella']);
    $other = g2Category($this->user, $root);
    $invalid = __('ui.the_selected_parent_category_is_invalid_2bd73faa');

    $this->patch(route('categories.update', $other->uuid), g2CategoryPayload($other, ['parent_uuid' => (string) Str::uuid()]))
        ->assertSessionHasErrors(['parent_id' => $invalid]);
    $this->patch(route('categories.update', $other->uuid), g2CategoryPayload($other, ['parent_uuid' => $root->uuid, 'name' => 'Gemella']))
        ->assertSessionHasErrors('name');
    $this->post(route('categories.store'), g2CategoryPayload($other, ['name' => 'Nuova', 'slug' => 'nuova', 'parent_uuid' => (string) Str::uuid()]))
        ->assertSessionHasErrors(['parent_id' => $invalid]);

    expect($sibling->fresh()->name)->toBe('Gemella')
        ->and(Category::query()->where('name', 'Nuova')->exists())->toBeFalse();
});

/* Tracked items */

it('refuses duplicate names anywhere in the same catalog', function () {
    $parent = g2Item($this->user);
    g2Item($this->user, $parent, ['name' => 'Panda']);
    $other = g2Item($this->user);
    $message = __('ui.an_item_with_this_name_already_exists_in_this_catalog_a14e96ec');

    $this->post(route('tracked-items.store'), ['name' => 'Panda', 'is_active' => true])
        ->assertSessionHasErrors(['name' => $message]);
    $this->patch(route('tracked-items.update', $other->uuid), ['name' => 'Panda', 'is_active' => true])
        ->assertSessionHasErrors(['name' => $message]);

    expect(TrackedItem::query()->where('name', 'Panda')->count())->toBe(1);
});

it('cascades tracked item deactivation and protects children of inactive parents', function () {
    $root = g2Item($this->user);
    $child = g2Item($this->user, $root);

    $this->patch(route('tracked-items.update', $root->uuid), ['name' => $root->name, 'slug' => $root->slug, 'is_active' => false])
        ->assertSessionHasNoErrors();
    expect($child->fresh()->is_active)->toBeFalse();

    $this->patch(route('tracked-items.toggle-active', $child->uuid))->assertSessionHasErrors('toggle');
    $this->patch(route('tracked-items.toggle-active', $root->uuid))->assertSessionHas('success', __('tracked_items.flash.activated'));
});

it('treats permanent aliases and their canonical items as retained', function () {
    $alias = TrackedItemAlias::factory()->create(['created_by_user_id' => $this->user->id]);
    $source = TrackedItem::query()->findOrFail($alias->source_tracked_item_id);
    $canonical = TrackedItem::query()->findOrFail($alias->canonical_tracked_item_id);

    $this->patch(route('tracked-items.toggle-active', $source->uuid))->assertSessionHasErrors('toggle');
    $this->delete(route('tracked-items.destroy', $source->uuid))->assertSessionHasErrors('delete');
    $this->delete(route('tracked-items.destroy', $canonical->uuid))->assertSessionHasErrors('delete');
    $this->get(route('tracked-items.edit'))
        ->assertInertia(fn (Assert $page) => $page->where(
            'trackedItems.flat',
            fn ($items) => collect($items)->every(fn ($item) => $item['is_deletable'] === false),
        ));

    expect($source->fresh()->is_active)->toBeFalse()->and($canonical->fresh())->not->toBeNull();
});

it('pluralises tracked item deletion blockers', function (int $children, string $key) {
    $root = g2Item($this->user);
    foreach (range(1, $children) as $ignored) {
        g2Item($this->user, $root);
    }
    $account = userAccount($this->user);
    userTransaction($this->user, $account, ['tracked_item_id' => $root->id]);
    userTransaction($this->user, $account, ['tracked_item_id' => $root->id]);

    $this->delete(route('tracked-items.destroy', $root->uuid));
    $error = g2Errors();

    expect($error)
        ->toContain(__($key, ['count' => $children]))
        ->toContain(__('tracked_items.blocking_reasons.used_many', ['count' => 2, 'label' => __('tracked_items.blocking_labels.transactions')]));
})->with([[1, 'tracked_items.blocking_reasons.child_one'], [2, 'tracked_items.blocking_reasons.child_many']]);

it('refuses to materialize unknown or unmappable personal references into a shared account', function () {
    $account = userAccount($this->user);
    AccountMembership::query()->create([
        'account_id' => $account->id, 'user_id' => User::factory()->create()->id,
        'role' => AccountMembershipRoleEnum::EDITOR, 'status' => AccountMembershipStatusEnum::ACTIVE,
        'granted_by_user_id' => $this->user->id, 'joined_at' => now(),
    ]);
    $uncategorised = g2Item($this->user);
    $message = __('tracked_items.sharedBridge.validation.unavailable');

    foreach ([(string) Str::uuid(), $uncategorised->uuid] as $uuid) {
        $this->post(route('tracked-items.materialize', $account->uuid), ['source_tracked_item_uuid' => $uuid])
            ->assertSessionHasErrors(['source_tracked_item_uuid' => $message]);
    }

    expect(TrackedItem::query()->where('account_id', $account->id)->exists())->toBeFalse();
});

it('validates tracked item parents, sibling names and categories', function () {
    $parent = g2Item($this->user);
    g2Item($this->user, $parent, ['name' => 'Alfa']);
    $item = g2Item($this->user);
    $url = route('tracked-items.update', $item->uuid);
    $invalid = __('ui.the_selected_parent_item_is_invalid_75775810');

    $this->patch($url, ['name' => 'Beta', 'is_active' => true, 'parent_uuid' => (string) Str::uuid()])
        ->assertSessionHasErrors(['parent_id' => $invalid]);
    $this->post(route('tracked-items.store'), ['name' => 'Gamma', 'is_active' => true, 'parent_uuid' => (string) Str::uuid()])
        ->assertSessionHasErrors(['parent_id' => $invalid]);
    $this->patch($url, ['name' => 'Alfa', 'is_active' => true, 'parent_uuid' => $parent->uuid])
        ->assertSessionHasErrors('name');
    $this->patch($url, ['name' => 'Delta', 'is_active' => true, 'category_uuids' => [(string) Str::uuid()]])
        ->assertSessionHasErrors('category_uuids');
    expect($item->fresh()->parent_id)->toBeNull();

    $this->patch($url, ['name' => 'Delta', 'is_active' => true, 'parent_uuid' => $parent->uuid])->assertSessionHasNoErrors();
    expect($item->fresh())->parent_id->toBe($parent->id)->name->toBe('Delta');
});

it('rechecks name uniqueness under the catalog lock against a concurrent insert', function (string $method) {
    $item = g2Item($this->user, null, ['name' => 'Originale']);
    $resolver = Mockery::mock(TrackedItemResolver::class)->makePartial();
    $resolver->shouldReceive('inCatalog')->once()->andReturnUsing(function (int $userId, ?int $accountId, Closure $callback) {
        g2Item($this->user, null, ['name' => 'Conteso']);

        return $callback();
    });
    app()->instance(TrackedItemResolver::class, $resolver);

    $url = $method === 'post' ? route('tracked-items.store') : route('tracked-items.update', $item->uuid);

    $this->{$method}($url, ['name' => 'Conteso', 'is_active' => true])
        ->assertSessionHasErrors(['name' => __('ui.an_item_with_this_name_already_exists_in_this_catalog_a14e96ec')]);

    expect(TrackedItem::query()->where('name', 'Conteso')->count())->toBe(1)
        ->and($item->fresh()->name)->toBe('Originale');
})->with(['post', 'patch']);

/* Accounts and banks */

it('serves accounts and banks as json with custom bank names and raw unknown currencies', function () {
    $userBank = UserBank::query()->create(['user_id' => $this->user->id, 'name' => 'Banca di casa', 'slug' => 'casa', 'is_custom' => true, 'is_active' => true]);
    userAccount($this->user, ['user_bank_id' => $userBank->id, 'currency' => 'XXX', 'currency_code' => 'XXX']);

    $this->getJson(route('accounts.edit'))
        ->assertOk()
        ->assertJsonPath('accounts.data.0.bank.display_name', 'Banca di casa')
        ->assertJsonPath('accounts.data.0.currency_label', 'XXX')
        ->assertJsonPath('options.banks.0.display_name', 'Banca di casa');
    $this->getJson(route('banks.edit'))->assertOk()->assertSee('Banca di casa');
});

it('keeps the protected cash account active and of its own type on update', function () {
    $cashType = AccountType::query()->firstOrCreate(['code' => 'cash_account'], ['name' => 'Cash', 'balance_nature' => AccountBalanceNatureEnum::ASSET->value]);
    $paymentType = AccountType::query()->firstOrCreate(['code' => 'payment_account'], ['name' => 'Pay', 'balance_nature' => AccountBalanceNatureEnum::ASSET->value]);
    $cash = userAccount($this->user, ['name' => 'Cassa contanti', 'account_type_id' => $cashType->id]);

    $this->patch(route('accounts.update', $cash->uuid), [
        'name' => 'Cassa contanti',
        'account_type_uuid' => $paymentType->uuid,
        'currency' => $cash->currency,
        'is_manual' => true,
        'is_active' => false,
        'is_reported' => true,
        'is_default' => false,
    ])->assertSessionHasNoErrors();

    expect($cash->fresh())->is_active->toBeTrue()->account_type_id->toBe($cashType->id);
});

it('clears the default flag of a deactivated account and announces reactivation', function () {
    $account = userAccount($this->user, ['is_default' => true]);

    $this->patch(route('accounts.toggle-active', $account->uuid))->assertSessionHas('success', __('accounts.flash.deactivated'));
    expect($account->fresh())->is_active->toBeFalse()->is_default->toBeFalse();

    $this->patch(route('accounts.toggle-active', $account->uuid))->assertSessionHas('success', __('accounts.flash.activated'));
    expect($account->fresh()->is_active)->toBeTrue();
});

it('blocks deleting an account that pays credit cards', function (int $cards, string $key) {
    $account = userAccount($this->user);
    $cardType = AccountType::query()->firstOrCreate(['code' => 'credit_card'], ['name' => 'Card', 'balance_nature' => AccountBalanceNatureEnum::LIABILITY->value]);
    foreach (range(1, $cards) as $ignored) {
        userAccount($this->user, ['account_type_id' => $cardType->id, 'settings' => ['linked_payment_account_id' => $account->id]]);
    }

    $this->delete(route('accounts.destroy', $account->uuid));
    $error = g2Errors();

    expect($error)->toContain(__($key, ['count' => $cards]))
        ->and($account->fresh())->not->toBeNull();
})->with([[1, 'ui.it_is_linked_as_the_payment_account_for_1_credit_card_1f017ab8'], [2, 'ui.account_used_by_cards']]);

it('protects catalog banks, toggles custom ones and counts linked accounts', function () {
    $bank = Bank::query()->create(['name' => 'Catalog', 'slug' => 'catalog-g2', 'country_code' => 'IT', 'is_active' => true]);
    $catalog = UserBank::query()->create(['user_id' => $this->user->id, 'bank_id' => $bank->id, 'name' => 'Catalog', 'slug' => 'catalog-g2', 'is_custom' => false, 'is_active' => true]);
    $custom = UserBank::query()->create(['user_id' => $this->user->id, 'name' => 'Mine', 'slug' => 'mine', 'is_custom' => true, 'is_active' => false]);
    userAccount($this->user, ['user_bank_id' => $custom->id]);
    userAccount($this->user, ['user_bank_id' => $custom->id]);

    $this->patch(route('banks.update', $catalog->uuid), ['name' => 'Renamed', 'is_active' => true])->assertSessionHasErrors('name');
    $this->patch(route('banks.toggle-active', $custom->uuid))->assertSessionHas('success', __('settings.banks.flash.activated'));

    $this->delete(route('banks.destroy', $custom->uuid));
    $error = g2Errors();

    expect($catalog->fresh()->name)->toBe('Catalog')
        ->and($error)->toContain(__('settings.banks.delete_reasons.account_many', ['count' => 2]));
});

it('creates a bank without provisioning a base account when not requested', function () {
    $bank = Bank::query()->create(['name' => 'Plain', 'slug' => 'plain-g2', 'country_code' => 'IT', 'is_active' => true]);

    $this->post(route('banks.store'), ['mode' => 'catalog', 'bank_uuid' => $bank->uuid, 'is_active' => true, 'create_base_account' => false])
        ->assertSessionHasNoErrors();

    expect(UserBank::query()->where('user_id', $this->user->id)->exists())->toBeTrue()
        ->and(Account::query()->where('user_id', $this->user->id)->whereNotNull('user_bank_id')->exists())->toBeFalse();
});

it('creates a custom bank without a base account and names orphaned catalog banks', function () {
    $this->post(route('banks.store'), ['mode' => 'custom', 'name' => 'Cassa rurale', 'is_active' => true, 'create_base_account' => false])
        ->assertSessionHas('success', __('settings.banks.flash.custom_created'));
    UserBank::query()->create(['user_id' => $this->user->id, 'bank_id' => null, 'name' => 'Dismessa', 'slug' => 'dismessa', 'is_custom' => false, 'is_active' => true]);

    $banks = $this->getJson(route('banks.edit'))->assertOk()->getContent();

    expect($banks)->toContain('"display_name":"Dismessa"')
        ->and(Account::query()->where('user_id', $this->user->id)->whereNotNull('user_bank_id')->exists())->toBeFalse();
});

/* Profile */

it('lists configurable categories that have no topic and skips them when saving preferences', function () {
    $this->seed(NotificationTopicSeeder::class);
    $this->seed(CommunicationTemplateSeeder::class);
    $this->seed(CommunicationCategorySeeder::class);
    $template = CommunicationCategory::query()->whereHas('channelTemplates', fn ($q) => $q->where('is_default', true)->where('channel', 'mail'))->firstOrFail();
    $custom = CommunicationCategory::query()->create([
        'key' => 'custom.g2', 'name' => 'Custom G2', 'description' => 'Custom description', 'is_active' => true,
        'audience' => NotificationAudienceEnum::USER, 'preference_mode' => NotificationPreferenceModeEnum::USER_CONFIGURABLE,
        'delivery_mode' => $template->delivery_mode, 'context_type' => $template->context_type,
    ]);
    $mapping = $template->channelTemplates()->where('channel', 'mail')->firstOrFail()->replicate();
    $mapping->forceFill(['uuid' => (string) Str::uuid(), 'communication_category_id' => $custom->id, 'is_default' => true, 'is_active' => true])->save();

    $this->get(route('profile.edit'))->assertInertia(fn (Assert $page) => $page->where(
        'notification_preferences.categories',
        fn ($categories) => collect($categories)->firstWhere('key', 'custom.g2')['label'] === 'Custom G2'
            && collect($categories)->firstWhere('key', 'custom.g2')['description'] === 'Custom description',
    ));

    $this->patch(route('settings.profile.notification-preferences.update'), [
        'categories' => [['uuid' => $custom->uuid, 'email_enabled' => true]],
    ])->assertSessionHasNoErrors();

    expect($this->user->notificationPreferences()->count())->toBe(0);
});

it('flags and logs a browser token that differs from the stored one', function () {
    config(['features.push_notifications.enabled' => true, 'features.push_notifications.profile_enabled' => true]);
    DeviceToken::factory()->create(['user_id' => $this->user->id, 'platform' => 'web', 'device_identifier' => 'dev-1', 'token' => 'old-token', 'is_active' => true]);
    Log::spy();

    $this->postJson(route('settings.profile.push-tokens.status'), ['platform' => 'web', 'token' => 'new-token', 'device_identifier' => 'dev-1'])
        ->assertOk()
        ->assertJsonPath('push.token_mismatch', true);

    Log::shouldHaveReceived('info')->withArgs(fn (string $message, array $context = []) => $message === 'Push device token mismatch detected.'
        && ! str_contains(json_encode($context), 'new-token'))->once();
});

it('refuses a test push without a registered device or while one is in flight', function () {
    config(['features.push_notifications.enabled' => true, 'features.push_notifications.profile_enabled' => true]);
    $payload = ['platform' => 'web', 'token' => 'tok', 'device_identifier' => 'dev-1'];

    $this->postJson(route('settings.profile.push-tokens.test'), $payload)
        ->assertUnprocessable()
        ->assertJsonPath('message', __('settings.profile.push_web.flash.test_device_missing'));

    $device = DeviceToken::factory()->create(['user_id' => $this->user->id, 'platform' => 'web', 'device_identifier' => 'dev-1', 'token' => 'tok', 'is_active' => true]);
    $lock = Cache::lock(sprintf('push-test:%s:%s', $this->user->id, $device->id), 15);
    $lock->get();

    $this->postJson(route('settings.profile.push-tokens.test'), $payload)
        ->assertTooManyRequests()
        ->assertJsonPath('message', __('settings.profile.push_web.flash.test_recently_requested'));
});

it('revokes every other session of the user', function () {
    foreach (['other-a', 'other-b'] as $id) {
        DB::table('sessions')->insert(['id' => $id, 'user_id' => $this->user->id, 'payload' => '', 'last_activity' => now()->timestamp]);
    }

    $this->delete(route('settings.profile.sessions.destroy-others'))
        ->assertRedirect(route('profile.edit'))
        ->assertSessionHas('success', __('settings.profile.active_sessions.flash.others_revoked', ['count' => 2]));

    expect(DB::table('sessions')->where('user_id', $this->user->id)->count())->toBe(0);
});
