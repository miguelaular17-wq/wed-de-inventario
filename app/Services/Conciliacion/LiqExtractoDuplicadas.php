<?php

namespace App\Services\Conciliacion;

use App\Models\ConciliacionLinea;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Líneas del extracto importadas dos veces: una ya conciliada y la copia sigue "pendiente".
 * Esas copias no deben aparecer en «LIQ del banco sin lote».
 */
class LiqExtractoDuplicadas
{
    /**
     * @param  Collection<int, ConciliacionLinea>  $pendientes
     * @return Collection<int, ConciliacionLinea>
     */
    public function sinCopiasDeConciliadas(Collection $pendientes): Collection
    {
        if ($pendientes->isEmpty()) {
            return $pendientes;
        }

        $idsDup = $this->idsCopiaDeConciliada($pendientes);

        return $pendientes->reject(fn ($l) => isset($idsDup[(int) $l->id]))->values();
    }

    /**
     * @param  Collection<int, ConciliacionLinea>  $pendientes
     * @return array<int, int> id pendiente => id conciliado gemelo
     */
    public function idsCopiaDeConciliada(Collection $pendientes): array
    {
        if ($pendientes->isEmpty()) {
            return [];
        }

        $fechas = $pendientes->map(fn ($l) => $this->dia($l->fecha))->unique()->values()->all();
        $desde = min($fechas);
        $hasta = max($fechas);
        $bancos = $pendientes->map(fn ($l) => strtoupper(trim((string) $l->banco)))->unique()->filter()->values()->all();

        $q = ConciliacionLinea::query()
            ->where('estado', 'conciliado')
            ->whereDate('fecha', '>=', $desde)
            ->whereDate('fecha', '<=', $hasta);
        if ($bancos !== []) {
            $q->where(function ($w) use ($bancos) {
                foreach ($bancos as $b) {
                    $w->orWhereRaw('UPPER(TRIM(banco)) = ?', [$b]);
                }
            });
        }
        $gemelos = $q->get(['id', 'banco', 'titular', 'fecha', 'monto', 'descripcion', 'referencia']);

        $indice = [];
        foreach ($gemelos as $g) {
            $indice[$this->huella($g)] = (int) $g->id;
        }

        $out = [];
        foreach ($pendientes as $p) {
            $h = $this->huella($p);
            if (isset($indice[$h])) {
                $out[(int) $p->id] = $indice[$h];
            }
        }

        return $out;
    }

    /**
     * Borra pendientes que son copia exacta de una línea ya conciliada. Guarda respaldo JSON.
     *
     * @return array{borradas: int, respaldo: ?string}
     */
    public function purgar(?string $desde = null, ?string $hasta = null, ?string $banco = null): array
    {
        $q = ConciliacionLinea::query()
            ->where('estado', '!=', 'conciliado')
            ->whereNull('tesoreria_ingreso_id')
            ->whereNull('flujo_caja_id');
        if ($desde) {
            $q->where('fecha', '>=', $desde);
        }
        if ($hasta) {
            $q->where('fecha', '<=', $hasta);
        }
        if ($banco) {
            $q->whereRaw('LOWER(banco) LIKE ?', ['%'.strtolower($banco).'%']);
        }

        $pendientes = $q->get();
        $mapa = $this->idsCopiaDeConciliada($pendientes);
        if ($mapa === []) {
            return ['borradas' => 0, 'respaldo' => null];
        }

        $ids = array_keys($mapa);
        $filas = $pendientes->whereIn('id', $ids)->values();
        $respaldo = 'respaldos/conciliacion_liq_duplicadas_'.date('Ymd_His').'.json';
        Storage::disk('local')->put($respaldo, json_encode(
            $filas->map(fn ($l) => $l->toArray() + ['gemelo_conciliado_id' => $mapa[(int) $l->id]])->all(),
            JSON_UNESCAPED_UNICODE
        ));

        $n = ConciliacionLinea::query()
            ->whereIn('id', $ids)
            ->where('estado', '!=', 'conciliado')
            ->whereNull('tesoreria_ingreso_id')
            ->delete();

        return ['borradas' => $n, 'respaldo' => $respaldo];
    }

    private function huella(object $l): string
    {
        $banco = strtoupper(trim((string) ($l->banco ?? '')));
        $titular = strtoupper(trim((string) ($l->titular ?? '')));
        $dia = $this->dia($l->fecha ?? null);
        $monto = number_format(abs((float) ($l->monto ?? 0)), 2, '.', '');
        $desc = preg_replace('/[^A-Za-z0-9]+/', '', (string) ($l->descripcion ?? '')) ?? '';
        $ref = trim((string) ($l->referencia ?? ''));
        if (ctype_digit($ref)) {
            $ref = ltrim($ref, '0') ?: '0';
        }

        return implode('|', [$banco, $titular, $dia, $monto, $desc, $ref]);
    }

    private function dia(mixed $fecha): string
    {
        if ($fecha instanceof \DateTimeInterface) {
            return $fecha->format('Y-m-d');
        }

        return substr((string) $fecha, 0, 10);
    }
}
