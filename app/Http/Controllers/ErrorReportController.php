<?php

namespace App\Http\Controllers;

use App\Support\Health;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * The game page reports its own errors here, so a game that breaks on someone's phone shows up
 * in the app's log (Laravel Cloud → Logs). No names, answers or pictures are sent: only the error
 * text, where it happened, the game and the device type.
 */
class ErrorReportController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'm' => ['required', 'string', 'max:300'],
            'at' => ['nullable', 'string', 'max:200'],
            'stack' => ['nullable', 'string', 'max:1500'],
            'game' => ['nullable', 'string', 'max:20', 'regex:/^[a-z]*$/'],
            'ph' => ['nullable', 'string', 'max:20', 'regex:/^[a-z0-9]*$/'],
            'role' => ['nullable', 'string', 'in:host,player,none'],
            'v' => ['nullable', 'string', 'max:20'],
        ]);

        Log::warning('sahra client error: '.$data['m'], [
            'at' => $data['at'] ?? null,
            'stack' => $data['stack'] ?? null,
            'game' => $data['game'] ?? null,
            'phase' => $data['ph'] ?? null,
            'role' => $data['role'] ?? null,
            'build' => $data['v'] ?? null,
            'ua' => substr((string) $request->userAgent(), 0, 160),
        ]);

        // the load test's own reports are not phones in trouble
        if (! str_starts_with($data['m'], 'loadtest')) {
            Health::count('client');
        }

        return response()->json(['ok' => true], 202);
    }
}
