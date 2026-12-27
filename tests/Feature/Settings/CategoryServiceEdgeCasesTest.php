<?php

use App\Models\Account;
use App\Models\AccountMembership;
use App\Models\Budget;
use App\Models\Category;
use App\Models\Transaction;
use App\Models\User;
use App\Models\UserYear;
use App\Services\Budgets\SharedAccountBudgetConvergenceService;
use App\Services\Categories\CategoryBudgetTransferService;
use App\Services\Categories\CategoryFoundationService;
use App\Services\Categories\PendingCategoryService;
use App\Services\Categories\SharedAccountCategoryTaxonomyService;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    $this->withoutMiddleware(PreventRequestForgery::class);
    $this->owner = User::factory()->create(['locale' => 'it']);
    $this->account = createTestAccount($this->owner, ['opening_balance' => 1000, 'current_balance' => 1000, 'opening_balance_date' => '2026-01-01']);
    UserYear::query()->create(['user_id' => $this->owner->id, 'year' => 2026, 'is_closed' => false]);
});

function g4Cat(User $user, string $name, array $attributes = []): Category
{
    return Category::query()->create([
        'user_id' => $user->id, 'name' => $name, 'slug' => str($name)->slug(), 'direction_type' => 'expense',
        'group_type' => 'expense', 'is_active' => true, 'is_selectable' => true, ...$attributes,
    ]);
}

function g4Share(Account $account): User
{
    $member = User::factory()->create();
    AccountMembership::query()->forceCreate(['account_id' => $account->id, 'user_id' => $member->id, 'role' => 'editor', 'status' => 'active', 'granted_by_user_id' => $account->user_id]);

    // Sharing status is memoised per GET request.
    request()->attributes->replace([]);

    return $member;
}

function g4SharedRoot(Account $account, string $group = 'expense'): Category
{
    app(SharedAccountCategoryTaxonomyService::class)->ensureForAccount($account);

    return Category::query()->sharedForAccount($account->id)->whereNull('parent_id')->where('group_type', $group)->sole();
}

function g4Budget(User $user, Category $category, float $amount, int $month = 1): Budget
{
    return Budget::query()->create(['user_id' => $user->id, 'category_id' => $category->id, 'year' => 2026, 'month' => $month, 'amount' => $amount, 'budget_type' => 'limit']);
}

test('transferring budgets merges matching cells and ignores a transfer onto itself', function () {
    $from = g4Cat($this->owner, 'Da');
    $to = g4Cat($this->owner, 'A');
    g4Budget($this->owner, $from, 10.10);
    g4Budget($this->owner, $to, 5.15);
    $service = app(CategoryBudgetTransferService::class);

    $service->transfer($from, $from);
    expect(Budget::query()->count())->toBe(2);

    $service->transfer($from, $to);
    expect(Budget::query()->sole()->category_id)->toBe($to->id)
        ->and((float) Budget::query()->sole()->amount)->toBe(15.25);
});

test('shared account budgets are converged onto the matching owner category', function () {
    $convergence = app(SharedAccountBudgetConvergenceService::class);
    $convergence->ensureForAccount($this->account);

    g4Share($this->account);
    $root = g4SharedRoot($this->account);
    $ownerRoot = g4Cat($this->owner, 'Spese mie');
    $sharedChild = g4Cat($this->owner, 'Palestra', ['account_id' => $this->account->id, 'parent_id' => $root->id, 'slug' => 'manual-gym']);
    $unmatched = g4Cat($this->owner, 'Senza origine', ['account_id' => $this->account->id, 'parent_id' => $root->id, 'slug' => 'manual-orphan']);
    $source = g4Cat($this->owner, 'Palestra', ['parent_id' => $ownerRoot->id, 'slug' => 'palestra-mia']);
    $moved = g4Budget($this->owner, $sharedChild, 20);
    $kept = g4Budget($this->owner, $unmatched, 7, 2);

    $convergence->ensureForAccount($this->account);

    expect($moved->fresh()->category_id)->toBe($source->id)
        ->and($kept->fresh()->category_id)->toBe($unmatched->id);
});

test('a shared category deleted mid convergence leaves nothing behind', function () {
    g4Share($this->account);
    $root = g4SharedRoot($this->account);
    $category = g4Cat($this->owner, 'Volatile', ['account_id' => $this->account->id, 'parent_id' => $root->id]);
    g4Budget($this->owner, $category, 1);
    $deleted = false;
    DB::listen(function (QueryExecuted $query) use ($category, &$deleted): void {
        if (! $deleted && str_starts_with($query->sql, 'select * from "budgets" where exists')) {
            $deleted = true;
            DB::table('budgets')->where('category_id', $category->id)->delete();
            DB::table('categories')->where('id', $category->id)->delete();
        }
    });

    app(SharedAccountBudgetConvergenceService::class)->ensureForAccount($this->account);

    expect($deleted)->toBeTrue()->and(Budget::query()->count())->toBe(0);
});

test('taxonomy lookups return nothing for categories that do not belong or have no source', function () {
    $service = app(SharedAccountCategoryTaxonomyService::class);
    $service->ensureForAccount($this->account);
    expect(Category::query()->sharedForAccount($this->account->id)->count())->toBe(0);

    g4Share($this->account);
    $root = $service->categoriesForAccount($this->account)->firstWhere('group_type.value', 'expense');
    expect($root)->not->toBeNull()
        ->and($service->findCategoryForAccount($this->account, 999999))->toBeNull()
        ->and($service->findSourceCategoryForSharedCategory($this->account, Category::findOrFail($root->id)))->toBeNull()
        ->and($service->findSourceCategoryForSharedCategory($this->account, g4Cat($this->owner, 'Personale')))->toBeNull()
        ->and($service->findSourceCategoryForSharedCategory($this->account, (new Category)->forceFill(['id' => 999999, 'account_id' => $this->account->id])))->toBeNull()
        ->and($service->materializeSourceCategoryForAccount($this->account, Category::findOrFail($root->id))->id)->toBe($root->id);

    $ownerRoot = Category::query()->ownedBy($this->owner->id)->whereNull('parent_id')->where('group_type', 'expense')->firstOrFail();
    $leaf = g4Cat($this->owner, 'Foglia', ['account_id' => $this->account->id, 'parent_id' => $root->id]);
    expect($service->findSourceCategoryForSharedCategory($this->account, $leaf))->toBeNull();

    $source = g4Cat($this->owner, 'Altro nome', ['parent_id' => $ownerRoot->id, 'slug' => 'foglia']);
    expect($service->findSourceCategoryForSharedCategory($this->account, $leaf)?->id)->toBe($source->id);
});

test('a shared category without a slug is matched to its source by name', function () {
    g4Share($this->account);
    $root = g4SharedRoot($this->account);
    $ownerRoot = g4Cat($this->owner, 'Spese mie');
    $source = g4Cat($this->owner, 'Nuoto', ['parent_id' => $ownerRoot->id]);
    $shared = g4Cat($this->owner, 'nuoto', ['account_id' => $this->account->id, 'parent_id' => $root->id, 'slug' => '']);

    expect(app(SharedAccountCategoryTaxonomyService::class)->findSourceCategoryForSharedCategory($this->account, $shared)?->id)->toBe($source->id);
});

test('an account without a shared catalogue has no existing copy of a source category', function () {
    $source = g4Cat($this->owner, 'Spesa');

    expect(app(SharedAccountCategoryTaxonomyService::class)->findExistingCategoryForSourceCategory($this->account, $source, false))->toBeNull()
        ->and(Category::query()->sharedForAccount($this->account->id)->count())->toBe(0);
});

test('a parent cycle in a shared catalogue does not loop forever', function () {
    g4Share($this->account);
    $root = g4SharedRoot($this->account);
    $first = g4Cat($this->owner, 'Primo', ['account_id' => $this->account->id, 'parent_id' => $root->id]);
    $second = g4Cat($this->owner, 'Secondo', ['account_id' => $this->account->id, 'parent_id' => $first->id]);
    $first->forceFill(['parent_id' => $second->id])->save();
    userTransaction($this->owner, $this->account, ['category_id' => $second->id]);
    $service = app(SharedAccountCategoryTaxonomyService::class);

    $service->ensureForAccount($this->account);

    expect($service->findSourceCategoryForSharedCategory($this->account, $second))->toBeNull()
        ->and($second->fresh())->not->toBeNull();
});

test('an unclassified income category resolves under the income root', function () {
    g4Share($this->account);
    $income = g4SharedRoot($this->account, 'income');
    $unclassified = new Category(['direction_type' => 'income', 'name' => 'Entrate']);
    $unclassified->forceFill(['id' => 999999, 'is_system' => true]);

    expect(app(SharedAccountCategoryTaxonomyService::class)->findExistingCategoryForSourceCategory($this->account, $unclassified, false)?->id)->toBe($income->id);
});

test('synchronising history leaves transfers and dangling categories untouched', function () {
    g4Share($this->account);
    g4SharedRoot($this->account);
    $spending = g4Cat($this->owner, 'Spesa');
    $transferCategory = g4Cat($this->owner, 'Giroconto', ['group_type' => 'transfer', 'direction_type' => 'transfer']);
    $transfer = userTransaction($this->owner, $this->account, ['category_id' => $spending->id, 'is_transfer' => true]);
    $grouped = userTransaction($this->owner, $this->account, ['category_id' => $transferCategory->id]);
    $dangling = userTransaction($this->owner, $this->account);
    // Legacy data may reference a category that no longer exists.
    DB::statement('PRAGMA defer_foreign_keys = ON');
    DB::table('transactions')->where('id', $dangling->id)->update(['category_id' => 999999]);

    app(SharedAccountCategoryTaxonomyService::class)->ensureForAccount($this->account);

    expect($transfer->fresh()->category_id)->toBe($spending->id)
        ->and($grouped->fresh()->category_id)->toBe($transferCategory->id)
        ->and($dangling->fresh()->category_id)->toBe(999999);
    DB::table('transactions')->where('id', $dangling->id)->update(['category_id' => null]);
});

test('materialised shared copies get a unique slug when theirs is taken', function (bool $preserve, string $expected) {
    g4Share($this->account);
    $root = g4SharedRoot($this->account);
    $other = g4Cat($this->owner, 'Altro contenitore', ['account_id' => $this->account->id, 'parent_id' => $root->id]);
    $taken = $preserve ? 'sport' : "shared-{$this->account->id}-{$root->id}-sport";
    g4Cat($this->owner, 'Occupato', ['slug' => $taken, 'account_id' => $preserve ? $this->account->id : null, 'parent_id' => $preserve ? $other->id : null]);
    $source = g4Cat($this->owner, 'Sport');

    $copy = app(SharedAccountCategoryTaxonomyService::class)->materializeSourceCategoryForAccount($this->account, $source, $preserve);

    expect($copy->parent_id)->toBe($root->id)
        ->and($copy->slug)->toBe(str_replace(['{a}', '{r}'], [(string) $this->account->id, (string) $root->id], $expected));
})->with([
    [true, 'sport-1'],
    [false, 'shared-{a}-{r}-sport-1'],
]);

test('foundation defaults are unique and only canonical names are recognised', function () {
    g4Cat($this->owner, 'Mio giroconto', ['slug' => 'giroconto-interno']);

    $category = app(CategoryFoundationService::class)->ensureInternalTransferCategoryForUserId($this->owner->id);

    expect($category->slug)->toBe('giroconto-interno-2')
        ->and(CategoryFoundationService::localizedRootName('unknown_key', 'it'))->toBe('unknown_key')
        ->and(CategoryFoundationService::nameIsCanonicalRootDefault(null, 'Spese'))->toBeFalse();
});

function g4Preview(object $test, array $data = [], string $route = 'categories.store', array $parameters = [])
{
    return $test->postJson(route($route, $parameters), [
        'defer_category' => true, 'inline_account_uuid' => $test->account->uuid, 'name' => 'Corso', 'direction_type' => 'expense',
        'group_type' => 'expense', 'is_active' => true, 'is_selectable' => true, ...$data,
    ]);
}

function g4Submit(object $test, string $token)
{
    return $test->postJson(route('transactions.store', ['year' => 2026, 'month' => 10]), [
        'account_uuid' => $test->account->uuid, 'transaction_day' => 17, 'type_key' => 'expense', 'amount' => 20,
        'description' => 'G4', 'category_uuid' => $token,
    ]);
}

test('a provisional category cannot be nested deeper than three levels', function () {
    $this->actingAs($this->owner);
    $root = g4Preview($this, ['name' => 'Uno'])->assertOk()->json('category.uuid');
    $child = g4Preview($this, ['name' => 'Due', 'parent_uuid' => $root])->assertOk()->json('category.uuid');
    $grandchild = g4Preview($this, ['name' => 'Tre', 'parent_uuid' => $child])->assertOk()->json('category.uuid');
    g4Preview($this, ['name' => 'Quattro', 'parent_uuid' => $grandchild])->assertUnprocessable()->assertJsonValidationErrors('category_uuid');

    $real = g4Cat($this->owner, 'Figlia', ['parent_id' => g4Cat($this->owner, 'Madre')->id]);
    g4Preview($this, ['name' => 'Nipote', 'parent_uuid' => $real->uuid])->assertOk();
});

test('a shared preview is refused for an account that is not shared', function () {
    $this->actingAs($this->owner);

    g4Preview($this, [], 'shared-categories.store', ['account' => $this->account->uuid])
        ->assertUnprocessable()->assertJsonValidationErrors('category_uuid');
});

test('tampered tokens, vanished parents and revoked sharing invalidate a provisional category', function () {
    $this->actingAs($this->owner);
    g4Submit($this, PendingCategoryService::PREFIX.'tampered')->assertUnprocessable()->assertJsonValidationErrors('category_uuid');

    $parent = g4Cat($this->owner, 'Temporanea');
    $token = g4Preview($this, ['parent_uuid' => $parent->uuid])->assertOk()->json('category.uuid');
    $parent->delete();
    $this->postJson(route('categories.inline-effects'), ['account_uuid' => $this->account->uuid, 'category_uuid' => $token])
        ->assertUnprocessable()->assertJsonValidationErrors('category_uuid');

    g4Share($this->account);
    $sharedRoot = g4SharedRoot($this->account);
    $shared = g4Preview($this, ['parent_uuid' => $sharedRoot->uuid], 'shared-categories.store', ['account' => $this->account->uuid])->assertOk()->json('category.uuid');
    AccountMembership::query()->where('account_id', $this->account->id)->update(['status' => 'revoked']);
    g4Submit($this, $shared)->assertUnprocessable()->assertJsonValidationErrors('category_uuid');
    expect(Category::query()->where('name', 'Corso')->exists())->toBeFalse();
});

test('replaying a token after its category was edited is rejected', function () {
    $this->actingAs($this->owner);
    $token = g4Preview($this)->assertOk()->json('category.uuid');
    g4Submit($this, $token)->assertSessionHasNoErrors();
    Category::query()->where('name', 'Corso')->update(['name' => 'Rinominata']);

    g4Submit($this, $token)->assertUnprocessable()->assertJsonValidationErrors('category_uuid');
    expect(Transaction::query()->where('description', 'G4')->count())->toBe(1);
});

test('materialisation refuses a chain deeper than the hierarchy allows', function () {
    $map = [];

    app(PendingCategoryService::class)->materialize(Request::create('/'), PendingCategoryService::PREFIX.'x', $map, 3);
})->throws(ValidationException::class);
