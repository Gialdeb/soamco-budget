<?php

use App\Actions\Sharing\RegisterUserFromAccountInvitationAction;
use App\Actions\Sharing\ResolveAccountInvitationAction;
use App\Concerns\CategoryValidationRules;
use App\Exceptions\CannotRegisterFromAccountInvitationException;
use App\Http\Requests\Settings\StoreAccountRequest;
use App\Models\Account;
use App\Models\AccountInvitation;
use App\Models\AccountType;
use App\Models\Bank;
use App\Models\Category;
use App\Models\Scope;
use App\Models\TrackedItem;
use App\Models\User;
use App\Models\UserBank;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

function g1AccountType(string $code): AccountType
{
    return AccountType::query()->firstOrCreate(
        ['code' => $code],
        ['name' => $code, 'balance_nature' => $code === 'credit_card' ? 'liability' : 'asset'],
    );
}

function g1UserBank(User $user, string $slug = 'g1-bank', bool $custom = true): UserBank
{
    return UserBank::query()->create([
        'user_id' => $user->id,
        'name' => $slug,
        'slug' => $slug,
        'is_custom' => $custom,
        'is_active' => true,
    ]);
}

function g1Category(User $user, string $name, ?Category $parent = null): Category
{
    return Category::query()->create([
        'user_id' => $user->id,
        'parent_id' => $parent?->id,
        'name' => $name,
        'slug' => Str::slug($name),
        'direction_type' => 'expense',
        'group_type' => 'expense',
        'is_active' => true,
        'is_selectable' => true,
    ]);
}

function g1Reference(User $user, string $name, ?TrackedItem $parent = null): TrackedItem
{
    return TrackedItem::query()->create([
        'user_id' => $user->id,
        'parent_id' => $parent?->id,
        'name' => $name,
        'slug' => Str::slug($name),
        'is_active' => true,
    ]);
}

/** @return array<string, mixed> */
function g1AccountPayload(string $type, array $overrides = []): array
{
    return array_replace([
        'name' => 'G1 account',
        'account_type_uuid' => g1AccountType($type)->uuid,
        'currency' => 'EUR',
        'opening_balance_direction' => 'positive',
        'is_active' => true,
        'is_reported' => true,
        'is_default' => false,
    ], $overrides);
}

test('account creation reports inconsistent input', function (Closure $payload, string $field) {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->post(route('accounts.store'), $payload($user))
        ->assertSessionHasErrors($field);

    expect(Account::query()->where('name', 'G1 account')->exists())->toBeFalse();
})->with([
    'unknown bank' => [fn (User $user) => g1AccountPayload('payment_account', ['user_bank_uuid' => (string) Str::uuid()]), 'user_bank_id'],
    'foreign scope' => [fn (User $user) => g1AccountPayload('payment_account', ['scope_id' => Scope::query()->create(['user_id' => User::factory()->create()->id, 'name' => 'Other', 'is_active' => true])->id]), 'scope_id'],
    'unknown scope' => [fn (User $user) => g1AccountPayload('payment_account', ['scope_uuid' => (string) Str::uuid()]), 'scope_id'],
    'missing account type' => [fn (User $user) => g1AccountPayload('payment_account', ['account_type_uuid' => null]), 'account_type_id'],
    'inactive default' => [fn (User $user) => g1AccountPayload('payment_account', ['is_default' => true, 'is_active' => false]), 'is_default'],
    'negative cash' => [fn (User $user) => g1AccountPayload('cash_account', ['opening_balance' => 10, 'opening_balance_direction' => 'negative', 'opening_balance_date' => now()->toDateString()]), 'opening_balance'],
    'unknown linked account on a card' => [fn (User $user) => g1AccountPayload('credit_card', ['user_bank_uuid' => g1UserBank($user)->uuid, 'settings' => ['statement_closing_day' => 5, 'payment_day' => 15, 'linked_payment_account_uuid' => (string) Str::uuid()]]), 'settings.linked_payment_account_uuid'],
    'card over its limit' => [fn (User $user) => g1AccountPayload('credit_card', ['current_balance' => -500, 'settings' => ['credit_limit' => 100]]), 'current_balance'],
    'card paid by another card' => [fn (User $user) => g1AccountPayload('credit_card', ['user_bank_uuid' => g1UserBank($user)->uuid, 'settings' => ['statement_closing_day' => 5, 'payment_day' => 15, 'linked_payment_account_uuid' => createTestAccount($user, ['account_type_id' => g1AccountType('credit_card')->id])->uuid]]), 'settings.linked_payment_account_uuid'],
]);

test('settings without a resolved account type are left untouched', function (?array $existing) {
    $request = StoreAccountRequest::create('/', 'POST');
    $request->setContainer(app());
    $request->setValidator(Validator::make(['settings' => ['credit_limit' => 10]], ['settings' => 'array']));

    expect($request->normalizedSettings($existing))->toBe($existing === [] ? null : $existing);
})->with([[null], [[]], [['auto_pay' => true]]]);

test('category requests reject unusable parents and blank names', function () {
    $user = User::factory()->create();
    $category = g1Category($user, 'Casa');
    $foreign = g1Category(User::factory()->create(), 'Altrui');

    $this->actingAs($user)
        ->post(route('categories.store'), ['name' => 'Luce', 'parent_id' => $foreign->id, 'direction_type' => 'expense', 'group_type' => 'expense'])
        ->assertSessionHasErrors(['parent_id' => __('ui.the_selected_parent_category_is_invalid_2bd73faa')]);

    $this->actingAs($user)
        ->patch(route('categories.update', $category), ['name' => 'Casa', 'parent_id' => $category->id, 'direction_type' => 'expense', 'group_type' => 'expense'])
        ->assertSessionHasErrors(['parent_id' => __('ui.a_category_cannot_be_its_own_parent_362a9b26')]);

    $this->actingAs($user)
        ->post(route('categories.store'), ['name' => '', 'direction_type' => 'expense', 'group_type' => 'expense'])
        ->assertSessionHasErrors('name');

    expect(Category::query()->where('user_id', $user->id)->where('name', 'Luce')->exists())->toBeFalse()
        ->and($category->fresh()->parent_id)->toBeNull();
});

test('a corrupted category cycle yields a depth error instead of looping', function () {
    $user = User::factory()->create();
    $first = g1Category($user, 'Primo');
    $second = g1Category($user, 'Secondo', $first);
    Category::query()->whereKey($first->id)->update(['parent_id' => $second->id]);

    $this->actingAs($user)
        ->post(route('categories.store'), ['name' => 'Terzo', 'parent_id' => $first->id, 'direction_type' => 'expense', 'group_type' => 'expense'])
        ->assertSessionHasErrors(['parent_id' => __('categories.validation.max_depth')]);
});

test('parent category rules hold for direct callers', function () {
    $user = User::factory()->create();
    $parent = g1Category($user, 'Spese');
    $first = g1Category($user, 'Primo');
    $second = g1Category($user, 'Secondo', $first);
    Category::query()->whereKey($first->id)->update(['parent_id' => $second->id]);
    $root = g1Category($user, 'Radice');

    $rules = new class
    {
        use CategoryValidationRules {
            validateParentCategory as public;
            categorySubtreeHeight as public;
            personalCategories as public;
        }
    };

    expect($rules->validateParentCategory($user->id, $parent->id, null, true, 'income', 'expense'))
        ->toBe(__('ui.a_child_category_must_have_the_same_financial_direction_as_its_p_a00486b6'))
        ->and($rules->validateParentCategory($user->id, $parent->id, null, true, 'expense', 'income'))
        ->toBe(__('ui.a_child_category_must_have_the_same_group_as_its_parent_bf8c3e20'))
        ->and($rules->validateParentCategory($user->id, $root->id, null, true, 'expense', 'expense'))
        ->toBeNull()
        ->and($rules->categorySubtreeHeight($rules->personalCategories($user->id), $first->fresh()))
        ->toBe(1);
});

test('reference requests enforce a valid parent', function () {
    $user = User::factory()->create();
    $root = g1Reference($user, 'Auto');
    $child = g1Reference($user, 'Bollo');
    $foreign = g1Reference(User::factory()->create(), 'Altrui');

    $this->actingAs($user)
        ->post(route('tracked-items.store'), ['name' => 'Gomme', 'parent_id' => $foreign->id])
        ->assertSessionHasErrors(['parent_id' => __('ui.the_selected_parent_item_is_invalid_75775810')]);

    $this->actingAs($user)
        ->patch(route('tracked-items.update', $root), ['name' => 'Auto', 'parent_id' => $root->id])
        ->assertSessionHasErrors(['parent_id' => __('ui.a_reference_cannot_be_its_own_parent_21f58273')]);

    $this->actingAs($user)
        ->patch(route('tracked-items.update', $child), ['name' => 'Bollo', 'parent_id' => $root->id])
        ->assertSessionHasNoErrors();

    expect($child->fresh()->parent_id)->toBe($root->id)
        ->and(TrackedItem::query()->where('name', 'Gomme')->exists())->toBeFalse();
});

test('malformed reference identifiers are rejected by validation rather than looked up', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->post(route('transaction-templates.store'), ['tracked_item_uuid' => 'not-a-uuid'])
        ->assertSessionHasErrors('tracked_item_uuid');
});

test('custom banks require a usable and unique name', function (array $payload, string $field) {
    $user = User::factory()->create();
    g1UserBank($user, 'la-mia-banca');

    $this->actingAs($user)
        ->post(route('banks.store'), ['mode' => 'custom', ...$payload])
        ->assertSessionHasErrors($field);

    expect(UserBank::query()->where('user_id', $user->id)->count())->toBe(1);
})->with([
    'no name' => [[], 'name'],
    'name without slug characters' => [['name' => '!!!'], 'slug'],
    'duplicate slug' => [['name' => 'La mia banca'], 'slug'],
]);

test('catalog banks require an existing selection', function (array $payload, string $message) {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->post(route('banks.store'), ['mode' => 'catalog', ...$payload])
        ->assertSessionHasErrors(['bank_id' => __($message)]);

    expect(UserBank::query()->where('user_id', $user->id)->exists())->toBeFalse();
})->with([
    'nothing selected' => [[], 'ui.select_a_bank_from_the_catalog_e5522bbf'],
    'unknown uuid' => [['bank_uuid' => '0b9c1c1e-6d3a-4a53-9a3b-2b0c6f0f8a11'], 'ui.the_selected_bank_is_invalid_38b404f3'],
]);

test('catalog banks cannot be renamed', function () {
    $user = User::factory()->create();
    $bank = Bank::query()->create(['name' => 'Catalogo', 'slug' => 'catalogo', 'country_code' => 'IT', 'is_active' => true]);
    $userBank = g1UserBank($user, 'catalogo', custom: false);
    $userBank->update(['bank_id' => $bank->id]);

    $this->actingAs($user)
        ->patch(route('banks.update', $userBank), ['name' => 'Nuovo nome'])
        ->assertSessionHasErrors('name');

    expect($userBank->fresh()->name)->toBe('catalogo');
});

test('invitation registration refuses an email that was registered meanwhile', function () {
    User::factory()->create(['email' => 'taken@example.com']);
    $invitation = new AccountInvitation(['email' => 'Taken@example.com']);
    $this->mock(ResolveAccountInvitationAction::class)
        ->shouldReceive('execute')
        ->andReturn(['state' => 'registration_required']);

    expect(fn () => app(RegisterUserFromAccountInvitationAction::class)->execute($invitation, 'token', 'Ada', 'Neri', 'password'))
        ->toThrow(CannotRegisterFromAccountInvitationException::class, __('form_errors.email_already_registered'))
        ->and(User::query()->count())->toBe(1);
});
