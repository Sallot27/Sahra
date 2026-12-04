<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;

/**
 * URL of one of the game's scripts: the minified copy from public/js/min/ when it was built from the
 * current source (its first line holds the source's SHA-1), otherwise the source itself.
 * The version in the URL changes whenever the source does, so browsers never keep an old copy.
 */
class Asset
{
    public static function js(string $name): string
    {
        $src = public_path('js/'.$name);
        if (! is_file($src)) {
            return '/js/'.$name;
        }

        return Cache::rememberForever('asset:'.$name.':'.filemtime($src).':'.filesize($src), function () use ($name, $src) {
            $sha = sha1_file($src);
            $min = public_path('js/min/'.preg_replace('/\.js$/', '.min.js', $name));
            $head = is_file($min) ? (string) fread($fh = fopen($min, 'r'), 50) : '';
            if (isset($fh)) {
                fclose($fh);
            }
            $fresh = str_starts_with($head, '/*src:'.$sha.'*/');

            return ($fresh ? '/js/min/'.preg_replace('/\.js$/', '.min.js', $name) : '/js/'.$name).'?v='.substr($sha, 0, 10);
        });
    }

    /** a short id of this build, sent with error reports */
    public static function build(): string
    {
        return substr(sha1_file(public_path('js/sahra.js')) ?: '', 0, 8);
    }
}
