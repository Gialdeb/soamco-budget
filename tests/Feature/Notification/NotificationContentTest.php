<?php

use App\Models\CommunicationCategory;
use App\Models\OutboundMessage;
use App\Models\User;
use App\Notifications\AdminPushOptInReminderNotification;
use App\Notifications\Auth\LocalizedResetPassword;
use App\Notifications\Auth\LocalizedVerifyEmail;
use App\Notifications\CreditCardAutopayCompletedNotification;
use App\Notifications\DeliveredOutboundDatabaseNotification;
use App\Notifications\ImportCompletedNotification;
use App\Notifications\LocalizedTopicNotification;
use App\Notifications\MonthlyReportReadyNotification;

function g4Call(object $object, string $method, mixed ...$arguments): mixed
{
    return (new ReflectionMethod($object, $method))->invoke($object, ...$arguments);
}

function g4PlainTopic(): LocalizedTopicNotification
{
    return new class extends LocalizedTopicNotification
    {
        protected function topicKey(): string
        {
            return 'g4_missing_topic';
        }

        protected function mailMarkdownView(): string
        {
            return 'emails.notifications.topics.import-completed';
        }
    };
}

test('a topic without its own overrides is informational with no action or details', function () {
    $topic = g4PlainTopic();
    $notifiable = new stdClass;

    expect($topic->via($notifiable))->toBe([])
        ->and($topic->via(User::factory()->create()))->toBe([])
        ->and(g4Call($topic, 'mailLevel'))->toBe('info')
        ->and(g4Call($topic, 'details', $notifiable))->toBe([])
        ->and(g4Call($topic, 'actionLabel', $notifiable))->toBeNull()
        ->and(g4Call($topic, 'actionUrl', $notifiable))->toBeNull()
        ->and(g4Call($topic, 'stringValue', ['x'], 'fallback'))->toBe('fallback')
        ->and(g4Call($topic, 'formatStructuredValue', 7))->toBe('7')
        ->and(g4Call($topic, 'withLocale', $notifiable, fn () => app()->getLocale()))->toBe(app()->getLocale());
});

test('auth emails are written in the recipient language and restore the current locale', function (string $class) {
    app()->setLocale('en');
    $user = User::factory()->create(['locale' => 'it']);
    $notification = $class === LocalizedResetPassword::class ? new $class('token') : new $class;
    $italian = $notification->toMail($user);
    $english = $notification->toMail(User::factory()->create(['locale' => 'en']));

    expect($italian->subject)->not->toBe($english->subject)
        ->and(app()->getLocale())->toBe('en');
})->with([LocalizedResetPassword::class, LocalizedVerifyEmail::class]);

test('auth emails keep the current locale for recipients without a preference', function (string $class) {
    app()->setLocale('en');
    $recipient = new class
    {
        public function getKey(): int
        {
            return 1;
        }

        public function getEmailForVerification(): string
        {
            return 'a@example.com';
        }

        public function getEmailForPasswordReset(): string
        {
            return 'a@example.com';
        }
    };
    $notification = $class === LocalizedResetPassword::class ? new $class('token') : new $class;

    expect($notification->toMail($recipient)->subject)->toBe($notification->toMail(User::factory()->create(['locale' => 'en']))->subject)
        ->and(app()->getLocale())->toBe('en');
})->with([LocalizedResetPassword::class, LocalizedVerifyEmail::class]);

test('the autopay notification handles missing and malformed payment data', function () {
    $user = User::factory()->create(['format_locale' => '']);
    $notification = new CreditCardAutopayCompletedNotification(['charged_amount' => 1234.5, 'currency' => 'USD', 'payment_due_date' => 'not-a-date']);

    expect(g4Call($notification, 'actionUrl', $user))->toBeNull()
        ->and(g4Call(new CreditCardAutopayCompletedNotification, 'actionUrl', $user))->toBeNull()
        ->and(g4Call($notification, 'formattedAmount', $user))->toBe('$1,234.50')
        ->and(g4Call($notification, 'formattedDate', ''))->toBe('-')
        ->and(g4Call($notification, 'formattedDate', 'not-a-date'))->toBe('not-a-date');
});

test('the autopay amount falls back to a plain number when the currency formatter cannot format', function () {
    $notification = new class(['charged_amount' => 1234.5, 'currency' => 'A']) extends CreditCardAutopayCompletedNotification
    {
        public function amount(object $notifiable): string
        {
            return $this->formattedAmount($notifiable);
        }
    };

    expect($notification->amount((object) ['format_locale' => 'it_IT']))->toBe('1,234.50 A');
});

test('monthly report periods are read from the period string when year and month are absent', function (array $payload, string $expected) {
    app()->setLocale('en');

    expect(g4Call(new MonthlyReportReadyNotification($payload), 'formattedPeriod'))->toBe($expected);
})->with([
    'valid period' => [['period' => '2026-03'], 'March 2026'],
    'unparseable period' => [['period' => 'last quarter'], 'last quarter'],
    'nothing' => [[], '-'],
]);

test('an import notification without an import has no link', function () {
    expect(g4Call(new ImportCompletedNotification, 'actionUrl', new stdClass))->toBeNull();
});

test('delivered outbound messages get an icon matching their category', function (?string $key, string $icon) {
    $message = new OutboundMessage;
    $message->setRelation('category', $key === null ? null : (new CommunicationCategory)->forceFill(['key' => $key]));

    expect(g4Call(new DeliveredOutboundDatabaseNotification($message), 'iconForCategory'))->toBe($icon);
})->with([
    ['imports.completed', 'import'],
    ['user.welcome_after_verification', 'welcome'],
    ['reports.weekly_ready', 'report'],
    [null, 'notification'],
]);

test('the push opt-in reminder array payload equals the database payload', function () {
    $this->freezeTime();
    $notification = new AdminPushOptInReminderNotification;
    $user = User::factory()->create();

    expect($notification->toArray($user))->toBe($notification->toDatabase($user))
        ->and($notification->toArray($user)['category']['key'])->toBe('admin.push_opt_in_reminder');
});
