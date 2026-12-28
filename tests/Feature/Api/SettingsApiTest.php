<?php

use App\Models\User;
use Laravel\Sanctum\Sanctum;
use PragmaRX\Google2FA\Google2FA;

beforeEach(function () {
    $this->user = User::factory()->create(['password' => 'secret-password']);
    $this->user->assignRole('user');
    Sanctum::actingAs($this->user);
});

it('turns two-factor authentication on and off', function () {
    $this->postJson(route('api.v1.two-factor-settings.store'), ['password' => 'wrong'])
        ->assertUnprocessable();

    $secret = $this->postJson(route('api.v1.two-factor-settings.store'), ['password' => 'secret-password'])
        ->assertSuccessful()
        ->assertJsonStructure(['secret', 'url'])
        ->json('secret');

    $this->postJson(route('api.v1.two-factor-settings.confirm'), ['code' => (new Google2FA)->getCurrentOtp($secret)])
        ->assertSuccessful()
        ->assertJsonCount(8, 'recovery_codes');

    expect($this->user->refresh()->hasEnabledTwoFactorAuthentication())->toBeTrue();

    $codes = $this->postJson(route('api.v1.two-factor-settings.recovery-codes'), ['password' => 'secret-password'])
        ->json('recovery_codes');

    $this->postJson(route('api.v1.two-factor-settings.recovery-codes'), ['password' => 'secret-password', 'regenerate' => true])
        ->assertSuccessful()
        ->assertJsonMissing(['recovery_codes' => $codes]);

    $this->deleteJson(route('api.v1.two-factor-settings.destroy'), ['password' => 'secret-password'])
        ->assertNoContent();

    expect($this->user->refresh()->two_factor_secret)->toBeNull();
});

it('reads and saves the profile preferences', function () {
    $this->getJson(route('api.v1.preferences.show'))
        ->assertSuccessful()
        ->assertJsonStructure(['preferences' => ['locale', 'base_currency_code'], 'options' => ['locales', 'base_currencies', 'date_formats']]);

    $this->patchJson(route('api.v1.preferences.locale'), ['locale' => 'it'])->assertNoContent();
    $this->patchJson(route('api.v1.profile.currency'), ['base_currency_code' => 'USD'])->assertSuccessful();

    expect($this->user->refresh())->locale->toBe('it')->base_currency_code->toBe('USD');
});

it('reads and saves the notification preferences', function () {
    $this->getJson(route('api.v1.preferences.notifications.show'))
        ->assertSuccessful()
        ->assertJsonStructure(['push' => ['visible', 'enabled'], 'categories']);

    $this->patchJson(route('api.v1.preferences.notifications.update'), ['categories' => []])
        ->assertSuccessful();
});

it('manages quick actions', function () {
    $this->postJson(route('api.v1.quick-actions.store'), [
        'name' => 'Coffee',
        'icon' => 'Coffee',
        'color' => 'amber',
        'direction' => 'expense',
        'default_amount' => '1.20',
        'shared_enabled' => false,
        'shared_payer' => 'self',
        'shared_split_mode' => 'equal',
        'my_share_basis_points' => 5000,
        'is_active' => true,
    ])->assertSuccessful();

    $uuid = $this->getJson(route('api.v1.quick-actions.index'))
        ->assertSuccessful()
        ->assertJsonPath('templates.0.name', 'Coffee')
        ->json('templates.0.uuid');

    $this->getJson(route('api.v1.quick-actions.active'))->assertSuccessful()->assertJsonCount(1);
    $this->patchJson(route('api.v1.quick-actions.toggle-active', $uuid))->assertSuccessful();
    $this->getJson(route('api.v1.quick-actions.active'))->assertJsonCount(0);
    $this->deleteJson(route('api.v1.quick-actions.destroy', $uuid))->assertSuccessful();
});

it('manages banks', function () {
    $this->postJson(route('api.v1.banks.store'), ['mode' => 'custom', 'name' => 'My bank', 'is_active' => true, 'create_base_account' => false])
        ->assertSuccessful();

    $uuid = $this->getJson(route('api.v1.banks.index'))
        ->assertSuccessful()
        ->assertJsonPath('banks.summary.total_count', 1)
        ->json('banks.data.0.uuid');

    $this->patchJson(route('api.v1.banks.toggle-active', $uuid))->assertSuccessful();
    $this->deleteJson(route('api.v1.banks.destroy', $uuid))->assertSuccessful();
});

it('lists exchange rates and downloads an export', function () {
    $this->getJson(route('api.v1.exchange-rates.index'))
        ->assertSuccessful()
        ->assertJsonStructure(['exchange_rates' => ['data'], 'options' => ['currencies']]);

    $this->getJson(route('api.v1.exports.index'))
        ->assertSuccessful()
        ->assertJsonStructure(['exportPage' => ['datasets', 'period_presets', 'defaults']]);

    $response = $this->get(route('api.v1.exports.download', ['dataset' => 'transactions', 'format' => 'csv', 'period_preset' => 'all_time']));

    $response->assertSuccessful();
    expect($response->headers->get('content-disposition'))->toContain('attachment');
});
