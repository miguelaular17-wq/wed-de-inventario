<?php

namespace App\Support;

/**
 * Caché de payloads grandes en disco (JSON.gz).
 * Codifica en streaming hacia gzip para no duplicar en RAM el payload
 * (json_encode completo + estructura = OOM a 512M).
 */
class LargeFileCache
{
    /** Si el JSON estimado supera esto, no se escribe (el request sigue sirviendo). */
    private const MAX_JSON_BYTES = 80_000_000;

    /** No intentar cachear si ya usamos más de este % del memory_limit. */
    private const MAX_USAGE_RATIO = 0.70;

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
        unset($raw);
        if ($json === false || $json === '') {
            return null;
        }

        // Asociativo: una sola copia (evita stdClass + objectToArray).
        $decoded = json_decode($json, true);
        unset($json);

        return $decoded;
    }

    public static function put(string $key, mixed $value, int $seconds): bool
    {
        if (! self::hasMemoryHeadroom()) {
            return false;
        }

        $dir = dirname(self::path($key));
        if (! is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }

        $path = self::path($key);
        $tmp = $path.'.tmp.'.getmypid();
        $gz = @gzopen($tmp, 'wb6');
        if ($gz === false) {
            return false;
        }

        $bytes = 0;
        try {
            $bytes = self::streamJson($gz, $value);
        } catch (\Throwable) {
            @gzclose($gz);
            @unlink($tmp);

            return false;
        }
        @gzclose($gz);

        if ($bytes <= 0 || $bytes > self::MAX_JSON_BYTES) {
            @unlink($tmp);

            return false;
        }

        if (! @rename($tmp, $path)) {
            @unlink($tmp);

            return false;
        }
        @file_put_contents($path.'.ttl', (string) (time() + max(1, $seconds)));

        return true;
    }

    public static function forget(string $key): void
    {
        $path = self::path($key);
        @unlink($path);
        @unlink($path.'.ttl');
    }

    private static function hasMemoryHeadroom(): bool
    {
        $limit = self::memoryLimitBytes();
        if ($limit <= 0) {
            return true;
        }

        return memory_get_usage(true) < (int) ($limit * self::MAX_USAGE_RATIO);
    }

    private static function memoryLimitBytes(): int
    {
        $limit = (string) ini_get('memory_limit');
        if ($limit === '-1' || $limit === '') {
            return 0;
        }
        $n = (int) $limit;
        $u = strtoupper(substr($limit, -1));

        return match ($u) {
            'G' => $n * 1024 * 1024 * 1024,
            'M' => $n * 1024 * 1024,
            'K' => $n * 1024,
            default => (int) $limit,
        };
    }

    /**
     * Escribe JSON comprimido sin materializar el string completo.
     * @param resource $gz
     */
    private static function streamJson($gz, mixed $value): int
    {
        if (is_array($value)) {
            $isList = array_is_list($value);
            $bytes = 0;
            $bytes += self::gzWrite($gz, $isList ? '[' : '{');
            $first = true;
            foreach ($value as $k => $v) {
                if (! $first) {
                    $bytes += self::gzWrite($gz, ',');
                }
                $first = false;
                if (! $isList) {
                    $bytes += self::gzWrite($gz, json_encode((string) $k, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
                    $bytes += self::gzWrite($gz, ':');
                }
                $bytes += self::streamJson($gz, $v);
                if ($bytes > self::MAX_JSON_BYTES) {
                    throw new \RuntimeException('LargeFileCache payload too large');
                }
            }
            $bytes += self::gzWrite($gz, $isList ? ']' : '}');

            return $bytes;
        }

        if (is_object($value)) {
            if ($value instanceof \JsonSerializable) {
                return self::streamJson($gz, $value->jsonSerialize());
            }
            // stdClass / Eloquent-like: propiedades públicas
            return self::streamJson($gz, get_object_vars($value) ?: (array) $value);
        }

        $chunk = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        if ($chunk === false) {
            throw new \RuntimeException('LargeFileCache json_encode failed');
        }

        return self::gzWrite($gz, $chunk);
    }

    /** @param resource $gz */
    private static function gzWrite($gz, string $chunk): int
    {
        $n = strlen($chunk);
        if ($n === 0) {
            return 0;
        }
        if (@gzwrite($gz, $chunk) === false) {
            throw new \RuntimeException('LargeFileCache gzwrite failed');
        }

        return $n;
    }

    private static function path(string $key): string
    {
        return storage_path('framework/cache/large/'.hash('sha256', $key).'.json.gz');
    }
}
