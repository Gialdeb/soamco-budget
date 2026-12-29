<?php

use App\Enums\AccountMembershipStatusEnum;
use App\Models\AccountMembership;
use App\Models\CounterpartyRelation;
use App\Models\CreditDebtItem;
use App\Models\SharedExpenseLedgerEntry;
use App\Models\TrackedItem;
use App\Models\User;

beforeEach(function () {
    $this->travelTo(now()->setDate(2026, 6, 15));
    config(['features.credits_debts.enabled' => true]);
});

it('lists, pays and deletes a credit with the web rules', function () {
    $user = User::factory()->create(['base_currency_code' => 'EUR']);
    $headers = managerHeaders($user);
    $user->years()->create(['year' => 2026]);
    $account = createTestAccount($user, ['opening_balance' => 1000]);
    $item = CreditDebtItem::factory()->forAccount($account)->create(['type' => 'credit', 'total_amount' => '100.00', 'due_date' => '2026-06-20']);

    $this->getJson(route('api.v1.credits-debts.index'), $headers)
        ->assertSuccessful()
        ->assertJsonPath('items.0.uuid', $item->uuid)
        ->assertJsonStructure(['summary' => ['current_month_credits_total'], 'options' => ['accounts', 'categories', 'references', 'counterparties'], 'counterpartyBalances', 'commonRelations']);

    $this->getJson(route('api.v1.credits-debts.show', $item), $headers)->assertSuccessful()->assertJsonPath('data.uuid', $item->uuid);
    $this->postJson(route('api.v1.credits-debts.store'), [], $headers)->assertJsonValidationErrors(['type', 'total_amount']);
    $this->deleteJson(route('api.v1.credits-debts.destroy', $item), [], $headers)->assertNoContent();

    config(['features.credits_debts.enabled' => false]);
    $this->getJson(route('api.v1.credits-debts.index'), $headers)->assertNotFound();
});

it('invites a member who accepts, sees the account and leaves it', function () {
    $owner = User::factory()->create();
    $member = User::factory()->create();
    $ownerHeaders = managerHeaders($owner);
    $memberHeaders = managerHeaders($member);
    $account = createTestAccount($owner, ['opening_balance' => 1000]);

    $invite = $this->postJson(route('api.v1.sharing.accounts.invitations.store', $account->uuid), ['email' => $member->email, 'role' => 'viewer'], $ownerHeaders)
        ->assertCreated();
    $this->getJson(route('api.v1.sharing.accounts.invitations', $account->uuid), $ownerHeaders)->assertSuccessful()->assertJsonCount(1, 'data');

    app('auth')->forgetGuards();
    $this->postJson(route('api.v1.sharing.account-invitations.accept', $invite->json('data.uuid')), ['token' => $invite->json('meta.plain_token')], $memberHeaders)
        ->assertSuccessful();
    $membership = AccountMembership::query()->where('account_id', $account->id)->where('user_id', $member->id)->sole();

    $this->getJson(route('api.v1.sharing.accounts.members', $account->uuid), $memberHeaders)->assertForbidden();
    $this->getJson(route('api.v1.shared-categories.index'), $memberHeaders)->assertSuccessful()
        ->assertJsonPath('sharedCategories.accounts.0.uuid', $account->uuid);
    $this->postJson(route('api.v1.sharing.account-memberships.leave', $membership), [], $memberHeaders)->assertSuccessful();
    expect($membership->refresh()->status)->toBe(AccountMembershipStatusEnum::LEFT);
});

it('records shared expense repayments and reads counterparties', function () {
    $user = User::factory()->create(['base_currency_code' => 'EUR']);
    $headers = managerHeaders($user);
    $strangerHeaders = managerHeaders(User::factory()->create());
    $user->years()->create(['year' => 2026]);
    createTestAccount($user, ['opening_balance' => 1000]);

    $uuid = $this->postJson(route('api.v1.shared-expenses.counterparties.store'), ['name' => 'Emanuela'], $headers)
        ->assertCreated()->json('uuid');
    expect(TrackedItem::query()->where('uuid', $uuid)->exists())->toBeTrue();

    $this->getJson(route('api.v1.shared-expenses.index', ['year' => 2026, 'month' => 6]), $headers)
        ->assertSuccessful()
        ->assertJsonPath('counterparties.0.uuid', $uuid)
        ->assertJsonStructure(['entries', 'balances', 'settlementOptions' => ['accounts', 'categories']]);

    $this->postJson(route('api.v1.shared-expenses.settlements.store', $uuid), [], $headers)->assertJsonValidationErrors(['amount', 'account_uuid']);

    app('auth')->forgetGuards();
    $this->postJson(route('api.v1.shared-expenses.settlements.store', $uuid), ['amount' => '10', 'settled_at' => '2026-06-10', 'account_uuid' => $uuid], $strangerHeaders)
        ->assertNotFound();
});

it('settles a counterparty balance through the unified ledger', function () {
    config(['counterparty_ledger.public_enabled' => true]);
    $user = User::factory()->create(['base_currency_code' => 'EUR']);
    $headers = managerHeaders($user);
    $account = createTestAccount($user, ['opening_balance' => 1000, 'current_balance' => 1000]);
    $party = TrackedItem::query()->create(['user_id' => $user->id, 'name' => 'Emanuela', 'slug' => 'emanuela', 'is_active' => true, 'is_shared_expense_counterpart' => true]);
    SharedExpenseLedgerEntry::query()->create([
        'user_id' => $user->id, 'counterparty_id' => $party->id, 'entry_date' => '2026-06-01', 'title' => 'Cena', 'currency' => 'EUR',
        'total_cents' => 10000, 'my_share_cents' => 5000, 'counterparty_share_cents' => 5000, 'paid_by' => 'self', 'status' => 'recorded',
    ]);

    $location = $this->postJson(route('api.v1.shared-expenses.payments.prepare', $party->uuid), [], $headers)
        ->assertSuccessful()->json('location');
    $relation = CounterpartyRelation::query()->where('user_id', $user->id)->sole();
    expect($location)->toEndWith('/counterparties/'.$relation->uuid);

    $this->getJson(route('api.v1.counterparties.show', $relation), $headers)
        ->assertSuccessful()->assertJsonPath('relation.balance_minor', '5000');
    $this->postJson(route('api.v1.counterparties.payments.store', $relation), [
        'operation_key' => 'mobile-1', 'amount' => '50.00', 'date' => '2026-06-10', 'account_uuid' => $account->uuid,
        'direction' => 'received', 'scope' => 'all', 'allow_unallocated' => false,
    ], $headers)->assertSuccessful();
    $this->getJson(route('api.v1.counterparties.show', $relation), $headers)->assertJsonPath('relation.balance_minor', '0');
});
