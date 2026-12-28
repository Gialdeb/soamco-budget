<?php

use App\Jobs\DeliverOutboundMessageJob;
use App\Jobs\DeliverSupportTicketMessage;
use App\Jobs\WarnInactiveSupportTicket;
use App\Models\SupportRequest;
use App\Models\User;
use App\Services\Communication\OutboundMessageDeliveryService;
use App\Services\Push\PushNotificationService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    Mail::fake();
    $this->push = $this->mock(PushNotificationService::class);
    $this->push->shouldNotReceive('sendToUser');
});

test('delivery of a vanished support message is a no-op', function () {
    (new DeliverSupportTicketMessage(999999))->handle($this->push);

    Mail::assertNothingSent();
});

test('a user message fails for retry while no administrator exists', function () {
    $ticket = SupportRequest::factory()->create();
    $message = $ticket->messages()->create(['author_type' => 'user', 'body' => 'Help']);

    expect(fn () => (new DeliverSupportTicketMessage($message->id))->handle($this->push))
        ->toThrow(RuntimeException::class, 'No support administrator')
        ->and($message->fresh()->admin_notified_at)->toBeNull();
});

test('system messages notify nobody', function () {
    $ticket = SupportRequest::factory()->create();
    $message = $ticket->messages()->create(['author_type' => 'system', 'body' => 'auto_closed']);

    (new DeliverSupportTicketMessage($message->id))->handle($this->push);

    expect($ticket->user->notifications()->count())->toBe(0);
});

test('inactivity warnings for a vanished ticket do nothing and failures are logged', function () {
    $job = new WarnInactiveSupportTicket(999999, 1);
    $job->handle($this->push);
    Log::shouldReceive('error')->once()->with('Support inactivity warning failed.', ['ticket_id' => 999999, 'exception' => 'boom']);
    $job->failed(new RuntimeException('boom'));

    expect($job->backoff())->toBe([10, 60, 300])
        ->and(User::query()->count())->toBe(0);
});

test('outbound delivery ignores a message that no longer exists', function () {
    $service = $this->mock(OutboundMessageDeliveryService::class);
    $service->shouldNotReceive('deliver');

    (new DeliverOutboundMessageJob(999999))->handle($service);
});
