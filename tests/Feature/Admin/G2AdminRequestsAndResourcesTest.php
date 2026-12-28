<?php

use App\Enums\AutomationRunStatusEnum;
use App\Enums\AutomationTriggerTypeEnum;
use App\Enums\CommunicationChannelEnum;
use App\Enums\OutboundMessageStatusEnum;
use App\Http\Requests\Admin\RunAutomationPipelineRequest;
use App\Http\Requests\Admin\UpdateCommunicationCategoryChannelsRequest;
use App\Models\AutomationRun;
use App\Models\ChangelogRelease;
use App\Models\CommunicationCategory;
use App\Models\CommunicationTemplate;
use App\Models\ContextualHelpEntry;
use App\Models\KnowledgeArticle;
use App\Models\KnowledgeSection;
use App\Models\OutboundMessage;
use App\Models\User;
use Database\Seeders\CommunicationCategorySeeder;
use Database\Seeders\CommunicationTemplateSeeder;
use Database\Seeders\NotificationTopicSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\PermissionRegistrar;

beforeEach(function () {
    app()[PermissionRegistrar::class]->forgetCachedPermissions();
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->seed(NotificationTopicSeeder::class);
    $this->seed(CommunicationTemplateSeeder::class);
    $this->seed(CommunicationCategorySeeder::class);
});

function g2Admin(): User
{
    $user = User::factory()->create();
    $user->assignRole('admin');

    return $user;
}

function g2PreviewPayload(array $overrides = []): array
{
    return [
        'category_uuid' => CommunicationCategory::query()->where('key', 'user.welcome_after_verification')->value('uuid'),
        'channels' => ['mail'],
        'recipient_uuids' => [User::factory()->create()->uuid],
        'locale' => 'recipient',
        'content_mode' => 'template',
        ...$overrides,
    ];
}

it('rejects unavailable channels, unknown recipients and empty custom bodies in the composer preview', function () {
    $this->actingAs(g2Admin())
        ->postJson(route('admin.communications.compose.preview'), g2PreviewPayload([
            'channels' => ['mail', 'sms'],
            'recipient_uuids' => [(string) Str::uuid()],
            'content_mode' => 'custom',
            'custom_content' => ['body' => ''],
        ]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['channels.1', 'recipient_uuids', 'custom_content.body']);
});

it('previews with the explicitly requested locale instead of the recipient one', function () {
    $recipient = User::factory()->create(['locale' => 'it']);

    $english = $this->actingAs(g2Admin())
        ->postJson(route('admin.communications.compose.preview'), g2PreviewPayload(['recipient_uuids' => [$recipient->uuid], 'locale' => 'en']))
        ->assertOk()->json('data');
    $italian = $this->postJson(route('admin.communications.compose.preview'), g2PreviewPayload(['recipient_uuids' => [$recipient->uuid]]))
        ->assertOk()->json('data');

    expect($english)->not->toEqual($italian);
});

it('denies automation pipeline runs to guests and non admins', function () {
    $request = new RunAutomationPipelineRequest;
    expect($request->authorize())->toBeFalse();

    $request->setUserResolver(fn () => User::factory()->create());
    expect($request->authorize())->toBeFalse();

    $admin = g2Admin();
    $request->setUserResolver(fn () => $admin);
    expect($request->authorize())->toBeTrue();
});

it('validates channel values and templates when updating a category', function () {
    $category = CommunicationCategory::query()->where('key', 'user.welcome_after_verification')->firstOrFail();

    $this->actingAs(g2Admin())
        ->patch(route('admin.communication-categories.channels.update', $category->uuid), [
            'channels' => [
                ['value' => 'pigeon', 'enabled' => true],
                ['value' => 'mail', 'enabled' => true, 'template_uuid' => null],
            ],
        ])
        ->assertSessionHasErrors(['channels.0.value', 'channels.1.template_uuid']);
});

it('fails closed when a category channel update has no bound category', function () {
    $request = UpdateCommunicationCategoryChannelsRequest::create('/', 'PATCH', ['channels' => [['value' => 'mail', 'enabled' => false]]]);
    $validator = Validator::make($request->all(), []);
    $request->withValidator($validator);

    expect($validator->errors()->keys())->toBe(['channels'])
        ->and(fn () => $request->category())->toThrow(RuntimeException::class);
});

it('rejects unparsable and already taken changelog versions', function () {
    $admin = g2Admin();
    ChangelogRelease::factory()->create(['version_label' => '2.0.0', 'channel' => 'stable']);

    $this->actingAs($admin)
        ->post(route('admin.changelog.store'), ['version_label' => 'not a version', 'channel' => 'stable'])
        ->assertSessionHasErrors(['version_label' => __('validation.regex', ['attribute' => 'version_label'])]);

    $this->post(route('admin.changelog.store'), ['version_label' => '2.0.0', 'channel' => 'stable'])
        ->assertSessionHasErrors(['version_label' => __('admin.changelog.validation.versionTaken')]);
});

it('lists changelog releases in the admin index', function () {
    $release = ChangelogRelease::factory()->create(['version_label' => '3.1.0', 'channel' => 'stable', 'sort_order' => 7]);
    $release->translations()->create(['locale' => 'it', 'title' => 'Titolo', 'summary' => 's']);

    $this->actingAs(g2Admin())
        ->get(route('admin.changelog.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('releases.data.0.uuid', $release->uuid)
            ->where('releases.data.0.version_label', '3.1.0')
            ->where('releases.data.0.sort_order', 7)
            ->where('releases.data.0.title', 'Titolo'));
});

it('rejects duplicated and missing translation locales', function (string $route) {
    $errors = $this->actingAs(g2Admin())
        ->post(route($route), ['translations' => [['locale' => 'it'], ['locale' => 'it']]])
        ->assertSessionHasErrors('translations')
        ->baseResponse->getSession()->get('errors')->get('translations');

    expect($errors)->toContain(__('admin.knowledge.validation.duplicate_locale'))
        ->toContain(__('admin.knowledge.validation.missing_locale', ['locale' => 'EN']));
})->with([
    'admin.contextual-help.store',
    'admin.knowledge-articles.store',
    'admin.knowledge-sections.store',
]);

it('exposes the linked article in the contextual help editor, preferring the italian title', function () {
    $section = KnowledgeSection::factory()->create();
    $article = KnowledgeArticle::factory()->create(['section_id' => $section->id]);
    $article->translations()->create(['locale' => 'en', 'title' => 'English', 'body' => 'b']);
    $article->translations()->create(['locale' => 'it', 'title' => 'Italiano', 'body' => 'b']);
    $entry = ContextualHelpEntry::factory()->create(['knowledge_article_id' => $article->id]);
    $entry->translations()->delete();
    $entry->translations()->create(['locale' => 'it', 'title' => 'Aiuto', 'body' => 'x']);
    $entry->translations()->create(['locale' => 'en', 'title' => 'Help', 'body' => 'y']);

    $this->actingAs(g2Admin())
        ->get(route('admin.contextual-help.edit', $entry->uuid))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('entry.uuid', $entry->uuid)
            ->where('entry.translations.0.locale', 'en')
            ->where('entry.translations.1.title', 'Aiuto')
            ->where('entry.knowledge_article.title', 'Italiano'));
});

it('falls back to the first available translation of a linked article without italian', function () {
    $article = KnowledgeArticle::factory()->create(['section_id' => KnowledgeSection::factory()->create()->id]);
    $article->translations()->create(['locale' => 'en', 'title' => 'English only', 'body' => 'b']);
    $entry = ContextualHelpEntry::factory()->create(['knowledge_article_id' => $article->id]);

    $this->actingAs(g2Admin())
        ->get(route('admin.contextual-help.edit', $entry->uuid))
        ->assertInertia(fn (Assert $page) => $page->where('entry.knowledge_article.title', 'English only'));
});

it('reports a backup artifact without a path as unavailable on the configured disk', function () {
    config(['automation.backups.disk' => 'g2-disk']);
    $run = AutomationRun::query()->create([
        'automation_key' => 'full_backup',
        'pipeline' => 'full_backup',
        'status' => AutomationRunStatusEnum::FAILED,
        'trigger_type' => AutomationTriggerTypeEnum::MANUAL,
    ]);

    $this->actingAs(g2Admin())
        ->get(route('admin.automation.show', $run))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('run.backup_artifact.disk', 'g2-disk')
            ->where('run.backup_artifact.path', null)
            ->where('run.backup_artifact.is_available', false)
            ->where('run.is_retryable', true));
});

it('falls back to the recipient snapshot when the outbound recipient no longer exists', function () {
    $message = OutboundMessage::query()->create([
        'communication_category_id' => CommunicationCategory::query()->value('id'),
        'channel' => CommunicationChannelEnum::MAIL,
        'status' => OutboundMessageStatusEnum::SENT,
        'recipient_type' => User::class,
        'recipient_id' => 999999,
        'body_resolved' => 'Body',
        'context_type' => User::class,
        'context_id' => 999999,
        'payload_snapshot' => ['recipient' => ['email' => 'gone@example.com']],
    ]);
    $expected = ['uuid' => null, 'label' => 'gone@example.com', 'email' => 'gone@example.com', 'type' => 'Email'];
    $admin = g2Admin();

    $this->actingAs($admin)
        ->get(route('admin.communications.outbound.index'))
        ->assertInertia(fn (Assert $page) => $page->where('outboundMessages.data.0.recipient', $expected));
    $this->get(route('admin.communications.outbound.show', $message->uuid))
        ->assertInertia(fn (Assert $page) => $page->where('outboundMessage.recipient', $expected));
});

it('shows a template without a subject', function () {
    $template = CommunicationTemplate::query()->whereNull('subject_template')->firstOrFail();

    $this->actingAs(g2Admin())
        ->get(route('admin.communication-templates.show', $template->uuid))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('template.base_template.subject_template', null)
            ->where('template.uuid', $template->uuid));
});
