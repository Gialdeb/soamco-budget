<?php

namespace App\Http\Controllers\Api\V1\Shared;

use App\Http\Controllers\Settings\ProfileController as WebProfileController;
use App\Http\Requests\Settings\UpdateLocaleRequest;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The preferences of the web profile page, which itself needs a session.
 */
class ProfileSettingsController extends WebProfileController
{
    public function preferences(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        return new JsonResponse([
            'preferences' => $this->formatPreferences($user),
            'options' => $this->preferenceOptions(),
        ]);
    }

    public function updateLocale(UpdateLocaleRequest $request): Response
    {
        $request->user()->forceFill(['locale' => $request->validated('locale')])->save();

        return response()->noContent();
    }

    public function notificationPreferences(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        return new JsonResponse($this->notificationPreferencesPayload($user));
    }
}
