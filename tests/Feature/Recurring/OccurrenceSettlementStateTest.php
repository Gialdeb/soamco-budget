<?php

use App\Enums\RecurringEntryStatusEnum;
use App\Enums\RecurringOccurrenceStatusEnum;
use App\Models\Category;
use App\Models\RecurringEntry;
use App\Models\SharedExpenseLedgerEntry;
use App\Models\TrackedItem;
use App\Models\User;
use App\Models\UserYear;
use App\Services\Recurring\RecurringEntryManagementService;

beforeEach(function () {
    $this->travelTo('2026-10-21 12:00:00');
    $this->user = User::factory()->create();
    UserYear::create(['user_id' => $this->user->id, 'year' => 2026, 'is_closed' => false]);
    $account = createTestAccount($this->user);
    $category = Category::create(['user_id' => $this->user->id, 'name' => 'Rent', 'slug' => 'rent', 'direction_type' => 'expense', 'group_type' => 'expense', 'is_active' => true, 'is_selectable' => true]);
    $this->entry = app(RecurringEntryManagementService::class)->store($this->user, [
        'title' => 'Rent', 'account_id' => $account->id, 'category_id' => $category->id,
        'direction' => 'expense', 'currency' => 'EUR', 'entry_type' => 'recurring', 'status' => 'active',
        'recurrence_type' => 'monthly', 'recurrence_interval' => 1, 'recurrence_rule' => ['mode' => 'day_of_month', 'day' => 16],
        'start_date' => '2026-10-16', 'end_mode' => 'after_occurrences', 'occurrences_limit' => 3, 'expected_amount' => 100,
        'auto_generate_occurrences' => true, 'auto_create_transaction' => false, 'is_active' => true,
    ]);
    [$this->first, $this->second] = $this->entry->occurrences()->orderBy('sequence_number')->get()->all();
    $this->actingAs($this->user);
});

test('skipped and cancelled occurrences are never re-settled', function (RecurringOccurrenceStatusEnum $status) {
    $this->first->forceFill(['status' => $status])->save();
    $this->first->synchronizeSettlementState();

    expect($this->first->fresh()->status)->toBe($status)
        ->and($this->first->fresh()->automatic_posting_blocked_at)->toBeNull();
})->with([RecurringOccurrenceStatusEnum::SKIPPED, RecurringOccurrenceStatusEnum::CANCELLED]);

test('an unsettled occurrence reopens a completed plan according to its activity', function (bool $active, RecurringEntryStatusEnum $expected) {
    $this->entry->forceFill(['status' => RecurringEntryStatusEnum::COMPLETED, 'is_active' => $active])->save();
    $this->first->unsetRelation('recurringEntry');

    $this->first->synchronizeSettlementState();

    expect(RecurringEntry::query()->findOrFail($this->entry->id)->status)->toBe($expected);
})->with([
    'active plan' => [true, RecurringEntryStatusEnum::ACTIVE],
    'inactive plan' => [false, RecurringEntryStatusEnum::PAUSED],
]);

test('moving a ledger entry re-settles both the previous and the new occurrence', function () {
    $party = TrackedItem::create(['user_id' => $this->user->id, 'name' => 'Luca', 'slug' => 'luca', 'is_active' => true, 'is_shared_expense_counterpart' => true]);
    $ledger = SharedExpenseLedgerEntry::create([
        'user_id' => $this->user->id, 'counterparty_id' => $party->id, 'recurring_entry_occurrence_id' => $this->first->id,
        'entry_date' => '2026-10-16', 'title' => 'Rent', 'currency' => 'EUR', 'total_cents' => 10000, 'paid_by' => 'counterparty',
        'my_share_cents' => 5000, 'counterparty_share_cents' => 5000, 'status' => 'recorded',
    ]);

    expect($this->first->fresh()->status)->toBe(RecurringOccurrenceStatusEnum::COMPLETED);

    $ledger->update(['recurring_entry_occurrence_id' => $this->second->id]);

    expect($this->first->fresh()->status)->toBe(RecurringOccurrenceStatusEnum::PENDING)
        ->and($this->second->fresh()->status)->toBe(RecurringOccurrenceStatusEnum::COMPLETED);
});
