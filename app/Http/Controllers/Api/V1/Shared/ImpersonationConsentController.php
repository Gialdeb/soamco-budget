<?php

namespace App\Http\Controllers\Api\V1\Shared;

use App\Http\Controllers\Settings\ImpersonationConsentController as WebImpersonationConsentController;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The web consent, plus the current state that the web page reads from its
 * shared props.
 */
class ImpersonationConsentController extends WebImpersonationConsentController
{
    public function show(Request $request): JsonResponse
    {
        return new JsonResponse(['is_impersonable' => (bool) $request->user()->is_impersonable]);
    }
}
