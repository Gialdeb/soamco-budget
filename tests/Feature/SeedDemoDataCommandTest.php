<?php

use App\Enums\AccountTypeCodeEnum;
use App\Enums\ImportRowStatusEnum;
use App\Enums\TransactionDirectionEnum;
use App\Enums\TransactionKindEnum;
use App\Models\Account;
use App\Models\Budget;
use App\Models\CreditDebtItem;
use App\Models\ImportRow;
use App\Models\RecurringEntry;
use App\Models\RecurringEntryManualCost;
use App\Models\Transaction;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(DatabaseSeeder::class);
});

test('it creates demo data in every area and can be rerun with fresh', function (string $today): void {
    Storage::fake('local');
    config(['features.credits_debts.enabled' => true]);
    $this->travelTo(CarbonImmutable::parse($today));

    $this->artisan('demo:seed')->assertSuccessful();
    $this->artisan('demo:seed')->assertFailed();
    $this->artisan('demo:seed', ['--fresh' => true])->assertSuccessful();

    $user = User::query()->where('email', 'demo@soamco.test')->sole();

    expect(Account::query()->where('user_id', $user->id)->count())->toBe(5)
        ->and(Transaction::query()->where('user_id', $user->id)->whereDate('transaction_date', '>', $today)->count())->toBe(0)
        ->and(RecurringEntry::query()->where('user_id', $user->id)->count())->toBeGreaterThanOrEqual(6)
        ->and(Budget::query()->where('user_id', $user->id)->count())->toBe(96)
        ->and(CreditDebtItem::query()->where('user_id', $user->id)->count())->toBe(2)
        ->and(ImportRow::query()->whereRelation('import', 'user_id', $user->id)->where('status', ImportRowStatusEnum::IMPORTED)->count())->toBeGreaterThanOrEqual(3)
        ->and(Transaction::query()->where('user_id', $user->id)->where('kind', TransactionKindEnum::REFUND)->count())->toBe(1)
        ->and(RecurringEntryManualCost::query()->whereRelation('recurringEntry', 'user_id', $user->id)->count())->toBe(3)
        ->and(RecurringEntry::query()->where('user_id', $user->id)->whereNotNull('promotion')->count())->toBe(1)
        ->and(User::query()->where('email', 'partner.demo@soamco.test')->exists())->toBeTrue();

    foreach (Account::query()->with('accountType')->where('user_id', $user->id)->get() as $account) {
        $movements = Transaction::query()->where('account_id', $account->id)->orderBy('transaction_date')->get();

        expect($account->opening_balance_date)->not->toBeNull()
            ->and($movements->filter(fn (Transaction $movement): bool => $movement->transaction_date->lt($account->opening_balance_date)))->toBeEmpty();

        if ($account->accountType->code === AccountTypeCodeEnum::CREDIT_CARD->value) {
            continue;
        }

        $balance = 0.0;

        foreach ($movements->groupBy(fn (Transaction $movement): string => $movement->transaction_date->toDateString()) as $date => $day) {
            $balance += $day->sum(fn (Transaction $movement): float => ($movement->direction === TransactionDirectionEnum::INCOME ? 1 : -1) * (float) $movement->amount);

            expect(round($balance, 2))->toBeGreaterThanOrEqual(0.0, "{$account->name} is negative on {$date}");
        }

        expect((float) $movements->min('balance_after'))->toBeGreaterThanOrEqual(0.0, "{$account->name} has a negative running balance");
    }
})->with([
    'start of year' => '2027-01-02',
    'mid year' => '2026-06-15',
    'end of year' => '2026-12-28',
]);

test('in production it runs only after confirmation', function (): void {
    Storage::fake('local');
    $this->app['env'] = 'production';

    $this->artisan('demo:seed')
        ->expectsConfirmation('Are you sure you want to run this command?', 'no')
        ->assertFailed();

    expect(User::query()->where('email', 'demo@soamco.test')->exists())->toBeFalse();

    $this->artisan('demo:seed')
        ->expectsConfirmation('Are you sure you want to run this command?', 'yes')
        ->assertSuccessful();
    $this->artisan('demo:seed', ['--fresh' => true, '--force' => true])->assertSuccessful();
});
