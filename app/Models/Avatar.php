<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Prunable;

/**
 * A player's selfie, encrypted on the phone with the room's key. The server stores only the
 * ciphertext (it cannot see the picture) and deletes it with the room.
 */
class Avatar extends Model
{
    use HasUlids, Prunable;

    protected $fillable = ['room_code', 'owner', 'mime', 'data'];

    protected $hidden = ['data', 'owner'];

    /** Pictures of rooms that no longer exist (and anything older than 6 hours). */
    public function prunable(): Builder
    {
        return static::where('created_at', '<', now()->subHours(6))
            ->orWhereNotIn('room_code', Room::query()->select('code'));
    }
}
