<?php

use App\Models\Account;
use App\Models\AccountType;
use App\Models\Category;
use App\Models\RecurringEntry;
use App\Models\Transaction;
use App\Models\User;
use App\Models\UserYear;
use App\Services\Recurring\AllocateOccurrencePaymentService;
use App\Services\Recurring\RecurringEntryPostingService;
use App\Services\Recurring\UpdateRecurringOccurrenceAmountService;
use App\Services\Salary\SalaryEmploymentRevisionService;
use App\Services\Salary\SalaryEmploymentService;
use App\Services\Salary\SalaryOccurrenceService;
use App\Services\Salary\SalaryStatisticsService;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

beforeEach(fn () => $this->travelTo(CarbonImmutable::parse('2026-06-15 12:00:00')));

function g7SalaryContext(): array
{
    $user = User::factory()->create();
    foreach ([2025, 2026, 2027] as $year) {
        UserYear::create(['user_id' => $user->id, 'year' => $year, 'is_closed' => false]);
    }
    $type = AccountType::firstOrCreate(['code' => 'payment_account'], ['name' => 'Conto', 'balance_nature' => 'asset']);
    $account = Account::create(['user_id' => $user->id, 'account_type_id' => $type->id, 'name' => 'Salary account', 'currency' => 'EUR', 'currency_code' => 'EUR', 'opening_balance' => 1000, 'current_balance' => 1000, 'is_manual' => true, 'is_active' => true]);
    $category = Category::create(['user_id' => $user->id, 'name' => 'Salary', 'slug' => 'salary', 'direction_type' => 'income', 'group_type' => 'income', 'is_active' => true, 'is_selectable' => true]);

    return compact('user', 'account', 'category');
}

function g7SalaryData(array $context, array $overrides = []): array
{
    return array_replace_recursive([
        'title' => 'Ordinary salary', 'account_id' => $context['account']->id, 'category_id' => $context['category']->id,
        'direction' => 'income', 'entry_type' => 'recurring', 'currency' => 'EUR', 'status' => 'active', 'is_active' => true,
        'recurrence_type' => 'monthly', 'recurrence_interval' => 1, 'recurrence_rule' => ['mode' => 'day_of_month', 'day' => 1],
        'start_date' => '2026-01-01', 'expected_amount' => 2000, 'auto_create_transaction' => false, 'auto_generate_occurrences' => true,
        'reminder_days_before' => [], 'salary' => ['name' => 'Employer A', 'kind' => 'ordinary', 'additional_schedules' => []],
    ], $overrides);
}

function g7Salary(array $context, array $overrides = []): RecurringEntry
{
    return app(SalaryEmploymentService::class)->create($context['user'], g7SalaryData($context, $overrides));
}

function g7Revision(RecurringEntry $entry, string $effective = '2026-07-01'): array
{
    return ['effective_from' => $effective, 'name' => 'Updated', 'automatic' => false, 'payments' => $entry->salarySchedule->employment->schedules()->whereNull('valid_to')->with('recurringEntry.account', 'recurringEntry.category')->get()->map(fn ($schedule) => [
        'schedule_id' => $schedule->id, 'kind' => $schedule->kind, 'label' => $schedule->label, 'amount' => (float) $schedule->recurringEntry->expected_amount,
        'start_date' => $schedule->recurringEntry->start_date->toDateString(), 'recurrence_type' => $schedule->recurringEntry->recurrence_type->value,
        'account_uuid' => $schedule->recurringEntry->account->uuid, 'category_uuid' => $schedule->recurringEntry->category->uuid, 'reference_uuid' => null,
    ])->all()];
}

function g7ValidationKeys(Closure $action): array
{
    try {
        $action();
    } catch (ValidationException $exception) {
        return array_keys($exception->errors());
    }

    return [];
}

test('salary creation refuses non income entries and dates outside the employment', function () {
    $c = g7SalaryContext();
    expect(g7ValidationKeys(fn () => g7Salary($c, ['direction' => 'expense'])))->toBe(['salary']);

    $employment = g7Salary($c)->salarySchedule->employment;
    expect(g7ValidationKeys(fn () => g7Salary($c, ['start_date' => '2025-01-01', 'salary' => ['employment_uuid' => $employment->uuid]])))->toBe(['start_date'])
        ->and(g7ValidationKeys(fn () => g7Salary($c, ['salary' => ['additional_schedules' => [['label' => 'Old', 'amount' => 10, 'start_date' => '2025-06-01', 'recurrence_type' => 'yearly']]]])))->toBe(['salary.additional_schedules'])
        ->and(RecurringEntry::count())->toBe(1);
    expect(g7ValidationKeys(fn () => app(SalaryEmploymentService::class)->end($employment, '2025-12-31')))->toBe(['end_date'])
        ->and($employment->fresh()->end_date)->toBeNull();
});

test('salary revision rejects inconsistent payment lists and dates without changing anything', function () {
    $c = g7SalaryContext();
    $entry = g7Salary($c);
    $employment = $entry->salarySchedule->employment;
    $service = app(SalaryEmploymentRevisionService::class);
    $data = g7Revision($entry);

    expect(g7ValidationKeys(fn () => $service->update($c['user'], $employment, [...$data, 'effective_from' => '2026-06-15'])))->toBe(['effective_from'])
        ->and(g7ValidationKeys(fn () => $service->update($c['user'], $employment, [...$data, 'payments' => [$data['payments'][0], $data['payments'][0]]])))->toBe(['payments'])
        ->and(g7ValidationKeys(fn () => $service->update($c['user'], $employment, [...$data, 'payments' => [[...$data['payments'][0], 'kind' => 'additional']]])))->toBe(['payments'])
        ->and(fn () => $service->update($c['user'], $employment, [...$data, 'payments' => [[...$data['payments'][0], 'schedule_id' => 999999]]]))->toThrow(NotFoundHttpException::class)
        ->and($employment->schedules()->whereNull('valid_to')->count())->toBe(1)
        ->and($entry->fresh()->end_date)->toBeNull();

    $service->update($c['user'], $employment, $data);
    $current = $employment->schedules()->whereNull('valid_to')->firstOrFail()->recurringEntry;

    expect(g7ValidationKeys(fn () => $service->update($c['user'], $employment, g7Revision($current, '2026-06-20'))))->toBe(['effective_from']);
});

test('salary revision rebuilds the calendar for a new pay day and rejects dates after the employment end', function () {
    $c = g7SalaryContext();
    $entry = g7Salary($c);
    $employment = $entry->salarySchedule->employment;
    $service = app(SalaryEmploymentRevisionService::class);
    $data = g7Revision($entry);
    $data['payments'][0]['start_date'] = '2026-07-20';
    $service->update($c['user'], $employment, $data);
    $current = $employment->schedules()->whereNull('valid_to')->firstOrFail()->recurringEntry;

    expect($current->recurrence_rule)->toBe(['mode' => 'day_of_month', 'day' => 20])
        ->and($current->start_date->toDateString())->toBe('2026-07-20');

    app(SalaryEmploymentService::class)->end($employment, '2026-12-31');
    $data = g7Revision($current->fresh(), '2026-08-01');
    $data['payments'][] = [...$data['payments'][0], 'schedule_id' => null, 'kind' => 'additional', 'label' => 'Late', 'start_date' => '2027-03-01', 'recurrence_type' => 'yearly'];

    expect(g7ValidationKeys(fn () => $service->update($c['user'], $employment->fresh(), $data)))->toBe(['payments']);
});

test('salary revision is forbidden when a schedule sits on an account the user cannot edit', function () {
    $c = g7SalaryContext();
    $entry = g7Salary($c);
    $foreign = userAccount(User::factory()->create());
    $entry->forceFill(['account_id' => $foreign->id])->save();

    expect(fn () => app(SalaryEmploymentRevisionService::class)->update($c['user'], $entry->salarySchedule->employment, ['effective_from' => '2026-07-01', 'payments' => [['schedule_id' => $entry->salarySchedule->id, 'kind' => 'ordinary']]]))
        ->toThrow(HttpException::class);
});

test('a salary difference cannot be explained without a receipt or when the received amount matches', function () {
    $c = g7SalaryContext();
    $entry = g7Salary($c);
    $occurrence = $entry->occurrences()->whereDate('expected_date', '2026-06-01')->firstOrFail();

    expect(g7ValidationKeys(fn () => app(SalaryOccurrenceService::class)->explain($occurrence->salaryDetail, $c['user'], 'Bonus')))->toBe(['label']);

    app(RecurringEntryPostingService::class)->post($occurrence);

    expect(g7ValidationKeys(fn () => app(SalaryOccurrenceService::class)->explain($occurrence->salaryDetail, $c['user'], 'Bonus')))->toBe(['label'])
        ->and($occurrence->salaryDetail->components()->count())->toBe(0);
});

test('annual salary statistics count confirmed partial payment allocations', function () {
    $c = g7SalaryContext();
    $entry = g7Salary($c);
    $occurrence = $entry->occurrences()->whereDate('expected_date', '2026-01-01')->firstOrFail();
    app(UpdateRecurringOccurrenceAmountService::class)->update($occurrence, $c['user'], 2000);
    $transaction = Transaction::create(['user_id' => $c['user']->id, 'account_id' => $c['account']->id, 'direction' => 'income', 'amount' => 750, 'currency' => 'EUR', 'transaction_date' => '2026-01-02', 'kind' => 'manual', 'source_type' => 'manual', 'status' => 'confirmed']);
    app(AllocateOccurrencePaymentService::class)->allocate($occurrence, $transaction, $c['user'], '750');

    $annual = app(SalaryStatisticsService::class)->annual($entry->salarySchedule->employment, 2026);

    expect($annual)->toMatchArray(['received' => 750.0, 'average' => 750.0, 'currency' => 'EUR']);
});
