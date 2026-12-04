<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Closes the whole site (pages and API) behind a "scheduled maintenance" page.
 * On by default; set SAHRA_MAINTENANCE=false to open the site again.
 * Optional owner pass: set SAHRA_BYPASS_KEY, then open /?key=THAT_KEY once on your device.
 */
class MaintenanceGate
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! config('sahra.maintenance') || $request->is('up')) {
            return $next($request);
        }

        $key = (string) config('sahra.bypass_key');
        if ($key !== '') {
            $token = hash_hmac('sha256', 'sahra-bypass', $key);
            if (hash_equals($key, (string) $request->query('key', ''))) {
                return redirect('/')->withCookie(cookie('sahra_bypass', $token, 60 * 24 * 30, null, null, null, true));
            }
            if (hash_equals($token, (string) $request->cookie('sahra_bypass', ''))) {
                return $next($request);
            }
        }

        if ($request->is('api/*') || $request->expectsJson()) {
            return response()->json(['message' => 'الموقع تحت الصيانة الدورية، نعتذر عن الإزعاج.'], 503, ['Retry-After' => '3600']);
        }

        return response()->view('maintenance', [], 503)->header('Retry-After', '3600');
    }
}
