<?php

namespace App\Support;

use Illuminate\Support\Facades\Http;

/**
 * Reverb connection settings. On Laravel Cloud these REVERB_* variables are
 * injected automatically when a WebSocket application is attached.
 */
class Reverb
{
    /** Settings that are safe to send to the browser (never the secret). */
    public static function clientConfig(): array
    {
        $scheme = config('reverb.apps.apps.0.options.scheme', env('REVERB_SCHEME', 'https'));
        $port = (int) config('reverb.apps.apps.0.options.port', env('REVERB_PORT', 443));

        return [
            'key' => (string) config('reverb.apps.apps.0.key'),
            'host' => (string) (config('reverb.apps.apps.0.options.host') ?: request()->getHost()),
            'port' => $port,
            'tls' => $scheme === 'https',
        ];
    }

    public static function configured(): bool
    {
        return filled(config('reverb.apps.apps.0.key')) && filled(config('reverb.apps.apps.0.secret'));
    }

    /**
     * Signs a presence-channel subscription the same way Pusher does:
     * auth = key:HMAC_SHA256(secret, "socket_id:channel:channel_data").
     */
    public static function presenceAuth(string $socketId, string $channel, array $member): array
    {
        $key = (string) config('reverb.apps.apps.0.key');
        $secret = (string) config('reverb.apps.apps.0.secret');
        $channelData = json_encode($member, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $signature = hash_hmac('sha256', "{$socketId}:{$channel}:{$channelData}", $secret);

        return [
            'auth' => "{$key}:{$signature}",
            'channel_data' => $channelData,
        ];
    }

    /**
     * Ids of the members in a presence channel, asked from Reverb's HTTP API (the same API Pusher has).
     * Returns null when Reverb cannot be asked; callers then let the phone in rather than lock everyone out.
     */
    public static function channelUsers(string $channel): ?array
    {
        $appId = (string) config('reverb.apps.apps.0.app_id');
        $host = (string) config('reverb.apps.apps.0.options.host');
        if ($appId === '' || $host === '' || ! self::configured()) {
            return null;
        }

        $scheme = (string) config('reverb.apps.apps.0.options.scheme', 'https');
        $port = (int) config('reverb.apps.apps.0.options.port', 443);
        $path = "/apps/{$appId}/channels/{$channel}/users";
        $query = [
            'auth_key' => (string) config('reverb.apps.apps.0.key'),
            'auth_timestamp' => (string) time(),
            'auth_version' => '1.0',
        ];
        ksort($query);
        $qs = http_build_query($query);
        $query['auth_signature'] = hash_hmac('sha256', "GET\n{$path}\n{$qs}", (string) config('reverb.apps.apps.0.secret'));

        try {
            $res = Http::timeout(2)->get("{$scheme}://{$host}:{$port}{$path}", $query);
            if (! $res->ok()) {
                return null;
            }

            return array_values(array_filter(array_map(
                fn ($u) => is_array($u) && isset($u['id']) ? (string) $u['id'] : null,
                (array) $res->json('users', [])
            )));
        } catch (\Throwable) {
            return null;
        }
    }

    /** Signs a private-channel subscription: auth = key:HMAC_SHA256(secret, "socket_id:channel"). */
    public static function privateAuth(string $socketId, string $channel): array
    {
        $key = (string) config('reverb.apps.apps.0.key');
        $secret = (string) config('reverb.apps.apps.0.secret');

        return ['auth' => $key.':'.hash_hmac('sha256', "{$socketId}:{$channel}", $secret)];
    }

    /** A signed call to Reverb's HTTP API (the Pusher API). Returns the response or null. */
    private static function api(string $method, string $path, ?array $body = null): ?\Illuminate\Http\Client\Response
    {
        $appId = (string) config('reverb.apps.apps.0.app_id');
        $host = (string) config('reverb.apps.apps.0.options.host');
        if ($appId === '' || $host === '' || ! self::configured()) {
            return null;
        }
        $scheme = (string) config('reverb.apps.apps.0.options.scheme', 'https');
        $port = (int) config('reverb.apps.apps.0.options.port', 443);
        $path = "/apps/{$appId}".$path;
        $json = $body === null ? '' : json_encode($body);
        $query = [
            'auth_key' => (string) config('reverb.apps.apps.0.key'),
            'auth_timestamp' => (string) time(),
            'auth_version' => '1.0',
        ];
        if ($json !== '') {
            $query['body_md5'] = md5($json);
        }
        ksort($query);
        $qs = http_build_query($query);
        $query['auth_signature'] = hash_hmac('sha256', "{$method}\n{$path}\n{$qs}", (string) config('reverb.apps.apps.0.secret'));
        $url = "{$scheme}://{$host}:{$port}{$path}?".http_build_query($query);

        try {
            $req = Http::timeout(2);

            return $method === 'GET' ? $req->get($url) : $req->withBody($json, 'application/json')->post($url);
        } catch (\Throwable) {
            return null;
        }
    }

    /** How many connections the app has right now (null when Reverb cannot be asked). */
    public static function connections(): ?int
    {
        $res = self::api('GET', '/connections');

        return $res && $res->ok() && is_numeric($res->json('connections')) ? (int) $res->json('connections') : null;
    }

    /** Cuts every connection of one member (a removed or misbehaving phone). */
    public static function terminate(string $userId): bool
    {
        $res = self::api('POST', '/users/'.rawurlencode($userId).'/terminate_connections', []);

        return (bool) ($res && $res->successful());
    }
}
