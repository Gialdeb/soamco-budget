<?php

use App\Models\SupportRequest;
use App\Models\User;
use App\Services\Support\SupportTicketService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Validation\ValidationException;

test('an open ticket cannot be moved back to waiting for the admin without a reply', function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    $admin = User::factory()->create();
    $admin->assignRole('admin');
    $ticket = SupportRequest::factory()->create(['status' => SupportRequest::STATUS_ANSWERED]);

    expect(fn () => app(SupportTicketService::class)->changeStatus($admin, $ticket, SupportRequest::STATUS_NEW))->toThrow(ValidationException::class)
        ->and($ticket->fresh()->status)->toBe(SupportRequest::STATUS_ANSWERED)
        ->and($ticket->messages()->count())->toBe(0);
});
