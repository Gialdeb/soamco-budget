<?php

namespace App\Http\Controllers\Api\V1\Shared;

use App\Http\Controllers\CreditDebtController as WebCreditDebtController;

/**
 * The web actions as served by the mobile API. A class of its own keeps
 * Wayfinder from mixing the API routes into the functions the web imports.
 */
class CreditDebtController extends WebCreditDebtController {}
