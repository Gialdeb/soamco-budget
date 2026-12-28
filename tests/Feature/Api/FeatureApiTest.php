<?php

use App\Models\User;
use Laravel\Sanctum\Sanctum;

it('tells the app which optional features are enabled', function () {
    config([
        'features.imports.enabled' => false,
        'features.reports.enabled' => true,
        'features.credits_debts.enabled' => false,
        'features.reports.sections.kpis' => true,
    ]);
    Sanctum::actingAs(User::factory()->create());

    $this->getJson(route('api.v1.features'))
        ->assertSuccessful()
        ->assertJsonPath('imports_enabled', false)
        ->assertJsonPath('reports_enabled', true)
        ->assertJsonPath('credits_debts_enabled', false)
        ->assertJsonPath('report_sections.kpis_enabled', true);
});

it('requires a token', function () {
    $this->getJson(route('api.v1.features'))->assertUnauthorized();
});
