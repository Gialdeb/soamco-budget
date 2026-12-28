<?php

use App\Enums\CounterpartyObligationSourceEnum as SourceType;
use App\Enums\CounterpartyPaymentDirectionEnum;
use App\Models\Account;
use App\Models\CounterpartyAllocationEntry;
use App\Models\CounterpartyLedgerEntry;
use App\Models\CounterpartyObligation;
use App\Models\CounterpartyPayment;
use App\Models\CounterpartyRelation;
use App\Models\CounterpartySourceLink;
use App\Models\CounterpartySyncIssue;
use App\Models\CreditDebtItem;
use App\Models\CreditDebtPayment;
use App\Models\RecurringEntry;
use App\Models\RecurringEntryOccurrence;
use App\Models\SharedExpenseLedgerEntry;
use App\Models\SharedExpenseSettlement;
use App\Models\TrackedItem;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Counterparties\CounterpartyAuthority;
use App\Services\Counterparties\CounterpartyBackfillService;
use App\Services\Counterparties\CounterpartyLedgerService;
use App\Services\Counterparties\CounterpartyPaymentService;
use App\Services\Counterparties\CounterpartyProjectionService;
use App\Services\Counterparties\CounterpartyReconciliationService;
use App\Services\Counterparties\CounterpartyViewService;
use App\Services\Counterparties\ManualCreditDebtShadowService;
use App\Services\Counterparties\SharedCounterpartyShadowService;
use App\Services\Counterparties\SharedSourceProjector;
use App\Services\CreditDebts\CreditDebtItemService;
use App\Services\CreditDebts\CreditDebtPaymentService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    config(['features.credits_debts.enabled' => true, 'counterparty_ledger.shadow_manual_enabled' => false, 'counterparty_ledger.shadow_shared_enabled' => false]);
});

function g5cParty(User $user): TrackedItem
{
    return TrackedItem::query()->create(['user_id' => $user->id, 'name' => 'Party '.fake()->uuid(), 'slug' => fake()->uuid(), 'is_active' => true, 'is_shared_expense_counterpart' => true]);
}

/** @return array{User, TrackedItem, Account} */
function g5cDomain(): array
{
    $user = User::factory()->create(['base_currency_code' => 'EUR']);

    return [$user, g5cParty($user), createTestAccount($user, ['opening_balance' => 1000, 'current_balance' => 1000])];
}

function g5cTransaction(TrackedItem $party, Account $account, array $attributes = []): Transaction
{
    return Transaction::query()->create(['user_id' => $account->user_id, 'account_id' => $account->id, 'transaction_date' => '2026-10-01', 'amount' => '100.00', 'currency' => 'EUR', 'direction' => 'expense', 'kind' => 'manual', 'source_type' => 'manual', 'status' => 'confirmed', 'shared_expense_counterparty_id' => $party->id, 'shared_expense_paid_by' => 'self', 'shared_expense_my_share_cents' => 5000, 'shared_expense_counterparty_share_cents' => 5000, ...$attributes]);
}

function g5cExternal(User $user, TrackedItem $party, array $attributes = []): SharedExpenseLedgerEntry
{
    return SharedExpenseLedgerEntry::query()->create(['user_id' => $user->id, 'counterparty_id' => $party->id, 'entry_date' => '2026-10-01', 'title' => 'Cena', 'currency' => 'EUR', 'total_cents' => 10000, 'paid_by' => 'self', 'my_share_cents' => 5000, 'counterparty_share_cents' => 5000, 'status' => 'recorded', ...$attributes]);
}

function g5cBankDocument(Account $account, string $amount, string $direction = 'income'): Transaction
{
    return Transaction::query()->create(['user_id' => $account->user_id, 'account_id' => $account->id, 'transaction_date' => '2026-10-03', 'amount' => $amount, 'currency' => $account->currency_code, 'direction' => $direction, 'kind' => 'manual', 'source_type' => 'manual', 'status' => 'confirmed']);
}

function g5cSettlement(User $user, TrackedItem $party, Account $account, int $cents = 2000): SharedExpenseSettlement
{
    $transaction = g5cBankDocument($account, number_format($cents / 100, 2, '.', ''));

    return SharedExpenseSettlement::query()->create(['user_id' => $user->id, 'counterparty_id' => $party->id, 'amount_cents' => $cents, 'direction' => 'counterparty_to_me', 'settled_at' => '2026-10-03', 'transaction_id' => $transaction->id]);
}

function g5cItem(User $user, TrackedItem $party, array $attributes = []): CreditDebtItem
{
    return app(CreditDebtItemService::class)->create($user, ['reference_id' => $party->id, 'type' => 'credit', 'description' => 'Item', 'total_amount' => '100.00', 'currency_code' => 'EUR', ...$attributes]);
}

function g5cPayment(User $user, CreditDebtItem $item, Account $account, string $amount = '40.00'): CreditDebtPayment
{
    return app(CreditDebtPaymentService::class)->create($user, $item, ['account_id' => $account->id, 'amount' => $amount, 'paid_at' => '2026-10-03']);
}

function g5cBackfill(User $user, TrackedItem $party, bool $apply = true, string $currency = 'EUR'): array
{
    return app(CounterpartyBackfillService::class)->run($user, $party, $currency, $apply);
}

function g5cRelation(User $user, TrackedItem $party, string $currency = 'EUR'): CounterpartyRelation
{
    return app(CounterpartyLedgerService::class)->relation($user, $party, $currency);
}

function g5cActivate(User $user, TrackedItem $party): CounterpartyRelation
{
    g5cBackfill($user, $party);
    $relation = g5cRelation($user, $party);
    app(CounterpartyPaymentService::class)->activate($user, $relation, 'activate');

    return $relation->fresh();
}

function g5cErrors(Closure $operation): array
{
    try {
        $operation();
    } catch (ValidationException $exception) {
        return $exception->errors();
    }

    return [];
}

function g5cCodes(User $user, TrackedItem $party): array
{
    return collect(app(CounterpartyReconciliationService::class)->compare($user, $party, 'EUR')['anomalies'])->pluck('code')->unique()->values()->all();
}

function g5cOccurrence(User $user, TrackedItem $party, Account $account): RecurringEntryOccurrence
{
    $entry = RecurringEntry::query()->create(['user_id' => $user->id, 'account_id' => $account->id, 'title' => 'Shared recurring', 'direction' => 'expense', 'currency' => 'EUR', 'entry_type' => 'recurring', 'status' => 'active', 'is_active' => true, 'start_date' => '2026-10-01', 'recurrence_type' => 'monthly', 'recurrence_interval' => 1, 'expected_amount' => 100, 'shared_expense_counterparty_id' => $party->id, 'shared_expense_paid_by' => 'self', 'shared_expense_my_share_cents' => 5000, 'shared_expense_counterparty_share_cents' => 5000]);

    return $entry->occurrences()->create(['sequence_number' => 1, 'expected_date' => '2026-10-01', 'due_date' => '2026-10-01', 'expected_amount' => 100, 'status' => 'pending']);
}

function g5cBreakDiagnostics(): void
{
    CounterpartySyncIssue::saving(fn () => throw new RuntimeException('diagnostics unavailable'));
}

/* Authority, view */

it('treats payments as never returned before the return column exists', function () {
    Schema::shouldReceive('hasColumn')->andReturn(false);

    expect(app(CounterpartyAuthority::class)->returned(new CounterpartyPayment))->toBe(0);
});

it('exposes no relations before activation is migrated', function () {
    $this->mock(CounterpartyAuthority::class)->shouldReceive('hasActivationColumn')->andReturn(false);

    expect(app(CounterpartyViewService::class)->forUser(User::factory()->create()))->toBe([]);
});

it('returns no settlement for unknown sources or aliases without an obligation', function () {
    [$user, $party] = g5cDomain();
    g5cExternal($user, $party);
    $relation = g5cActivate($user, $party);
    CounterpartySourceLink::query()->create(['relation_id' => $relation->id, 'source_type' => 'shared_ledger_share', 'source_identity' => 'orphan', 'economic_identity' => 'nothing']);
    $view = app(CounterpartyViewService::class);

    expect($view->sourceSettlement($user->id, 'missing', 'shared_ledger_share'))->toBeNull()
        ->and($view->sourceSettlements($user->id, ['orphan'], 'shared_ledger_share'))->toBe([]);
});

/* Backfill */

it('refuses to backfill a foreign counterparty or an active relationship', function () {
    [$user, $party] = g5cDomain();

    expect(g5cErrors(fn () => g5cBackfill(User::factory()->create(), $party)))->toHaveKey('counterparty');

    g5cItem($user, $party);
    g5cActivate($user, $party);

    expect(g5cErrors(fn () => g5cBackfill($user, $party)))->toHaveKey('relation');
});

it('revises an imported obligation when the legacy document changed', function () {
    [$user, $party] = g5cDomain();
    $item = g5cItem($user, $party);
    g5cBackfill($user, $party);
    $item->update(['total_amount' => '150.00', 'due_date' => '2026-12-31']);

    g5cBackfill($user, $party);

    $snapshot = app(CounterpartyProjectionService::class)->obligation(CounterpartyObligation::query()->sole());
    expect($snapshot['recognized_minor'])->toBe(15000)->and($snapshot['due_date'])->toBe('2026-12-31');
});

it('aborts when an imported payment changes between planning and applying', function () {
    [$user, $party, $account] = g5cDomain();
    g5cPayment($user, g5cItem($user, $party), $account);
    g5cBackfill($user, $party);
    $this->partialMock(CounterpartyProjectionService::class)->shouldReceive('effectivePayment')->andReturn(4000, 4000, 3999);

    expect(g5cErrors(fn () => g5cBackfill($user, $party)))->toHaveKey('payment');
});

it('blocks an import whose allocation differs from the known legacy obligation', function () {
    [$user, $party, $account] = g5cDomain();
    g5cPayment($user, g5cItem($user, $party), $account);
    g5cBackfill($user, $party);
    $ledger = app(CounterpartyLedgerService::class);
    $allocation = CounterpartyAllocationEntry::query()->sole();
    $ledger->reverseAllocation($allocation, '2026-10-04', 'g5-release');
    $ledger->allocate($allocation->payment, $allocation->obligation, 1000, '2026-10-04', 'g5-partial');

    expect(g5cErrors(fn () => g5cBackfill($user, $party)))->toHaveKey('allocation')
        ->and(CounterpartySyncIssue::query()->where('source_type', 'backfill_relation_EUR')->whereNull('resolved_at')->count())->toBe(1);
});

it('logs and rethrows when the backfill diagnostic cannot be stored', function () {
    [$user, $party] = g5cDomain();
    legacyCreditDebtItem($user, ['reference_id' => $party->id, 'counterparty_id' => $party->id, 'total_amount' => '0.00']);
    g5cBreakDiagnostics();
    Log::spy();

    expect(g5cErrors(fn () => g5cBackfill($user, $party)))->toHaveKey('migration');
    Log::shouldHaveReceived('error')->once();
});

it('reports ambiguous manual documents in the dry run', function (string $case, string $message) {
    [$user, $party, $account] = g5cDomain();
    if ($case === 'zero') {
        legacyCreditDebtItem($user, ['reference_id' => $party->id, 'counterparty_id' => $party->id, 'total_amount' => '0.00']);
    } else {
        $item = g5cItem($user, $party);
        $payment = g5cPayment($user, $item, $account);
        if ($case === 'direction') {
            g5cBackfill($user, $party);
            DB::table('credit_debt_items')->where('id', $item->id)->update(['type' => 'debit']);
        } elseif ($case === 'exceeded') {
            DB::table('credit_debt_items')->where('id', $item->id)->update(['total_amount' => '10.00']);
        } elseif ($case === 'draft') {
            DB::table('transactions')->where('id', $payment->transaction_id)->update(['status' => 'draft']);
        } elseif ($case === 'duplicate') {
            $copy = (array) DB::table('credit_debt_payments')->where('id', $payment->id)->first();
            DB::table('credit_debt_payments')->insert([...$copy, 'id' => null, 'uuid' => fake()->uuid()]);
        } elseif ($case === 'conflict') {
            g5cBackfill($user, $party);
            DB::table('credit_debt_payments')->where('id', $payment->id)->update(['amount' => '30.00']);
            DB::table('transactions')->where('id', $payment->transaction_id)->update(['amount' => '30.00']);
        }
    }

    $plan = g5cBackfill($user, $party, false);

    expect(collect($plan['ambiguous'])->pluck('message')->all())->toContain(__('form_errors.'.$message))
        ->and($plan['ledger_result_minor'])->toBeNull();
})->with([
    ['zero', 'zero_manual_principal_cannot_be_recognized'],
    ['direction', 'existing_manual_obligation_cannot_be_revised_safely'],
    ['exceeded', 'known_manual_payments_exceed_the_documented_principal'],
    ['draft', 'manual_payment_bank_document_is_missing_or_incompatible'],
    ['duplicate', 'duplicate_bank_payment_source'],
    ['conflict', 'existing_manual_payment_conflicts_with_its_legacy_source'],
]);

it('reports unsafe shared revisions settlements and duplicate bank documents', function () {
    [$user, $party, $account] = g5cDomain();
    $external = g5cExternal($user, $party);
    $settlement = g5cSettlement($user, $party, $account);
    g5cBackfill($user, $party);
    $relation = g5cRelation($user, $party);
    $ledger = app(CounterpartyLedgerService::class);
    $ledger->allocate(CounterpartyPayment::query()->sole(), $relation->obligations()->sole(), 2000, '2026-10-04', 'g5-settle');
    DB::table('shared_expense_ledger_entries')->where('id', $external->id)->update(['counterparty_share_cents' => 1000]);

    $messages = collect(g5cBackfill($user, $party, false)['ambiguous'])->pluck('message')->all();

    expect($messages)->toContain(__('form_errors.release_shared_allocations_before_revision'), __('form_errors.existing_settlement_cannot_be_replaced_without_reviewing_allocations_or_ownership'));

    DB::table('shared_expense_settlements')->where('id', $settlement->id)->update(['amount_cents' => 1]);

    expect(collect(g5cBackfill($user, $party, false)['ambiguous'])->pluck('message')->all())
        ->toContain(__('form_errors.legacy_settlement_has_an_invalid_or_missing_bank_document'));
});

it('rejects a settlement reusing the bank document of a manual payment', function () {
    [$user, $party, $account] = g5cDomain();
    $payment = g5cPayment($user, g5cItem($user, $party), $account);
    DB::table('shared_expense_settlements')->insert(['uuid' => fake()->uuid(), 'user_id' => $user->id, 'counterparty_id' => $party->id, 'amount_cents' => 4000, 'direction' => 'counterparty_to_me', 'settled_at' => '2026-10-03', 'transaction_id' => $payment->transaction_id, 'created_at' => now(), 'updated_at' => now()]);
    $this->partialMock(SharedSourceProjector::class)->shouldReceive('settlement')
        ->andReturn(['transaction_uuid' => $payment->transaction->uuid, 'signed_minor' => -4000]);

    expect(collect(g5cBackfill($user, $party, false)['ambiguous'])->pluck('message')->all())
        ->toContain(__('form_errors.duplicate_bank_payment_source'))
        ->and(g5cCodes($user, $party))->toContain('duplicate_legacy_payment_source');
});

it('reports a legacy balance the currency cannot represent', function () {
    [$user, $party] = g5cDomain();
    legacyCreditDebtItem($user, ['reference_id' => $party->id, 'counterparty_id' => $party->id, 'total_amount' => '1.50', 'currency_code' => 'JPY']);

    $plan = g5cBackfill($user, $party, false, 'JPY');

    expect($plan['legacy_before_minor'])->toBeNull()->and($plan['delta_minor'])->toBeNull()
        ->and(collect($plan['ambiguous'])->pluck('source'))->toContain('legacy_balance');
});

/* Ledger */

it('replays ledger operations with the same key without new entries', function () {
    [$user, $party, $account] = g5cDomain();
    $relation = g5cRelation($user, $party);
    $ledger = app(CounterpartyLedgerService::class);
    g5cExternal($user, $party);
    g5cBackfill($user, $party);
    $shared = $relation->obligations()->sole();
    $positive = $ledger->recognize($relation, SourceType::OPENING_BALANCE, 'p', 'p', 1000, '2026-10-01', 'p');
    $negative = $ledger->recognize($relation, SourceType::OPENING_BALANCE, 'n', 'n', -1000, '2026-10-01', 'n');
    $settlement = g5cSettlement($user, $party, $account);

    $operations = function () use ($ledger, $relation, $shared, $positive, $negative, $settlement): array {
        $ledger->replaceSharedRecognition($shared, SourceType::SHARED_LEDGER, $shared->source_identity, 4000, '2026-10-02', 'replace');
        $payment = $ledger->synchronizeLegacyPayment($relation, $settlement, 2000, 'legacy');
        $compensation = $ledger->compensate($positive, $negative, 500, '2026-10-02', 'compensate');
        $reversal = $ledger->reverseCompensation($compensation, '2026-10-03', 'undo');
        $entry = $positive->ledgerEntries()->orderBy('id')->firstOrFail();
        $reversed = $ledger->reverseEntry($entry, '2026-10-04', 'reverse-entry');

        return [$payment->id, $reversal->id, $reversed->id];
    };

    $first = $operations();
    $count = CounterpartyLedgerEntry::query()->count();

    expect($operations())->toBe($first)->and(CounterpartyLedgerEntry::query()->count())->toBe($count);
});

it('rejects floating point values in ledger metadata', function () {
    [$user, $party] = g5cDomain();

    expect(g5cErrors(fn () => app(CounterpartyLedgerService::class)->recognize(g5cRelation($user, $party), SourceType::OPENING_BALANCE, 'f', 'f', 100, '2026-10-01', 'f', metadata: ['rate' => 1.5])))
        ->toHaveKey('payload')
        ->and(CounterpartyObligation::query()->count())->toBe(0);
});

/* Public payments */

it('releases only the newest allocations needed for a partial return', function () {
    [$user, $party, $account] = g5cDomain();
    g5cItem($user, $party, ['total_amount' => '40.00']);
    g5cItem($user, $party, ['total_amount' => '60.00']);
    $relation = g5cActivate($user, $party);
    $service = app(CounterpartyPaymentService::class);
    $input = ['operation_key' => 'pay', 'amount' => '90.00', 'date' => '2026-10-14', 'account_uuid' => $account->uuid, 'direction' => 'received', 'note' => null, 'scope' => 'all', 'allow_unallocated' => false];
    $service->create($user, $relation, $input);
    $payment = CounterpartyPayment::query()->sole();
    expect(app(CounterpartyProjectionService::class)->activeAllocations($payment))->toHaveCount(2);

    $service->returnMoney($user, $relation, $payment, [...$input, 'operation_key' => 'return', 'amount' => '10.00']);

    expect(app(CounterpartyProjectionService::class)->allocatedToPayment($payment))->toBe(8000);
});

it('rejects unrepresentable or floating payment amounts', function (mixed $amount) {
    [$user, $party, $account] = g5cDomain();
    g5cItem($user, $party);
    $relation = g5cActivate($user, $party);

    expect(g5cErrors(fn () => app(CounterpartyPaymentService::class)->create($user, $relation, ['operation_key' => 'bad', 'amount' => $amount, 'date' => '2026-10-14', 'account_uuid' => $account->uuid, 'direction' => 'received', 'note' => null, 'scope' => 'all', 'allow_unallocated' => false])))
        ->toHaveKey('amount')
        ->and(CounterpartyPayment::query()->count())->toBe(0);
})->with(['1.001', 1.5]);

/* Projection and reconciliation */

it('flags every inconsistency between allocations payments and ledger', function () {
    [$user, $party, $account] = g5cDomain();
    $relation = g5cRelation($user, $party);
    $ledger = app(CounterpartyLedgerService::class);
    $obligation = $ledger->recognize($relation, SourceType::OPENING_BALANCE, 'a', 'a', 1000, '2026-10-01', 'a');
    $payment = $ledger->recordPayment($relation, CounterpartyPaymentDirectionEnum::RECEIVED, 500, '2026-10-03', $account, 'pay');
    $orphan = CounterpartyObligation::query()->create(['relation_id' => $relation->id, 'source_type' => 'opening_balance', 'source_identity' => 'b', 'economic_identity' => 'b', 'recognized_minor' => 100, 'economic_date' => '2026-10-01', 'metadata' => []]);
    CounterpartyAllocationEntry::query()->create(['relation_id' => $relation->id, 'currency_code' => 'EUR', 'payment_id' => $payment->id, 'obligation_id' => $obligation->id, 'amount_minor' => 5000, 'economic_date' => '2026-10-03', 'idempotency_key' => 'over', 'payload_hash' => str_repeat('a', 64), 'recorded_at' => now()]);
    $append = fn (array $data) => CounterpartyLedgerEntry::query()->create(['relation_id' => $relation->id, 'currency_code' => 'EUR', 'event_type' => 'reversal', 'source_type' => 'ledger_entry', 'source_version' => 1, 'economic_date' => '2026-10-03', 'payload_hash' => str_repeat('a', 64), 'recorded_at' => now(), 'metadata' => [], ...$data]);
    $append(['payment_id' => $payment->id, 'signed_minor' => 900, 'source_identity' => 'x', 'idempotency_key' => 'x']);
    $append(['signed_minor' => 7, 'source_identity' => 'y', 'idempotency_key' => 'y']);
    DB::table('counterparty_relations')->where('id', $relation->id)->update(['minor_unit' => 3]);

    $anomalies = app(CounterpartyProjectionService::class)->reconcile($relation)['anomalies'];

    expect($anomalies)->toContain(
        'over_allocated_obligation:'.$obligation->uuid,
        'unrecognized_obligation:'.$orphan->uuid,
        'over_allocated_payment:'.$payment->uuid,
        'negative_effective_payment:'.$payment->uuid,
        'ledger_projection_mismatch',
    )->and(g5cCodes($user, $party))->toContain('new_obligation_without_legacy_source', 'ledger_projection_mismatch', 'relation_precision_changed');
});

it('refuses to compare a counterparty of another user', function () {
    [, $party] = g5cDomain();

    app(CounterpartyReconciliationService::class)->compare(User::factory()->create(), $party, 'EUR');
})->throws(ValidationException::class);

it('flags captured sources that drifted from their legacy documents', function () {
    [$user, $party, $account] = g5cDomain();
    $item = g5cItem($user, $party);
    $payment = g5cPayment($user, $item, $account);
    $settlement = g5cSettlement($user, $party, $account);
    g5cBackfill($user, $party);
    DB::table('credit_debt_items')->where('id', $item->id)->update(['due_date' => '2027-01-01']);
    DB::table('shared_expense_settlements')->where('id', $settlement->id)->update(['amount_cents' => 1]);
    DB::table('credit_debt_payments')->where('id', $payment->id)->delete();

    expect(g5cCodes($user, $party))->toContain('obligation_due_date_mismatch', 'ambiguous_legacy_payment', 'legacy_payment_effect_mismatch', 'new_payment_without_legacy_source');
});

it('flags two new obligations claiming the same source', function () {
    [$user, $party] = g5cDomain();
    $relation = g5cRelation($user, $party);
    $ledger = app(CounterpartyLedgerService::class);
    $ledger->recognize($relation, SourceType::OPENING_BALANCE, 'a', 'a', 1000, '2026-10-01', 'a');
    $second = $ledger->recognize($relation, SourceType::OPENING_BALANCE, 'b', 'b', 1000, '2026-10-01', 'b');
    CounterpartyLedgerEntry::query()->create(['relation_id' => $relation->id, 'obligation_id' => $second->id, 'currency_code' => 'EUR', 'signed_minor' => 0, 'event_type' => 'obligation_revised', 'source_type' => 'opening_balance', 'source_identity' => 'b', 'source_version' => 2, 'economic_date' => '2026-10-02', 'idempotency_key' => 'alias', 'payload_hash' => str_repeat('a', 64), 'recorded_at' => now(), 'metadata' => ['snapshot' => ['source_type' => 'opening_balance', 'source_identity' => 'a']]]);

    expect(g5cCodes($user, $party))->toContain('duplicate_new_obligation_source');
});

/* Source guard */

it('protects an active manual position against a direction change', function () {
    [$user, $party] = g5cDomain();
    $item = g5cItem($user, $party);
    g5cActivate($user, $party);

    expect(g5cErrors(fn () => $item->fresh()->update(['type' => 'debit'])))->toHaveKey('counterparty')
        ->and($item->fresh()->type->value)->toBe('credit');
});

it('protects active shared sources against moves deletions and unsafe changes', function () {
    [$user, $party, $account] = g5cDomain();
    $transaction = g5cTransaction($party, $account);
    $external = g5cExternal($user, $party);
    g5cActivate($user, $party);

    expect(g5cErrors(fn () => $transaction->fresh()->update(['shared_expense_counterparty_id' => g5cParty($user)->id])))->toHaveKey('counterparty')
        ->and(g5cErrors(fn () => $transaction->fresh()->update(['is_transfer' => true])))->toHaveKey('counterparty')
        ->and(g5cErrors(fn () => $external->fresh()->update(['currency' => 'USD'])))->toHaveKey('counterparty');

    $external->fresh()->update(['counterparty_share_cents' => 6000, 'my_share_cents' => 4000]);
    $transaction->fresh()->delete();

    expect(app(CounterpartyProjectionService::class)->balance(g5cRelation($user, $party)))->toBe(6000);
});

it('keeps the identity of components of a settled occurrence and allows safe revisions', function () {
    config(['counterparty_ledger.shadow_shared_enabled' => true]);
    [$user, $party, $account] = g5cDomain();
    $occurrence = g5cOccurrence($user, $party, $account);
    $first = g5cTransaction($party, $account, ['kind' => 'scheduled', 'recurring_entry_occurrence_id' => $occurrence->id]);
    g5cTransaction($party, $account, ['kind' => 'scheduled', 'recurring_entry_occurrence_id' => $occurrence->id]);
    g5cActivate($user, $party);

    expect(g5cErrors(fn () => $first->fresh()->update(['kind' => 'manual'])))->toHaveKey('counterparty');

    $first->fresh()->update(['shared_expense_counterparty_share_cents' => 7000, 'shared_expense_my_share_cents' => 3000]);
    g5cBankDocument($account, '50.00')->update(['refunded_transaction_id' => $first->id]);

    expect(app(CounterpartyProjectionService::class)->balance(g5cRelation($user, $party)))->toBe(8500);
});

it('lets an uncaptured document of an active relationship be refunded', function () {
    [$user, $party, $account] = g5cDomain();
    g5cItem($user, $party);
    g5cActivate($user, $party);
    $original = Transaction::withoutEvents(fn () => g5cTransaction($party, $account));
    DB::table('transactions')->where('id', $original->id)->update(['uuid' => fake()->uuid()]);
    $refund = g5cBankDocument($account, '10.00');

    $refund->update(['refunded_transaction_id' => $original->id]);

    expect($refund->fresh()->refunded_transaction_id)->toBe($original->id);
});

/* Manual shadow */

it('ignores items without a counterparty and deletions of uncaptured items', function () {
    config(['counterparty_ledger.shadow_manual_enabled' => true]);
    [$user] = g5cDomain();
    $shadow = app(ManualCreditDebtShadowService::class);
    $item = legacyCreditDebtItem($user);

    $shadow->itemCreated($item);
    $shadow->itemChanged($item, deleted: true);

    expect(CounterpartyRelation::query()->count())->toBe(0)->and(CounterpartyObligation::query()->count())->toBe(0);
});

it('propagates manual shadow failures once the relationship is active', function () {
    [$user, $party] = g5cDomain();
    g5cItem($user, $party);
    g5cActivate($user, $party);
    $this->partialMock(CounterpartyLedgerService::class)->shouldReceive('recognize')->andThrow(new RuntimeException('ledger down'));
    app()->forgetInstance(ManualCreditDebtShadowService::class);

    expect(fn () => g5cItem($user, $party))->toThrow(RuntimeException::class, 'ledger down')
        ->and(CreditDebtItem::query()->count())->toBe(1);
});

it('keeps the legacy write and logs when the manual diagnostic cannot be stored', function () {
    config(['counterparty_ledger.shadow_manual_enabled' => true]);
    [$user, $party] = g5cDomain();
    $this->partialMock(CounterpartyLedgerService::class)->shouldReceive('recognize')->andThrow(new RuntimeException('ledger down'));
    g5cBreakDiagnostics();
    Log::spy();

    g5cItem($user, $party);

    expect(CreditDebtItem::query()->count())->toBe(1);
    Log::shouldHaveReceived('error')->once();
});

/* Shared shadow */

it('routes a settlement bank document to the settlement synchronisation', function () {
    config(['counterparty_ledger.shadow_shared_enabled' => true]);
    [$user, $party, $account] = g5cDomain();
    $settlement = g5cSettlement($user, $party, $account);
    DB::table('counterparty_sync_issues')->delete();

    app(SharedCounterpartyShadowService::class)->changed($settlement->transaction);

    expect(CounterpartyPayment::query()->where('legacy_source_identity', $settlement->uuid)->count())->toBe(1)
        ->and(CounterpartyObligation::query()->count())->toBe(0);
});

it('records a diagnostic when a conversion cannot keep the economic identity', function (string $case, string $message) {
    config(['counterparty_ledger.shadow_shared_enabled' => true]);
    [$user, $party, $account] = g5cDomain();
    if ($case === 'undescribable') {
        $original = g5cTransaction($party, $account, ['shared_expense_counterparty_id' => null]);
        $target = g5cExternal($user, $party);
    } elseif ($case === 'ownership') {
        $original = g5cTransaction($party, $account);
        $target = g5cExternal($user, g5cParty($user));
    } else {
        $original = g5cTransaction($party, $account);
        $target = g5cExternal($user, $party);
    }

    app(SharedCounterpartyShadowService::class)->convert($original, fn () => $target);

    expect(CounterpartySyncIssue::query()->where('source_identity', $original->uuid)->whereNull('resolved_at')->value('message'))
        ->toBe(__('form_errors.'.$message));
})->with([
    ['undescribable', 'a_personal_counterparty_is_required'],
    ['ownership', 'conversion_changed_economic_ownership_or_currency'],
    ['alias', 'source_alias_conflicts_with_its_persistent_economic_identity'],
]);

it('propagates shared shadow failures once the relationship is active', function () {
    [$user, $party] = g5cDomain();
    $external = g5cExternal($user, $party);
    g5cActivate($user, $party);
    $external->currency = 'USD';

    expect(fn () => app(SharedCounterpartyShadowService::class)->changed($external))->toThrow(ValidationException::class);
});

it('leaves unlinked conversions alone while shared shadowing is off', function () {
    [$user, $party, $account] = g5cDomain();
    $original = g5cTransaction($party, $account);
    $target = g5cExternal($user, $party);

    expect(app(SharedCounterpartyShadowService::class)->convert($original, fn () => $target))->toBe($target)
        ->and(CounterpartyRelation::query()->count())->toBe(0);
});

it('appends nothing when a captured manual item did not change', function () {
    config(['counterparty_ledger.shadow_manual_enabled' => true]);
    [$user, $party] = g5cDomain();
    $item = g5cItem($user, $party);
    $shadow = app(ManualCreditDebtShadowService::class);
    $shadow->itemChanged($item);
    $count = CounterpartyLedgerEntry::query()->count();

    $shadow->itemChanged($item);

    expect(CounterpartyLedgerEntry::query()->count())->toBe($count);
});

it('keeps the legacy write and logs when the shared diagnostic cannot be stored', function () {
    config(['counterparty_ledger.shadow_shared_enabled' => true]);
    [$user, $party] = g5cDomain();
    $this->partialMock(CounterpartyLedgerService::class)->shouldReceive('recognize')->andThrow(new RuntimeException('ledger down'));
    g5cBreakDiagnostics();
    Log::spy();

    g5cExternal($user, $party);

    expect(SharedExpenseLedgerEntry::query()->count())->toBe(1);
    Log::shouldHaveReceived('error')->once();
});

/* Projector */

it('rejects shared documents whose ownership or identity is inconsistent', function (string $case, string $field) {
    [$user, $party, $account] = g5cDomain();
    $projector = app(SharedSourceProjector::class);
    $stranger = User::factory()->create(['base_currency_code' => 'EUR']);

    $source = match ($case) {
        'external-owner' => new SharedExpenseLedgerEntry(['user_id' => $stranger->id, 'counterparty_id' => $party->id, 'currency' => 'EUR']),
        'inaccessible' => g5cTransaction($party, createTestAccount($stranger)),
        'payment' => tap(g5cSettlement($user, $party, $account)->transaction, fn (Transaction $transaction) => $transaction->shared_expense_counterparty_id = $party->id),
        default => g5cExternal($user, $party),
    };

    if ($case === 'multiple-obligations') {
        $relation = g5cRelation($user, $party);
        foreach (['one', 'two'] as $identity) {
            $obligation = app(CounterpartyLedgerService::class)->recognize($relation, SourceType::OPENING_BALANCE, $identity, $identity, 100, '2026-10-01', $identity);
            CounterpartyLedgerEntry::query()->create(['relation_id' => $relation->id, 'obligation_id' => $obligation->id, 'currency_code' => 'EUR', 'signed_minor' => 0, 'event_type' => 'obligation_revised', 'source_type' => 'shared_ledger_share', 'source_identity' => $source->uuid, 'source_version' => $obligation->id, 'economic_date' => '2026-10-01', 'idempotency_key' => 'legacy-'.$identity, 'payload_hash' => str_repeat('a', 64), 'recorded_at' => now(), 'metadata' => []]);
        }
    } elseif ($case === 'two-occurrences') {
        $source = g5cTransaction($party, $account);
        $first = g5cOccurrence($user, $party, $account);
        $second = g5cOccurrence($user, $party, $account);
        DB::table('recurring_entry_occurrences')->where('id', $first->id)->update(['matched_transaction_id' => $source->id]);
        DB::table('recurring_entry_occurrences')->where('id', $second->id)->update(['converted_transaction_id' => $source->id]);
    } elseif ($case === 'occurrence-currency') {
        $source->recurring_entry_occurrence_id = g5cOccurrence($user, $party, $account)->id;
        $source->currency = 'USD';
    } elseif ($case === 'occurrence-owner') {
        $occurrence = g5cOccurrence($stranger, g5cParty($stranger), createTestAccount($stranger));
        DB::table('recurring_entries')->where('id', $occurrence->recurring_entry_id)->update(['shared_expense_counterparty_id' => null]);
        $source->recurring_entry_occurrence_id = $occurrence->id;
    } elseif ($case === 'mapping') {
        CounterpartySourceLink::query()->create(['relation_id' => g5cRelation($user, $party)->id, 'source_type' => 'shared_ledger_share', 'source_identity' => $source->uuid, 'economic_identity' => 'shared-fact:'.$source->uuid]);
        $source->recurring_entry_occurrence_id = g5cOccurrence($user, $party, $account)->id;
    }

    expect(array_keys(g5cErrors(fn () => $projector->describe($source))))->toBe([$field]);
})->with([
    ['external-owner', 'ownership'],
    ['multiple-obligations', 'identity'],
    ['inaccessible', 'ownership'],
    ['payment', 'source'],
    ['two-occurrences', 'identity'],
    ['occurrence-currency', 'identity'],
    ['occurrence-owner', 'ownership'],
    ['mapping', 'identity'],
]);

it('rejects a settlement without its bank document', function () {
    app(SharedSourceProjector::class)->settlement(new SharedExpenseSettlement(['transaction_id' => 999999]));
})->throws(ValidationException::class);
