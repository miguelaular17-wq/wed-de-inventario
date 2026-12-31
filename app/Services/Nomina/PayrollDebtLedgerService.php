<?php

namespace App\Services\Nomina;

use App\Models\Nomina\NominaAbonoSueldo;
use App\Models\Nomina\NominaAuditLog;
use App\Models\Nomina\NominaComisionAbono;
use App\Models\Nomina\NominaComisionDescuento;
use App\Models\Nomina\NominaPeriodo;
use App\Models\Nomina\NominaPeriodoExclusion;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * Control centralizado de deudas de nómina/comisión:
 * exclusiones por período (omitir sin cancelar), guards de TXT y consultas de huérfanos.
 */
class PayrollDebtLedgerService
{
    public function disponible(): bool
    {
        return Schema::hasTable('nomina_periodo_exclusiones');
    }

    public function registrarExclusion(
        NominaPeriodo $periodo,
        string $entidad,
        int $entidadId,
        ?int $usuarioId = null,
        ?string $motivo = null
    ): void {
        if (! $this->disponible() || $entidadId < 1) {
            return;
        }

        NominaPeriodoExclusion::query()->updateOrCreate(
            [
                'periodo_id' => $periodo->id,
                'entidad' => $entidad,
                'entidad_id' => $entidadId,
            ],
            [
                'usuario_id' => $usuarioId,
                'motivo' => $motivo ?: 'Omitido de la liquidación (deuda sigue pendiente)',
            ]
        );

        NominaAuditLog::registrar('DEUDA_EXCLUIR_PERIODO', $entidad, $entidadId, null, [
            'periodo_id' => $periodo->id,
            'motivo' => $motivo,
            'usuario_id' => $usuarioId,
        ]);
    }

    public function quitarExclusion(NominaPeriodo $periodo, string $entidad, int $entidadId): void
    {
        if (! $this->disponible()) {
            return;
        }

        NominaPeriodoExclusion::query()
            ->where('periodo_id', $periodo->id)
            ->where('entidad', $entidad)
            ->where('entidad_id', $entidadId)
            ->delete();
    }

    /** @return list<int> */
    public function idsExcluidos(NominaPeriodo $periodo, string $entidad): array
    {
        if (! $this->disponible()) {
            return [];
        }

        return NominaPeriodoExclusion::query()
            ->where('periodo_id', $periodo->id)
            ->where('entidad', $entidad)
            ->pluck('entidad_id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    public function aplicarExclusionAQuery(Builder $query, NominaPeriodo $periodo, string $entidad, string $columna = 'id'): Builder
    {
        $ids = $this->idsExcluidos($periodo, $entidad);
        if ($ids === []) {
            return $query;
        }

        return $query->whereNotIn($columna, $ids);
    }

    /**
     * Suelta del período los conceptos excluidos que todavía estén pegados,
     * para que un recálculo no los vuelva a contar.
     *
     * @param  list<int>|null  $empleadoIds
     * @param  array<string, mixed>  $valores
     */
    public function soltarExcluidosDelPeriodo(
        Builder $query,
        NominaPeriodo $periodo,
        string $entidad,
        string $columnaPeriodo,
        array $valores,
        ?array $empleadoIds = null
    ): int {
        $ids = $this->idsExcluidos($periodo, $entidad);
        if ($ids === []) {
            return 0;
        }

        if ($empleadoIds !== null) {
            if ($empleadoIds === []) {
                return 0;
            }
            $query->whereIn('empleado_id', $empleadoIds);
        }

        return $query
            ->whereIn('id', $ids)
            ->where($columnaPeriodo, $periodo->id)
            ->where('estado', '!=', 'CANCELADO')
            ->update($valores);
    }

    /**
     * Quita un concepto de la liquidación de comisión sin extinguir la deuda.
     */
    public function restaurarPendienteComision(
        object $item,
        string $entidad,
        NominaPeriodo $periodo,
        ?int $usuarioId = null,
        ?string $motivo = null
    ): void {
        DB::transaction(function () use ($item, $entidad, $periodo, $usuarioId, $motivo) {
            $locked = $item->newQuery()->whereKey($item->id)->lockForUpdate()->firstOrFail();
            $anterior = (string) ($locked->estado ?? '');

            if (in_array($periodo->estado, [NominaPeriodo::PAGADO, NominaPeriodo::CERRADO], true)) {
                throw ValidationException::withMessages([
                    'estado' => 'La quincena está cerrada o pagada. Requiere reversión autorizada.',
                ]);
            }

            $attrs = $locked->getAttributes();
            if (array_key_exists('periodo_id', $attrs)) {
                $locked->periodo_id = null;
            }
            if (array_key_exists('nomina_periodo_id', $attrs)) {
                $locked->nomina_periodo_id = null;
            }

            $locked->estado = 'PENDIENTE';
            $locked->save();

            $this->registrarExclusion(
                $periodo,
                $entidad,
                (int) $locked->id,
                $usuarioId,
                $motivo ?: 'Quitado de comisión; deuda permanece pendiente'
            );

            NominaAuditLog::registrar('DEUDA_QUITAR_LIQUIDACION', $entidad, (int) $locked->id, [
                'estado' => $anterior,
                'periodo_id' => $periodo->id,
            ], [
                'estado' => 'PENDIENTE',
                'periodo_id' => null,
            ]);
        });
    }

    public function restaurarPendienteNomina(
        object $item,
        string $entidad,
        NominaPeriodo $periodo,
        string $periodoFk = 'nomina_periodo_id',
        ?int $usuarioId = null,
        ?string $motivo = null
    ): void {
        DB::transaction(function () use ($item, $entidad, $periodo, $periodoFk, $usuarioId, $motivo) {
            $locked = $item->newQuery()->whereKey($item->id)->lockForUpdate()->firstOrFail();

            if ($entidad === NominaPeriodoExclusion::ENTIDAD_ABONO_SUELDO && $locked instanceof NominaAbonoSueldo) {
                $this->assertPuedeAlterarAdelanto($locked);
            }

            if (in_array($periodo->estado, [NominaPeriodo::PAGADO, NominaPeriodo::CERRADO], true)) {
                throw ValidationException::withMessages([
                    'estado' => 'La quincena está cerrada o pagada. Requiere reversión autorizada.',
                ]);
            }

            $anterior = (string) $locked->estado;
            $locked->estado = $entidad === NominaPeriodoExclusion::ENTIDAD_ABONO_SUELDO ? 'PENDIENTE' : 'PENDIENTE';
            $locked->{$periodoFk} = null;
            $locked->save();

            $this->registrarExclusion(
                $periodo,
                $entidad,
                (int) $locked->id,
                $usuarioId,
                $motivo ?: 'Quitado de nómina; deuda permanece pendiente'
            );

            NominaAuditLog::registrar('DEUDA_QUITAR_NOMINA', $entidad, (int) $locked->id, [
                'estado' => $anterior,
                'periodo_id' => $periodo->id,
            ], [
                'estado' => 'PENDIENTE',
                'periodo_id' => null,
            ]);
        });
    }

    public function assertPuedeAlterarAdelanto(NominaAbonoSueldo $abono): void
    {
        if ($abono->estado === 'DESCONTADO') {
            throw ValidationException::withMessages([
                'estado' => 'No se puede cancelar un adelanto ya descontado en nómina.',
            ]);
        }

        if ($abono->yaFueExportadoTxt()) {
            throw ValidationException::withMessages([
                'estado' => 'Este adelanto ya fue exportado en el TXT bancario. No se puede cancelar; requiere reversión autorizada.',
            ]);
        }
    }

    /**
     * Abonos de comisión pendientes cuya fecha queda fuera del rango de la quincena
     * y no tienen periodo_id asignado.
     *
     * @return Collection<int, NominaComisionAbono>
     */
    public function abonosComisionHuerfanos(NominaPeriodo $periodo): Collection
    {
        if (! Schema::hasTable('nomina_comision_abonos')) {
            return collect();
        }

        [$desde, $hasta] = $this->rangoFechasComision($periodo);

        return NominaComisionAbono::query()
            ->where('estado', 'PENDIENTE')
            ->whereNull('periodo_id')
            ->where(function ($q) use ($desde, $hasta) {
                $q->whereDate('fecha', '<', $desde)
                    ->orWhereDate('fecha', '>', $hasta);
            })
            ->orderBy('fecha')
            ->get();
    }

    /**
     * Faltantes aún sin decisión de descuento en el rango de la quincena.
     *
     * @return Collection<int, NominaComisionDescuento>
     */
    public function faltantesSinDecision(NominaPeriodo $periodo): Collection
    {
        if (! Schema::hasTable('nomina_comision_descuentos')) {
            return collect();
        }

        $q = NominaComisionDescuento::query()
            ->where('tipo', 'FALTANTE')
            ->where('estado', 'PENDIENTE')
            ->whereDate('fecha', '>=', $periodo->fecha_inicio->toDateString())
            ->whereDate('fecha', '<=', $periodo->fecha_fin->toDateString());

        if (Schema::hasColumn('nomina_comision_descuentos', 'decision')) {
            $q->where(function ($d) {
                $d->whereNull('decision')
                    ->orWhere('decision', NominaComisionDescuento::DECISION_PENDIENTE);
            });
        }

        return $q->orderBy('fecha')->get();
    }

    public function assertPuedeCerrarSinFaltantesPendientes(NominaPeriodo $periodo): void
    {
        $pendientes = $this->faltantesSinDecision($periodo);
        if ($pendientes->isEmpty()) {
            return;
        }

        throw ValidationException::withMessages([
            'faltantes' => 'Hay '.$pendientes->count()
                .' faltante(s) de caja sin decisión (descontar / no descontar). Resuélvelos antes de cerrar la quincena.',
        ]);
    }

    /**
     * @return array{0:string,1:string}
     */
    public function rangoFechasComision(NominaPeriodo $periodo): array
    {
        $inicio = $periodo->fecha_inicio->toDateString();
        $fin = $periodo->fecha_fin->toDateString();
        $pago = $periodo->fecha_pago_comision?->toDateString()
            ?? $periodo->fecha_fin?->copy()->addDays(3)->toDateString();

        if ($pago && $pago > $fin) {
            $fin = $pago;
        }

        return [$inicio, $fin];
    }

    public function asignarAbonoAPeriodo(NominaComisionAbono $abono, NominaPeriodo $periodo, ?int $usuarioId = null): NominaComisionAbono
    {
        if ($abono->estado === 'CANCELADO') {
            throw ValidationException::withMessages([
                'estado' => 'El abono está cancelado.',
            ]);
        }

        if ($abono->estado === 'APLICADO' && (int) $abono->periodo_id === (int) $periodo->id) {
            return $abono;
        }

        if ($abono->estado === 'APLICADO' && $abono->periodo_id) {
            throw ValidationException::withMessages([
                'estado' => 'El abono ya fue aplicado en otra quincena.',
            ]);
        }

        return DB::transaction(function () use ($abono, $periodo, $usuarioId) {
            $locked = NominaComisionAbono::query()->whereKey($abono->id)->lockForUpdate()->firstOrFail();
            $locked->periodo_id = $periodo->id;
            $locked->estado = 'PENDIENTE';
            $locked->save();

            $this->quitarExclusion($periodo, NominaPeriodoExclusion::ENTIDAD_ABONO_COMISION, (int) $locked->id);

            NominaAuditLog::registrar('ABONO_COMISION_ASIGNAR_PERIODO', 'abono_comision', (int) $locked->id, null, [
                'periodo_id' => $periodo->id,
                'usuario_id' => $usuarioId,
            ]);

            return $locked;
        });
    }
}
