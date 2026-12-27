<?php

use App\Enums\CommunicationChannelEnum;
use App\Enums\OutboundMessageStatusEnum;
use App\Models\Account;
use App\Models\AutomationRun;
use App\Models\Brand;
use App\Models\BrandCategory;
use App\Models\CommunicationCategory;
use App\Models\CommunicationTemplate;
use App\Models\ContextualHelpEntry;
use App\Models\DeviceToken;
use App\Models\KnowledgeArticle;
use App\Models\KnowledgeArticleTranslation;
use App\Models\KnowledgeSection;
use App\Models\OutboundMessage;
use App\Models\PushBroadcast;
use App\Models\RecurringEntry;
use App\Models\User;
use Database\Seeders\CommunicationCategorySeeder;
use Database\Seeders\CommunicationTemplateSeeder;
use Database\Seeders\NotificationTopicSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\PermissionRegistrar;

beforeEach(function () {
    app()[PermissionRegistrar::class]->forgetCachedPermissions();
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->admin = User::factory()->create(['name' => 'Root', 'email' => 'root@example.com']);
    $this->admin->assignRole('admin');
});

function g1SeedCommunications(): void
{
    test()->seed(NotificationTopicSeeder::class);
    test()->seed(CommunicationTemplateSeeder::class);
    test()->seed(CommunicationCategorySeeder::class);
}

function g1Activity(array $attributes): Activity
{
    $activity = new Activity;
    $activity->forceFill([
        'log_name' => 'g1',
        'description' => 'g1.event',
        'event' => 'g1',
        'properties' => [],
        ...$attributes,
    ])->save();

    return $activity;
}

/** Runs the callback once, right before the next database transaction opens. */
function g1BeforeNextTransaction(Closure $callback): void
{
    $done = false;

    DB::connection()->beforeStartingTransaction(function () use (&$done, $callback): void {
        if (! $done) {
            $done = true;
            $callback();
        }
    });
}

test('the activity log labels every kind of subject and formats array changes', function () {
    Activity::query()->delete();
    $account = createTestAccount($this->admin);
    $transaction = userTransaction($this->admin, $account, ['description' => 'Groceries']);
    $entry = RecurringEntry::query()->create([
        'user_id' => $this->admin->id, 'account_id' => $account->id, 'title' => 'Gym', 'direction' => 'expense', 'expected_amount' => 10,
        'currency' => 'EUR', 'entry_type' => 'recurring', 'status' => 'active', 'recurrence_type' => 'monthly', 'recurrence_interval' => 1,
        'start_date' => '2026-01-01', 'end_mode' => 'never', 'is_active' => true,
    ]);
    Activity::query()->delete();

    g1Activity(['subject_type' => $transaction->getMorphClass(), 'subject_id' => $transaction->id, 'created_at' => '2026-01-10 10:00:00']);
    g1Activity(['subject_type' => $entry->getMorphClass(), 'subject_id' => $entry->id, 'created_at' => '2026-01-09 10:00:00']);
    g1Activity(['subject_type' => Account::class, 'subject_id' => 999999, 'properties' => ['attributes' => ['name' => 'Gone account', 'tags' => ['a/b', 'è']]], 'created_at' => '2026-01-08 10:00:00']);
    g1Activity(['subject_type' => Account::class, 'subject_id' => 999998, 'created_at' => '2026-01-07 10:00:00']);
    g1Activity(['subject_type' => Account::class, 'subject_id' => 999997, 'created_at' => '2025-12-01 10:00:00']);

    $this->actingAs($this->admin)
        ->get(route('admin.activity-log', ['date_from' => '2026-01-01', 'date_to' => '2026-01-31']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->has('activities.data', 4)
            ->where('activities.data.0.subject.label', 'Groceries '.$transaction->fresh()->amount.' EUR')
            ->where('activities.data.1.subject.label', 'Gym')
            ->where('activities.data.2.subject.label', 'Gone account')
            ->where('activities.data.2.changes.1.new', '["a/b","è"]')
            ->where('activities.data.3.subject.label', 'Record #999998'));
});

test('automation runs filter by trigger and report dispatch failures to the operator', function () {
    $run = AutomationRun::query()->create([
        'uuid' => (string) Str::uuid(), 'pipeline' => 'recurring_pipeline', 'automation_key' => 'recurring_pipeline', 'status' => 'success', 'trigger_type' => 'manual', 'started_at' => now(),
    ]);
    AutomationRun::query()->create([
        'uuid' => (string) Str::uuid(), 'pipeline' => 'recurring_pipeline', 'automation_key' => 'recurring_pipeline', 'status' => 'success', 'trigger_type' => 'scheduled', 'started_at' => now(),
    ]);

    $this->actingAs($this->admin)
        ->get(route('admin.automation.index', ['trigger_type' => 'manual']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->has('runs.data', 1)->where('filters.trigger_type', 'manual'));

    $this->post(route('admin.automation.run', 'no_such_pipeline'))->assertRedirect()->assertSessionHas('error');
    $this->post(route('admin.automation.retry', $run))->assertRedirect()->assertSessionHas('error');

    expect(AutomationRun::query()->count())->toBe(2);
});

test('moving brands fails when the target category or a brand vanishes meanwhile', function (string $vanishes, string $field) {
    $category = BrandCategory::query()->create(['name' => 'Streaming']);
    $brand = Brand::factory()->create();
    g1BeforeNextTransaction(fn () => $vanishes === 'category' ? $category->delete() : $brand->delete());

    $this->actingAs($this->admin)
        ->post(route('admin.brands.move'), ['category_uuid' => $category->uuid, 'brand_uuids' => [$brand->uuid]])
        ->assertSessionHasErrors($field);
})->with([['category', 'category_uuid'], ['brand', 'brand_uuids']]);

test('saving a brand fails cleanly on conflicts created after validation', function (string $conflict, string $field) {
    BrandCategory::query()->create(['name' => 'Streaming']);
    $payload = ['name' => 'Acme', 'domain' => 'acme.example', 'category' => 'Streaming', 'is_published' => false];
    g1BeforeNextTransaction(fn () => match ($conflict) {
        'domain' => Brand::factory()->create(['name' => 'Other', 'domain' => 'acme.example']),
        'category' => BrandCategory::query()->delete(),
    });

    $this->actingAs($this->admin)
        ->post(route('admin.brands.store'), $payload)
        ->assertSessionHasErrors($field);

    expect(Brand::query()->where('name', 'Acme')->exists())->toBeFalse();
})->with([['domain', 'domain'], ['category', 'category']]);

test('a duplicate brand inserted during the save is reported on the name', function () {
    $done = false;
    Brand::creating(function (Brand $brand) use (&$done): void {
        if (! $done) {
            $done = true;
            $copy = $brand->replicate();
            $copy->uuid = (string) Str::uuid();
            $copy->saveQuietly();
        }
    });

    $this->actingAs($this->admin)
        ->post(route('admin.brands.store'), ['name' => 'Acme', 'domain' => 'acme.example', 'is_published' => false])
        ->assertSessionHasErrors(['name' => __('form_errors.a_brand_with_this_name_and_domain_already_exists')]);
});

test('communication categories can be searched and reject unusable channel templates', function () {
    g1SeedCommunications();
    $category = CommunicationCategory::query()->orderBy('id')->firstOrFail();

    $this->actingAs($this->admin)
        ->get(route('admin.communication-categories.index', ['search' => $category->key]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('categories.data.0.key', $category->key));

    $this->get(route('admin.communication-categories.index', ['search' => 'no-such-category']))
        ->assertInertia(fn (Assert $page) => $page->has('categories.data', 0));

    $this->patch(route('admin.communication-categories.channels.update', $category), [
        'channels' => [['value' => 'mail', 'enabled' => true, 'template_uuid' => (string) Str::uuid()]],
    ])->assertSessionHas('error');
});

test('outbound communications can be searched by their resolved content', function () {
    g1SeedCommunications();

    $this->actingAs($this->admin)
        ->get(route('admin.communications.outbound.index', ['search' => 'needle-not-there']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->has('outboundMessages.data', 0));

    expect(OutboundMessage::query()->count())->toBe(0);
});

test('locked communication templates refuse overrides and the override filter narrows the list', function () {
    g1SeedCommunications();
    $template = CommunicationTemplate::query()->orderBy('id')->firstOrFail();
    $template->forceFill(['is_system_locked' => true])->save();

    $this->actingAs($this->admin)
        ->get(route('admin.communication-templates.index', ['override_state' => 'with_override']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->has('templates.data', 0));

    $this->patch(route('admin.communication-templates.global-override.update', $template), ['subject_template' => 'x', 'title_template' => 'y', 'body_template' => 'z', 'is_active' => true])
        ->assertSessionHas('error');
    $this->post(route('admin.communication-templates.global-override.disable', $template))
        ->assertSessionHas('success');

    expect($template->overrides()->count())->toBe(0);
});

test('content editors load existing records', function () {
    $section = KnowledgeSection::factory()->create();
    $article = KnowledgeArticle::factory()->create(['section_id' => $section->id]);
    KnowledgeArticleTranslation::query()->create(['article_id' => $article->id, 'locale' => 'en', 'title' => 'English only', 'excerpt' => 'e', 'body' => '<p>b</p>']);
    $entry = ContextualHelpEntry::factory()->create(['knowledge_article_id' => $article->id]);

    $this->actingAs($this->admin)
        ->get(route('admin.knowledge-sections.edit', $section))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('admin/KnowledgeBase/Sections/Edit')->where('section.uuid', $section->uuid));

    $this->get(route('admin.knowledge-articles.edit', $article))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('admin/KnowledgeBase/Articles/Edit')->where('article.uuid', $article->uuid));

    $this->get(route('admin.contextual-help.edit', $entry))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('admin/ContextualHelp/Edit')
            ->where('entry.uuid', $entry->uuid)
            ->where('knowledgeArticles.0.title', 'English only'));
});

test('a push broadcast to a user without devices is refused', function () {
    config()->set('features.push_notifications.enabled', true);
    $user = User::factory()->create();

    $this->actingAs($this->admin)
        ->post(route('admin.push-broadcasts.store'), ['title' => 'T', 'body' => 'B', 'target_mode' => 'single', 'target_user_uuid' => $user->uuid])
        ->assertSessionHasErrors(['target_user_uuid' => __('admin.pushBroadcasts.form.errors.targetUserUnavailable')]);

    expect(PushBroadcast::query()->count())->toBe(0);
});

test('an opt-in reminder is refused for a user who already receives push messages', function () {
    config()->set('features.push_notifications.enabled', true);
    $user = User::factory()->create();
    DeviceToken::factory()->for($user)->create(['platform' => 'web', 'is_active' => true, 'last_seen_at' => now()]);

    $this->actingAs($this->admin)
        ->post(route('admin.push-broadcasts.reminders.store'), ['user_uuid' => $user->uuid])
        ->assertSessionHasErrors(['user_uuid' => __('admin.pushBroadcasts.flash.reminderNotNeeded')]);
});

test('an unparseable activity log date is rejected instead of crashing', function () {
    $this->actingAs($this->admin)
        ->get(route('admin.activity-log', ['date_from' => 'banana']))
        ->assertRedirect()
        ->assertSessionHasErrors('date_from');
});

test('outbound communications can be searched by the recipient surname', function () {
    g1SeedCommunications();
    $recipient = User::factory()->create(['surname' => 'Quaglia']);
    OutboundMessage::query()->create([
        'communication_category_id' => CommunicationCategory::query()->value('id'),
        'channel' => CommunicationChannelEnum::MAIL,
        'status' => OutboundMessageStatusEnum::SENT,
        'recipient_type' => $recipient->getMorphClass(),
        'recipient_id' => $recipient->id,
        'body_resolved' => 'Body',
        'context_type' => $recipient->getMorphClass(),
        'context_id' => $recipient->id,
        'payload_snapshot' => [],
    ]);

    $this->actingAs($this->admin)
        ->get(route('admin.communications.outbound.index', ['search' => 'Quagli']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->has('outboundMessages.data', 1));

    $this->get(route('admin.communications.outbound.index', ['search' => 'Fagiano']))
        ->assertInertia(fn (Assert $page) => $page->has('outboundMessages.data', 0));
});
