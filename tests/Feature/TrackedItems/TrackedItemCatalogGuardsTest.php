<?php

use App\Models\AccountMembership;
use App\Models\Category;
use App\Models\CounterpartyRelation;
use App\Models\Import;
use App\Models\ImportRow;
use App\Models\RecurringEntry;
use App\Models\SharedExpenseLedgerEntry;
use App\Models\SharedExpenseSettlement;
use App\Models\TrackedItem;
use App\Models\TrackedItemAlias;
use App\Models\User;
use App\Services\TrackedItems\MoveTrackedItemMovementsService;
use App\Services\TrackedItems\SharedAccountTrackedItemCatalogService;
use App\Services\TrackedItems\TrackedItemIdentityService;
use App\Services\TrackedItems\TrackedItemResolver;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    config(['counterparty_ledger.shadow_shared_enabled' => false, 'counterparty_ledger.shadow_manual_enabled' => false]);
    $this->actor = User::factory()->create();
    $this->account = createTestAccount($this->actor);
    $this->source = g7Item($this->actor, 'Origine', ['is_shared_expense_counterpart' => true]);
    $this->target = g7Item($this->actor, 'Destinazione', ['is_shared_expense_counterpart' => true]);
    $this->category = Category::create(['user_id' => $this->actor->id, 'name' => 'Spesa', 'slug' => 'spesa', 'direction_type' => 'expense', 'group_type' => 'expense', 'is_active' => true, 'is_selectable' => true]);
});

function g7Item(User $user, string $name, array $attributes = []): TrackedItem
{
    return TrackedItem::create(['user_id' => $user->id, 'name' => $name, 'slug' => Str::slug($name).'-'.Str::random(4), 'is_active' => true, ...$attributes]);
}

function g7Share(object $test, $account): void
{
    AccountMembership::create(['account_id' => $account->id, 'user_id' => User::factory()->create()->id, 'role' => 'editor', 'status' => 'active', 'source' => 'direct', 'granted_by_user_id' => $test->actor->id, 'joined_at' => now()]);
}

function g7Ledger(object $test, array $attributes = []): SharedExpenseLedgerEntry
{
    return SharedExpenseLedgerEntry::create(['user_id' => $test->actor->id, 'counterparty_id' => $test->source->id, 'entry_date' => '2026-10-01', 'title' => 'x', 'currency' => 'EUR', 'total_cents' => 100, 'my_share_cents' => 50, 'counterparty_share_cents' => 50, 'paid_by' => 'counterparty', 'status' => 'recorded', ...$attributes]);
}

function g7Preview(object $test): array
{
    return app(MoveTrackedItemMovementsService::class)->preview($test->actor, $test->source->uuid, $test->target->uuid);
}

function g7PreviewError(object $test): ?string
{
    try {
        g7Preview($test);
    } catch (ValidationException $exception) {
        return $exception->errors()['movements'][0];
    }

    return null;
}

function g7ImportRow(User $owner, $account, array $payload): ImportRow
{
    $import = Import::create(['user_id' => $owner->id, 'account_id' => $account->id, 'status' => 'review_required', 'source_type' => 'csv', 'original_filename' => 't.csv', 'stored_filename' => 't.csv']);

    return ImportRow::create(['import_id' => $import->id, 'row_index' => 1, 'status' => 'ready', 'parse_status' => 'parsed', 'raw_payload' => [], 'normalized_payload' => $payload]);
}

test('moving is refused when a linked record is not editable by the actor', function (string $case, string $message) {
    $stranger = User::factory()->create();
    match ($case) {
        'import' => g7ImportRow($stranger, userAccount($stranger), ['tracked_item_id' => $this->source->id]),
        'account' => userTransaction($stranger, userAccount($stranger), ['tracked_item_id' => $this->source->id]),
        'owner' => g7Ledger($this, ['user_id' => $stranger->id]),
    };

    expect(g7PreviewError($this))->toContain($message);
})->with([
    'foreign import' => ['import', 'importazione collegata'],
    'foreign account' => ['account', 'conto non modificabile'],
    'foreign owner' => ['owner', 'Non hai i permessi'],
]);

test('the preview explains why linked data cannot be moved', function (string $case, string $message) {
    match ($case) {
        'not a counterparty' => (function (): void {
            g7Ledger($this);
            $this->target->update(['is_shared_expense_counterpart' => false]);
        })->call($this),
        'protected destination' => (function (): void {
            g7Ledger($this);
            CounterpartyRelation::factory()->create(['user_id' => $this->actor->id, 'counterparty_id' => $this->target->id]);
        })->call($this),
        'discordant import' => g7ImportRow($this->actor, $this->account, ['tracked_item_id' => $this->source->id, 'tracked_item_uuid' => $this->target->uuid]),
        'incompatible import' => (function (): void {
            g7Share($this, $this->account);
            g7ImportRow($this->actor, $this->account, ['tracked_item_id' => $this->source->id, 'account_id' => $this->account->id]);
        })->call($this),
        'payment' => (function (): void {
            $transaction = userTransaction($this->actor, $this->account, ['shared_expense_counterparty_id' => $this->source->id]);
            $relation = CounterpartyRelation::factory()->create(['user_id' => $this->actor->id]);
            DB::table('counterparty_payments')->insert(['uuid' => (string) Str::uuid(), 'relation_id' => $relation->id, 'direction' => 'sent', 'amount_minor' => 1, 'economic_date' => '2026-10-01', 'account_id' => $this->account->id, 'account_uuid' => $this->account->uuid, 'transaction_id' => $transaction->id, 'legacy_source_type' => 'legacy', 'legacy_source_identity' => '1', 'idempotency_key' => 'k', 'payload_hash' => str_repeat('a', 64)]);
        })->call($this),
        'occurrence' => (function (): void {
            $plan = RecurringEntry::create(['user_id' => $this->actor->id, 'account_id' => $this->account->id, 'title' => 'P', 'direction' => 'expense', 'currency' => 'EUR', 'entry_type' => 'recurring', 'status' => 'active', 'start_date' => '2026-10-01', 'recurrence_type' => 'monthly', 'expected_amount' => 100, 'tracked_item_id' => $this->source->id]);
            $occurrence = $plan->occurrences()->create(['sequence_number' => 1, 'expected_date' => '2026-10-01', 'expected_amount' => 100, 'status' => 'pending']);
            userTransaction($this->actor, $this->account, ['currency' => 'EUR', 'recurring_entry_occurrence_id' => $occurrence->id, 'shared_expense_counterparty_id' => $this->source->id]);
        })->call($this),
        'inconsistent history' => (function (): void {
            $plan = RecurringEntry::create(['user_id' => $this->actor->id, 'account_id' => $this->account->id, 'title' => 'P', 'direction' => 'expense', 'currency' => 'EUR', 'entry_type' => 'recurring', 'status' => 'active', 'start_date' => '2026-10-01', 'recurrence_type' => 'monthly', 'expected_amount' => 100, 'tracked_item_id' => $this->source->id]);
            $occurrence = $plan->occurrences()->create(['sequence_number' => 1, 'expected_date' => '2026-10-01', 'expected_amount' => 100, 'status' => 'pending']);
            userTransaction($this->actor, $this->account, ['currency' => 'USD', 'recurring_entry_occurrence_id' => $occurrence->id, 'shared_expense_counterparty_id' => $this->source->id]);
        })->call($this),
    };

    $transactions = DB::table('transactions')->orderBy('id')->get()->all();

    expect(g7Preview($this)['block_reason'])->toContain(__($message))
        ->and(DB::table('transactions')->orderBy('id')->get()->all())->toEqual($transactions);
})->with([
    'destination is not a counterparty' => ['not a counterparty', 'controparte personale abilitata'],
    'destination has a relationship' => ['protected destination', 'rapporto economico protetto'],
    'discordant import' => ['discordant import', 'riferimenti discordanti'],
    'incompatible import' => ['incompatible import', 'importazione in attesa'],
    'recorded counterparty payment' => ['payment', 'controparte economica originale'],
    'started occurrence' => ['occurrence', 'occorrenza già avviata'],
    'incompatible occurrence history' => ['inconsistent history', 'form_errors.the_historical_occurrence_components_have_incompatible_economic_identities_or_currencies_nothing_was'],
]);

test('recorded settlements are listed as protected links', function () {
    $transaction = userTransaction($this->actor, $this->account);
    SharedExpenseSettlement::create(['user_id' => $this->actor->id, 'counterparty_id' => $this->source->id, 'amount_cents' => 100, 'direction' => 'counterparty_to_me', 'settled_at' => '2026-10-01', 'transaction_id' => $transaction->id]);

    $preview = g7Preview($this);
    $protected = collect($preview['groups'])->firstWhere('key', 'protected');

    expect($protected['items'][0]['title'])->toBe('Regolazione registrata')
        ->and($preview['block_reason'])->toContain('regolazioni già registrate');
});

test('search terms follow chains of aliases to the final reference', function () {
    $middle = g7Item($this->actor, 'Intermedio');
    $identities = app(TrackedItemIdentityService::class);
    $identities->register($this->actor, $this->source, $middle);
    $identities->register($this->actor, $middle, $this->target);

    $terms = $identities->searchTermsFor(TrackedItem::query()->whereKey($this->target->id)->get());

    expect($terms[$this->target->id])->toContain('Origine', 'Intermedio');
});

test('corrupted alias graphs are reported instead of looping', function () {
    $stranger = User::factory()->create();
    $foreign = g7Item($stranger, 'Altrui');
    DB::unprepared('DROP TRIGGER tracked_item_alias_insert');
    $alias = fn (TrackedItem $from, TrackedItem $to) => DB::table('tracked_item_aliases')->insert(['uuid' => (string) Str::uuid(), 'source_tracked_item_id' => $from->id, 'canonical_tracked_item_id' => $to->id, 'created_by_user_id' => $this->actor->id, 'created_at' => now()]);
    $alias($this->source, $this->target);
    $alias($this->target, $this->source);
    $third = g7Item($this->actor, 'Terzo');
    $alias($third, $foreign);
    $identities = app(TrackedItemIdentityService::class);

    expect(fn () => $identities->presentation($this->source))->toThrow(ValidationException::class, __('form_errors.cycle_in_reference_identities'))
        ->and(fn () => $identities->canonicalFor($this->source))->toThrow(ValidationException::class, __('form_errors.a_cycle_was_detected_in_reference_identities'))
        ->and(fn () => $identities->presentation($third))->toThrow(ValidationException::class, __('form_errors.canonical_identity_unavailable_in_the_catalog'));
});

test('an alias is not recorded when the source moved catalog while waiting for the lock', function () {
    $this->mock(TrackedItemResolver::class)->shouldReceive('inCatalog')->andReturnUsing(function (int $owner, ?int $account, Closure $callback) {
        DB::table('tracked_items')->where('id', $this->source->id)->update(['account_id' => $this->account->id]);

        return $callback();
    });

    expect(fn () => app(TrackedItemIdentityService::class)->register($this->actor, $this->source, $this->target))
        ->toThrow(ValidationException::class, __('form_errors.the_reference_catalog_has_changed_try_the_operation_again'))
        ->and(TrackedItemAlias::count())->toBe(0);
});

test('a personal catalog account is left untouched', function () {
    $this->source->compatibleCategories()->attach($this->category);
    $transaction = userTransaction($this->actor, $this->account, ['tracked_item_id' => $this->source->id]);

    app(SharedAccountTrackedItemCatalogService::class)->ensureForAccount($this->account);

    expect($transaction->fresh()->tracked_item_id)->toBe($this->source->id)->and(TrackedItem::count())->toBe(2);
});

test('sharing an account moves only transactions whose reference can be mapped', function () {
    $this->source->compatibleCategories()->attach($this->category);
    $mapped = userTransaction($this->actor, $this->account, ['tracked_item_id' => $this->source->id, 'category_id' => $this->category->id]);
    $unmapped = userTransaction($this->actor, $this->account, ['tracked_item_id' => $this->target->id]);
    $existing = g7Item($this->actor, 'Condiviso', ['account_id' => $this->account->id]);
    $already = userTransaction($this->actor, $this->account, ['tracked_item_id' => $existing->id]);
    $dangling = userTransaction($this->actor, $this->account);
    DB::statement('PRAGMA defer_foreign_keys = ON');
    DB::table('transactions')->where('id', $dangling->id)->update(['tracked_item_id' => 999999]);
    g7Share($this, $this->account);

    app(SharedAccountTrackedItemCatalogService::class)->ensureForAccount($this->account);

    $shared = TrackedItem::query()->findOrFail($mapped->fresh()->tracked_item_id);
    expect($shared->account_id)->toBe($this->account->id)->and($shared->name)->toBe('Origine')
        ->and($unmapped->fresh()->tracked_item_id)->toBe($this->target->id)
        ->and($already->fresh()->tracked_item_id)->toBe($existing->id)
        ->and($dangling->fresh()->tracked_item_id)->toBe(999999);
});
