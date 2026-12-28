<?php

use App\Models\AccountType;
use App\Models\Budget;
use App\Models\Category;
use App\Models\Transaction;
use App\Models\User;
use App\Models\UserYear;
use App\Services\Reports\AccountReportExportService;
use App\Services\Reports\AccountReportPdfRenderer;
use App\Services\Reports\AccountVisionReportService;
use App\Services\Reports\CategoryAnalysisReportService;
use App\Services\Reports\CategoryBreakdownReportService;
use App\Services\Reports\PeriodOverviewReportService;
use App\Services\Transactions\OperationalLedgerAnalyticsService;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->travelTo('2026-05-15 12:00:00');
    app()->setLocale('en');
    $this->actor = User::factory()->create(['base_currency_code' => 'EUR', 'locale' => 'en']);
    foreach ([2025, 2026] as $year) {
        UserYear::create(['user_id' => $this->actor->id, 'year' => $year, 'is_closed' => false]);
    }
    $this->account = createTestAccount($this->actor, ['name' => 'Main', 'opening_balance' => 1000, 'current_balance' => 1000, 'opening_balance_date' => '2025-01-01']);
});

function g7Category(object $test, string $name, string $group, string $direction = 'expense', ?Category $parent = null, ?string $color = null): Category
{
    return Category::create(['user_id' => $test->actor->id, 'parent_id' => $parent?->id, 'name' => $name, 'slug' => str($name)->slug()->value(), 'group_type' => $group, 'direction_type' => $direction, 'color' => $color, 'is_active' => true, 'is_selectable' => true]);
}

function g7Tx(object $test, ?Category $category, float $amount, string $date = '2026-05-10', array $attributes = []): Transaction
{
    return userTransaction($test->actor, $test->account, [
        'category_id' => $category?->id, 'amount' => $amount, 'transaction_date' => $date, 'value_date' => $date,
        'direction' => 'expense', 'kind' => 'manual', 'currency' => 'EUR', 'currency_code' => 'EUR', 'base_currency_code' => 'EUR', 'converted_base_amount' => $amount,
        ...$attributes,
    ]);
}

/** A movement in a foreign currency with no conversion available. */
function g7Unconvertible(object $test, Category $category, string $date = '2026-05-10'): Transaction
{
    $transaction = g7Tx($test, $category, 999, $date);
    DB::table('transactions')->where('id', $transaction->id)->update(['currency' => 'USD', 'currency_code' => 'USD', 'converted_base_amount' => null]);

    return $transaction;
}

function g7Build(string $service, object $test, array $input = [], int $year = 2026, ?int $month = 5): array
{
    return app($service)->build($test->actor, $year, $month, $input);
}

$periodBounds = [
    'annual' => ['annual', '2026'],
    'monthly' => ['monthly', 'May 2026'],
    'last three months' => ['last_3_months', 'May'],
    'last six months' => ['last_6_months', 'May'],
    'year to date' => ['ytd', 'May'],
];

test('every report builds the requested period with its own range and label', function (string $period, string $label) {
    $expense = g7Category($this, 'Food', 'expense');
    g7Tx($this, $expense, 40, '2026-05-10');
    g7Tx($this, $expense, 7, '2026-01-10');
    g7Tx($this, $expense, 500, '2025-10-10');
    $expected = ['annual' => 47.0, 'monthly' => 40.0, 'last_3_months' => 40.0, 'last_6_months' => 47.0, 'ytd' => 47.0][$period];

    $overview = g7Build(PeriodOverviewReportService::class, $this, ['period' => $period]);
    $breakdown = g7Build(CategoryBreakdownReportService::class, $this, ['period' => $period]);
    $analysis = g7Build(CategoryAnalysisReportService::class, $this, ['period' => $period]);
    $vision = g7Build(AccountVisionReportService::class, $this, ['period' => $period]);
    $export = g7Build(AccountReportExportService::class, $this, ['period' => $period]);

    expect($overview['kpis']['expense_total_raw'])->toBe($expected)
        ->and($breakdown['summary']['total_selected_raw'])->toBe($expected)
        ->and($overview['meta']['period_label'])->toContain($label)
        ->and($breakdown['meta']['period_label'])->toContain($label)
        ->and($analysis['meta']['period_label'])->toContain($label)
        ->and($analysis['meta']['previous_period_label'])->not->toBeEmpty()
        ->and($vision['meta']['period_label'])->toContain($label)
        ->and($vision['meta']['previous_period_label'])->not->toBeEmpty()
        ->and($export['meta']['period_label'])->toContain($label)
        ->and($export['meta']['transactions_count'])->toBe(['annual' => 2, 'monthly' => 1, 'last_3_months' => 1, 'last_6_months' => 2, 'ytd' => 2][$period]);
})->with($periodBounds);

test('reports fall back to the newest year and current month when the request is unusable', function (string $service) {
    $report = app($service)->build($this->actor, 2019, null, ['year' => 1990, 'period' => 'monthly', 'account_uuid' => 'unknown']);

    expect($report['filters']['year'])->toBe(2026)
        ->and($report['filters']['month'])->toBe(5)
        ->and($report['filters']['account_uuid'])->toBeNull();
})->with([PeriodOverviewReportService::class, CategoryBreakdownReportService::class, CategoryAnalysisReportService::class, AccountVisionReportService::class, AccountReportExportService::class]);

test('reports use the default month when no month is requested', function (string $service) {
    expect(app($service)->build($this->actor, 2026, 3, ['period' => 'monthly'])['filters']['month'])->toBe(3);
})->with([PeriodOverviewReportService::class, CategoryBreakdownReportService::class, CategoryAnalysisReportService::class, AccountVisionReportService::class, AccountReportExportService::class]);

test('movements without a base currency conversion are counted apart and never summed', function () {
    $expense = g7Category($this, 'Food', 'expense');
    g7Tx($this, $expense, 40);
    g7Unconvertible($this, $expense);
    g7Unconvertible($this, $expense, '2026-04-10');

    $overview = g7Build(PeriodOverviewReportService::class, $this, ['period' => 'monthly']);
    $breakdown = g7Build(CategoryBreakdownReportService::class, $this, ['period' => 'monthly']);
    $analysis = g7Build(CategoryAnalysisReportService::class, $this, ['period' => 'monthly']);
    $vision = g7Build(AccountVisionReportService::class, $this, ['period' => 'monthly']);
    $export = g7Build(AccountReportExportService::class, $this, ['period' => 'monthly']);

    expect($overview['kpis']['expense_total_raw'])->toBe(40.0)
        ->and($overview['meta']['unresolved_transactions_count'])->toBe(1)
        ->and($overview['kpis']['transactions_count'])->toBe(1)
        ->and($breakdown['meta']['unresolved_transactions_count'])->toBe(1)
        ->and($analysis['meta']['unresolved_transactions_count'])->toBe(1)
        ->and(array_sum($vision['cash_flow']['expense_values']))->toEqual(40.0)
        ->and(collect($export['groups'][0]['transactions'])->pluck('amount_raw')->sort()->values()->all())->toEqual([-999.0, -40.0]);
});

test('rows the ledger returns outside the period are ignored by the trend charts', function () {
    $expense = g7Category($this, 'Food', 'expense');
    $outside = g7Tx($this, $expense, 40, '2024-01-01')->fresh();
    $this->partialMock(OperationalLedgerAnalyticsService::class)->shouldReceive('transactionsForPeriod')->andReturn(Transaction::query()->whereKey($outside->id)->get());

    $overview = g7Build(PeriodOverviewReportService::class, $this, ['period' => 'monthly']);
    $breakdown = g7Build(CategoryBreakdownReportService::class, $this, ['period' => 'monthly']);
    $vision = g7Build(AccountVisionReportService::class, $this, ['period' => 'monthly']);

    expect(array_sum($overview['trend']['expense_values']))->toEqual(0)
        ->and(array_sum($breakdown['trend']['series'][0]['values']))->toEqual(0)
        ->and(array_sum($vision['cash_flow']['expense_values']))->toEqual(0);
});

test('category focus keeps only the matching groups and labels the scope', function (string $focus, float $total, string $label) {
    g7Tx($this, g7Category($this, 'Salary', 'income', 'income'), 1000, '2026-05-01', ['direction' => 'income']);
    g7Tx($this, g7Category($this, 'Food', 'expense'), 40);
    g7Tx($this, g7Category($this, 'Fund', 'saving'), 100);
    g7Tx($this, g7Category($this, 'Stocks', 'investment'), 200);

    $report = g7Build(CategoryBreakdownReportService::class, $this, ['period' => 'monthly', 'focus' => $focus, 'account_uuid' => $this->account->uuid]);

    expect($report['summary']['total_selected_raw'])->toBe($total)
        ->and($report['meta']['focus_label'])->toBe(__('reports.categories.filters.focuses.'.$label))
        ->and($report['meta']['scope_label'])->toContain('Main');
})->with([
    'income' => ['income', 1000.0, 'income'],
    'expense' => ['expense', 40.0, 'expense'],
    'saving' => ['saving', 300.0, 'saving'],
    'unknown' => ['bogus', 1340.0, 'all'],
]);

test('category nodes use the custom colour or the colour of their group', function () {
    $colors = [
        'income' => ['income', 'income', '#57a773'], 'expense' => ['expense', 'expense', '#d95450'], 'bill' => ['bill', 'expense', '#d9a441'],
        'debt' => ['debt', 'expense', '#8660d8'], 'saving' => ['saving', 'expense', '#4f6fd8'], 'investment' => ['investment', 'expense', '#0f766e'],
        'tax' => ['tax', 'expense', '#b45309'], 'in' => ['transfer', 'income', '#57a773'], 'out' => ['transfer', 'expense', '#d95450'], 'mixed' => ['transfer', 'mixed', '#64748b'],
    ];
    foreach ($colors as $name => [$group, $direction]) {
        g7Tx($this, g7Category($this, $name, $group, $direction), 10);
    }
    $root = g7Category($this, 'Painted', 'expense', 'expense', color: '#123456');
    g7Tx($this, g7Category($this, 'Leaf', 'expense', 'expense', g7Category($this, 'Child', 'expense', 'expense', $root)), 0);

    $nodes = collect(g7Build(CategoryBreakdownReportService::class, $this, ['period' => 'monthly', 'exclude_internal' => false])['composition']['sunburst_nodes'])->keyBy('label');

    foreach ($colors as $name => [, , $color]) {
        expect($nodes[$name]['color'])->toBe($color);
    }
    expect($nodes['Painted']['color'])->toBe('#123456')
        ->and($nodes['Painted']['share_percentage'])->toBe(0.0)
        ->and($nodes['Painted']['children'][0]['children'][0]['share_percentage'])->toBe(0.0);
});

test('a period made only of zero amounts shows no shares', function () {
    g7Tx($this, g7Category($this, 'Food', 'expense'), 0);

    $report = g7Build(CategoryBreakdownReportService::class, $this, ['period' => 'monthly']);

    expect($report['top_categories'][0]['share_percentage'])->toBe(0.0)
        ->and($report['composition']['sunburst_nodes'][0]['share_label'])->toBe('0.0%');
});

test('category analysis flags an exceeded monthly budget and ignores budgets of other months', function () {
    $expense = g7Category($this, 'Food', 'expense');
    g7Tx($this, $expense, 150);
    g7Tx($this, $expense, 30, '2026-05-11', ['kind' => 'refund', 'direction' => 'income']);
    g7Tx($this, $expense, 500, '2026-05-12', ['direction' => 'income']);
    g7Tx($this, $expense, 100, '2025-05-10');
    foreach ([4 => 1000, 5 => 100] as $month => $amount) {
        Budget::create(['user_id' => $this->actor->id, 'category_id' => $expense->id, 'year' => 2026, 'month' => $month, 'amount' => $amount, 'budget_type' => 'limit']);
    }

    $report = g7Build(CategoryAnalysisReportService::class, $this, ['period' => 'monthly', 'category_uuid' => $expense->uuid]);

    expect((float) $report['summary']['total_spent_raw'])->toBe(120.0)
        ->and($report['meta']['budget']['total_raw'])->toEqual(100.0)
        ->and($report['meta']['budget']['status'])->toBe('over')
        ->and($report['meta']['insight']['title'])->toBe(__('reports.categoryAnalysis.insight.overBudgetTitle'));
});

test('category analysis compares with the previous year when there is no budget', function (float $current, string $title) {
    $tax = g7Category($this, 'Levy', 'tax');
    g7Tx($this, $tax, $current);
    g7Tx($this, $tax, 100, '2025-05-10');
    g7Tx($this, g7Category($this, 'Loan', 'debt'), 5);
    g7Tx($this, g7Category($this, 'Power', 'bill'), 5);

    $report = g7Build(CategoryAnalysisReportService::class, $this, ['period' => 'monthly', 'category_uuid' => $tax->uuid]);

    expect($report['meta']['insight']['title'])->toBe(__('reports.categoryAnalysis.insight.'.$title));
})->with([[150.0, 'spendingUpTitle'], [50.0, 'spendingDownTitle']]);

test('category analysis colours each expense group', function () {
    foreach (['bill', 'debt', 'tax'] as $group) {
        g7Tx($this, g7Category($this, $group, $group), 10);
    }

    $json = json_encode(g7Build(CategoryAnalysisReportService::class, $this, ['period' => 'monthly']));

    expect($json)->toContain('#f97316', '#8b5cf6', '#b45309');
});

test('the account view labels account types and reads a future balance from the account', function () {
    foreach (['credit_card' => 'Card', 'cash_account' => 'Wallet'] as $code => $name) {
        $type = AccountType::query()->firstOrCreate(['code' => $code], ['name' => $name, 'balance_nature' => $code === 'credit_card' ? 'liability' : 'asset']);
        createTestAccount($this->actor, ['name' => $name, 'account_type_id' => $type->id, 'current_balance' => 77]);
    }

    $report = g7Build(AccountVisionReportService::class, $this, ['period' => 'annual']);
    $accounts = collect($report['accounts'])->keyBy('name');

    expect($accounts['Card']['type_label'])->toBe(__('reports.accounts.types.credit_card'))
        ->and($accounts['Wallet']['type_label'])->toBe(__('reports.accounts.types.cash'))
        ->and($accounts['Wallet']['current_balance_raw'])->toEqual(77.0);
});

test('the pdf renderer handles empty reports and idle accounts and marks losses', function () {
    $empty = createTestAccount($this->actor, ['name' => 'Idle', 'opening_balance' => 0]);
    $service = app(AccountReportExportService::class);
    $renderer = app(AccountReportPdfRenderer::class);

    $nothing = $service->build($this->actor, 2026, 5, ['period' => 'monthly', 'account_uuid' => $empty->uuid]);
    $idle = $service->build($this->actor, 2026, 5, ['period' => 'monthly']);
    g7Tx($this, g7Category($this, 'Food', 'expense'), 40);
    $loss = $service->build($this->actor, 2026, 5, ['period' => 'monthly']);

    expect($nothing['groups'])->toBe([])
        ->and($renderer->render($nothing))->toStartWith('%PDF')
        ->and($idle['groups'])->toHaveCount(1)->and($idle['groups'][0]['transactions'])->toBe([])
        ->and($renderer->render($idle))->toStartWith('%PDF')
        ->and($loss['meta']['net_change_raw'])->toEqual(-40.0)
        ->and($renderer->render($loss))->toStartWith('%PDF');
});
