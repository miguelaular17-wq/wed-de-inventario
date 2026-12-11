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
    /** Días hacia adelante para considerar un lote “por vencer”. */
    public const DIAS_POR_VENCER = 30;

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
            $notas = isset($fila['notas']) ? trim((string) $fila['notas']) : '';
            $fechaCarbon = \Carbon\Carbon::parse($fecha)->startOfDay();
            if ($fechaCarbon->lt(now()->startOfDay()) && mb_strlen($notas) < 3) {
                throw ValidationException::withMessages([
                    'lotes' => 'Los lotes vencidos requieren una nota con el estado del producto (mín. 3 caracteres).',
                ]);
            }
            $limpios[] = [
                'numero' => $n++,
                'cantidad' => $cant,
                'fecha_vencimiento' => $fecha,
                'notas' => $notas !== '' ? $notas : null,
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

    /**
     * Actualiza solo notas/estado de lotes guardados (no cambia cantidad ni fecha).
     * En vencidos la nota es obligatoria.
     *
     * @param  array<int, array{id?: int, notas?: string|null}>  $estados
     */
    public function actualizarNotas(int $productoId, string $sede, array $estados, ?int $userId = null): void
    {
        if (! $this->tablasListas()) {
            throw ValidationException::withMessages([
                'lotes' => 'Falta migrar las tablas de lotes.',
            ]);
        }

        $sede = strtoupper(trim($sede));
        $hoy = now()->startOfDay();
        $porId = [];
        foreach ($estados as $fila) {
            $id = (int) ($fila['id'] ?? 0);
            if ($id > 0) {
                $porId[$id] = trim((string) ($fila['notas'] ?? ''));
            }
        }
        if ($porId === []) {
            throw ValidationException::withMessages([
                'estados' => 'No hay notas para guardar.',
            ]);
        }

        $lotes = ProductoLote::query()
            ->where('producto_id', $productoId)
            ->where('sede', $sede)
            ->whereIn('id', array_keys($porId))
            ->get();

        if ($lotes->isEmpty()) {
            throw ValidationException::withMessages([
                'estados' => 'No se encontraron lotes para actualizar.',
            ]);
        }

        foreach ($lotes as $lote) {
            $nota = $porId[$lote->id] ?? '';
            $vencido = $lote->fecha_vencimiento && $lote->fecha_vencimiento->lt($hoy);
            if ($vencido && mb_strlen($nota) < 3) {
                throw ValidationException::withMessages([
                    'estados' => 'Cada lote vencido debe tener una nota con el estado del producto (mín. 3 caracteres).',
                ]);
            }
            $lote->notas = $nota !== '' ? $nota : null;
            $lote->actualizado_by = $userId;
            $lote->save();
        }
    }

    /** @deprecated Usa actualizarNotas */
    public function actualizarEstadosVencidos(int $productoId, string $sede, array $estados, ?int $userId = null): void
    {
        $this->actualizarNotas($productoId, $sede, $estados, $userId);
    }

    /** @return Collection<int, int> */
    private function productoIdsConStock(string $sede): Collection
    {
        return DB::connection('pgsql')
            ->table('inventario_v2.stock_actual')
            ->where('sede', $sede)
            ->where('existencia', '>', 0)
            ->pluck('producto_id');
    }

    /**
     * Contadores de alerta para la sede (lotes con stock de producto > 0).
     *
     * @return array{vencidos: int, por_vencer: int, sin_estado: int}
     */
    public function alertaResumen(string $sede): array
    {
        if (! $this->tablasListas()) {
            return ['vencidos' => 0, 'por_vencer' => 0, 'sin_estado' => 0];
        }

        $sede = strtoupper(trim($sede));
        $ids = $this->productoIdsConStock($sede);
        if ($ids->isEmpty()) {
            return ['vencidos' => 0, 'por_vencer' => 0, 'sin_estado' => 0];
        }

        $hoy = now()->toDateString();
        $limite = now()->addDays(self::DIAS_POR_VENCER)->toDateString();

        $base = ProductoLote::query()
            ->where('sede', $sede)
            ->whereIn('producto_id', $ids)
            ->whereNotNull('fecha_vencimiento');

        $vencidos = (clone $base)->whereDate('fecha_vencimiento', '<', $hoy)->count();
        $porVencer = (clone $base)
            ->whereDate('fecha_vencimiento', '>=', $hoy)
            ->whereDate('fecha_vencimiento', '<=', $limite)
            ->count();
        $sinEstado = (clone $base)
            ->whereDate('fecha_vencimiento', '<', $hoy)
            ->where(function ($w) {
                $w->whereNull('notas')
                    ->orWhereRaw("TRIM(notas) = ''")
                    ->orWhereRaw('LENGTH(TRIM(notas)) < 3');
            })
            ->count();

        return [
            'vencidos' => $vencidos,
            'por_vencer' => $porVencer,
            'sin_estado' => $sinEstado,
        ];
    }

    /**
     * Lotes vencidos y por vencer de la sede (con producto), para reporte.
     *
     * @return array{vencidos: Collection<int, ProductoLote>, por_vencer: Collection<int, ProductoLote>}
     */
    public function lotesAlerta(string $sede): array
    {
        if (! $this->tablasListas()) {
            return ['vencidos' => collect(), 'por_vencer' => collect()];
        }

        $sede = strtoupper(trim($sede));
        $ids = $this->productoIdsConStock($sede);
        if ($ids->isEmpty()) {
            return ['vencidos' => collect(), 'por_vencer' => collect()];
        }

        $hoy = now()->startOfDay();
        $limite = now()->startOfDay()->addDays(self::DIAS_POR_VENCER);

        $rows = ProductoLote::query()
            ->with('producto')
            ->where('sede', $sede)
            ->whereIn('producto_id', $ids)
            ->whereNotNull('fecha_vencimiento')
            ->whereDate('fecha_vencimiento', '<=', $limite->toDateString())
            ->orderBy('fecha_vencimiento')
            ->orderBy('producto_id')
            ->orderBy('numero')
            ->get();

        return [
            'vencidos' => $rows->filter(fn (ProductoLote $l) => $l->fecha_vencimiento && $l->fecha_vencimiento->lt($hoy))->values(),
            'por_vencer' => $rows->filter(fn (ProductoLote $l) => $l->fecha_vencimiento && ! $l->fecha_vencimiento->lt($hoy) && $l->fecha_vencimiento->lte($limite))->values(),
        ];
    }
}
