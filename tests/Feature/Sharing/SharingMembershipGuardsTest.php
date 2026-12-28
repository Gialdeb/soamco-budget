<?php

use App\Enums\AccountMembershipRoleEnum;
use App\Enums\AccountMembershipStatusEnum;
use App\Enums\HouseholdRoleEnum;
use App\Enums\InvitationStatusEnum;
use App\Exceptions\CannotLeaveAccountMembershipException;
use App\Exceptions\CannotRestoreAccountMembershipException;
use App\Exceptions\CannotRevokeAccountMembershipException;
use App\Exceptions\CannotUpdateAccountMembershipRoleException;
use App\Models\AccountInvitation;
use App\Models\AccountMembership;
use App\Models\HouseholdMembership;
use App\Models\User;
use App\Services\Sharing\AccountMembershipLifecycleService;
use App\Services\Sharing\AccountMembershipService;
use App\Services\Sharing\PersonalHouseholdService;
use Illuminate\Support\Str;

function g7Membership(object $account, User $user, string $role = 'editor', string $status = 'active'): AccountMembership
{
    return AccountMembership::query()->create(['uuid' => (string) Str::uuid(), 'account_id' => $account->id, 'user_id' => $user->id, 'role' => $role, 'status' => $status, 'source' => 'direct', 'granted_by_user_id' => $account->user_id, 'joined_at' => now()]);
}

test('accepting a new invitation reactivates a former membership', function () {
    $owner = User::factory()->create();
    $member = User::factory()->create();
    $account = createTestAccount($owner);
    $former = g7Membership($account, $member, 'viewer', 'revoked');
    $former->update(['revoked_at' => now(), 'revoked_by_user_id' => $owner->id, 'left_reason' => 'bye']);
    $invitation = AccountInvitation::query()->create(['account_id' => $account->id, 'email' => $member->email, 'role' => 'editor', 'status' => InvitationStatusEnum::PENDING, 'token_hash' => hash('sha256', 'secret'), 'invited_by_user_id' => $owner->id, 'expires_at' => now()->addDay()]);

    $membership = app(AccountMembershipService::class)->acceptInvitation($invitation, $member, 'secret');

    expect($membership->id)->toBe($former->id)
        ->and($membership->status)->toBe(AccountMembershipStatusEnum::ACTIVE)
        ->and($membership->role)->toBe(AccountMembershipRoleEnum::EDITOR)
        ->and($membership->revoked_at)->toBeNull()
        ->and($membership->left_reason)->toBeNull()
        ->and($membership->restored_by_user_id)->toBe($owner->id)
        ->and(AccountMembership::count())->toBe(1)
        ->and($invitation->fresh()->status)->toBe(InvitationStatusEnum::ACCEPTED);
});

test('the personal household is created once with its owner membership', function () {
    $user = User::factory()->create(['name' => 'Ada']);
    $service = app(PersonalHouseholdService::class);

    $household = $service->getOrCreateForUser($user);

    expect($service->getOrCreateForUser($user)->id)->toBe($household->id)
        ->and($household->name)->toBe('Ada personal')
        ->and(HouseholdMembership::query()->where('household_id', $household->id)->sole()->role)->toBe(HouseholdRoleEnum::OWNER);
});

test('membership lifecycle actions refuse the wrong actor state or role', function () {
    $owner = User::factory()->create();
    $member = User::factory()->create();
    $account = createTestAccount($owner);
    $service = app(AccountMembershipLifecycleService::class);
    $membership = g7Membership($account, $member);
    $left = g7Membership($account, User::factory()->create(), 'editor', 'left');
    $ownerMembership = g7Membership($account, $owner, 'owner');

    expect(fn () => $service->leave($membership, $owner))->toThrow(CannotLeaveAccountMembershipException::class)
        ->and(fn () => $service->leave($left, $left->user))->toThrow(CannotLeaveAccountMembershipException::class)
        ->and(fn () => $service->revoke($left, $owner))->toThrow(CannotRevokeAccountMembershipException::class)
        ->and(fn () => $service->restore($left, $member))->toThrow(CannotRestoreAccountMembershipException::class)
        ->and(fn () => $service->updateRole($left, $owner, 'viewer'))->toThrow(CannotUpdateAccountMembershipRoleException::class)
        ->and(fn () => $service->updateRole($ownerMembership, $owner, 'viewer'))->toThrow(CannotUpdateAccountMembershipRoleException::class)
        ->and(fn () => $service->updateRole($membership, $owner, 'owner'))->toThrow(CannotUpdateAccountMembershipRoleException::class)
        ->and($membership->fresh()->role)->toBe(AccountMembershipRoleEnum::EDITOR)
        ->and($left->fresh()->status)->toBe(AccountMembershipStatusEnum::LEFT);
});

test('the only remaining owner membership cannot be revoked', function () {
    $owner = User::factory()->create();
    $account = createTestAccount($owner);
    $membership = g7Membership($account, User::factory()->create(), 'owner');

    expect(fn () => app(AccountMembershipLifecycleService::class)->revoke($membership, $owner))->toThrow(CannotRevokeAccountMembershipException::class)
        ->and($membership->fresh()->status)->toBe(AccountMembershipStatusEnum::ACTIVE);
});
