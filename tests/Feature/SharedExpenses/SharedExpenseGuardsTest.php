<?php

use App\Models\Category;
use App\Models\CounterpartyRelation;
use App\Models\RecurringEntry;
use App\Models\RecurringEntryOccurrence;
use App\Models\SharedExpenseLedgerEntry;
use App\Models\SharedExpenseSettlement;
use App\Models\TrackedItem;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Counterparties\CounterpartyAuthority;
use App\Services\SharedExpenses\DirectSharedExpenseService;
use App\Services\SharedExpenses\ResolveSharedExpenseReference;
use App\Services\SharedExpenses\SharedExpenseAllocation;
use App\Services\SharedExpenses\SharedExpenseOccurrencePostingService;
use App\Services\SharedExpenses\SharedExpenseSettlementService;
use App\Services\SharedExpenses\SharedOccurrenceCounterpartyResolver;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    config(['counterparty_ledger.shadow_shared_enabled' => false, 'counterparty_ledger.shadow_manual_enabled' => false]);
    $this->actor = User::factory()->create(['base_currency_code' => 'EUR']);
    $this->account = createTestAccount($this->actor, ['currency_code' => 'EUR', 'currency' => 'EUR', 'opening_balance' => 1000, 'current_balance' => 1000]);
    $this->party = g7Party($this->actor, 'Emanuela');
});

function g7Party(User $user, string $name, array $attributes = []): TrackedItem
{
    return TrackedItem::query()->create(['user_id' => $user->id, 'name' => $name, 'slug' => Str::slug($name).'-'.Str::random(4), 'is_active' => true, 'is_shared_expense_counterpart' => true, ...$attributes]);
}

function g7Errors(Closure $action): array
{
    try {
        $action();
    } catch (ValidationException $exception) {
        return array_keys($exception->errors());
    }

    return [];
}

function g7SharedExpense(object $test, array $attributes = []): Transaction
{
    return userTransaction($test->actor, $test->account, ['amount' => '100.00', 'shared_expense_counterparty_id' => $test->party->id, 'shared_expense_paid_by' => 'self', 'shared_expense_my_share_cents' => 0, 'shared_expense_counterparty_share_cents' => 10000, ...$attributes]);
}

function g7Payment(object $test, array $attributes = []): array
{
    return ['amount' => '40.00', 'settled_at' => now()->toDateString(), 'account_uuid' => $test->account->uuid, 'category_uuid' => null, 'reference' => null, 'notes' => null, ...$attributes];
}

function g7Occurrence(object $test, string $payer = 'counterparty', array $entry = []): RecurringEntryOccurrence
{
    $plan = RecurringEntry::create(['user_id' => $test->actor->id, 'account_id' => $test->account->id, 'title' => 'Piano', 'direction' => 'expense', 'currency' => 'EUR', 'entry_type' => 'recurring', 'status' => 'active', 'is_active' => true, 'start_date' => '2026-10-01', 'recurrence_type' => 'monthly', 'recurrence_interval' => 1, 'expected_amount' => 100, 'shared_expense_counterparty_id' => $test->party->id, 'shared_expense_paid_by' => $payer, 'shared_expense_my_share_cents' => 5000, 'shared_expense_counterparty_share_cents' => 5000, ...$entry]);

    return $plan->occurrences()->create(['sequence_number' => 1, 'expected_date' => '2026-10-01', 'due_date' => '2026-10-01', 'expected_amount' => 100, 'status' => 'pending']);
}

test('a payment is refused when the counterparty is already settled or the account or category is unavailable', function () {
    $service = app(SharedExpenseSettlementService::class);
    expect(g7Errors(fn () => $service->record($this->actor, $this->party, g7Payment($this))))->toBe(['counterparty']);

    g7SharedExpense($this);
    $foreign = userAccount(User::factory()->create(), ['currency_code' => 'EUR', 'currency' => 'EUR']);

    expect(g7Errors(fn () => $service->record($this->actor, $this->party, g7Payment($this, ['account_uuid' => $foreign->uuid]))))->toBe(['account_uuid'])
        ->and(g7Errors(fn () => $service->record($this->actor, $this->party, g7Payment($this, ['category_uuid' => (string) Str::uuid()]))))->toBe(['category_uuid'])
        ->and(SharedExpenseSettlement::count())->toBe(0);
});

test('a payment is refused when a counterparty relationship takes over while the payment is being locked', function () {
    $this->mock(CounterpartyAuthority::class)->shouldReceive('activeRelation')->andReturn(null, new CounterpartyRelation);

    expect(g7Errors(fn () => app(SharedExpenseSettlementService::class)->record($this->actor, $this->party, g7Payment($this))))->toBe(['counterparty'])
        ->and(SharedExpenseSettlement::count())->toBe(0);
});

test('updating a payment validates amount account category and transaction state', function () {
    $service = app(SharedExpenseSettlementService::class);
    g7SharedExpense($this);
    $settlement = $service->record($this->actor, $this->party, g7Payment($this));
    $foreign = userAccount(User::factory()->create(), ['currency_code' => 'EUR', 'currency' => 'EUR']);
    $category = Category::create(['user_id' => $this->actor->id, 'name' => 'Rimborsi', 'slug' => 'rimborsi', 'direction_type' => 'income', 'group_type' => 'income', 'is_active' => true, 'is_selectable' => true]);

    expect(g7Errors(fn () => $service->update($this->actor, $settlement, g7Payment($this, ['amount' => '100.01']))))->toBe(['amount'])
        ->and(g7Errors(fn () => $service->update($this->actor, $settlement, g7Payment($this, ['account_uuid' => $foreign->uuid]))))->toBe(['account_uuid'])
        ->and(g7Errors(fn () => $service->update($this->actor, $settlement, g7Payment($this, ['category_uuid' => (string) Str::uuid()]))))->toBe(['category_uuid']);

    $updated = $service->update($this->actor, $settlement, g7Payment($this, ['amount' => '55.00', 'category_uuid' => $category->uuid]));
    expect($updated->amount_cents)->toBe(5500)->and($updated->transaction->category_id)->toBe($category->id)
        ->and($service->balanceCents($this->actor, $this->party))->toBe(4500);

    $updated->transaction->forceFill(['status' => 'draft'])->save();
    expect(g7Errors(fn () => $service->update($this->actor, $settlement, g7Payment($this))))->toBe(['transaction'])
        ->and($settlement->fresh()->amount_cents)->toBe(5500);
});

test('a direct shared expense paid by me needs an editable account', function () {
    $foreign = userAccount(User::factory()->create());

    expect(g7Errors(fn () => app(DirectSharedExpenseService::class)->create($this->actor, ['title' => 'Cena', 'entry_date' => now()->toDateString(), 'amount' => '10.00', 'counterparty_uuid' => $this->party->uuid, 'paid_by' => 'self', 'account_uuid' => $foreign->uuid, 'category_uuid' => null, 'reference_uuid' => null])))->toBe(['account_uuid'])
        ->and(Transaction::count())->toBe(0);
});

test('allocation rejects an unknown payer and a single share', function () {
    $allocation = new SharedExpenseAllocation;

    expect(g7Errors(fn () => $allocation->normalize('10.00', 'nobody', null, null)))->toBe(['shared_expense_paid_by'])
        ->and(g7Errors(fn () => $allocation->normalize('10.00', 'self', '5.00', null)))->toBe(['shared_expense_my_share']);
});

test('confirming a reference enables the capability and refuses plan generated or concurrently changed sources', function () {
    $resolver = app(ResolveSharedExpenseReference::class);
    $fresh = g7Party($this->actor, 'Nuova', ['is_shared_expense_counterpart' => false]);
    $expense = g7SharedExpense($this);

    $resolver->resolve($this->actor, 'transaction', $expense->uuid, $fresh->uuid);
    expect($fresh->fresh()->is_shared_expense_counterpart)->toBeTrue()
        ->and($expense->fresh()->shared_expense_counterparty_id)->toBe($fresh->id);

    $planned = app(SharedExpenseOccurrencePostingService::class)->post(g7Occurrence($this), $this->actor);
    expect(g7Errors(fn () => $resolver->resolve($this->actor, 'ledger', $planned->uuid, $fresh->uuid)))->toBe(['reference_uuid'])
        ->and($planned->fresh()->counterparty_id)->toBe($this->party->id);

    $third = g7Party($this->actor, 'Terza');
    $changed = false;
    DB::listen(function (QueryExecuted $query) use (&$changed, $expense, $third): void {
        if (! $changed && str_contains($query->sql, 'from "tracked_items" where "id" in') && str_contains($query->sql, 'order by "id"')) {
            $changed = true;
            DB::table('transactions')->where('id', $expense->id)->update(['shared_expense_counterparty_id' => $third->id]);
        }
    });

    expect(g7Errors(fn () => $resolver->resolve($this->actor, 'transaction', $expense->uuid, $this->party->uuid)))->toBe(['reference_uuid'])
        ->and($changed)->toBeTrue();
});

test('posting a counterparty paid occurrence is idempotent and rejects self paid occurrences', function () {
    $posting = app(SharedExpenseOccurrencePostingService::class);
    $occurrence = g7Occurrence($this);
    $first = $posting->post($occurrence, $this->actor);

    expect($posting->post($occurrence, $this->actor)->id)->toBe($first->id)
        ->and(SharedExpenseLedgerEntry::count())->toBe(1)
        ->and(g7Errors(fn () => $posting->post(g7Occurrence($this, 'self'), $this->actor)))->toBe(['occurrence']);
});

test('a plan cannot post against a reference that is no longer a shared counterparty', function () {
    $occurrence = g7Occurrence($this);
    $this->party->update(['is_shared_expense_counterpart' => false]);

    expect(g7Errors(fn () => app(SharedOccurrenceCounterpartyResolver::class)->forPosting($occurrence)))->toBe(['occurrence']);
});

function g7Link(int $relationId, RecurringEntryOccurrence $occurrence, ?string $economic = null): void
{
    DB::table('counterparty_source_links')->insert(['uuid' => (string) Str::uuid(), 'relation_id' => $relationId, 'source_type' => 'shared_ledger_share', 'source_identity' => (string) $occurrence->uuid, 'economic_identity' => $economic ?? 'shared-occurrence:'.$occurrence->uuid, 'created_at' => now(), 'updated_at' => now()]);
}

test('historical identity rejects inconsistent evidence without rewriting it', function (string $case) {
    $occurrence = g7Occurrence($this);
    $stranger = User::factory()->create();
    $relation = CounterpartyRelation::factory()->create(['user_id' => $this->actor->id, 'counterparty_id' => $this->party->id]);
    $external = fn (User $owner) => SharedExpenseLedgerEntry::create(['user_id' => $owner->id, 'counterparty_id' => $this->party->id, 'recurring_entry_occurrence_id' => $occurrence->id, 'entry_date' => '2026-10-01', 'title' => 'x', 'currency' => 'EUR', 'total_cents' => 100, 'my_share_cents' => 50, 'counterparty_share_cents' => 50, 'paid_by' => 'counterparty', 'status' => 'recorded']);

    match ($case) {
        'dangling relation' => (function () use ($occurrence): void {
            DB::statement('PRAGMA defer_foreign_keys = ON');
            g7Link(999999, $occurrence);
        })(),
        'inaccessible source account' => userTransaction($stranger, userAccount($stranger), ['recurring_entry_occurrence_id' => $occurrence->id, 'shared_expense_counterparty_id' => $this->party->id]),
        'foreign external entry' => $external($stranger),
        'foreign relation' => g7Link(DB::table('counterparty_relations')->insertGetId(['uuid' => (string) Str::uuid(), 'user_id' => $stranger->id, 'counterparty_id' => $this->party->id, 'currency_code' => 'EUR', 'minor_unit' => 2]), $occurrence),
        'ledger currency' => (function () use ($occurrence, $relation): void {
            DB::statement('PRAGMA defer_foreign_keys = ON');
            DB::table('counterparty_ledger_entries')->insert(['uuid' => (string) Str::uuid(), 'relation_id' => $relation->id, 'currency_code' => 'USD', 'signed_minor' => 1, 'event_type' => 'obligation_recognized', 'source_type' => 'shared_ledger_share', 'source_identity' => $occurrence->uuid, 'source_version' => 1, 'idempotency_key' => 'k', 'payload_hash' => str_repeat('a', 64), 'economic_date' => '2026-10-01', 'recorded_at' => now()]);
        })(),
        'two economic identities' => (function () use ($occurrence, $relation): void {
            g7Link($relation->id, $occurrence);
            DB::table('counterparty_obligations')->insert(['uuid' => (string) Str::uuid(), 'relation_id' => $relation->id, 'source_type' => 'shared_ledger_share', 'source_identity' => $occurrence->uuid, 'economic_identity' => 'other', 'recognized_minor' => 1, 'economic_date' => '2026-10-01']);
        })(),
    };

    expect(g7Errors(fn () => app(SharedOccurrenceCounterpartyResolver::class)->historicalIdentity($occurrence->fresh())))->toBe(['occurrence']);
})->with(['dangling relation', 'inaccessible source account', 'foreign external entry', 'foreign relation', 'ledger currency', 'two economic identities']);
