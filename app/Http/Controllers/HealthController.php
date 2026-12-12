<?php

namespace App\Http\Controllers;

use App\Models\Room;
use App\Support\Health;
use App\Support\Reverb;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Is سهرة healthy right now? Read by the monitor (GitHub Actions, every 30 minutes) and by anyone curious.
 * "ok", "degraded" (still working, but heading for trouble) or "down" (503). Only counts, never personal data.
 */
class HealthController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $checks = [];
        $problems = [];
        $warnings = [];

        $t = microtime(true);
        try {
            DB::select('select 1');
            $checks['database'] = ['ok' => true, 'ms' => (int) round((microtime(true) - $t) * 1000)];
        } catch (\Throwable) {
            $checks['database'] = ['ok' => false];
            $problems[] = 'قاعدة البيانات ما ترد';
        }

        try {
            Cache::put('h:ping', 1, 60);
            $checks['cache'] = ['ok' => Cache::get('h:ping') === 1];
        } catch (\Throwable) {
            $checks['cache'] = ['ok' => false];
        }
        if (! $checks['cache']['ok']) {
            $problems[] = 'الكاش ما يشتغل (حدود الطلبات معطّلة)';
        }

        $t = microtime(true);
        $conns = Reverb::configured() ? Reverb::connections() : null;
        $max = max(1, (int) config('sahra.ws_max_connections'));
        $checks['websockets'] = ['ok' => $conns !== null, 'ms' => (int) round((microtime(true) - $t) * 1000), 'connections' => $conns, 'max' => $max];
        if ($conns === null) {
            $problems[] = 'سيرفر الاتصال (Reverb) ما يرد';
        } elseif ($conns >= 0.8 * $max) {
            $warnings[] = "الاتصالات {$conns} من {$max}: قربنا من الحد، الجديد بينرفض";
        }

        $used = Health::messagesToday();
        $cap = (int) config('sahra.ws_daily_messages'); // 0: our own server, no daily cap
        $checks['messages_today'] = ['used' => $used, 'cap' => $cap ?: null, 'percent' => $cap > 0 ? (int) round(100 * $used / $cap) : null];
        if ($cap > 0 && $used >= 0.7 * $cap) {
            $warnings[] = 'رسائل الاتصال اليوم '.round(100 * $used / $cap).'% من الحد';
        }

        $last5 = [];
        foreach (array_keys(Health::LINES) as $k) {
            $last5[$k] = Health::recent($k);
            if ($last5[$k] >= Health::LINES[$k]) {
                $warnings[] = "{$k}: {$last5[$k]} في آخر ٥ دقايق";
            }
        }
        $checks['last_5_minutes'] = $last5;

        try {
            $checks['rooms_open'] = Room::where('last_active_at', '>', now()->subMinutes(3))->count();
        } catch (\Throwable) {
            $checks['rooms_open'] = null;
        }

        $status = $problems ? 'down' : ($warnings ? 'degraded' : 'ok');
        if ($status !== 'ok') {
            Health::alert('health-'.$status, implode(' · ', array_merge($problems, $warnings)));
        }

        $body = ['status' => $status, 'problems' => $problems, 'warnings' => $warnings, 'checks' => $checks, 'at' => now()->toIso8601String()];
        if ($request->boolean('ip')) {
            $body['you'] = $request->ip(); // the address this server sees for the caller (to check proxies)
        }

        return response()->json($body, $status === 'down' ? 503 : 200, ['Cache-Control' => 'no-store']);
    }
}
