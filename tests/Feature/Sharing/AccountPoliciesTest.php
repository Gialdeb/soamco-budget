<?php

use App\Models\AccountInvitation;
use App\Models\AccountMembership;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

beforeEach(function () {
    $this->owner = User::factory()->create();
    $this->member = User::factory()->create(['email' => 'member@example.com']);
    $this->stranger = User::factory()->create();
    $this->account = createTestAccount($this->owner);
});

test('an account is visible to its owner and active members only', function () {
    $membership = AccountMembership::query()->forceCreate(['account_id' => $this->account->id, 'user_id' => $this->member->id, 'role' => 'viewer', 'status' => 'active', 'granted_by_user_id' => $this->owner->id]);

    expect(Gate::forUser($this->owner)->allows('view', $this->account))->toBeTrue()
        ->and(Gate::forUser($this->member)->allows('view', $this->account))->toBeTrue()
        ->and(Gate::forUser($this->stranger)->allows('view', $this->account))->toBeFalse();

    $membership->forceFill(['status' => 'revoked'])->save();
    expect(Gate::forUser($this->member)->allows('view', $this->account))->toBeFalse();
});

test('a membership is visible to the member and the account owner', function () {
    $membership = AccountMembership::query()->forceCreate(['account_id' => $this->account->id, 'user_id' => $this->member->id, 'role' => 'viewer', 'status' => 'active', 'granted_by_user_id' => $this->owner->id]);

    expect(Gate::forUser($this->member)->allows('view', $membership))->toBeTrue()
        ->and(Gate::forUser($this->owner)->allows('view', $membership))->toBeTrue()
        ->and(Gate::forUser($this->stranger)->allows('view', $membership))->toBeFalse();
});

test('an invitation is visible to the account owner and the invited email regardless of case', function () {
    $invitation = AccountInvitation::query()->forceCreate(['account_id' => $this->account->id, 'email' => 'Member@Example.com', 'invited_by_user_id' => $this->owner->id, 'token_hash' => fake()->sha256()]);

    expect(Gate::forUser($this->owner)->allows('view', $invitation))->toBeTrue()
        ->and(Gate::forUser($this->member)->allows('view', $invitation))->toBeTrue()
        ->and(Gate::forUser($this->stranger)->allows('view', $invitation))->toBeFalse();
});
