<?php

use App\Enums\RecurringOccurrenceStatusEnum;
use App\Http\Requests\Recurring\StoreRecurringEntryRequest;
use App\Models\RecurringEntry;
use App\Models\SharedExpenseLedgerEntry;
use App\Models\TrackedItem;
use App\Models\Transaction;
use App\Models\User;
use App\Models\UserYear;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;

beforeEach(function () {
    $this->withoutMiddleware(PreventRequestForgery::class);
    $this->travelTo('2026-10-15 12:00:00');
    $this->actor = User::factory()->create(['base_currency_code' => 'EUR']);
    UserYear::create(['user_id' => $this->actor->id, 'year' => 2026, 'is_closed' => false]);
    $this->account = createTestAccount($this->actor, ['opening_balance' => 1000, 'current_balance' => 1000, 'opening_balance_date' => '2026-01-01']);
    $this->entry = RecurringEntry::query()->create([
        'user_id' => $this->actor->id, 'account_id' => $this->account->id, 'title' => 'Canone', 'entry_type' => 'recurring',
        'direction' => 'expense', 'expected_amount' => 100, 'currency' => 'EUR', 'start_date' => '2026-10-01',
        'recurrence_type' => 'monthly', 'recurrence_interval' => 1, 'end_mode' => 'never', 'status' => 'active', 'is_active' => true,
    ]);
    $this->occurrence = $this->entry->occurrences()->create([
        'sequence_number' => 1, 'expected_date' => '2026-10-01', 'due_date' => '2026-10-01', 'expected_amount' => 100, 'status' => 'pending',
    ]);
    $this->actingAs($this->actor);
});

test('a pending occurrence can be canceled from the plan', function () {
    $this->patch(route('recurring-entries.occurrences.cancel', [$this->entry->uuid, $this->occurrence->uuid]))
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('recurring-entries.show', $this->entry->uuid));

    expect($this->occurrence->fresh()->status)->toBe(RecurringOccurrenceStatusEnum::CANCELLED)
        ->and(Transaction::count())->toBe(0);
});

test('undoing an externally paid shared share removes its record without touching the bank', function () {
    $party = TrackedItem::create(['user_id' => $this->actor->id, 'name' => 'Controparte', 'slug' => 'party', 'is_active' => true, 'is_shared_expense_counterpart' => true]);
    SharedExpenseLedgerEntry::create(['counterparty_id' => $party->id, 'user_id' => $this->actor->id, 'recurring_entry_occurrence_id' => $this->occurrence->id, 'entry_date' => '2026-10-01', 'title' => 'Quota esterna', 'currency' => 'EUR', 'total_cents' => 10000, 'paid_by' => 'counterparty', 'my_share_cents' => 5000, 'counterparty_share_cents' => 5000, 'status' => 'recorded']);

    $this->delete(route('recurring-entries.occurrences.undo-conversion', [$this->entry->uuid, $this->occurrence->uuid]))
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('recurring-entries.show', $this->entry->uuid));

    expect(SharedExpenseLedgerEntry::count())->toBe(0)->and(Transaction::count())->toBe(0);
});

test('exchange preview rejects a start date that cannot be parsed', function () {
    $this->postJson(route('recurring-entries.exchange-preview'), ['account_uuid' => $this->account->uuid, 'amount' => 10, 'start_date' => 'non-una-data'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['start_date']);
});

test('a plan rejects a malformed category reference', function () {
    $this->postJson(route('recurring-entries.store'), ['account_uuid' => $this->account->uuid, 'category_uuid' => 'non-un-uuid'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['category_uuid']);

    expect(RecurringEntry::count())->toBe(1);
});

test('an unauthenticated plan request is refused without resolving accounts', function () {
    $request = StoreRecurringEntryRequest::create('/recurring-entries', 'PATCH', ['account_uuid' => $this->account->uuid]);
    $request->setContainer(app())->setRedirector(app('redirect'));
    $request->setUserResolver(fn () => null);

    expect(fn () => $request->validateResolved())->toThrow(AuthorizationException::class)
        ->and($request->input('account_id'))->toBeNull();
});

test('non numeric recurring amounts fail the numeric rule', function (string $field) {
    $errors = $this->postJson(route('recurring-entries.store'), ['account_uuid' => $this->account->uuid, $field => 'abc'])
        ->assertJsonValidationErrors($field)
        ->json("errors.{$field}");

    expect($errors[0])->toContain('numero');
})->with(['expected_amount', 'total_amount']);
