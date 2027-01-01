<?php

use App\Enums\TransactionDirectionEnum;
use App\Enums\TransactionKindEnum;
use App\Models\Category;
use App\Models\RecurringEntry;
use App\Models\RecurringEntryOccurrence;
use App\Models\Scope;
use App\Models\TrackedItem;
use App\Models\TrackedItemAlias;
use App\Models\User;
use App\Models\UserYear;
use App\Services\Categories\SharedAccountCategoryTaxonomyService;
use App\Services\Recurring\RecurringEntryOccurrenceGeneratorService;
use App\Services\Recurring\RecurringEntryPostingService;
use App\Services\Salary\SalaryOccurrenceService;
use App\Services\SharedExpenses\SharedExpenseOccurrencePostingService;
use App\Services\TrackedItems\TrackedItemResolver;
use App\Services\TrackedItems\TrackedItemUsageReadService;
use App\Services\Transactions\BalanceAdjustmentService;
use App\Services\Transactions\OperationalTransactionCategoryResolver;
use App\Services\Transactions\RecurringEntryLifecycleService;
use App\Services\Transactions\TransactionNavigationService;
use App\Services\UserProvisioningService;
use App\Services\UserYearService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

// The fixtures are dated 2026: without a fixed clock they break at every new year.
beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-15 12:00:00'));
});

function g8Plan(User $user, array $attributes = []): RecurringEntry
{
    return RecurringEntry::create([
        'user_id' => $user->id, 'account_id' => createTestAccount($user)->id, 'title' => 'Plan', 'direction' => 'expense',
        'currency' => 'EUR', 'entry_type' => 'recurring', 'status' => 'active', 'start_date' => now()->startOfMonth()->toDateString(),
        'recurrence_type' => 'monthly', 'expected_amount' => 20, 'auto_create_transaction' => true,
        'auto_generate_occurrences' => true, ...$attributes,
    ]);
}

function g8Occurrence(RecurringEntry $plan, int $sequence, array $attributes = []): RecurringEntryOccurrence
{
    return RecurringEntryOccurrence::create([
        'recurring_entry_id' => $plan->id, 'account_id' => $plan->account_id, 'sequence_number' => $sequence,
        'expected_date' => now()->subDay()->toDateString(), 'due_date' => now()->subDay()->toDateString(),
        'expected_amount' => 20, 'status' => 'pending', ...$attributes,
    ]);
}

it('counts generation and posting failures and skips occurrences outside employment', function () {
    $plan = g8Plan(User::factory()->create());
    $outside = g8Occurrence($plan, 1);
    $shared = g8Occurrence($plan, 2, ['shared_expense_paid_by' => 'counterparty']);
    g8Occurrence($plan, 3);
    $this->mock(RecurringEntryOccurrenceGeneratorService::class)->shouldReceive('generate')->andThrow(new RuntimeException('x'));
    $this->mock(SalaryOccurrenceService::class)->shouldReceive('isBeyondEmployment')
        ->andReturnUsing(fn (RecurringEntryOccurrence $occurrence): bool => $occurrence->is($outside));
    $this->mock(SharedExpenseOccurrencePostingService::class)->shouldReceive('post')->once()
        ->withArgs(fn (RecurringEntryOccurrence $occurrence): bool => $occurrence->is($shared));
    $this->mock(RecurringEntryPostingService::class)->shouldReceive('post')->once()->andThrow(new RuntimeException('y'));

    $result = app(RecurringEntryLifecycleService::class)->runAutomationPipeline();

    expect($result['generation']['error_count'])->toBe(1)
        ->and($result['posting'])->toBe(['created_count' => 0, 'warning_count' => 0, 'error_count' => 1])
        ->and($result['error_count'])->toBe(2);
});

it('builds month expressions for every supported database', function (string $driver, string $expected) {
    $service = app(TransactionNavigationService::class);
    DB::shouldReceive('connection->getDriverName')->andReturn($driver);

    expect((fn () => $this->monthExpression('d'))->call($service))->toBe($expected);
})->with([
    ['mysql', 'MONTH(d)'],
    ['pgsql', 'EXTRACT(MONTH FROM d)::int'],
]);

it('builds mysql year expressions for the usage summary', function () {
    $default = config('database.default');
    config()->set('database.default', 'mysql');

    try {
        $expression = (fn () => $this->datePartExpression('d'))->call(app(UserYearService::class));
    } finally {
        config()->set('database.default', $default);
    }

    expect($expression)->toBe('YEAR(d)');
});

it('keeps the settings untouched when the active year does not change', function () {
    $user = User::factory()->create();
    $service = app(UserYearService::class);
    $service->syncActiveYear($user, 2026);
    $updatedAt = $user->settings->updated_at;
    $this->travel(1)->hours();

    $service->syncActiveYear($user, 2026);
    $user->years()->delete();

    expect($user->settings()->first()->updated_at->equalTo($updatedAt))->toBeTrue()
        ->and($service->buildNextYearSuggestion($user, 2026))->toBeNull();
});

it('explains why a used management year cannot be deleted', function () {
    $user = User::factory()->create();
    $account = createTestAccount($user);
    $service = app(UserYearService::class);
    $year = UserYear::create(['user_id' => $user->id, 'year' => now()->year, 'is_closed' => false]);

    expect($service->deletionBlockingReasons($user, $year))->toContain(__('settings.years.delete_reasons.keep_one'));

    foreach ([now()->year - 2, now()->year + 2] as $other) {
        UserYear::create(['user_id' => $user->id, 'year' => $other, 'is_closed' => false]);
    }
    userTransaction($user, $account);
    userTransaction($user, $account, ['transaction_date' => '1999-01-01', 'value_date' => '1999-01-01']);
    $plan = g8Plan($user, ['start_date' => now()->startOfYear()->toDateString(), 'end_date' => now()->endOfYear()->toDateString()]);
    g8Occurrence($plan, 1);
    g8Plan($user, ['start_date' => now()->startOfYear()->toDateString()]);
    DB::table('scheduled_entries')->insert([
        'uuid' => (string) Str::uuid(), 'user_id' => $user->id, 'account_id' => $account->id, 'title' => 'S', 'direction' => 'expense',
        'currency' => 'EUR', 'expected_amount' => 1, 'scheduled_date' => now()->toDateString(), 'status' => 'planned',
        'created_at' => now(), 'updated_at' => now(),
    ]);

    $summary = $service->usageSummary($user);

    expect($summary[now()->year - 2]['counts']['recurring_entries'])->toBe(0)
        ->and($summary[now()->year + 2]['counts']['recurring_entries'])->toBe(1)
        ->and($summary)->not->toHaveKey(1999)
        ->and($service->deletionBlockingReasons($user, $year))->toContain(
            __('settings.years.delete_reasons.transactions'),
            __('settings.years.delete_reasons.scheduled_entries'),
            __('settings.years.delete_reasons.recurring_occurrences'),
            __('settings.years.delete_reasons.recurring_entries'),
        );
});

it('applies an explicit format locale while provisioning', function () {
    $user = User::factory()->create(['format_locale' => 'it-IT', 'date_format' => '']);

    $provisioned = app(UserProvisioningService::class)->provisionApplicationUser($user, 'en', 'en-GB');

    expect($provisioned->format_locale)->toBe('en-GB')
        ->and($provisioned->date_format)->toBe('DD/MM/YYYY');
});

it('ignores the account opening balance when an opening transaction exists', function () {
    $user = User::factory()->create();
    $account = createTestAccount($user, ['opening_balance' => 500]);
    userTransaction($user, $account, ['kind' => TransactionKindEnum::OPENING_BALANCE->value, 'direction' => TransactionDirectionEnum::INCOME->value, 'amount' => 80]);

    expect(app(BalanceAdjustmentService::class)->theoreticalBalanceAt($account, now()->toDateString()))->toBe(80.0);
});

it('stops walking cyclic category parents and keeps used inactive scopes', function () {
    $user = User::factory()->create();
    $account = createTestAccount($user);
    $first = Category::create(['user_id' => $user->id, 'name' => 'A', 'slug' => 'g8-a', 'direction_type' => 'expense', 'group_type' => 'expense']);
    $second = Category::create(['user_id' => $user->id, 'name' => 'B', 'slug' => 'g8-b', 'direction_type' => 'expense', 'group_type' => 'expense', 'parent_id' => $first->id]);
    DB::table('categories')->where('id', $first->id)->update(['parent_id' => $second->id]);
    $scope = Scope::create(['user_id' => $user->id, 'name' => 'Old', 'is_active' => false]);
    $resolver = app(OperationalTransactionCategoryResolver::class);

    expect($resolver->categoryContextIdsForAccount($account, $second->id))->toBe([$second->id, $first->id])
        ->and($resolver->scopesForAccount($account)->pluck('id'))->not->toContain($scope->id)
        ->and($resolver->scopesForAccount($account, [$scope->id])->pluck('id'))->toContain($scope->id);
});

it('requires a name to create a reference', function () {
    expect(fn () => app(TrackedItemResolver::class)->resolve(User::factory()->create()->id, null, '   '))
        ->toThrow(ValidationException::class, __('form_errors.enter_the_reference_name'));
});

it('attributes usage along chained aliases to the final reference only when it is requested', function () {
    $user = User::factory()->create();
    [$first, $second, $third] = collect(['a', 'b', 'c'])
        ->map(fn (string $slug): TrackedItem => TrackedItem::create(['user_id' => $user->id, 'name' => $slug, 'slug' => $slug, 'is_active' => true]))
        ->all();
    $alias = fn (TrackedItem $source, TrackedItem $target) => TrackedItemAlias::create(['source_tracked_item_id' => $source->id, 'canonical_tracked_item_id' => $target->id, 'created_by_user_id' => $user->id]);
    userTransaction($user, createTestAccount($user), ['tracked_item_id' => $first->id]);
    $first->update(['is_active' => false]);
    $alias($first, $second);
    $second->update(['is_active' => false]);
    $alias($second, $third);
    $service = app(TrackedItemUsageReadService::class);

    $all = $service->counts($user->id, TrackedItem::query()->ownedBy($user->id)->get());

    expect($all[$third->id]['link_counts']['indirect'])->toBeGreaterThan(0)
        ->and($service->counts($user->id, collect([$first->fresh()]))[$first->id]['link_counts']['direct'])->toBeGreaterThan(0);
});

it('drops category compatibility that has no equivalent on a shared account', function () {
    $user = User::factory()->create();
    $this->mock(SharedAccountCategoryTaxonomyService::class)->shouldReceive('isSharedAccount')->andReturnTrue();
    $item = new TrackedItem(['name' => 'x']);
    $resolver = app(OperationalTransactionCategoryResolver::class);

    $normalized = (fn () => $this->normalizeTrackedItemCompatibilityForAccount(createTestAccount($user), $item))->call($resolver);

    expect($normalized->compatibleCategories)->toBeEmpty();
});
