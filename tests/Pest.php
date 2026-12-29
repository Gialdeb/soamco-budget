<?php

use App\Enums\AccountBalanceNatureEnum;
use App\Enums\CategoryDirectionTypeEnum;
use App\Enums\CategoryGroupTypeEnum;
use App\Enums\RecurringEndModeEnum;
use App\Enums\RecurringEntryRecurrenceTypeEnum;
use App\Enums\RecurringEntryStatusEnum;
use App\Enums\RecurringEntryTypeEnum;
use App\Enums\TransactionDirectionEnum;
use App\Enums\TransactionSourceTypeEnum;
use App\Enums\TransactionStatusEnum;
use App\Models\Account;
use App\Models\AccountType;
use App\Models\Bank;
use App\Models\Category;
use App\Models\CreditDebtItem;
use App\Models\Merchant;
use App\Models\Scope;
use App\Models\TrackedItem;
use App\Models\Transaction;
use App\Models\User;
use App\Models\UserYear;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "pest()" function to bind a different classes or traits.
|
*/

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Feature');

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
|
| When you're writing tests, you often need to check that values meet certain conditions. The
| "expect()" function gives you access to a set of "expectations" methods that you can use
| to assert different things. Of course, you may extend the Expectation API at any time.
|
*/

expect()->extend('toBeOne', function () {
    return $this->toBe(1);
});

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
|
| While Pest is very powerful out-of-the-box, you may have some testing code specific to your
| project that you don't want to repeat in every file. Here you can also expose helpers as
| global functions to help you to reduce the number of lines of code in your test files.
|
*/

function something()
{
    // ..
}

function accountTypeUuidFor(string $code): string
{
    return AccountType::query()->firstOrCreate(
        ['code' => $code],
        [
            'name' => str($code)->replace('_', ' ')->title()->value(),
            'balance_nature' => AccountBalanceNatureEnum::ASSET->value,
        ],
    )->uuid;
}

function userAccount(User $user, array $attributes = []): Account
{
    $accountTypeId = $attributes['account_type_id']
        ?? AccountType::query()->firstOrCreate(
            ['code' => 'payment_account'],
            [
                'name' => 'Conto di pagamento',
                'balance_nature' => AccountBalanceNatureEnum::ASSET->value,
            ],
        )->id;

    return Account::query()->create([
        'user_id' => $user->id,
        'account_type_id' => $accountTypeId,
        'name' => 'Account '.fake()->unique()->word(),
        'currency_code' => $user->base_currency_code,
        'currency' => $user->base_currency_code,
        'is_manual' => true,
        'is_active' => true,
        ...$attributes,
    ]);
}

function createTestAccount(User $user, array $attributes = []): Account
{
    $bankId = $attributes['bank_id']
        ?? Bank::query()->firstOrCreate(
            ['slug' => 'test-bank'],
            [
                'uuid' => (string) Str::uuid(),
                'name' => 'Test Bank',
                'country_code' => 'IT',
                'is_active' => true,
            ],
        )->id;

    $accountTypeId = $attributes['account_type_id']
        ?? AccountType::query()->firstOrCreate(
            ['code' => 'payment_account'],
            [
                'uuid' => (string) Str::uuid(),
                'name' => 'Conto di pagamento',
                'balance_nature' => AccountBalanceNatureEnum::ASSET->value,
            ],
        )->id;

    $scopeId = $attributes['scope_id']
        ?? Scope::query()->firstOrCreate(
            [
                'user_id' => $user->id,
                'name' => 'Personal',
            ],
            [
                'is_active' => true,
            ],
        )->id;

    return Account::query()->create([
        'user_id' => $user->id,
        'bank_id' => $bankId,
        'account_type_id' => $accountTypeId,
        'scope_id' => $scopeId,
        'name' => 'Test account',
        'iban' => null,
        'account_number_masked' => '****1234',
        'currency' => $user->base_currency_code,
        'currency_code' => $user->base_currency_code,
        'opening_balance' => 0,
        'current_balance' => 0,
        'opening_balance_date' => now()->toDateString(),
        'is_manual' => true,
        'is_active' => true,
        'notes' => null,
        'settings' => null,
        'user_bank_id' => null,
        ...$attributes,
    ]);
}

function userTransaction(User $user, Account $account, array $attributes = []): Transaction
{
    return Transaction::query()->create([
        'user_id' => $user->id,
        'account_id' => $account->id,
        'direction' => TransactionDirectionEnum::EXPENSE->value,
        'amount' => '100.00',
        'currency' => $account->currency,
        'description' => 'Test transaction',
        'transaction_date' => now()->toDateString(),
        'value_date' => now()->toDateString(),
        'source_type' => TransactionSourceTypeEnum::MANUAL->value,
        'status' => TransactionStatusEnum::CONFIRMED->value,
        ...$attributes,
    ]);
}

/** Seed a pre-Step-2 snapshot before installing the new identity guards. */
function legacyCreditDebtItem(User $user, array $attributes = []): CreditDebtItem
{
    $migration = require base_path('database/migrations/2026_10_15_080945_protect_manual_credit_debt_subject_identity.php');
    $migration->down();
    try {
        $id = DB::table('credit_debt_items')->insertGetId([
            'uuid' => (string) Str::uuid(), 'user_id' => $user->id, 'type' => 'credit', 'description' => 'Legacy snapshot',
            'total_amount' => '100.00', 'currency_code' => 'EUR', 'created_at' => now(), 'updated_at' => now(), ...$attributes,
        ]);
    } finally {
        $migration->up();
    }

    return CreditDebtItem::withTrashed()->findOrFail($id);
}

function recurringManagementContext(): array
{
    $user = User::factory()->create();

    UserYear::query()->create([
        'user_id' => $user->id,
        'year' => 2026,
        'is_closed' => false,
    ]);

    $accountType = AccountType::query()->firstOrCreate([
        'code' => 'payment_account',
    ], [
        'name' => 'Conto di pagamento',
        'balance_nature' => 'asset',
    ]);

    $account = Account::query()->create([
        'user_id' => $user->id,
        'account_type_id' => $accountType->id,
        'name' => 'Primary account',
        'currency' => 'EUR',
        'currency_code' => 'EUR',
        'opening_balance' => '1000.00',
        'current_balance' => '1000.00',
        'is_manual' => true,
        'is_active' => true,
    ]);

    $secondAccount = Account::query()->create([
        'user_id' => $user->id,
        'account_type_id' => $accountType->id,
        'name' => 'Secondary account',
        'currency' => 'EUR',
        'currency_code' => 'EUR',
        'opening_balance' => '500.00',
        'current_balance' => '500.00',
        'is_manual' => true,
        'is_active' => true,
    ]);

    $scope = Scope::query()->create([
        'user_id' => $user->id,
        'name' => 'Family',
        'type' => 'household',
        'color' => '#000000',
        'is_active' => true,
    ]);

    $category = Category::query()->create([
        'user_id' => $user->id,
        'name' => 'Rent',
        'slug' => 'rent-'.fake()->unique()->slug(),
        'direction_type' => CategoryDirectionTypeEnum::EXPENSE->value,
        'group_type' => CategoryGroupTypeEnum::EXPENSE->value,
        'is_active' => true,
        'is_selectable' => true,
    ]);

    $merchant = Merchant::query()->create([
        'user_id' => $user->id,
        'name' => 'Landlord',
        'normalized_name' => 'landlord',
        'is_active' => true,
    ]);

    $trackedItem = TrackedItem::query()->create([
        'user_id' => $user->id,
        'name' => 'Home',
        'slug' => 'home-'.fake()->unique()->slug(),
        'type' => 'asset',
        'is_active' => true,
    ]);

    return compact('user', 'account', 'secondAccount', 'scope', 'category', 'merchant', 'trackedItem');
}

function recurringManagementPayload(array $context, array $overrides = []): array
{
    return [
        'title' => 'Rent recurring entry',
        'account_id' => $context['account']->id,
        'scope_id' => $context['scope']->id,
        'category_id' => $context['category']->id,
        'tracked_item_id' => $context['trackedItem']->id,
        'merchant_id' => $context['merchant']->id,
        'description' => 'Recurring rent payment',
        'notes' => 'Recurring management notes',
        'direction' => TransactionDirectionEnum::EXPENSE->value,
        'currency' => 'EUR',
        'entry_type' => RecurringEntryTypeEnum::RECURRING->value,
        'status' => RecurringEntryStatusEnum::ACTIVE->value,
        'recurrence_type' => RecurringEntryRecurrenceTypeEnum::MONTHLY->value,
        'recurrence_interval' => 1,
        'recurrence_rule' => ['mode' => 'day_of_month', 'day' => 15],
        'start_date' => '2026-01-15',
        'end_date' => null,
        'end_mode' => RecurringEndModeEnum::NEVER->value,
        'occurrences_limit' => null,
        'expected_amount' => 50,
        'is_amount_variable' => false,
        'total_amount' => null,
        'installments_count' => null,
        'auto_generate_occurrences' => true,
        'auto_create_transaction' => false,
        'is_active' => true,
        'reminder_days_before' => [],
        ...$overrides,
    ];
}

/** @return array<string, string> Authorization header of a mobile client. */
function managerHeaders(User $user): array
{
    $user->assignRole(Role::findOrCreate('user'));

    return ['Authorization' => 'Bearer '.$user->createToken('iOS')->plainTextToken];
}
