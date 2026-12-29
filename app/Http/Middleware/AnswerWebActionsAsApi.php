<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lets the mobile API route straight to web controller actions: redirects with a
 * flash message and Inertia pages become plain JSON answers.
 */
class AnswerWebActionsAsApi
{
    public function handle(Request $request, Closure $next): Response
    {
        $request->headers->set('Accept', 'application/json');
        $request->headers->set('X-Inertia', 'true');

        $response = $next($request);

        if ($response instanceof RedirectResponse) {
            return $this->fromRedirect($request, $response);
        }

        if ($response instanceof JsonResponse && $response->headers->has('X-Inertia')) {
            return new JsonResponse($response->getData(true)['props']);
        }

        return $response;
    }

    private function fromRedirect(Request $request, RedirectResponse $response): JsonResponse
    {
        $session = $response->getSession();
        $errors = $session?->get('errors')?->getBag('default')->getMessages() ?? [];
        $error = $session?->get('error') ?? collect($errors)->flatten()->first();
        $success = $session?->get('success');
        $location = parse_url($response->getTargetUrl(), PHP_URL_PATH);
        $session?->forget(['errors', 'error', 'success']);

        if (is_string($error)) {
            return new JsonResponse(['message' => $error, 'errors' => (object) $errors, 'location' => $location], 422);
        }

        // A page redirecting elsewhere means the requested one is not available.
        if ($request->isMethod('GET') && $success === null) {
            return new JsonResponse(['message' => __('Not Found')], 404);
        }

        return new JsonResponse(['message' => $success, 'location' => $location]);
    }
}
