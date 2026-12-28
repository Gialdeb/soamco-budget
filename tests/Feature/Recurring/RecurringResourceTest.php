<?php

use App\Http\Resources\RecurringEntryIndexResource;
use App\Http\Resources\RecurringEntryOccurrenceResource;
use App\Models\Category;
use App\Models\User;
use App\Models\UserYear;
use App\Services\Recurring\RecurringEntryManagementService;
use App\Services\Recurring\RecurringEntryPostingService;
use Illuminate\Http\Request;

beforeEach(function () {
    $this->travelTo('2026-12-21 12:00:00');
    $this->user = User::factory()->create();
    UserYear::create(['user_id' => $this->user->id, 'year' => 2026, 'is_closed' => false]);
    $account = createTestAccount($this->user, ['opening_balance' => 1000, 'current_balance' => 1000]);
    $category = Category::create(['user_id' => $this->user->id, 'name' => 'Rent', 'slug' => 'rent', 'direction_type' => 'expense', 'group_type' => 'expense', 'is_active' => true, 'is_selectable' => true]);
    $this->entry = app(RecurringEntryManagementService::class)->store($this->user, [
        'title' => 'Rent', 'account_id' => $account->id, 'category_id' => $category->id,
        'direction' => 'expense', 'currency' => 'EUR', 'entry_type' => 'recurring', 'status' => 'active',
        'recurrence_type' => 'monthly', 'recurrence_interval' => 1, 'recurrence_rule' => ['mode' => 'day_of_month', 'day' => 16],
        'start_date' => '2026-10-16', 'end_mode' => 'after_occurrences', 'occurrences_limit' => 3, 'expected_amount' => 100,
        'auto_generate_occurrences' => true, 'auto_create_transaction' => false, 'is_active' => true,
    ]);
    $this->actingAs($this->user);
    $this->request = Request::create('/');
    $this->request->setUserResolver(fn () => $this->user);
    $this->request->attributes->set('recurring_editable_account_ids', [$account->id]);
});

test('only the most recent converted occurrence can be refunded', function () {
    [$first, $second] = $this->entry->occurrences()->orderBy('sequence_number')->get()->all();
    app(RecurringEntryPostingService::class)->post($first);
    app(RecurringEntryPostingService::class)->post($second);
    $resolve = fn ($occurrence): array => (new RecurringEntryOccurrenceResource($occurrence->fresh()))->resolve($this->request);

    expect($resolve($first)['converted_transaction']['can_refund'])->toBeFalse()
        ->and($resolve($second)['converted_transaction']['can_refund'])->toBeTrue()
        ->and($resolve($second)['service_price_at_due_date'])->toBeNull();
});

test('a trial plan is locked once one of its occurrences has a payment', function () {
    $this->entry->forceFill(['trial_duration' => 1, 'trial_unit' => 'month'])->save();
    $resolve = fn (): array => (new RecurringEntryIndexResource($this->entry->fresh()))->resolve($this->request);

    expect($resolve()['trial_locked'])->toBeFalse();

    app(RecurringEntryPostingService::class)->post($this->entry->occurrences()->orderBy('sequence_number')->firstOrFail());

    expect($resolve()['trial_locked'])->toBeTrue();
});
