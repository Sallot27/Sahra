<?php

namespace App\Http\Controllers;

use App\Models\Drawing;
use App\Models\Room;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DrawingController extends Controller
{
    /** highest colour index: 0 black, 1 own ink, 2 eraser, 3..18 palette */
    private const MAX_COLOUR = 18;

    private const MAX_STROKES = 400;

    private const MAX_POINTS = 12000;

    /** a long evening of drawing games stays far below this */
    private const MAX_PER_ROOM = 600;

    /** A phone uploads its drawing; the big screen then fetches it by id. */
    public function store(Request $request, string $code): JsonResponse
    {
        // a full pad is well under 200KB; refuse anything far bigger before parsing it
        if (strlen((string) $request->getContent()) > 300_000) {
            return response()->json(['message' => 'drawing_too_large'], 413);
        }

        $room = Room::open($code);
        if (! $room) {
            return response()->json(['message' => 'room_not_found'], 404);
        }
        if (Drawing::where('room_code', $room->code)->count() >= self::MAX_PER_ROOM) {
            return response()->json(['message' => 'too_many_drawings'], 429);
        }
        $strokes = $this->clean($request->input('strokes'));

        if ($strokes === []) {
            return response()->json(['message' => 'empty_drawing'], 422);
        }

        $drawing = Drawing::create([
            'room_code' => $room->code,
            'strokes' => json_encode($strokes, JSON_THROW_ON_ERROR),
        ]);

        return response()->json(['id' => $drawing->id], 201);
    }

    public function show(string $id): JsonResponse
    {
        $drawing = Drawing::find($id);
        if (! $drawing || ! Room::open($drawing->room_code)) {
            return response()->json(['message' => 'not_found'], 404);
        }

        return response()->json(['strokes' => json_decode($drawing->strokes, true)]);
    }

    /**
     * Strokes are [{c: 0..18, w: 1..5, p: [x, y, x, y, ...], f?: 1}] with coordinates 0..1000.
     * c: 0 black, 1 the player's ink, 2 eraser, 3.. palette colours. f = paint-bucket fill at the first point.
     * Anything else is dropped, and the total size is capped.
     */
    private function clean(mixed $input): array
    {
        if (! is_array($input)) {
            return [];
        }

        $out = [];
        $points = 0;

        foreach (array_slice($input, 0, self::MAX_STROKES) as $stroke) {
            if (! is_array($stroke) || ! isset($stroke['p']) || ! is_array($stroke['p'])) {
                continue;
            }

            $p = array_map(
                fn ($v) => max(0, min(1000, (int) $v)),
                array_slice(array_values($stroke['p']), 0, 2000),
            );
            if (count($p) % 2 === 1) {
                array_pop($p);
            }
            if (count($p) < 2) {
                continue;
            }

            $points += count($p);
            if ($points > self::MAX_POINTS) {
                break;
            }

            $c = $stroke['c'] ?? 0;
            $w = $stroke['w'] ?? 1;
            $one = [
                'c' => is_int($c) && $c >= 0 && $c <= self::MAX_COLOUR ? $c : 0,
                'w' => in_array($w, [1, 2, 3, 4, 5], true) ? $w : 1,
                'p' => $p,
            ];
            if (! empty($stroke['f'])) {
                $one['f'] = 1;
                $one['p'] = array_slice($p, 0, 2);
            }
            $out[] = $one;
        }

        return $out;
    }
}
