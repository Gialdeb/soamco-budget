<?php

namespace App\Http\Controllers\Api\V1\Shared;

use App\Http\Controllers\Settings\OnboardingController as WebOnboardingController;
use App\Services\OnboardingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The web tour state, shared by the two clients. The web page reads it from its
 * shared props.
 */
class OnboardingController extends WebOnboardingController
{
    public function show(Request $request, OnboardingService $onboarding): JsonResponse
    {
        $state = $onboarding->state($request->user()->settings?->settings['onboarding'] ?? null);

        return new JsonResponse([
            ...$state,
            'tours' => (object) $state['tours'],
            // The web dashboard's `quick_start.show`, for the tour's first step.
            'quick_start_show' => $onboarding->needsFirstAccount($request->user()),
        ]);
    }
}
