<?php

use App\Enums\TransactionDirectionEnum;
use App\Enums\TransactionKindEnum;
use App\Enums\TransactionSourceTypeEnum;
use App\Models\Account;
use App\Models\AccountType;
use App\Models\Category;
use App\Models\CreditCardCycleCharge;
use App\Models\CreditDebtItem;
use App\Models\CreditDebtPayment;
use App\Models\RecurringEntry;
use App\Models\RecurringEntryOccurrence;
use App\Models\Scope;
use App\Models\SharedExpenseLedgerEntry;
use App\Models\TrackedItem;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Transactions\TransactionMutationService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

beforeEach(function () {
    $this->actor = User::factory()->create();
    $this->account = createTestAccount($this->actor, ['name' => 'Main', 'settings' => ['allow_negative_balance' => true]]);
    $this->other = createTestAccount($this->actor, ['name' => 'Savings', 'settings' => ['allow_negative_balance' => true]]);
    $this->category = Category::create(['user_id' => $this->actor->id, 'name' => 'Spese', 'slug' => 'g8-spese', 'direction_type' => 'expense', 'group_type' => 'expense', 'is_active' => true, 'is_selectable' => true]);
    $this->service = app(TransactionMutationService::class);
});

function g8Payload(object $test, array $attributes = []): array
{
    return [
        'account_id' => $test->account->id, 'category_id' => $test->category->id, 'type_key' => 'expense',
        'amount' => '50.00', 'transaction_date' => now()->toDateString(), 'description' => 'Payment', 'notes' => null,
        ...$attributes,
    ];
}

function g8Transfer(object $test): Transaction
{
    return $test->service->store($test->actor, g8Payload($test, [
        'type_key' => 'transfer', 'destination_account_id' => $test->other->id,
    ]));
}

function g8Counterparty(User $user): TrackedItem
{
    return TrackedItem::create(['user_id' => $user->id, 'name' => 'Ada', 'slug' => 'ada', 'is_active' => true, 'is_shared_expense_counterpart' => true]);
}

/** @return array<int, string> */
function g8Messages(Closure $action): array
{
    try {
        $action();
    } catch (ValidationException $exception) {
        return collect($exception->errors())->flatten()->all();
    }

    return [];
}

function g8Scheduled(object $test): Transaction
{
    $plan = RecurringEntry::create(['user_id' => $test->actor->id, 'account_id' => $test->account->id, 'title' => 'P', 'direction' => 'expense', 'currency' => 'EUR', 'entry_type' => 'recurring', 'status' => 'active', 'start_date' => now()->toDateString(), 'recurrence_type' => 'monthly', 'expected_amount' => 100]);
    $occurrence = RecurringEntryOccurrence::create(['recurring_entry_id' => $plan->id, 'account_id' => $test->account->id, 'sequence_number' => 1, 'expected_date' => now()->toDateString(), 'expected_amount' => 100, 'status' => 'pending']);

    return userTransaction($test->actor, $test->account, ['kind' => TransactionKindEnum::SCHEDULED->value, 'recurring_entry_occurrence_id' => $occurrence->id]);
}

/** Invoke a protected method of the service. */
function g8Invoke(TransactionMutationService $service, string $method, mixed ...$arguments): mixed
{
    return (fn () => $this->{$method}(...$arguments))->call($service);
}

it('does not allocate a transfer to a recurring occurrence', function () {
    expect(g8Messages(fn () => $this->service->store($this->actor, g8Payload($this, ['type_key' => 'transfer', 'payment_occurrence_uuid' => 'x']))))
        ->toBe([__('ui.this_transaction_or_occurrence_cannot_be_allocated_1c160612')])
        ->and(Transaction::count())->toBe(0);
});

it('rejects inaccessible accounts and adjustments that change nothing', function () {
    $foreign = createTestAccount(User::factory()->create());

    expect(g8Messages(fn () => $this->service->store($this->actor, g8Payload($this, ['account_id' => $foreign->id]))))
        ->toBe([__('transactions.validation.account_read_only')])
        ->and(g8Messages(fn () => $this->service->store($this->actor, g8Payload($this, ['type_key' => 'balance_adjustment', 'desired_balance' => 0]))))
        ->toBe([__('transactions.validation.balance_adjustment_no_difference')]);
});

it('protects refunded scheduled payments from being turned into counterparty expenses', function () {
    $scheduled = g8Scheduled($this);
    userTransaction($this->actor, $this->account, ['kind' => TransactionKindEnum::REFUND->value, 'direction' => 'income', 'refunded_transaction_id' => $scheduled->id]);
    $payload = g8Payload($this, ['is_shared_expense' => true, 'shared_expense_paid_by' => 'counterparty']);

    expect(g8Messages(fn () => $this->service->update($this->actor, $scheduled->fresh(), $payload)))
        ->toBe([__('transactions.validation.delete_refunded_original_blocked')]);
});

it('rechecks settlements inside the transaction before converting a payment', function () {
    $counterparty = g8Counterparty($this->actor);
    $scheduled = g8Scheduled($this);
    $settle = function () use ($scheduled, $counterparty): void {
        DB::table('shared_expense_settlements')->insert(['uuid' => (string) Str::uuid(), 'user_id' => $this->actor->id, 'counterparty_id' => $counterparty->id, 'transaction_id' => $scheduled->id, 'amount_cents' => 100, 'direction' => 'incoming', 'settled_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
    };
    // Simulates a settlement recorded concurrently, after the first check passed.
    DB::listen(function ($query) use ($settle, &$done): void {
        if (! $done && str_contains($query->sql, 'from "accounts"')) {
            $done = true;
            $settle();
        }
    });
    $payload = g8Payload($this, ['is_shared_expense' => true, 'shared_expense_paid_by' => 'counterparty']);

    expect(g8Messages(fn () => $this->service->update($this->actor, $scheduled, $payload)))
        ->toBe([__('transactions.validation.delete_blocked')]);
});

it('requires an active counterparty and a payer for shared ledger entries', function () {
    $paid = ['is_shared_expense' => true, 'shared_expense_paid_by' => 'counterparty'];

    expect(g8Messages(fn () => $this->service->store($this->actor, g8Payload($this, $paid))))
        ->toBe([__('ui.select_an_active_counterparty_870532ce')]);

    $counterparty = g8Counterparty($this->actor);
    $entry = $this->service->store($this->actor, g8Payload($this, [...$paid, 'shared_expense_counterparty_id' => $counterparty->id]));

    expect($entry)->toBeInstanceOf(SharedExpenseLedgerEntry::class)
        ->and(g8Messages(fn () => $this->service->updateSharedLedger($this->actor, $entry, g8Payload($this))))
        ->toBe([__('ui.select_a_payer_for_the_shared_expense_fc570456')]);
});

it('deletes, restores and purges both sides of a transfer', function () {
    $source = g8Transfer($this);

    $this->service->destroy($this->actor, $source);
    expect(Transaction::count())->toBe(0);

    $this->service->restore($this->actor, Transaction::withTrashed()->find($source->id));
    expect(Transaction::count())->toBe(2)
        ->and((float) $this->other->fresh()->current_balance)->toBe(50.0);

    $this->service->destroy($this->actor, $source->fresh());
    $this->service->forceDelete($this->actor, Transaction::withTrashed()->find($source->id));
    expect(Transaction::withTrashed()->count())->toBe(0)
        ->and((float) $this->other->fresh()->current_balance)->toBe(0.0);
});

it('finds the other side of a transfer linked only one way', function () {
    $source = g8Transfer($this);
    $source->forceFill(['related_transaction_id' => null])->save();

    $this->service->destroy($this->actor, $source);

    expect(Transaction::count())->toBe(0);
});

it('edits a transfer from its incoming side', function () {
    $destination = g8Transfer($this)->relatedTransaction;

    $this->service->update($this->actor, $destination, g8Payload($this, [
        'type_key' => 'transfer', 'destination_account_id' => $this->other->id, 'amount' => '70.00',
    ]));

    expect(Transaction::query()->pluck('amount')->map(fn ($amount) => (float) $amount)->all())->toBe([70.0, 70.0])
        ->and($destination->fresh()->direction)->toBe(TransactionDirectionEnum::INCOME)
        ->and((float) $this->other->fresh()->current_balance)->toBe(70.0);
});

it('turns a shared expense into a transfer that is no longer shared', function () {
    $scope = Scope::create(['user_id' => $this->actor->id, 'name' => 'Casa', 'is_active' => true]);
    $expense = userTransaction($this->actor, $this->account, [
        'scope_id' => $scope->id, 'shared_expense_counterparty_id' => g8Counterparty($this->actor)->id,
        'shared_expense_paid_by' => 'self', 'shared_expense_my_share_cents' => 5000, 'shared_expense_counterparty_share_cents' => 5000,
    ]);

    $this->service->update($this->actor, $expense, g8Payload($this, ['type_key' => 'transfer', 'destination_account_id' => $this->other->id]));

    $expense = $expense->fresh();
    expect($expense->is_transfer)->toBeTrue()
        ->and($expense->relatedTransaction->account_id)->toBe($this->other->id)
        ->and($expense->shared_expense_counterparty_id)->toBeNull()
        ->and($expense->shared_expense_paid_by)->toBeNull()
        ->and($expense->shared_expense_counterparty_share_cents)->toBeNull()
        ->and($expense->scope_id)->toBeNull();
});

it('turns a transfer into an expense keeping the chosen scope and sharing', function () {
    $source = g8Transfer($this);
    $scope = Scope::create(['user_id' => $this->actor->id, 'name' => 'Casa', 'is_active' => true]);
    $counterparty = g8Counterparty($this->actor);

    $this->service->update($this->actor, $source, g8Payload($this, [
        'scope_id' => $scope->id, 'is_shared_expense' => true, 'shared_expense_paid_by' => 'self',
        'shared_expense_counterparty_id' => $counterparty->id,
    ]));

    $expense = $source->fresh();
    expect(Transaction::count())->toBe(1)
        ->and($expense->is_transfer)->toBeFalse()
        ->and($expense->related_transaction_id)->toBeNull()
        ->and($expense->scope_id)->toBe($scope->id)
        ->and($expense->shared_expense_counterparty_id)->toBe($counterparty->id)
        ->and((float) $this->other->fresh()->current_balance)->toBe(0.0)
        ->and((float) $this->account->fresh()->current_balance)->toBe(-50.0);
});

it('only purges a credit or debt payment movement that really belongs to the payment', function () {
    $payment = fn (array $attributes = []) => (new CreditDebtPayment)->forceFill(['id' => 999, 'user_id' => $this->actor->id, 'transaction_id' => null, ...$attributes]);
    $purge = fn (CreditDebtPayment $payment) => $this->service->forceDeleteCreditDebtPaymentTransaction($this->actor, $payment);
    $foreignTransaction = userTransaction($other = User::factory()->create(), createTestAccount($other));
    $transaction = userTransaction($this->actor, $this->account, ['source_type' => TransactionSourceTypeEnum::GENERATED->value]);
    $manual = userTransaction($this->actor, $this->account, ['description' => 'Manual']);

    expect(fn () => $purge($payment(['user_id' => $other->id])))->toThrow(NotFoundHttpException::class)
        ->and(fn () => $purge($payment(['transaction_id' => $foreignTransaction->id])))->toThrow(NotFoundHttpException::class);
    $purge($payment());
    $purge($payment(['transaction_id' => 999999]));
    expect(Transaction::count())->toBe(3)
        ->and(g8Messages(fn () => $purge($payment(['transaction_id' => $transaction->id]))))->toBe([__('credit_debts.validation.payment_transaction_mismatch')])
        ->and(g8Messages(fn () => $purge($payment(['transaction_id' => $manual->id]))))->toBe([__('credit_debts.validation.payment_transaction_mismatch')])
        ->and(g8Messages(fn () => g8Invoke($this->service, 'ensureCreditDebtPaymentTransactionCanBeForceDeleted', $transaction, $payment(['transaction_id' => 1]))))
        ->toBe([__('credit_debts.validation.payment_transaction_mismatch')]);
});

it('explains why a movement cannot be deleted', function (string $kind, string $message) {
    $transaction = userTransaction($this->actor, $this->account, ['kind' => $kind]);

    expect(g8Messages(fn () => $this->service->destroy($this->actor, $transaction)))->toBe([__("transactions.validation.$message")]);
})->with([
    ['credit_card_settlement', 'delete_credit_card_settlement_blocked'],
    ['scheduled', 'delete_scheduled_blocked'],
    ['opening_balance', 'delete_opening_balance_blocked'],
    ['refund', 'delete_refund_blocked'],
]);

it('keeps settled, refunded and credit paid movements from being deleted', function () {
    $settled = userTransaction($this->actor, $this->account);
    DB::table('shared_expense_settlements')->insert(['uuid' => (string) Str::uuid(), 'user_id' => $this->actor->id, 'counterparty_id' => g8Counterparty($this->actor)->id, 'transaction_id' => $settled->id, 'amount_cents' => 100, 'direction' => 'incoming', 'settled_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
    $refunded = userTransaction($this->actor, $this->account, ['description' => 'Refunded']);
    userTransaction($this->actor, $this->account, ['kind' => 'refund', 'direction' => 'income', 'refunded_transaction_id' => $refunded->id]);
    $paid = userTransaction($this->actor, $this->account, ['description' => 'Debt']);
    CreditDebtPayment::create(['user_id' => $this->actor->id, 'credit_debt_item_id' => CreditDebtItem::factory()->forAccount($this->account)->create()->id, 'transaction_id' => $paid->id, 'account_id' => $this->account->id, 'currency_code' => 'EUR', 'amount' => 25, 'paid_at' => now()->toDateString()]);

    expect(g8Messages(fn () => $this->service->destroy($this->actor, $settled)))->toBe([__('transactions.validation.linked_obligation_locked')])
        ->and(g8Messages(fn () => $this->service->destroy($this->actor, $refunded)))->toBe([__('transactions.validation.delete_refunded_original_blocked')])
        ->and(g8Messages(fn () => $this->service->destroy($this->actor, $paid)))->toBe([__('transactions.validation.delete_credit_debt_payment_blocked')]);

    $refunded->delete();
    expect(g8Messages(fn () => $this->service->forceDelete($this->actor, $refunded)))->toBe([__('transactions.validation.delete_refunded_original_blocked')]);
});

it('only restores or purges trashed manual movements', function () {
    $live = userTransaction($this->actor, $this->account);
    expect(g8Messages(fn () => $this->service->restore($this->actor, $live)))->toBe([__('transactions.validation.restore_not_deleted')])
        ->and(g8Messages(fn () => $this->service->forceDelete($this->actor, $live)))->toBe([__('transactions.validation.force_delete_not_deleted')]);

    foreach (['credit_card_settlement' => ['restore_credit_card_settlement_blocked', 'force_delete_credit_card_settlement_blocked'], 'scheduled' => ['restore_blocked', 'force_delete_blocked']] as $kind => [$restore, $purge]) {
        $trashed = userTransaction($this->actor, $this->account, ['kind' => $kind]);
        $trashed->delete();

        expect(g8Messages(fn () => $this->service->restore($this->actor, $trashed)))->toBe([__("transactions.validation.$restore")])
            ->and(g8Messages(fn () => $this->service->forceDelete($this->actor, $trashed)))->toBe([__("transactions.validation.$purge")]);
    }
});

function g8CardAccount(User $user): Account
{
    return createTestAccount($user, ['name' => 'Card', 'settings' => ['allow_negative_balance' => true], 'account_type_id' => AccountType::query()->firstOrCreate(['code' => 'credit_card'], ['name' => 'Card', 'balance_nature' => 'liability'])->id]);
}

function g8Charge(Account $card, Account $payment): CreditCardCycleCharge
{
    return CreditCardCycleCharge::create([
        'credit_card_account_id' => $card->id, 'linked_payment_account_id' => $payment->id,
        'cycle_start_date' => now()->subDays(40)->toDateString(), 'cycle_end_date' => now()->subDays(10)->toDateString(),
        'payment_due_date' => now()->subDays(5)->toDateString(), 'statement_closing_day' => 1, 'payment_day' => 5,
        'charged_amount' => 0, 'processed_at' => now(),
    ]);
}

it('realigns the charged cycle when card movements change', function () {
    $card = g8CardAccount($this->actor);
    $charge = g8Charge($card, $this->account);
    $old = now()->subDays(20)->toDateString();
    userTransaction($this->actor, $card, ['amount' => 30, 'transaction_date' => $old, 'value_date' => $old]);
    $gone = userTransaction($this->actor, $card, ['amount' => 5, 'description' => 'Gone', 'transaction_date' => $old, 'value_date' => $old]);
    // A refund of a deleted purchase must not be attributed to the cycle.
    $refund = userTransaction($this->actor, $card, ['amount' => 5, 'kind' => 'refund', 'direction' => 'income', 'refunded_transaction_id' => $gone->id]);
    $gone->delete();

    $this->service->reconcileProcessedCreditCardCyclesForTransactions([$refund->fresh(), null]);

    expect((float) $charge->fresh()->meta['current_charged_amount'])->toBe(30.0)
        ->and($charge->fresh()->payment_transaction_id)->not->toBeNull();

    $settlement = Transaction::find($charge->fresh()->card_settlement_transaction_id);
    $this->service->reconcileProcessedCreditCardCyclesForTransactions([$settlement]);

    expect($charge->fresh()->meta['adjustments'])->toHaveCount(1);
});

it('ignores cycle candidates without an account or date', function () {
    expect(g8Invoke($this->service, 'processedCycleChargesForCandidates', [
        ['account_id' => null, 'transaction_date' => now()->toDateString()],
        ['account_id' => $this->account->id, 'transaction_date' => null],
    ]))->toBeEmpty();
});
