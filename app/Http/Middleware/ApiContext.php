<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

/**
 * Every /api/v1 request:
 * - Language from Accept-Language (en or ar, else English): product names,
 *   messages and dates come back in it, and route() links use it.
 * - The signed-in customer is read from the Bearer token only (Sanctum),
 *   never from a cookie. A token of a closed or blocked account is deleted
 *   and the request continues as a guest.
 * - Answers are never cached by the phone or a proxy (they hold carts,
 *   orders and addresses).
 */
class ApiContext
{
    public function handle(Request $request, Closure $next): Response
    {
        $locale = $request->getPreferredLanguage(SetLocale::supported()) ?? 'en';
        app()->setLocale($locale);
        URL::defaults(['locale' => $locale]);

        auth()->shouldUse('sanctum');

        $user = $request->user();
        if ($user instanceof User && ! $user->is_active) {
            $token = $user->currentAccessToken();
            if ($token instanceof PersonalAccessToken) {
                $token->delete();
            }
            auth()->forgetGuards();
            auth()->shouldUse('sanctum');
            $request->setUserResolver(fn () => null);
        }

        $response = $next($request);
        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('Content-Language', $locale);

        return $response;
    }
}
