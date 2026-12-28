<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\Dashboard\DashboardReadService;
use App\Supports\ManagementContextResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DashboardController extends Controller
{
    /**
     * Unlike the web page, reading does not change the user's active year.
     */
    public function show(Request $request, ManagementContextResolver $context, DashboardReadService $dashboard): JsonResponse
    {
        $user = $request->user();
        ['year' => $year, 'month' => $month] = $context->resolveDashboard($request, $user);
        $today = now(config('app.timezone'));
        $month ??= $year === (int) $today->year ? (int) $today->month : 1;

        return response()->json($dashboard->forPeriod(
            $user,
            $year,
            $month,
            (string) $request->string('account_scope', 'all'),
            $request->filled('account_uuid') ? $request->string('account_uuid')->toString() : null,
        ));
    }
}
