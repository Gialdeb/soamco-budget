<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Fortify\AuthenticateUser;
use App\Actions\Fortify\CreateNewUser;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\LoginRequest;
use App\Http\Requests\Api\TwoFactorLoginRequest;
use App\Http\Resources\Api\UserResource;
use App\Models\User;
use Illuminate\Auth\Events\Registered;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use Laravel\Fortify\Fortify;

class AuthController extends Controller
{
    private const PENDING_TWO_FACTOR_MINUTES = 5;

    public function register(Request $request, CreateNewUser $createNewUser): JsonResponse
    {
        $request->validate(['device_name' => ['required', 'string', 'max:255']]);

        $user = $createNewUser->create([
            ...$request->only(['email', 'password', 'password_confirmation', 'locale', 'format_locale']),
            'name' => $request->input('first_name', $request->input('name')),
            'surname' => $request->input('last_name', $request->input('surname')),
            'password_confirmation' => $request->input('password_confirmation', $request->input('password')),
        ]);

        event(new Registered($user));

        return $this->session($user, $request->string('device_name')->toString(), 201);
    }

    public function login(LoginRequest $request, AuthenticateUser $authenticateUser): JsonResponse
    {
        $user = $authenticateUser($request);

        if ($user === null) {
            throw ValidationException::withMessages(['email' => __('auth.failed')]);
        }

        if ($user->hasEnabledTwoFactorAuthentication()) {
            $pendingToken = Str::random(64);
            Cache::put($this->pendingKey($pendingToken), $user->getKey(), now()->addMinutes(self::PENDING_TWO_FACTOR_MINUTES));

            return response()->json(['two_factor' => true, 'pending_token' => $pendingToken]);
        }

        return $this->session($user, $request->string('device_name')->toString());
    }

    public function twoFactor(TwoFactorLoginRequest $request, TwoFactorAuthenticationProvider $provider): JsonResponse
    {
        $key = $this->pendingKey($request->string('pending_token')->toString());
        $user = User::query()->find(Cache::get($key));

        abort_if($user === null || $user->isBanned(), 401, __('auth.failed'));

        $recoveryCode = $request->string('recovery_code')->toString();

        if ($recoveryCode !== '') {
            $match = collect($user->recoveryCodes())->first(fn (string $code): bool => hash_equals($code, $recoveryCode));

            abort_if($match === null, 401, __('auth.failed'));

            $user->replaceRecoveryCode($match);
        } else {
            $secret = Fortify::currentEncrypter()->decrypt($user->two_factor_secret);

            abort_unless($provider->verify($secret, $request->string('code')->toString()), 401, __('auth.failed'));
        }

        Cache::forget($key);

        return $this->session($user, $request->string('device_name')->toString());
    }

    public function logout(Request $request): Response
    {
        $request->user()->currentAccessToken()->delete();

        return response()->noContent();
    }

    private function session(User $user, string $deviceName, int $status = 200): JsonResponse
    {
        return response()->json([
            'token' => $user->createToken($deviceName)->plainTextToken,
            'user' => UserResource::make($user),
        ], $status);
    }

    private function pendingKey(string $pendingToken): string
    {
        return 'api-two-factor:'.hash('sha256', $pendingToken);
    }
}
