<?php

use App\Models\CreditDebtItem;
use App\Models\DeviceToken;
use App\Models\OutboundMessage;
use App\Models\RecurringEntry;
use App\Models\ReminderDelivery;
use App\Models\ScheduledEntry;
use App\Models\TrackedItem;
use App\Models\User;
use App\Services\Push\DeviceTokenService;
use App\Services\Reminders\DailyCreditDebtReminderService;
use App\Services\Reminders\DailyExpenseReminderService;
use App\Services\Reminders\DailyRecurringReminderService;
use Carbon\CarbonImmutable;
use Database\Seeders\CommunicationCategorySeeder;
use Database\Seeders\CommunicationTemplateSeeder;
use Database\Seeders\NotificationTopicSeeder;
use Illuminate\Support\Carbon;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-05-14 08:00:00', config('app.timezone')));
    config()->set('reminders.enabled', true);
    config()->set('reminders.due_soon_days', 3);
    config()->set('features.credits_debts.enabled', true);
    config()->set('features.push_notifications.enabled', false);
    $this->seed([NotificationTopicSeeder::class, CommunicationTemplateSeeder::class, CommunicationCategorySeeder::class]);
    $this->user = User::factory()->create(['locale' => 'it', 'base_currency_code' => 'EUR']);
    $this->account = createTestAccount($this->user);
});

function g6Scheduled(User $user, int $accountId, array $attributes = []): ScheduledEntry
{
    return ScheduledEntry::query()->create([
        'user_id' => $user->id, 'account_id' => $accountId, 'title' => 'Bollo', 'direction' => 'expense',
        'expected_amount' => 25, 'currency' => 'EUR', 'scheduled_date' => '2026-05-14', 'status' => 'planned', ...$attributes,
    ]);
}

it('does nothing while reminders are disabled', function () {
    config()->set('reminders.enabled', false);
    g6Scheduled($this->user, $this->account->id);

    expect(app(DailyRecurringReminderService::class)->run()['scanned'])->toBe(0)
        ->and(ReminderDelivery::count())->toBe(0);
});

it('reminds scheduled entries with a tone matching their due date', function (string $date, string $status, string $translation) {
    $entry = g6Scheduled($this->user, $this->account->id, ['scheduled_date' => $date]);

    $result = app(DailyRecurringReminderService::class)->run();

    $message = OutboundMessage::query()->firstOrFail();
    expect($result['notified'])->toBe(1)
        ->and($message->title_resolved)->toBe(__('notifications.reminders.recurring.'.$translation.'.title', [], 'it'))
        ->and($message->payload_snapshot['status'])->toBe($status)
        ->and($message->payload_snapshot['scheduled_entry_uuid'])->toBe($entry->uuid)
        ->and($message->body_resolved)->toContain('Bollo', '25,00 EUR');
})->with([
    ['2026-05-10', 'overdue', 'overdue'],
    ['2026-05-14', 'due_today', 'manual'],
    ['2026-05-16', 'upcoming', 'manual_upcoming'],
]);

it('names an untitled scheduled entry after its reference', function (bool $withReference) {
    $reference = $withReference ? TrackedItem::create(['user_id' => $this->user->id, 'name' => 'Auto blu', 'slug' => 'auto-blu', 'is_active' => true]) : null;
    g6Scheduled($this->user, $this->account->id, ['title' => ' ', 'tracked_item_id' => $reference?->id]);

    app(DailyRecurringReminderService::class)->run();

    expect(OutboundMessage::query()->firstOrFail()->body_resolved)
        ->toContain($withReference ? 'Auto blu' : __('notifications.reminders.recurring.fallback_description', [], 'it'));
})->with([true, false]);

it('drops a payment follow-up that was resolved before being locked', function () {
    $entry = RecurringEntry::create(['user_id' => $this->user->id, 'account_id' => $this->account->id, 'title' => 'Bill', 'direction' => 'expense', 'currency' => 'EUR', 'entry_type' => 'recurring', 'status' => 'active', 'is_active' => true, 'recurrence_type' => 'monthly', 'recurrence_interval' => 1, 'start_date' => '2026-05-14', 'end_mode' => 'never', 'expected_amount' => 20]);
    $occurrence = $entry->occurrences()->create(['sequence_number' => 1, 'expected_date' => '2026-05-14', 'expected_amount' => 20, 'status' => 'pending']);
    $service = app(DailyRecurringReminderService::class);

    $result = (new ReflectionMethod($service, 'dispatchPaymentFollowup'))->invoke($service, $occurrence, Carbon::now()->startOfDay());

    expect($result)->toBe(['status' => 'skipped', 'pushed' => 0])->and(OutboundMessage::count())->toBe(0);
});

it('words an upcoming credit without a named subject', function () {
    $item = CreditDebtItem::factory()->forAccount($this->account)->create(['description' => 'Prestito', 'due_date' => '2026-05-16']);
    $item->reference->forceFill(['name' => ''])->saveQuietly();

    app(DailyCreditDebtReminderService::class)->run();

    $message = OutboundMessage::query()->firstOrFail();
    expect($message->payload_snapshot['status'])->toBe('upcoming')
        ->and($message->body_resolved)->toBe(__('notifications.reminders.credits_debts.credit.due.body_without_reference', ['description' => 'Prestito', 'date' => '16/05/2026', 'remaining' => '100,00 EUR', 'total' => '100,00 EUR'], 'it'));
});

it('reserves no expense reminder when no device can still receive it', function () {
    $this->travelTo(CarbonImmutable::parse('2026-05-14 21:00:00', 'Europe/Rome'));
    config()->set('features.push_notifications.enabled', true);
    DeviceToken::factory()->create(['user_id' => $this->user->id]);
    // The token can be invalidated between the user query and the delivery.
    $this->mock(DeviceTokenService::class)->shouldReceive('activeBroadcastTokensForUser')->andReturn(collect());
    $this->user->settings()->updateOrCreate([], ['settings' => ['notifications' => ['daily_expense_reminder' => true]]]);

    expect(app(DailyExpenseReminderService::class)->run())->toBe(0)
        ->and(ReminderDelivery::count())->toBe(0);
});
