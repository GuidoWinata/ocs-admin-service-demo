<?php

namespace App\Support;

use InvalidArgumentException;

class ReleaseUrl
{
    public static function base(): string
    {
        $url = config('app.url');
        $message = 'Konfigurasi URL rilis belum valid. Atur APP_URL ke URL HTTPS tanpa kredensial, query, atau fragment. Demo lokal hanya mendukung http://127.0.0.1.';

        if (! is_string($url) || $url === '' || strlen($url) > 2048
            || preg_match('/[\x00-\x20\x7f]/', $url)
            || ! filter_var($url, FILTER_VALIDATE_URL)) {
            throw new InvalidArgumentException($message);
        }

        $parts = parse_url($url);
        if ($parts === false || empty($parts['host'])
            || array_intersect(['user', 'pass', 'query', 'fragment'], array_keys($parts))) {
            throw new InvalidArgumentException($message);
        }

        $scheme = strtolower($parts['scheme'] ?? '');
        $demo = app()->environment('local', 'testing')
            && $scheme === 'http' && $parts['host'] === '127.0.0.1';
        if ($scheme !== 'https' && ! $demo) {
            throw new InvalidArgumentException($message);
        }

        $port = isset($parts['port']) ? ':'.$parts['port'] : '';

        return $scheme.'://'.$parts['host'].$port.rtrim($parts['path'] ?? '', '/');
    }

    /** @param array<string, string> $parameters */
    public static function route(string $name, array $parameters = []): string
    {
        return self::base().route($name, $parameters, false);
    }

    public static function updaterEndpoint(): string
    {
        return self::base().'/api/v1/desktop/windows/x86_64/{{current_version}}';
    }
}
