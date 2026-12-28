<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\DestroyPushDeviceTokenRequest;
use App\Http\Requests\Settings\NotificationPreferencesUpdateRequest;
use App\Http\Requests\Settings\ProfileDeleteRequest;
use App\Http\Requests\Settings\ProfileUpdateRequest;
use App\Http\Requests\Settings\ShowPushDeviceStatusRequest;
use App\Http\Requests\Settings\StorePushDeviceTokenRequest;
use App\Http\Requests\Settings\TestPushDeviceRequest;
use App\Models\CommunicationCategory;
use App\Models\DeviceToken;
use App\Models\NotificationTopic;
use App\Models\User;
use App\Models\UserNotificationPreference;
use App\Services\Auth\ActiveSessionService;
use App\Services\Billing\ProfileSupportSummaryService;
use App\Services\Communication\CommunicationPreferenceCatalog;
use App\Services\Push\DeviceTokenService;
use App\Services\Push\PushNotificationService;
use App\Services\UserSettingsService;
use App\Supports\Currency\CurrencySupport;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ProfileController extends Controller
{
    public function __construct(
        protected CommunicationPreferenceCatalog $preferenceCatalog,
        protected ActiveSessionService $activeSessionService,
        protected ProfileSupportSummaryService $profileSupportSummaryService,
    ) {}

    /**
     * Show the user's profile settings page.
     */
    public function edit(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();
        $canUpdateBaseCurrency = $user->canChangeBaseCurrency();

        return Inertia::render('settings/Profile', [
            'mustVerifyEmail' => $request->user() instanceof MustVerifyEmail,
            'status' => $request->session()->get('status'),
            'preferences' => [
                'locale' => $user->locale,
                'format_locale' => $user->format_locale,
                'number_thousands_separator' => $user->number_thousands_separator ?: '.',
                'number_decimal_separator' => $user->number_decimal_separator ?: ',',
                'date_format' => $user->date_format ?: 'D MMM YYYY',
                'base_currency_code' => $user->base_currency_code,
                'can_update_base_currency' => $canUpdateBaseCurrency,
                'base_currency_lock_message' => $canUpdateBaseCurrency
                    ? null
                    : __('settings.profile.currency_locked_after_transactions'),
            ],
            'notification_preferences' => $this->notificationPreferencesPayload($user),
            'active_sessions' => [
                'current_session_id' => $request->session()->getId(),
                'items' => $this->activeSessionService->forUser(
                    $user,
                    $request->session()->getId(),
                ),
            ],
            'support' => $this->profileSupportSummaryService->forUser($user),
            'options' => [
                'locales' => collect(config('locales.supported', []))
                    ->map(
                        fn (array $locale): array => [
                            'code' => $locale['code'],
                            'label' => $locale['label'],
                        ]
                    )
                    ->values()
                    ->all(),
                'format_locales' => collect(config('currencies.format_locales', []))
                    ->map(
                        fn (string $label, string $code): array => [
                            'code' => $code,
                            'label' => $label,
                        ]
                    )
                    ->values()
                    ->all(),
                'number_thousands_separators' => collect(config('currencies.format_preferences.thousands_separators', []))
                    ->map(
                        fn (string $value, string $key): array => [
                            'key' => $key,
                            'value' => $value,
                        ]
                    )
                    ->values()
                    ->all(),
                'number_decimal_separators' => collect(config('currencies.format_preferences.decimal_separators', []))
                    ->map(
                        fn (string $value, string $key): array => [
                            'key' => $key,
                            'value' => $value,
                        ]
                    )
                    ->values()
                    ->all(),
                'date_formats' => collect(config('currencies.format_preferences.date_formats', []))
                    ->map(
                        fn (string $value): array => [
                            'value' => $value,
                        ]
                    )
                    ->values()
                    ->all(),
                'base_currencies' => collect(app(CurrencySupport::class)->options())
                    ->map(
                        fn (array $currency): array => [
                            'code' => $currency['code'],
                            'name' => $currency['name'],
                            'symbol' => $currency['symbol'],
                            'label' => sprintf(
                                '%s — %s (%s)',
                                $currency['code'],
                                $currency['name'],
                                $currency['symbol']
                            ),
                        ]
                    )
                    ->values()
                    ->all(),
            ],
        ]);
    }

    /**
     * Update the user's profile information.
     */
    public function update(ProfileUpdateRequest $request): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $validated = $request->validated();

        $user->fill(Arr::only($validated, [
            'name',
            'surname',
            'email',
            'format_locale',
            'number_thousands_separator',
            'number_decimal_separator',
            'date_format',
        ]));

        if ($user->isDirty('email')) {
            $user->email_verified_at = null;
        }

        $user->save();

        if ($request->boolean('avatar_remove')) {
            $user->removeAvatar();
        } elseif ($request->hasFile('avatar_image')) {
            $user->replaceAvatar($request->file('avatar_image'));
        }

        return to_route('profile.edit');
    }

    public function avatar(Request $request, User $user): StreamedResponse
    {
        /** @var User $authenticatedUser */
        $authenticatedUser = $request->user();

        abort_unless(
            $authenticatedUser->is($user) || $authenticatedUser->isAdmin(),
            403,
        );

        abort_unless(
            is_string($user->avatar_path) && $user->avatar_path !== '',
            404,
        );

        abort_unless(Storage::disk('public')->exists($user->avatar_path), 404);

        return Storage::disk('public')->response($user->avatar_path);
    }

    public function updateNotificationPreferences(NotificationPreferencesUpdateRequest $request): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $categories = $this->configurableCategories()->get()->keyBy('uuid');

        foreach ($request->validated('categories', []) as $categoryPreference) {
            /** @var CommunicationCategory $category */
            $category = $categories->get($categoryPreference['uuid']);

            $topicKey = $this->preferenceCatalog->topicKeyForCategory($category->key);
            $topic = NotificationTopic::query()->where('key', $topicKey)->first();

            if (! $topic instanceof NotificationTopic) {
                continue;
            }

            $availableChannels = $this->preferenceCatalog->availableChannels($category);

            $payload = [
                'email_enabled' => $availableChannels['email']
                    ? (bool) ($categoryPreference['email_enabled'] ?? false)
                    : false,
                'in_app_enabled' => $availableChannels['in_app']
                    ? (bool) ($categoryPreference['in_app_enabled'] ?? false)
                    : false,
                'sms_enabled' => false,
            ];

            UserNotificationPreference::query()->updateOrCreate(
                [
                    'user_id' => $user->id,
                    'notification_topic_id' => $topic->id,
                ],
                $payload,
            );
        }

        if (config('features.push_notifications.enabled')) {
            $this->storePushPreference(
                $user,
                (bool) data_get($request->validated(), 'push.enabled', true),
                $request->validated('push.daily_expense_reminder_enabled'),
            );
        }

        return back()->with('success', __('settings.profile.notification_preferences_updated'));
    }

    public function storePushToken(
        StorePushDeviceTokenRequest $request,
        DeviceTokenService $deviceTokenService,
    ): JsonResponse {
        /** @var User $user */
        $user = $request->user();

        return DB::transaction(function () use ($request, $deviceTokenService, $user): JsonResponse {
            User::query()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();
            $user->unsetRelation('settings');
            $storedDevice = $deviceTokenService->deviceTokenForBrowser(
                $user,
                $request->string('device_identifier')->toString() ?: null,
                $request->string('token')->toString(),
                $request->string('platform')->toString(),
            );

            if ($request->boolean('automatic') && (
                ! $user->pushNotificationsEnabled()
                || $storedDevice === null
                || $storedDevice->invalidation_reason === 'user_disabled'
            )) {
                return response()->json(['push' => ['current_device_enabled' => false]]);
            }

            $deviceRegistration = $deviceTokenService->registerCurrentDevice(
                $user,
                $request->string('token')->toString(),
                $request->string('platform')->toString(),
                $request->string('locale')->toString() ?: null,
                $request->string('device_identifier')->toString() ?: null,
                $request->string('service_worker_version')->toString() ?: null,
            );

            $request->session()->put('push_device_token_uuid', $deviceRegistration['device_token']->uuid);

            if (! $request->boolean('automatic')) {
                $this->storePushPreference($user, true, timezone: $request->validated('timezone'));
            } elseif ($request->filled('timezone')) {
                app(UserSettingsService::class)->updateBranches($user, ['timezone' => $request->validated('timezone')]);
            }

            return response()->json([
                'message' => __('settings.profile.push_web.flash.enabled'),
                'push' => [
                    'enabled' => true,
                    'current_device_enabled' => true,
                    'active_tokens_count' => $deviceTokenService->activeBroadcastTokenCountForUser($user),
                    'device_lifecycle' => $deviceRegistration['lifecycle'],
                    'recovered_from_invalidation' => $deviceRegistration['recovered_from_invalidation'],
                ],
            ]);
        });
    }

    public function showPushDeviceStatus(
        ShowPushDeviceStatusRequest $request,
        DeviceTokenService $deviceTokenService,
    ): JsonResponse {
        /** @var User $user */
        $user = $request->user();
        $platform = $request->string('platform')->toString() ?: 'web';
        $token = $request->string('token')->toString();
        $deviceIdentifier = $request->string('device_identifier')->toString() ?: null;
        $activeDeviceToken = $deviceTokenService->currentDeviceTokenForUser(
            $user,
            $deviceIdentifier,
            $token,
            $platform,
        );
        $storedDevice = $deviceTokenService->deviceTokenForBrowser($user, $deviceIdentifier, $token, $platform);

        if ($activeDeviceToken === null && $storedDevice?->is_active) {
            $activeDeviceToken = $storedDevice;
        }
        $tokenMismatch = $activeDeviceToken instanceof DeviceToken
            && $token !== ''
            && $activeDeviceToken->token !== $token;

        if ($tokenMismatch) {
            Log::info('Push device token mismatch detected.', [
                'user_id' => $user->getKey(),
                'platform' => $platform,
                'device_identifier' => $deviceIdentifier !== null
                    ? substr(hash('sha256', $deviceIdentifier), 0, 12)
                    : null,
                'backend_token_hash' => substr(hash('sha256', $activeDeviceToken->token), 0, 12),
                'browser_token_hash' => substr(hash('sha256', $token), 0, 12),
            ]);
        }

        return response()->json([
            'push' => [
                'global_enabled' => (bool) data_get(
                    $user->settings?->settings,
                    'notifications.push.enabled',
                    true,
                ),
                'current_device_enabled' => $activeDeviceToken !== null,
                'current_device_registered' => $storedDevice !== null,
                'current_device_disabled' => $storedDevice?->invalidation_reason === 'user_disabled',
                'current_device_rejected' => $activeDeviceToken === null
                    && str_starts_with((string) $storedDevice?->invalidation_reason, 'firebase_'),
                'active_tokens_count' => $deviceTokenService->activeBroadcastTokenCountForUser($user),
                'token_mismatch' => $tokenMismatch,
                'device_lifecycle' => $activeDeviceToken?->invalidation_reason === null
                    ? 'stable'
                    : 'recoverable',
            ],
        ]);
    }

    public function sendPushTest(
        TestPushDeviceRequest $request,
        DeviceTokenService $deviceTokenService,
        PushNotificationService $pushNotificationService,
    ): JsonResponse {
        /** @var User $user */
        $user = $request->user();
        $deviceToken = $deviceTokenService->currentDeviceTokenForUser(
            $user,
            $request->string('device_identifier')->toString() ?: null,
            $request->string('token')->toString() ?: null,
            'web',
        );

        if (! $deviceToken instanceof DeviceToken) {
            return response()->json([
                'message' => __('settings.profile.push_web.flash.test_device_missing'),
            ], 422);
        }

        $lock = Cache::lock(sprintf('push-test:%s:%s', $user->getKey(), $deviceToken->getKey()), 15);

        if (! $lock->get()) {
            return response()->json([
                'message' => __('settings.profile.push_web.flash.test_recently_requested'),
            ], 429);
        }

        try {
            $summary = $pushNotificationService->sendToDevice(
                $deviceToken,
                __('settings.profile.push_web.test.title'),
                __('settings.profile.push_web.test.body'),
                '/settings/profile',
                ['notification_type' => 'push_test'],
            );
        } finally {
            $lock->release();
        }

        return response()->json([
            'message' => $summary['sent_count'] === 1
                ? __('settings.profile.push_web.flash.test_sent')
                : __('settings.profile.push_web.flash.test_failed'),
            'push' => $summary,
        ], $summary['sent_count'] === 1 ? 200 : 422);
    }

    public function destroyPushToken(
        DestroyPushDeviceTokenRequest $request,
        DeviceTokenService $deviceTokenService,
    ): JsonResponse {
        /** @var User $user */
        $user = $request->user();
        $platform = $request->string('platform')->toString() ?: 'web';
        $token = $request->string('token')->toString();
        $deviceIdentifier = $request->string('device_identifier')->toString() ?: null;

        DB::transaction(function () use ($user, $deviceTokenService, $deviceIdentifier, $token, $platform): void {
            User::query()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();
            if ($token !== '' || $deviceIdentifier !== null) {
                $deviceTokenService->markInactiveCurrentDevice(
                    $user,
                    $deviceIdentifier,
                    $token,
                    $platform,
                );
            }
        });

        return response()->json([
            'message' => __('settings.profile.push_web.flash.disabled'),
            'push' => [
                'enabled' => (bool) data_get(
                    $user->settings?->settings,
                    'notifications.push.enabled',
                    true,
                ),
                'active_tokens_count' => $deviceTokenService->activeBroadcastTokenCountForUser($user),
            ],
        ]);
    }

    public function destroySession(Request $request, string $sessionId): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        abort_if($sessionId === $request->session()->getId(), 422, __('settings.profile.active_sessions.validation.current_session'));

        $deleted = $this->activeSessionService->revokeUserSession(
            $user,
            $sessionId,
            $request->session()->getId(),
        );

        abort_unless($deleted, 404);

        return to_route('profile.edit')->with('success', __('settings.profile.active_sessions.flash.single_revoked'));
    }

    public function destroyOtherSessions(Request $request): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        $revokedCount = $this->activeSessionService->revokeOtherUserSessions(
            $user,
            $request->session()->getId(),
        );

        return to_route('profile.edit')->with('success', __('settings.profile.active_sessions.flash.others_revoked', [
            'count' => $revokedCount,
        ]));
    }

    /**
     * Delete the user's profile.
     */
    public function destroy(ProfileDeleteRequest $request): RedirectResponse
    {
        $user = $request->user();

        DB::transaction(function () use ($user): void {
            Role::query()->where('name', 'admin')->where('guard_name', 'web')->lockForUpdate()->first();
            $user = User::query()->lockForUpdate()->findOrFail($user->id);
            if ($user->hasRole('admin') && User::role('admin')->count() <= 1) {
                throw ValidationException::withMessages(['password' => __('admin_invitation.last_admin')]);
            }
            $user->delete();
        }, 3);

        Auth::logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect('/');
    }

    /**
     * @return array<string, mixed>
     */
    protected function notificationPreferencesPayload(User $user): array
    {
        $user->loadMissing('notificationPreferences');

        $categories = $this->configurableCategories()
            ->with('channelTemplates')
            ->orderBy('name')
            ->get();

        return [
            'push' => [
                'visible' => (bool) config('features.push_notifications.enabled')
                    && (bool) config('features.push_notifications.profile_enabled'),
                'enabled' => (bool) data_get($user->settings?->settings, 'notifications.push.enabled', true),
                'daily_expense_reminder_enabled' => $user->dailyExpenseReminderEnabled(),
                'active_tokens_count' => app(DeviceTokenService::class)->activeBroadcastTokenCountForUser($user),
            ],
            'categories' => $categories
                ->map(function (CommunicationCategory $category) use ($user): array {
                    $topicKey = $this->preferenceCatalog->topicKeyForCategory($category->key);
                    $topic = NotificationTopic::query()->where('key', $topicKey)->first();
                    $preference = $topic
                        ? $user->notificationPreferences->firstWhere('notification_topic_id', $topic->id)
                        : null;
                    $availableChannels = $this->preferenceCatalog->availableChannels($category);

                    return [
                        'uuid' => $category->uuid,
                        'key' => $category->key,
                        'label' => $this->translatedTopicValue(
                            "settings.profile.notifications.categories.{$this->translationSegmentForCategory($category->key)}.label",
                            $category->name,
                        ),
                        'description' => $this->translatedTopicValue(
                            "settings.profile.notifications.categories.{$this->translationSegmentForCategory($category->key)}.description",
                            $category->description,
                        ),
                        'channels' => $availableChannels,
                        'preferences' => [
                            'email_enabled' => $availableChannels['email']
                                ? (bool) ($preference?->email_enabled ?? $topic?->default_email_enabled ?? false)
                                : false,
                            'in_app_enabled' => $availableChannels['in_app']
                                ? (bool) ($preference?->in_app_enabled ?? $topic?->default_in_app_enabled ?? false)
                                : false,
                        ],
                        'defaults' => [
                            'email_enabled' => $availableChannels['email']
                                ? (bool) ($topic?->default_email_enabled ?? false)
                                : false,
                            'in_app_enabled' => $availableChannels['in_app']
                                ? (bool) ($topic?->default_in_app_enabled ?? false)
                                : false,
                        ],
                    ];
                })
                ->values()
                ->all(),
        ];
    }

    protected function storePushPreference(User $user, bool $enabled, ?bool $dailyExpenseReminderEnabled = null, ?string $timezone = null): void
    {
        $changes = ['notifications.push.enabled' => $enabled];

        if ($dailyExpenseReminderEnabled !== null) {
            $changes['notifications.push.daily_expense_reminder_enabled'] = $dailyExpenseReminderEnabled;
        }

        if ($timezone !== null) {
            $changes['timezone'] = $timezone;
        }

        app(UserSettingsService::class)->updateBranches($user, $changes);
    }

    protected function configurableCategories()
    {
        return $this->preferenceCatalog->configurableCategoriesQuery();
    }

    protected function translatedTopicValue(string $key, ?string $fallback = null): string
    {
        $translated = __($key);

        if ($translated !== $key) {
            return $translated;
        }

        return $fallback ?? $key;
    }

    protected function translationSegmentForCategory(string $categoryKey): string
    {
        return str_replace('.', '.', $categoryKey);
    }
}
