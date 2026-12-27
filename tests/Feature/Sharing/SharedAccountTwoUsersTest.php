<?php

use App\Enums\AccountMembershipRoleEnum;
use App\Enums\AccountMembershipStatusEnum;
use App\Enums\CategoryDirectionTypeEnum;
use App\Enums\CategoryGroupTypeEnum;
use App\Models\Account;
use App\Models\AccountMembership;
use App\Models\Category;
use App\Models\Transaction;
use App\Models\User;
use App\Models\UserSetting;
use App\Models\UserYear;
use App\Services\Accounts\AccessibleAccountsQuery;
use Database\Seeders\CommunicationCategorySeeder;
use Database\Seeders\CommunicationTemplateSeeder;
use Database\Seeders\NotificationTopicSeeder;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->seed(NotificationTopicSeeder::class);
    $this->seed(CommunicationTemplateSeeder::class);
    $this->seed(CommunicationCategorySeeder::class);

    $this->owner = sharedPairUser();
    $this->member = sharedPairUser();
    $this->account = sharedPairAccount($this->owner, 'Conto famiglia');

    $this->category = Category::query()->create([
        'user_id' => $this->owner->id,
        'name' => 'Spese casa',
        'slug' => 'spese-casa',
        'direction_type' => CategoryDirectionTypeEnum::EXPENSE->value,
        'group_type' => CategoryGroupTypeEnum::EXPENSE->value,
        'is_active' => true,
        'is_selectable' => true,
    ]);
});

function sharedPairUser(): User
{
    $user = User::factory()->create();

    UserYear::query()->create(['user_id' => $user->id, 'year' => 2025, 'is_closed' => false]);
    UserSetting::query()->updateOrCreate(
        ['user_id' => $user->id],
        ['active_year' => 2025, 'base_currency' => 'EUR'],
    );

    return $user;
}

function sharedPairAccount(User $user, string $name): Account
{
    return createTestAccount($user, [
        'name' => $name,
        'opening_balance' => 1000,
        'current_balance' => 1000,
        'opening_balance_date' => '2025-01-01',
    ]);
}

/** Shares the account through the real endpoints: owner invites, invitee accepts. */
function shareThroughInvitation(object $test, AccountMembershipRoleEnum $role): AccountMembership
{
    $invite = $test->actingAs($test->owner)
        ->postJson(route('sharing.accounts.invitations.store', $test->account), [
            'email' => $test->member->email,
            'role' => $role->value,
        ])
        ->assertCreated();

    $test->actingAs($test->member)
        ->postJson(route('sharing.account-invitations.accept', $invite->json('data.uuid')), [
            'token' => $invite->json('meta.plain_token'),
        ])
        ->assertOk();

    return AccountMembership::query()
        ->where('account_id', $test->account->id)
        ->where('user_id', $test->member->id)
        ->sole();
}

function writeSharedExpense(object $test, User $actor, Account $account, string $description, ?Category $category = null)
{
    $category ??= Category::query()->where('account_id', $account->id)->where('name', 'Spese casa')->first()
        ?? $test->category;

    return $test->actingAs($actor)->post(route('transactions.store', ['year' => 2025, 'month' => 3]), [
        'transaction_day' => 10,
        'type_key' => CategoryGroupTypeEnum::EXPENSE->value,
        'account_uuid' => $account->uuid,
        'category_uuid' => $category->uuid,
        'amount' => 25,
        'description' => $description,
    ]);
}

function deleteSharedExpense(object $test, User $actor, Transaction $transaction)
{
    return $test->actingAs($actor)->delete(route('transactions.destroy', [
        'year' => 2025,
        'month' => 3,
        'transaction' => $transaction->uuid,
    ]));
}

/** @return array<int, string> */
function visibleDescriptions(object $test, User $actor): array
{
    $descriptions = [];

    $test->actingAs($actor)
        ->get(route('transactions.show', ['year' => 2025, 'month' => 3]))
        ->assertSuccessful()
        ->assertInertia(function (Assert $page) use (&$descriptions) {
            $descriptions = collect($page->toArray()['props']['monthlySheet']['transactions'])
                ->pluck('description')
                ->sort()
                ->values()
                ->all();
        });

    return $descriptions;
}

function searchTotal(object $test, User $actor, string $term): int
{
    return $test->actingAs($actor)
        ->getJson(route('entry-search.index', [
            'q' => $term,
            'across_months' => 1,
            'current_year' => 2025,
            'current_month' => 3,
        ]))
        ->assertSuccessful()
        ->json('total_results');
}

function expectNoAccess(object $test): void
{
    expect(app(AccessibleAccountsQuery::class)->ids($test->member))->not->toContain($test->account->id)
        ->and(visibleDescriptions($test, $test->member))->toBe([])
        ->and(searchTotal($test, $test->member, 'Spesa'))->toBe(0);

    writeSharedExpense($test, $test->member, $test->account, 'Spesa senza accesso')
        ->assertSessionHasErrors('account_uuid');

    $transaction = Transaction::query()->where('description', 'Spesa del membro')->sole();
    deleteSharedExpense($test, $test->member, $transaction)->assertNotFound();

    expect(Transaction::query()->where('account_id', $test->account->id)->count())->toBe(2);
}

test('both users see each others movements and access follows revoke and restore', function () {
    writeSharedExpense($this, $this->owner, $this->account, 'Spesa del titolare')->assertSessionHasNoErrors();

    $membership = shareThroughInvitation($this, AccountMembershipRoleEnum::EDITOR);

    writeSharedExpense($this, $this->member, $this->account, 'Spesa del membro')->assertSessionHasNoErrors();

    $both = ['Spesa del membro', 'Spesa del titolare'];
    expect(visibleDescriptions($this, $this->owner))->toBe($both)
        ->and(visibleDescriptions($this, $this->member))->toBe($both)
        ->and(searchTotal($this, $this->member, 'Spesa'))->toBe(2);

    $this->actingAs($this->owner)
        ->postJson(route('sharing.account-memberships.revoke', $membership))
        ->assertOk();

    expectNoAccess($this);
    expect(visibleDescriptions($this, $this->owner))->toBe($both);

    $this->actingAs($this->owner)
        ->postJson(route('sharing.account-memberships.restore', $membership))
        ->assertOk();

    expect(visibleDescriptions($this, $this->member))->toBe($both);
    writeSharedExpense($this, $this->member, $this->account, 'Spesa dopo ripristino')->assertSessionHasNoErrors();
});

test('a member who leaves loses access while the owner keeps every movement', function () {
    writeSharedExpense($this, $this->owner, $this->account, 'Spesa del titolare')->assertSessionHasNoErrors();
    $membership = shareThroughInvitation($this, AccountMembershipRoleEnum::EDITOR);
    writeSharedExpense($this, $this->member, $this->account, 'Spesa del membro')->assertSessionHasNoErrors();

    $this->actingAs($this->member)
        ->postJson(route('sharing.account-memberships.leave', $membership))
        ->assertOk()
        ->assertJsonPath('data.status', AccountMembershipStatusEnum::LEFT->value);

    expectNoAccess($this);
    expect(visibleDescriptions($this, $this->owner))->toBe(['Spesa del membro', 'Spesa del titolare']);
});

test('changing the role takes effect immediately on writes but not on reads', function () {
    writeSharedExpense($this, $this->owner, $this->account, 'Spesa del titolare')->assertSessionHasNoErrors();
    $membership = shareThroughInvitation($this, AccountMembershipRoleEnum::EDITOR);
    writeSharedExpense($this, $this->member, $this->account, 'Spesa del membro')->assertSessionHasNoErrors();
    $own = Transaction::query()->where('description', 'Spesa del membro')->sole();

    $this->actingAs($this->owner)
        ->patchJson(route('sharing.account-memberships.update-role', $membership), [
            'role' => AccountMembershipRoleEnum::VIEWER->value,
        ])
        ->assertOk();

    expect(visibleDescriptions($this, $this->member))->toBe(['Spesa del membro', 'Spesa del titolare']);
    writeSharedExpense($this, $this->member, $this->account, 'Spesa da viewer')
        ->assertSessionHasErrors('account_uuid');
    deleteSharedExpense($this, $this->member, $own)->assertSessionHasErrors('transaction');
    $this->assertNotSoftDeleted($own);

    $this->actingAs($this->owner)
        ->patchJson(route('sharing.account-memberships.update-role', $membership), [
            'role' => AccountMembershipRoleEnum::EDITOR->value,
        ])
        ->assertOk();

    deleteSharedExpense($this, $this->member, $own)->assertSessionHasNoErrors();
    expect(visibleDescriptions($this, $this->owner))->toBe(['Spesa del titolare']);
});

test('sharing one account exposes nothing else of either user', function () {
    $ownerPrivate = sharedPairAccount($this->owner, 'Privato titolare');
    $memberPrivate = sharedPairAccount($this->member, 'Privato membro');
    $memberCategory = Category::query()->create([
        ...$this->category->only(['name', 'direction_type', 'group_type', 'is_active', 'is_selectable']),
        'user_id' => $this->member->id,
        'slug' => 'spese-membro',
    ]);

    writeSharedExpense($this, $this->owner, $ownerPrivate, 'Spesa privata titolare')->assertSessionHasNoErrors();
    writeSharedExpense($this, $this->member, $memberPrivate, 'Spesa privata membro', $memberCategory)
        ->assertSessionHasNoErrors();

    shareThroughInvitation($this, AccountMembershipRoleEnum::EDITOR);

    expect(visibleDescriptions($this, $this->owner))->toBe(['Spesa privata titolare'])
        ->and(visibleDescriptions($this, $this->member))->toBe(['Spesa privata membro'])
        ->and(searchTotal($this, $this->owner, 'privata membro'))->toBe(0)
        ->and(searchTotal($this, $this->member, 'privata titolare'))->toBe(0);

    writeSharedExpense($this, $this->member, $ownerPrivate, 'Intrusione')
        ->assertSessionHasErrors('account_uuid');
    writeSharedExpense($this, $this->owner, $memberPrivate, 'Intrusione', $this->category)
        ->assertSessionHasErrors('account_uuid');

    $stranger = sharedPairUser();
    expect(app(AccessibleAccountsQuery::class)->ids($stranger))->toBe([])
        ->and(searchTotal($this, $stranger, 'Spesa'))->toBe(0);
    writeSharedExpense($this, $stranger, $this->account, 'Intrusione')
        ->assertSessionHasErrors('account_uuid');
});
