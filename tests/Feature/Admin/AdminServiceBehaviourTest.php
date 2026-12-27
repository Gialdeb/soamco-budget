<?php

use App\Enums\BillingProviderEnum;
use App\Enums\BillingReconciliationStatusEnum;
use App\Enums\BillingSubscriptionStatusEnum;
use App\Enums\BillingTransactionStatusEnum;
use App\Models\BillingPlan;
use App\Models\BillingSubscription;
use App\Models\DeviceToken;
use App\Models\PushBroadcast;
use App\Models\User;
use App\Services\Admin\AdminPushBroadcastPageService;
use App\Services\Admin\AdminUserActionService;
use App\Services\Admin\AdminUserBillingService;
use App\Services\Admin\AdminUserManagementService;
use App\Services\Audit\AuditLogService;
use App\Services\Billing\BillingSupportService;
use App\Services\Billing\DashboardSupportPromptService;
use Database\Seeders\BillingPlanSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Validation\ValidationException;
use Spatie\Activitylog\Models\Activity;

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->seed(BillingPlanSeeder::class);
});

function g4Filters(array $overrides = []): array
{
    return ['history_search' => '', 'history_type' => 'all', 'history_status' => 'all', 'history_date' => '', 'active_search' => '', 'inactive_search' => '', ...$overrides];
}

function g4BillingAttributes(array $overrides = []): array
{
    return [
        'billing_plan_code' => 'supporter', 'provider' => BillingProviderEnum::Manual->value, 'currency' => 'eur', 'amount' => '5.00',
        'status' => BillingTransactionStatusEnum::Paid->value, 'is_recurring' => false, 'apply_support_window' => false, ...$overrides,
    ];
}

test('the broadcast history can be restricted to broadcasts for everyone', function () {
    $all = PushBroadcast::factory()->create(['payload_snapshot' => ['target' => ['mode' => 'all']]]);
    $legacy = PushBroadcast::factory()->create(['payload_snapshot' => null]);
    PushBroadcast::factory()->create(['payload_snapshot' => ['target' => ['mode' => 'single']]]);

    $result = app(AdminPushBroadcastPageService::class)->paginateBroadcasts(g4Filters(['history_type' => 'broadcast']));

    expect(collect($result['data'])->pluck('uuid')->sort()->values()->all())->toBe(collect([$all->uuid, $legacy->uuid])->sort()->values()->all());
});

test('active and inactive push audiences can be searched by name or email', function () {
    $active = User::factory()->create(['name' => 'Zelda', 'email' => 'zelda@example.com']);
    DeviceToken::factory()->for($active)->create();
    DeviceToken::factory()->for(User::factory()->create(['name' => 'Bob']))->create();
    $inactive = User::factory()->create(['surname' => 'Quixote']);
    User::factory()->create();
    $service = app(AdminPushBroadcastPageService::class);

    expect(collect($service->paginateActivePushUsers(g4Filters(['active_search' => 'zelda@']))['data'])->pluck('uuid')->all())->toBe([$active->uuid])
        ->and(collect($service->paginateInactivePushUsers(g4Filters(['inactive_search' => 'Quix']))['data'])->pluck('uuid')->all())->toBe([$inactive->uuid]);
});

test('a date object for the last activity is serialised as ISO 8601', function () {
    $method = new ReflectionMethod(AdminPushBroadcastPageService::class, 'normalizeDateTime');

    expect($method->invoke(app(AdminPushBroadcastPageService::class), now()->parse('2026-01-02 03:04:05', 'UTC')))->toBe('2026-01-02T03:04:05+00:00');
});

test('synchronising roles requires at least one assignable role', function () {
    $admin = User::factory()->create();
    $target = User::factory()->create();
    $target->assignRole('user');

    expect(fn () => app(AdminUserActionService::class)->syncRoles($admin, $target, ['admin', 'nonsense']))
        ->toThrow(ValidationException::class)
        ->and($target->fresh()->getRoleNames()->all())->toBe(['user']);
});

test('a donation without a support window is recorded and reconciled without granting support', function () {
    $admin = User::factory()->create();
    $target = User::factory()->create(['name' => 'Ada', 'surname' => 'Lovelace']);

    $transaction = app(AdminUserBillingService::class)->storeTransaction($admin, $target, g4BillingAttributes());

    expect($transaction->user_id)->toBe($target->id)
        ->and($transaction->currency)->toBe('EUR')
        ->and($transaction->customer_name)->toBe('Ada Lovelace')
        ->and($transaction->reconciliation_status)->toBe(BillingReconciliationStatusEnum::Reconciled)
        ->and($target->fresh()->billingSubscription)->toBeNull();

    $service = app(AdminUserBillingService::class);
    expect($service->updateTransaction($admin, $target, $transaction, ['currency' => 'usd'])->currency)->toBe('USD')
        ->and(fn () => $service->updateTransaction($admin, $admin, $transaction, ['amount' => '1.00']))
        ->toThrow(InvalidArgumentException::class, 'does not belong to the target user');
});

test('only paid transactions on supporter plans grant supporter access, with reconciliation defaulted from the user', function () {
    $user = User::factory()->create();
    $support = app(BillingSupportService::class);
    $attributes = ['provider' => BillingProviderEnum::Manual, 'currency' => 'EUR', 'amount' => '3.00', 'status' => BillingTransactionStatusEnum::Paid];

    $owned = $support->createDonationTransaction(BillingPlan::supporter(), [...$attributes, 'user_id' => $user->id]);
    $anonymous = $support->createDonationTransaction(BillingPlan::supporter(), $attributes);
    $pending = $support->createDonationTransaction(BillingPlan::supporter(), [...$attributes, 'status' => BillingTransactionStatusEnum::Pending]);

    expect($owned->reconciliation_status)->toBe(BillingReconciliationStatusEnum::Reconciled)
        ->and($anonymous->reconciliation_status)->toBe(BillingReconciliationStatusEnum::Pending)
        ->and(fn () => $support->reconcileDonationToUser($pending, $user))->toThrow(InvalidArgumentException::class, 'Only paid')
        ->and(fn () => $support->reconcileDonationToUser($anonymous, $user, BillingPlan::free()))->toThrow(InvalidArgumentException::class, 'does not grant');
});

test('support state follows reminder and support window dates for donors', function (array $dates, string $state) {
    $user = User::factory()->create();
    BillingSubscription::query()->create([
        'user_id' => $user->id, 'billing_plan_id' => BillingPlan::supporter()->id, 'status' => BillingSubscriptionStatusEnum::Supporting,
        'is_supporter' => true, ...array_map(fn (string $offset) => now()->modify($offset), $dates),
    ]);
    app(BillingSupportService::class)->createDonationTransaction(BillingPlan::supporter(), [
        'user_id' => $user->id, 'provider' => BillingProviderEnum::Manual, 'currency' => 'EUR', 'amount' => '3.00', 'status' => BillingTransactionStatusEnum::Paid,
    ]);

    $row = collect(app(AdminUserManagementService::class)->paginateUsers(['search' => $user->email, 'role' => 'all', 'status' => 'all', 'plan' => 'free'], 10)->items())->sole();
    $label = (new ReflectionMethod(AdminUserBillingService::class, 'supportStateLabel'))
        ->invoke(app(AdminUserBillingService::class), $user->fresh()->billingSubscription, 1);

    expect($row['support_state'])->toBe($state)
        ->and($row['donations_count'])->toBe(1)
        ->and($label)->toBe(__("admin.users.support.states.{$state}"));
})->with([
    'reminder due' => [['ends_at' => '+1 month', 'next_reminder_at' => '-1 day'], 'reminder_due'],
    'recent' => [['ends_at' => '+1 month', 'next_reminder_at' => '+1 week'], 'support_recent'],
    'lapsed' => [['ends_at' => '-1 day'], 'support_lapsed'],
]);

test('the plan filter excludes users on other plans', function () {
    User::factory()->create(['plan_code' => 'free']);

    expect(app(AdminUserManagementService::class)->paginateUsers(['search' => '', 'role' => 'all', 'status' => 'all', 'plan' => 'nonexistent'], 10)->total())->toBe(0);
});

test('a donor without a subscription record is prompted to support again', function () {
    $user = User::factory()->create();
    app(BillingSupportService::class)->createDonationTransaction(BillingPlan::supporter(), [
        'user_id' => $user->id, 'provider' => BillingProviderEnum::Manual, 'currency' => 'EUR', 'amount' => '3.00', 'status' => BillingTransactionStatusEnum::Paid,
    ]);
    $user->billingSubscription()->delete();

    expect(app(DashboardSupportPromptService::class)->forUser($user->fresh()))
        ->toMatchArray(['support_state' => 'support_lapsed', 'support_prompt_variant' => 'support_again']);
});

test('role removal, impersonation end and failed broadcasts are audited', function () {
    $causer = User::factory()->create();
    $target = User::factory()->create();
    $broadcast = PushBroadcast::factory()->create();
    $audit = app(AuditLogService::class);

    $audit->roleRemoved($causer, $target, 'staff');
    $audit->impersonationStopped($causer, $target);
    $audit->pushBroadcastFailed($causer, $broadcast, 'boom');

    $entry = fn (string $description): Activity => Activity::query()->where('description', $description)->sole();
    expect($entry('user.role_removed')->properties['role'])->toBe('staff')
        ->and($entry('user.role_removed')->causer_id)->toBe($causer->id)
        ->and($entry('user.impersonation_stopped')->subject_id)->toBe($target->id)
        ->and($entry('push.broadcast_failed')->properties['error_message'])->toBe('boom')
        ->and($entry('push.broadcast_failed')->properties['broadcast_uuid'])->toBe($broadcast->uuid);
});
