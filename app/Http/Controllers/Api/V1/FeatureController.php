<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Supports\EnabledFeatures;
use Illuminate\Http\JsonResponse;

class FeatureController extends Controller
{
    public function __invoke(): JsonResponse
    {
        return response()->json(EnabledFeatures::toArray());
    }
}
