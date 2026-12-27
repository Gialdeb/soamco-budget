<?php

use App\Models\User;
use Lab404\Impersonate\Events\LeaveImpersonation;
use Lab404\Impersonate\Events\TakeImpersonation;
use Spatie\Activitylog\Models\Activity;

it('audits the start and the end of an impersonation', function (string $event, string $description) {
    $admin = User::factory()->create();
    $target = User::factory()->create();

    event(new $event($admin, $target));

    $activity = Activity::query()->where('description', $description)->sole();

    expect($activity->causer_id)->toBe($admin->id)
        ->and($activity->subject_id)->toBe($target->id);
})->with([
    'start' => [TakeImpersonation::class, 'user.impersonation_started'],
    'end' => [LeaveImpersonation::class, 'user.impersonation_stopped'],
]);
