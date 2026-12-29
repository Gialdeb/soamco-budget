<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\Auth\ActiveSessionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Where the account is signed in: browser sessions and mobile app tokens.
 */
class SessionController extends Controller
{
    public function index(Request $request, ActiveSessionService $sessions): JsonResponse
    {
        $user = $request->user();
        $currentTokenId = $user->currentAccessToken()->getKey();

        $apps = $user->tokens()->latest('last_used_at')->get()->map(fn (PersonalAccessToken $token): array => [
            'id' => (string) $token->getKey(),
            'kind' => 'app',
            'label' => $token->name,
            'ip_address' => null,
            'last_activity_at' => ($token->last_used_at ?? $token->created_at)?->toIso8601String(),
            'last_activity_human' => ($token->last_used_at ?? $token->created_at)?->diffForHumans(),
            'is_current' => $token->getKey() === $currentTokenId,
        ]);

        $browsers = collect($sessions->forUser($user, ''))->map(fn (array $session): array => [
            'id' => $session['id'],
            'kind' => 'web',
            'label' => $session['device_label'],
            'ip_address' => $session['ip_address'],
            'last_activity_at' => $session['last_activity_at'],
            'last_activity_human' => $session['last_activity_human'],
            'is_current' => false,
        ]);

        return response()->json(['data' => $apps->concat($browsers)->values()]);
    }

    public function destroyWeb(Request $request, string $sessionId, ActiveSessionService $sessions): Response
    {
        abort_unless($sessions->revokeUserSession($request->user(), $sessionId, ''), 404);

        return response()->noContent();
    }

    public function destroyApp(Request $request, int $tokenId): Response
    {
        $user = $request->user();

        abort_if($tokenId === $user->currentAccessToken()->getKey(), 422, __('settings.profile.active_sessions.validation.current_session'));
        abort_unless($user->tokens()->whereKey($tokenId)->delete() > 0, 404);

        return response()->noContent();
    }

    public function destroyOthers(Request $request, ActiveSessionService $sessions): Response
    {
        $user = $request->user();
        $sessions->revokeOtherUserSessions($user, '', $user->currentAccessToken()->getKey());

        return response()->noContent();
    }
}
