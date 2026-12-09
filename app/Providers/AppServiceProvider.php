<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // scoped() = singleton por request en PHP-FPM.
        // El cach\u00e9 de instancia ($loadForSedeCache) se comparte dentro del request
        // y se libera autom\u00e1ticamente al terminar. Evita reconstruir la colecci\u00f3n de
        // 12,947 productos cuando m\u00faltiples m\u00e9todos la solicitan en el mismo request.
        $this->app->scoped(\App\Services\InventarioV2Repository::class);
        $this->app->scoped(\App\Services\ProductRepository::class);
        $this->app->scoped(\App\Services\AccesosService::class);
    }

    public function boot(): void
    {
        // Catálogo multisede (stock/ventas) necesita más de 512M al armar caché.
        $limit = (string) ini_get('memory_limit');
        if ($limit !== '-1') {
            $bytes = match (true) {
                str_ends_with(strtoupper($limit), 'G') => (int) $limit * 1024 * 1024 * 1024,
                str_ends_with(strtoupper($limit), 'M') => (int) $limit * 1024 * 1024,
                str_ends_with(strtoupper($limit), 'K') => (int) $limit * 1024,
                default => (int) $limit,
            };
            if ($bytes > 0 && $bytes < 1536 * 1024 * 1024) {
                @ini_set('memory_limit', '1536M');
            }
        }

        // Forzar zona horaria a Caracas sin depender del servidor o variables de entorno
        date_default_timezone_set('America/Caracas');
        config(['app.timezone' => 'America/Caracas']);
        \Carbon\Carbon::setFallbackLocale('es');

        \Illuminate\Pagination\Paginator::useBootstrapFive();

        // Logging de SQL solo en entorno de desarrollo (DEBUG=true)
        // En producción se omite para eliminar escrituras síncronas a disco por cada query
        if (config('app.debug')) {
            \Illuminate\Support\Facades\DB::listen(function ($query) {
                if ($query->time < 100) {
                    return;
                }
                \Illuminate\Support\Facades\Log::info(sprintf(
                    '[SQL] %.2f ms | %s',
                    $query->time,
                    $query->sql
                ));
            });
        }

        \Illuminate\Pagination\Paginator::useBootstrapFive();

        // Se registran al resolver el compilador: crearlo aquí exige storage/framework/views, que en el build
        // de Docker todavía no existe cuando composer corre package:discover.
        $this->callAfterResolving('blade.compiler', function (\Illuminate\View\Compilers\BladeCompiler $blade) {
            // @accesible('nombre.ruta') … @endaccesible: oculta atajos a accesos desactivados por el administrador.
            $blade->if('accesible', fn (string $ruta) => ! app(\App\Services\AccesosService::class)->rutaBloqueada(auth()->user(), $ruta));
            // @accesoRapido('rapido_etiquetas') … @endaccesoRapido: atajos de la pantalla de inicio de sesión.
            $blade->if('accesoRapido', fn (string $clave) => app(\App\Services\AccesosService::class)->accesoRapidoActivo($clave));
        });

        if ($path = env('SESSION_PATH')) {
            if (! is_dir($path)) {
                @mkdir($path, 0755, true);
            }
            config(['session.files' => $path]);
        }

        if ($cachePath = env('CACHE_PATH')) {
            if (! is_dir($cachePath)) {
                @mkdir($cachePath, 0755, true);
            }
            config(['cache.stores.file.path' => $cachePath]);
        }
    }
}
