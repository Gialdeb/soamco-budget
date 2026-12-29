<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\VerifyEmailRequest;
use App\Services\Auth\EmailCodeService;
use Illuminate\Auth\Events\Verified;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;

class EmailVerificationController extends Controller
{
    public function store(Request $request, EmailCodeService $codes): Response
    {
        if (! $request->user()->hasVerifiedEmail()) {
            $codes->send($request->user(), EmailCodeService::VERIFY_EMAIL);
        }

        return response()->noContent();
    }

    public function update(VerifyEmailRequest $request, EmailCodeService $codes): Response
    {
        $user = $request->user();

        if (! $user->hasVerifiedEmail()) {
            if (! $codes->consume($user, EmailCodeService::VERIFY_EMAIL, $request->validated('code'))) {
                throw ValidationException::withMessages(['code' => __('passwords.token')]);
            }

            $user->markEmailAsVerified();
            event(new Verified($user));
        }

        return response()->noContent();
    }
}
