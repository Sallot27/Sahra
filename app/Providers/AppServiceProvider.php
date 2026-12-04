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
        foreach ($limits as $name => $perMinute) {
            RateLimiter::for($name, fn (Request $request) => Limit::perMinute($perMinute)->by($name.'|'.$request->ip()));
        }
    }
}
