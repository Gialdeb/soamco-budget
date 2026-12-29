<?php

use App\Models\RecurringEntry;
use App\Models\User;
use Carbon\CarbonImmutable;
use Spatie\Permission\Models\Role;

it('creates a plan, registers a payment and changes its state', function () {
    $this->travelTo(CarbonImmutable::parse('2026-03-20'));
    $context = recurringManagementContext();
    $context['user']->assignRole(Role::findOrCreate('user'));
    $headers = ['Authorization' => 'Bearer '.$context['user']->createToken('iOS')->plainTextToken];

    $this->postJson(route('api.v1.recurring-entries.store'), recurringManagementPayload($context, ['title' => '']), $headers)
        ->assertJsonValidationErrors('title');
    $this->postJson(route('api.v1.recurring-entries.store'), recurringManagementPayload($context), $headers)->assertSuccessful();
    $entry = RecurringEntry::query()->sole();
    $occurrence = $entry->occurrences()->orderBy('sequence_number')->firstOrFail();

    $this->getJson(route('api.v1.recurring-entries.index', ['year' => 2026, 'month' => 3]), $headers)
        ->assertSuccessful()
        ->assertJsonPath('recurringEntries.0.uuid', $entry->uuid)
        ->assertJsonStructure(['formOptions' => ['accounts', 'categories', 'tracked_items'], 'dateOptions']);
    $this->getJson(route('api.v1.recurring-entries.show', $entry->uuid), $headers)
        ->assertSuccessful()
        ->assertJsonPath('recurringEntry.entry.uuid', $entry->uuid);

    $this->postJson(route('api.v1.recurring-entries.occurrences.convert', [$entry->uuid, $occurrence->uuid]), [], $headers)->assertSuccessful();
    expect($occurrence->refresh()->converted_transaction_id)->not->toBeNull();

    $this->patchJson(route('api.v1.recurring-entries.pause', $entry->uuid), ['periods' => 1], $headers)->assertSuccessful();
    $this->patchJson(route('api.v1.recurring-entries.interrupt', $entry->uuid), [], $headers)->assertSuccessful();
    expect($entry->refresh()->status->value)->toBe('paused');
    $this->patchJson(route('api.v1.recurring-entries.resume', $entry->uuid), [], $headers)->assertSuccessful();
    expect($entry->refresh()->status->value)->toBe('active');

    $stranger = User::factory()->create();
    app('auth')->forgetGuards();
    $this->actingAs($stranger, 'sanctum');
    $stranger->assignRole(Role::findByName('user', 'web'));
    $this->patchJson(route('api.v1.recurring-entries.cancel', $entry->uuid))->assertNotFound();
});
