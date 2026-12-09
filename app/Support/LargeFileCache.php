<?php

namespace App\Support;

/**
 * Caché de payloads grandes en disco (JSON.gz).
 * Evita el OOM de Illuminate\Cache\FileStore al hacer serialize() de matrices
 * de inventario (productos + stock + ventas por sede).
 */
class LargeFileCache
{
    /** Límite blando: si el JSON supera esto, no se escribe (sigue sirviendo en el request). */
    private const MAX_JSON_BYTES = 80_000_000;

    public static function get(string $key): mixed
    {
        $path = self::path($key);
        $ttlPath = $path.'.ttl';
        if (! is_file($path) || ! is_file($ttlPath)) {
            return null;
        }
        $expires = (int) @file_get_contents($ttlPath);
        if ($expires > 0 && $expires < time()) {
            @unlink($path);
            @unlink($ttlPath);

            return null;
        }

        $raw = @file_get_contents($path);
        if ($raw === false || $raw === '') {
            return null;
        }
        $json = @gzdecode($raw);
        if ($json === false) {
            return null;
        }

        return json_decode($json, false);
    }

    public static function put(string $key, mixed $value, int $seconds): bool
    {
        $dir = dirname(self::path($key));
        if (! is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }

        $json = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        if ($json === false) {
            return false;
        }
        if (strlen($json) > self::MAX_JSON_BYTES) {
            return false;
        }

        $gz = gzencode($json, 6);
        if ($gz === false) {
            return false;
        }

        $path = self::path($key);
        $tmp = $path.'.tmp.'.getmypid();
        if (@file_put_contents($tmp, $gz) === false) {
            return false;
        }
        @rename($tmp, $path);
        @file_put_contents($path.'.ttl', (string) (time() + max(1, $seconds)));

        return true;
    }

    public static function forget(string $key): void
    {
        $path = self::path($key);
        @unlink($path);
        @unlink($path.'.ttl');
    }

    private static function path(string $key): string
    {
        return storage_path('framework/cache/large/'.hash('sha256', $key).'.json.gz');
    }
}
