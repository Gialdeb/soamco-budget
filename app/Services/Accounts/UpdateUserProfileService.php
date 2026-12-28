<?php

namespace App\Services\Accounts;

use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;

class UpdateUserProfileService
{
    /**
     * @param  array<string, mixed>  $validated
     * @return bool whether the email changed and must be verified again
     */
    public function update(User $user, array $validated, ?UploadedFile $avatar = null, bool $removeAvatar = false): bool
    {
        $user->fill(Arr::only($validated, [
            'name',
            'surname',
            'email',
            'format_locale',
            'number_thousands_separator',
            'number_decimal_separator',
            'date_format',
        ]));

        $emailChanged = $user->isDirty('email');

        if ($emailChanged) {
            $user->email_verified_at = null;
        }

        $user->save();

        if ($removeAvatar) {
            $user->removeAvatar();
        } elseif ($avatar !== null) {
            $user->replaceAvatar($avatar);
        }

        return $emailChanged;
    }
}
