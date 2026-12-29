<?php

namespace App\Services\Dashboard;

use App\Models\User;

/**
 * The dashboard of one period, as shown by the web pages and the mobile app.
 */
class DashboardReadService
{
    public function __construct(
        protected DashboardService $dashboardService,
        protected MonthlyFinancialRecapService $monthlyFinancialRecapService,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function forPeriod(User $user, int $year, ?int $month, string $accountScope = 'all', ?string $accountUuid = null): array
    {
        $data = $this->dashboardService->build($user, $year, $month, $accountScope, $accountUuid);
        $data['monthly_recap'] = $this->monthlyFinancialRecapService->previousClosedMonth($user, $accountScope, $accountUuid);

        return $data;
    }
}
