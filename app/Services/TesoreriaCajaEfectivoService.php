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
 * como un ingreso normal por cada caja/cuadre (no un solo movimiento agrupado).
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
            foreach ($detalles as $detalle) {
                $this->eliminarDetalle($detalle);
            }
        });
    }

    /**
     * Parte movimientos viejos agrupados (CUADRE_DIA) en un ingreso por cada detalle.
     *
     * @return int Cantidad de ingresos individuales creados/actualizados
     */
    public function separarMovimientosAgrupados(?User $user = null): int
    {
        if (! Schema::hasTable('tesoreria_caja_movimientos') || ! Schema::hasTable('tesoreria_caja_movimiento_detalles')) {
            return 0;
        }

        $this->asegurarCajas();
        $hechos = 0;

        DB::transaction(function () use ($user, &$hechos) {
            $idsAgrupados = TesoreriaCajaMovimientoDetalle::query()
                ->select('movimiento_id')
                ->groupBy('movimiento_id')
                ->havingRaw('count(*) > 1')
                ->pluck('movimiento_id');

            $padres = TesoreriaCajaMovimiento::query()
                ->where('origen', TesoreriaCajaMovimiento::ORIGEN_CUADRE_DIARIO)
                ->where(function ($q) use ($idsAgrupados) {
                    $q->where('referencia', 'like', 'CUADRE_DIA:%')
                        ->orWhereIn('id', $idsAgrupados);
                })
                ->with(['detalles.cuadre', 'caja'])
                ->lockForUpdate()
                ->get();

            foreach ($padres as $padre) {
                $detalles = $padre->detalles;
                if ($detalles->isEmpty()) {
                    continue;
                }

                // Un solo detalle: solo renombrar a ingreso individual.
                if ($detalles->count() === 1) {
                    $d = $detalles->first();
                    $cuadre = $d->cuadre;
                    if ($cuadre) {
                        $this->aplicarDatosMovimiento($padre, $cuadre, (string) $d->moneda, (float) $d->monto, $user ?: $padre->usuario);
                        $hechos++;
                    }
                    continue;
                }

                $caja = TesoreriaCaja::query()->lockForUpdate()->find($padre->caja_id);
                if (! $caja) {
                    continue;
                }

                foreach ($detalles as $detalle) {
                    $cuadre = $detalle->cuadre;
                    if (! $cuadre) {
                        continue;
                    }
                    $mov = TesoreriaCajaMovimiento::query()->create([
                        'caja_id' => $caja->id,
                        'tipo' => TesoreriaCajaMovimiento::INGRESO,
                        'origen' => TesoreriaCajaMovimiento::ORIGEN_CUADRE_DIARIO,
                        'fecha' => $padre->fecha?->toDateString() ?: now()->toDateString(),
                        'monto' => (float) $detalle->monto,
                        'moneda_divisa' => $caja->esBolivares() ? null : TesoreriaCajaMovimiento::DIVISA_USD,
                        'concepto' => $this->conceptoCuadre($cuadre),
                        'referencia' => $this->referenciaCuadre($cuadre, (string) $detalle->moneda),
                        'sede' => strtoupper(trim((string) $cuadre->sede)) ?: null,
                        'user_id' => $user?->id ?? $padre->user_id,
                    ]);
                    $detalle->update([
                        'movimiento_id' => $mov->id,
                        'sede' => strtoupper(trim((string) $cuadre->sede)),
                        'codigo_caja' => $cuadre->codigo_caja ?: $cuadre->descripcion_caja,
                        'monto' => (float) $detalle->monto,
                    ]);
                    $hechos++;
                }

                $padre->delete();
                $caja->recalcularSaldo();
            }
        });

        return $hechos;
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

        $detalle = TesoreriaCajaMovimientoDetalle::query()
            ->where('cuadre_caja_id', $cuadre->id)
            ->where('moneda', $moneda)
            ->first();

        if ($monto < 0.01) {
            if ($detalle) {
                $this->eliminarDetalle($detalle);
            }

            return;
        }

        $fecha = now()->toDateString();
        $padreAnteriorId = $detalle?->movimiento_id;

        $mov = null;
        if ($detalle) {
            $mov = TesoreriaCajaMovimiento::query()->lockForUpdate()->find($detalle->movimiento_id);
            // Si el movimiento es un agrupado viejo (varios detalles o ref CUADRE_DIA), sacar este detalle a uno propio.
            if ($mov) {
                $compartido = $mov->detalles()->count() > 1
                    || str_starts_with((string) $mov->referencia, 'CUADRE_DIA:');
                if ($compartido) {
                    $mov = null;
                }
            }
        }

        if ($mov) {
            $this->aplicarDatosMovimiento($mov, $cuadre, $moneda, $monto, $user);
        } else {
            $mov = TesoreriaCajaMovimiento::query()->create([
                'caja_id' => $caja->id,
                'tipo' => TesoreriaCajaMovimiento::INGRESO,
                'origen' => TesoreriaCajaMovimiento::ORIGEN_CUADRE_DIARIO,
                'fecha' => $fecha,
                'monto' => $monto,
                'moneda_divisa' => $caja->esBolivares() ? null : TesoreriaCajaMovimiento::DIVISA_USD,
                'concepto' => $this->conceptoCuadre($cuadre),
                'referencia' => $this->referenciaCuadre($cuadre, $moneda),
                'sede' => strtoupper(trim((string) $cuadre->sede)) ?: null,
                'user_id' => $user->id,
            ]);
        }

        if ($detalle) {
            $detalle->update([
                'movimiento_id' => $mov->id,
                'sede' => strtoupper(trim((string) $cuadre->sede)),
                'codigo_caja' => $cuadre->codigo_caja ?: $cuadre->descripcion_caja,
                'monto' => $monto,
            ]);
        } else {
            TesoreriaCajaMovimientoDetalle::query()->create([
                'movimiento_id' => $mov->id,
                'cuadre_caja_id' => $cuadre->id,
                'sede' => strtoupper(trim((string) $cuadre->sede)),
                'codigo_caja' => $cuadre->codigo_caja ?: $cuadre->descripcion_caja,
                'moneda' => $moneda,
                'monto' => $monto,
            ]);
        }

        if ($padreAnteriorId && (int) $padreAnteriorId !== (int) $mov->id) {
            $viejo = TesoreriaCajaMovimiento::query()->lockForUpdate()->find($padreAnteriorId);
            if ($viejo) {
                $cajaVieja = TesoreriaCaja::query()->lockForUpdate()->find($viejo->caja_id) ?: $caja;
                $this->recalcularPadre($viejo->fresh(), $cajaVieja);
            }
        }

        $caja->recalcularSaldo();
    }

    private function aplicarDatosMovimiento(
        TesoreriaCajaMovimiento $mov,
        CuadreCaja $cuadre,
        string $moneda,
        float $monto,
        ?User $user
    ): void {
        $mov->update([
            'monto' => $monto,
            'concepto' => $this->conceptoCuadre($cuadre),
            'referencia' => $this->referenciaCuadre($cuadre, $moneda),
            'sede' => strtoupper(trim((string) $cuadre->sede)) ?: null,
            'user_id' => $user?->id ?? $mov->user_id,
        ]);
    }

    private function conceptoCuadre(CuadreCaja $cuadre): string
    {
        $cajaTxt = trim((string) ($cuadre->descripcion_caja ?: $cuadre->codigo_caja ?: 'Caja'));
        $cajera = trim((string) ($cuadre->usuario_nombre ?: ''));
        $diaCaja = $cuadre->fecha_cierre?->format('d/m/Y') ?: '—';

        $parts = ['Efectivo contado', $cajaTxt];
        if ($cajera !== '') {
            $parts[] = $cajera;
        }
        $parts[] = 'Del '.$diaCaja;

        return implode(' · ', $parts);
    }

    private function referenciaCuadre(CuadreCaja $cuadre, string $moneda): string
    {
        return 'CUADRE:'.$cuadre->id.':'.$moneda;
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
        $suma = round((float) TesoreriaCajaMovimientoDetalle::query()
            ->where('movimiento_id', $padre->id)
            ->sum('monto'), 2);

        if ($suma < 0.01) {
            $padre->delete();
            $caja->recalcularSaldo();

            return;
        }

        // Si quedó un solo detalle, normalizar a ingreso individual.
        $detalles = TesoreriaCajaMovimientoDetalle::query()
            ->where('movimiento_id', $padre->id)
            ->with('cuadre')
            ->get();
        if ($detalles->count() === 1 && $detalles->first()->cuadre) {
            $d = $detalles->first();
            $this->aplicarDatosMovimiento($padre, $d->cuadre, (string) $d->moneda, (float) $d->monto, null);
        } else {
            $padre->update(['monto' => $suma]);
        }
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
