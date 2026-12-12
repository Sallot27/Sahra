<?php

namespace App\Http\Controllers;

use App\Models\Avatar;
use App\Models\Room;
use App\Support\Profanity;
use App\Support\Counter;
use App\Support\Health;
use App\Support\Reverb;
use Illuminate\Support\Facades\Cache;
use Illuminate\Database\UniqueConstraintViolationException;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class RoomController extends Controller
{
    private const LETTERS = 'ABCDEFGHJKLMNPQRSTUVWXYZ';

    /** a phone's secret (kept in its own tab) */
    private const SECRET = 'regex:/^[A-Za-z0-9_-]{20,64}$/';

    /** a public P-256 key, raw and base64 (65 bytes) */
    private const PUBKEY = 'regex:/^[A-Za-z0-9+\/]{86}[A-Za-z0-9+\/=]{2}$/';

    /** The big screen opens a room and gets a secret host token back. */
    public function store(Request $request): JsonResponse
    {
        // admission control: near the WebSocket plan's limit, no new evenings open (the screen waits in line and
        // tries again by itself), so the rooms already playing keep their places and nobody is cut off mid-game
        $max = max(1, (int) config('sahra.ws_max_connections'));
        $conns = Cache::remember('ws:conns', 5, fn () => Reverb::connections() ?? -1);
        if ($conns >= 0.9 * $max) {
            Health::count('busy');

            return response()->json(['message' => 'busy', 'retry_after' => 30], 503, ['Retry-After' => 30]);
        }

        if (! Reverb::configured()) {
            return response()->json(['message' => 'websockets_not_configured'], 503);
        }

        // Paid copies: only the big screen needs a purchase code, players join free.
        $codes = config('sahra.host_codes');
        if ($codes !== []) {
            $given = strtoupper(trim((string) $request->input('host_code', '')));
            $ok = false;
            foreach ($codes as $code) {
                $ok = hash_equals($code, $given) || $ok;
            }
            if (! $ok) {
                return response()->json(['message' => 'host_code_required'], 403);
            }
        }

        for ($attempt = 0; $attempt < 20; $attempt++) {
            $code = '';
            for ($i = 0; $i < 4; $i++) {
                $code .= self::LETTERS[random_int(0, strlen(self::LETTERS) - 1)];
            }

            $existing = Room::where('code', $code)->first();
            if ($existing && ! $existing->expired()) {
                continue; // code still in use
            }
            $existing?->delete(); // an old room goes with its pictures and drawings

            $token = Str::random(48);
            try {
                Room::create([
                    'code' => $code,
                    'host_token_hash' => hash('sha256', $token),
                    'last_active_at' => now(),
                ]);
            } catch (UniqueConstraintViolationException) {
                continue; // two screens drew the same code in the same instant: draw again
            }

            return response()->json(['code' => $code, 'host_token' => $token], 201);
        }

        return response()->json(['message' => 'no_free_code'], 503);
    }

    /**
     * Guessing codes: 20 wrong codes from one address lock that address out of joining for 10 minutes.
     * (24⁴ ≈ 330,000 codes; at 20 tries per 10 minutes, finding somebody's room by luck takes years.)
     */
    private const WRONG_CODES = 20;

    /**
     * Every lookup takes a ticket first (one atomic increment), so a burst of guesses fired at the same instant
     * cannot slip past the limit together; a right code gives its ticket back.
     */
    private function takeTicket(Request $request): ?JsonResponse
    {
        $key = 'miss|'.$request->ip();
        if (Counter::hit($key, 600) > self::WRONG_CODES) {
            Health::count('429');

            return response()->json(['message' => 'too_many_wrong_codes', 'retry_after' => Counter::resetsIn($key)], 429);
        }

        return null;
    }

    private function giveTicketBack(Request $request): void
    {
        Counter::giveBack('miss|'.$request->ip());
    }

    private function wrongCode(): JsonResponse
    {
        Health::count('miss');

        return response()->json(['message' => 'room_not_found'], 404);
    }

    /** A phone checks the code before connecting. */
    public function show(Request $request, string $code): JsonResponse
    {
        if ($stop = $this->takeTicket($request)) {
            return $stop;
        }
        $room = Room::open($code);

        if (! $room) {
            return $this->wrongCode();
        }
        $this->giveTicketBack($request);

        return response()->json(['code' => $room->code]);
    }

    /** The big screen ends the evening: the room is deleted with every picture and drawing in it. */
    public function destroy(Request $request, string $code): JsonResponse
    {
        $room = Room::where('code', strtoupper($code))->first();

        if (! $room) {
            return response()->json(['ok' => true]); // already gone
        }
        if (! $room->checkHostToken((string) $request->input('host_token', ''))) {
            return response()->json(['message' => 'forbidden'], 403);
        }

        $room->delete();

        return response()->json(['ok' => true]);
    }

    /** The big screen removes a player; that player cannot join this room again and their picture is deleted. */
    public function kick(Request $request, string $code): JsonResponse
    {
        $data = $request->validate([
            'host_token' => ['required', 'string', 'max:64'],
            'uid' => ['required', 'string', 'regex:/^[a-f0-9]{16}$/'],
        ]);
        $room = Room::open($code);

        if (! $room || ! $room->checkHostToken($data['host_token'])) {
            return response()->json(['message' => 'forbidden'], 403);
        }

        $kicked = $room->kicked ?? [];
        if (! in_array($data['uid'], $kicked, true) && count($kicked) < 100) {
            $kicked[] = $data['uid'];
        }
        $room->forceFill(['kicked' => $kicked])->save();
        Avatar::where('room_code', $room->code)->where('owner', $data['uid'])->delete();
        // and the phone is cut off right away (not only refused next time)
        Reverb::terminate('p-'.$data['uid']);

        return response()->json(['ok' => true]);
    }

    /** The big screen checks in every minute; a room it stops checking in on is deleted. */
    public function alive(Request $request, string $code): JsonResponse
    {
        $room = Room::open($code);

        if (! $room || ! $room->checkHostToken((string) $request->input('host_token', ''))) {
            return response()->json(['message' => 'forbidden'], $room ? 403 : 404);
        }

        $room->forceFill(['last_active_at' => now()])->save();

        // the screen tells how many WebSocket messages its room used since the last check-in
        $used = 0;
        foreach (['o', 'd', 'i'] as $k) {
            $n = $request->input($k);
            if (is_int($n) && $n >= 0 && $n <= 200000) {
                $used += $k === 'i' ? 2 * $n : $n;
            }
        }
        Health::addMessages($used);

        return response()->json(['ok' => true]);
    }

    /**
     * Authorizes joining the room's presence channel. Only the holder of the host token may join
     * as the host; everyone else joins as a player. The member id comes from the phone's secret,
     * and the member info carries the phone's public key, so messages in the room can be
     * encrypted end to end and nobody can speak for somebody else.
     */
    public function auth(Request $request): JsonResponse
    {
        $data = $request->validate([
            'socket_id' => ['required', 'string', 'regex:/^\d+\.\d+$/'],
            // the room's shared channel, or one phone's own line to the big screen
            'channel_name' => ['required', 'string', 'regex:/^(presence-room\.[A-Z]{4}|private-p\.[A-Z]{4}\.[a-f0-9]{16})$/'],
            'sk' => ['required', 'string', self::SECRET],
            'name' => ['nullable', 'string', 'max:14'],
            'host_token' => ['nullable', 'string', 'max:64'],
            'ek' => ['nullable', 'string', self::PUBKEY],  // key exchange (ECDH)
            'vk' => ['nullable', 'string', self::PUBKEY],  // the big screen's signing key (ECDSA)
        ]);

        if ($stop = $this->takeTicket($request)) {
            return $stop;
        }
        $private = str_starts_with($data['channel_name'], 'private-p.');
        $code = substr($data['channel_name'], $private ? strlen('private-p.') : strlen('presence-room.'), 4);
        $room = Room::open($code);

        if (! $room) {
            return $this->wrongCode();
        }
        $this->giveTicketBack($request);

        $isHost = $room->checkHostToken($data['host_token'] ?? null);
        $uid = $room->memberId($data['sk']);

        if ($private) {
            // a phone's line: only that phone and the room's big screen may listen and talk on it
            $owner = substr($data['channel_name'], -16);
            if (! $isHost && ($owner !== $uid || $room->isKicked($uid))) {
                return response()->json(['message' => 'forbidden'], 403);
            }

            return response()->json(Reverb::privateAuth($data['socket_id'], $data['channel_name']));
        }

        if (empty($data['ek'])) {
            return response()->json(['message' => 'key_required'], 422);
        }
        $userId = ($isHost ? 'h-' : 'p-').$uid;

        if ($isHost && empty($data['vk'])) {
            return response()->json(['message' => 'signing_key_required'], 422);
        }
        if (! $isHost && $room->isKicked($uid)) {
            return response()->json(['message' => 'kicked'], 403);
        }
        if (! $isHost && Profanity::contains((string) ($data['name'] ?? ''))) {
            return response()->json(['message' => 'bad_name'], 422);
        }
        if (! $isHost) {
            // a full room refuses new phones (someone already inside may always come back)
            // asked of Reverb at most every 2 seconds per room: a whole family joining at once shares one answer
            $members = Cache::remember('cu:'.$data['channel_name'], 2, fn () => Reverb::channelUsers($data['channel_name']));
            if (is_array($members) && ! in_array($userId, $members, true) && count($members) >= Room::MAX_MEMBERS) {
                return response()->json(['message' => 'room_full'], 409);
            }
        }
        if ($isHost) {
            $room->forceFill(['last_active_at' => now()])->save();
        }

        $info = [
            'role' => $isHost ? 'host' : 'player',
            'name' => Str::limit(trim((string) ($data['name'] ?? '')), 14, '') ?: 'لاعب',
            'ek' => $data['ek'],
        ];
        if ($isHost) {
            $info['vk'] = $data['vk'];
        }

        return response()->json(Reverb::presenceAuth($data['socket_id'], $data['channel_name'], [
            'user_id' => $userId,
            'user_info' => $info,
        ]));
    }
}
