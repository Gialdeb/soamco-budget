<?php

use App\Models\AccountMembership;
use App\Models\TrackedItem;
use App\Models\User;
use App\Services\TrackedItems\MoveTrackedItemMovementsService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    config(['counterparty_ledger.shadow_shared_enabled' => false, 'counterparty_ledger.shadow_manual_enabled' => false]);
    $this->actor = User::factory()->create();
    $this->account = createTestAccount($this->actor);
    $this->source = g7Reference($this->actor, 'Origine');
    $this->target = g7Reference($this->actor, 'Destinazione');
    $this->service = app(MoveTrackedItemMovementsService::class);
});

function g7Reference(User $user, string $name, array $attributes = []): TrackedItem
{
    return TrackedItem::create(['user_id' => $user->id, 'name' => $name, 'slug' => Str::slug($name).'-'.Str::random(4), 'is_active' => true, ...$attributes]);
}

function g7MoveError(Closure $action): ?string
{
    try {
        $action();
    } catch (ValidationException $exception) {
        return $exception->errors()['movements'][0];
    }

    return null;
}

function g7Move(object $test): object
{
    $preview = $test->service->preview($test->actor, $test->source->uuid, $test->target->uuid);
    $test->service->confirm($test->actor, $test->source->uuid, $test->target->uuid, $preview['preview_token']);

    return DB::table('tracked_item_transaction_moves')->orderByDesc('id')->first();
}

/** A pre-registry move: the transaction already points at the destination. */
function g7LegacyMove(object $test, int $transactionId, array $move = []): string
{
    DB::table('transactions')->where('id', $transactionId)->update(['tracked_item_id' => $test->target->id]);
    $row = DB::table('transactions')->where('id', $transactionId)->first();
    $attributes = (array) $row;
    ksort($attributes);
    $id = DB::table('tracked_item_transaction_moves')->insertGetId(['uuid' => $uuid = (string) Str::uuid(), 'catalog_user_id' => $test->actor->id, 'catalog_account_id' => null, 'source_id' => $test->source->id, 'source_uuid' => $test->source->uuid, 'source_name' => 'Origine', 'destination_id' => $test->target->id, 'destination_uuid' => $test->target->uuid, 'destination_name' => 'Destinazione', 'actor_id' => $test->actor->id, 'actor_name' => 'Autore', 'transaction_count' => 1, 'created_at' => now(), 'expires_at' => now()->addDays(30), ...$move]);
    DB::table('tracked_item_transaction_move_entries')->insert(['uuid' => (string) Str::uuid(), 'move_id' => $id, 'transaction_id' => $row->id, 'transaction_uuid' => $row->uuid, 'previous_tracked_item_id' => $test->source->id, 'applied_tracked_item_id' => $test->target->id, 'after_fingerprint' => hash('sha256', json_encode($attributes, JSON_THROW_ON_ERROR))]);

    return $uuid;
}

test('option paths never cross into a parent from another catalog', function () {
    $foreignParent = g7Reference($this->actor, 'Condiviso', ['account_id' => $this->account->id]);
    $child = g7Reference($this->actor, 'Figlio', ['parent_id' => $foreignParent->id]);

    $option = collect($this->service->options($this->actor))->firstWhere('value', $child->uuid);

    expect($option['full_path'])->toStartWith('Figlio · ');
});

test('confirming without any linked record is refused', function () {
    $preview = $this->service->preview($this->actor, $this->source->uuid, $this->target->uuid);

    expect(g7MoveError(fn () => $this->service->confirm($this->actor, $this->source->uuid, $this->target->uuid, $preview['preview_token'])))->toBe('Non ci sono collegamenti da spostare.')
        ->and(DB::table('tracked_item_transaction_moves')->count())->toBe(0);
});

test('a database without the registry blocks moves and hides history', function () {
    Schema::drop('tracked_item_move_records');

    expect($this->service->preview($this->actor, $this->source->uuid, $this->target->uuid)['block_reason'])->toContain('registro')
        ->and(g7MoveError(fn () => $this->service->confirm($this->actor, $this->source->uuid, $this->target->uuid, 'x')))->toContain('registro');

    Schema::drop('tracked_item_transaction_move_entries');

    expect(g7MoveError(fn () => $this->service->confirm($this->actor, $this->source->uuid, $this->target->uuid, 'x')))->toContain('non è ancora disponibile')
        ->and($this->service->history($this->actor))->toMatchArray(['data' => [], 'has_restorable' => false])
        ->and($this->service->history($this->actor)['unavailable_reason'])->toContain('Lo storico');
});

test('tampered registries block restoring without changing the records', function (string $case, string $message) {
    $transaction = userTransaction($this->actor, $this->account, ['tracked_item_id' => $this->source->id]);
    $move = g7Move($this);
    match ($case) {
        'catalog' => TrackedItem::query()->whereKey([$this->source->id, $this->target->id])->update(['account_id' => $this->account->id]),
        'incomplete' => DB::table('tracked_item_move_records')->delete(),
        'type' => DB::table('tracked_item_move_records')->update(['entity_type' => 'users']),
        'later' => (function () use ($transaction, $move): void {
            $later = (array) $move;
            unset($later['id']);
            $id = DB::table('tracked_item_transaction_moves')->insertGetId([...$later, 'uuid' => (string) Str::uuid()]);
            DB::table('tracked_item_transaction_move_entries')->insert(['uuid' => (string) Str::uuid(), 'move_id' => $id, 'transaction_id' => $transaction->id, 'transaction_uuid' => $transaction->uuid, 'previous_tracked_item_id' => $this->source->id, 'applied_tracked_item_id' => $this->target->id, 'after_fingerprint' => str_repeat('a', 64)]);
        })(),
        'fields' => DB::table('tracked_item_move_records')->update(['before_values' => json_encode(['amount' => 1])]),
        'raced' => DB::unprepared('CREATE TRIGGER g7_ignore BEFORE UPDATE ON transactions BEGIN SELECT RAISE(IGNORE); END'),
    };

    expect(g7MoveError(fn () => $this->service->restore($this->actor, $move->uuid)))->toContain($message)
        ->and($transaction->fresh()->tracked_item_id)->toBe($this->target->id)
        ->and((float) $transaction->fresh()->amount)->toBe(100.0);
})->with([
    'references moved to another catalog' => ['catalog', 'Il catalogo'],
    'missing records' => ['incomplete', 'incompleto'],
    'unsupported entity' => ['type', 'non supportato'],
    'later movement' => ['later', 'spostamento successivo'],
    'disallowed fields' => ['fields', 'non supportati'],
    'concurrent change' => ['raced', 'Nessuna modifica'],
]);

test('legacy operations are restored only while every transaction is still intact', function (string $case, string $message) {
    $transaction = userTransaction($this->actor, $this->account);
    if ($case === 'deleted') {
        $transaction->delete();
    }
    $uuid = g7LegacyMove($this, $transaction->id, $case === 'count' ? ['transaction_count' => 2] : []);
    match ($case) {
        'edited' => DB::table('transactions')->where('id', $transaction->id)->update(['amount' => 1]),
        'later' => DB::table('tracked_item_transaction_move_entries')->insert(['uuid' => (string) Str::uuid(), 'move_id' => DB::table('tracked_item_transaction_moves')->insertGetId([...collect((array) DB::table('tracked_item_transaction_moves')->first())->except(['id'])->all(), 'uuid' => (string) Str::uuid()]), 'transaction_id' => $transaction->id, 'transaction_uuid' => $transaction->uuid, 'previous_tracked_item_id' => $this->source->id, 'applied_tracked_item_id' => $this->target->id, 'after_fingerprint' => str_repeat('a', 64)]),
        'shared' => AccountMembership::create(['account_id' => $this->account->id, 'user_id' => User::factory()->create()->id, 'role' => 'editor', 'status' => 'active', 'source' => 'direct', 'granted_by_user_id' => $this->actor->id, 'joined_at' => now()]),
        'raced' => DB::unprepared('CREATE TRIGGER g7_ignore BEFORE UPDATE ON transactions BEGIN SELECT RAISE(IGNORE); END'),
        default => null,
    };

    expect(g7MoveError(fn () => $this->service->restore($this->actor, $uuid)))->toContain($message)
        ->and(DB::table('transactions')->where('id', $transaction->id)->value('tracked_item_id'))->toBe($this->target->id);
})->with([
    'missing entry' => ['count', 'non è più disponibile'],
    'edited transaction' => ['edited', 'modificata'],
    'later movement' => ['later', 'spostamento successivo'],
    'deleted transaction' => ['deleted', 'non è più disponibile o modificabile'],
    'incompatible account' => ['shared', 'non è compatibile'],
    'concurrent change' => ['raced', 'Nessuna modifica'],
]);
