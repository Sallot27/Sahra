<?php

namespace App\Http\Controllers;

use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Files we may not publish (the owner's music, TV-show clips, intro films, meme pictures
 * and the recorded host voice) live in private/media, outside the public folder.
 * The private edition serves them here; the commercial edition answers 404 for all of them.
 */
class PrivateMediaController extends Controller
{
    public function show(string $dir, string $path): BinaryFileResponse
    {
        abort_if(config('sahra.edition') === 'commercial', 404);

        $root = realpath(base_path('private/media'));
        $file = realpath(base_path("private/media/{$dir}/{$path}"));
        abort_unless($root && $file && str_starts_with($file, $root.DIRECTORY_SEPARATOR) && is_file($file), 404);

        return response()->file($file, ['Cache-Control' => 'public, max-age=604800']);
    }
}
