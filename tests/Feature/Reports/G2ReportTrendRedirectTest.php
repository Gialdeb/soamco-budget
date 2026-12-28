<?php

use App\Models\User;

test('the legacy trend report redirects to the KPI report', function () {
    $this->actingAs(User::factory()->create())
        ->get(route('reports.trend', ['year' => 2026]))
        ->assertRedirect(route('reports.kpis'));
});
