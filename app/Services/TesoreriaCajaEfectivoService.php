<?php

namespace App\Services;

use App\Models\CuadreCaja;
use App\Models\TesoreriaCaja;
use App\Models\TesoreriaCajaMovimiento;
use App\Models\TesoreriaCajaMovimientoDetalle;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Al procesar/cerrar un cuadre, el efectivo contado (Bs y $) entra a Caja de Tesorería
 * como un ingreso normal por sede y día de caja (fecha_cierre). Varias cajas del mismo
 * día/sede se suman; días distintos nunca se juntan aunque se arquen el mismo día.
 */
class TesoreriaCajaEfectivoService
{
    public function sincronizarDesdeCuadre(CuadreCaja $cuadre, User $user): void
    {
        if (! Schema::hasTable('tesoreria_caja_movimientos') || ! Schema::hasTable('tesoreria_caja_movimiento_detalles')) {
            return;
        }

        if ($this->esCajaExcluidaDeTesoreria($cuadre)) {
            $this->quitarDesdeCuadre($cuadre);

            return;
        }

        $this->asegurarCajas();
        $cuadre->loadMissing('conteos');

        $montos = [
            'VES' => $this->montoConteo($cuadre, '01', false),
            'USD' => $this->montoConteo($cuadre, '02', true),
        ];

        DB::transaction(function () use ($cuadre, $user, $montos) {
            foreach ($montos as $moneda => $monto) {
                $this->upsertDetalle($cuadre, $moneda, $monto, $user);
            }
        });
    }

    public function quitarDesdeCuadre(CuadreCaja $cuadre): void
    {
        if (! Schema::hasTable('tesoreria_caja_movimiento_detalles')) {
            return;
        }

        DB::transaction(function () use ($cuadre) {
            $detalles = TesoreriaCajaMovimientoDetalle::query()
                ->where('cuadre_caja_id', $cuadre->id)
                ->get();

            // Antes de quitar nada: si algún monto ya está en un día cerrado de la caja, no se puede deshacer.
            foreach ($detalles as $detalle) {
                $padre = TesoreriaCajaMovimiento::query()->find($detalle->movimiento_id);
                $caja = $padre ? TesoreriaCaja::query()->find($padre->caja_id) : null;
                if ($padre && $caja && $caja->diaCerrado($padre->fecha)) {
                    throw $this->arqueoEnDiaCerrado($caja, $padre);
                }
            }

            foreach ($detalles as $detalle) {
                $this->eliminarDetalle($detalle);
            }
        });
    }

    private function arqueoEnDiaCerrado(TesoreriaCaja $caja, TesoreriaCajaMovimiento $padre): \DomainException
    {
        $hasta = $caja->fechaCerradaHasta();

        return new \DomainException(
            'El efectivo de este arqueo ya entró a la Caja Principal en un día cerrado'
            .($hasta ? ' (cerrada hasta el '.\Carbon\Carbon::parse($hasta)->format('d/m/Y').')' : '')
            .'. Para cambiarlo, reabre primero el cierre de caja con el código de la gerente, o registra un ajuste con la fecha de hoy.'
        );
    }

    private function esCajaExcluidaDeTesoreria(CuadreCaja $cuadre): bool
    {
        $nombre = mb_strtoupper(trim((string) ($cuadre->descripcion_caja ?: $cuadre->codigo_caja ?: '')), 'UTF-8');
        if ($nombre === '') {
            return false;
        }
        foreach (config('cuadre_caja.cajas_sin_efectivo_tesoreria', ['CAJA COBRANZA']) as $patron) {
            $patron = mb_strtoupper(trim((string) $patron), 'UTF-8');
            if ($patron !== '' && ($nombre === $patron || str_contains($nombre, $patron))) {
                return true;
            }
        }

        return false;
    }

    private function montoConteo(CuadreCaja $cuadre, string $codigoMetodo, bool $enDolares): float
    {
        $conteo = $cuadre->conteos->first(function ($c) use ($codigoMetodo, $enDolares) {
            return (string) $c->codigo_metodo === $codigoMetodo
                && (string) ($c->codigo_cuenta ?? '') === ''
                && (bool) $c->en_dolares === $enDolares;
        });

        return $conteo ? round((float) $conteo->monto, 2) : 0.0;
    }

    private function upsertDetalle(CuadreCaja $cuadre, string $moneda, float $monto, User $user): void
    {
        $caja = TesoreriaCaja::query()
            ->where('codigo', $moneda === 'USD' ? TesoreriaCaja::CODIGO_USD : TesoreriaCaja::CODIGO_BS)
            ->lockForUpdate()
            ->firstOrFail();

        $caja->olvidarCierres();

        $detalle = TesoreriaCajaMovimientoDetalle::query()
            ->where('cuadre_caja_id', $cuadre->id)
            ->where('moneda', $moneda)
            ->first();

        // Si el efectivo de este arqueo ya está en un día cerrado de la caja, ese día no se toca:
        // se acepta repetir el mismo monto (p. ej. al cerrar un arqueo ya procesado), no cambiarlo.
        if ($detalle) {
            $padreDetalle = TesoreriaCajaMovimiento::query()->find($detalle->movimiento_id);
            if ($padreDetalle && $caja->diaCerrado($padreDetalle->fecha)) {
                if (abs((float) $detalle->monto - $monto) < 0.005) {
                    return;
                }
                throw $this->arqueoEnDiaCerrado($caja, $padreDetalle);
            }
        }

        if ($monto < 0.01) {
            if ($detalle) {
                $this->eliminarDetalle($detalle);
            }

            return;
        }

        $sede = strtoupper(trim((string) $cuadre->sede)) ?: 'SIN_SEDE';
        $padreAnteriorId = $detalle?->movimiento_id;
        // Clave = día de caja (fecha_cierre), no el día en que se arquedó.
        $fechaCierre = $cuadre->fecha_cierre?->toDateString() ?: now()->toDateString();
        // Hoy, o el día siguiente al último cierre si hoy ya se cerró (un día cerrado no se mueve).
        $fechaLibro = $caja->fechaLibroMinima();
        if ($padreAnteriorId) {
            $viejo = TesoreriaCajaMovimiento::query()->find($padreAnteriorId);
            if ($viejo && $viejo->fecha) {
                $fechaLibro = $viejo->fecha->toDateString();
            }
        }

        $referencia = $this->referenciaSede($fechaCierre, $sede, $moneda);

        $mov = TesoreriaCajaMovimiento::query()
            ->where('caja_id', $caja->id)
            ->where('origen', TesoreriaCajaMovimiento::ORIGEN_CUADRE_DIARIO)
            ->where('referencia', $referencia)
            ->lockForUpdate()
            ->first();

        // El movimiento del día/sede ya quedó dentro de un día cerrado: lo nuevo va en otro, con la fecha abierta.
        if ($mov && $caja->diaCerrado($mov->fecha)) {
            $referencia .= ':L'.$fechaLibro;
            $mov = TesoreriaCajaMovimiento::query()
                ->where('caja_id', $caja->id)
                ->where('origen', TesoreriaCajaMovimiento::ORIGEN_CUADRE_DIARIO)
                ->where('referencia', $referencia)
                ->lockForUpdate()
                ->first();
        }

        if (! $mov) {
            $mov = TesoreriaCajaMovimiento::query()->create([
                'caja_id' => $caja->id,
                'tipo' => TesoreriaCajaMovimiento::INGRESO,
                'origen' => TesoreriaCajaMovimiento::ORIGEN_CUADRE_DIARIO,
                'fecha' => $fechaLibro,
                'monto' => $monto,
                'moneda_divisa' => $caja->esBolivares() ? null : TesoreriaCajaMovimiento::DIVISA_USD,
                'concepto' => 'Efectivo contado · Total sede',
                'referencia' => $referencia,
                'sede' => $sede === 'SIN_SEDE' ? null : $sede,
                'user_id' => $user->id,
            ]);
        }

        if ($detalle) {
            $detalle->update([
                'movimiento_id' => $mov->id,
                'sede' => $sede,
                'codigo_caja' => $cuadre->codigo_caja ?: $cuadre->descripcion_caja,
                'monto' => $monto,
            ]);
        } else {
            TesoreriaCajaMovimientoDetalle::query()->create([
                'movimiento_id' => $mov->id,
                'cuadre_caja_id' => $cuadre->id,
                'sede' => $sede,
                'codigo_caja' => $cuadre->codigo_caja ?: $cuadre->descripcion_caja,
                'moneda' => $moneda,
                'monto' => $monto,
            ]);
        }

        $this->recalcularPadre($mov->fresh(), $caja);

        if ($padreAnteriorId && (int) $padreAnteriorId !== (int) $mov->id) {
            $viejo = TesoreriaCajaMovimiento::query()->lockForUpdate()->find($padreAnteriorId);
            if ($viejo) {
                $cajaVieja = TesoreriaCaja::query()->lockForUpdate()->find($viejo->caja_id) ?: $caja;
                $this->recalcularPadre($viejo->fresh(), $cajaVieja);
            }
        }
    }

    /** Referencia estable por día de caja (fecha_cierre), sede y moneda. */
    private function referenciaSede(string $fechaCierre, string $sede, string $moneda): string
    {
        return 'CUADRE_SEDE:'.$fechaCierre.':'.$sede.':'.$moneda;
    }

    private function conceptoParaDetalles($detalles): string
    {
        $n = $detalles->count();
        $labelCajas = $n === 1 ? '1 caja' : $n.' cajas';

        // Debe haber una sola fecha_cierre por movimiento; si hubiera varias, se toma la primera.
        $fecha = $detalles
            ->map(fn ($d) => $d->cuadre?->fecha_cierre?->format('d/m/Y'))
            ->filter()
            ->unique()
            ->values()
            ->first();

        $texto = 'Efectivo contado · Total sede ('.$labelCajas.')';
        if ($fecha) {
            $texto .= ' · Del '.$fecha;
        }

        return $texto;
    }

    private function eliminarDetalle(TesoreriaCajaMovimientoDetalle $detalle): void
    {
        $padre = TesoreriaCajaMovimiento::query()->lockForUpdate()->find($detalle->movimiento_id);
        $caja = $padre
            ? TesoreriaCaja::query()->lockForUpdate()->find($padre->caja_id)
            : null;
        $detalle->delete();
        if ($padre && $caja) {
            $this->recalcularPadre($padre->fresh(), $caja);
        }
    }

    private function recalcularPadre(TesoreriaCajaMovimiento $padre, TesoreriaCaja $caja): void
    {
        $detalles = TesoreriaCajaMovimientoDetalle::query()
            ->where('movimiento_id', $padre->id)
            ->with('cuadre')
            ->get();

        $suma = round((float) $detalles->sum('monto'), 2);

        if ($suma < 0.01) {
            $padre->delete();
            $caja->recalcularSaldo();

            return;
        }

        $padre->update([
            'monto' => $suma,
            'concepto' => $this->conceptoParaDetalles($detalles),
        ]);
        $caja->recalcularSaldo();
    }

    private function asegurarCajas(): void
    {
        foreach ([
            ['codigo' => TesoreriaCaja::CODIGO_BS, 'nombre' => 'Caja Principal Bolívares', 'moneda' => 'VES', 'orden' => 1],
            ['codigo' => TesoreriaCaja::CODIGO_USD, 'nombre' => 'Caja Principal Divisas', 'moneda' => 'USD', 'orden' => 2],
        ] as $def) {
            TesoreriaCaja::query()->firstOrCreate(
                ['codigo' => $def['codigo']],
                $def + ['saldo' => 0]
            );
        }
    }
}
