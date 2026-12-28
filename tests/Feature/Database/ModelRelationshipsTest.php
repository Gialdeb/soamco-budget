<?php

use App\Enums\UserStatusEnum;
use App\Models\AccountInvitation;
use App\Models\AccountMembership;
use App\Models\Bank;
use App\Models\Budget;
use App\Models\Category;
use App\Models\Household;
use App\Models\HouseholdInvitation;
use App\Models\HouseholdMembership;
use App\Models\Import;
use App\Models\Merchant;
use App\Models\RecurringEntry;
use App\Models\ScheduledEntry;
use App\Models\Scope;
use App\Models\TrackedItem;
use App\Models\TransactionMatcher;
use App\Models\TransactionReview;
use App\Models\TransactionSplit;
use App\Models\TransactionTemplate;
use App\Models\TransactionTrainingSample;
use App\Models\User;
use App\Models\UserBank;
use App\Models\UserSetting;
use App\Models\UserYear;
use App\Models\WebsiteIdentity;
use Illuminate\Database\Eloquent\Model;

/** @return array<string, Model> */
function g4RelationTargets(): array
{
    $user = User::factory()->create();
    $account = createTestAccount($user);

    return [
        'user' => $user,
        'account' => $account,
        'transaction' => userTransaction($user, $account),
        'bank' => Bank::query()->findOrFail($account->bank_id),
        'category' => Category::query()->create(['user_id' => $user->id, 'name' => 'Old', 'slug' => 'g4-old', 'direction_type' => 'expense', 'group_type' => 'expense']),
        'scope' => Scope::query()->create(['user_id' => $user->id, 'name' => 'G4 scope']),
        'merchant' => Merchant::query()->create(['user_id' => $user->id, 'name' => 'G4 merchant']),
    ];
}

test('review, split, training sample and owner relations resolve through their own foreign keys', function (string $model, string $relation, string $foreignKey, string $target) {
    $targets = g4RelationTargets();
    $record = (new $model)->forceFill([$foreignKey => $targets[$target]->getKey()]);

    expect($record->{$relation}()->getForeignKeyName())->toBe($foreignKey)
        ->and($record->{$relation}?->is($targets[$target]))->toBeTrue();
})->with([
    [TransactionReview::class, 'transaction', 'transaction_id', 'transaction'],
    [TransactionReview::class, 'reviewer', 'reviewed_by', 'user'],
    [TransactionReview::class, 'oldCategory', 'old_category_id', 'category'],
    [TransactionReview::class, 'newCategory', 'new_category_id', 'category'],
    [TransactionReview::class, 'oldScope', 'old_scope_id', 'scope'],
    [TransactionReview::class, 'newScope', 'new_scope_id', 'scope'],
    [TransactionReview::class, 'oldMerchant', 'old_merchant_id', 'merchant'],
    [TransactionReview::class, 'newMerchant', 'new_merchant_id', 'merchant'],
    [TransactionSplit::class, 'transaction', 'transaction_id', 'transaction'],
    [TransactionSplit::class, 'category', 'category_id', 'category'],
    [TransactionSplit::class, 'scope', 'scope_id', 'scope'],
    [TransactionSplit::class, 'merchant', 'merchant_id', 'merchant'],
    [TransactionTemplate::class, 'user', 'user_id', 'user'],
    [TransactionTrainingSample::class, 'user', 'user_id', 'user'],
    [TransactionTrainingSample::class, 'bank', 'bank_id', 'bank'],
    [TransactionTrainingSample::class, 'account', 'account_id', 'account'],
    [TransactionTrainingSample::class, 'category', 'category_id', 'category'],
    [TransactionTrainingSample::class, 'merchant', 'merchant_id', 'merchant'],
    [TransactionTrainingSample::class, 'scope', 'scope_id', 'scope'],
    [UserBank::class, 'user', 'user_id', 'user'],
    [UserYear::class, 'user', 'user_id', 'user'],
]);

test('website identity lists only the tracked items linked to it', function () {
    $user = User::factory()->create();
    $identity = WebsiteIdentity::factory()->create();
    $linked = TrackedItem::query()->create(['user_id' => $user->id, 'name' => 'Linked', 'slug' => 'linked', 'website_identity_id' => $identity->id]);
    TrackedItem::query()->create(['user_id' => $user->id, 'name' => 'Unlinked', 'slug' => 'unlinked']);

    expect($identity->trackedItems()->pluck('id')->all())->toBe([$linked->id]);
});

test('every owned-record relation of a user returns their records only', function (string $relation, Closure $make) {
    $user = User::factory()->create();
    $other = User::factory()->create();
    $mine = $make($user);
    $make($other);

    expect($user->{$relation}()->get()->modelKeys())->toBe([$mine->getKey()]);
})->with([
    'scopes' => ['scopes', fn (User $u) => Scope::query()->create(['user_id' => $u->id, 'name' => 'S'])],
    'categories' => ['categories', fn (User $u) => Category::query()->create(['user_id' => $u->id, 'name' => 'C', 'slug' => 'c', 'direction_type' => 'expense', 'group_type' => 'expense'])],
    'merchants' => ['merchants', fn (User $u) => Merchant::query()->create(['user_id' => $u->id, 'name' => 'M'])],
    'userBanks' => ['userBanks', fn (User $u) => UserBank::query()->create(['user_id' => $u->id, 'name' => 'B', 'slug' => 'b'])],
    'imports' => ['imports', fn (User $u) => Import::query()->forceCreate(['user_id' => $u->id, 'original_filename' => 'a.csv', 'source_type' => 'csv', 'status' => 'uploaded'])],
    'transactionMatchers' => ['transactionMatchers', fn (User $u) => TransactionMatcher::query()->forceCreate(['user_id' => $u->id, 'match_field' => 'counterparty_name', 'match_type' => 'contains', 'pattern' => 'x'])],
    'transactionTrainingSamples' => ['transactionTrainingSamples', fn (User $u) => TransactionTrainingSample::query()->forceCreate(['user_id' => $u->id, 'raw_description' => 'x', 'category_id' => Category::query()->create(['user_id' => $u->id, 'name' => 'T', 'slug' => 't', 'direction_type' => 'expense', 'group_type' => 'expense'])->id])],
    'recurringEntries' => ['recurringEntries', fn (User $u) => RecurringEntry::query()->forceCreate(['user_id' => $u->id, 'title' => 'R', 'direction' => 'expense', 'recurrence_type' => 'monthly', 'start_date' => '2026-01-01'])],
    'scheduledEntries' => ['scheduledEntries', fn (User $u) => ScheduledEntry::query()->forceCreate(['user_id' => $u->id, 'title' => 'S', 'direction' => 'expense', 'scheduled_date' => '2026-01-01', 'status' => 'planned'])],
    'budgets' => ['budgets', fn (User $u) => Budget::query()->forceCreate(['user_id' => $u->id, 'category_id' => Category::query()->create(['user_id' => $u->id, 'name' => 'Bu', 'slug' => 'bu', 'direction_type' => 'expense', 'group_type' => 'expense'])->id, 'year' => 2026, 'month' => 1, 'amount' => 1])],
    'trackedItems' => ['trackedItems', fn (User $u) => TrackedItem::query()->create(['user_id' => $u->id, 'name' => 'TI', 'slug' => 'ti'])],
    'ownedHouseholds' => ['ownedHouseholds', fn (User $u) => Household::query()->forceCreate(['name' => 'H', 'owner_user_id' => $u->id])],
    'householdMemberships' => ['householdMemberships', fn (User $u) => HouseholdMembership::query()->forceCreate(['household_id' => Household::query()->forceCreate(['name' => 'H', 'owner_user_id' => $u->id])->id, 'user_id' => $u->id])],
    'accountMemberships' => ['accountMemberships', fn (User $u) => AccountMembership::query()->forceCreate(['account_id' => createTestAccount($u)->id, 'user_id' => $u->id, 'role' => 'editor', 'status' => 'active', 'granted_by_user_id' => $u->id])],
    'sentHouseholdInvitations' => ['sentHouseholdInvitations', fn (User $u) => HouseholdInvitation::query()->forceCreate(['household_id' => Household::query()->forceCreate(['name' => 'H', 'owner_user_id' => $u->id])->id, 'email' => 'x@example.com', 'invited_by_user_id' => $u->id, 'token_hash' => fake()->sha256()])],
    'sentAccountInvitations' => ['sentAccountInvitations', fn (User $u) => AccountInvitation::query()->forceCreate(['account_id' => createTestAccount($u)->id, 'email' => 'x@example.com', 'invited_by_user_id' => $u->id, 'token_hash' => fake()->sha256()])],
]);

test('a member sees joined households and shared accounts with their pivot data', function () {
    $owner = User::factory()->create();
    $member = User::factory()->create();
    $household = Household::query()->forceCreate(['name' => 'Home', 'owner_user_id' => $owner->id]);
    HouseholdMembership::query()->forceCreate(['household_id' => $household->id, 'user_id' => $member->id, 'role' => 'member', 'status' => 'active']);
    $account = createTestAccount($owner);
    AccountMembership::query()->forceCreate(['account_id' => $account->id, 'user_id' => $member->id, 'role' => 'viewer', 'status' => 'active', 'granted_by_user_id' => $owner->id]);

    expect($member->households->modelKeys())->toBe([$household->id])
        ->and($member->households->first()->pivot->role->value ?? $member->households->first()->pivot->role)->toBe('member')
        ->and($member->sharedAccounts->modelKeys())->toBe([$account->id])
        ->and($member->sharedAccounts->first()->pivot->granted_by_user_id)->toBe($owner->id)
        ->and($owner->sharedAccounts)->toBeEmpty();
});

test('user status and preference accessors reflect stored values', function (UserStatusEnum $status) {
    $user = User::factory()->create(['status' => $status->value, 'base_currency_code' => 'USD', 'format_locale' => 'en-US']);

    expect($user->isActive())->toBe($status === UserStatusEnum::ACTIVE)
        ->and($user->isBanned())->toBe($status === UserStatusEnum::BANNED)
        ->and($user->isSuspended())->toBe($status === UserStatusEnum::SUSPENDED)
        ->and($user->baseCurrencyCode())->toBe('USD')
        ->and($user->formatLocale())->toBe('en-US')
        ->and($user->cannotBeImpersonated())->toBe(! $user->canBeImpersonated());
})->with(UserStatusEnum::cases());

test('dashboard settings fall back to visible defaults and honour stored choices', function () {
    $empty = new UserSetting;
    $custom = new UserSetting(['settings' => ['dashboard' => ['savings_mode' => 'gross', 'visible_boxes' => ['income' => false], 'visible_charts' => ['trend' => false]]]]);

    expect($empty->getDashboardSettings())->toBe([])
        ->and($empty->getDashboardSavingsMode())->toBe('net_remaining')
        ->and($empty->isDashboardBoxVisible('income'))->toBeTrue()
        ->and($empty->isDashboardChartVisible('trend'))->toBeTrue()
        ->and($custom->getDashboardSettings())->toHaveKey('savings_mode', 'gross')
        ->and($custom->getDashboardSavingsMode())->toBe('gross')
        ->and($custom->isDashboardBoxVisible('income'))->toBeFalse()
        ->and($custom->isDashboardChartVisible('trend'))->toBeFalse();
});
