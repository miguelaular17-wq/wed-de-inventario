<?php

namespace App\Services;

use App\Models\TesoreriaCaja;
use App\Models\TesoreriaCajaCierre;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Cierre diario de la Caja Principal (Bolívares y Divisas a la vez).
 *
 * Al cerrar un día se guarda el saldo con el que quedó cada caja y ese día queda congelado:
 * no se registran, borran ni cambian movimientos con fecha <= día cerrado. El saldo de cierre
 * es, tal cual, el saldo de apertura del día siguiente. Para corregir un día cerrado hay que
 * reabrirlo con el código diario de la gerente (el mismo de los arqueos).
 */
class TesoreriaCajaCierreService
{
    public function disponible(): bool
    {
        return Schema::hasTable('tesoreria_caja_cierres') && Schema::hasTable('tesoreria_cajas');
    }

    /**
     * Cómo quedaría el cierre del día para cada caja.
     *
     * @return list<array{caja: TesoreriaCaja, ultimo_cierre: ?string, calculo: array<string, mixed>}>
     */
    public function previsualizar(string $fecha): array
    {
        $out = [];
        foreach (TesoreriaCaja::query()->orderBy('orden')->orderBy('id')->get() as $caja) {
            $out[] = [
                'caja' => $caja,
                'ultimo_cierre' => $caja->fechaCerradaHasta(),
                'calculo' => $caja->calcularCierre($fecha),
            ];
        }

        return $out;
    }

    /** Primer día que todavía se puede cerrar (el siguiente al último cierre de cualquier caja). */
    public function primerDiaCerrable(): ?string
    {
        $max = null;
        foreach (TesoreriaCaja::query()->get() as $caja) {
            $h = $caja->fechaCerradaHasta();
            if ($h !== null && ($max === null || $h > $max)) {
                $max = $h;
            }
        }

        return $max ? Carbon::parse($max)->addDay()->toDateString() : null;
    }

    /**
     * @param  array{bs?: mixed, usd?: mixed, eur?: mixed}  $fisicos  conteo físico opcional por moneda
     * @return Collection<int, TesoreriaCajaCierre>
     */
    public function cerrar(string $fecha, User $user, array $fisicos = [], ?string $observacion = null): Collection
    {
        if (! $this->disponible()) {
            throw new \DomainException('Falta migrar la tabla de cierres de caja.');
        }
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $fecha)) {
            throw new \DomainException('Indica la fecha del cierre.');
        }
        if ($fecha > now()->toDateString()) {
            throw new \DomainException('No se puede cerrar un día que todavía no ha llegado.');
        }
        $observacion = trim((string) $observacion) ?: null;

        return DB::transaction(function () use ($fecha, $user, $fisicos, $observacion) {
            $cajas = TesoreriaCaja::query()->orderBy('orden')->orderBy('id')->lockForUpdate()->get();
            if ($cajas->isEmpty()) {
                throw new \DomainException('No hay cajas principales configuradas.');
            }

            $creados = collect();
            foreach ($cajas as $caja) {
                $caja->olvidarCierres();
                $ultimo = $caja->fechaCerradaHasta();
                if ($ultimo !== null && $fecha <= $ultimo) {
                    throw new \DomainException('La caja ya está cerrada hasta el '.Carbon::parse($ultimo)->format('d/m/Y').'.');
                }

                $calculo = $caja->calcularCierre($fecha);
                $esBs = $caja->esBolivares();
                $fisico = $this->numeroOpcional($esBs ? ($fisicos['bs'] ?? null) : ($fisicos['usd'] ?? null));
                $fisicoEur = $esBs ? null : $this->numeroOpcional($fisicos['eur'] ?? null);

                $diferencia = $fisico !== null ? round($fisico - $calculo['saldo_final'], 2) : null;
                $diferenciaEur = $fisicoEur !== null ? round($fisicoEur - $calculo['saldo_final_eur'], 2) : null;

                if ((($diferencia !== null && abs($diferencia) > 0.009) || ($diferenciaEur !== null && abs($diferenciaEur) > 0.009))
                    && $observacion === null) {
                    throw new \DomainException('El conteo físico no coincide con el sistema ('.$this->describirDiferencia($caja, $diferencia, $diferenciaEur).'). Escribe una observación para poder cerrar.');
                }

                $creados->push(TesoreriaCajaCierre::query()->create([
                    'caja_id' => $caja->id,
                    'fecha' => $fecha,
                    'desde' => $calculo['desde'],
                    'saldo_inicial' => $calculo['saldo_inicial'],
                    'ingresos' => $calculo['ingresos'],
                    'egresos' => $calculo['egresos'],
                    'saldo_final' => $calculo['saldo_final'],
                    'saldo_inicial_eur' => $calculo['saldo_inicial_eur'],
                    'ingresos_eur' => $calculo['ingresos_eur'],
                    'egresos_eur' => $calculo['egresos_eur'],
                    'saldo_final_eur' => $calculo['saldo_final_eur'],
                    'fisico' => $fisico,
                    'fisico_eur' => $fisicoEur,
                    'diferencia' => $diferencia,
                    'diferencia_eur' => $diferenciaEur,
                    'observacion' => $observacion,
                    'user_id' => $user->id,
                ]));
                $caja->olvidarCierres();
            }

            return $creados;
        });
    }

    /**
     * Reabre el último día cerrado (solo el último, para no dejar huecos en la cadena de saldos).
     * Exige el código diario de la gerente.
     */
    public function reabrir(string $fecha, User $user, ?string $codigoGerente): void
    {
        if (! $this->disponible()) {
            throw new \DomainException('Falta migrar la tabla de cierres de caja.');
        }
        if (! app(CodigoReaperturaCajaDiario::class)->esValido($codigoGerente)) {
            throw new \DomainException('Para reabrir una caja cerrada llama a la gerente y escribe el código del día.');
        }

        DB::transaction(function () use ($fecha, $user) {
            $cierres = TesoreriaCajaCierre::query()->vigentes()->whereDate('fecha', $fecha)->lockForUpdate()->get();
            if ($cierres->isEmpty()) {
                throw new \DomainException('Ese día no está cerrado.');
            }
            foreach ($cierres as $cierre) {
                $posterior = TesoreriaCajaCierre::query()->vigentes()
                    ->where('caja_id', $cierre->caja_id)
                    ->whereDate('fecha', '>', $fecha)
                    ->exists();
                if ($posterior) {
                    throw new \DomainException('Solo se puede reabrir el último día cerrado. Reabre primero los cierres posteriores.');
                }
            }
            foreach ($cierres as $cierre) {
                $cierre->forceFill(['anulado_at' => now(), 'anulado_por' => $user->id])->save();
            }
        });
    }

    private function numeroOpcional(mixed $valor): ?float
    {
        if ($valor === null) {
            return null;
        }
        if (is_string($valor)) {
            $valor = trim(str_replace(' ', '', $valor));
            if ($valor === '') {
                return null;
            }
            // 1.234,56 → 1234.56 ; 1234,56 → 1234.56 ; 1234.56 se deja igual.
            if (str_contains($valor, ',')) {
                $valor = str_replace(',', '.', str_replace('.', '', $valor));
            }
        }

        return is_numeric($valor) ? round((float) $valor, 2) : null;
    }

    private function describirDiferencia(TesoreriaCaja $caja, ?float $dif, ?float $difEur): string
    {
        $partes = [];
        if ($dif !== null && abs($dif) > 0.009) {
            $partes[] = ($caja->esBolivares() ? 'Bs ' : '$').number_format($dif, 2, ',', '.');
        }
        if ($difEur !== null && abs($difEur) > 0.009) {
            $partes[] = '€'.number_format($difEur, 2, ',', '.');
        }

        return ($caja->esBolivares() ? 'Bolívares' : 'Divisas').': '.implode(' · ', $partes);
    }
}
