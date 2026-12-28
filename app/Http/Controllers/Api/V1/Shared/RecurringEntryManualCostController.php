<?php

namespace App\Http\Controllers\Api\V1\Shared;

use App\Http\Controllers\RecurringEntryManualCostController as WebRecurringEntryManualCostController;

/**
 * The web actions as served by the mobile API. A class of its own keeps
 * Wayfinder from mixing the API routes into the functions the web imports.
 */
class RecurringEntryManualCostController extends WebRecurringEntryManualCostController {}
