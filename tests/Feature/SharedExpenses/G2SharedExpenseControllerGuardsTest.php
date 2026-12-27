<?php

use App\Models\RecurringEntry;
use App\Models\SharedExpenseLedgerEntry;
use App\Models\SharedExpenseSettlement;
use App\Models\TrackedItem;
use App\Models\Transaction;
use App\Models\User;
use App\Services\SharedExpenses\SharedExpenseSettlementService;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->withoutMiddleware(PreventRequestForgery::class);
    $this->travelTo('2026-10-15 12:00:00');
    config(['counterparty_ledger.shadow_shared_enabled' => false, 'counterparty_ledger.public_enabled' => true]);
    $this->actor = User::factory()->create(['base_currency_code' => 'EUR']);
    $this->account = createTestAccount($this->actor, ['opening_balance' => 1000, 'current_balance' => 1000]);
    $this->party = TrackedItem::create(['user_id' => $this->actor->id, 'name' => 'Controparte', 'slug' => 'party', 'is_active' => true, 'is_shared_expense_counterpart' => true]);
    $entry = RecurringEntry::create(['user_id' => $this->actor->id, 'account_id' => $this->account->id, 'title' => 'Affitto', 'direction' => 'expense', 'currency' => 'EUR', 'entry_type' => 'recurring', 'status' => 'active', 'is_active' => true, 'start_date' => '2026-10-01', 'recurrence_type' => 'monthly', 'recurrence_interval' => 1, 'expected_amount' => 100]);
    $this->occurrence = $entry->occurrences()->create(['sequence_number' => 1, 'expected_date' => '2026-10-01', 'due_date' => '2026-10-01', 'expected_amount' => 100, 'status' => 'pending']);
    $this->actingAs($this->actor);
});

function g2SharedRow(object $test, array $overrides = []): Transaction
{
    return userTransaction($test->actor, $test->account, [
        'transaction_date' => '2026-10-01', 'amount' => '40.00', 'recurring_entry_occurrence_id' => $test->occurrence->id,
        'shared_expense_counterparty_id' => $test->party->id, 'shared_expense_paid_by' => 'self',
        'shared_expense_my_share_cents' => 2000, 'shared_expense_counterparty_share_cents' => 2000, ...$overrides,
    ]);
}

/** @return array<int, string> */
function g2ReviewReasons(object $test): array
{
    $reasons = [];
    $test->get(route('shared-expenses.index'))->assertOk()->assertInertia(function (Assert $page) use (&$reasons): void {
        $props = $page->toArray()['props'];
        $reasons = collect($props['reviewEntries'])->concat($props['blockedEntries'])->pluck('review_reason')->all();
    });

    return $reasons;
}

test('an occurrence recorded both as external share and bank transaction needs a source review', function () {
    g2SharedRow($this);
    SharedExpenseLedgerEntry::create(['user_id' => $this->actor->id, 'counterparty_id' => $this->party->id, 'recurring_entry_occurrence_id' => $this->occurrence->id, 'entry_date' => '2026-10-01', 'title' => 'Quota esterna', 'currency' => 'EUR', 'total_cents' => 4000, 'paid_by' => 'self', 'my_share_cents' => 2000, 'counterparty_share_cents' => 2000, 'status' => 'recorded']);

    expect(g2ReviewReasons($this))->toBe(['sources', 'sources']);
});

test('several consistent bank parts of one occurrence need no source review', function () {
    g2SharedRow($this);
    g2SharedRow($this);

    expect(g2ReviewReasons($this))->not->toContain('sources');
});

test('bank parts of one occurrence need a source review when a part is also booked as a repayment', function () {
    g2SharedRow($this);
    $latest = g2SharedRow($this);
    SharedExpenseSettlement::create(['user_id' => $this->actor->id, 'counterparty_id' => $this->party->id, 'transaction_id' => $latest->id, 'direction' => SharedExpenseSettlementService::COUNTERPARTY_TO_ME, 'amount_cents' => 100, 'settled_at' => '2026-10-01']);

    expect(g2ReviewReasons($this))->toContain('sources');
});

test('payments are not prepared while the history is ambiguous', function () {
    legacyCreditDebtItem($this->actor, ['counterparty_id' => $this->party->id, 'currency_code' => 'EUR', 'total_amount' => '0.00']);

    $this->post(route('shared-expenses.payments.prepare', $this->party->uuid))
        ->assertSessionHasErrors(['payments' => __('form_errors.these_reimbursements_cannot_be_linked_yet_some_references_are_unconfirmed_or_transactions')]);

    $this->assertDatabaseCount('counterparty_relations', 0);
});

test('a recorded repayment can be edited and then deleted with its bank movement', function () {
    g2SharedRow($this, ['recurring_entry_occurrence_id' => null]);
    $settlement = app(SharedExpenseSettlementService::class)->record($this->actor, $this->party, [
        'amount' => '10.00', 'settled_at' => '2026-10-10', 'account_uuid' => $this->account->uuid, 'category_uuid' => null, 'reference' => null, 'notes' => null,
    ]);

    $this->patch(route('shared-expenses.settlements.update', $settlement->uuid), ['amount' => '15.00', 'settled_at' => '2026-10-11', 'account_uuid' => $this->account->uuid, 'notes' => 'Corretto'])
        ->assertSessionHasNoErrors()->assertSessionHas('success');
    expect($settlement->fresh()->amount_cents)->toBe(1500)->and($settlement->fresh()->notes)->toBe('Corretto');

    $transactionId = $settlement->fresh()->transaction_id;
    $this->actingAs(User::factory()->create())->delete(route('shared-expenses.settlements.destroy', $settlement->uuid))->assertNotFound();
    $this->actingAs($this->actor)->delete(route('shared-expenses.settlements.destroy', $settlement->uuid))->assertSessionHas('success');

    expect(SharedExpenseSettlement::find($settlement->id))->toBeNull()
        ->and(Transaction::find($transactionId))->toBeNull();
});
