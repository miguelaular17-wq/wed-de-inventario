<?php

namespace App\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Imagen de producto subida desde la ficha: se reduce (máx. 900 px, JPEG) y se sube al bucket
 * público "user" de Supabase (carpeta productos/). Sin credenciales se guarda en el disco "public" local.
 * La URL resultante se guarda como edición manual (url_imagen) y el sincronizador no la pisa.
 */
class ProductoImagenStorage
{
    public const BUCKET = 'user';

    public const CARPETA = 'productos';

    public const LADO_MAX = 900;

    public function guardar(int $productoId, UploadedFile $imagen): string
    {
        $jpeg = $this->reducir($imagen);
        $nombre = 'producto_'.$productoId.'_'.now()->format('YmdHis').'_'.Str::lower(Str::random(6)).'.jpg';

        return $this->supabaseDisponible()
            ? $this->subirASupabase($nombre, $jpeg)
            : $this->guardarLocal($nombre, $jpeg);
    }

    /** Borra el archivo solo si lo subimos nosotros (no toca URLs externas del sincronizador). */
    public function borrarSiPropia(?string $url): void
    {
        if (! $url) {
            return;
        }

        $prefijo = $this->baseUrl().'/storage/v1/object/public/'.self::BUCKET.'/'.self::CARPETA.'/';
        if (str_starts_with($url, $prefijo)) {
            if (! $this->supabaseDisponible()) {
                return;
            }
            try {
                Http::withoutVerifying()
                    ->timeout(20)
                    ->withHeaders(['Authorization' => 'Bearer '.$this->apiKey()])
                    ->delete($this->baseUrl().'/storage/v1/object/'.self::BUCKET.'/'.self::CARPETA.'/'.rawurlencode(substr($url, strlen($prefijo))));
            } catch (\Throwable $e) {
                Log::warning('No se pudo borrar imagen anterior de producto', ['url' => $url, 'error' => $e->getMessage()]);
            }

            return;
        }

        $local = url(Storage::disk('public')->url(self::CARPETA.'/'));
        if (str_starts_with($url, $local)) {
            Storage::disk('public')->delete(self::CARPETA.'/'.basename($url));
        }
    }

    private function reducir(UploadedFile $archivo): string
    {
        $binario = (string) file_get_contents($archivo->getRealPath());
        $src = $binario !== '' && function_exists('imagecreatefromstring') ? @imagecreatefromstring($binario) : false;
        if (! $src) {
            throw ValidationException::withMessages(['imagen' => 'No se pudo leer la imagen. Usa un archivo JPG, PNG o WEBP.']);
        }

        $src = $this->corregirOrientacion($src, $archivo);
        $ancho = imagesx($src);
        $alto = imagesy($src);
        $escala = min(1, self::LADO_MAX / max($ancho, $alto));
        $nw = max(1, (int) round($ancho * $escala));
        $nh = max(1, (int) round($alto * $escala));

        $dst = imagecreatetruecolor($nw, $nh);
        imagefill($dst, 0, 0, imagecolorallocate($dst, 255, 255, 255));
        imagecopyresampled($dst, $src, 0, 0, 0, 0, $nw, $nh, $ancho, $alto);
        imagedestroy($src);

        ob_start();
        imagejpeg($dst, null, 85);
        imagedestroy($dst);

        return (string) ob_get_clean();
    }

    private function corregirOrientacion(\GdImage $src, UploadedFile $archivo): \GdImage
    {
        if (! function_exists('exif_read_data') || ! str_contains(strtolower((string) $archivo->getMimeType()), 'jpeg')) {
            return $src;
        }
        $exif = @exif_read_data($archivo->getRealPath());
        $rotar = match ((int) ($exif['Orientation'] ?? 1)) {
            3 => 180,
            6 => -90,
            8 => 90,
            default => 0,
        };
        if ($rotar === 0) {
            return $src;
        }
        $girada = imagerotate($src, $rotar, 0);
        if ($girada) {
            imagedestroy($src);

            return $girada;
        }

        return $src;
    }

    private function subirASupabase(string $nombre, string $jpeg): string
    {
        $response = Http::withoutVerifying()
            ->timeout(60)
            ->withHeaders([
                'Authorization' => 'Bearer '.$this->apiKey(),
                'Content-Type' => 'image/jpeg',
                'x-upsert' => 'true',
            ])
            ->withBody($jpeg, 'image/jpeg')
            ->post($this->baseUrl().'/storage/v1/object/'.self::BUCKET.'/'.self::CARPETA.'/'.$nombre);

        if (! $response->successful()) {
            throw ValidationException::withMessages(['imagen' => 'No se pudo subir la imagen a Supabase: '.$response->body()]);
        }

        return $this->baseUrl().'/storage/v1/object/public/'.self::BUCKET.'/'.self::CARPETA.'/'.$nombre;
    }

    private function guardarLocal(string $nombre, string $jpeg): string
    {
        $path = self::CARPETA.'/'.$nombre;
        if (! Storage::disk('public')->put($path, $jpeg)) {
            throw ValidationException::withMessages(['imagen' => 'No se pudo guardar la imagen en el disco local.']);
        }

        return url(Storage::disk('public')->url($path));
    }

    public function supabaseDisponible(): bool
    {
        return $this->apiKey() !== '';
    }

    private function baseUrl(): string
    {
        return rtrim((string) (env('SUPABASE_URL') ?: 'https://hbhqbmzixgcvxkilwsau.supabase.co'), '/');
    }

    private function apiKey(): string
    {
        return trim((string) (env('SUPABASE_KEY') ?: env('SUPABASE_SERVICE_ROLE_KEY') ?: env('SUPABASE_ANON_KEY') ?: ''));
    }
}
