<?php

use App\Enums\AccountTypeCodeEnum;
use App\Enums\TransactionKindEnum;
use App\Models\Account;
use App\Models\AccountType;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Accounts\AccountBalanceConstraintService;
use App\Services\Accounts\AccountOpeningBalanceService;
use Illuminate\Validation\ValidationException;

function g4Type(string $code): AccountType
{
    return AccountType::query()->findOrFail(AccountType::query()->firstOrCreate(['code' => $code], ['name' => $code, 'balance_nature' => 'asset'])->id);
}

test('credit card settings ignore absent keys and drop cleared ones', function () {
    $result = app(AccountBalanceConstraintService::class)->normalizeSettings(
        g4Type(AccountTypeCodeEnum::CREDIT_CARD->value),
        ['payment_day' => '', 'credit_limit' => '1500.555'],
        ['payment_day' => 10, 'statement_closing_day' => 5],
    );

    expect($result)->toBe(['statement_closing_day' => 5, 'credit_limit' => 1500.56]);
});

test('other account types keep custom settings and drop cleared ones', function () {
    $result = app(AccountBalanceConstraintService::class)->normalizeSettings(
        g4Type(AccountTypeCodeEnum::PAYMENT_ACCOUNT->value),
        ['nickname' => 'Main', 'color' => null],
        ['color' => 'red', 'credit_limit' => 100],
    );

    expect($result['nickname'])->toBe('Main')
        ->and($result)->not->toHaveKeys(['color', 'credit_limit']);
});

test('balance rules skip untyped accounts and reject forbidden negative balances', function () {
    $service = app(AccountBalanceConstraintService::class);
    $untyped = (new Account)->setRelation('accountType', null);
    $service->ensureBalanceAllowed($untyped, -10);
    expect($service->creditLimit($untyped))->toBeNull();

    $cash = (new Account)->setRelation('accountType', g4Type(AccountTypeCodeEnum::CASH_ACCOUNT->value));
    expect(fn () => $service->ensureBalanceAllowed($cash, -1))
        ->toThrow(ValidationException::class, __('transactions.validation.account_negative_balance_not_allowed'));
});

test('the opening balance date falls back to the existing transaction, the account and finally the active year', function () {
    $user = User::factory()->create();
    $service = app(AccountOpeningBalanceService::class);
    $openingDate = fn (Account $account): string => Transaction::query()->where('account_id', $account->id)->where('kind', TransactionKindEnum::OPENING_BALANCE->value)->sole()->transaction_date->toDateString();

    $fresh = createTestAccount($user, ['opening_balance_date' => null]);
    $service->sync($fresh, 50.0, 'positive', null, $user);
    expect($openingDate($fresh))->toBe(now()->year.'-01-01')
        ->and($fresh->fresh()->opening_balance_date->toDateString())->toBe(now()->year.'-01-01');

    Transaction::query()->where('account_id', $fresh->id)->update(['transaction_date' => '2025-03-04']);
    $service->sync($fresh, 60.0, 'positive', null, $user);
    expect($openingDate($fresh))->toBe('2025-03-04');

    $dated = createTestAccount($user, ['opening_balance_date' => '2025-06-07', 'settings' => ['allow_negative_balance' => true]]);
    $service->sync($dated, 70.0, 'negative', null, $user);
    expect($openingDate($dated))->toBe('2025-06-07')
        ->and((float) $dated->fresh()->opening_balance)->toBe(-70.0);
});
