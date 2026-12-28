<?php

use App\Models\Account;
use App\Models\AccountType;
use App\Models\Category;
use App\Models\RecurringEntry;
use App\Models\User;
use App\Models\UserYear;
use App\Services\Recurring\RecurringEntryPostingService;
use App\Services\Recurring\UpdateRecurringOccurrenceAmountService;
use App\Services\Salary\SalaryEmploymentService;

beforeEach(function () {
    $this->travelTo(now()->setDate(2026, 3, 15));
    $this->user = User::factory()->create();
    UserYear::create(['user_id' => $this->user->id, 'year' => 2026, 'is_closed' => false]);
    $type = AccountType::firstOrCreate(['code' => 'payment_account'], ['name' => 'Conto', 'balance_nature' => 'asset']);
    $account = Account::create(['user_id' => $this->user->id, 'account_type_id' => $type->id, 'name' => 'Salary account', 'currency' => 'EUR', 'currency_code' => 'EUR', 'opening_balance' => 1000, 'current_balance' => 1000, 'is_manual' => true, 'is_active' => true]);
    $category = Category::create(['user_id' => $this->user->id, 'name' => 'Salary', 'slug' => 'salary', 'direction_type' => 'income', 'group_type' => 'income', 'is_active' => true, 'is_selectable' => true]);
    $this->entry = app(SalaryEmploymentService::class)->create($this->user, [
        'title' => 'Ordinary salary', 'account_id' => $account->id, 'category_id' => $category->id,
        'direction' => 'income', 'entry_type' => 'recurring', 'currency' => 'EUR', 'status' => 'active', 'is_active' => true,
        'recurrence_type' => 'monthly', 'recurrence_interval' => 1, 'recurrence_rule' => ['mode' => 'day_of_month', 'day' => 1],
        'start_date' => '2026-01-01', 'expected_amount' => 2000, 'auto_create_transaction' => false, 'auto_generate_occurrences' => true,
        'reminder_days_before' => [], 'salary' => ['name' => 'Employer A', 'kind' => 'ordinary', 'additional_schedules' => []],
    ]);
    $this->employment = $this->entry->salarySchedule->employment;
    $this->actingAs($this->user);
});

function g2SalaryOccurrence(RecurringEntry $entry, string $date)
{
    return $entry->occurrences()->whereDate('expected_date', $date)->firstOrFail();
}

it('updates the composition of an occurrence and explains a received difference', function () {
    $occurrence = g2SalaryOccurrence($this->entry, '2026-02-01');
    $detail = $occurrence->salaryDetail;

    $this->patch(route('salary-employments.occurrences.update', [$this->employment->uuid, $detail->id]), [
        'base_expected_amount' => 2000, 'pay_period_start' => '2026-02-01', 'pay_period_end' => '2026-02-28',
        'components' => [['label' => 'Bonus', 'amount' => 100]],
    ])->assertSessionHas('success', __('salary.composition_saved'));
    expect($detail->fresh()->expectedTotal())->toBe(2100.0);

    app(RecurringEntryPostingService::class)->post($occurrence->fresh());
    app(UpdateRecurringOccurrenceAmountService::class)->update($occurrence->fresh(), $this->user, 2150);

    $this->post(route('salary-employments.occurrences.explain', [$this->employment->uuid, $detail->id]), ['label' => 'Overtime'])
        ->assertSessionHas('success', __('salary.composition_saved'));

    expect($detail->fresh()->expectedTotal())->toBe(2150.0)
        ->and($detail->components()->where('label', 'Overtime')->value('amount'))->toEqual(50);
});

it('saves a revision and ends the employment', function () {
    $schedule = $this->employment->schedules()->firstOrFail();

    $this->patch(route('salary-employments.update', $this->employment->uuid), [
        'effective_from' => '2026-07-01', 'name' => 'Renamed employer', 'automatic' => false,
        'payments' => [[
            'schedule_id' => $schedule->id, 'kind' => $schedule->kind, 'label' => $schedule->label, 'amount' => 2500,
            'start_date' => '2026-07-01', 'recurrence_type' => 'monthly',
            'account_uuid' => $this->entry->account->uuid, 'category_uuid' => $this->entry->category->uuid,
        ]],
    ])->assertSessionHasNoErrors()->assertSessionHas('success', __('salary.revision_saved'));
    expect($this->employment->fresh()->name)->toBe('Renamed employer');

    $this->patch(route('salary-employments.end', $this->employment->uuid), ['end_date' => '2026-09-30'])
        ->assertSessionHas('success', __('salary.employment_ended'));

    expect($this->employment->fresh()->end_date->toDateString())->toBe('2026-09-30');
});

it('hides another user employment from every mutation', function () {
    $detail = g2SalaryOccurrence($this->entry, '2026-02-01')->salaryDetail;
    $this->actingAs(User::factory()->create());

    $this->patch(route('salary-employments.end', $this->employment->uuid), ['end_date' => '2026-09-30'])->assertNotFound();
    $this->post(route('salary-employments.occurrences.explain', [$this->employment->uuid, $detail->id]), ['label' => 'x'])->assertNotFound();

    expect($this->employment->fresh()->end_date)->toBeNull();
});
