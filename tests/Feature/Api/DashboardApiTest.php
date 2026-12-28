<?php

use App\Models\User;

function dashboardToken(User $user): array
{
    return ['Authorization' => 'Bearer '.$user->createToken('iOS')->plainTextToken];
}

it('returns the month of the signed in user only', function () {
    $user = User::factory()->create();
    $account = createTestAccount($user);
    userTransaction($user, $account, ['transaction_date' => '2026-12-05', 'amount' => 25]);
    $other = User::factory()->create();
    userTransaction($other, createTestAccount($other), ['transaction_date' => '2026-12-05', 'amount' => 900]);
    $this->travelTo('2026-12-20');

    $this->getJson(route('api.v1.dashboard'), dashboardToken($user))
        ->assertSuccessful()
        ->assertJsonPath('filters.month', 12)
        ->assertJsonPath('overview.expense_total_raw', 25)
        ->assertJsonCount(1, 'accounts_summary')
        ->assertJsonStructure(['pending_actions' => ['items'], 'expense_by_category', 'monthly_recap']);

    $this->getJson(route('api.v1.dashboard', ['year' => 2026, 'month' => 11]), dashboardToken($user))
        ->assertSuccessful()
        ->assertJsonPath('overview.expense_total_raw', 0);

    expect($user->settings()->value('active_year'))->toBeNull();
});

it('needs a signed in user with a verified email', function () {
    $this->getJson(route('api.v1.dashboard'))->assertUnauthorized();
    $this->getJson(route('api.v1.dashboard'), dashboardToken(User::factory()->unverified()->create()))->assertForbidden();
});
