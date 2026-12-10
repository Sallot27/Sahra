<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * Counters for request limits and health, one atomic statement each (no transaction, no row lock held between
 * a read and a write). A crowd of phones from one house bumping the same counter no longer queue behind each other.
 */
class Counter
{
    /** adds one and returns the new count; the counter starts over after $seconds */
    public static function hit(string $key, int $seconds): int
    {
        $now = time();
        $until = $now + $seconds;
        if (DB::getDriverName() === 'mysql') {
            // n first (it reads the old "until"), then until
            DB::statement('insert into counters (k, n, `until`) values (?, 1, ?)
                on duplicate key update n = if(`until` < ?, 1, n + 1), `until` = if(`until` < ?, values(`until`), `until`)',
                [$key, $until, $now, $now]);
        } else {
            DB::statement('insert into counters (k, n, "until") values (?, 1, ?)
                on conflict(k) do update set n = case when "until" < ? then 1 else n + 1 end,
                "until" = case when "until" < ? then excluded."until" else "until" end',
                [$key, $until, $now, $now]);
        }

        if (random_int(1, 200) === 1) {
            self::prune(); // now and then, clear counters that ran out
        }

        return (int) DB::table('counters')->where('k', $key)->value('n');
    }

    public static function get(string $key): int
    {
        return (int) DB::table('counters')->where('k', $key)->where('until', '>=', time())->value('n');
    }

    /** the sum of several counters (still running) */
    public static function sum(array $keys): int
    {
        return (int) DB::table('counters')->whereIn('k', $keys)->where('until', '>=', time())->sum('n');
    }

    public static function giveBack(string $key): void
    {
        DB::table('counters')->where('k', $key)->where('n', '>', 0)->decrement('n');
    }

    /** seconds until the counter starts over */
    public static function resetsIn(string $key): int
    {
        $until = (int) DB::table('counters')->where('k', $key)->value('until');

        return max(1, $until - time());
    }

    /** add $by to a counter that lives until a fixed time (health per minute, messages per day) */
    public static function add(string $key, int $by, int $until): int
    {
        if (DB::getDriverName() === 'mysql') {
            DB::statement('insert into counters (k, n, `until`) values (?, ?, ?) on duplicate key update n = n + values(n)', [$key, $by, $until]);
        } else {
            DB::statement('insert into counters (k, n, "until") values (?, ?, ?) on conflict(k) do update set n = n + excluded.n', [$key, $by, $until]);
        }

        return (int) DB::table('counters')->where('k', $key)->value('n');
    }

    public static function prune(): int
    {
        return DB::table('counters')->where('until', '<', time() - 60)->delete();
    }
}
