<?php

use App\Enums\AccountMembershipRoleEnum;
use App\Enums\AccountMembershipStatusEnum;
use App\Enums\ImportStatusEnum;
use App\Models\AccountMembership;
use App\Models\Category;
use App\Models\ContextualHelpEntry;
use App\Models\ContextualHelpEntryTranslation;
use App\Models\ExchangeRate;
use App\Models\Import;
use App\Models\ImportRow;
use App\Models\TrackedItem;
use App\Models\User;
use App\Services\TrackedItems\WebsiteLogoService;
use Laravel\Sanctum\Sanctum;

beforeEach(function () {
    $this->user = User::factory()->create(['locale' => 'it']);
    $this->user->assignRole('user');
    Sanctum::actingAs($this->user);
});

function parityCategory(User $user, string $name): Category
{
    return Category::query()->create([
        'user_id' => $user->id, 'name' => $name, 'slug' => str($name)->slug(),
        'direction_type' => 'expense', 'group_type' => 'expense', 'is_active' => true, 'is_selectable' => true,
    ]);
}

it('reads, grants and revokes the support access consent', function () {
    $url = route('api.v1.profile.impersonation-consent.show');

    $this->getJson($url)->assertSuccessful()->assertExactJson(['is_impersonable' => false]);

    $this->patchJson($url, ['is_impersonable' => true])
        ->assertSuccessful()
        ->assertJsonPath('message', __('settings.profile.impersonation_consent_updated', locale: 'it'));
    $this->getJson($url)->assertExactJson(['is_impersonable' => true]);

    $this->patchJson($url, ['is_impersonable' => false])->assertSuccessful();
    expect($this->user->refresh()->is_impersonable)->toBeFalsy();

    $this->patchJson($url, [])->assertUnprocessable()->assertJsonValidationErrors('is_impersonable');
});

it('serves the published contextual help of every page in the language of the user', function (string $locale) {
    $this->user->forceFill(['locale' => $locale])->save();
    $entry = ContextualHelpEntry::factory()->published()->create(['page_key' => 'dashboard']);
    foreach (['it' => 'Aiuto', 'en' => 'Help'] as $language => $title) {
        ContextualHelpEntryTranslation::query()->create([
            'contextual_help_entry_id' => $entry->id, 'locale' => $language, 'title' => $title, 'body' => "<p>{$title}</p>",
        ]);
    }
    ContextualHelpEntry::factory()->create(['page_key' => 'banks']);

    $title = $locale === 'it' ? 'Aiuto' : 'Help';

    $this->getJson(route('api.v1.contextual-help.index'))
        ->assertSuccessful()
        ->assertJsonCount(1, 'pages')
        ->assertJsonPath('pages.dashboard.title', $title)
        ->assertJsonPath('pages.dashboard.body', "<p>{$title}</p>")
        ->assertJsonPath('pages.dashboard.locale', $locale)
        ->assertJsonPath('pages.dashboard.knowledge_article', null);
})->with(['it', 'en']);

it('answers an empty object when no help is published', function () {
    expect($this->getJson(route('api.v1.contextual-help.index'))->assertSuccessful()->getContent())
        ->toBe('{"pages":{}}');
});

it('reads and saves the onboarding tour state', function () {
    expect($this->getJson(route('api.v1.onboarding.show'))->assertSuccessful()->getContent())
        ->toContain('"tours":{}')
        ->toContain('"enabled":true');

    $this->getJson(route('api.v1.onboarding.show'))->assertJsonPath('quick_start_show', true);
    createTestAccount($this->user, ['name' => 'With balance', 'opening_balance' => 10]);
    $this->getJson(route('api.v1.onboarding.show'))->assertJsonPath('quick_start_show', false);

    $this->postJson(route('api.v1.onboarding.update'), ['action' => 'complete', 'section' => 'transactions'])
        ->assertSuccessful()
        ->assertJsonPath('tours.transactions', 'completed');

    $this->getJson(route('api.v1.onboarding.show'))->assertJsonPath('tours.transactions', 'completed');
});

it('returns the options of the import row review form', function () {
    config()->set('features.imports.enabled', true);
    $account = createTestAccount($this->user, ['name' => 'Main']);
    $category = parityCategory($this->user, 'Food');
    $item = TrackedItem::query()->create(['user_id' => $this->user->id, 'name' => 'Bar', 'slug' => 'bar', 'is_active' => true]);
    $import = Import::query()->create([
        'user_id' => $this->user->id, 'account_id' => $account->id, 'status' => ImportStatusEnum::REVIEW_REQUIRED,
        'original_filename' => 'a.csv', 'stored_filename' => 'imports/a.csv', 'mime_type' => 'text/csv', 'source_type' => 'csv',
    ]);
    ImportRow::query()->create([
        'import_id' => $import->id, 'row_index' => 1, 'status' => 'needs_review', 'raw_payload' => [], 'parse_status' => 'parsed',
        'normalized_payload' => ['date' => '2026-06-10', 'type' => 'expense', 'amount' => 10, 'detail' => 'Coffee'],
    ]);

    $this->getJson(route('api.v1.imports.show', $import->uuid))
        ->assertSuccessful()
        ->assertJsonStructure(['rows' => [['uuid', 'can_edit_review', 'review_values' => ['account_id', 'category_uuid', 'tracked_item_uuid', 'destination_account_id']]]])
        ->assertJsonPath('destination_accounts.0', ['id' => $account->id, 'uuid' => $account->uuid, 'label' => 'Main'])
        ->assertJsonPath('categories.0.uuid', $category->uuid)
        ->assertJsonPath('reference_options.0.uuid', $item->uuid);
});

it('filters exchange rates by date and quote currency', function () {
    foreach ([['2026-03-01', 'USD'], ['2026-03-01', 'GBP'], ['2026-03-02', 'USD']] as [$date, $quote]) {
        ExchangeRate::query()->create([
            'rate_date' => $date, 'base_currency_code' => 'EUR', 'quote_currency_code' => $quote,
            'rate' => '1.1', 'source' => 'frankfurter', 'fetched_at' => now(),
        ]);
    }

    $this->getJson(route('api.v1.exchange-rates.index', ['rate_date' => '2026-03-01', 'quote_currency_code' => 'usd']))
        ->assertSuccessful()
        ->assertJsonCount(1, 'exchange_rates.data')
        ->assertJsonPath('filters.rate_date', '2026-03-01')
        ->assertJsonPath('filters.quote_currency_code', 'USD')
        ->assertJsonPath('exchange_rates.data.0.quote_currency_code', 'USD');
});

it('copies a personal category and reference into a shared account', function () {
    $account = createTestAccount($this->user, ['name' => 'Shared']);
    AccountMembership::query()->create([
        'account_id' => $account->id, 'user_id' => User::factory()->create()->id,
        'role' => AccountMembershipRoleEnum::EDITOR, 'status' => AccountMembershipStatusEnum::ACTIVE,
        'granted_by_user_id' => $this->user->id, 'joined_at' => now(),
    ]);
    $category = parityCategory($this->user, 'Food');
    $item = TrackedItem::query()->create(['user_id' => $this->user->id, 'name' => 'Bar', 'slug' => 'bar', 'is_active' => true]);
    $item->compatibleCategories()->attach($category->id);

    $this->postJson(route('api.v1.shared-categories.materialize', $account->uuid), ['source_category_uuid' => $category->uuid])
        ->assertSuccessful()
        ->assertJsonStructure(['message', 'location']);
    $this->postJson(route('api.v1.tracked-items.materialize', $account->uuid), ['source_tracked_item_uuid' => $item->uuid])
        ->assertSuccessful()
        ->assertJsonStructure(['message', 'location']);

    expect(Category::query()->sharedForAccount($account->id)->where('name', 'Food')->exists())->toBeTrue()
        ->and(TrackedItem::query()->where('account_id', $account->id)->where('name', 'Bar')->exists())->toBeTrue();
});

it('previews the logo of a website before the reference is created', function () {
    $preview = ['website_url' => 'https://acme.test/', 'domain' => 'acme.test', 'logo_url' => null, 'status' => 'unavailable'];
    $this->partialMock(WebsiteLogoService::class)->shouldReceive('preview')->once()->with('acme.test')->andReturn($preview);

    $this->postJson(route('api.v1.tracked-items.logo-preview'), ['website_url' => 'acme.test'])
        ->assertSuccessful()
        ->assertExactJson($preview);

    $this->postJson(route('api.v1.tracked-items.logo-preview'), [])->assertUnprocessable();
});
