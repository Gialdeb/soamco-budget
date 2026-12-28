<?php

namespace App\Actions\Fortify;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Fortify;

/**
 * Credential check shared by the web login and the mobile API.
 */
class AuthenticateUser
{
    public function __invoke(Request $request): ?User
    {
        $user = User::query()->where('email', $request->input('email'))->first();

        if (! $user) {
            return null;
        }

        if ($user->isBanned()) {
            throw ValidationException::withMessages([
                Fortify::username() => __('auth.banned'),
            ]);
        }

        if (! Hash::check((string) $request->input('password'), $user->password)) {
            return null;
        }

        return $user;
    }
}
