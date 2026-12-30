<?php

namespace App\Http\Controllers\Api\V1\Shared;

use App\Http\Controllers\EntrySearchController as WebEntrySearchController;
use App\Services\Search\EntrySearchFilterOptions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The web actions as served by the mobile API. A class of its own keeps
 * Wayfinder from mixing the API routes into the functions the web imports.
 */
class EntrySearchController extends WebEntrySearchController
{
    /**
     * The web gets these with every page.
     */
    public function options(Request $request, EntrySearchFilterOptions $options): JsonResponse
    {
        return response()->json($options->for($request->user()));
    }
}
