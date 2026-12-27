<?php

use App\Data\Communication\ComposedCommunicationData;
use App\Enums\CommunicationChannelEnum;
use App\Enums\NotificationAudienceEnum;
use App\Enums\NotificationChannelEnum;
use App\Enums\NotificationPreferenceModeEnum;
use App\Enums\OutboundMessageStatusEnum;
use App\Jobs\DeliverOutboundMessageJob;
use App\Models\CommunicationCategory;
use App\Models\CommunicationCategoryChannelTemplate;
use App\Models\CommunicationTemplate;
use App\Models\NotificationTopic;
use App\Models\OutboundMessage;
use App\Models\User;
use App\Notifications\DeliveredOutboundMailNotification;
use App\Services\Communication\CommunicationCategoryChannelService;
use App\Services\Communication\CommunicationCategoryTemplateResolver;
use App\Services\Communication\CommunicationComposerService;
use App\Services\Communication\CommunicationContextResolverRegistry;
use App\Services\Communication\CommunicationDispatchService;
use App\Services\Communication\CommunicationService;
use App\Services\Communication\CommunicationTemplateRenderer;
use App\Services\Communication\CommunicationTemplateResolver;
use App\Services\Communication\ContextResolvers\AccountInvitationCommunicationContextResolver;
use App\Services\Communication\ContextResolvers\UserCommunicationContextResolver;
use App\Services\Communication\ManualCommunicationCatalogService;
use App\Services\Communication\NotificationPreferenceResolver;
use App\Services\Communication\NotificationRecipientResolver;
use App\Services\Communication\OutboundMessageDeliveryService;
use App\Services\Communication\UserNotificationInboxService;
use Database\Seeders\CommunicationCategorySeeder;
use Database\Seeders\CommunicationTemplateSeeder;
use Database\Seeders\NotificationTopicSeeder;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;

beforeEach(function () {
    $this->seed(NotificationTopicSeeder::class);
    $this->seed(CommunicationTemplateSeeder::class);
    $this->seed(CommunicationCategorySeeder::class);
});

function g5Category(string $key): CommunicationCategory
{
    return CommunicationCategory::query()->where('key', $key)->firstOrFail();
}

function g5Topic(array $attributes): NotificationTopic
{
    return NotificationTopic::query()->create([
        'key' => 'g5_'.Str::random(8),
        'name' => 'G5 topic',
        'audience' => NotificationAudienceEnum::USER,
        'supports_email' => true,
        'supports_in_app' => true,
        'supports_sms' => true,
        'default_email_enabled' => true,
        'default_in_app_enabled' => true,
        'default_sms_enabled' => true,
        'is_user_configurable' => false,
        'is_active' => true,
        'preference_mode' => NotificationPreferenceModeEnum::MANDATORY,
        ...$attributes,
    ]);
}

function g5Message(array $attributes): OutboundMessage
{
    return OutboundMessage::query()->create([
        'communication_category_id' => g5Category('user.welcome_after_verification')->id,
        'channel' => CommunicationChannelEnum::MAIL,
        'status' => OutboundMessageStatusEnum::QUEUED,
        'subject_resolved' => 'Subject',
        'body_resolved' => 'Body',
        'payload_snapshot' => [],
        ...$attributes,
    ]);
}

it('loads default mappings lazily and ignores a mapping without a channel', function () {
    $service = app(CommunicationCategoryChannelService::class);
    $category = g5Category('user.welcome_after_verification');

    expect($category->relationLoaded('channelTemplates'))->toBeFalse()
        ->and($service->defaultMappings($category))->toHaveCount(2);

    $category->setRelation('channelTemplates', $category->channelTemplates()->getRelated()->newCollection([
        new CommunicationCategoryChannelTemplate(['is_default' => true, 'is_active' => true]),
    ]));

    expect($service->activeDefaultMappings($category))->toBeEmpty();
});

it('refuses manual sends for inactive, admin only and non user categories', function () {
    $service = app(CommunicationCategoryChannelService::class);
    $category = g5Category('user.welcome_after_verification');

    expect($service->availableForManualSend($category))->toBeTrue();

    foreach ([
        ['is_active' => false],
        ['audience' => NotificationAudienceEnum::ADMIN],
        ['context_type' => 'import'],
    ] as $override) {
        expect($service->availableForManualSend($category->replicate()->setRelations([])->fill($override)))->toBeFalse();
    }
});

it('offers no templates for an unknown channel and rejects invalid channel sync payloads', function () {
    $service = app(CommunicationCategoryChannelService::class);
    $category = g5Category('user.welcome_after_verification');
    $template = CommunicationTemplate::query()->where('key', 'welcome_after_verification_database')->firstOrFail();

    expect($service->templateOptionsForChannel('pigeon'))->toBeEmpty()
        ->and(fn () => $service->syncDefaultMappings($category, [['value' => 'pigeon', 'enabled' => true, 'template_uuid' => null]]))
        ->toThrow(InvalidArgumentException::class, 'Unsupported channel [pigeon].')
        ->and(fn () => $service->syncDefaultMappings($category, [['value' => 'sms', 'enabled' => true, 'template_uuid' => $template->uuid]]))
        ->toThrow(InvalidArgumentException::class, __('admin.communication_categories.validation.channel_globally_unavailable', ['channel' => 'SMS']))
        ->and(fn () => $service->syncDefaultMappings($category, [['value' => 'mail', 'enabled' => true, 'template_uuid' => $template->uuid]]))
        ->toThrow(InvalidArgumentException::class, __('admin.communication_categories.validation.template_invalid', ['channel' => 'Email']));
});

it('fails to resolve a category template when category or mapping is missing', function () {
    $resolver = app(CommunicationCategoryTemplateResolver::class);

    expect(fn () => $resolver->resolve('missing.category', CommunicationChannelEnum::MAIL))
        ->toThrow(InvalidArgumentException::class, 'does not exist or is not active')
        ->and(fn () => $resolver->resolve('user.welcome_after_verification', CommunicationChannelEnum::SMS))
        ->toThrow(InvalidArgumentException::class, 'No active default template mapping');
});

it('composes in the locale declared by a plain context object', function () {
    app()->setLocale('en');

    $model = (object) [
        'uuid' => 'u', 'name' => 'Ada', 'surname' => 'Rossi', 'email' => 'ada@example.com',
        'base_currency_code' => 'EUR', 'locale' => 'it',
    ];

    $composed = app(CommunicationComposerService::class)
        ->compose('user.welcome_after_verification', CommunicationChannelEnum::MAIL, $model);

    expect($composed->subject)->toBe(__('notifications.topics.welcome_after_verification.subject', [], 'it'))
        ->and(app()->getLocale())->toBe('en');
});

it('uses injected context resolvers and rejects unsupported context types', function () {
    $registry = new CommunicationContextResolverRegistry([new UserCommunicationContextResolver]);

    expect($registry->for('user'))->toBeInstanceOf(UserCommunicationContextResolver::class)
        ->and(fn () => $registry->for('import'))
        ->toThrow(InvalidArgumentException::class, 'context type [import]');
});

it('describes the account invitation variables', function () {
    $variables = (new AccountInvitationCommunicationContextResolver)->availableVariables();

    expect(array_column($variables, 'key'))->toContain('inviter_name', 'invitation_accept_url', 'invitation_expiry_notice')
        ->and($variables)->each->toHaveKeys(['key', 'label', 'example']);
});

it('rejects dispatch for unknown categories', function () {
    $service = app(CommunicationDispatchService::class);
    $user = User::factory()->create();

    expect(fn () => $service->dispatchForUserCategory('nope', $user, $user))->toThrow(InvalidArgumentException::class, '[nope]')
        ->and(fn () => $service->dispatchManualCategory('nope', CommunicationChannelEnum::MAIL, $user, $user))->toThrow(InvalidArgumentException::class, '[nope]')
        ->and(fn () => $service->dispatchManualCategoryToMailAddress('nope', 'a@example.com', $user))->toThrow(InvalidArgumentException::class, '[nope]')
        ->and(OutboundMessage::query()->count())->toBe(0);
});

it('falls back to default channels when no preference topic applies', function (string $mode) {
    Queue::fake();
    $category = g5Category('user.welcome_after_verification');
    $category->update(['preference_mode' => $mode]);
    $user = User::factory()->create();

    $messages = app(CommunicationDispatchService::class)->dispatchForUserCategory($category->key, $user, $user);

    expect(collect($messages)->map(fn ($message) => $message->channel->value)->sort()->values()->all())
        ->toBe(['database', 'mail']);
    Queue::assertPushed(DeliverOutboundMessageJob::class, 2);
})->with([
    NotificationPreferenceModeEnum::USER_CONFIGURABLE->value,
    NotificationPreferenceModeEnum::ADMIN_CONFIGURABLE->value,
]);

it('maps string preference channels and drops unsupported ones', function () {
    Queue::fake();

    $this->mock(NotificationPreferenceResolver::class)
        ->shouldReceive('resolveChannels')->once()->andReturn(['database', 'sms']);

    g5Category('reminders.recurring_due')->update(['preference_mode' => NotificationPreferenceModeEnum::USER_CONFIGURABLE]);
    $user = User::factory()->create();
    $category = g5Category('reminders.recurring_due');
    $this->mock(CommunicationComposerService::class)
        ->shouldReceive('compose')->once()
        ->withArgs(fn (string $key, CommunicationChannelEnum $channel) => $channel === CommunicationChannelEnum::DATABASE)
        ->andReturn(new ComposedCommunicationData(
            category: $category,
            channel: CommunicationChannelEnum::DATABASE,
            template: CommunicationTemplate::query()->where('key', 'welcome_after_verification_database')->firstOrFail(),
            override: null,
            context: [],
            subject: null,
            title: 'T',
            body: 'B',
            ctaLabel: null,
            ctaUrl: null,
        ));

    $messages = app(CommunicationDispatchService::class)->dispatchForUserCategory($category->key, $user, $user);

    expect($messages)->toHaveCount(1)
        ->and($messages[0]->channel)->toBe(CommunicationChannelEnum::DATABASE);
});

it('rejects preparing an unknown notification topic', function () {
    expect(fn () => app(CommunicationService::class)->prepare('missing_topic'))
        ->toThrow(InvalidArgumentException::class, '[missing_topic]');
});

it('interpolates scalar payload values in cta urls only', function () {
    $rendered = app(CommunicationTemplateRenderer::class)->render(
        ['cta_url_template' => '/imports/{id}?x={list}'],
        ['id' => 7, 'list' => ['a']],
    );

    expect($rendered['cta_url'])->toBe('/imports/7?x={list}');
});

it('rejects an inactive template key', function () {
    CommunicationTemplate::query()->where('key', 'welcome_after_verification_mail')->update(['is_active' => false]);

    expect(fn () => app(CommunicationTemplateResolver::class)->resolveByTemplateKey('welcome_after_verification_mail'))
        ->toThrow(InvalidArgumentException::class, 'is not active');
});

it('exposes manual catalog channels and finds only non admin recipients', function () {
    $catalog = app(ManualCommunicationCatalogService::class);
    $category = g5Category('user.welcome_after_verification');
    $user = User::factory()->create();
    $admin = User::factory()->create();
    $admin->assignRole(Role::findOrCreate('admin'));

    expect($catalog->displayChannelValues())->toBe(['mail', 'database', 'sms', 'telegram'])
        ->and($catalog->selectableChannelValues($category))->toEqualCanonicalizing(['mail', 'database'])
        ->and($catalog->fixedChannelValue($category))->toBeNull()
        ->and($catalog->findRecipientByUuid($user->uuid)?->is($user))->toBeTrue()
        ->and($catalog->findRecipientByUuid($admin->uuid))->toBeNull();
});

it('resolves preference channels per topic mode', function () {
    $resolver = app(NotificationPreferenceResolver::class);
    $user = User::factory()->create();
    $all = [NotificationChannelEnum::EMAIL, NotificationChannelEnum::IN_APP, NotificationChannelEnum::SMS];

    expect($resolver->resolveChannels($user, g5Topic(['is_active' => false])))->toBe([])
        ->and($resolver->resolveChannels($user, g5Topic([])))->toBe($all)
        ->and($resolver->resolveChannels($user, g5Topic(['preference_mode' => NotificationPreferenceModeEnum::SYSTEM])))->toBe($all)
        ->and($resolver->resolveChannels($user, g5Topic(['preference_mode' => NotificationPreferenceModeEnum::USER_CONFIGURABLE])))->toBe($all)
        ->and($resolver->allowsAnyChannel($user, g5Topic([])))->toBeTrue()
        ->and($resolver->allowsAnyChannel($user, g5Topic(['is_active' => false])))->toBeFalse();
});

it('resolves recipients by audience', function () {
    $resolver = app(NotificationRecipientResolver::class);
    $user = User::factory()->create();
    $admin = User::factory()->create();
    $admin->assignRole(Role::findOrCreate('admin'));
    $userTopic = g5Topic([]);

    expect($resolver->resolveRecipients($userTopic, [$user, 'junk'])->all())->toBe([$user])
        ->and($resolver->resolveRecipients($userTopic))->toBeEmpty()
        ->and($resolver->resolveRecipients(g5Topic(['audience' => NotificationAudienceEnum::BOTH]), [$user, $admin])->pluck('id')->all())
        ->toBe([$user->id, $admin->id]);
});

it('leaves non queued messages untouched', function () {
    Notification::fake();
    $user = User::factory()->create();
    $message = g5Message([
        'status' => OutboundMessageStatusEnum::SKIPPED,
        'recipient_type' => $user->getMorphClass(),
        'recipient_id' => $user->id,
        'context_type' => $user->getMorphClass(),
        'context_id' => $user->id,
    ]);

    expect(app(OutboundMessageDeliveryService::class)->deliver($message)->status)->toBe(OutboundMessageStatusEnum::SKIPPED);
    Notification::assertNothingSent();
});

it('sends an address message to that address even when its context is a user', function () {
    Queue::fake();
    Notification::fake();
    $user = User::factory()->create(['email' => 'owner@example.com']);

    $message = app(CommunicationDispatchService::class)
        ->dispatchManualCategoryToMailAddress('user.welcome_after_verification', 'other@example.com', $user);
    app(OutboundMessageDeliveryService::class)->deliver($message);

    Notification::assertNotSentTo($user, DeliveredOutboundMailNotification::class);
    Notification::assertSentOnDemand(
        DeliveredOutboundMailNotification::class,
        fn ($notification, array $channels, AnonymousNotifiable $notifiable) => $notifiable->routes['mail'] === 'other@example.com',
    );
});

it('uses the context email for non user recipients and fails without one', function () {
    Notification::fake();
    $service = app(OutboundMessageDeliveryService::class);
    $category = g5Category('user.welcome_after_verification');
    $user = User::factory()->create(['email' => 'context@example.com']);
    $attributes = ['recipient_type' => $category->getMorphClass(), 'recipient_id' => $category->id];

    $service->deliver(g5Message([...$attributes, 'context_type' => $user->getMorphClass(), 'context_id' => $user->id]));
    Notification::assertSentOnDemand(
        DeliveredOutboundMailNotification::class,
        fn ($notification, array $channels, AnonymousNotifiable $notifiable) => $notifiable->routes['mail'] === 'context@example.com',
    );

    $undeliverable = g5Message([...$attributes, 'context_type' => $category->getMorphClass(), 'context_id' => $category->id]);

    expect(fn () => $service->deliver($undeliverable))->toThrow(InvalidArgumentException::class)
        ->and($undeliverable->fresh()->status)->toBe(OutboundMessageStatusEnum::FAILED);
});

it('returns false when marking a missing notification as read', function () {
    expect(app(UserNotificationInboxService::class)->markAsRead(User::factory()->create(), (string) Str::uuid()))->toBeFalse();
});
