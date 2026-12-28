<?php

use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\DashboardController;
use App\Http\Controllers\Api\V1\EmailVerificationController;
use App\Http\Controllers\Api\V1\FeatureController;
use App\Http\Controllers\Api\V1\PasswordCodeController;
use App\Http\Controllers\Api\V1\ProfileController;
use App\Http\Controllers\Api\V1\SessionController;
use App\Http\Middleware\SetApplicationLocaleMiddleware;
use Illuminate\Support\Facades\Route;

/*
| Mobile API. Controllers stay thin: validation, rules and business logic are
| the same classes the web pages use.
*/

Route::prefix('v1')->name('api.v1.')->group(function (): void {
    Route::middleware(SetApplicationLocaleMiddleware::class)->group(function (): void {
        Route::post('auth/register', [AuthController::class, 'register'])->middleware('throttle:5,1,api-register')->name('register');
        Route::post('auth/login', [AuthController::class, 'login'])->middleware('throttle:login')->name('login');
        Route::post('auth/two-factor', [AuthController::class, 'twoFactor'])->middleware('throttle:5,1,api-two-factor')->name('two-factor');
        Route::post('auth/password/code', [PasswordCodeController::class, 'store'])->middleware('throttle:5,1,api-password-code')->name('password.code');
        Route::post('auth/password/reset', [PasswordCodeController::class, 'update'])->middleware('throttle:5,1,api-password-reset')->name('password.reset');
    });

    Route::get('avatars/{user:uuid}', [ProfileController::class, 'avatar'])->whereUuid('user')->middleware('signed')->name('avatars.show');

    Route::middleware(['auth:sanctum', 'not_banned', SetApplicationLocaleMiddleware::class])->group(function (): void {
        Route::post('auth/logout', [AuthController::class, 'logout'])->name('logout');
        Route::put('auth/password', [ProfileController::class, 'updatePassword'])->middleware('throttle:6,1,api-password')->name('password.update');
        Route::post('auth/email/verification-code', [EmailVerificationController::class, 'store'])->middleware('throttle:6,1,api-email-code')->name('email.code');
        Route::post('auth/email/verify', [EmailVerificationController::class, 'update'])->middleware('throttle:6,1,api-email-verify')->name('email.verify');
        Route::get('features', FeatureController::class)->name('features');
        Route::get('profile', [ProfileController::class, 'show'])->name('profile.show');
        Route::put('profile', [ProfileController::class, 'update'])->name('profile.update');
        Route::delete('profile', [ProfileController::class, 'destroy'])->middleware('throttle:6,1,api-delete-account')->name('profile.destroy');

        Route::post('profile/avatar', [ProfileController::class, 'storeAvatar'])->middleware('throttle:10,1,api-avatar')->name('profile.avatar.store');
        Route::delete('profile/avatar', [ProfileController::class, 'destroyAvatar'])->name('profile.avatar.destroy');
        Route::get('sessions', [SessionController::class, 'index'])->name('sessions.index');
        Route::delete('sessions', [SessionController::class, 'destroyOthers'])->name('sessions.destroy-others');
        Route::delete('sessions/web/{sessionId}', [SessionController::class, 'destroyWeb'])->name('sessions.web.destroy');
        Route::delete('sessions/app/{tokenId}', [SessionController::class, 'destroyApp'])->whereNumber('tokenId')->name('sessions.app.destroy');

        // Financial data needs a verified email, as on the web.
        Route::middleware('verified')->group(function (): void {
            Route::get('dashboard', [DashboardController::class, 'show'])->name('dashboard');
        });
    });
});
