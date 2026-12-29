<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\ConfirmPasswordRequest;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Laravel\Fortify\Actions\ConfirmTwoFactorAuthentication;
use Laravel\Fortify\Actions\DisableTwoFactorAuthentication;
use Laravel\Fortify\Actions\EnableTwoFactorAuthentication;
use Laravel\Fortify\Actions\GenerateNewRecoveryCodes;
use Laravel\Fortify\Fortify;

/**
 * Two-factor setup for the mobile app, through the Fortify actions of the web.
 */
class TwoFactorController extends Controller
{
    public function store(ConfirmPasswordRequest $request, EnableTwoFactorAuthentication $enable): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        abort_if($user->hasEnabledTwoFactorAuthentication(), 409);

        $enable($user, true);

        return new JsonResponse([
            'secret' => Fortify::currentEncrypter()->decrypt($user->two_factor_secret),
            'url' => $user->twoFactorQrCodeUrl(),
        ]);
    }

    public function confirm(Request $request, ConfirmTwoFactorAuthentication $confirm): JsonResponse
    {
        $validated = $request->validate(['code' => ['required', 'string']]);

        $confirm($request->user(), $validated['code']);

        return new JsonResponse(['recovery_codes' => $request->user()->recoveryCodes()]);
    }

    public function recoveryCodes(ConfirmPasswordRequest $request, GenerateNewRecoveryCodes $generate): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        abort_unless($user->hasEnabledTwoFactorAuthentication(), 409);

        if ($request->boolean('regenerate')) {
            $generate($user);
        }

        return new JsonResponse(['recovery_codes' => $user->recoveryCodes()]);
    }

    public function destroy(ConfirmPasswordRequest $request, DisableTwoFactorAuthentication $disable): Response
    {
        $disable($request->user());

        return response()->noContent();
    }
}
