<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\StoreAvatarRequest;
use App\Http\Requests\Api\UpdateProfileRequest;
use App\Http\Requests\Settings\PasswordUpdateRequest;
use App\Http\Requests\Settings\ProfileDeleteRequest;
use App\Http\Resources\Api\UserResource;
use App\Models\User;
use App\Services\Accounts\DeleteUserAccountService;
use App\Services\Accounts\UpdateUserProfileService;
use App\Services\Auth\ActiveSessionService;
use App\Services\Auth\EmailCodeService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ProfileController extends Controller
{
    public function show(Request $request): UserResource
    {
        return UserResource::make($request->user());
    }

    public function update(UpdateProfileRequest $request, UpdateUserProfileService $profiles, EmailCodeService $codes): UserResource
    {
        $user = $request->user();

        if ($profiles->update($user, $request->validated(), $request->file('avatar_image'), $request->boolean('avatar_remove'))) {
            $codes->send($user, EmailCodeService::VERIFY_EMAIL);
        }

        return UserResource::make($user);
    }

    /**
     * Open to whoever holds the signed URL: the app loads pictures without
     * sending its token.
     */
    public function avatar(Request $request, User $user): StreamedResponse
    {
        $path = $user->avatar_path;

        abort_unless(is_string($path) && $path !== '' && $request->query('v') === UserResource::avatarVersion($path), 404);
        abort_unless(Storage::disk('public')->exists($path), 404);

        return Storage::disk('public')->response($path);
    }

    public function storeAvatar(StoreAvatarRequest $request): UserResource
    {
        $request->user()->replaceAvatar($request->file('avatar'));

        return UserResource::make($request->user());
    }

    public function destroyAvatar(Request $request): UserResource
    {
        $request->user()->removeAvatar();

        return UserResource::make($request->user());
    }

    public function updatePassword(PasswordUpdateRequest $request, ActiveSessionService $sessions): Response
    {
        $user = $request->user();

        DB::transaction(function () use ($request, $sessions, $user): void {
            $user->update(['password' => $request->validated('password')]);
            $sessions->revokeOtherUserSessions($user, '', $user->currentAccessToken()->getKey());
        });

        return response()->noContent();
    }

    public function destroy(ProfileDeleteRequest $request, DeleteUserAccountService $accounts): Response
    {
        $accounts->delete($request->user());

        return response()->noContent();
    }
}
