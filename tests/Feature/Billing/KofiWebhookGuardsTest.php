<?php

use App\Models\BillingTransaction;
use Database\Seeders\BillingPlanSeeder;

beforeEach(function () {
    $this->seed(BillingPlanSeeder::class);
    config()->set('services.kofi.webhook_verification_token', 'g4-token');
});

function g4Kofi(array $payload = []): array
{
    return ['data' => json_encode(['verification_token' => 'g4-token', 'message_id' => 'g4-message', 'type' => 'Donation', 'amount' => '3.00', ...$payload])];
}

test('the webhook refuses to run without a configured token', function () {
    config()->set('services.kofi.webhook_verification_token', '');

    $this->post(route('webhooks.kofi'), g4Kofi())->assertStatus(503)->assertJson(['status' => 'misconfigured']);
    expect(BillingTransaction::query()->count())->toBe(0);
});

test('payloads without data or message id are rejected', function (array $body) {
    $this->post(route('webhooks.kofi'), $body)->assertUnprocessable()->assertJson(['status' => 'invalid_payload']);
    expect(BillingTransaction::query()->count())->toBe(0);
})->with([
    'no data' => [[]],
    'no message id' => [['data' => '{"verification_token":"g4-token"}']],
]);

test('a donation without timestamp or email is stored unmatched and undated', function () {
    $this->post(route('webhooks.kofi'), g4Kofi())->assertOk();

    expect(BillingTransaction::query()->sole())
        ->paid_at->toBeNull()
        ->user_id->toBeNull()
        ->customer_email->toBeNull();
});
