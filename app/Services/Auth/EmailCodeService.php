<?php

namespace App\Services\Auth;

use App\Models\User;
use App\Notifications\AuthEmailCodeNotification;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;

/**
 * Six digit codes sent by email: the mobile app cannot follow the web links.
 */
class EmailCodeService
{
    public const VERIFY_EMAIL = 'verify_email';

    public const RESET_PASSWORD = 'reset_password';

    public const EXPIRES_MINUTES = 15;

    private const MAX_ATTEMPTS = 5;

    public function send(User $user, string $purpose): void
    {
        if (! Cache::add($this->key($user, $purpose).':cooldown', true, 60)) {
            return;
        }

        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);

        Cache::put($this->key($user, $purpose), [
            'hash' => Hash::make($code),
            'attempts' => 0,
            'expires_at' => now()->addMinutes(self::EXPIRES_MINUTES),
        ], now()->addMinutes(self::EXPIRES_MINUTES));

        $user->notify(new AuthEmailCodeNotification($purpose, $code));
    }

    /**
     * A code works once and is dropped after too many wrong guesses.
     */
    public function consume(User $user, string $purpose, string $code): bool
    {
        $key = $this->key($user, $purpose);

        return Cache::lock($key.':lock', 10)->block(5, function () use ($key, $code): bool {
            $stored = Cache::get($key);

            if (! is_array($stored)) {
                return false;
            }

            if (Hash::check($code, $stored['hash'])) {
                Cache::forget($key);

                return true;
            }

            if (++$stored['attempts'] >= self::MAX_ATTEMPTS) {
                Cache::forget($key);
            } else {
                Cache::put($key, $stored, $stored['expires_at']);
            }

            return false;
        });
    }

    /**
     * Bound to the email address, so a code dies with an email change.
     */
    private function key(User $user, string $purpose): string
    {
        return sprintf('email-code:%s:%s:%s', $purpose, $user->getKey(), sha1($user->email));
    }
}
