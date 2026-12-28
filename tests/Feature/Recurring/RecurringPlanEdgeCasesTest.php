<?php

use App\Enums\RecurringEntryStatusEnum;
use App\Models\Account;
use App\Models\Category;
use App\Models\CompoundRecurringEntry;
use App\Models\NotificationTopic;
use App\Models\RecurringEntry;
use App\Models\RecurringEntryOccurrence;
use App\Models\TrackedItem;
use App\Models\Transaction;
use App\Models\User;
use App\Models\UserYear;
use App\Services\Recurring\CompoundRecurringCostTrendService;
use App\Services\Recurring\CompoundRecurringEntryService;
use App\Services\Recurring\DeleteRecurringEntryService;
use App\Services\Recurring\InstallmentAmountAllocatorService;
use App\Services\Recurring\RecalculateInstallmentPlanAmountService;
use App\Services\Recurring\RecurringEntryAmountHistoryService;
use App\Services\Recurring\RecurringEntryDetailReadService;
use App\Services\Recurring\RecurringEntryLifecycleService;
use App\Services\Recurring\RecurringEntryManagementService;
use App\Services\Recurring\RecurringEntryOccurrenceGeneratorService;
use App\Services\Recurring\RecurringEntryPeriodService;
use App\Services\Recurring\RecurringEntryValidatorService;
use App\Services\Recurring\RecurringSummaryNotificationService;
use App\Services\Salary\SalaryEmploymentService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-01-10 12:00:00'));
});

/** @return array{user: User, account: Account, category: Category} */
function g6Context(string $direction = 'expense'): array
{
    $user = User::factory()->create();
    foreach ([2025, 2026, 2027] as $year) {
        UserYear::create(['user_id' => $user->id, 'year' => $year, 'is_closed' => false]);
    }
    $account = createTestAccount($user, ['opening_balance' => 5000, 'current_balance' => 5000]);
    $category = Category::create(['user_id' => $user->id, 'name' => 'G6 '.$direction, 'slug' => 'g6-'.$direction, 'direction_type' => $direction, 'group_type' => $direction, 'is_active' => true, 'is_selectable' => true]);

    return compact('user', 'account', 'category');
}

function g6Payload(array $context, array $overrides = []): array
{
    return [
        'title' => 'G6 plan', 'account_id' => $context['account']->id, 'category_id' => $context['category']->id,
        'direction' => $context['category']->direction_type->value, 'currency' => 'EUR', 'entry_type' => 'recurring', 'status' => 'active', 'is_active' => true,
        'recurrence_type' => 'monthly', 'recurrence_interval' => 1, 'recurrence_rule' => ['mode' => 'day_of_month', 'day' => 15],
        'start_date' => '2026-01-15', 'end_mode' => 'never', 'expected_amount' => 50,
        'auto_generate_occurrences' => true, 'auto_create_transaction' => false, 'reminder_days_before' => [],
        ...$overrides,
    ];
}

function g6Store(array $context, array $overrides = []): RecurringEntry
{
    return app(RecurringEntryManagementService::class)->store($context['user'], g6Payload($context, $overrides));
}

function g6Installment(array $context, array $overrides = []): RecurringEntry
{
    return g6Store($context, ['entry_type' => 'installment', 'total_amount' => 300, 'installments_count' => 3, 'expected_amount' => null, ...$overrides]);
}

function g6Errors(Closure $callback): array
{
    try {
        $callback();
    } catch (ValidationException $exception) {
        return array_keys($exception->errors());
    }

    return [];
}

it('rejects invalid plan definitions on the offending field', function (Closure $overrides, string $field) {
    $context = g6Context();

    expect(g6Errors(fn () => app(RecurringEntryValidatorService::class)->validate($context['user'], g6Payload($context, $overrides($context)))))
        ->toBe([$field]);
})->with([
    'blank title' => [fn () => ['title' => '  '], 'title'],
    'unknown direction' => [fn () => ['direction' => 'sideways'], 'direction'],
    'missing start' => [fn () => ['start_date' => null], 'start_date'],
    'foreign account' => [fn () => ['account_id' => 999999], 'account_id'],
    'account without currency' => [function (array $c) {
        $c['account']->forceFill(['currency' => ''])->saveQuietly();

        return ['currency' => ''];
    }, 'currency'],
    'unknown category' => [fn () => ['category_id' => 999999], 'category_id'],
    'direction mismatch' => [fn () => ['direction' => 'income'], 'direction'],
    'unknown scope' => [fn () => ['scope_id' => 999999], 'scope_id'],
    'foreign reference' => [fn () => ['tracked_item_id' => TrackedItem::create(['user_id' => User::factory()->create()->id, 'name' => 'X', 'slug' => 'x', 'is_active' => true])->id], 'tracked_item_id'],
    'reference of another category' => [function (array $c) {
        $other = Category::create(['user_id' => $c['user']->id, 'name' => 'Other', 'slug' => 'other', 'direction_type' => 'expense', 'group_type' => 'expense', 'is_active' => true, 'is_selectable' => true]);

        return ['tracked_item_id' => TrackedItem::create(['user_id' => $c['user']->id, 'name' => 'Car', 'slug' => 'car', 'is_active' => true, 'settings' => ['transaction_category_uuids' => [$other->uuid]]])->id];
    }, 'tracked_item_id'],
    'foreign merchant' => [fn () => ['merchant_id' => 999999], 'merchant_id'],
    'unknown counterparty' => [fn () => ['shared_expense_counterparty_id' => 999999], 'shared_expense_counterparty_uuid'],
    'unknown type' => [fn () => ['entry_type' => 'loan'], 'entry_type'],
    'recurring without amount' => [fn () => ['expected_amount' => 0], 'expected_amount'],
    'recurring with total' => [fn () => ['total_amount' => 10], 'entry_type'],
    'variable installment' => [fn () => ['entry_type' => 'installment', 'is_amount_variable' => true], 'is_amount_variable'],
    'installment without total' => [fn () => ['entry_type' => 'installment', 'installments_count' => 3], 'total_amount'],
    'installment without count' => [fn () => ['entry_type' => 'installment', 'total_amount' => 30], 'installments_count'],
    'unknown end mode' => [fn () => ['end_mode' => 'sometime'], 'end_mode'],
    'missing limit' => [fn () => ['end_mode' => 'after_occurrences'], 'occurrences_limit'],
    'missing end date' => [fn () => ['end_mode' => 'until_date'], 'end_date'],
    'end before start' => [fn () => ['end_mode' => 'until_date', 'end_date' => '2026-01-01'], 'end_date'],
    'unknown frequency' => [fn () => ['recurrence_type' => 'hourly'], 'recurrence_type'],
    'custom frequency' => [fn () => ['recurrence_type' => 'custom'], 'recurrence_type'],
    'zero interval' => [fn () => ['recurrence_interval' => 0], 'recurrence_interval'],
    'broken json rule' => [fn () => ['recurrence_rule' => '{nope'], 'recurrence_rule'],
    'scalar rule' => [fn () => ['recurrence_rule' => 5], 'recurrence_rule'],
    'unknown weekday' => [fn () => ['recurrence_type' => 'weekly', 'recurrence_rule' => ['weekdays' => ['xyz']]], 'recurrence_rule'],
    'monthly day' => [fn () => ['recurrence_rule' => ['mode' => 'day_of_month', 'day' => 32]], 'recurrence_rule'],
    'monthly mode' => [fn () => ['recurrence_rule' => ['mode' => 'other']], 'recurrence_rule'],
    'monthly ordinal' => [fn () => ['recurrence_rule' => ['mode' => 'ordinal_weekday', 'ordinal' => 'fifth', 'weekday' => 'mon']], 'recurrence_rule'],
    'yearly month' => [fn () => ['recurrence_type' => 'yearly', 'recurrence_rule' => ['month' => 13]], 'recurrence_rule'],
    'yearly day' => [fn () => ['recurrence_type' => 'yearly', 'recurrence_rule' => ['mode' => 'month_day', 'month' => 1, 'day' => 40]], 'recurrence_rule'],
    'yearly mode' => [fn () => ['recurrence_type' => 'yearly', 'recurrence_rule' => ['mode' => 'other']], 'recurrence_rule'],
    'yearly ordinal' => [fn () => ['recurrence_type' => 'yearly', 'recurrence_rule' => ['mode' => 'ordinal_weekday', 'ordinal' => 'first', 'weekday' => 'no']], 'recurrence_rule'],
    'trial on installment' => [fn () => ['entry_type' => 'installment', 'total_amount' => 30, 'installments_count' => 3, 'trial_duration' => 1, 'trial_unit' => 'months'], 'trial_duration'],
    'plan ending inside trial' => [fn () => ['trial_duration' => 3, 'trial_unit' => 'months', 'end_mode' => 'until_date', 'end_date' => '2026-02-01'], 'end_date'],
    'scalar promotion' => [fn () => ['promotion' => '5'], 'promotion'],
]);

it('moves the billing rule to the first day after the trial', function (string $type, ?array $rule, ?array $expected) {
    $context = g6Context();

    $normalized = app(RecurringEntryValidatorService::class)->validate($context['user'], g6Payload($context, [
        'recurrence_type' => $type, 'recurrence_rule' => $rule, 'trial_duration' => 10, 'trial_unit' => 'days',
    ]));

    expect($normalized['recurrence_rule'])->toEqual($expected ?? [])
        ->and($normalized['next_occurrence_date'])->toBe('2026-01-25');
})->with([
    'yearly' => ['yearly', null, ['mode' => 'month_day', 'month' => 1, 'day' => 25]],
    'weekly' => ['weekly', null, ['weekdays' => ['sun']]],
    'daily' => ['daily', null, null],
]);

it('defaults a weekly plan to the weekday of its start date', function (string $start) {
    $context = g6Context();

    $entry = g6Store($context, ['recurrence_type' => 'weekly', 'recurrence_rule' => null, 'start_date' => $start]);

    expect($entry->occurrences()->orderBy('sequence_number')->limit(2)->pluck('expected_date')->map->toDateString()->all())
        ->toBe([$start, CarbonImmutable::parse($start)->addWeek()->toDateString()]);
})->with(['2026-01-12', '2026-01-13', '2026-01-16', '2026-01-17']);

it('resolves weekly and ordinal schedules onto the requested weekdays', function (array $attributes, array $dates) {
    $entry = new RecurringEntry(['entry_type' => 'recurring', 'recurrence_interval' => 1, 'end_mode' => 'never', ...$attributes]);
    $generator = app(RecurringEntryOccurrenceGeneratorService::class);

    expect(array_map(fn (int $n) => $generator->billingDateForPayment($entry, $n)->toDateString(), [1, 2]))->toBe($dates);
})->with([
    'monday' => [['recurrence_type' => 'weekly', 'start_date' => '2026-01-12'], ['2026-01-12', '2026-01-19']],
    'tuesday' => [['recurrence_type' => 'weekly', 'start_date' => '2026-01-13'], ['2026-01-13', '2026-01-20']],
    'wednesday' => [['recurrence_type' => 'weekly', 'start_date' => '2026-01-14'], ['2026-01-14', '2026-01-21']],
    'thursday' => [['recurrence_type' => 'weekly', 'start_date' => '2026-01-15'], ['2026-01-15', '2026-01-22']],
    'friday' => [['recurrence_type' => 'weekly', 'start_date' => '2026-01-16'], ['2026-01-16', '2026-01-23']],
    'saturday' => [['recurrence_type' => 'weekly', 'start_date' => '2026-01-17'], ['2026-01-17', '2026-01-24']],
    'last friday' => [['recurrence_type' => 'monthly', 'start_date' => '2026-01-01', 'recurrence_rule' => ['mode' => 'ordinal_weekday', 'ordinal' => 'last', 'weekday' => 'fri']], ['2026-01-30', '2026-02-27']],
    'first sunday' => [['recurrence_type' => 'monthly', 'start_date' => '2026-01-01', 'recurrence_rule' => ['mode' => 'ordinal_weekday', 'ordinal' => 'first', 'weekday' => 'sun']], ['2026-01-04', '2026-02-01']],
    'fourth thursday' => [['recurrence_type' => 'yearly', 'start_date' => '2026-01-01', 'recurrence_rule' => ['mode' => 'ordinal_weekday', 'month' => 11, 'ordinal' => 'fourth', 'weekday' => 'thu']], ['2026-11-26', '2027-11-25']],
]);

it('refuses impossible schedules', function () {
    $generator = app(RecurringEntryOccurrenceGeneratorService::class);
    $weekly = new RecurringEntry(['entry_type' => 'recurring', 'recurrence_type' => 'weekly', 'start_date' => '2026-01-12', 'recurrence_rule' => ['weekdays' => []], 'end_mode' => 'never']);
    expect(fn () => $generator->billingDateForPayment($weekly, 1))->toThrow(InvalidArgumentException::class);

    $daily = g6Store(g6Context(), ['recurrence_type' => 'daily', 'recurrence_rule' => null]);
    expect(fn () => $generator->nextDateOnOrAfter($daily, CarbonImmutable::parse('2080-01-01')))->toThrow(RuntimeException::class);
});

it('creates no occurrences or previews for plans that cannot run', function () {
    $context = g6Context();
    $generator = app(RecurringEntryOccurrenceGeneratorService::class);
    $entry = g6Store($context);
    $count = $entry->occurrences()->count();
    RecurringEntry::query()->whereKey($entry->id)->update(['status' => 'paused', 'is_active' => false]);

    expect($generator->generate($entry, CarbonImmutable::parse('2029-01-01')))->toBeEmpty()
        ->and($entry->occurrences()->count())->toBe($count)
        ->and($generator->previewDatesWithinRange($entry->fresh(), today()->toImmutable(), today()->toImmutable()->addYear()))->toBeEmpty()
        ->and($generator->previewScheduleWithinRange(g6Installment($context), today()->toImmutable(), today()->toImmutable()->addYear()))->toBeEmpty();
});

it('follows the reactivated period when projecting, generating and retiring occurrences', function () {
    $context = g6Context();
    $entry = g6Store($context);
    app(RecurringEntryManagementService::class)->cancel($entry, RecurringEntryStatusEnum::PAUSED);
    $periods = app(RecurringEntryPeriodService::class);
    $data = ['start_date' => '2026-03-20', 'expected_amount' => 60, 'recurrence_type' => 'monthly', 'recurrence_interval' => 1, 'recurrence_rule' => ['mode' => 'day_of_month', 'day' => 20], 'end_mode' => 'never'];

    expect(g6Errors(fn () => $periods->reactivate($context['user'], $entry->fresh(), [...$data, 'start_date' => '2026-01-09'])))->toBe(['start_date']);

    $entry = $periods->reactivate($context['user'], $entry->fresh(), $data);
    $generator = app(RecurringEntryOccurrenceGeneratorService::class);
    expect($generator->nextDateOnOrAfter($entry, CarbonImmutable::parse('2026-04-01'))->toDateString())->toBe('2026-04-20');

    $entry->periods()->whereNull('ended_at')->update(['ends_on' => '2026-05-01']);
    $entry->occurrences()->where('status', 'pending')->delete();
    $generator->generate($entry);

    expect($entry->occurrences()->where('status', 'pending')->orderBy('expected_date')->pluck('expected_date')->map->toDateString()->all())
        ->toBe(['2026-03-20', '2026-04-20']);

    $management = app(RecurringEntryManagementService::class);
    expect(g6Errors(fn () => $management->update($context['user'], $entry->fresh(), ['recurrence_interval' => 2])))->toBe(['entry']);
    $management->cancel($entry->fresh(), RecurringEntryStatusEnum::PAUSED);
    expect(g6Errors(fn () => $management->resume($entry->fresh())))->toBe(['entry']);
});

it('retires not yet due occurrences when a paused plan restarts', function () {
    $context = g6Context();
    $entry = g6Store($context);
    $entry->forceFill(['status' => 'paused', 'is_active' => false])->save();
    $future = $entry->occurrences()->whereDate('expected_date', '>', today())->pluck('id');

    app(RecurringEntryPeriodService::class)->reactivate($context['user'], $entry, ['start_date' => '2026-03-20', 'expected_amount' => 50, 'recurrence_type' => 'monthly', 'recurrence_interval' => 1, 'recurrence_rule' => ['mode' => 'day_of_month', 'day' => 20], 'end_mode' => 'never']);

    expect($future)->not->toBeEmpty()
        ->and(RecurringEntryOccurrence::query()->whereKey($future)->pluck('status')->map->value->unique()->all())->toBe(['cancelled']);
});

it('cancels a replaced date that collides with a protected occurrence', function () {
    $context = g6Context();
    $entry = g6Store($context);
    $rows = $entry->occurrences()->orderBy('sequence_number')->limit(3)->get();
    $rows[2]->forceFill(['amount_confirmed_at' => now()])->save();

    app(RecurringEntryManagementService::class)->update($context['user'], $entry, ['recurrence_interval' => 2]);

    expect($rows[1]->fresh()->status->value)->toBe('cancelled')
        ->and($rows[2]->fresh()->status->value)->toBe('pending')
        ->and($rows[2]->fresh()->expected_date->toDateString())->toBe('2026-03-15');
});

it('does not post automatically for stopped plans or zero amounts', function () {
    $context = g6Context();
    $entry = g6Store($context);
    $entry->occurrences()->update(['expected_amount' => 0]);
    $entry->forceFill(['auto_create_transaction' => true])->save();
    $lifecycle = app(RecurringEntryLifecycleService::class);

    expect($lifecycle->synchronize($entry, CarbonImmutable::parse('2026-03-01'))['posted_transactions'])->toBeEmpty();
    $entry->occurrences()->update(['expected_amount' => 50]);
    $entry->forceFill(['status' => 'paused', 'is_active' => false])->save();
    expect($lifecycle->synchronize($entry, CarbonImmutable::parse('2026-03-01'))['posted_transactions'])->toBeEmpty()
        ->and(Transaction::count())->toBe(0);
});

it('records the counterparty payment instead of posting a personal transaction', function () {
    $context = g6Context();
    $mario = TrackedItem::create(['user_id' => $context['user']->id, 'name' => 'Mario', 'slug' => 'mario', 'is_active' => true, 'is_shared_expense_counterpart' => true]);
    $entry = g6Store($context, ['shared_expense_counterparty_id' => $mario->id, 'shared_expense_paid_by' => 'counterparty', 'shared_expense_my_share' => 25, 'shared_expense_counterparty_share' => 25]);
    $entry->forceFill(['auto_create_transaction' => true])->save();

    app(RecurringEntryLifecycleService::class)->synchronize($entry, CarbonImmutable::parse('2026-01-15'));

    expect($entry->occurrences()->orderBy('sequence_number')->first()->sharedExpenseLedgerEntry)->not->toBeNull()
        ->and(Transaction::count())->toBe(0);
});

it('keeps salary plans inside their employment and account permissions', function () {
    $this->travelTo(CarbonImmutable::parse('2026-06-15 12:00:00'));
    $context = g6Context('income');
    $entry = app(SalaryEmploymentService::class)->create($context['user'], [
        ...g6Payload($context, ['start_date' => '2026-01-01', 'recurrence_rule' => ['mode' => 'day_of_month', 'day' => 1], 'expected_amount' => 2000]),
        'salary' => ['name' => 'Employer', 'kind' => 'ordinary', 'additional_schedules' => []],
    ]);
    $management = app(RecurringEntryManagementService::class);

    expect(g6Errors(fn () => $management->update($context['user'], $entry->fresh(), ['direction' => 'expense'])))->toBe(['entry'])
        ->and(g6Errors(fn () => $management->synchronizeSalaryRegistration(User::factory()->create(), $entry->fresh(), true)))->toBe(['auto_create_transaction']);

    $plain = g6Store(g6Context());
    $management->synchronizeSalaryRegistration($context['user'], $plain, true);
    expect($plain->fresh()->auto_create_transaction)->toBeFalse();

    $entry->occurrences()->update(['status' => 'pending']);
    $entry->salarySchedule->update(['valid_from' => '2027-06-01']);
    $entry->forceFill(['auto_create_transaction' => true])->save();
    expect(app(RecurringEntryLifecycleService::class)->synchronize($entry->fresh(), CarbonImmutable::parse('2026-06-01'))['posted_transactions'])->toBeEmpty()
        ->and(Transaction::count())->toBe(0);

    $entry->salarySchedule->update(['valid_from' => '2026-07-01', 'valid_to' => '2026-09-30']);
    $generator = app(RecurringEntryOccurrenceGeneratorService::class);
    $dates = $generator->previewDatesWithinRange($entry->fresh(), CarbonImmutable::parse('2026-01-01'), CarbonImmutable::parse('2027-12-31'));
    expect($dates->map->toDateString()->all())->toBe(['2026-07-01', '2026-08-01', '2026-09-01']);
});

it('rejects changes that need an explicit restart on stopped plans', function () {
    $context = g6Context();
    $entry = g6Store($context);
    $management = app(RecurringEntryManagementService::class);
    $management->pause($entry);

    expect(g6Errors(fn () => $management->update($context['user'], $entry->fresh(), ['status' => 'active'])))->toBe(['entry'])
        ->and(g6Errors(fn () => $management->update($context['user'], $entry->fresh(), ['expected_amount' => 70])))->toBe(['expected_amount']);

    $updated = $management->update($context['user'], $entry->fresh(), ['title' => 'Renamed']);
    expect($updated->title)->toBe('Renamed')->and($updated->next_occurrence_date->toDateString())->toBe('2026-01-15')
        ->and(g6Errors(fn () => $management->skipNextOccurrences($updated, 1)))->toBe(['periods']);
});

it('does not turn a paid installment plan into a variable one', function () {
    $context = g6Context();
    $entry = g6Installment($context, ['start_date' => '2026-01-10', 'recurrence_rule' => ['mode' => 'day_of_month', 'day' => 10], 'auto_create_transaction' => true]);
    expect(Transaction::count())->toBe(1);

    expect(g6Errors(fn () => app(RecurringEntryManagementService::class)->update($context['user'], $entry, [
        'entry_type' => 'recurring', 'total_amount' => null, 'installments_count' => null, 'expected_amount' => 100, 'is_amount_variable' => true,
    ])))->toBe(['is_amount_variable'])->and($entry->fresh()->entry_type->value)->toBe('installment');
});

it('cancels single open occurrences only', function () {
    $context = g6Context();
    $entry = g6Store($context);
    $management = app(RecurringEntryManagementService::class);
    [$open, $skipped, $converted, $allocated] = $entry->occurrences()->orderBy('sequence_number')->limit(4)->get()->all();

    expect($management->cancelOccurrence($open)->status->value)->toBe('cancelled')
        ->and($management->cancelOccurrence($open)->status->value)->toBe('cancelled');
    $management->skipOccurrence($skipped);
    expect(g6Errors(fn () => $management->cancelOccurrence($skipped)))->toBe(['occurrence']);

    $transaction = userTransaction($context['user'], $context['account'], ['amount' => 50, 'kind' => 'manual']);
    $converted->update(['converted_transaction_id' => $transaction->id]);
    expect(g6Errors(fn () => $management->cancelOccurrence($converted)))->toBe(['occurrence']);
    $allocated->paymentAllocations()->create(['transaction_id' => $transaction->id, 'amount_cents' => 100]);
    expect(g6Errors(fn () => $management->cancelOccurrence($allocated)))->toBe(['occurrence']);
});

it('keeps a rolling preview buffer for open-ended automatic weekly plans', function () {
    $context = g6Context();
    $entry = g6Store($context, ['recurrence_type' => 'weekly', 'recurrence_rule' => ['weekdays' => ['sat']], 'start_date' => '2026-01-10', 'auto_create_transaction' => true]);

    expect(Transaction::count())->toBe(1)->and($entry->occurrences()->count())->toBe(27);
});

it('validates the compound component title and category', function () {
    $context = g6Context();
    $data = ['name' => 'IMU', 'account_uuid' => $context['account']->uuid, 'category_uuid' => $context['category']->uuid, 'direction' => 'expense', 'components' => [
        ['name' => 'Acconto', 'date' => '2026-06-16', 'amount' => '300.00'],
        ['name' => 'Saldo', 'date' => '2026-12-16', 'amount' => '350.00'],
    ]];
    $service = app(CompoundRecurringEntryService::class);

    expect(g6Errors(fn () => $service->create($context['user'], [...$data, 'category_uuid' => (string) Str::uuid()])))->toBe(['category_uuid'])
        ->and(CompoundRecurringEntry::count())->toBe(0);

    $entry = $service->create($context['user'], $data)->components()->firstOrFail()->recurringEntry;
    expect(g6Errors(fn () => app(RecurringEntryManagementService::class)->update($context['user'], $entry, ['title' => str_repeat('a', 101)])))->toBe(['title'])
        ->and(g6Errors(fn () => app(DeleteRecurringEntryService::class)->delete($entry)))->toBe(['entry'])
        ->and($entry->fresh()->trashed())->toBeFalse();
});

it('does not count refunded allocations in the compound cost trend', function () {
    $context = g6Context();
    $plan = app(CompoundRecurringEntryService::class)->create($context['user'], ['name' => 'IMU', 'account_uuid' => $context['account']->uuid, 'category_uuid' => $context['category']->uuid, 'direction' => 'expense', 'components' => [
        ['name' => 'Acconto', 'date' => '2026-01-10', 'amount' => '300.00'],
        ['name' => 'Saldo', 'date' => '2026-12-16', 'amount' => '350.00'],
    ]]);
    $row = $plan->components()->firstOrFail()->recurringEntry->occurrences()->firstOrFail();
    $payment = userTransaction($context['user'], $context['account'], ['amount' => 300, 'kind' => 'manual']);
    $row->paymentAllocations()->create(['transaction_id' => $payment->id, 'amount_cents' => 30000]);
    $trend = app(CompoundRecurringCostTrendService::class);
    expect($trend->years($plan)[0]['total'])->toEqual(300);

    userTransaction($context['user'], $context['account'], ['amount' => 300, 'kind' => 'refund', 'direction' => 'income', 'refunded_transaction_id' => $payment->id]);
    expect($trend->years($plan->fresh()))->toBe([]);
});

it('refuses to delete or restore a salary plan outside its employment', function () {
    $context = g6Context('income');
    $entry = app(SalaryEmploymentService::class)->create($context['user'], [
        ...g6Payload($context, ['expected_amount' => 2000]),
        'salary' => ['name' => 'Employer', 'kind' => 'ordinary', 'additional_schedules' => []],
    ]);

    expect(g6Errors(fn () => app(DeleteRecurringEntryService::class)->delete($entry)))->toBe(['entry'])
        ->and($entry->fresh()->trashed())->toBeFalse();
});

it('splits installment totals to the cent and rejects empty plans', function () {
    $allocator = app(InstallmentAmountAllocatorService::class);

    expect($allocator->allocate(100, 3))->toBe(['33.33', '33.33', '33.34'])
        ->and(g6Errors(fn () => $allocator->allocate(0, 3)))->toBe(['total_amount'])
        ->and(g6Errors(fn () => $allocator->allocate(10, 0)))->toBe(['installments_count']);
});

it('redistributes installment amounts and keeps linked transactions aligned', function () {
    $context = g6Context();
    $entry = g6Installment($context, ['start_date' => '2026-01-10', 'recurrence_rule' => ['mode' => 'day_of_month', 'day' => 10], 'auto_create_transaction' => true]);
    $service = app(RecalculateInstallmentPlanAmountService::class);
    $rows = $entry->occurrences()->orderBy('sequence_number')->get();

    $service->recalculate($entry, $context['user'], 600);
    expect($entry->occurrences()->pluck('expected_amount')->all())->toBe(['200.00', '200.00', '200.00'])
        ->and(Transaction::sole()->amount)->toBe('200.00')
        ->and($context['account']->fresh()->current_balance)->toBe('4800.00');

    $amounts = fn (float ...$values) => $rows->pluck('uuid')->combine($values)->all();
    expect(g6Errors(fn () => $service->updateDistribution($entry, $context['user'], [$rows[0]->uuid => 600.0])))->toBe(['installments'])
        ->and(g6Errors(fn () => $service->updateDistribution($entry, $context['user'], $amounts(600.0, 0.0, 0.0))))->toBe(['installments'])
        ->and(g6Errors(fn () => $service->updateDistribution(g6Store($context), $context['user'], [])))->toBe(['installments'])
        ->and(Transaction::sole()->amount)->toBe('200.00');

    Transaction::sole()->forceFill(['recurring_entry_occurrence_id' => null])->saveQuietly();
    $service->updateDistribution($entry, $context['user'], $amounts(100.0, 250.0, 250.0));
    expect(Transaction::sole()->amount)->toBe('200.00')->and($rows[0]->fresh()->expected_amount)->toBe('100.00');
});

it('records no amount history when the plan type changes', function () {
    $entry = g6Store(g6Context());
    $original = clone $entry;
    $entry->entry_type = 'installment';

    app(RecurringEntryAmountHistoryService::class)->record($entry, $original, null);

    expect($entry->amountChanges()->count())->toBe(0);
});

it('groups history years with a PostgreSQL compatible expression', function () {
    $entry = g6Store(g6Context());
    $connection = Mockery::mock($entry->getConnection())->makePartial();
    $connection->shouldReceive('getDriverName')->andReturn('pgsql');
    $pgsql = Mockery::mock($entry)->makePartial();
    $pgsql->shouldReceive('getConnection')->andReturn($connection);

    // SQLite cannot run the PostgreSQL syntax, so the rejected statement exposes it.
    expect(fn () => app(RecurringEntryDetailReadService::class)->years($pgsql, new Collection([$entry])))
        ->toThrow(QueryException::class, 'EXTRACT(YEAR FROM COALESCE(due_date, expected_date))');
});

it('labels summary items with the best available name', function () {
    $context = g6Context();
    $label = fn (RecurringEntry $entry): string => (new ReflectionMethod(RecurringSummaryNotificationService::class, 'entryLabel'))->invoke(app(RecurringSummaryNotificationService::class), $entry);
    $entry = g6Store($context);
    $entry->title = '';

    expect($label($entry))->toBe('G6 expense');
    $entry->setRelation('category', null);
    $entry->category_id = null;
    expect($label($entry))->toBe(__('notifications.recurring_summaries.fallback_label'));
});

it('skips subscribers without anything due in the summary window', function () {
    $user = User::factory()->create();
    app(RecurringSummaryNotificationService::class)->sendWeeklySummary();
    $topic = NotificationTopic::query()->where('key', 'recurring_weekly_due_summary')->firstOrFail();
    $user->notificationPreferences()->create(['notification_topic_id' => $topic->id, 'email_enabled' => true]);

    $result = app(RecurringSummaryNotificationService::class)->sendWeeklySummary();

    expect($result['skipped_count'])->toBe(1)->and($result['user_results'][0]['status'])->toBe('skipped');
});
