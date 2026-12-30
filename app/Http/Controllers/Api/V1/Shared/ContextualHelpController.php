<?php

namespace App\Http\Controllers\Api\V1\Shared;

use App\Http\Controllers\Controller;
use App\Support\ContextualHelp\CurrentContextualHelpResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The help that the web header shows for the current page, for every page key
 * at once: the app has no web route names to resolve it from.
 */
class ContextualHelpController extends Controller
{
    public function index(Request $request, CurrentContextualHelpResolver $resolver): JsonResponse
    {
        $pages = collect($resolver->supportedPageKeys())
            ->mapWithKeys(fn (string $pageKey): array => [$pageKey => $resolver->payloadForPageKey($pageKey, $request)])
            ->filter();

        return new JsonResponse(['pages' => (object) $pages->all()]);
    }
}
