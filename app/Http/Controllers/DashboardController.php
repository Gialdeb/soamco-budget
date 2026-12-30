<?php

namespace App\Http\Controllers;

use App\Services\Billing\DashboardSupportPromptService;
use App\Services\Dashboard\DashboardReadService;
use App\Services\OnboardingService;
use App\Supports\ManagementContextResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class DashboardController extends Controller
{
    public function __construct(
        protected DashboardReadService $dashboardReadService,
        protected ManagementContextResolver $managementContextResolver,
        protected DashboardSupportPromptService $dashboardSupportPromptService,
        protected OnboardingService $onboardingService,
    ) {}

    public function index(Request $request): Response|JsonResponse
    {
        $user = $request->user();

        ['year' => $year, 'month' => $month] = $this->managementContextResolver->resolveDashboard($request, $user);
        $today = now(config('app.timezone'));
        $month ??= $year === (int) $today->year ? (int) $today->month : 1;
        $accountScope = (string) $request->string('account_scope', 'all');
        $accountUuid = $request->filled('account_uuid')
            ? $request->string('account_uuid')->toString()
            : null;

        $this->managementContextResolver->persist($user, $year, $month);

        $data = $this->dashboardReadService->forPeriod($user, $year, $month, $accountScope, $accountUuid);

        if ($request->routeIs('dashboard.data') || $request->expectsJson()) {
            return response()->json($data);
        }

        return Inertia::render('dashboard/Analysis', [
            'dashboard' => $data,
            'support_prompt' => $this->dashboardSupportPromptService->forUser($user),
            'quick_start' => [
                'show' => $this->onboardingService->needsFirstAccount($user),
            ],
        ]);
    }

    public function legacy(Request $request): Response
    {
        $user = $request->user();

        ['year' => $year, 'month' => $month] = $this->managementContextResolver->resolveDashboard($request, $user);
        $accountScope = (string) $request->string('account_scope', 'all');
        $accountUuid = $request->filled('account_uuid')
            ? $request->string('account_uuid')->toString()
            : null;

        $this->managementContextResolver->persist($user, $year, $month);

        $data = $this->dashboardReadService->forPeriod($user, $year, $month, $accountScope, $accountUuid);

        return Inertia::render('dashboard/DashboardLegacy', [
            'dashboard' => $data,
            'support_prompt' => $this->dashboardSupportPromptService->forUser($user),
            'quick_start' => ['show' => false],
        ]);
    }

    public function analysis(Request $request): RedirectResponse
    {
        return redirect()->route('dashboard', $request->query());
    }
}
