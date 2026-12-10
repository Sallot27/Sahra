<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Small counters that tell, minute by minute, whether the site is getting into trouble
 * (server errors, refused requests, errors seen on phones, WebSocket messages used today),
 * and an alert that goes out the moment a counter crosses its line, before players notice.
 */
class Health
{
    /** lines that raise an alert within five minutes */
    public const LINES = ['5xx' => 5, 'client' => 30, '429' => 300, 'miss' => 200];

    public static function count(string $what, int $by = 1): void
    {
        try {
            $key = 'h:'.$what.':'.intdiv(time(), 60);
            Cache::add($key, 0, 600);
            Cache::increment($key, $by);
            if (isset(self::LINES[$what]) && self::recent($what) >= self::LINES[$what]) {
                self::alert($what, self::recent($what).' × '.self::label($what).' في آخر ٥ دقايق');
            }
        } catch (\Throwable) {
            // counting must never break a request
        }
    }

    /** total over the last five minutes */
    public static function recent(string $what, int $minutes = 5): int
    {
        $now = intdiv(time(), 60);
        $sum = 0;
        for ($i = 0; $i < $minutes; $i++) {
            $sum += (int) Cache::get('h:'.$what.':'.($now - $i), 0);
        }

        return $sum;
    }

    /** WebSocket messages counted today (reported by the big screens) */
    public static function addMessages(int $n): void
    {
        if ($n <= 0) {
            return;
        }
        try {
            $key = 'h:ws:'.gmdate('Ymd');
            Cache::add($key, 0, 2 * 86400);
            $total = (int) Cache::increment($key, $n);
            $cap = max(1, (int) config('sahra.ws_daily_messages'));
            if ($total >= 0.9 * $cap) {
                self::alert('ws-day', 'رسائل الاتصال اليوم '.$total.' من '.$cap.' ('.round(100 * $total / $cap).'%). إذا خلصت، الجوالات ما توصلها الشاشة.');
            }
        } catch (\Throwable) {
        }
    }

    public static function messagesToday(): int
    {
        return (int) Cache::get('h:ws:'.gmdate('Ymd'), 0);
    }

    /** one alert per kind every 30 minutes, to the webhook (if set) and the log */
    public static function alert(string $kind, string $text): void
    {
        try {
            if (! Cache::add('h:alerted:'.$kind, 1, 1800)) {
                return;
            }
            $env = (string) config('app.url');
            Log::warning('sahra alert', ['kind' => $kind, 'text' => $text]);
            $hook = (string) config('sahra.alert_webhook');
            if ($hook !== '') {
                Http::timeout(3)->withHeaders(['Title' => 'سهرة: تنبيه', 'Tags' => 'warning'])
                    ->withBody($text."\n".$env, 'text/plain; charset=utf-8')->post($hook);
            }
        } catch (\Throwable) {
        }
    }

    private static function label(string $what): string
    {
        return ['5xx' => 'أخطاء في السيرفر', 'client' => 'أخطاء في الجوالات', '429' => 'طلبات مرفوضة لكثرتها', 'miss' => 'رموز غرف غلط'][$what] ?? $what;
    }
}
