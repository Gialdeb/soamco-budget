<?php

use App\Models\SupportRequest;
use App\Models\User;
use Spatie\Permission\Models\Role;

beforeEach(function () {
    $this->travelTo(now()->setDate(2026, 6, 15));
    config(['features.reports.enabled' => true]);
    foreach (['kpis', 'categories', 'category_analysis', 'accounts'] as $section) {
        config(["features.reports.sections.{$section}" => true]);
    }
});

/** @return array{User, array<string, string>} */
function reportingUser(): array
{
    $user = User::factory()->create(['base_currency_code' => 'EUR']);
    $headers = managerHeaders($user);
    $user->years()->create(['year' => 2026]);
    createTestAccount($user, ['opening_balance' => 1000, 'current_balance' => 1000]);

    return [$user, $headers];
}

it('serves the reports, the budget and the monthly recap', function () {
    [, $headers] = reportingUser();

    $this->getJson(route('api.v1.reports.index'), $headers)->assertSuccessful()->assertJsonCount(4, 'reportSections');
    $this->getJson(route('api.v1.reports.kpis', ['year' => 2026, 'period' => 'annual']), $headers)->assertSuccessful()->assertJsonStructure(['reportOverview']);
    $this->getJson(route('api.v1.reports.categories'), $headers)->assertSuccessful()->assertJsonStructure(['reportCategories']);
    $this->getJson(route('api.v1.reports.category-analysis'), $headers)->assertSuccessful()->assertJsonStructure(['reportCategoryAnalysis']);
    $this->getJson(route('api.v1.reports.accounts'), $headers)->assertSuccessful()->assertJsonStructure(['reportAccounts']);
    $this->getJson(route('api.v1.reports.kpis', ['period' => 'never']), $headers)->assertJsonValidationErrors('period');

    $this->getJson(route('api.v1.budget-planning.index', ['year' => 2026]), $headers)->assertSuccessful()->assertJsonStructure(['sections', 'settings']);
    $this->patchJson(route('api.v1.budget-planning.update-cell'), [], $headers)->assertUnprocessable();

    $this->getJson(route('api.v1.monthly-recap.show', ['year' => 2026, 'month' => 5]), $headers)->assertSuccessful()->assertJsonStructure(['recap']);

    config(['features.reports.enabled' => false]);
    $this->getJson(route('api.v1.reports.index'), $headers)->assertNotFound();
});

it('reads the inbox and opens a support ticket', function () {
    User::factory()->create()->assignRole(Role::findOrCreate('admin'));
    [$user, $headers] = reportingUser();

    $this->getJson(route('api.v1.notifications.index'), $headers)->assertSuccessful()->assertJsonStructure(['notifications' => ['data'], 'summary' => ['unread_count']]);
    $this->postJson(route('api.v1.notifications.mark-all-read'), [], $headers)->assertSuccessful()->assertJsonPath('marked_count', 0);
    $this->deleteJson(route('api.v1.notifications.destroy', (string) str()->uuid()), [], $headers)->assertNotFound();

    $this->postJson(route('api.v1.support.requests.store'), ['category' => SupportRequest::categories()[0], 'subject' => 'Import', 'message' => 'The import of my file stops at row two.'], $headers)
        ->assertSuccessful();
    $ticket = SupportRequest::query()->where('user_id', $user->id)->sole();
    // The user writes again only once support has answered, as on the web.
    $this->postJson(route('api.v1.support.requests.messages.store', $ticket->uuid), ['body' => 'Any news?'], $headers)->assertJsonValidationErrors('body');
    $ticket->update(['status' => SupportRequest::STATUS_ANSWERED]);
    $this->postJson(route('api.v1.support.requests.messages.store', $ticket->uuid), ['body' => 'Any news?'], $headers)->assertSuccessful();
    $this->getJson(route('api.v1.support.index'), $headers)->assertSuccessful()->assertJsonPath('currentTicket.uuid', $ticket->uuid);
});

it('serves the help center and the changelog without signing in', function () {
    $this->getJson(route('api.v1.help-center.index'))->assertSuccessful()->assertJsonStructure(['sections', 'articleCount']);
    $this->getJson(route('api.v1.changelog.index'))->assertSuccessful()->assertJsonStructure(['data']);
    $this->getJson(route('api.v1.changelog.show', '9.9.9'))->assertNotFound();
});
