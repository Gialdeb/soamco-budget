<?php

use App\Events\UserNotificationInboxUpdated;
use App\Listeners\BroadcastUserNotificationInboxUpdate;
use App\Listeners\DispatchWelcomeAfterEmailVerified;
use App\Listeners\SendVerifiedUserTelegramAlert;
use App\Models\CommunicationCategory;
use App\Models\User;
use App\Services\Communication\CommunicationDispatchService;
use App\Services\Notifications\TelegramAdminAlertService;
use Illuminate\Auth\Events\Verified;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Event;

test('inbox updates are broadcast only for stored notifications of application users', function (Closure $event) {
    Event::fake([UserNotificationInboxUpdated::class]);

    app(BroadcastUserNotificationInboxUpdate::class)->handle($event());

    Event::assertNotDispatched(UserNotificationInboxUpdated::class);
})->with([
    'non user recipient' => [fn () => new NotificationSent(new AnonymousNotifiable, new Notification, 'database')],
    'nothing stored' => [fn () => new NotificationSent(User::factory()->create(), new Notification, 'database')],
]);

test('verification of a foreign account model triggers neither welcome nor alert', function () {
    $this->mock(CommunicationDispatchService::class)->shouldNotReceive('dispatchForUserCategory');
    $this->mock(TelegramAdminAlertService::class)->shouldNotReceive('sendVerifiedUserAlert');
    $event = new Verified(new Illuminate\Foundation\Auth\User);

    app(DispatchWelcomeAfterEmailVerified::class)->handle($event);
    app(SendVerifiedUserTelegramAlert::class)->handle($event);
});

test('the welcome message is skipped when it was suppressed for the user', function () {
    $this->mock(CommunicationDispatchService::class)->shouldNotReceive('dispatchForUserCategory');
    $user = User::factory()->create();
    $user->suppressWelcomeAfterVerification = true;

    app(DispatchWelcomeAfterEmailVerified::class)->handle(new Verified($user));
});

test('no welcome message is dispatched while its category is unavailable', function () {
    CommunicationCategory::query()->where('key', 'user.welcome_after_verification')->delete();
    $this->mock(CommunicationDispatchService::class)->shouldNotReceive('dispatchForUserCategory');

    app(DispatchWelcomeAfterEmailVerified::class)->handle(new Verified(User::factory()->create()));
});
