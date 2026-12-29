<?php

use App\Enums\ImportRowStatusEnum;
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
})->with([
    'start of year' => '2027-01-02',
    'mid year' => '2026-06-15',
    'end of year' => '2026-12-28',
]);
