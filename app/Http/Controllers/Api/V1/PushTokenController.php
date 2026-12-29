<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Settings\ProfileController;
use App\Http\Requests\Api\DestroyPushTokenRequest;
use App\Http\Requests\Api\StorePushTokenRequest;
use App\Models\User;
use App\Services\Push\DeviceTokenService;
use Illuminate\Http\Response;

/**
 * Device tokens of the mobile app. It extends the web profile only to save the
 * push preference the same way; the web actions need a session.
 */
class PushTokenController extends ProfileController
{
    /**
     * `automatic` is the registration the app repeats at every sign-in: only an
     * explicit activation turns the account preference back on.
     */
    public function store(StorePushTokenRequest $request, DeviceTokenService $tokens): Response
    {
        /** @var User $user */
        $user = $request->user();

        $tokens->registerCurrentDevice(
            $user,
            $request->validated('token'),
            $request->validated('platform'),
            $request->validated('locale'),
            $request->validated('device_identifier'),
        );

        $this->storePushPreference(
            $user,
            $request->boolean('automatic') ? $user->pushNotificationsEnabled() : true,
            timezone: $request->validated('timezone'),
        );

        return response()->noContent();
    }

    public function remove(DestroyPushTokenRequest $request, DeviceTokenService $tokens): Response
    {
        $tokens->markInactiveCurrentDevice(
            $request->user(),
            $request->validated('device_identifier'),
            $request->validated('token'),
            $request->validated('platform'),
        );

        return response()->noContent();
    }
}
