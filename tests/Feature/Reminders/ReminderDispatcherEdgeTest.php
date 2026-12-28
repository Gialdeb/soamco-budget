<?php

use App\Models\DeviceToken;
use App\Models\OutboundMessage;
use App\Models\ReminderDelivery;
use App\Models\User;
use App\Services\Push\PushNotificationService;
use App\Services\Reminders\ReminderNotificationDispatcher;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

function g7Dispatch(User $user, string $reminderType = 'recurring_due_today'): array
{
    return app(ReminderNotificationDispatcher::class)->dispatch($user, $user, 'recurring_due_reminders', 'reminders.recurring_due', 'reminders.recurring_due', 'kind', $reminderType, Carbon::parse('2026-05-10'), 'Title', 'Body', '/target', 'info', [], forceInApp: true);
}

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-05-14 08:00:00'));
    config(['features.push_notifications.enabled' => false]);
});

test('a concurrent delivery of the same reminder is reported as duplicate', function () {
    $user = User::factory()->create();
    $raced = false;
    DB::listen(function (QueryExecuted $query) use (&$raced, $user): void {
        if (! $raced && str_starts_with($query->sql, 'select * from "reminder_deliveries"')) {
            $raced = true;
            DB::table('reminder_deliveries')->insert(['user_id' => $user->id, 'remindable_type' => $user->getMorphClass(), 'remindable_id' => $user->id, 'reminder_type' => 'recurring_due_today', 'notification_kind' => 'kind', 'due_date' => '2026-05-10 00:00:00', 'delivery_date' => '2026-05-10 00:00:00', 'created_at' => now(), 'updated_at' => now()]);
        }
    });

    expect(g7Dispatch($user))->toBe(['status' => 'duplicate', 'pushed' => 0])
        ->and(OutboundMessage::count())->toBe(0);
});

test('a failing push provider does not lose the in app reminder', function () {
    config(['features.push_notifications.enabled' => true]);
    $user = User::factory()->create();
    DeviceToken::factory()->create(['user_id' => $user->id]);
    $this->mock(PushNotificationService::class)->shouldReceive('sendToUser')->once()->andThrow(new RuntimeException('provider down'));

    expect(g7Dispatch($user))->toBe(['status' => 'notified', 'pushed' => 0])
        ->and(ReminderDelivery::sole()->pushed_at)->toBeNull();
});

test('overdue reminders are sent only once when daily repetition is disabled', function () {
    config(['reminders.overdue_repeat_daily' => false]);
    $user = User::factory()->create();

    g7Dispatch($user, 'recurring_overdue');
    $this->travel(1)->days();
    DB::enableQueryLog();

    expect(g7Dispatch($user, 'recurring_overdue')['status'])->toBe('duplicate')
        ->and(collect(DB::getQueryLog())->pluck('query')->filter(fn (string $sql): bool => str_starts_with($sql, 'insert into "reminder_deliveries"')))->toBeEmpty()
        ->and(Carbon::parse(ReminderDelivery::sole()->delivery_date)->toDateString())->toBe('2026-05-10');
});
