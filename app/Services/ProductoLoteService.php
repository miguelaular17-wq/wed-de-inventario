<?php

namespace App\Services;

use App\Models\V2\ProductoLote;
use App\Models\V2\ProductoLoteConfig;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class ProductoLoteService
{
    /**
     * Parte la existencia en lotes del tamaño indicado.
     * Ej.: tamaño 5 y stock 14 → [5, 5, 4]; stock 15 → [5, 5, 5].
     *
     * @return list<array{numero: int, cantidad: int}>
     */
    public function calcularLotes(int $existencia, int $cantidadPorLote): array
    {
        if ($cantidadPorLote < 1) {
            throw ValidationException::withMessages([
                'cantidad_por_lote' => 'La cantidad por lote debe ser al menos 1.',
            ]);
        }

        $existencia = max(0, $existencia);
        if ($existencia === 0) {
            return [];
        }

        $completos = intdiv($existencia, $cantidadPorLote);
        $sobrante = $existencia % $cantidadPorLote;
        $lotes = [];
        $n = 1;

        for ($i = 0; $i < $completos; $i++) {
            $lotes[] = ['numero' => $n++, 'cantidad' => $cantidadPorLote];
        }
        if ($sobrante > 0) {
            $lotes[] = ['numero' => $n, 'cantidad' => $sobrante];
        }

        return $lotes;
    }

    public function tablasListas(): bool
    {
        return Schema::hasTable('producto_lotes') && Schema::hasTable('producto_lote_configs');
    }

    public function config(int $productoId, string $sede): ?ProductoLoteConfig
    {
        if (! $this->tablasListas()) {
            return null;
        }

        return ProductoLoteConfig::query()
            ->where('producto_id', $productoId)
            ->where('sede', strtoupper($sede))
            ->first();
    }

    /** @return Collection<int, ProductoLote> */
    public function lotes(int $productoId, string $sede): Collection
    {
        if (! $this->tablasListas()) {
            return collect();
        }

        return ProductoLote::query()
            ->where('producto_id', $productoId)
            ->where('sede', strtoupper($sede))
            ->orderBy('numero')
            ->get();
    }

    /**
     * Guarda el tamaño de lote, regenera filas según stock actual y aplica fechas.
     *
     * @param  array<int, array{numero?: int, fecha_vencimiento?: string|null, notas?: string|null}>  $fechas
     */
    public function guardar(int $productoId, string $sede, int $cantidadPorLote, array $fechas, ?int $userId = null): Collection
    {
        if (! $this->tablasListas()) {
            throw ValidationException::withMessages([
                'lotes' => 'Falta migrar las tablas de lotes. Ejecuta php artisan migrate.',
            ]);
        }

        $sede = strtoupper(trim($sede));
        $existencia = (int) (DB::connection('pgsql')
            ->table('inventario_v2.stock_actual')
            ->where('producto_id', $productoId)
            ->where('sede', $sede)
            ->value('existencia') ?? 0);

        $estructura = $this->calcularLotes($existencia, $cantidadPorLote);
        $porNumero = [];
        foreach ($fechas as $fila) {
            $num = (int) ($fila['numero'] ?? 0);
            if ($num > 0) {
                $porNumero[$num] = $fila;
            }
        }

        $manual = [];
        foreach ($estructura as $lote) {
            $extra = $porNumero[$lote['numero']] ?? [];
            $manual[] = [
                'numero' => $lote['numero'],
                'cantidad' => $lote['cantidad'],
                'fecha_vencimiento' => $extra['fecha_vencimiento'] ?? null,
                'notas' => $extra['notas'] ?? null,
            ];
        }

        return $this->guardarManual($productoId, $sede, $manual, $userId, $cantidadPorLote);
    }

    /**
     * Guarda lotes capturados a mano (número automático, cantidad editable).
     *
     * @param  array<int, array{numero?: int, cantidad?: int|string, fecha_vencimiento?: string|null, notas?: string|null}>  $lotes
     */
    public function guardarManual(int $productoId, string $sede, array $lotes, ?int $userId = null, ?int $cantidadPorLote = null): Collection
    {
        if (! $this->tablasListas()) {
            throw ValidationException::withMessages([
                'lotes' => 'Falta migrar las tablas de lotes. Ejecuta php artisan migrate.',
            ]);
        }

        $sede = strtoupper(trim($sede));
        $existencia = (int) (DB::connection('pgsql')
            ->table('inventario_v2.stock_actual')
            ->where('producto_id', $productoId)
            ->where('sede', $sede)
            ->value('existencia') ?? 0);

        $limpios = [];
        $suma = 0;
        $n = 1;
        foreach ($lotes as $fila) {
            $cant = (int) ($fila['cantidad'] ?? 0);
            if ($cant < 1) {
                continue;
            }
            $fecha = $fila['fecha_vencimiento'] ?? null;
            if (is_string($fecha)) {
                $fecha = trim($fecha);
            }
            if ($fecha === null || $fecha === '') {
                throw ValidationException::withMessages([
                    'lotes' => 'No se puede guardar ningún lote sin fecha de vencimiento.',
                ]);
            }
            $limpios[] = [
                'numero' => $n++,
                'cantidad' => $cant,
                'fecha_vencimiento' => $fecha,
                'notas' => isset($fila['notas']) ? (string) $fila['notas'] : null,
            ];
            $suma += $cant;
        }

        if ($limpios === []) {
            throw ValidationException::withMessages([
                'lotes' => 'Agrega al menos un lote con cantidad.',
            ]);
        }

        if ($suma > $existencia) {
            throw ValidationException::withMessages([
                'lotes' => "No puedes registrar más stock del que tiene la sede ({$suma} und. vs existencia {$existencia}).",
            ]);
        }

        $tamConfig = $cantidadPorLote;
        if ($tamConfig === null || $tamConfig < 1) {
            $tamConfig = max(1, (int) round($suma / max(1, count($limpios))));
        }

        return DB::connection('pgsql')->transaction(function () use ($productoId, $sede, $tamConfig, $limpios, $userId) {
            ProductoLoteConfig::query()->updateOrCreate(
                ['producto_id' => $productoId, 'sede' => $sede],
                [
                    'cantidad_por_lote' => $tamConfig,
                    'actualizado_by' => $userId,
                ]
            );

            $vivos = [];
            foreach ($limpios as $lote) {
                $row = ProductoLote::query()->updateOrCreate(
                    [
                        'producto_id' => $productoId,
                        'sede' => $sede,
                        'numero' => $lote['numero'],
                    ],
                    [
                        'cantidad' => $lote['cantidad'],
                        'fecha_vencimiento' => $lote['fecha_vencimiento'],
                        'notas' => $lote['notas'],
                        'actualizado_by' => $userId,
                    ]
                );
                $vivos[] = $row->id;
            }

            ProductoLote::query()
                ->where('producto_id', $productoId)
                ->where('sede', $sede)
                ->when($vivos !== [], fn ($q) => $q->whereNotIn('id', $vivos), fn ($q) => $q)
                ->delete();

            return ProductoLote::query()
                ->where('producto_id', $productoId)
                ->where('sede', $sede)
                ->orderBy('numero')
                ->get();
        });
    }
}
