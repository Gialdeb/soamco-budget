<?php

use App\Models\Category;
use App\Models\RecurringEntry;
use App\Models\RecurringEntryOccurrence;
use App\Models\TrackedItem;
use App\Models\Transaction;
use App\Models\User;
use App\Models\UserYear;
use App\Services\Counterparties\CounterpartyBankMutation;
use App\Services\Recurring\AllocateOccurrencePaymentService;
use App\Services\Recurring\AutomaticPaymentVerificationService;
use App\Services\Recurring\ManageOccurrencePaymentService;
use App\Services\Recurring\RecurringEntryPostingService;
use App\Services\Recurring\RecurringPlanRefundService;
use App\Services\Recurring\TransactionRefundService;
use App\Services\Recurring\UndoRecurringOccurrenceConversionService;
use App\Services\Recurring\UpdateRecurringOccurrenceAmountService;
use App\Services\Recurring\UpdateRecurringOccurrenceService;
use App\Services\Salary\SalaryEmploymentService;
use App\Services\Salary\SalaryOccurrenceService;
use App\Services\SharedExpenses\SharedExpenseOccurrencePostingService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-06-15 12:00:00'));
});

/** A monthly plan owned by a fresh user, with one occurrence due today. */
function g6Occurrence(array $plan = [], array $row = []): RecurringEntryOccurrence
{
    $user = User::factory()->create();
    UserYear::create(['user_id' => $user->id, 'year' => 2026, 'is_closed' => false]);
    $account = createTestAccount($user, ['opening_balance' => 1000, 'current_balance' => 1000]);
    $direction = $plan['direction'] ?? 'expense';
    $category = Category::create(['user_id' => $user->id, 'name' => 'Bill', 'slug' => 'bill', 'direction_type' => $direction, 'group_type' => $direction, 'is_active' => true, 'is_selectable' => true]);
    $entry = RecurringEntry::create(['user_id' => $user->id, 'account_id' => $account->id, 'category_id' => $category->id,
        'title' => 'Bill', 'direction' => $direction, 'currency' => 'EUR', 'entry_type' => 'recurring', 'status' => 'active', 'is_active' => true,
        'recurrence_type' => 'monthly', 'recurrence_interval' => 1, 'start_date' => '2026-06-15', 'end_mode' => 'never', 'expected_amount' => 20,
        'is_amount_variable' => true, 'auto_generate_occurrences' => false, 'auto_create_transaction' => false, ...$plan]);

    return $entry->occurrences()->create(['sequence_number' => 1, 'expected_date' => '2026-06-15', 'due_date' => '2026-06-15', 'expected_amount' => 20, 'status' => 'pending', ...$row]);
}

function g6Payment(RecurringEntryOccurrence $occurrence, array $attributes = []): Transaction
{
    $entry = $occurrence->recurringEntry;

    return userTransaction($entry->user, $entry->account, ['amount' => 20, 'kind' => 'manual', ...$attributes]);
}

function g6Post(RecurringEntryOccurrence $occurrence, array $metadata = []): Transaction
{
    return app(RecurringEntryPostingService::class)->post($occurrence, $occurrence->recurringEntry->user, $metadata);
}

function g6Manage(RecurringEntryOccurrence $occurrence, array $data): RecurringEntryOccurrence
{
    return app(ManageOccurrencePaymentService::class)->manage($occurrence, $occurrence->recurringEntry->user, [
        'request_id' => (string) Str::uuid(), 'reason' => 'already_paid', ...$data,
    ]);
}

function g6Message(Closure $callback): ?string
{
    try {
        $callback();
    } catch (ValidationException $exception) {
        return collect($exception->errors())->flatten()->first();
    }

    return null;
}

it('refuses payment management actions that do not fit the occurrence', function (Closure $arrange, array $data, string $message) {
    $occurrence = g6Occurrence();
    $extra = $arrange($occurrence);
    $transactions = Transaction::count();

    expect(g6Message(fn () => g6Manage($occurrence, [...$data, ...($extra ?? [])])))->toBe(__($message))
        ->and(Transaction::count())->toBe($transactions)
        ->and($occurrence->paymentEvents()->count())->toBe(0);
})->with([
    'not due' => [fn ($o) => $o->forceFill(['not_due' => ['previous_status' => 'pending']])->save() ? null : null, ['action' => 'confirm'], 'ui.not_due_protected'],
    'duplicate charge can only be reviewed' => [fn () => null, ['action' => 'confirm', 'reason' => 'duplicate_charge'], 'payment_management.review_only'],
    'cancel with money already paid' => [function ($o) {
        app(AllocateOccurrencePaymentService::class)->allocate($o, g6Payment($o, ['amount' => 5]), $o->recurringEntry->user, '5.00');
    }, ['action' => 'cancel', 'reason' => 'not_charged'], 'payment_management.protected'],
    'confirm without payment' => [fn () => null, ['action' => 'confirm'], 'payment_management.no_payment'],
    'correct a cancelled occurrence' => [fn ($o) => $o->update(['status' => 'cancelled']) ? null : null, ['action' => 'correct'], 'payment_management.protected'],
    'correct without payment' => [fn () => null, ['action' => 'correct'], 'payment_management.no_payment'],
    'unknown action' => [fn () => null, ['action' => 'archive'], 'payment_management.invalid'],
    'record over an unlinked payment' => [function ($o) {
        g6Payment($o, ['amount' => 5, 'recurring_entry_occurrence_id' => $o->id]);
    }, ['action' => 'record', 'actual_amount' => 20, 'actual_date' => '2026-06-15'], 'payment_management.protected'],
    'record a mismatching transaction' => [fn ($o) => ['transaction_uuid' => g6Payment($o, ['amount' => 7])->uuid], ['action' => 'record', 'actual_amount' => 20, 'actual_date' => '2026-06-15'], 'payment_management.protected'],
    'record a new payment unconfirmed' => [fn () => null, ['action' => 'record', 'actual_amount' => 20, 'actual_date' => '2026-06-15'], 'payment_management.new_payment_confirmation'],
    'partial with a mismatching transaction' => [fn ($o) => ['transaction_uuid' => g6Payment($o, ['amount' => 7])->uuid], ['action' => 'record', 'payment_type' => 'advance', 'actual_amount' => 5, 'actual_date' => '2026-06-15'], 'payment_management.protected'],
    'partial new payment unconfirmed' => [fn () => null, ['action' => 'record', 'payment_type' => 'advance', 'actual_amount' => 5, 'actual_date' => '2026-06-15'], 'payment_management.new_payment_confirmation'],
    'partial on an unknown account' => [fn () => null, ['action' => 'record', 'payment_type' => 'advance', 'actual_amount' => 5, 'actual_date' => '2026-06-15', 'confirm_new_payment' => true, 'account_uuid' => '00000000-0000-0000-0000-000000000000'], 'payment_management.account_change'],
]);

it('protects an automatic posting from being silently replaced or moved', function () {
    $occurrence = g6Occurrence(['auto_create_transaction' => true]);
    $transaction = g6Post($occurrence, ['automatic_posting' => true]);
    $other = createTestAccount($occurrence->recurringEntry->user);
    $base = ['actual_amount' => 20, 'actual_date' => '2026-06-15'];

    expect(g6Message(fn () => g6Manage($occurrence, ['action' => 'record', 'transaction_uuid' => (string) Str::uuid(), ...$base])))->toBe(__('payment_management.confirmation_required'))
        ->and(g6Message(fn () => g6Manage($occurrence, ['action' => 'correct', 'reason' => 'wrong_amount', 'account_uuid' => $other->uuid, ...$base])))->toBe(__('payment_management.account_change'))
        ->and($transaction->fresh()->account_id)->toBe($occurrence->recurringEntry->account_id);

    $transaction->forceFill(['posted_at' => now()])->saveQuietly();
    $presentation = app(ManageOccurrencePaymentService::class)->presentation($occurrence->fresh(), $occurrence->recurringEntry->user);
    expect($presentation['has_automatic_transaction'])->toBeTrue()->and($presentation['can_rectify'])->toBeFalse();
});

it('rejects inconsistent allocations', function () {
    $occurrence = g6Occurrence();
    $user = $occurrence->recurringEntry->user;
    $service = app(AllocateOccurrencePaymentService::class);
    $transaction = g6Payment($occurrence, ['amount' => 5]);

    expect(g6Message(fn () => $service->recordPayment($occurrence, $transaction, $user, '20.00', 'advance', null)))->toBe(__('payment_management.advance_requires_residual'))
        ->and(g6Message(fn () => $service->allocate($occurrence, $transaction, $user, '1.234')))->toBe(__('ui.invalid_amount_8c8c67cb'));

    $service->recordPayment($occurrence, $transaction, $user, '5.00', 'advance', null);
    $service->recordPayment($occurrence, $transaction, $user, '5.00', 'advance', null);
    expect($occurrence->paymentAllocations()->count())->toBe(1)
        ->and(g6Message(fn () => $service->recordPayment($occurrence, $transaction, $user, '4.00', 'advance', null)))->toBe(__('ui.this_transaction_is_already_allocated_with_a_different_amount_afe252e4'))
        ->and(g6Message(fn () => $service->recordVariablePayment($occurrence, g6Payment($occurrence), $user)))->toBe(__('ui.this_transaction_or_occurrence_cannot_be_allocated_1c160612'));
});

it('only verifies automatic postings with explicit consent', function () {
    $occurrence = g6Occurrence();
    $manual = g6Post($occurrence);
    $service = app(AutomaticPaymentVerificationService::class);

    expect(g6Message(fn () => $service->reportProblem($manual)))->toBe(__('payment_management.confirmation_required'))
        ->and(g6Message(fn () => $service->reportProblem($manual, true)))->toBe(__('ui.this_transaction_is_not_an_automatic_posting_that_can_be_verifie_b94a80ff'))
        ->and($manual->fresh()->amount)->toBe('20.00');
});

it('refuses to post occurrences in an incompatible state', function (Closure $arrange, array $metadata, string $message) {
    $occurrence = g6Occurrence();
    $arrange($occurrence);
    $transactions = Transaction::count();

    expect(g6Message(fn () => g6Post($occurrence, $metadata)))->toBe(__($message))
        ->and(Transaction::count())->toBe($transactions);
})->with([
    'retired refunded history' => [function ($o) {
        app(TransactionRefundService::class)->refund(g6Post($o));
        $o->recurringEntry->forceFill(['start_date' => '2026-07-01'])->save();
    }, [], 'ui.this_occurrence_cannot_be_converted_in_its_current_state_b799ab22'],
    'paid by counterparty' => [fn () => null, ['shared_expense_paid_by' => 'counterparty'], 'ui.this_occurrence_cannot_be_converted_in_its_current_state_b799ab22'],
    'wrong amount' => [fn () => null, ['amount' => 3], 'form_errors.record_the_remaining_occurrence_amount'],
    'automatic without forecast' => [fn ($o) => $o->forceFill(['expected_amount' => 0, 'payment_actual_amount' => 5])->save(), ['automatic_posting' => true], 'ui.invalid_amount_8c8c67cb'],
    'automatic after a manual block' => [fn ($o) => $o->forceFill(['automatic_posting_blocked_at' => now()])->save(), ['automatic_posting' => true], 'ui.the_payment_requires_manual_posting_1d0f7014'],
    'counterparty account currency' => [function ($o) {
        $mario = TrackedItem::create(['user_id' => $o->recurringEntry->user_id, 'name' => 'Mario', 'slug' => 'mario', 'is_active' => true, 'is_shared_expense_counterpart' => true]);
        $o->recurringEntry->update(['shared_expense_counterparty_id' => $mario->id, 'shared_expense_paid_by' => 'self']);
        $o->forceFill(['account_id' => createTestAccount($o->recurringEntry->user, ['currency' => 'USD', 'currency_code' => 'USD'])->id])->save();
    }, [], 'form_errors.the_account_currency_does_not_match_the_economic_identity_of_the_occurrence'],
]);

it('bounds refunds to the paid amount and only undoes real refunds', function () {
    $occurrence = g6Occurrence();
    $transaction = g6Post($occurrence);
    $service = app(TransactionRefundService::class);
    $message = __('ui.the_refund_amount_must_be_greater_than_zero_and_cannot_exceed_th_0670b481');

    expect(g6Message(fn () => $service->refund($transaction, ['amount' => 0])))->toBe($message)
        ->and(g6Message(fn () => $service->refund($transaction, ['amount' => 20.01])))->toBe($message)
        ->and(g6Message(fn () => $service->undo($transaction)))->toBe(__('transactions.validation.undo_refund_blocked'))
        ->and(g6Message(fn () => $service->undo(g6Payment($occurrence, ['kind' => 'refund', 'direction' => 'income']))))->toBe(__('transactions.validation.undo_refund_blocked'));
});

it('reopens a completed plan when a counterparty payment is undone', function (bool $active, string $status) {
    $occurrence = g6Occurrence();
    $entry = $occurrence->recurringEntry;
    $mario = TrackedItem::create(['user_id' => $entry->user_id, 'name' => 'Mario', 'slug' => 'mario', 'is_active' => true, 'is_shared_expense_counterpart' => true]);
    $entry->update(['shared_expense_counterparty_id' => $mario->id, 'shared_expense_paid_by' => 'counterparty', 'shared_expense_my_share_cents' => 1000, 'shared_expense_counterparty_share_cents' => 1000]);
    app(SharedExpenseOccurrencePostingService::class)->post($occurrence->fresh());
    $entry->forceFill(['status' => 'completed', 'is_active' => $active, 'next_occurrence_date' => null])->save();

    $result = app(UndoRecurringOccurrenceConversionService::class)->undo($occurrence->fresh(), true);

    expect($result->sharedExpenseLedgerEntry)->toBeNull()
        ->and($entry->fresh()->status->value)->toBe($status)
        ->and($entry->fresh()->next_occurrence_date->toDateString())->toBe('2026-06-15');
})->with([[true, 'active'], [false, 'paused']]);

it('cannot undo a conversion that never happened', function () {
    expect(g6Message(fn () => app(UndoRecurringOccurrenceConversionService::class)->undo(g6Occurrence())))
        ->toBe(__('transactions.validation.recurring_conversion_not_found'));
});

it('locks occurrence amounts that can no longer be edited', function (Closure $arrange, string $message) {
    $occurrence = g6Occurrence();
    $arrange($occurrence);

    expect(g6Message(fn () => app(UpdateRecurringOccurrenceAmountService::class)->update($occurrence, $occurrence->recurringEntry->user, 25)))
        ->toBe(__($message))
        ->and($occurrence->fresh()->expected_amount)->toBe('20.00');
})->with([
    'skipped' => [fn ($o) => $o->update(['status' => 'skipped']), 'transactions.validation.recurring_occurrence_amount_locked'],
    'unlinked transaction' => [fn ($o) => $o->update(['converted_transaction_id' => g6Payment($o)->id]), 'transactions.validation.recurring_occurrence_amount_transaction_unavailable'],
]);

it('treats a rectified posting as a forecast again and locks ambiguous transaction edits', function () {
    $occurrence = g6Occurrence(['auto_create_transaction' => true]);
    $user = $occurrence->recurringEntry->user;
    $transaction = g6Post($occurrence, ['automatic_posting' => true]);
    $service = app(UpdateRecurringOccurrenceAmountService::class);

    g6Payment($occurrence, ['amount' => 1, 'recurring_entry_occurrence_id' => $occurrence->id]);
    $transaction->amount = 30;
    expect(g6Message(fn () => $service->synchronizeTransactionAmount($transaction)))->toBe(__('transactions.validation.recurring_occurrence_amount_locked'));
    Transaction::query()->where('amount', 1)->forceDelete();

    g6Manage($occurrence, ['action' => 'pending', 'reason' => 'not_charged', 'confirm_rectification' => true]);
    $service->update($occurrence->fresh(), $user, 33);
    expect($occurrence->fresh()->expected_amount)->toBe('33.00')->and($transaction->fresh()->amount)->toBe('0.00');
});

it('keeps salary compositions consistent with the forecast', function () {
    $user = User::factory()->create();
    UserYear::create(['user_id' => $user->id, 'year' => 2026, 'is_closed' => false]);
    $account = createTestAccount($user);
    $category = Category::create(['user_id' => $user->id, 'name' => 'Salary', 'slug' => 'salary', 'direction_type' => 'income', 'group_type' => 'income', 'is_active' => true, 'is_selectable' => true]);
    $entry = app(SalaryEmploymentService::class)->create($user, ['title' => 'Salary', 'account_id' => $account->id, 'category_id' => $category->id, 'direction' => 'income', 'entry_type' => 'recurring', 'currency' => 'EUR', 'status' => 'active', 'is_active' => true, 'recurrence_type' => 'monthly', 'recurrence_interval' => 1, 'recurrence_rule' => ['mode' => 'day_of_month', 'day' => 1], 'start_date' => '2026-07-01', 'expected_amount' => 2000, 'auto_create_transaction' => false, 'reminder_days_before' => [], 'salary' => ['name' => 'Employer', 'kind' => 'ordinary', 'additional_schedules' => []]]);
    $occurrence = $entry->occurrences()->orderBy('sequence_number')->firstOrFail();
    app(SalaryOccurrenceService::class)->update($occurrence->salaryDetail, $user, ['base_expected_amount' => 2000, 'pay_period_start' => '2026-07-01', 'pay_period_end' => '2026-07-31', 'components' => [['label' => 'Bonus', 'amount' => 500]]]);
    $service = app(UpdateRecurringOccurrenceAmountService::class);

    expect(g6Message(fn () => $service->update($occurrence->fresh(), $user, 400)))->toBe(__('salary.total_positive'))
        ->and($occurrence->fresh()->expected_amount)->toBe('2500.00');

    $occurrence->paymentAllocations()->create(['transaction_id' => userTransaction($user, $account, ['direction' => 'income'])->id, 'amount_cents' => 100]);
    expect(g6Message(fn () => $service->update($occurrence->fresh(), $user, 3000)))->toBe(__('salary.composition_locked'));
});

it('only moves an occurrence to an editable account', function () {
    $occurrence = g6Occurrence();
    $foreign = createTestAccount(User::factory()->create());

    expect(g6Message(fn () => app(UpdateRecurringOccurrenceService::class)->update($occurrence, $occurrence->recurringEntry->user, '2026-06-20', $foreign->uuid)))
        ->toBe(__('transactions.validation.account_unavailable'))
        ->and($occurrence->fresh()->account_id)->toBeNull();
});

it('offers no plan refund for payments that cannot be refunded safely', function (Closure $arrange) {
    $occurrence = g6Occurrence(['entry_type' => 'installment', 'installments_count' => 1, 'total_amount' => 20, 'is_amount_variable' => false]);
    $payment = g6Post($occurrence);
    $service = app(RecurringPlanRefundService::class);
    $user = $occurrence->recurringEntry->user;
    expect($service->preview($user, $occurrence->recurringEntry->uuid)['total_cents'])->toBe(2000);

    $arrange($occurrence, $payment);

    expect($service->preview($user, $occurrence->recurringEntry->uuid)['total_cents'])->toBe(0);
})->with([
    'shared payment' => [function ($o, $payment) {
        $mario = TrackedItem::create(['user_id' => $o->recurringEntry->user_id, 'name' => 'Mario', 'slug' => 'mario', 'is_active' => true]);
        $payment->forceFill(['shared_expense_counterparty_id' => $mario->id])->saveQuietly();
    }],
    'owned by a counterparty payment' => [function ($o, $payment) {
        test()->partialMock(CounterpartyBankMutation::class)->shouldReceive('ownedTransactionIds')->andReturn([$payment->id]);
    }],
    'over-allocated payment' => [fn ($o, $payment) => $o->paymentAllocations()->create(['transaction_id' => $payment->id, 'amount_cents' => 2500])],
]);

it('rejects a replayed plan refund request with different data', function () {
    $occurrence = g6Occurrence(['entry_type' => 'installment', 'installments_count' => 1, 'total_amount' => 20, 'is_amount_variable' => false]);
    g6Post($occurrence);
    $entry = $occurrence->recurringEntry;
    $service = app(RecurringPlanRefundService::class);
    $data = ['request_uuid' => (string) Str::uuid(), 'account_uuid' => $entry->account->uuid, 'transaction_date' => '2026-06-15', 'expected_total_cents' => 2000];
    $service->refund($entry->user, $entry->uuid, $data);

    expect(g6Message(fn () => $service->refund($entry->user, $entry->uuid, [...$data, 'expected_total_cents' => 1])))
        ->toBe(__('recurring_refunds.changed'))
        ->and(Transaction::where('kind', 'refund')->count())->toBe(1);
});
