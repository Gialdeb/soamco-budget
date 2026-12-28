<?php

use App\Enums\AccountMembershipRoleEnum;
use App\Enums\AccountMembershipStatusEnum;
use App\Enums\TransactionKindEnum;
use App\Models\Account;
use App\Models\AccountMembership;
use App\Models\Category;
use App\Models\RecurringEntry;
use App\Models\Scope;
use App\Models\SharedExpenseLedgerEntry;
use App\Models\TrackedItem;
use App\Models\Transaction;
use App\Models\TransactionTemplate;
use App\Models\User;
use App\Models\UserYear;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->travelTo(now()->setDate(2026, 3, 15));
    $this->user = User::factory()->create(['email_verified_at' => now()]);
    UserYear::query()->create(['user_id' => $this->user->id, 'year' => 2026, 'is_closed' => false]);
    $this->account = userAccount($this->user, ['opening_balance' => 1000, 'current_balance' => 1000]);
    $this->category = g2TxCategory($this->user);
    $this->actingAs($this->user);
});

function g2TxCategory(User $user, array $attributes = []): Category
{
    return Category::query()->create([
        'user_id' => $user->id,
        'name' => 'Cat '.Str::random(8),
        'slug' => Str::lower(Str::random(12)),
        'direction_type' => 'expense',
        'group_type' => 'expense',
        'is_active' => true,
        'is_selectable' => true,
        ...$attributes,
    ]);
}

function g2TxPayload(Account $account, Category $category, array $overrides = []): array
{
    return [
        'transaction_day' => 10,
        'type_key' => 'expense',
        'account_uuid' => $account->uuid,
        'category_uuid' => $category->uuid,
        'amount' => 25,
        ...$overrides,
    ];
}

function g2StoreUrl(): string
{
    return route('transactions.store', ['year' => 2026, 'month' => 3]);
}

function g2UpdateUrl(Transaction $transaction): string
{
    return route('transactions.update', ['year' => 2026, 'month' => 3, 'transaction' => $transaction->uuid]);
}

it('derives the day from a transaction date and rejects an unparsable one', function () {
    $payload = g2TxPayload($this->account, $this->category, ['transaction_day' => null, 'transaction_date' => 'not-a-date']);
    $this->post(g2StoreUrl(), $payload)->assertSessionHasErrors('transaction_day');

    $this->post(g2StoreUrl(), [...$payload, 'transaction_date' => '2026-03-07'])->assertSessionHasNoErrors();

    expect(Transaction::query()->where('account_id', $this->account->id)->latest('id')->first()->transaction_date->day)->toBe(7);
});

it('rejects inconsistent categories', function (array $attributes, string $type, string $messageKey) {
    $category = g2TxCategory($this->user, $attributes);
    if ($messageKey === 'transactions.validation.select_leaf_category') {
        g2TxCategory($this->user, ['parent_id' => $category->id]);
    }

    $this->post(g2StoreUrl(), g2TxPayload($this->account, $category, ['type_key' => $type]))
        ->assertSessionHasErrors('category_uuid');

    expect(implode(' ', session('errors')->get('category_uuid')))->toContain(__($messageKey))
        ->and(Transaction::query()->count())->toBe(0);
})->with([
    'reserved transfer' => [['group_type' => 'transfer', 'direction_type' => 'transfer'], 'expense', 'transactions.validation.transfer_category_reserved'],
    'not selectable' => [['is_selectable' => false], 'expense', 'transactions.validation.select_leaf_category'],
    'other group' => [['group_type' => 'income', 'direction_type' => 'income'], 'expense', 'ui.the_selected_category_does_not_belong_to_the_chosen_type_4efc985f'],
]);

it('rejects unavailable scopes, references and accounts', function () {
    $foreignUser = User::factory()->create();
    $scope = Scope::query()->create(['user_id' => $foreignUser->id, 'name' => 'Altrui', 'is_active' => true]);
    $item = TrackedItem::query()->create(['user_id' => $foreignUser->id, 'name' => 'Altrui', 'slug' => 'altrui', 'is_active' => true]);

    $this->post(g2StoreUrl(), g2TxPayload($this->account, $this->category, ['scope_id' => $scope->id]))
        ->assertSessionHasErrors('scope_id');
    $this->post(g2StoreUrl(), g2TxPayload($this->account, $this->category, ['scope_uuid' => $scope->uuid]))
        ->assertSessionHasErrors('scope_uuid');
    $this->post(g2StoreUrl(), g2TxPayload($this->account, $this->category, ['tracked_item_uuid' => $item->uuid]))
        ->assertSessionHasErrors('tracked_item_uuid');
    $this->post(g2StoreUrl(), g2TxPayload($this->account, $this->category, ['tracked_item_id' => $item->id]))
        ->assertSessionHasErrors('tracked_item_id');
    $this->post(g2StoreUrl(), g2TxPayload($this->account, $this->category, ['account_uuid' => (string) Str::uuid()]))
        ->assertSessionHasErrors('account_uuid');

    expect(Transaction::query()->count())->toBe(0);
});

it('rejects invalid transfer destinations', function () {
    $foreign = userAccount(User::factory()->create());
    $payload = g2TxPayload($this->account, $this->category, ['type_key' => 'transfer']);

    foreach ([$foreign->uuid, (string) Str::uuid(), $this->account->uuid] as $destination) {
        $this->post(g2StoreUrl(), [...$payload, 'destination_account_uuid' => $destination])
            ->assertSessionHasErrors('destination_account_uuid');
    }

    expect(Transaction::query()->count())->toBe(0);
});

it('reports an inconsistent shared split', function () {
    $counterparty = TrackedItem::query()->create(['user_id' => $this->user->id, 'name' => 'Anna', 'slug' => 'anna', 'is_active' => true, 'is_shared_expense_counterpart' => true]);

    $this->post(g2StoreUrl(), g2TxPayload($this->account, $this->category, [
        'is_shared_expense' => true, 'shared_expense_counterparty_uuid' => $counterparty->uuid,
        'shared_expense_paid_by' => 'self', 'shared_expense_my_share' => '1', 'shared_expense_counterparty_share' => '1',
    ]))->assertSessionHasErrors(['shared_expense_my_share' => __('ui.shares_must_be_nonnegative_and_add_up_exactly_to_the_total_d7798047')]);

    // The split is not computed from a missing amount, so no derived error is stacked on top.
    $this->post(g2StoreUrl(), g2TxPayload($this->account, $this->category, ['amount' => null, 'is_shared_expense' => true, 'shared_expense_counterparty_uuid' => $counterparty->uuid, 'shared_expense_paid_by' => 'self', 'shared_expense_my_share' => '1', 'shared_expense_counterparty_share' => '1']))
        ->assertSessionHasErrors('amount');
    expect(session('errors')->get('amount'))->toHaveCount(1)
        ->and(session('errors')->has('shared_expense_my_share'))->toBeFalse();

    // A split error is reported together with the other advanced errors, not instead of them.
    $this->post(g2StoreUrl(), g2TxPayload($this->account, $this->category, ['category_uuid' => (string) Str::uuid(), 'is_shared_expense' => true, 'shared_expense_counterparty_uuid' => $counterparty->uuid, 'shared_expense_paid_by' => 'self', 'shared_expense_my_share' => '1', 'shared_expense_counterparty_share' => '1']))
        ->assertSessionHasErrors(['shared_expense_my_share', 'category_uuid']);

    expect(Transaction::query()->count())->toBe(0);
});

it('blocks turning an existing entry into a balance adjustment or a move of a shared ledger line', function () {
    $transaction = userTransaction($this->user, $this->account, ['category_id' => $this->category->id, 'transaction_date' => '2026-03-10']);
    $this->patch(g2UpdateUrl($transaction), g2TxPayload($this->account, $this->category, ['type_key' => 'balance_adjustment', 'desired_balance' => 10]))
        ->assertSessionHasErrors('type_key');

    $counterparty = TrackedItem::query()->create(['user_id' => $this->user->id, 'name' => 'Anna', 'slug' => 'anna', 'is_active' => true, 'is_shared_expense_counterpart' => true]);
    $entry = SharedExpenseLedgerEntry::query()->create(['user_id' => $this->user->id, 'counterparty_id' => $counterparty->id, 'entry_date' => '2026-03-10', 'title' => 'x', 'currency' => 'EUR', 'total_cents' => 100, 'paid_by' => 'counterparty', 'my_share_cents' => 50, 'counterparty_share_cents' => 50, 'status' => 'recorded']);
    $this->patch(route('transactions.shared-ledger.update', ['year' => 2026, 'month' => 3, 'ledger' => $entry->uuid]), g2TxPayload($this->account, $this->category, ['type_key' => 'move', 'target_month' => 4]))
        ->assertSessionHasErrors(['type_key' => __('transactions.validation.move_unavailable')]);

    expect($transaction->fresh()->kind)->toBe(TransactionKindEnum::MANUAL);
});

it('decides move eligibility from the direction when an entry has no category', function () {
    $transaction = userTransaction($this->user, $this->account, ['transaction_date' => '2026-03-10', 'direction' => 'income']);

    $this->patch(g2UpdateUrl($transaction), ['type_key' => 'move', 'transaction_date' => '2026-04-02'])
        ->assertSessionHasNoErrors();

    expect($transaction->fresh()->transaction_date->toDateString())->toBe('2026-04-02');
});

it('refuses to edit system generated entries', function (TransactionKindEnum $kind, string $messageKey) {
    $transaction = userTransaction($this->user, $this->account, ['category_id' => $this->category->id, 'transaction_date' => '2026-03-10', 'kind' => $kind]);

    $this->patch(g2UpdateUrl($transaction), g2TxPayload($this->account, $this->category))
        ->assertSessionHasErrors(['transaction' => __($messageKey)]);

    expect($transaction->fresh()->amount)->toBe('100.00');
})->with([
    [TransactionKindEnum::OPENING_BALANCE, 'transactions.opening_balance.mutation_locked'],
    [TransactionKindEnum::BALANCE_ADJUSTMENT, 'transactions.validation.balance_adjustment_update_blocked'],
]);

it('only allows non structural changes to a verified recurring payment', function () {
    $entry = RecurringEntry::query()->create(['user_id' => $this->user->id, 'account_id' => $this->account->id, 'title' => 'Affitto', 'direction' => 'expense', 'currency' => 'EUR', 'entry_type' => 'recurring', 'status' => 'active', 'is_active' => true, 'start_date' => '2026-03-01', 'recurrence_type' => 'monthly', 'recurrence_interval' => 1, 'expected_amount' => 100]);
    $occurrence = $entry->occurrences()->create(['sequence_number' => 1, 'expected_date' => '2026-03-10', 'due_date' => '2026-03-10', 'expected_amount' => 100, 'status' => 'pending']);
    $transaction = userTransaction($this->user, $this->account, ['category_id' => $this->category->id, 'transaction_date' => '2026-03-10', 'recurring_entry_occurrence_id' => $occurrence->id, 'payment_verification_started_at' => now()]);

    $this->patch(g2UpdateUrl($transaction), g2TxPayload($this->account, g2TxCategory($this->user)))
        ->assertSessionHasErrors(['transaction' => __('transactions.validation.recurring_transaction_update_from_plan')]);

    expect($transaction->fresh()->category_id)->toBe($this->category->id);
});

it('guards refunds, refund undo and the visible month', function () {
    $transaction = userTransaction($this->user, $this->account, ['category_id' => $this->category->id, 'transaction_date' => '2026-03-10']);
    $transfer = userTransaction($this->user, $this->account, ['transaction_date' => '2026-03-10', 'is_transfer' => true]);
    $url = ['year' => 2026, 'month' => 3, 'transaction' => $transaction->uuid];

    $this->post(route('transactions.refund', [...$url, 'transaction' => $transfer->uuid]))
        ->assertSessionHasErrors(['transaction' => __('transactions.validation.refund_blocked')]);
    $this->delete(route('transactions.undo-refund', $url))
        ->assertSessionHasErrors(['transaction' => __('transactions.validation.undo_refund_blocked')]);
    $this->delete(route('transactions.destroy', [...$url, 'month' => 4]))
        ->assertSessionHasErrors(['transaction' => __('transactions.validation.transaction_outside_visible_month')]);
    $this->post(route('transactions.refund', $url))->assertSessionHasNoErrors();
    $this->post(route('transactions.refund', $url))
        ->assertSessionHasErrors(['transaction' => __('transactions.validation.refund_already_created')]);

    expect(Transaction::query()->where('refunded_transaction_id', $transaction->id)->count())->toBe(1)
        ->and($transaction->fresh())->not->toBeNull();
});

it('rejects previews and reference options for accounts or categories the user cannot use', function () {
    $owner = User::factory()->create();
    $shared = userAccount($owner);
    AccountMembership::query()->create([
        'account_id' => $shared->id, 'user_id' => $this->user->id, 'role' => AccountMembershipRoleEnum::VIEWER,
        'status' => AccountMembershipStatusEnum::ACTIVE, 'granted_by_user_id' => $owner->id, 'joined_at' => now(),
    ]);
    $route = ['year' => 2026, 'month' => 3];
    $exchange = route('transactions.exchange-preview', $route);
    $balance = route('transactions.balance-adjustment-preview', $route);

    $this->postJson($exchange, ['account_uuid' => $shared->uuid, 'amount' => 5, 'transaction_date' => '2026-03-03'])
        ->assertUnprocessable()->assertJsonValidationErrors('account_uuid');
    $this->postJson($exchange, ['account_uuid' => $this->account->uuid, 'amount' => 5, 'transaction_date' => 'garbage'])
        ->assertUnprocessable()->assertJsonValidationErrors('transaction_day');
    $this->postJson($exchange, ['account_uuid' => $this->account->uuid, 'amount' => 5, 'transaction_day' => 99])
        ->assertUnprocessable();
    $this->postJson($exchange, ['account_uuid' => $this->account->uuid, 'amount' => 5, 'transaction_date' => '2026-03-03'])
        ->assertOk()->assertJsonPath('amount_raw', 5);

    $this->postJson($balance, ['account_uuid' => $this->account->uuid, 'desired_balance' => 900, 'transaction_date' => '2026-03-03'])
        ->assertOk()->assertJsonPath('transaction_date', '2026-03-03');
    $this->postJson($balance, ['account_uuid' => $this->account->uuid, 'account_id' => $this->account->id, 'desired_balance' => 900, 'transaction_date' => 'garbage'])
        ->assertUnprocessable()->assertJsonValidationErrors('transaction_day');
    $this->postJson($balance, ['account_uuid' => (string) Str::uuid(), 'desired_balance' => 900, 'transaction_day' => 3])
        ->assertUnprocessable()->assertJsonValidationErrors('account_uuid');
    $this->postJson($balance, ['account_uuid' => $shared->uuid, 'desired_balance' => 900, 'transaction_day' => 3])
        ->assertUnprocessable()->assertJsonValidationErrors('account_uuid');

    $this->postJson(route('transactions.tracked-items.store'), [
        'name' => 'Nuovo', 'account_uuid' => $this->account->uuid, 'category_uuid' => (string) Str::uuid(), 'type_key' => 'expense',
    ])->assertUnprocessable()->assertJsonValidationErrors('category_uuid');
});

it('does not require a missing shared counterparty from a template used as a plain expense', function () {
    $template = TransactionTemplate::factory()->create([
        'user_id' => $this->user->id, 'account_id' => null, 'category_id' => null, 'tracked_item_id' => null, 'shared_counterparty_id' => null,
        'reference_snapshots' => ['shared_counterparty' => 'Persona rimossa'], 'is_active' => true,
    ]);

    $this->post(g2StoreUrl(), g2TxPayload($this->account, $this->category, ['transaction_template_uuid' => $template->uuid]))
        ->assertSessionHasNoErrors();

    expect($template->fresh()->usage_count)->toBe(1);
});

it('checks reference compatibility of a template without an account', function () {
    $item = TrackedItem::query()->create(['user_id' => $this->user->id, 'name' => 'Auto', 'slug' => 'auto', 'is_active' => true]);
    $item->compatibleCategories()->sync([g2TxCategory($this->user)->id]);

    $this->post(route('transaction-templates.store'), [
        'name' => 'Pieno', 'icon' => 'car', 'color' => 'sky', 'shared_payer' => 'self', 'my_share_basis_points' => 5000, 'direction' => 'expense', 'category_uuid' => $this->category->uuid, 'tracked_item_uuid' => $item->uuid,
        'shared_enabled' => false, 'shared_split_mode' => 'equal', 'is_active' => true,
    ])->assertSessionHasErrors(['tracked_item_uuid' => __('ui.the_reference_is_incompatible_with_the_selected_category_570a75ad')]);

    expect(TransactionTemplate::query()->count())->toBe(0);
});

it('reports a transfer towards an account shared read only', function () {
    $owner = User::factory()->create();
    $shared = userAccount($owner);
    AccountMembership::query()->create([
        'account_id' => $shared->id, 'user_id' => $this->user->id, 'role' => AccountMembershipRoleEnum::VIEWER,
        'status' => AccountMembershipStatusEnum::ACTIVE, 'granted_by_user_id' => $owner->id, 'joined_at' => now(),
    ]);

    $this->post(g2StoreUrl(), g2TxPayload($this->account, $this->category, ['type_key' => 'transfer', 'destination_account_id' => $shared->id]))
        ->assertSessionHasErrors(['destination_account_id' => __('transactions.validation.account_read_only')]);
});

it('does not run account checks on a balance preview whose target balance is invalid', function () {
    $this->postJson(route('transactions.balance-adjustment-preview', ['year' => 2026, 'month' => 3]), [
        'account_uuid' => $this->account->uuid, 'desired_balance' => 'abc', 'transaction_day' => 3,
    ])->assertUnprocessable()->assertOnlyJsonValidationErrors('desired_balance');
});

it('never turns an unreadable target balance into an adjustment to zero', function () {
    $this->post(g2StoreUrl(), g2TxPayload($this->account, $this->category, ['type_key' => 'balance_adjustment', 'desired_balance' => '12,5x', 'amount' => null]))
        ->assertSessionHasErrors('desired_balance');

    expect(Transaction::query()->count())->toBe(0)
        ->and((float) $this->account->fresh()->current_balance)->toBe(1000.0);
});

it('always files a transaction in the displayed month, whatever date is sent', function () {
    $payload = g2TxPayload($this->account, $this->category, ['transaction_day' => null, 'transaction_date' => '2026-04-07']);

    $this->post(g2StoreUrl(), $payload)->assertSessionHasNoErrors();

    expect(Transaction::query()->where('account_id', $this->account->id)->latest('id')->first()->transaction_date->toDateString())->toBe('2026-03-07');
});
