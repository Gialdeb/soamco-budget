<?php

use App\Http\Requests\Settings\ProfileUpdateRequest;
use App\Models\User;

test('export downloads reject invalid combinations', function (array $query, string $field, string $messageKey) {
    $this->actingAs(User::factory()->create())
        ->getJson(route('exports.download', ['dataset' => 'transactions', 'format' => 'csv', 'period_preset' => 'this_month', ...$query]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors([$field => __($messageKey)]);
})->with([
    'format not offered by dataset' => [['dataset' => 'full_export'], 'format', 'export.validation.invalid_format_for_dataset'],
    'custom range without dates' => [['period_preset' => 'custom_range'], 'start_date', 'export.validation.custom_range_required'],
    'custom range ending before it starts' => [['period_preset' => 'custom_range', 'start_date' => '2026-03-10', 'end_date' => '2026-03-01'], 'end_date', 'export.validation.invalid_custom_range'],
]);

test('export downloads report an unknown dataset without cross checks', function () {
    $this->actingAs(User::factory()->create())
        ->getJson(route('exports.download', ['dataset' => 'nope', 'format' => 'csv', 'period_preset' => 'custom_range']))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['dataset'])
        ->assertJsonMissingValidationErrors(['start_date']);
});

test('a profile request without a user does not invent profile values', function () {
    $request = ProfileUpdateRequest::create('/settings/profile', 'PATCH', ['name' => 'Solo nome']);
    $request->setUserResolver(fn () => null);

    (new ReflectionMethod($request, 'prepareForValidation'))->invoke($request);

    expect($request->all())->toBe(['name' => 'Solo nome']);
});
