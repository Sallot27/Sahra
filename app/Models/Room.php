<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Prunable;

class Room extends Model
{
    use Prunable;

    /**
     * A room lives while its big screen does: the screen checks in every minute, and a room
     * that has not heard from it for this long is deleted with its pictures and drawings
     * (long enough to survive a refresh, a sleeping TV or a short power cut).
     */
    public const IDLE_MINUTES = 15;

    /** Most phones that may be in one room at once (players plus watchers). */
    public const MAX_MEMBERS = 20;

    protected $fillable = ['code', 'host_token_hash', 'last_active_at', 'kicked'];

    protected $hidden = ['host_token_hash'];

    protected static function booted(): void
    {
        // a room takes everything it holds with it
        static::deleting(function (Room $room) {
            Avatar::where('room_code', $room->code)->delete();
            Drawing::where('room_code', $room->code)->delete();
        });
    }

    protected function casts(): array
    {
        return ['last_active_at' => 'datetime', 'kicked' => 'array'];
    }

    /** The open room with this code, or null when there is none (or it has expired). */
    public static function open(string $code): ?self
    {
        $room = static::where('code', strtoupper($code))->first();
        if ($room && $room->expired()) {
            $room->delete();

            return null;
        }

        return $room;
    }

    public function expired(): bool
    {
        $seen = $this->last_active_at ?? $this->updated_at;

        return ! $seen || $seen->lt(now()->subMinutes(self::IDLE_MINUTES));
    }

    public function checkHostToken(?string $token): bool
    {
        return is_string($token) && $token !== ''
            && hash_equals($this->host_token_hash, hash('sha256', $token));
    }

    public function isKicked(string $uid): bool
    {
        return in_array($uid, $this->kicked ?? [], true);
    }

    /**
     * A phone's id in this room. It comes from a secret only that phone knows, so nobody can
     * join as someone else (the ids themselves are visible to everyone in the room).
     */
    public function memberId(string $secret): string
    {
        return substr(hash_hmac('sha256', $this->code.'|'.$secret, (string) config('app.key')), 0, 16);
    }

    /** Rooms whose big screen has been gone for a while are removed by `model:prune`. */
    public function prunable(): Builder
    {
        return static::where(fn ($q) => $q
            ->where('last_active_at', '<', now()->subMinutes(self::IDLE_MINUTES))
            ->orWhere(fn ($w) => $w->whereNull('last_active_at')->where('updated_at', '<', now()->subMinutes(self::IDLE_MINUTES))));
    }
}
