<?php

namespace App\Http\Middleware;

use App\Support\Health;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

/**
 * Like Laravel's throttle, but every request is counted first and checked after (one atomic increment),
 * so a burst of requests fired at the same instant cannot slip past the limit together.
 * Refused requests count too: hammering only keeps the door shut longer.
 */
class Limit
{
    public function handle(Request $request, Closure $next, string $name): Response
    {
        $limits = RateLimiter::limiter($name);
        $limits = $limits ? $limits($request) : [];
        foreach (is_array($limits) ? $limits : [$limits] as $limit) {
            $key = 'lim:'.md5($name.'|'.$limit->key);
            $hits = RateLimiter::hit($key, $limit->decaySeconds);
            if ($hits > $limit->maxAttempts) {
                Health::count('429');

                return response()->json(['message' => 'too_many_requests'], 429, [
                    'Retry-After' => RateLimiter::availableIn($key),
                ]);
            }
        }

        return $next($request);
    }
}
