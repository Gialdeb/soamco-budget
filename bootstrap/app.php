<?php

use App\Exceptions\CannotInviteToAccountException;
use App\Exceptions\CannotLeaveAccountMembershipException;
use App\Exceptions\CannotRegisterFromAccountInvitationException;
use App\Exceptions\CannotRestoreAccountMembershipException;
use App\Exceptions\CannotRevokeAccountMembershipException;
use App\Exceptions\InvalidAccountInvitationException;
use App\Http\Middleware\AddRequestLogContext;
use App\Http\Middleware\EnsureCreditsDebtsFeatureIsEnabled;
use App\Http\Middleware\EnsureImportFeatureIsEnabled;
use App\Http\Middleware\EnsurePushNotificationsFeatureIsEnabled;
use App\Http\Middleware\EnsureReportFeatureIsEnabled;
use App\Http\Middleware\EnsureUserIsNotBanned;
use App\Http\Middleware\HandleAppearance;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\MaterializePendingTrackedItems;
use App\Http\Middleware\PreventPrivateResponseCaching;
use App\Http\Middleware\SetApplicationLocaleMiddleware;
use App\Support\BackendErrorResponse;
use App\Support\PrivateResponsePolicy;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\AuthenticateSession;
use Spatie\Permission\Middleware\PermissionMiddleware;
use Spatie\Permission\Middleware\RoleMiddleware;
use Spatie\Permission\Middleware\RoleOrPermissionMiddleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        channels: __DIR__.'/../routes/channels.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->prepend(AddRequestLogContext::class);
        $middleware->prepend(PreventPrivateResponseCaching::class);
        $middleware->encryptCookies(except: ['appearance', 'sidebar_state']);
        $middleware->trustProxies(at: '*');
        $middleware->validateCsrfTokens(except: [
            'webhooks/kofi',
        ]);

        $middleware->alias([
            'role' => RoleMiddleware::class,
            'permission' => PermissionMiddleware::class,
            'role_or_permission' => RoleOrPermissionMiddleware::class,
            'not_banned' => EnsureUserIsNotBanned::class,
            'feature.imports' => EnsureImportFeatureIsEnabled::class,
            'feature.credits-debts' => EnsureCreditsDebtsFeatureIsEnabled::class,
            'feature.reports' => EnsureReportFeatureIsEnabled::class,
            'feature.push-notifications' => EnsurePushNotificationsFeatureIsEnabled::class,
        ]);

        $middleware->web(append: [
            AuthenticateSession::class,
            HandleAppearance::class,
            SetApplicationLocaleMiddleware::class,
            HandleInertiaRequests::class,
            MaterializePendingTrackedItems::class,
            AddLinkHeadersForPreloadedAssets::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->dontReportDuplicates();
        $exceptions->context(function (): array {
            if (app()->runningInConsole() && ! request()->attributes->has('request_id')) {
                return ['command' => $_SERVER['argv'][1] ?? null];
            }

            $request = request();

            return [
                'request_id' => $request->attributes->get('request_id'),
                'http_method' => $request->method(),
                'route' => $request->route()?->uri(),
                'route_name' => $request->route()?->getName(),
                'user_id' => $request->user()?->getAuthIdentifier(),
            ];
        });
        $exceptions->respond(fn ($response) => app(PrivateResponsePolicy::class)->apply(app(BackendErrorResponse::class)->render($response, request())));
        $renderSharingException = function (Throwable $e, Request $request) {
            if ($request->expectsJson()) {
                return response()->json([
                    'message' => $e->getMessage(),
                    'errors' => [
                        'sharing' => [$e->getMessage()],
                    ],
                ], 422);
            }

            return null;
        };

        $exceptions->render(fn (CannotInviteToAccountException $e, Request $request) => $renderSharingException($e, $request));
        $exceptions->render(fn (InvalidAccountInvitationException $e, Request $request) => $renderSharingException($e, $request));
        $exceptions->render(fn (CannotLeaveAccountMembershipException $e, Request $request) => $renderSharingException($e, $request));
        $exceptions->render(fn (CannotRevokeAccountMembershipException $e, Request $request) => $renderSharingException($e, $request));
        $exceptions->render(fn (CannotRestoreAccountMembershipException $e, Request $request) => $renderSharingException($e, $request));
        $exceptions->render(fn (CannotRegisterFromAccountInvitationException $e, Request $request) => $renderSharingException($e, $request));
    })->create();
