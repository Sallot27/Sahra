<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // One counter per kind of request. (A plain "throttle:10,1" shares a single counter per IP across every
        // route, and a family on one Wi-Fi shares an IP, so a busy evening could lock them out of opening a room.)
        // Per minute, per IP; generous enough for a full room of 20 phones behind one router.
        $limits = [
            'status' => 30,
            'health' => 30,
            'content' => 120,
            'errors' => 6,
            'room-create' => 10,
            'room-read' => 120,
            'room-auth' => 240,
            'room-host' => 60,      // alive, kick, end
            'drawing-up' => 120,
            'drawing-get' => 1200,
            'avatar-up' => 60,
            'avatar-get' => 2400,
        ];
        // Ceilings for everybody together, only where requests are rare (a shared counter is one hot row:
        // putting one on joining would make a crowd of 100 phones queue behind each other).
        $global = ['room-create' => 600, 'errors' => 300];
        // And one device (its secret) asking to join over and over is stopped even when its house shares an IP.
        $perDevice = ['room-auth' => 90];

        foreach ($limits as $name => $perMinute) {
            RateLimiter::for($name, function (Request $request) use ($name, $perMinute, $global, $perDevice) {
                $l = [Limit::perMinute($perMinute)->by($name.'|'.$request->ip())];
                if (isset($perDevice[$name]) && is_string($request->input('sk'))) {
                    $l[] = Limit::perMinute($perDevice[$name])->by($name.'|sk|'.hash('sha256', $request->input('sk')));
                }
                if (isset($global[$name])) {
                    $l[] = Limit::perMinute($global[$name])->by($name.'|all');
                }

                return $l;
            });
        }
    }
}
