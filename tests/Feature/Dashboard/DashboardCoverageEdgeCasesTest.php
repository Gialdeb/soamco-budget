<?php

use App\Enums\AccountMembershipRoleEnum;
use App\Enums\AccountMembershipStatusEnum;
use App\Enums\MembershipSourceEnum;
use App\Models\Account;
use App\Models\AccountMembership;
use App\Models\Budget;
use App\Models\Category;
use App\Models\RecurringEntry;
use App\Models\TrackedItem;
use App\Models\Transaction;
use App\Models\User;
use App\Models\UserYear;
use App\Services\Categories\SharedAccountCategoryTaxonomyService;
use App\Services\Dashboard\DashboardService;
use App\Services\Dashboard\FinancialInsightService;
use App\Services\Dashboard\MonthlyFinancialRecapService;
use App\Services\Dashboard\MonthlyRecapPdfRenderer;
use App\Services\Dashboard\MonthlyTransactionSheetService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->travelTo(now()->setDate(2026, 10, 15)->setTime(12, 0));
});

function g5dUser(int ...$years): User
{
    $user = User::factory()->create(['base_currency_code' => 'EUR']);

    foreach ($years ?: [2026] as $year) {
        UserYear::create(['user_id' => $user->id, 'year' => $year, 'is_closed' => false]);
    }

    return $user;
}

function g5dCategory(User $user, string $name, string $group = 'expense', array $attributes = []): Category
{
    return Category::create([
        'user_id' => $user->id,
        'name' => $name,
        'slug' => Str::slug($name).'-'.Str::random(6),
        'direction_type' => $group === 'income' ? 'income' : 'expense',
        'group_type' => $group,
        'is_active' => true,
        'is_selectable' => true,
        ...$attributes,
    ]);
}

function g5dTx(User $user, Account $account, string $date, float $amount, string $direction = 'expense', array $attributes = []): Transaction
{
    return userTransaction($user, $account, [
        'kind' => 'manual',
        'transaction_date' => $date,
        'value_date' => $date,
        'amount' => $amount,
        'direction' => $direction,
        ...$attributes,
    ]);
}

function g5dBudget(User $user, Category $category, float $amount, array $attributes = []): Budget
{
    return Budget::create([
        'user_id' => $user->id,
        'category_id' => $category->id,
        'year' => 2026,
        'month' => 10,
        'amount' => $amount,
        'budget_type' => 'target',
        ...$attributes,
    ]);
}

function g5dShare(Account $account, User $viewer): void
{
    AccountMembership::query()->create([
        'uuid' => (string) Str::uuid(),
        'account_id' => $account->id,
        'user_id' => $viewer->id,
        'household_id' => $account->household_id,
        'role' => AccountMembershipRoleEnum::EDITOR,
        'status' => AccountMembershipStatusEnum::ACTIVE,
        'granted_by_user_id' => $account->user_id,
        'source' => MembershipSourceEnum::MIGRATION,
        'joined_at' => now(),
    ]);
}

it('computes the savings rate from saving categories when the user chose allocated savings', function () {
    $user = g5dUser();
    $account = createTestAccount($user);
    $user->settings()->updateOrCreate(['user_id' => $user->id], ['settings' => ['dashboard' => ['savings_mode' => 'allocated_savings']]]);
    g5dTx($user, $account, '2026-10-02', 1000, 'income');
    g5dTx($user, $account, '2026-10-03', 250, 'expense', ['category_id' => g5dCategory($user, 'Piggy', 'saving')->id]);
    g5dTx($user, $account, '2026-10-04', 100);

    $data = app(DashboardService::class)->build($user->fresh(), 2026, 10);

    expect($data['overview']['savings_rate'])->toBe(25.0);
});

it('builds a yearly trend and falls back from invalid account filters', function () {
    $user = g5dUser();
    $account = createTestAccount($user);
    g5dTx($user, $account, '2026-02-10', 300, 'income');
    g5dTx($user, $account, '2026-05-10', 80);

    $data = app(DashboardService::class)->build($user, 2026, null, 'bogus', (string) Str::uuid());

    expect($data['filters']['account_scope'])->toBe('all')
        ->and($data['filters']['account_uuid'])->toBeNull()
        ->and($data['monthly_trend'])->toHaveCount(12)
        ->and($data['monthly_trend'][1]['net_total_raw'] ?? $data['monthly_trend'][1]['net_total'])->not->toBeNull()
        ->and($data['overview']['income_total_raw'])->toBe(300.0)
        ->and($data['overview']['expense_total_raw'])->toBe(80.0);
});

it('flags an exceeded budget and has no comparison average for a fully future window', function () {
    $user = g5dUser(2026, 2028);
    $account = createTestAccount($user);
    $category = g5dCategory($user, 'Food');
    g5dBudget($user, $category, 50);
    g5dTx($user, $account, '2026-10-02', 80, 'expense', ['category_id' => $category->id]);

    $current = app(DashboardService::class)->build($user, 2026, 10);
    $future = app(DashboardService::class)->build($user, 2028, 6);

    expect(collect($current['analysis']['insights'])->pluck('type'))->toContain('budget_exceeded')
        ->and($future['analysis']['month_detail']['narrative']['comparison_average_raw'])->toBeNull()
        ->and($future['analysis']['month_detail']['narrative']['difference_from_average_raw'])->toBeNull();
});

it('converts foreign currency account balances only when every movement can be resolved', function () {
    $user = g5dUser();
    $converted = createTestAccount($user, ['name' => 'Converted', 'currency' => 'USD', 'currency_code' => 'USD']);
    $unresolved = createTestAccount($user, ['name' => 'Unresolved', 'currency' => 'USD', 'currency_code' => 'USD']);
    $emptyWithOpening = createTestAccount($user, ['name' => 'Empty', 'currency' => 'USD', 'currency_code' => 'USD', 'opening_balance' => 40]);
    $income = g5dTx($user, $converted, '2026-10-02', 100, 'income', ['currency' => 'USD']);
    DB::table('transactions')->where('id', $income->id)->update(['currency_code' => 'USD', 'base_currency_code' => 'EUR', 'converted_base_amount' => 90]);
    $foreign = g5dTx($user, $unresolved, '2026-10-02', 70, 'income', ['currency' => 'USD']);
    DB::table('transactions')->where('id', $foreign->id)->update(['currency_code' => 'USD', 'base_currency_code' => 'USD', 'converted_base_amount' => null]);

    $recap = app(MonthlyFinancialRecapService::class)->forPeriod($user, 2026, 10, 'all', (string) Str::uuid());
    $sheet = app(MonthlyTransactionSheetService::class)->build($user, 2026, 10);
    $dashboard = app(DashboardService::class)->build($user, 2026, 10);

    expect($recap['scope']['account_uuid'])->toBeNull()
        ->and($recap['totals']['ending_balance_total_raw'])->toBe(90.0)
        ->and($recap['totals']['income_total_raw'])->toBe(90.0)
        ->and($sheet['meta']['last_balance_raw'])->toBe(90.0)
        ->and($dashboard['overview']['current_balance_total_raw'])->toBe(90.0)
        ->and($emptyWithOpening->exists)->toBeTrue();
});

it('rebuilds recap balances from the latest opening balance record', function () {
    $user = g5dUser();
    $account = createTestAccount($user);
    DB::table('account_opening_balances')->insert([
        'uuid' => (string) Str::uuid(), 'account_id' => $account->id, 'balance_date' => '2026-09-01',
        'amount' => 500, 'created_at' => now(), 'updated_at' => now(),
    ]);
    g5dTx($user, $account, '2026-08-20', 999);
    g5dTx($user, $account, '2026-10-05', 120);

    $recap = app(MonthlyFinancialRecapService::class)->forPeriod($user, 2026, 10);

    expect($recap['totals']['starting_balance_total_raw'])->toBe(500.0)
        ->and($recap['totals']['ending_balance_total_raw'])->toBe(380.0);
});

it('labels anonymous movements as unspecified and keeps unconvertible categories out of the ranking', function () {
    $user = g5dUser();
    $account = createTestAccount($user);
    g5dTx($user, $account, '2026-10-05', 12, 'expense', ['description' => ' ']);
    $category = g5dCategory($user, 'Abroad');
    $foreign = g5dTx($user, $account, '2026-10-06', 30, 'expense', ['category_id' => $category->id]);
    DB::table('transactions')->where('id', $foreign->id)->update(['currency' => 'USD', 'currency_code' => 'USD', 'converted_base_amount' => null]);
    Transaction::query()->where('account_id', $account->id)->whereNull('category_id')->toBase()->update(['description' => null]);

    $recap = app(MonthlyFinancialRecapService::class)->forPeriod($user, 2026, 10);

    expect(collect($recap['top_movements'])->pluck('description'))->toContain(__('dashboard.agenda.unspecified'))
        ->and(collect($recap['top_expense_categories'])->pluck('category_name'))->not->toContain('Abroad');
});

it('ignores rectified payments in the monthly recap', function () {
    $user = g5dUser();
    $account = createTestAccount($user);
    $rectified = g5dTx($user, $account, '2026-10-05', 25);
    DB::table('transactions')->where('id', $rectified->id)->update(['amount' => 0, 'status' => 'ignored', 'payment_rectified_at' => now()]);

    $recap = app(MonthlyFinancialRecapService::class)->forPeriod($user, 2026, 10);

    expect($recap['available'])->toBeFalse()
        ->and($recap['top_movements'])->toBe([])
        ->and($recap['top_expense_categories'])->toBe([]);
});

it('renders recap pdfs for empty, owned and shared recaps', function () {
    $user = g5dUser();
    $account = createTestAccount($user);
    $service = app(MonthlyFinancialRecapService::class);
    $renderer = app(MonthlyRecapPdfRenderer::class);

    $empty = $service->forPeriod($user, 2026, 9, 'owned');
    g5dTx($user, $account, '2026-10-05', 25);
    $filled = $service->forPeriod($user, 2026, 10);
    $filled['scope']['account_scope'] = 'shared';

    expect($filled['totals']['net_vs_previous_percentage'])->toBeNull()
        ->and($renderer->render($empty))->toStartWith('%PDF')
        ->toContain(__('dashboard.filters.account_access_scopes.owned'))
        ->and($renderer->render($filled))->toStartWith('%PDF')
        ->toContain(__('dashboard.filters.account_access_scopes.shared'));
});

it('describes an improved month without expenses', function () {
    $insights = app(FinancialInsightService::class)->forMonthlyRecap([
        'period' => ['label' => 'October'],
        'previous_period' => ['label' => 'September'],
        'totals' => [
            'net_total' => '€ 100', 'net_total_raw' => 100.0, 'net_vs_previous' => '€ 40', 'net_vs_previous_raw' => 40.0,
            'net_vs_previous_percentage' => 66.6, 'expense_total_raw' => 0.0,
        ],
        'top_expense_categories' => [],
    ]);

    expect(collect($insights)->pluck('type')->all())->toBe(['net_positive', 'net_improved', 'no_expenses'])
        ->and($insights[1]['message'])->toContain(__('dashboard.monthly_recap.direction.more'))->toContain('+67%');
});

it('labels opening balances, adjustments, planned income and tax or transfer sections in the sheet', function () {
    $user = g5dUser();
    $account = createTestAccount($user, ['opening_balance_date' => '2026-03-01', 'opening_balance' => 10]);
    g5dTx($user, $account, '2026-10-01', 15, 'expense', ['kind' => 'opening_balance', 'description' => null]);
    g5dTx($user, $account, '2026-10-02', 5, 'income', ['kind' => 'balance_adjustment', 'description' => null]);
    foreach (['tax', 'investment'] as $group) {
        g5dCategory($user, 'Root '.$group, $group);
    }
    $entry = RecurringEntry::create(['user_id' => $user->id, 'account_id' => $account->id, 'title' => 'Allowance',
        'direction' => 'income', 'currency' => 'EUR', 'entry_type' => 'recurring', 'status' => 'active', 'is_active' => true,
        'start_date' => '2026-10-01', 'expected_amount' => 50, 'recurrence_type' => 'monthly', 'recurrence_interval' => 1,
        'end_mode' => 'never', 'auto_create_transaction' => false]);
    $entry->occurrences()->create(['sequence_number' => 1, 'expected_date' => '2026-10-20', 'expected_amount' => 50, 'status' => 'pending']);

    $sheet = app(MonthlyTransactionSheetService::class)->build($user, 2026, 10);
    $rows = collect($sheet['transactions'])->keyBy('kind');

    expect($rows['opening_balance']['type_key'])->toBe('expense')
        ->and($rows['balance_adjustment']['type_key'])->toBe('balance_adjustment')
        ->and($rows['balance_adjustment']['category_label'])->toBe(__('transactions.balance_adjustment.row_label'))
        ->and($rows['balance_adjustment']['category_path'])->toBe(__('transactions.balance_adjustment.path_label'))
        ->and($rows['balance_adjustment']['description'])->toBe(__('transactions.balance_adjustment.kind_label'))
        ->and($rows['balance_adjustment']['detail'])->toBe(__('transactions.balance_adjustment.detail'))
        ->and($sheet['planned_occurrences'][0]['type_key'])->toBe('income')
        ->and($sheet['planned_occurrences'][0]['amount_raw'])->toBe(50.0)
        ->and(collect(app(DashboardService::class)->build($user, 2026, 10)['accounts_summary'])->first()['opening_balance_raw'])->toBe(-15.0)
        ->and(collect($sheet['sections'])->pluck('description', 'key')->all())->toMatchArray([
            'tax' => __('dashboard.sections.tax'),
            'investment' => __('dashboard.sections.investment'),
        ]);
});

it('derives january opening rows from earlier and same day expense openings', function () {
    $user = g5dUser(2025, 2026);
    $overdrawn = createTestAccount($user, ['name' => 'Overdrawn', 'opening_balance_date' => '2025-01-01']);
    $lateStarter = createTestAccount($user, ['name' => 'Late', 'opening_balance_date' => '2026-03-01', 'opening_balance' => 10]);
    g5dTx($user, $overdrawn, '2025-01-01', 200, 'expense', ['kind' => 'opening_balance']);
    g5dTx($user, $overdrawn, '2025-06-01', 50, 'income');

    $rows = collect(app(MonthlyTransactionSheetService::class)->build($user, 2026, 1)['transactions']);

    expect($rows)->toHaveCount(1)
        ->and($rows[0]['account_uuid'])->toBe($overdrawn->uuid)
        ->and($rows[0]['amount_raw'])->toBe(-150.0)
        ->and($rows[0]['type_key'])->toBe('expense')
        ->and($rows->pluck('account_uuid'))->not->toContain($lateStarter->uuid);

    $openingYear = collect(app(MonthlyTransactionSheetService::class)->build($user, 2025, 1)['transactions']);

    expect($openingYear->where('kind', 'opening_balance'))->toHaveCount(1);
});

it('uses the opening transaction of the year for a january opening row seen from another month', function () {
    $user = g5dUser();
    $account = createTestAccount($user, ['opening_balance_date' => '2026-01-01']);
    g5dTx($user, $account, '2026-01-01', 75, 'expense', ['kind' => 'opening_balance']);

    $method = new ReflectionMethod(MonthlyTransactionSheetService::class, 'buildDerivedYearOpeningRows');
    $rows = $method->invoke(app(MonthlyTransactionSheetService::class), $user, 2026, collect());

    expect($rows)->toHaveCount(1)->and($rows[0]['amount_raw'])->toBe(-75.0);
});

it('stops walking a corrupted category hierarchy', function () {
    $user = g5dUser();
    $account = createTestAccount($user);
    $first = g5dCategory($user, 'Loop A');
    $second = g5dCategory($user, 'Loop B', 'expense', ['parent_id' => $first->id]);
    DB::table('categories')->where('id', $first->id)->update(['parent_id' => $second->id]);
    g5dTx($user, $account, '2026-10-02', 10, 'expense', ['category_id' => $second->id]);

    $sheet = app(MonthlyTransactionSheetService::class)->build($user, 2026, 10);

    expect($sheet['transactions'][0]['category_path'])->toBe('Loop A > Loop B');
});

it('includes budgets of shared categories and only tracked items visible to the viewer', function () {
    $owner = g5dUser();
    $viewer = g5dUser();
    $account = createTestAccount($owner);
    g5dShare($account, $viewer);
    $root = g5dCategory($owner, 'Expenses', 'expense', ['is_selectable' => false]);
    $source = g5dCategory($owner, 'Groceries shared', 'expense', ['parent_id' => $root->id]);
    $unmapped = g5dCategory($owner, 'Never materialised', 'expense', ['parent_id' => $root->id]);
    $transaction = g5dTx($owner, $account, '2026-10-02', 40, 'expense', ['category_id' => $source->id]);
    app(SharedAccountCategoryTaxonomyService::class)->ensureForAccount($account);
    expect($transaction->fresh()->category->account_id)->toBe($account->id);

    $visible = TrackedItem::create(['user_id' => $owner->id, 'account_id' => $account->id, 'name' => 'Shared ref', 'slug' => 'shared-ref', 'is_active' => true]);
    $hidden = TrackedItem::create(['user_id' => $owner->id, 'name' => 'Private ref', 'slug' => 'private-ref', 'is_active' => true]);
    g5dBudget($owner, $source, 100, ['tracked_item_id' => $visible->id]);
    g5dBudget($owner, $source, 900, ['tracked_item_id' => $hidden->id, 'budget_type' => 'limit']);
    g5dBudget($owner, $source, 20, ['budget_type' => 'forecast']);
    g5dBudget($owner, $unmapped, 30);

    $dashboard = app(DashboardService::class)->build($viewer, 2026, 10, 'shared');
    $sheet = app(MonthlyTransactionSheetService::class)->build($viewer, 2026, 10);

    expect($dashboard['overview']['budget_total_raw'])->toBe(120.0)
        ->and(collect($sheet['editor']['category_overview_items'])->sum('budget_raw'))->toBe(20.0);
});

it('explains that a closed year cannot be edited', function () {
    $user = g5dUser();
    createTestAccount($user);
    UserYear::query()->where('user_id', $user->id)->update(['is_closed' => true]);

    $sheet = app(MonthlyTransactionSheetService::class)->build($user, 2026, 10);

    expect($sheet['meta']['closed_year_message'])->toBe(__('transactions.closed_year_message', ['year' => 2026]))
        ->and($sheet['editor']['can_edit'])->toBeFalse();
});

it('reports a zero share for categories in a month without convertible expenses', function () {
    $user = g5dUser();
    $account = createTestAccount($user);
    $foreign = g5dTx($user, $account, '2026-10-06', 30, 'expense', ['category_id' => g5dCategory($user, 'Abroad')->id]);
    DB::table('transactions')->where('id', $foreign->id)->update(['currency' => 'USD', 'currency_code' => 'USD', 'converted_base_amount' => null]);

    $recap = app(MonthlyFinancialRecapService::class)->forPeriod($user, 2026, 10);

    expect($recap['available'])->toBeTrue()
        ->and($recap['totals']['expense_total_raw'])->toBe(0.0)
        ->and($recap['top_expense_categories'])->toBe([]);
});

it('does not mark an occurrence as overdue while its due date is still ahead', function () {
    $user = g5dUser();
    $account = createTestAccount($user);
    $entry = RecurringEntry::create(['user_id' => $user->id, 'account_id' => $account->id, 'title' => 'Rent',
        'direction' => 'expense', 'currency' => 'EUR', 'entry_type' => 'recurring', 'status' => 'active', 'is_active' => true,
        'start_date' => '2026-10-01', 'expected_amount' => 50, 'recurrence_type' => 'monthly', 'recurrence_interval' => 1,
        'end_mode' => 'never', 'auto_create_transaction' => false]);
    $entry->occurrences()->create(['sequence_number' => 1, 'expected_date' => '2026-10-01', 'due_date' => '2026-10-20', 'expected_amount' => 50, 'status' => 'pending']);

    $item = app(DashboardService::class)->build($user, 2026, 10)['pending_actions']['items'][0];

    expect($item['date'])->toBe('2026-10-20')
        ->and($item['is_future'])->toBeTrue()
        ->and($item['status_key'])->not->toBe('overdue');
});

it('counts recurring occurrences as overdue only once their due date has passed', function (string $dueDate, int $overdue) {
    $user = g5dUser();
    $account = createTestAccount($user);
    $entry = RecurringEntry::create(['user_id' => $user->id, 'account_id' => $account->id, 'title' => 'Rent',
        'direction' => 'expense', 'currency' => 'EUR', 'entry_type' => 'recurring', 'status' => 'active', 'is_active' => true,
        'start_date' => '2026-10-01', 'expected_amount' => 50, 'recurrence_type' => 'monthly', 'recurrence_interval' => 1,
        'end_mode' => 'never', 'auto_create_transaction' => false]);
    $entry->occurrences()->create(['sequence_number' => 1, 'expected_date' => '2026-10-01', 'due_date' => $dueDate, 'expected_amount' => 50, 'status' => 'pending']);

    expect(app(DashboardService::class)->build($user, 2026, 10)['recurring_summary']['overdue_count'])->toBe($overdue);
})->with([
    'due yesterday' => ['2026-10-14', 1],
    'due today' => ['2026-10-15', 0],
    'due later' => ['2026-10-20', 0],
]);
