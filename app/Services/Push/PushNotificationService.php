<?php

namespace App\Services\Push;

use App\Models\DeviceToken;
use App\Models\PushBroadcast;
use App\Models\User;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\URL;
use Kreait\Firebase\Contract\Messaging;
use Kreait\Firebase\Messaging\CloudMessage;
use Kreait\Firebase\Messaging\WebPushConfig;
use RuntimeException;

class PushNotificationService
{
    public function __construct(
        protected DeviceTokenService $deviceTokenService,
        protected Container $container,
    ) {}

    /**
     * @return Collection<int, User>
     */
    public function eligibleUsers(): Collection
    {
        return User::query()
            ->whereHas('deviceTokens', fn ($query) => $query->active())
            ->get()
            ->load('settings')
            ->filter(function (User $user): bool {
                if (! $user->pushNotificationsEnabled()) {
                    return false;
                }

                $broadcastTokens = $this->deviceTokenService->deliverableTokensForUser($user);

                $user->setRelation('deviceTokens', $broadcastTokens);

                return $broadcastTokens->isNotEmpty();
            })
            ->values();
    }

    /**
     * @return array{eligible_users_count: int, target_tokens_count: int}
     */
    public function eligibleAudienceSummary(): array
    {
        $users = $this->eligibleUsers();

        return [
            'eligible_users_count' => $users->count(),
            'target_tokens_count' => $users->sum(
                fn (User $user): int => $user->deviceTokens->count(),
            ),
        ];
    }

    /**
     * @return array{eligible_users_count: int, target_tokens_count: int, sent_count: int, failed_count: int, invalidated_count: int}
     */
    public function sendBroadcast(PushBroadcast $broadcast): array
    {
        if (! config('features.push_notifications.enabled')) {
            throw new RuntimeException(__('ui.push_notifications_are_disabled_d3918ff9'));
        }

        $eligibleUsers = $this->eligibleUsers();
        $tokens = $eligibleUsers
            ->flatMap(fn (User $user) => $user->deviceTokens->pluck('token'))
            ->values();

        $summary = [
            'eligible_users_count' => $eligibleUsers->count(),
            'target_tokens_count' => $tokens->count(),
            'sent_count' => 0,
            'failed_count' => 0,
            'invalidated_count' => 0,
        ];

        if ($tokens->isEmpty()) {
            return $summary;
        }

        $message = $this->messageForBroadcast($broadcast);
        $messaging = $this->messaging();

        foreach ($tokens->chunk(500) as $tokenChunk) {
            $report = $messaging->sendMulticast($message, $tokenChunk->all());
            $unknownTokens = array_values(array_unique($report->unknownTokens()));
            $invalidTokens = array_values(array_unique($report->invalidTokens()));
            $tokensToInvalidate = array_values(array_unique([
                ...$unknownTokens,
                ...$invalidTokens,
            ]));

            $summary['sent_count'] += $report->successes()->count();
            $summary['failed_count'] += $report->failures()->count();
            $summary['invalidated_count'] += count($tokensToInvalidate);

            if ($tokensToInvalidate !== []) {
                Log::warning('Push broadcast delivery invalidated Firebase tokens.', [
                    'broadcast_uuid' => $broadcast->uuid,
                    'firebase' => $this->firebaseProjectContext(),
                    'unknown_tokens' => $unknownTokens,
                    'invalid_tokens' => $invalidTokens,
                    'invalidated_tokens' => $tokensToInvalidate,
                    'chunk_size' => $tokenChunk->count(),
                ]);

                if ($unknownTokens !== []) {
                    $this->deviceTokenService->invalidateTokens(
                        $unknownTokens,
                        'firebase_unknown_token',
                    );
                }

                if ($invalidTokens !== []) {
                    $this->deviceTokenService->invalidateTokens(
                        $invalidTokens,
                        'firebase_invalid_token',
                    );
                }
            }
        }

        Log::info('Push broadcast delivery completed.', [
            'broadcast_uuid' => $broadcast->uuid,
            ...$summary,
        ]);

        return $summary;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{eligible_users_count: int, target_tokens_count: int, sent_count: int, failed_count: int, invalidated_count: int}
     */
    public function sendToUser(User $user, string $title, string $body, ?string $url = null, array $data = []): array
    {
        if (! config('features.push_notifications.enabled')) {
            throw new RuntimeException(__('ui.push_notifications_are_disabled_d3918ff9'));
        }

        $tokens = $this->deviceTokenService
            ->deliverableTokensForUser($user)
            ->pluck('token')
            ->values();

        $summary = [
            'eligible_users_count' => $tokens->isEmpty() ? 0 : 1,
            'target_tokens_count' => $tokens->count(),
            'sent_count' => 0,
            'failed_count' => 0,
            'invalidated_count' => 0,
        ];

        if ($tokens->isEmpty()) {
            return $summary;
        }

        $message = $this->messageForDirectNotification($title, $body, $url, $data);
        $messaging = $this->messaging();

        foreach ($tokens->chunk(500) as $tokenChunk) {
            $report = $messaging->sendMulticast($message, $tokenChunk->all());
            $unknownTokens = array_values(array_unique($report->unknownTokens()));
            $invalidTokens = array_values(array_unique($report->invalidTokens()));
            $tokensToInvalidate = array_values(array_unique([
                ...$unknownTokens,
                ...$invalidTokens,
            ]));

            foreach ($report->failures()->getItems() as $failure) {
                Log::warning('Direct push rejected by Firebase.', [
                    'user_id' => $user->getKey(),
                    'notification_type' => $data['notification_type'] ?? null,
                    'token_hash' => substr(hash('sha256', $failure->target()->value()), 0, 12),
                    'error_type' => $failure->error() !== null ? $failure->error()::class : null,
                    'error_code' => $failure->error()?->getCode(),
                ]);
            }

            $summary['sent_count'] += $report->successes()->count();
            $summary['failed_count'] += $report->failures()->count();
            $summary['invalidated_count'] += count($tokensToInvalidate);

            if ($unknownTokens !== []) {
                $this->deviceTokenService->invalidateTokens($unknownTokens, 'firebase_unknown_token');
            }

            if ($invalidTokens !== []) {
                $this->deviceTokenService->invalidateTokens($invalidTokens, 'firebase_invalid_token');
            }
        }

        return $summary;
    }

    /**
     * Send exactly one push to the current, already registered device.
     *
     * @param  array<string, mixed>  $data
     * @return array{eligible_users_count: int, target_tokens_count: int, sent_count: int, failed_count: int, invalidated_count: int}
     */
    public function sendToDevice(DeviceToken $deviceToken, string $title, string $body, ?string $url = null, array $data = []): array
    {
        if (! config('features.push_notifications.enabled')) {
            throw new RuntimeException(__('ui.push_notifications_are_disabled_d3918ff9'));
        }

        if (! $deviceToken->is_active) {
            return ['eligible_users_count' => 0, 'target_tokens_count' => 0, 'sent_count' => 0, 'failed_count' => 0, 'invalidated_count' => 0];
        }

        $message = $this->messageForDirectNotification($title, $body, $url, $data);
        $report = $this->messaging()->sendMulticast($message, [$deviceToken->token]);
        $unknownTokens = array_values(array_unique($report->unknownTokens()));
        $invalidTokens = array_values(array_unique($report->invalidTokens()));
        $tokensToInvalidate = array_values(array_unique([...$unknownTokens, ...$invalidTokens]));

        if ($unknownTokens !== []) {
            $this->deviceTokenService->invalidateTokens($unknownTokens, 'firebase_unknown_token');
        }
        if ($invalidTokens !== []) {
            $this->deviceTokenService->invalidateTokens($invalidTokens, 'firebase_invalid_token');
        }

        Log::info('Push test delivery completed.', [
            'user_id' => $deviceToken->user_id,
            'device_token_id' => $deviceToken->getKey(),
            'token_hash' => substr(hash('sha256', $deviceToken->token), 0, 12),
            'sent_count' => $report->successes()->count(),
            'failed_count' => $report->failures()->count(),
            'host' => gethostname(),
            'pid' => getmypid(),
        ]);

        return [
            'eligible_users_count' => 1,
            'target_tokens_count' => 1,
            'sent_count' => $report->successes()->count(),
            'failed_count' => $report->failures()->count(),
            'invalidated_count' => count($tokensToInvalidate),
        ];
    }

    protected function messageForBroadcast(PushBroadcast $broadcast): CloudMessage
    {
        $webPushConfig = WebPushConfig::fromArray(array_filter([
            'headers' => array_filter(config('push-notifications.webpush.headers', [])),
            'data' => array_filter([
                'title' => $broadcast->title,
                'body' => $broadcast->body,
                'icon' => $this->webPushIconUrl(),
                'badge' => $this->webPushBadgeUrl(),
                'require_interaction' => config(
                    'push-notifications.webpush.notification.require_interaction',
                ) ? 'true' : 'false',
                'broadcast_uuid' => $broadcast->uuid,
                'url' => $broadcast->url,
            ], fn (?string $value): bool => is_string($value) && $value !== ''),
            'fcm_options' => is_string($broadcast->url) && $broadcast->url !== ''
                ? ['link' => $broadcast->url]
                : null,
        ], fn (mixed $value): bool => $value !== null && $value !== []));

        return CloudMessage::new()
            ->withData(array_filter([
                'title' => $broadcast->title,
                'body' => $broadcast->body,
                'icon' => $this->webPushIconUrl(),
                'badge' => $this->webPushBadgeUrl(),
                'require_interaction' => config(
                    'push-notifications.webpush.notification.require_interaction',
                ) ? 'true' : 'false',
                'broadcast_uuid' => $broadcast->uuid,
                'url' => $broadcast->url,
                'destination' => $this->destination($broadcast->url),
            ], fn (?string $value): bool => is_string($value) && $value !== ''))
            ->withWebPushConfig($webPushConfig)
            ->withAndroidConfig($this->androidConfig($broadcast->title, $broadcast->body))
            ->withApnsConfig($this->apnsConfig($broadcast->title, $broadcast->body));
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function messageForDirectNotification(string $title, string $body, ?string $url, array $data): CloudMessage
    {
        $absoluteUrl = is_string($url) && $url !== '' ? URL::to($url) : null;
        $pushData = array_filter([
            'title' => $title,
            'body' => $body,
            'icon' => $this->webPushIconUrl(),
            'badge' => $this->webPushBadgeUrl(),
            'require_interaction' => config(
                'push-notifications.webpush.notification.require_interaction',
            ) ? 'true' : 'false',
            'url' => $absoluteUrl,
            'destination' => $this->destination($absoluteUrl),
            ...collect($data)
                ->map(function (mixed $value): string {
                    if (is_scalar($value) || $value === null) {
                        return (string) $value;
                    }

                    $encoded = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

                    return is_string($encoded) ? $encoded : '';
                })
                ->all(),
        ], fn (?string $value): bool => is_string($value) && $value !== '');

        $webPushConfig = WebPushConfig::fromArray(array_filter([
            'headers' => array_filter(config('push-notifications.webpush.headers', [])),
            'data' => $pushData,
            'fcm_options' => $absoluteUrl === null ? null : ['link' => $absoluteUrl],
        ], fn (mixed $value): bool => $value !== null && $value !== []));

        return CloudMessage::new()
            ->withData($pushData)
            ->withWebPushConfig($webPushConfig)
            ->withAndroidConfig($this->androidConfig($title, $body))
            ->withApnsConfig($this->apnsConfig($title, $body));
    }

    /**
     * The system banner of the Android app; the channel is the one it creates.
     *
     * @return array<string, mixed>
     */
    protected function androidConfig(string $title, string $body): array
    {
        return [
            'priority' => 'high',
            'notification' => ['title' => $title, 'body' => $body, 'channel_id' => 'soamco_push'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function apnsConfig(string $title, string $body): array
    {
        return [
            'payload' => ['aps' => ['alert' => ['title' => $title, 'body' => $body], 'sound' => 'default']],
        ];
    }

    /**
     * The path of an own link, which the mobile app turns into a screen.
     */
    protected function destination(?string $url): ?string
    {
        if ($url === null || $url === '') {
            return null;
        }

        $host = parse_url($url, PHP_URL_HOST);

        if (is_string($host) && $host !== parse_url(URL::to('/'), PHP_URL_HOST)) {
            return null;
        }

        $path = parse_url($url, PHP_URL_PATH);

        return is_string($path) ? $path : null;
    }

    protected function messaging(): Messaging
    {
        return $this->container->make(Messaging::class);
    }

    protected function webPushIconUrl(): string
    {
        $configured = config('push-notifications.webpush.notification.icon');

        if (is_string($configured) && $configured !== '') {
            return $configured;
        }

        return URL::asset('pwa/icons/icon-192.png');
    }

    protected function webPushBadgeUrl(): string
    {
        $configured = config('push-notifications.webpush.notification.badge');

        if (is_string($configured) && $configured !== '') {
            return $configured;
        }

        return URL::asset('pwa/icons/icon-maskable-192.png');
    }

    /**
     * @return array{default_project: string|null, credentials_path: string|null, credentials_project_id: string|null, credentials_client_email: string|null}
     */
    protected function firebaseProjectContext(): array
    {
        $defaultProject = config('firebase.default');
        $credentialsPath = config("firebase.projects.{$defaultProject}.credentials");

        if (! is_string($credentialsPath) || $credentialsPath === '' || ! File::exists($credentialsPath)) {
            return [
                'default_project' => is_string($defaultProject) ? $defaultProject : null,
                'credentials_path' => is_string($credentialsPath) ? $credentialsPath : null,
                'credentials_project_id' => null,
                'credentials_client_email' => null,
            ];
        }

        /** @var array{project_id?: mixed, client_email?: mixed} $credentials */
        $credentials = json_decode(File::get($credentialsPath), true) ?? [];

        return [
            'default_project' => is_string($defaultProject) ? $defaultProject : null,
            'credentials_path' => $credentialsPath,
            'credentials_project_id' => is_string($credentials['project_id'] ?? null)
                ? $credentials['project_id']
                : null,
            'credentials_client_email' => is_string($credentials['client_email'] ?? null)
                ? $credentials['client_email']
                : null,
        ];
    }
}
