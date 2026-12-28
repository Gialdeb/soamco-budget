<?php

namespace App\Http\Resources\Api;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\URL;

/**
 * Keys follow `User.fromJson` of the Flutter `auth` package.
 *
 * @mixin User
 */
class UserResource extends JsonResource
{
    public static $wrap = null;

    public static function avatarVersion(string $path): string
    {
        return substr(sha1($path), 0, 8);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'uuid' => $this->uuid,
            'first_name' => $this->name,
            'last_name' => $this->surname,
            'email' => $this->email,
            'email_verified' => $this->hasVerifiedEmail(),
            'locale' => $this->preferredLocale(),
            'base_currency_code' => $this->base_currency_code,
            'format_locale' => $this->format_locale,
            'number_thousands_separator' => $this->number_thousands_separator,
            'number_decimal_separator' => $this->number_decimal_separator,
            'date_format' => $this->date_format,
            // Changes with the picture, so that the app fetches it again.
            'avatar_url' => filled($this->avatar_path)
                ? URL::signedRoute('api.v1.avatars.show', ['user' => $this->uuid, 'v' => self::avatarVersion($this->avatar_path)])
                : null,
            'two_factor_enabled' => $this->hasEnabledTwoFactorAuthentication(),
            'roles' => $this->getRoleNames(),
        ];
    }
}
