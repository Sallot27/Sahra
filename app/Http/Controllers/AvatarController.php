<?php

namespace App\Http\Controllers;

use App\Models\Avatar;
use App\Models\Room;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Players' selfies. The phone encrypts the picture with the room's key (AES-GCM) before it
 * leaves the phone; only phones and the big screen in that room hold the key. The server keeps
 * the ciphertext only while the room is open and deletes it with the room.
 */
class AvatarController extends Controller
{
    /** iv (12) + a ~25KB jpeg + tag (16), as base64 */
    private const MAX_CHARS = 120_000;

    private const MAX_PER_ROOM = 40;

    public function store(Request $request, string $code): JsonResponse
    {
        if (strlen((string) $request->getContent()) > self::MAX_CHARS + 1000) {
            return response()->json(['message' => 'image_too_large'], 413);
        }

        $data = $request->validate([
            'sk' => ['required', 'string', 'regex:/^[A-Za-z0-9_-]{20,64}$/'],
            'd' => ['required', 'string', 'max:'.self::MAX_CHARS, 'regex:/^[A-Za-z0-9+\/]+={0,2}$/'],
        ]);
        $room = Room::open($code);
        if (! $room) {
            return response()->json(['message' => 'room_not_found'], 404);
        }

        $owner = $room->memberId($data['sk']);
        if ($room->isKicked($owner)) {
            return response()->json(['message' => 'kicked'], 403);
        }
        $bytes = base64_decode($data['d'], true);
        if ($bytes === false || strlen($bytes) < 12 + 16 + 100) {
            return response()->json(['message' => 'bad_image'], 422);
        }

        // one picture per phone: a new one replaces the old one
        Avatar::where('room_code', $room->code)->where('owner', $owner)->delete();
        if (Avatar::where('room_code', $room->code)->count() >= self::MAX_PER_ROOM) {
            return response()->json(['message' => 'too_many_images'], 429);
        }

        $avatar = Avatar::create([
            'room_code' => $room->code,
            'owner' => $owner,
            'mime' => 'application/octet-stream',
            'data' => $data['d'],
        ]);

        return response()->json(['id' => $avatar->id], 201);
    }

    /** The encrypted picture, only while its room is open. Never cached anywhere. */
    public function show(string $id): Response
    {
        $avatar = Avatar::find($id);
        if (! $avatar || ! Room::open($avatar->room_code)) {
            return response('', 404, ['Cache-Control' => 'no-store']);
        }

        return response(base64_decode($avatar->data), 200, [
            'Content-Type' => 'application/octet-stream',
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** A player who leaves deletes their own picture right away. */
    public function destroy(Request $request, string $code, string $id): JsonResponse
    {
        $room = Room::where('code', strtoupper($code))->first();
        $avatar = $room ? Avatar::where('room_code', $room->code)->find($id) : null;
        if (! $avatar) {
            return response()->json(['ok' => true]);
        }

        $sk = (string) $request->input('sk', '');
        $mine = preg_match('/^[A-Za-z0-9_-]{20,64}$/', $sk) && hash_equals((string) $avatar->owner, $room->memberId($sk));
        if (! $mine && ! $room->checkHostToken((string) $request->input('host_token', ''))) {
            return response()->json(['message' => 'forbidden'], 403);
        }
        $avatar->delete();

        return response()->json(['ok' => true]);
    }
}
