<?php

namespace App\Support;

use Illuminate\Support\Facades\Http;

/** Foto del producto como en el catálogo general: imagenes/{código principal}.jpg, si no .png. */
class FotoProducto
{
    public const BASE = 'https://hbhqbmzixgcvxkilwsau.supabase.co/storage/v1/object/public/imagenes_producto/imagenes/';

    public const SIN_IMAGEN = self::BASE.'no-image.jpg';

    /** Miniatura para listados: la tarjeta mide unos 150 px, así que 280 px alcanza y pesa mucho menos. */
    public static function miniatura(string $url, int $lado = 280, int $calidad = 45): string
    {
        $url = trim($url);
        if ($url === '' || ! str_contains($url, '/storage/v1/object/public/')) {
            return $url;
        }

        $thumb = str_replace('/storage/v1/object/public/', '/storage/v1/render/image/public/', $url);
        $thumb .= (str_contains($thumb, '?') ? '&' : '?').'width='.$lado.'&height='.$lado.'&resize=contain&quality='.$calidad;

        return $thumb;
    }

    /** URL sin extensión: se le agrega «.jpg» o «.png». */
    public static function base(?string $codigo): string
    {
        return self::BASE.rawurlencode(self::codigoPrincipal($codigo));
    }

    /**
     * URLs a probar, en orden. El bucket rechaza «#» en el nombre, y varias fotos
     * quedaron guardadas sin ese signo o bajo un código alterno.
     *
     * @return list<string>
     */
    public static function candidatas(?string $codigo, ?string $urlGuardada = null): array
    {
        $urls = [];
        $guardada = trim((string) $urlGuardada);
        if ($guardada !== '' && ! str_contains($guardada, 'no-image')) {
            $sinHash = self::sinHashEnArchivo($guardada);
            if ($sinHash !== $guardada && $sinHash !== '') {
                $urls[] = $sinHash;
            }
            $urls[] = self::urlVisible($guardada);
        }

        foreach (self::codigos($codigo) as $parte) {
            foreach (array_unique([$parte, ltrim($parte, '#')]) as $nombre) {
                if ($nombre === '') {
                    continue;
                }
                $base = self::BASE.rawurlencode($nombre);
                $urls[] = $base.'.jpg';
                $urls[] = $base.'.png';
            }
        }

        $urls[] = self::SIN_IMAGEN;

        return array_values(array_unique($urls));
    }

    /** @return list<string> */
    public static function codigos(?string $codigo): array
    {
        $partes = preg_split('#[/\s]+#', (string) $codigo) ?: [];
        $out = [];
        foreach ($partes as $parte) {
            $parte = trim($parte);
            if ($parte !== '' && ! in_array($parte, $out, true)) {
                $out[] = $parte;
            }
        }

        return $out;
    }

    /** El «#» en la ruta lo toma el navegador como ancla y no pide el archivo. */
    public static function urlVisible(string $url): string
    {
        return str_replace('#', '%23', $url);
    }

    public static function sinHashEnArchivo(string $url): string
    {
        $limpia = preg_replace('~/imagenes/(?:%23|#)~', '/imagenes/', $url);

        return is_string($limpia) ? $limpia : $url;
    }

    /** Primer tramo del código («A / B» o «A B» → «A»): el nombre de la foto en el bucket. */
    public static function codigoPrincipal(?string $codigo): string
    {
        $partes = explode('/', (string) $codigo);
        if (count($partes) === 1) {
            $partes = explode(' ', (string) $codigo);
        }

        return trim($partes[0]);
    }

    /**
     * Fotos adicionales por código principal.
     *
     * @param  iterable<string>  $codigos  códigos completos o principales
     * @return array<string, list<array{id: int, url: string}>>
     */
    public static function extras(iterable $codigos): array
    {
        $tieneTabla = \Illuminate\Support\Facades\Cache::remember(
            'schema.producto_imagenes',
            3600,
            fn () => \Illuminate\Support\Facades\Schema::hasTable('producto_imagenes')
        );
        if (! $tieneTabla) {
            return [];
        }
        $principales = collect($codigos)->map(fn ($c) => self::codigoPrincipal($c))->filter()->unique()->values()->all();
        if ($principales === []) {
            return [];
        }

        return \App\Models\ProductoImagen::query()->whereIn('codigo', $principales)->orderBy('orden')->orderBy('id')->get()
            ->groupBy('codigo')
            ->map(fn ($fotos) => $fotos->map(fn ($f) => ['id' => (int) $f->id, 'url' => $f->url])->values()->all())
            ->all();
    }

    /**
     * Fotos embebidas (data URI) para un PDF; se descargan en paralelo y la que no exista queda en null.
     *
     * @param  array<int|string, string>  $codigos  clave => código
     * @return array<int|string, ?string>
     */
    public static function embebidas(array $codigos): array
    {
        $out = array_fill_keys(array_keys($codigos), null);
        $pendientes = $codigos;
        foreach (['jpg' => 'image/jpeg', 'png' => 'image/png'] as $ext => $mime) {
            if ($pendientes === []) {
                break;
            }
            foreach (array_chunk($pendientes, 25, true) as $lote) {
                $respuestas = Http::pool(fn ($pool) => collect($lote)->map(
                    fn ($codigo, $clave) => $pool->as((string) $clave)->timeout(15)->get(self::base($codigo).'.'.$ext)
                )->all());
                foreach ($lote as $clave => $codigo) {
                    $r = $respuestas[(string) $clave] ?? null;
                    if ($r instanceof \Illuminate\Http\Client\Response && $r->successful() && str_starts_with((string) $r->header('Content-Type'), 'image/')) {
                        $out[$clave] = 'data:'.$mime.';base64,'.base64_encode($r->body());
                        unset($pendientes[$clave]);
                    }
                }
            }
        }

        return $out;
    }
}
