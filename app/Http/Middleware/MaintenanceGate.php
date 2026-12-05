<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Closes the whole site (pages and API) behind the "scheduled maintenance" page.
 *
 * Production is locked in the code itself: any request to a production address (config sahra.locked_hosts)
 * gets the maintenance page, whatever the environment variables say, and there is no key or cookie to get
 * past it. Opening production again is a code change. The test environment (staging) stays open; it can be
 * closed too with SAHRA_MAINTENANCE=true.
 */
class MaintenanceGate
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->is('up') || ! self::closed($request)) {
            return $next($request);
        }

        if ($request->is('api/*') || $request->expectsJson()) {
            return response()->json(['message' => 'الموقع تحت الصيانة الدورية، نعتذر عن الإزعاج.'], 503, ['Retry-After' => '3600']);
        }

        return response()->view('maintenance', [], 503)->header('Retry-After', '3600');
    }

    public static function closed(Request $request): bool
    {
        // by the address the visitor opened (not by APP_URL, which may be copied between environments)
        $host = strtolower($request->getHost());
        foreach ((array) config('sahra.locked_hosts') as $pattern) {
            if ($pattern !== '' && str_contains($host, strtolower($pattern))) {
                return true;
            }
        }

        return (bool) config('sahra.maintenance');
    }
}
