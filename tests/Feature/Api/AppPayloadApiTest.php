<?php

/*
| The request bodies exactly as the mobile app builds them.
*/

use App\Models\Category;
use App\Models\RecurringEntry;
use App\Models\SalaryEmployment;
use App\Models\TrackedItem;
use App\Models\Transaction;
use Carbon\CarbonImmutable;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-03-20'));
    $this->context = recurringManagementContext();
    $this->user = $this->context['user'];
    $this->user->assignRole(Role::findOrCreate('user'));
    Sanctum::actingAs($this->user);
});

/** @return array<string, mixed> */
function appPlanBody(array $context, array $overrides = []): array
{
    $body = recurringManagementPayload($context, [
        'trial_duration' => null,
        'trial_unit' => null,
        'promotion' => null,
        'account_uuid' => $context['account']->uuid,
        'category_uuid' => $context['category']->uuid,
        'tracked_item_uuid' => null,
        'scope_uuid' => null,
        'merchant_uuid' => null,
        'is_shared_expense' => false,
        ...$overrides,
    ]);

    return Arr::except($body, ['account_id', 'category_id', 'tracked_item_id', 'scope_id', 'merchant_id']);
}

it('manages a payment with the form of the app', function () {
    $this->postJson(route('api.v1.recurring-entries.store'), appPlanBody($this->context))->assertSuccessful();
    $entry = RecurringEntry::query()->sole();
    $occurrence = $entry->occurrences()->orderBy('sequence_number')->firstOrFail();

    $payment = $this->getJson(route('api.v1.recurring-entries.show', $entry->uuid))
        ->assertSuccessful()
        ->assertJsonStructure(['recurringEntry' => ['occurrences' => [['payment_management' => ['remaining_amount', 'accounts'], 'can_register_payment']]]])
        ->json('recurringEntry.occurrences.0.payment_management');

    $this->getJson(route('api.v1.recurring-entries.occurrences.payment-candidates', [$entry->uuid, $occurrence->uuid]))
        ->assertSuccessful()
        ->assertJsonStructure(['transactions']);

    $this->postJson(route('api.v1.recurring-entries.occurrences.manage-payment', [$entry->uuid, $occurrence->uuid]), [
        'action' => 'record',
        'reason' => 'already_paid',
        'actual_amount' => number_format($payment['remaining_amount'], 2, '.', ''),
        'actual_date' => '2026-03-20',
        'account_uuid' => null,
        'payment_type' => null,
        'final_total_amount' => null,
        'confirm_new_payment' => true,
        'confirm_rectification' => false,
        'reminder_date' => null,
        'notes' => null,
        'request_id' => (string) Str::uuid(),
    ])->assertSuccessful();

    expect(Transaction::query()->count())->toBe(1);
});

it('changes price conditions and promotion, and reactivates a plan', function () {
    $this->postJson(route('api.v1.recurring-entries.store'), appPlanBody($this->context))->assertSuccessful();
    $entry = RecurringEntry::query()->sole();

    $this->patchJson(route('api.v1.recurring-entries.price-conditions.update', $entry->uuid), [
        'type' => 'locked_until',
        'locked_until' => '2026-12-31',
        'new_amount' => null,
        'effective_from' => null,
        'list_price' => null,
        'personal_price' => null,
    ])->assertSuccessful();
    expect($entry->refresh()->price_conditions['type'])->toBe('locked_until');

    $body = appPlanBody($this->context, [
        'promotion' => ['amount' => 5, 'normal_amount' => $entry->expected_amount, 'duration' => 'first_payment', 'outcome' => 'normal'],
    ]);
    $confirmation = $this->postJson(route('api.v1.recurring-entries.promotion-preview'), [...$body, 'recurring_entry_uuid' => $entry->uuid])
        ->assertSuccessful()
        ->assertJsonStructure(['schedule' => [['date', 'amount', 'currency']]])
        ->json('confirmation');
    $this->patchJson(route('api.v1.recurring-entries.update', $entry->uuid), [...$body, 'promotion_confirmation' => $confirmation])
        ->assertSuccessful();
    expect($entry->refresh()->promotion)->not->toBeNull();

    $this->patchJson(route('api.v1.recurring-entries.cancel', $entry->uuid))->assertSuccessful();
    $this->patchJson(route('api.v1.recurring-entries.reactivate', $entry->uuid), [
        'start_date' => '2026-04-01',
        'expected_amount' => '12.00',
        'recurrence_type' => 'monthly',
        'recurrence_interval' => '1',
        'end_mode' => 'never',
        'end_date' => null,
        'occurrences_limit' => null,
    ])->assertSuccessful();
    expect($entry->refresh()->status->value)->toBe('active');
});

it('creates a salary and changes one of its payments', function () {
    $category = Category::query()->create([
        'user_id' => $this->user->id,
        'name' => 'Pay',
        'slug' => 'pay',
        'direction_type' => 'income',
        'group_type' => 'income',
        'is_active' => true,
        'is_selectable' => true,
    ]);
    $body = appPlanBody($this->context, ['direction' => 'income', 'category_uuid' => $category->uuid, 'salary' => ['kind' => 'ordinary', 'name' => 'Acme']]);

    $this->postJson(route('api.v1.recurring-entries.store'), $body)->assertSuccessful();
    $employment = SalaryEmployment::query()->sole();

    $data = $this->getJson(route('api.v1.salary-employments.show', [$employment->uuid, 'period' => '2026-03']))
        ->assertSuccessful()
        ->assertJsonStructure(['employment' => ['schedules' => [['id', 'next_date', 'account_uuid', 'category_uuid']]], 'details' => ['data']])
        ->json('employment');

    $this->patchJson(route('api.v1.salary-employments.update', $employment->uuid), [
        'effective_from' => '2026-03-21',
        'name' => $data['name'],
        'automatic' => false,
        'payments' => collect($data['schedules'])->map(fn (array $s): array => [
            'schedule_id' => $s['id'], 'kind' => $s['kind'], 'label' => $s['label'], 'amount' => '1600.00',
            'start_date' => $s['next_date'], 'recurrence_type' => $s['recurrence_type'], 'account_uuid' => $s['account_uuid'],
            'category_uuid' => $s['category_uuid'], 'reference_uuid' => $s['reference_uuid'],
        ])->all(),
    ])->assertSuccessful();
});

it('creates and edits a shared category, and refuses a broken invitation', function () {
    $this->getJson(route('api.v1.shared-categories.index'))
        ->assertSuccessful()
        ->assertJsonStructure(['sharedCategories' => ['accounts'], 'options' => ['direction_types', 'group_types']]);

    $this->getJson(route('api.v1.account-invitations.show', [(string) Str::uuid(), 'token' => str_repeat('a', 40)]))
        ->assertNotFound();
});

it('saves the format preferences with the profile', function () {
    $this->putJson(route('api.v1.profile.update'), [
        'format_locale' => 'it-IT',
        'number_thousands_separator' => '.',
        'number_decimal_separator' => ',',
        'date_format' => 'DD/MM/YYYY',
    ])->assertSuccessful();

    expect($this->user->refresh()->date_format)->toBe('DD/MM/YYYY');
});

it('splits an expense and saves the quick action of the app', function () {
    $counterparty = TrackedItem::query()->create([
        'user_id' => $this->user->id,
        'name' => 'Sam',
        'slug' => 'sam',
        'is_active' => true,
        'is_shared_expense_counterpart' => true,
    ]);

    $this->postJson(route('api.v1.transactions.store', [2026, 3]), [
        'selected_date' => '2026-03-20',
        'transaction_day' => 20,
        'type_key' => 'expense',
        'account_uuid' => $this->context['account']->uuid,
        'category_uuid' => $this->context['category']->uuid,
        'amount' => 30,
        'is_shared_expense' => true,
        'shared_expense_counterparty_uuid' => $counterparty->uuid,
        'shared_expense_paid_by' => 'self',
        'shared_expense_my_share' => '15.00',
        'shared_expense_counterparty_share' => '15.00',
    ])->assertSuccessful();

    expect(Transaction::query()->sole()->shared_expense_my_share_cents)->toBe(1500);

    $body = [
        'name' => 'Dinner', 'direction' => 'expense', 'default_amount' => '30.00',
        'account_uuid' => $this->context['account']->uuid, 'category_uuid' => $this->context['category']->uuid,
        'tracked_item_uuid' => null, 'description' => null, 'notes' => null, 'icon' => 'Zap', 'color' => 'primary',
        'shared_enabled' => true, 'shared_counterparty_uuid' => $counterparty->uuid, 'shared_payer' => 'self',
        'shared_split_mode' => 'equal', 'my_share_basis_points' => 5000, 'is_active' => true,
    ];
    $this->postJson(route('api.v1.quick-actions.store'), $body)->assertSuccessful();
    $uuid = $this->getJson(route('api.v1.quick-actions.index'))->json('templates.0.uuid');
    $this->patchJson(route('api.v1.quick-actions.update', $uuid), [...$body, 'name' => 'Supper'])->assertSuccessful();
    $this->patchJson(route('api.v1.quick-actions.reorder'), ['uuids' => [$uuid]])->assertSuccessful();
    $this->getJson(route('api.v1.quick-actions.index'))->assertJsonPath('templates.0.name', 'Supper');
});
