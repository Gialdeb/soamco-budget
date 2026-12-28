<?php

use App\Enums\AccountBalanceNatureEnum;
use App\Enums\AccountMembershipRoleEnum;
use App\Enums\AccountMembershipStatusEnum;
use App\Enums\TransactionDirectionEnum;
use App\Http\Requests\Settings\StoreSharedCategoryRequest;
use App\Http\Requests\Settings\UpdateSharedCategoryRequest;
use App\Models\Account;
use App\Models\AccountMembership;
use App\Models\AccountType;
use App\Models\Category;
use App\Models\User;
use App\Services\Categories\CategoryFoundationService;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->owner = User::factory()->create(['email_verified_at' => now(), 'locale' => 'it']);
    $type = AccountType::query()->firstOrCreate(['code' => 'payment_account'], ['name' => 'Conto', 'balance_nature' => AccountBalanceNatureEnum::ASSET->value]);
    $this->account = userAccount($this->owner, ['account_type_id' => $type->id]);
    AccountMembership::query()->create([
        'account_id' => $this->account->id,
        'user_id' => User::factory()->create()->id,
        'role' => AccountMembershipRoleEnum::EDITOR,
        'status' => AccountMembershipStatusEnum::ACTIVE,
        'granted_by_user_id' => $this->owner->id,
        'joined_at' => now(),
    ]);
    $this->actingAs($this->owner);
});

function g2SharedCategory(Account $account, ?Category $parent = null, array $attributes = []): Category
{
    return Category::query()->create([
        'user_id' => $account->user_id,
        'account_id' => $account->id,
        'parent_id' => $parent?->id,
        'name' => 'Cat '.Str::random(8),
        'slug' => Str::lower(Str::random(12)),
        'direction_type' => 'expense',
        'group_type' => 'expense',
        'is_active' => true,
        'is_selectable' => true,
        'is_system' => false,
        ...$attributes,
    ]);
}

function g2SharedPayload(array $overrides = []): array
{
    return [
        'name' => 'Categoria '.Str::random(6),
        'direction_type' => 'expense',
        'group_type' => 'expense',
        'is_active' => true,
        'is_selectable' => true,
        ...$overrides,
    ];
}

it('returns json for the shared catalog and for a quick created category', function () {
    $parent = g2SharedCategory($this->account);

    $this->getJson(route('shared-categories.edit'))
        ->assertOk()
        ->assertJsonPath('sharedCategories.accounts.0.uuid', $this->account->uuid);

    $this->postJson(route('shared-categories.store', $this->account->uuid), g2SharedPayload(['name' => 'Palestra', 'parent_uuid' => $parent->uuid]))
        ->assertCreated()
        ->assertJsonPath('category.name', 'Palestra')
        ->assertJsonPath('category.parent_uuid', $parent->uuid)
        ->assertJsonPath('category.owner_user_id', $this->owner->id);
});

it('keeps system categories locked against deactivation, reclassification and removal', function () {
    $system = g2SharedCategory($this->account, null, ['is_system' => true]);
    $url = route('shared-categories.update', [$this->account->uuid, $system->uuid]);

    $this->patch($url, g2SharedPayload(['is_active' => false]))->assertSessionHasErrors('is_active');
    $this->patch($url, g2SharedPayload(['group_type' => 'bill']))->assertSessionHasErrors('group_type');
    $this->patch($url, g2SharedPayload(['is_selectable' => false]))->assertSessionHasErrors('is_selectable');
    $this->delete(route('shared-categories.destroy', [$this->account->uuid, $system->uuid]))->assertSessionHasErrors('delete');
    $this->patch(route('shared-categories.toggle-active', [$this->account->uuid, $system->uuid]))->assertSessionHasErrors('toggle');

    expect($system->fresh())->is_active->toBeTrue()->is_selectable->toBeTrue();
});

it('deactivates descendants with their parent and refuses to activate a child of an inactive parent', function () {
    $root = g2SharedCategory($this->account);
    $child = g2SharedCategory($this->account, $root);

    $this->patch(route('shared-categories.update', [$this->account->uuid, $root->uuid]), g2SharedPayload(['name' => $root->name, 'is_active' => false]))
        ->assertSessionHasNoErrors();

    expect($child->fresh()->is_active)->toBeFalse();

    $this->patch(route('shared-categories.toggle-active', [$this->account->uuid, $child->uuid]))->assertSessionHasErrors('toggle');
    $this->patch(route('shared-categories.toggle-active', [$this->account->uuid, $root->uuid]))
        ->assertSessionHas('success', __('categories.flash.activated'));

    expect($root->fresh()->is_active)->toBeTrue();
});

it('lists why a used shared category cannot be deleted', function (int $children, int $transactions) {
    $root = g2SharedCategory($this->account);
    foreach (range(1, $children) as $ignored) {
        g2SharedCategory($this->account, $root);
    }
    foreach (range(1, $transactions) as $ignored) {
        userTransaction($this->owner, $this->account, ['category_id' => $root->id, 'direction' => TransactionDirectionEnum::EXPENSE->value]);
    }

    $errors = $this->delete(route('shared-categories.destroy', [$this->account->uuid, $root->uuid]))
        ->assertSessionHasErrors('delete')
        ->baseResponse->getSession()->get('errors')->first('delete');

    expect($errors)
        ->toContain($children === 1 ? __('categories.blocking_reasons.child_one') : __('categories.blocking_reasons.child_many', ['count' => $children]))
        ->and($root->fresh())->not->toBeNull();
})->with([[1, 1], [2, 2]]);

it('marks a default name as not custom when it is restored', function (string $column) {
    $definition = CategoryFoundationService::definitions('it')[0];
    $child = collect(CategoryFoundationService::defaultChildDefinitions('it'))->flatten(1)->first();
    $attributes = $column === 'foundation_key'
        ? ['foundation_key' => $definition['foundation_key']]
        : ['slug' => $child['slug']];
    $default = $column === 'foundation_key'
        ? CategoryFoundationService::localizedRootName($definition['foundation_key'], 'it')
        : CategoryFoundationService::localizedChildName($child['slug'], 'it');
    $category = g2SharedCategory($this->account, null, [...$attributes, 'name' => 'Personalizzata', 'name_is_custom' => true]);

    $this->patch(route('shared-categories.update', [$this->account->uuid, $category->uuid]), g2SharedPayload(['name' => $default, 'slug' => $category->slug]))
        ->assertSessionHasNoErrors();

    expect($category->fresh())->name->toBe($default)->name_is_custom->toBeFalse();
})->with(['foundation_key', 'slug']);

it('rejects invalid shared parents on create', function () {
    $other = g2SharedCategory(userAccount($this->owner, ['account_type_id' => $this->account->account_type_id]));
    $inactive = g2SharedCategory($this->account, null, ['is_active' => false]);
    $url = route('shared-categories.store', $this->account->uuid);

    $this->post($url, g2SharedPayload(['parent_uuid' => (string) Str::uuid()]))
        ->assertSessionHasErrors(['parent_id' => __('ui.the_selected_parent_category_is_invalid_2bd73faa')]);
    $this->post($url, g2SharedPayload(['parent_id' => $other->id]))
        ->assertSessionHasErrors(['parent_id' => __('ui.the_selected_parent_category_is_invalid_2bd73faa')]);
    $this->post($url, g2SharedPayload(['parent_uuid' => $inactive->uuid]))
        ->assertSessionHasErrors(['parent_id' => __('ui.an_active_category_cannot_belong_to_an_inactive_parent_category_0d5ee935')]);
});

it('rejects invalid shared parents on update', function () {
    $root = g2SharedCategory($this->account);
    $child = g2SharedCategory($this->account, $root);
    $inactive = g2SharedCategory($this->account, null, ['is_active' => false]);
    $other = g2SharedCategory(userAccount($this->owner, ['account_type_id' => $this->account->account_type_id]));
    $url = route('shared-categories.update', [$this->account->uuid, $root->uuid]);
    $invalid = __('ui.the_selected_parent_category_is_invalid_2bd73faa');

    $this->patch($url, g2SharedPayload(['parent_uuid' => (string) Str::uuid()]))->assertSessionHasErrors(['parent_id' => $invalid]);
    $this->patch($url, g2SharedPayload(['parent_id' => $other->id]))->assertSessionHasErrors(['parent_id' => $invalid]);
    $this->patch($url, g2SharedPayload(['parent_uuid' => $root->uuid]))
        ->assertSessionHasErrors(['parent_id' => __('ui.a_category_cannot_be_its_own_parent_362a9b26')]);
    $this->patch($url, g2SharedPayload(['parent_uuid' => $child->uuid]))
        ->assertSessionHasErrors(['parent_id' => __('ui.a_descendant_cannot_be_assigned_as_a_parent_category_c4b18b25')]);
    $this->patch($url, g2SharedPayload(['parent_uuid' => $inactive->uuid]))
        ->assertSessionHasErrors(['parent_id' => __('ui.an_active_category_cannot_belong_to_an_inactive_parent_category_0d5ee935')]);
    expect($root->fresh()->parent_id)->toBeNull();

    // a category of another account cannot be edited through this account
    $this->patch(route('shared-categories.update', [$this->account->uuid, $other->uuid]), g2SharedPayload())->assertNotFound();

    // defence in depth: authorization also rejects a mismatched account/category pair
    $request = UpdateSharedCategoryRequest::create('/', 'PATCH');
    $request->setUserResolver(fn () => $this->owner);
    $request->setRouteResolver(fn () => new class($this->account, $other)
    {
        public function __construct(private Account $account, private Category $category) {}

        public function parameter(string $key, mixed $default = null): mixed
        {
            return ['account' => $this->account, 'category' => $this->category][$key] ?? $default;
        }
    });

    expect($request->authorize())->toBeFalse();
});

it('counts the moved subtree and the parent chain against the maximum depth', function () {
    $root = g2SharedCategory($this->account);
    $middle = g2SharedCategory($this->account, $root);
    $moving = g2SharedCategory($this->account);
    g2SharedCategory($this->account, $moving);

    $this->patch(route('shared-categories.update', [$this->account->uuid, $moving->uuid]), g2SharedPayload(['parent_uuid' => $middle->uuid]))
        ->assertSessionHasErrors(['parent_id' => __('categories.validation.max_depth')]);
});

it('does not loop forever on a corrupted parent cycle', function (string $method) {
    $first = g2SharedCategory($this->account);
    $second = g2SharedCategory($this->account, $first);
    $first->forceFill(['parent_id' => $second->id])->saveQuietly();
    $moving = g2SharedCategory($this->account);

    $url = $method === 'post'
        ? route('shared-categories.store', $this->account->uuid)
        : route('shared-categories.update', [$this->account->uuid, $moving->uuid]);

    $this->{$method}($url, g2SharedPayload(['parent_uuid' => $first->uuid]))
        ->assertSessionHasErrors(['parent_id' => __('categories.validation.max_depth')]);
})->with(['post', 'patch']);

it('fails closed when a shared category request has no bound account', function (string $class) {
    $request = $class::create('/', 'POST', ['name' => 'x']);
    $validator = Validator::make([], []);
    $request->withValidator($validator);

    expect($request->authorize())->toBeFalse()
        ->and($validator->passes())->toBeTrue();
})->with([[StoreSharedCategoryRequest::class], [UpdateSharedCategoryRequest::class]]);
