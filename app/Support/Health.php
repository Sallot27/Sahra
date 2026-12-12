<?php

namespace App\Support;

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
    public const LINES = ['5xx' => 5, 'client' => 30, '429' => 300, 'miss' => 200, 'busy' => 1];

    public static function count(string $what, int $by = 1): void
    {
        try {
            Counter::add('h:'.$what.':'.intdiv(time(), 60), $by, time() + 600);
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
        $keys = [];
        for ($i = 0; $i < $minutes; $i++) {
            $keys[] = 'h:'.$what.':'.($now - $i);
        }

        return Counter::sum($keys);
    }

    /** WebSocket messages counted today (reported by the big screens) */
    public static function addMessages(int $n): void
    {
        if ($n <= 0) {
            return;
        }
        try {
            $total = Counter::add('h:ws:'.gmdate('Ymd'), $n, time() + 2 * 86400);
            $cap = (int) config('sahra.ws_daily_messages'); // 0: our own server, no daily cap
            if ($cap > 0 && $total >= 0.9 * $cap) {
                self::alert('ws-day', 'رسائل الاتصال اليوم '.$total.' من '.$cap.' ('.round(100 * $total / $cap).'%). إذا خلصت، الجوالات ما توصلها الشاشة.');
            }
        } catch (\Throwable) {
        }
    }

    public static function messagesToday(): int
    {
        try {
            return Counter::get('h:ws:'.gmdate('Ymd'));
        } catch (\Throwable) {
            return 0;
        }
    }

    /** one alert per kind every 30 minutes, to the webhook (if set) and the log */
    public static function alert(string $kind, string $text): void
    {
        try {
            if (Counter::hit('alerted:'.$kind, 1800) > 1) {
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
        return ['5xx' => 'أخطاء في السيرفر', 'client' => 'أخطاء في الجوالات', '429' => 'طلبات مرفوضة لكثرتها', 'miss' => 'رموز غرف غلط', 'busy' => 'سهرات انتظرت في الطابور (الاتصالات قربت من الحد)'][$what] ?? $what;
    }
}
