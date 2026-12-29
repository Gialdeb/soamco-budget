<?php

namespace App\Notifications;

use App\Services\Auth\EmailCodeService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class AuthEmailCodeNotification extends Notification implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public function __construct(public string $purpose, public string $code) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $topic = 'notifications.topics.auth_email_code.';

        return (new MailMessage)
            ->subject(__($topic.$this->purpose.'.subject'))
            ->markdown('emails.notifications.base', [
                'title' => __($topic.$this->purpose.'.subject'),
                'message' => __($topic.$this->purpose.'.message', ['code' => $this->code]),
                'details' => [],
                'detailsTitle' => __('notifications.common.details'),
                'actionLabel' => null,
                'actionUrl' => null,
                'notes' => [__($topic.'expire', ['count' => EmailCodeService::EXPIRES_MINUTES])],
                'footer' => __('notifications.common.footer', ['app' => config('app.name')]),
                'brandTagline' => __('notifications.common.brand_tagline'),
            ]);
    }
}
