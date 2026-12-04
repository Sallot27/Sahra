<?php

namespace App\Http\Middleware;

use App\Support\Reverb;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Vite;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Browser protections for every page and API response, including a Content Security Policy:
 * scripts only from this site (plus the page's own inline scripts, by nonce), connections only to
 * this site and its WebSocket server, pictures from this site, memes' host and in-memory selfies.
 */
class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        $nonce = Str::random(24);
        Vite::useCspNonce($nonce);

        $response = $next($request);

        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('X-Frame-Options', 'SAMEORIGIN');
        $response->headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');
        // the camera is only used through the file picker (no live camera), so it is off for the page too
        $response->headers->set('Permissions-Policy', 'geolocation=(), microphone=(), camera=(), payment=(), usb=()');
        $response->headers->set('Cross-Origin-Opener-Policy', 'same-origin');

        if ($request->isSecure()) {
            $response->headers->set('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
        }

        $type = (string) $response->headers->get('Content-Type');
        if (str_starts_with($type, 'text/html') || $type === '') {
            $response->headers->set('Content-Security-Policy', $this->policy($request, $nonce));
        }

        return $response;
    }

    private function policy(Request $request, string $nonce): string
    {
        $ws = Reverb::clientConfig();
        $host = $ws['host'] ?: $request->getHost();
        $port = (int) $ws['port'];
        $sockets = ($ws['tls'] ? 'wss://' : 'ws://').$host.(in_array($port, [80, 443], true) ? '' : ':'.$port);

        // the content panel still uses small inline confirm() handlers
        $scripts = $request->is('admin', 'admin/*') ? "'self' 'unsafe-inline'" : "'self' 'nonce-{$nonce}'";

        return implode('; ', [
            "default-src 'self'",
            "script-src {$scripts}",
            "style-src 'self' 'unsafe-inline'",
            "img-src 'self' data: blob: https://i.imgflip.com",
            "font-src 'self'",
            "media-src 'self' blob:",
            "connect-src 'self' {$sockets}",
            "frame-src 'self'",
            "frame-ancestors 'self'",
            "object-src 'none'",
            "base-uri 'none'",
            "form-action 'self'",
        ]);
    }
}
