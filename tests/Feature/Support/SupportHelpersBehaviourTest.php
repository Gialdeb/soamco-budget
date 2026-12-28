<?php

use App\Models\Account;
use App\Models\AccountType;
use App\Models\Category;
use App\Models\KnowledgeArticle;
use App\Models\TrackedItem;
use App\Models\User;
use App\Support\Changelog\ChangelogVersion;
use App\Support\ContextualHelp\ContextualHelpCache;
use App\Support\ContextualHelp\CurrentContextualHelpResolver;
use App\Support\CurrencyMinorUnits;
use App\Support\MoneyAmount;
use App\Supports\AccountDisplayOrder;
use App\Supports\CategoryHierarchy;
use App\Supports\HierarchyOptionLabel;
use App\Supports\ManagementContextResolver;
use App\Supports\PeriodOptions;
use App\Supports\TrackedItemHierarchy;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Cache;

it('rejects malformed version labels and derives suffixes from the channel', function () {
    expect(fn () => ChangelogVersion::parse('1.2'))->toThrow(InvalidArgumentException::class);
    expect(ChangelogVersion::parse('1.2.3', 'beta')->label())->toBe('1.2.3-beta')
        ->and(ChangelogVersion::parse('1.2.3-stable', 'stable')->suffix)->toBeNull();
});

it('refuses monetary values that cannot be represented', function () {
    expect(fn () => CurrencyMinorUnits::toDecimal(PHP_INT_MIN, 'EUR'))->toThrow(OverflowException::class)
        ->and(fn () => MoneyAmount::cents('1.234'))->toThrow(InvalidArgumentException::class)
        ->and(MoneyAmount::proportional(100, 1, 0))->toBe(0);
});

it('invalidates cached help also for a fallback locale outside the supported list', function () {
    config()->set('locales.fallback', 'xx');
    Cache::put('contextual_help:dashboard:xx', ['a' => 1]);

    app(ContextualHelpCache::class)->forgetPageKey('dashboard');

    expect(Cache::has('contextual_help:dashboard:xx'))->toBeFalse();
});

it('resolves no contextual help for unknown pages or unpublished articles', function () {
    $resolver = app(CurrentContextualHelpResolver::class);

    expect($resolver->resolveForRequest(Request::create('/nowhere')))->toBeNull()
        ->and($resolver->publicKnowledgeArticle(null))->toBeNull()
        ->and($resolver->publicKnowledgeArticle(new KnowledgeArticle(['is_published' => false])))->toBeNull();
});

it('places accounts with a missing type code after known types', function () {
    $account = new Account;
    $account->setRelation('accountType', new AccountType);
    $unknown = new Account;
    $unknown->setRelation('accountType', new AccountType(['code' => 'legacy_thing']));

    expect(AccountDisplayOrder::typePriority($account))->toBe(100)
        ->and(AccountDisplayOrder::typePriority($unknown))->toBe(100);
});

it('survives cyclic category data without recursing forever', function () {
    $first = (new Category)->forceFill(['id' => 1, 'uuid' => 'a', 'parent_id' => 2, 'name' => 'A']);
    $second = (new Category)->forceFill(['id' => 2, 'uuid' => 'b', 'parent_id' => 1, 'name' => 'B']);

    $map = CategoryHierarchy::descendantMap(collect([$first, $second]));

    expect($map[1])->toContain(2)->and($map[2])->toContain(1);
});

it('does not list a category twice along the same path', function () {
    $root = (new Category)->forceFill(['id' => 1, 'uuid' => 'a', 'parent_id' => null, 'name' => 'Root', 'name_is_custom' => true]);
    $clone = (new Category)->forceFill(['id' => 2, 'uuid' => 'a', 'parent_id' => 1, 'name' => 'Clone', 'name_is_custom' => true]);

    expect(array_column(CategoryHierarchy::buildFlat(collect([$root, $clone])), 'name'))->toBe(['Root']);
});

it('handles tracked items without ids and repeated uuids', function () {
    $orphan = (new TrackedItem)->forceFill(['id' => null, 'parent_id' => 5, 'name' => 'New']);
    expect(TrackedItemHierarchy::descendantMap(collect([$orphan])))->toBe([]);

    $root = (new TrackedItem)->forceFill(['id' => 1, 'uuid' => 'a', 'parent_id' => null, 'name' => 'Root']);
    $clone = (new TrackedItem)->forceFill(['id' => 2, 'uuid' => 'a', 'parent_id' => 1, 'name' => 'Clone']);

    expect(array_column(TrackedItemHierarchy::buildFlat(collect([$root, $clone])), 'name'))->toBe(['Root']);
});

it('returns no label for items lacking an identifier', function () {
    expect(HierarchyOptionLabel::labelsByKey([['name' => 'x'], ['uuid' => 'u', 'name' => 'y']]))->toBe(['u' => 'y']);
});

it('validates and normalizes months', function () {
    expect(PeriodOptions::isValidMonth(null))->toBeTrue()
        ->and(PeriodOptions::isValidMonth(null, false))->toBeFalse()
        ->and(PeriodOptions::normalizeMonth('abc'))->toBeNull();
});

it('falls back to the latest available year when the requested year is not registered', function () {
    $user = User::factory()->create();
    $user->years()->create(['year' => now()->year, 'is_closed' => false]);

    $year = app(ManagementContextResolver::class)->resolveYearOnly(
        Request::create('/?year=1999'),
        $user->fresh(),
    );

    expect($year)->toBe(now()->year);
});

it('replaces an unregistered route year in the transactions context', function () {
    $user = User::factory()->create();
    $user->years()->create(['year' => now()->year, 'is_closed' => false]);
    $request = Request::create('/transactions/1999/3');
    $route = (new Route('GET', '/transactions/{year}/{month}', fn () => null));
    $route->bind($request);
    $request->setRouteResolver(fn () => $route);

    expect(app(ManagementContextResolver::class)->resolveTransactions($request, $user->fresh()))
        ->toBe(['year' => now()->year, 'month' => 3]);
});
