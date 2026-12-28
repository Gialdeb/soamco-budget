<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Fortify\ResetUserPassword;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\PasswordCodeRequest;
use App\Http\Requests\Api\PasswordResetRequest;
use App\Models\User;
use App\Services\Auth\EmailCodeService;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;

class PasswordCodeController extends Controller
{
    /**
     * Answers the same way whether or not the email has an account.
     */
    public function store(PasswordCodeRequest $request, EmailCodeService $codes): Response
    {
        $user = User::query()->where('email', $request->validated('email'))->first();

        if ($user !== null) {
            $codes->send($user, EmailCodeService::RESET_PASSWORD);
        }

        return response()->noContent();
    }

    public function update(PasswordResetRequest $request, EmailCodeService $codes, ResetUserPassword $resetUserPassword): Response
    {
        $user = User::query()->where('email', $request->validated('email'))->first();

        if ($user === null || ! $codes->consume($user, EmailCodeService::RESET_PASSWORD, $request->validated('code'))) {
            throw ValidationException::withMessages(['code' => __('passwords.token')]);
        }

        $resetUserPassword->reset($user, $request->only(['password', 'password_confirmation']));

        return response()->noContent();
    }
}
