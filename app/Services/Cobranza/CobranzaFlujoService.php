<?php

namespace App\Services\Cobranza;

use App\Http\Controllers\FinanzasController;
use App\Models\CobranzaFactura;
use App\Models\CobranzaMovimiento;
use App\Models\CobranzaMovimientoAplicacion;
use App\Models\ConciliacionLinea;
use App\Models\Contrato;
use App\Models\ContratoCuota;
use App\Models\FinanzasCatalogo;
use App\Models\FlujoCaja;
use App\Models\Patrimonial\AlquilerPago;
use App\Models\Patrimonial\PatTransaccion;
use App\Models\Patrimonial\Propiedad;
use App\Models\Patrimonial\Reserva;
use App\Models\TesoreriaCaja;
use App\Models\TesoreriaCajaMovimiento;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class CobranzaFlujoService
{
    /** Pagos ligados a Contratos/Patrimonial: editar/borrar desde el flujo también actualiza allá. */
    public const VINCULOS_MODULO = [
        CobranzaMovimiento::VINCULO_CUOTA => 'Contratos',
        CobranzaMovimiento::VINCULO_CONTRATO => 'Contratos',
        CobranzaMovimiento::VINCULO_ALQUILER => 'Patrimonial',
        CobranzaMovimiento::VINCULO_RESERVA => 'Patrimonial',
    ];

    /** @var array<string, string>|null  clave banco|titular => categoría */
    private ?array $catalogo = null;

    public function __construct(
        private readonly CobranzaFacturaService $facturas,
        private readonly PagosModulosService $pagos,
        private readonly CobranzaAsientoService $asientos,
    ) {}

    /**
     * Registra un ingreso o egreso. Con 'cruce' (solo ingresos) registra a la vez el egreso del mismo dinero.
     * Con vínculo, el ingreso abona la factura de Cobranza o paga la cuota / alquiler / reserva en su módulo.
     *
     * @param  array<string, mixed>  $datos
     * @return list<CobranzaMovimiento>
     */
    public function registrar(array $datos, User $user): array
    {
        $datos = $this->normalizar($datos);
        $esCruce = ! empty($datos['cruce']);
        if ($esCruce) {
            if ($datos['tipo'] !== CobranzaMovimiento::TIPO_INGRESO) {
                throw ValidationException::withMessages(['cruce' => 'El cruce se registra desde un ingreso.']);
            }
            if (! CobranzaMovimiento::esCruceCobranza($datos['banco'])) {
                throw ValidationException::withMessages(['cuenta' => 'Un cruce de Cobranza va en Banco Cruce Cobranza: el dinero no pasa por el banco.']);
            }
            if (trim((string) ($datos['cruce_destino'] ?? '')) === '') {
                throw ValidationException::withMessages(['cruce_destino' => 'Indica en qué se fue el dinero del cruce.']);
            }
            if (trim((string) ($datos['cruce_tipo_gasto'] ?? '')) === '') {
                throw ValidationException::withMessages(['cruce_tipo_gasto' => 'Elige el tipo de gasto del egreso del cruce.']);
            }
        }
        // El tipo de gasto es de los egresos.
        if ($datos['tipo'] === CobranzaMovimiento::TIPO_EGRESO) {
            if (trim((string) ($datos['tipo_gasto'] ?? '')) === '') {
                throw ValidationException::withMessages(['tipo_gasto' => 'Elige el tipo de gasto del egreso.']);
            }
        } else {
            $datos['tipo_gasto'] = null;
        }

        if ($this->descuentaContrato($datos)) {
            return DB::transaction(fn () => $this->registrarEgresoConContrato($datos, $user));
        }

        return DB::transaction(function () use ($datos, $esCruce, $user) {
            $datos = $this->prepararVinculo($datos);
            $cruceId = $esCruce ? (string) Str::uuid() : null;
            $ingreso = $this->crear($datos + ['cruce_id' => $cruceId], $user);
            $this->aplicarVinculo($ingreso, $datos, $user);
            if (! empty($datos['asiento'])) {
                $this->asientos->desdeMovimiento($ingreso, (string) ($datos['asiento_cuenta'] ?? ''), $datos['asiento_descripcion'] ?? null, $user);
            }

            if (! $esCruce) {
                if (! $ingreso->esIngreso()) {
                    $this->liquidarComisionesPendientes($ingreso, $datos['comisiones_pendientes'] ?? []);
                }

                return [$ingreso];
            }

            $egreso = $this->crear([
                'tipo' => CobranzaMovimiento::TIPO_EGRESO,
                'ambito' => $datos['cruce_ambito'] ?: $datos['ambito'],
                'concepto' => trim((string) $datos['cruce_destino']),
                'contraparte' => $datos['cruce_beneficiario'] ?? null,
                'tipo_gasto' => trim((string) $datos['cruce_tipo_gasto']),
                'observaciones' => 'Cruce del ingreso: '.$datos['concepto'],
                'cruce_id' => $cruceId,
                'vinculo_tipo' => null,
                'vinculo_id' => null,
            ] + $datos, $user);

            return [$ingreso, $egreso];
        });
    }

    /**
     * Comisiones de alquiler/reserva aún sin salida de caja.
     *
     * @return list<array{id:int,descripcion:string,monto:float,propiedad:string,fecha:?string}>
     */
    public function comisionesPendientes(): array
    {
        if (! Schema::hasTable('pat_transacciones')
            || ! Schema::hasColumn('pat_transacciones', 'comision_liquidada')
        ) {
            return [];
        }

        return PatTransaccion::query()
            ->with('propiedad:id,nombre')
            ->where('tipo', 'comision')
            ->where('comision_liquidada', false)
            ->orderByDesc('fecha')
            ->orderByDesc('id')
            ->limit(200)
            ->get()
            ->map(fn (PatTransaccion $t) => [
                'id' => (int) $t->id,
                'descripcion' => (string) $t->descripcion,
                'monto' => round((float) $t->monto, 2),
                'propiedad' => (string) ($t->propiedad?->nombre ?? 'Propiedad'),
                'fecha' => $t->fecha?->toDateString(),
            ])
            ->values()
            ->all();
    }

    /**
     * @param  list<int|string>  $ids
     */
    public function liquidarComisionesPendientes(CobranzaMovimiento $egreso, array $ids): void
    {
        if ($egreso->tipo !== CobranzaMovimiento::TIPO_EGRESO) {
            return;
        }
        if (! Schema::hasColumn('pat_transacciones', 'comision_liquidada')) {
            return;
        }
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if ($ids === []) {
            return;
        }

        $pendientes = PatTransaccion::query()
            ->where('tipo', 'comision')
            ->where('comision_liquidada', false)
            ->whereIn('id', $ids)
            ->lockForUpdate()
            ->get();
        if ($pendientes->isEmpty()) {
            return;
        }

        $suma = round((float) $pendientes->sum('monto'), 2);
        $pagado = round((float) $egreso->monto_usd, 2);
        if (abs($suma - $pagado) > 0.05) {
            throw ValidationException::withMessages([
                'comisiones_pendientes' => 'El egreso ($'.number_format($pagado, 2).') debe coincidir con las comisiones marcadas ($'.number_format($suma, 2).').',
            ]);
        }

        foreach ($pendientes as $tx) {
            $tx->forceFill([
                'comision_liquidada' => true,
                'cobranza_egreso_id' => $egreso->id,
            ])->save();
        }
    }

    private function comisionLiquidadaDeDatos(array $datos): ?bool
    {
        $estado = strtolower(trim((string) ($datos['comision_estado'] ?? '')));

        return match ($estado) {
            'pagada' => true,
            'pendiente' => false,
            default => null,
        };
    }

    /**
     * Compensación desde Finanzas: el egreso pagó menos que el gasto (p. ej. gasto fijo) porque
     * parte se descontó de una deuda. Se registra el abono en Cobranza sin tocar el banco otra vez.
     *
     * @param  array{fecha: string, monto_usd: float, factura_sede: string, factura_doc: string,
     *               concepto?: string, contraparte?: ?string, referencia?: ?string, observaciones?: ?string}  $info
     */
    public function registrarCompensacionDesdeFinanzas(array $info, ?User $user): CobranzaMovimiento
    {
        $usd = round((float) ($info['monto_usd'] ?? 0), 2);
        if ($usd <= 0) {
            throw ValidationException::withMessages(['cobranza_monto' => 'La diferencia a aplicar en Cobranza debe ser mayor a cero.']);
        }

        return DB::transaction(function () use ($info, $usd, $user) {
            $datos = $this->prepararVinculo([
                'tipo' => CobranzaMovimiento::TIPO_INGRESO,
                'ambito' => 'cobranza',
                'fecha' => $info['fecha'],
                'banco' => CobranzaMovimiento::CUENTA_DESCUENTO_DIVISAS,
                'titular' => 'COBRANZA',
                'categoria_cuenta' => CobranzaMovimiento::GRUPO_SIN_BANCO,
                'monto_usd' => $usd,
                'tasa_cambio' => 0,
                'monto_bs' => 0,
                'referencia' => $info['referencia'] ?? null,
                'concepto' => $info['concepto'] ?? 'Compensación desde egreso de Finanzas',
                'contraparte' => $info['contraparte'] ?? null,
                'observaciones' => $info['observaciones'] ?? null,
                'forma_pago' => 'DESCUENTO_DIVISAS',
                'vinculo_tipo' => CobranzaFactura::VINCULO,
                'factura_sede' => $info['factura_sede'],
                'factura_doc' => $info['factura_doc'],
            ]);

            $mov = $this->crear($datos, $user);
            $this->aplicarVinculo($mov, $datos, $user);

            return $mov->fresh();
        });
    }

    /**
     * Haberes del asiento de un egreso de Finanzas marcados como gasto de vivienda patrimonial:
     * se reflejan en el flujo de caja de Cobranza (ámbito patrimonial) y en pat_transacciones,
     * sin crear otra salida de banco (el dinero ya salió en Finanzas).
     *
     * @param  list<array{detalle?: ?string, monto?: float|int|string, tipo_gasto?: ?string,
     *                    propiedad_id?: int|string|null, pat_categoria?: ?string,
     *                    beneficiario?: ?string}>  $haber
     */
    public function sincronizarPatrimonioDesdeAsientoFinanzas(FlujoCaja $flujo, array $haber, ?User $user): void
    {
        if (! Schema::hasTable('cobranza_movimientos') || ! Schema::hasTable('pat_propiedades') || ! Schema::hasTable('pat_transacciones')) {
            return;
        }

        DB::transaction(function () use ($flujo, $haber, $user) {
            $this->borrarPatrimonioDesdeAsientoFinanzas($flujo);

            $lineas = [];
            foreach ($haber as $i => $fila) {
                if (! is_array($fila)) {
                    continue;
                }
                $propiedadId = (int) ($fila['propiedad_id'] ?? 0);
                $categoria = trim((string) ($fila['pat_categoria'] ?? ''));
                if ($propiedadId <= 0 && $categoria === '') {
                    continue;
                }
                $monto = round((float) str_replace(',', '.', (string) ($fila['monto'] ?? 0)), 2);
                if ($propiedadId <= 0) {
                    throw ValidationException::withMessages([
                        'asiento_haber' => 'En el haber #'.($i + 1).' elige la vivienda de patrimonio.',
                    ]);
                }
                if (! in_array($categoria, PatTransaccion::categorias()['gasto'], true)) {
                    throw ValidationException::withMessages([
                        'asiento_haber' => 'En el haber #'.($i + 1).' elige el tipo de gasto de la vivienda.',
                    ]);
                }
                if ($monto <= 0) {
                    throw ValidationException::withMessages([
                        'asiento_haber' => 'El haber patrimonial #'.($i + 1).' necesita su monto en $.',
                    ]);
                }
                if (! Propiedad::query()->whereKey($propiedadId)->exists()) {
                    throw ValidationException::withMessages([
                        'asiento_haber' => 'La vivienda del haber #'.($i + 1).' no existe.',
                    ]);
                }
                $lineas[] = $fila + ['propiedad_id' => $propiedadId, 'pat_categoria' => $categoria, 'monto' => $monto];
            }

            if ($lineas === []) {
                return;
            }

            $fecha = $flujo->fecha instanceof \DateTimeInterface
                ? $flujo->fecha->format('Y-m-d')
                : (string) $flujo->fecha;

            foreach ($lineas as $fila) {
                $propiedad = Propiedad::query()->findOrFail((int) $fila['propiedad_id']);
                $detalle = trim((string) ($fila['detalle'] ?? ''));
                $concepto = mb_substr(trim(($detalle !== '' ? $detalle.' · ' : '').$propiedad->nombre.' · '.$fila['pat_categoria']), 0, 255);
                $tipoGasto = trim((string) ($fila['tipo_gasto'] ?? ''));
                if ($tipoGasto === '') {
                    $tipoGasto = '036 - MANT. Y REP.';
                }

                $proporcion = (float) $flujo->monto_usd > 0
                    ? min(1, (float) $fila['monto'] / (float) $flujo->monto_usd)
                    : 1;
                $montoBs = round((float) $flujo->monto_bs * $proporcion, 2);

                $mov = CobranzaMovimiento::query()->create([
                    'fecha' => $fecha,
                    'tipo' => CobranzaMovimiento::TIPO_EGRESO,
                    'ambito' => 'patrimonial',
                    'banco' => $flujo->banco,
                    'titular' => $flujo->titular,
                    'categoria_cuenta' => $flujo->categoria_cuenta,
                    'monto_usd' => $fila['monto'],
                    'tasa_cambio' => $flujo->tasa_cambio ?? 0,
                    'monto_bs' => $montoBs,
                    'referencia' => $flujo->referencia,
                    'concepto' => $concepto,
                    'contraparte' => $fila['beneficiario'] ?? $flujo->titular_receptor,
                    'observaciones' => 'Desde egreso Finanzas #'.$flujo->id,
                    'tipo_gasto' => $tipoGasto,
                    'vinculo_tipo' => CobranzaMovimiento::VINCULO_PAT_TRANSACCION,
                    'vinculo_id' => null,
                    'flujo_caja_id' => $flujo->id,
                    'user_id' => $user?->id,
                ]);

                $txData = [
                    'propiedad_id' => $propiedad->id,
                    'tipo' => 'gasto',
                    'categoria' => $fila['pat_categoria'],
                    'descripcion' => $concepto,
                    'monto' => $fila['monto'],
                    'moneda' => 'usd',
                    'fecha' => $fecha,
                    'mes' => (int) date('n', strtotime($fecha)),
                    'anio' => (int) date('Y', strtotime($fecha)),
                    'observaciones' => 'Desde egreso Finanzas #'.$flujo->id,
                ];
                if (Schema::hasColumn('pat_transacciones', 'cobranza_movimiento_id')) {
                    $txData['cobranza_movimiento_id'] = $mov->id;
                }
                $transaccion = PatTransaccion::query()->create($txData);
                $mov->forceFill(['vinculo_id' => $transaccion->id])->saveQuietly();
            }
        });
    }

    /** Quita de Cobranza/Patrimonial los gastos que salieron del asiento de este egreso de Finanzas. */
    public function borrarPatrimonioDesdeAsientoFinanzas(FlujoCaja $flujo): void
    {
        if (! Schema::hasTable('cobranza_movimientos')) {
            return;
        }

        $previos = CobranzaMovimiento::query()
            ->where('flujo_caja_id', $flujo->id)
            ->where('ambito', 'patrimonial')
            ->where('observaciones', 'like', 'Desde egreso Finanzas #'.$flujo->id.'%')
            ->get();

        foreach ($previos as $mov) {
            if ($mov->vinculo_tipo === CobranzaMovimiento::VINCULO_PAT_TRANSACCION && $mov->vinculo_id) {
                PatTransaccion::query()->whereKey($mov->vinculo_id)->delete();
            }
            PatTransaccion::query()->where('cobranza_movimiento_id', $mov->id)->delete();
            // No borrar el FlujoCaja de Finanzas: solo desligar.
            $mov->forceFill(['flujo_caja_id' => null])->saveQuietly();
            $mov->delete();
        }
    }

    /**
     * Pago registrado en la pantalla de Contratos o Patrimonial: entra al flujo de caja de Cobranza.
     *
     * @param  array{ambito: string, fecha: string, monto_usd: float, tasa_cambio?: mixed, forma_pago?: ?string, banco_destino?: ?string,
     *               referencia?: ?string, concepto: string, contraparte?: ?string, vinculo_tipo: string, vinculo_id: int}  $info
     */
    public function registrarDesdeModulo(array $info, ?User $user): ?CobranzaMovimiento
    {
        if (! Schema::hasTable('cobranza_movimientos') || (float) $info['monto_usd'] <= 0) {
            return null;
        }
        [$banco, $titular, $categoria] = $this->cuentaDeModulo($info['forma_pago'] ?? null, $info['banco_destino'] ?? null);
        $tasa = (float) ($info['tasa_cambio'] ?? 0);
        $usd = round((float) $info['monto_usd'], 2);
        $enBs = in_array(strtoupper((string) ($info['forma_pago'] ?? '')), ['TRANSFERENCIA_BCV', 'PAGO_MOVIL', 'DEPOSITO'], true);

        return $this->crear([
            'fecha' => $info['fecha'],
            'tipo' => CobranzaMovimiento::TIPO_INGRESO,
            'ambito' => $info['ambito'],
            'banco' => $banco,
            'titular' => $titular,
            'categoria_cuenta' => $categoria,
            'monto_usd' => $usd,
            'tasa_cambio' => $tasa,
            'monto_bs' => $tasa > 0 && $enBs ? round($usd * $tasa, 2) : 0,
            'referencia' => $info['referencia'] ?? null,
            'concepto' => mb_substr($info['concepto'], 0, 255),
            'contraparte' => $info['contraparte'] ?? null,
            'observaciones' => ($info['forma_pago'] ?? null) ? 'Forma de pago: '.str_replace('_', ' ', $info['forma_pago']) : null,
            'forma_pago' => $info['forma_pago'] ?? null,
            'vinculo_tipo' => $info['vinculo_tipo'],
            'vinculo_id' => $info['vinculo_id'],
        ], $user);
    }

    /**
     * @param  array<string, mixed>  $datos
     */
    public function actualizar(CobranzaMovimiento $mov, array $datos, User $user): CobranzaMovimiento
    {
        $datos = $this->normalizar($datos + ['tipo' => $mov->tipo]);
        $datos['tipo'] = $mov->tipo;

        return DB::transaction(function () use ($mov, $datos, $user) {
            $mov = CobranzaMovimiento::query()->lockForUpdate()->findOrFail($mov->id);
            $cambiaMonto = $mov->fecha->toDateString() !== $datos['fecha']
                || abs((float) $mov->monto_bs - $datos['monto_bs']) >= 0.005
                || abs((float) $mov->monto_usd - $datos['monto_usd']) >= 0.005;
            $cambiaDinero = $cambiaMonto
                || $this->claveCuenta($mov->banco, $mov->titular) !== $this->claveCuenta($datos['banco'], $datos['titular'])
                || trim((string) $mov->referencia) !== trim((string) ($datos['referencia'] ?? ''));
            if ($cambiaDinero && $mov->estaConciliado()) {
                throw ValidationException::withMessages([
                    'movimiento' => 'Ya está conciliado con el banco: solo puedes cambiar el concepto, el apartado, la contraparte y las observaciones.',
                ]);
            }
            if ($cambiaDinero && $this->perteneceAGrupo($mov)) {
                throw ValidationException::withMessages([
                    'movimiento' => 'Este pago descuenta un contrato: bórralo y vuelve a registrarlo.',
                ]);
            }
            if ($mov->esCruce() && ! CobranzaMovimiento::esCruceCobranza($datos['banco'])) {
                throw ValidationException::withMessages(['cuenta' => 'Un cruce de Cobranza debe quedar en Banco Cruce Cobranza.']);
            }
            $modulo = self::VINCULOS_MODULO[$mov->vinculo_tipo] ?? null;
            if ($modulo) {
                // El apartado queda fijado por el vínculo (Contratos / Patrimonial).
                $datos['ambito'] = $mov->ambito;
            }
            $factura = $mov->vinculo_tipo === CobranzaFactura::VINCULO ? CobranzaFactura::query()->find($mov->vinculo_id) : null;
            if ($factura) {
                $saldo = $this->facturas->saldo($factura, $mov->id);
                if ($datos['monto_usd'] - $saldo > 0.01) {
                    throw ValidationException::withMessages(['monto_usd' => 'El abono supera lo que debe la factura ($'.number_format($saldo, 2).').']);
                }
                $datos['ambito'] = 'cobranza';
            }
            if ($mov->vinculo_tipo === CobranzaMovimiento::VINCULO_PAGO_REPARTO && $cambiaMonto) {
                throw ValidationException::withMessages([
                    'monto_usd' => 'Un pago repartido no se corrige de monto: bórralo y vuelve a registrarlo.',
                ]);
            }
            if ($mov->vinculo_tipo === CobranzaMovimiento::VINCULO_PAGO_REPARTO) {
                $datos['ambito'] = $mov->ambito;
            }

            $abonoViejo = null;
            $usdViejo = round((float) $mov->monto_usd, 2);
            if ($modulo && $cambiaMonto) {
                $abonoViejo = $this->abonoCapitalDeMovimiento($mov);
                $this->revertirVinculoModulo($mov);
            }

            $mov->update($this->camposMovimiento($datos));
            $mov = $mov->fresh();
            $this->sincronizarEspejo($mov);
            $this->sincronizarCajaTesoreria($mov);
            $this->asientos->sincronizarConMovimiento($mov);

            if ($modulo && $cambiaMonto) {
                $usdNuevo = round((float) $mov->monto_usd, 2);
                $abonoNuevo = $usdViejo > 0.009
                    ? round(min($usdNuevo, $abonoViejo * ($usdNuevo / $usdViejo)), 2)
                    : 0.0;
                $this->aplicarVinculo($mov, [
                    'abono_capital' => $abonoNuevo,
                    'forma_pago' => $mov->forma_pago,
                ], $user);
            }

            // El cruce es el mismo dinero: fecha, montos y cuenta van iguales en las dos mitades.
            if ($otra = $mov->contraparteCruce()) {
                $otra->update([
                    'fecha' => $mov->fecha,
                    'banco' => $mov->banco,
                    'titular' => $mov->titular,
                    'categoria_cuenta' => $mov->categoria_cuenta,
                    'monto_usd' => $mov->monto_usd,
                    'tasa_cambio' => $mov->tasa_cambio,
                    'monto_bs' => $mov->monto_bs,
                ]);
                $this->asientos->sincronizarConMovimiento($otra);
            }
            if ($factura) {
                $this->facturas->actualizarPagada($factura);
            }
            if ($mov->vinculo_tipo === CobranzaMovimiento::VINCULO_PAT_TRANSACCION) {
                PatTransaccion::query()->whereKey($mov->vinculo_id)->update([
                    'monto' => $mov->monto_usd,
                    'descripcion' => $mov->concepto,
                    'fecha' => $mov->fecha->toDateString(),
                    'mes' => $mov->fecha->month,
                    'anio' => $mov->fecha->year,
                ]);
            }
            if ($mov->vinculo_tipo === CobranzaMovimiento::VINCULO_PAT_REPARTO) {
                $this->reescalarReparto($mov);
                $this->asientos->sincronizarConMovimiento($mov);
            }

            return $mov->fresh();
        });
    }

    /**
     * Estima el abono a capital del pago actual para reaplicarlo al editar el monto
     * (proporcional al nuevo total).
     */
    private function abonoCapitalDeMovimiento(CobranzaMovimiento $mov): float
    {
        $usd = round((float) $mov->monto_usd, 2);
        if ($usd <= 0) {
            return 0.0;
        }
        if ($mov->vinculo_tipo === CobranzaMovimiento::VINCULO_CONTRATO) {
            return $usd;
        }
        if ($mov->vinculo_tipo !== CobranzaMovimiento::VINCULO_CUOTA) {
            return 0.0;
        }
        $cuota = ContratoCuota::query()->with('contrato')->find($mov->vinculo_id);
        if (! $cuota) {
            return 0.0;
        }
        if ((float) $cuota->contrato->interes_porcentaje == 0) {
            return $usd;
        }

        // En cuotas con interés: abono_capital acumulado acotado al monto de este movimiento.
        return min($usd, round((float) $cuota->abono_capital, 2));
    }

    public function eliminar(CobranzaMovimiento $mov): int
    {
        return DB::transaction(function () use ($mov) {
            $movimientos = $this->perteneceAGrupo($mov)
                ? CobranzaMovimiento::query()->where('grupo_id', $mov->grupo_id)->lockForUpdate()->get()
                : ($mov->esCruce()
                    ? CobranzaMovimiento::query()->where('cruce_id', $mov->cruce_id)->lockForUpdate()->get()
                    : collect([CobranzaMovimiento::query()->lockForUpdate()->findOrFail($mov->id)]));

            foreach ($movimientos as $m) {
                if ($m->estaConciliado()) {
                    throw ValidationException::withMessages([
                        'movimiento' => 'Ya está conciliado con el banco: primero hay que quitar la conciliación.',
                    ]);
                }
            }
            $facturas = [];
            foreach ($movimientos as $m) {
                if ($m->vinculo_tipo === CobranzaFactura::VINCULO) {
                    $facturas[] = $m->vinculo_id;
                }
                if ($m->vinculo_tipo === CobranzaMovimiento::VINCULO_PAGO_REPARTO && Schema::hasTable('cobranza_movimiento_aplicaciones')) {
                    foreach (CobranzaMovimientoAplicacion::query()->where('movimiento_id', $m->id)->where('tipo', 'factura')->pluck('destino_id') as $fid) {
                        $facturas[] = $fid;
                    }
                }
                if ($m->vinculo_tipo === CobranzaMovimiento::VINCULO_PAT_TRANSACCION) {
                    PatTransaccion::query()->whereKey($m->vinculo_id)->delete();
                }
                if ($m->vinculo_tipo === CobranzaMovimiento::VINCULO_PAT_REPARTO) {
                    PatTransaccion::query()->where('cobranza_movimiento_id', $m->id)->delete();
                }
                // Pagos de Contratos/Patrimonial: al borrar desde el flujo también se deshace el abono allá.
                $this->revertirVinculoModulo($m);
                $this->asientos->borrarDeMovimiento($m);
                $this->borrarEspejo($m);
                $this->borrarCajaTesoreria($m);
                $m->delete();
            }
            foreach (CobranzaFactura::query()->whereIn('id', $facturas)->get() as $factura) {
                $this->facturas->actualizarPagada($factura);
            }

            return $movimientos->count();
        });
    }

    /**
     * Cuentas para elegir: las del catálogo de Finanzas (con las de cruce) y las que no son banco.
     *
     * @return array<string, list<array{banco: string, titular: string, categoria: string, valor: string}>>
     */
    public function cuentasParaElegir(): array
    {
        $out = [];
        foreach (FinanzasCatalogo::combinarCuentas(FinanzasController::cuentasBase()) as $c) {
            // Banco Cruzado es de los avances de Finanzas: Cobranza cruza en Banco Cruce Cobranza.
            if (mb_strtoupper(trim($c['banco']), 'UTF-8') === CobranzaMovimiento::BANCO_CRUCE_AVANCES) {
                continue;
            }
            $out[$c['categoria']][] = $c + ['valor' => $c['banco'].'|'.$c['titular'].'|'.$c['categoria']];
        }
        foreach (CobranzaMovimiento::CUENTAS_SIN_BANCO as $banco) {
            $out[CobranzaMovimiento::GRUPO_SIN_BANCO][] = [
                'banco' => $banco, 'titular' => 'COBRANZA', 'categoria' => CobranzaMovimiento::GRUPO_SIN_BANCO,
                'valor' => $banco.'|COBRANZA|'.CobranzaMovimiento::GRUPO_SIN_BANCO,
            ];
        }
        // Las de cruce y sin banco primero: son las que más se usan aquí.
        $primero = [FinanzasCatalogo::CATEGORIA_CRUCE => 0, CobranzaMovimiento::GRUPO_SIN_BANCO => 1];
        uksort($out, fn ($a, $b) => [$primero[$a] ?? 2, $a] <=> [$primero[$b] ?? 2, $b]);

        return $out;
    }

    /** Banco real del catálogo (no cruce, no efectivo): lo que pasa por él va a la conciliación. */
    public function esConciliable(?string $banco, ?string $titular): bool
    {
        if ($this->catalogo === null) {
            $this->catalogo = [];
            foreach (FinanzasCatalogo::combinarCuentas(FinanzasController::cuentasBase()) as $c) {
                $this->catalogo[FinanzasCatalogo::clave($c['banco'], $c['titular'])] = $c['categoria'];
            }
        }
        $categoria = $this->catalogo[FinanzasCatalogo::clave($banco, $titular)] ?? null;

        return $categoria !== null && $categoria !== FinanzasCatalogo::CATEGORIA_CRUCE && ! CobranzaMovimiento::esBancoCruce($banco);
    }

    /** @param  array<string, mixed>  $datos */
    private function descuentaContrato(array $datos): bool
    {
        return ! empty($datos['contrato_compensa']);
    }

    private function perteneceAGrupo(CobranzaMovimiento $mov): bool
    {
        return Schema::hasColumn('cobranza_movimientos', 'grupo_id') && (string) $mov->grupo_id !== '';
    }

    /**
     * Reparación de una o varias propiedades: una parte abona un contrato y del banco sale solo el resto.
     * El costo de cada propiedad queda completo; el abono al contrato va por Banco Cruce Cobranza.
     *
     * @param  array<string, mixed>  $datos
     * @return list<CobranzaMovimiento>
     */
    private function registrarEgresoConContrato(array $datos, User $user): array
    {
        if ($datos['tipo'] !== CobranzaMovimiento::TIPO_EGRESO) {
            throw ValidationException::withMessages(['contrato_compensa' => 'El descuento al contrato se registra desde el egreso de la reparación.']);
        }
        if (! Schema::hasColumn('cobranza_movimientos', 'grupo_id')) {
            throw ValidationException::withMessages(['contrato_compensa' => 'Falta la columna para enlazar el pago. Corre las migraciones.']);
        }
        if (CobranzaMovimiento::esBancoCruce($datos['banco'])) {
            throw ValidationException::withMessages(['cuenta' => 'El pago al trabajador sale de la cuenta del banco.']);
        }

        $alContrato = round((float) ($datos['contrato_monto'] ?? 0), 2);
        $alBanco = round((float) $datos['monto_usd'], 2);
        if ($alContrato <= 0) {
            throw ValidationException::withMessages(['contrato_monto' => 'Indica cuánto de la reparación abona el contrato.']);
        }
        if ($alBanco <= 0) {
            throw ValidationException::withMessages(['monto_usd' => 'Indica lo que sale del banco para el trabajador.']);
        }
        $contrato = Contrato::query()->vigente()->whereKey((int) ($datos['contrato_id'] ?? 0))->first();
        if (! $contrato) {
            throw ValidationException::withMessages(['contrato_id' => 'Elige el contrato que se abona con parte de la reparación.']);
        }

        $costo = round($alBanco + $alContrato, 2);
        $datos['reparto_esperado'] = $costo;
        $datos = $this->prepararVinculo($datos);
        $filas = $this->filasDePropiedad($datos);
        if ($filas === []) {
            throw ValidationException::withMessages(['vinculo' => 'Indica la propiedad o las propiedades de la reparación.']);
        }
        $suma = round(array_sum(array_column($filas, 'monto_usd')), 2);
        if (abs($suma - $costo) >= 0.01) {
            throw ValidationException::withMessages([
                'reparto' => 'Las propiedades suman $'.number_format($suma, 2).' y el costo es $'.number_format($costo, 2).' (banco $'.number_format($alBanco, 2).' + contrato $'.number_format($alContrato, 2).').',
            ]);
        }

        $grupoId = (string) Str::uuid();
        $cruceId = (string) Str::uuid();
        $tasa = (float) $datos['tasa_cambio'];
        $bsContrato = $tasa > 0 && (float) $datos['monto_bs'] > 0 ? round($alContrato * $tasa, 2) : 0.0;
        $nota = 'Costo de reparación $'.number_format($costo, 2).'. Al contrato '.$contrato->numero_contrato.' $'.number_format($alContrato, 2).'. Sale del banco $'.number_format($alBanco, 2).'.';
        $obs = trim((string) ($datos['observaciones'] ?? ''));
        $datos['observaciones'] = $obs !== '' ? $obs."\n".$nota : $nota;
        $datos['grupo_id'] = $grupoId;
        $datos['ambito'] = 'patrimonial';

        $banco = $this->crearGastoDePropiedades(
            $datos,
            $this->partirMontos($filas, $alBanco, $costo),
            $alBanco,
            (float) $datos['monto_bs'],
            'Parte pagada al trabajador',
            $user
        );

        $ingresoDatos = $this->prepararVinculo([
            'tipo' => CobranzaMovimiento::TIPO_INGRESO,
            'ambito' => 'contratos',
            'banco' => CobranzaMovimiento::BANCO_CRUCE_POR_DEFECTO,
            'titular' => 'COBRANZA',
            'categoria_cuenta' => FinanzasCatalogo::CATEGORIA_CRUCE,
            'fecha' => $datos['fecha'],
            'monto_usd' => $alContrato,
            'tasa_cambio' => $tasa,
            'monto_bs' => $bsContrato,
            'referencia' => $datos['referencia'] ?? null,
            'concepto' => 'Abono al contrato '.$contrato->numero_contrato.' con parte de la reparación',
            'contraparte' => $contrato->cliente,
            'observaciones' => $nota,
            'forma_pago' => 'CRUCE',
            'vinculo_tipo' => CobranzaMovimiento::VINCULO_PAGO_REPARTO,
            'aplicaciones' => [[
                'tipo' => 'contrato',
                'contrato_id' => $contrato->id,
                'modo' => 'abono',
                'monto_usd' => $alContrato,
            ]],
            'cruce_id' => $cruceId,
            'grupo_id' => $grupoId,
        ]);
        $ingreso = $this->crear($ingresoDatos, $user);
        $this->aplicarVinculo($ingreso, $ingresoDatos, $user);

        $egresoCruce = $this->crearGastoDePropiedades(
            array_merge($datos, [
                'banco' => CobranzaMovimiento::BANCO_CRUCE_POR_DEFECTO,
                'titular' => 'COBRANZA',
                'categoria_cuenta' => FinanzasCatalogo::CATEGORIA_CRUCE,
                'referencia' => null,
                'concepto' => 'Parte de la reparación aplicada al contrato '.$contrato->numero_contrato,
                'contraparte' => $contrato->cliente,
                'observaciones' => $nota,
                'forma_pago' => 'CRUCE',
                'cruce_id' => $cruceId,
                'grupo_id' => $grupoId,
                'flujo_caja_id' => null,
            ]),
            $this->partirMontos($filas, $alContrato, $costo),
            $alContrato,
            $bsContrato,
            'Parte aplicada al contrato '.$contrato->numero_contrato,
            $user
        );

        return [$banco, $ingreso, $egresoCruce];
    }

    /**
     * @param  array<string, mixed>  $datos
     * @return list<array{propiedad_id: int, categoria: string, monto_usd: float}>
     */
    private function filasDePropiedad(array $datos): array
    {
        if (($datos['vinculo_tipo'] ?? null) === CobranzaMovimiento::VINCULO_PAT_REPARTO) {
            return $datos['reparto_filas'] ?? [];
        }
        if (($datos['vinculo_tipo'] ?? null) === CobranzaMovimiento::VINCULO_PAT_TRANSACCION) {
            return [[
                'propiedad_id' => (int) $datos['propiedad_id'],
                'categoria' => (string) $datos['pat_categoria'],
                'monto_usd' => round((float) ($datos['reparto_esperado'] ?? 0), 2),
            ]];
        }

        return [];
    }

    /**
     * Reparte una parte del costo entre las propiedades, en la misma proporción. La última absorbe el redondeo.
     *
     * @param  list<array{propiedad_id: int, categoria: string, monto_usd: float}>  $filas
     * @return list<array{propiedad_id: int, categoria: string, monto_usd: float}>
     */
    private function partirMontos(array $filas, float $parte, float $total): array
    {
        $out = [];
        $acumulado = 0.0;
        $filas = array_values($filas);
        $n = count($filas);
        foreach ($filas as $i => $f) {
            $monto = $i === $n - 1
                ? round($parte - $acumulado, 2)
                : round($total > 0 ? $f['monto_usd'] * $parte / $total : 0, 2);
            $acumulado = round($acumulado + $monto, 2);
            if ($monto > 0) {
                $out[] = ['propiedad_id' => $f['propiedad_id'], 'categoria' => $f['categoria'], 'monto_usd' => $monto];
            }
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $datos
     * @param  list<array{propiedad_id: int, categoria: string, monto_usd: float}>  $filas
     */
    private function crearGastoDePropiedades(array $datos, array $filas, float $monto, float $montoBs, string $notaParte, User $user): CobranzaMovimiento
    {
        if ($filas === []) {
            throw ValidationException::withMessages(['reparto' => 'El reparto de las propiedades no pudo calcularse.']);
        }
        $datos['tipo'] = CobranzaMovimiento::TIPO_EGRESO;
        $datos['monto_usd'] = $monto;
        $datos['monto_bs'] = round($montoBs, 2);
        $datos['pat_observaciones'] = $notaParte;
        if (count($filas) === 1 && ($datos['vinculo_tipo'] ?? null) === CobranzaMovimiento::VINCULO_PAT_TRANSACCION) {
            $datos['pat_monto'] = $filas[0]['monto_usd'];
            $datos['propiedad_id'] = $filas[0]['propiedad_id'];
            $datos['pat_categoria'] = $filas[0]['categoria'];
        } else {
            $datos['vinculo_tipo'] = CobranzaMovimiento::VINCULO_PAT_REPARTO;
            $datos['vinculo_id'] = null;
            $datos['reparto_filas'] = $filas;
        }
        $mov = $this->crear($datos, $user);
        $this->aplicarVinculo($mov, $datos, $user);

        return $mov->fresh();
    }

    /**
     * @param  array<string, mixed>  $datos
     * @return array<string, mixed>
     */
    private function prepararVinculo(array $datos): array
    {
        $tipo = $datos['vinculo_tipo'] ?? null;
        if (! $tipo) {
            $datos['vinculo_tipo'] = null;
            $datos['vinculo_id'] = null;

            return $datos;
        }

        if ($tipo === CobranzaMovimiento::VINCULO_PAGO_REPARTO) {
            return $this->prepararPagoReparto($datos);
        }

        // Dividido entre varias propiedades: cada parte con su tipo y su monto, que suman el total.
        if ($tipo === CobranzaMovimiento::VINCULO_PAT_REPARTO) {
            $grupo = $datos['tipo'] === CobranzaMovimiento::TIPO_INGRESO ? 'ingreso' : 'gasto';
            $filas = [];
            foreach ((array) ($datos['reparto'] ?? []) as $i => $f) {
                $monto = round((float) ($f['monto_usd'] ?? 0), 2);
                $propiedadId = (int) ($f['propiedad_id'] ?? 0);
                if ($monto <= 0 && ! $propiedadId) {
                    continue;
                }
                if (! Propiedad::query()->whereKey($propiedadId)->exists()) {
                    throw ValidationException::withMessages(['reparto' => 'Elige la propiedad de la línea '.($i + 1).'.']);
                }
                if (! in_array($f['categoria'] ?? '', PatTransaccion::categorias()[$grupo], true)) {
                    throw ValidationException::withMessages(['reparto' => 'Elige el tipo de '.$grupo.' de la línea '.($i + 1).'.']);
                }
                if ($monto <= 0) {
                    throw ValidationException::withMessages(['reparto' => 'Indica el monto de la línea '.($i + 1).'.']);
                }
                $filas[] = ['propiedad_id' => $propiedadId, 'categoria' => $f['categoria'], 'monto_usd' => $monto];
            }
            if ($filas === []) {
                throw ValidationException::withMessages(['reparto' => 'Agrega al menos una propiedad al reparto.']);
            }
            $suma = round(array_sum(array_column($filas, 'monto_usd')), 2);
            $esperado = round((float) ($datos['reparto_esperado'] ?? $datos['monto_usd']), 2);
            if (abs($suma - $esperado) >= 0.01) {
                throw ValidationException::withMessages([
                    'reparto' => 'El reparto suma $'.number_format($suma, 2).' y el costo es $'.number_format($esperado, 2).': tienen que ser iguales.',
                ]);
            }
            $datos['ambito'] = 'patrimonial';
            $datos['reparto_filas'] = $filas;
            $datos['vinculo_id'] = null;

            return $datos;
        }

        // Reserva temporal nueva: se crea en Patrimonial con sus fechas y el ingreso queda como su pago.
        if ($tipo === 'pat_reserva_nueva') {
            if ($datos['tipo'] !== CobranzaMovimiento::TIPO_INGRESO) {
                throw ValidationException::withMessages(['vinculo' => 'Una reserva nueva se registra desde un ingreso.']);
            }
            $propiedadId = (int) ($datos['vinculo_id'] ?? 0);
            if (! Propiedad::query()->whereKey($propiedadId)->exists()) {
                throw ValidationException::withMessages(['vinculo' => 'Elige la propiedad de la reserva.']);
            }
            $cliente = trim((string) ($datos['reserva_cliente'] ?? '')) ?: trim((string) ($datos['contraparte'] ?? ''));
            $entrada = (string) ($datos['reserva_entrada'] ?? '');
            $salida = (string) ($datos['reserva_salida'] ?? '');
            if ($cliente === '') {
                throw ValidationException::withMessages(['reserva_cliente' => 'Indica el cliente de la reserva.']);
            }
            if ($entrada === '' || $salida === '' || $salida <= $entrada) {
                throw ValidationException::withMessages(['reserva_salida' => 'La fecha de salida tiene que ser después de la entrada.']);
            }
            $choca = Reserva::query()->where('propiedad_id', $propiedadId)
                ->whereIn('estado', ['confirmada', 'en_curso'])
                ->whereDate('fecha_entrada', '<', $salida)
                ->whereDate('fecha_salida', '>', $entrada)
                ->first();
            if ($choca) {
                throw ValidationException::withMessages([
                    'reserva_entrada' => 'Esas fechas chocan con la reserva de '.$choca->cliente_nombre.' ('
                        .$choca->fecha_entrada->format('d/m/Y').' al '.$choca->fecha_salida->format('d/m/Y').').',
                ]);
            }
            $noches = (int) \Carbon\Carbon::parse($entrada)->diffInDays(\Carbon\Carbon::parse($salida));
            $precioNoche = round((float) ($datos['reserva_precio_noche'] ?? 0), 2);
            if ($precioNoche <= 0) {
                $precioNoche = round($datos['monto_usd'] / max(1, $noches), 2);
            }
            $datos['ambito'] = 'patrimonial';
            $datos['contraparte'] = ($datos['contraparte'] ?? null) ?: $cliente;
            $datos['reserva_nueva'] = [
                'propiedad_id' => $propiedadId,
                'cliente_nombre' => $cliente,
                'cliente_contacto' => $datos['reserva_contacto'] ?? null,
                'fecha_entrada' => $entrada,
                'fecha_salida' => $salida,
                'precio_noche' => $precioNoche,
                'comision' => (float) ($datos['reserva_comision'] ?? 0),
                'comision_liquidada' => $this->comisionLiquidadaDeDatos($datos),
                'observaciones' => 'Registrada desde el flujo de caja de Cobranza',
            ];
            $datos['vinculo_tipo'] = CobranzaMovimiento::VINCULO_RESERVA;
            $datos['vinculo_id'] = null;

            return $datos;
        }

        // Ingreso o gasto de una propiedad: la transacción de Patrimonial se crea al guardar.
        if ($tipo === 'pat_propiedad') {
            if (! Propiedad::query()->whereKey($datos['vinculo_id'] ?? 0)->exists()) {
                throw ValidationException::withMessages(['vinculo' => 'Elige la propiedad.']);
            }
            $grupo = $datos['tipo'] === CobranzaMovimiento::TIPO_INGRESO ? 'ingreso' : 'gasto';
            if (! in_array($datos['pat_categoria'] ?? '', PatTransaccion::categorias()[$grupo], true)) {
                throw ValidationException::withMessages(['pat_categoria' => 'Elige de qué es el '.($grupo === 'ingreso' ? 'ingreso' : 'gasto').' de la propiedad.']);
            }
            $datos['ambito'] = 'patrimonial';
            $datos['propiedad_id'] = (int) $datos['vinculo_id'];
            $datos['vinculo_tipo'] = CobranzaMovimiento::VINCULO_PAT_TRANSACCION;
            $datos['vinculo_id'] = null;

            return $datos;
        }

        if ($datos['tipo'] !== CobranzaMovimiento::TIPO_INGRESO) {
            throw ValidationException::withMessages(['vinculo' => 'Solo un ingreso abona una factura o paga una cuota.']);
        }

        if ($tipo === CobranzaFactura::VINCULO) {
            $factura = $this->facturas->resolver((string) ($datos['factura_sede'] ?? ''), (string) ($datos['factura_doc'] ?? ''));
            $saldo = $this->facturas->saldo($factura);
            if ($saldo <= 0.009) {
                throw ValidationException::withMessages(['vinculo' => 'Esa factura ya está saldada.']);
            }
            if ($datos['monto_usd'] - $saldo > 0.01) {
                throw ValidationException::withMessages(['monto_usd' => 'El abono supera lo que debe la factura ($'.number_format($saldo, 2).').']);
            }
            $datos['ambito'] = 'cobranza';
            $datos['vinculo_id'] = $factura->id;
            $datos['contraparte'] = ($datos['contraparte'] ?? null) ?: $factura->nombre_cliente;

            return $datos;
        }

        $existe = match ($tipo) {
            CobranzaMovimiento::VINCULO_CUOTA => ContratoCuota::query()->whereKey($datos['vinculo_id'] ?? 0)->exists(),
            CobranzaMovimiento::VINCULO_CONTRATO => Contrato::query()->vigente()->whereKey($datos['vinculo_id'] ?? 0)->where('total_a_pagar', '>', 0)->exists(),
            CobranzaMovimiento::VINCULO_ALQUILER => AlquilerPago::query()->whereKey($datos['vinculo_id'] ?? 0)->exists(),
            CobranzaMovimiento::VINCULO_RESERVA => Reserva::query()->whereKey($datos['vinculo_id'] ?? 0)->exists(),
            default => false,
        };
        if (! $existe) {
            throw ValidationException::withMessages(['vinculo' => 'No se encontró el contrato, la cuota, el alquiler o la reserva elegida.']);
        }
        $datos['ambito'] = in_array($tipo, [CobranzaMovimiento::VINCULO_CUOTA, CobranzaMovimiento::VINCULO_CONTRATO], true)
            ? 'contratos'
            : 'patrimonial';
        if (in_array($tipo, [CobranzaMovimiento::VINCULO_CUOTA, CobranzaMovimiento::VINCULO_CONTRATO], true)
            && (float) ($datos['abono_capital'] ?? 0) - $datos['monto_usd'] > 0.009) {
            throw ValidationException::withMessages(['abono_capital' => 'El abono a capital no puede ser mayor que el monto.']);
        }
        if ($tipo === CobranzaMovimiento::VINCULO_CONTRATO) {
            // Abono directo: todo el monto va a capital.
            $datos['abono_capital'] = round((float) $datos['monto_usd'], 2);
            $contrato = Contrato::query()->findOrFail($datos['vinculo_id']);
            $capital = (float) $contrato->getRawOriginal('total_a_pagar');
            if ($datos['monto_usd'] - $capital > 0.01) {
                throw ValidationException::withMessages([
                    'monto_usd' => 'El abono supera el capital pendiente ($'.number_format($capital, 2).').',
                ]);
            }
            $datos['contraparte'] = ($datos['contraparte'] ?? null) ?: $contrato->cliente;
        }

        return $datos;
    }

    /** El ingreso con vínculo baja la deuda en su apartado. */
    private function aplicarVinculo(CobranzaMovimiento $mov, array $datos, User $user): void
    {
        $tipo = $mov->vinculo_tipo;
        if (! $tipo) {
            return;
        }
        if ($tipo === CobranzaFactura::VINCULO) {
            $this->facturas->actualizarPagada(CobranzaFactura::query()->findOrFail($mov->vinculo_id));

            return;
        }
        if ($tipo === CobranzaMovimiento::VINCULO_PAT_TRANSACCION) {
            $fecha = $mov->fecha;
            $transaccion = PatTransaccion::query()->create([
                'propiedad_id' => $datos['propiedad_id'],
                'tipo' => $mov->esIngreso() ? 'ingreso' : 'gasto',
                'categoria' => $datos['pat_categoria'],
                'descripcion' => $mov->concepto,
                'monto' => $datos['pat_monto'] ?? $mov->monto_usd,
                'moneda' => 'usd',
                'fecha' => $fecha->toDateString(),
                'mes' => $fecha->month,
                'anio' => $fecha->year,
                'observaciones' => $datos['pat_observaciones'] ?? 'Desde el flujo de caja de Cobranza',
            ]);
            $mov->forceFill(['vinculo_id' => $transaccion->id])->saveQuietly();

            return;
        }
        if ($tipo === CobranzaMovimiento::VINCULO_RESERVA && ! empty($datos['reserva_nueva']) && ! $mov->vinculo_id) {
            $reserva = $this->pagos->crearReserva($datos['reserva_nueva']);
            $mov->forceFill(['vinculo_id' => $reserva->id])->saveQuietly();
        }
        if ($tipo === CobranzaMovimiento::VINCULO_PAGO_REPARTO) {
            $this->aplicarPagoReparto($mov, $datos, $user);

            return;
        }
        if ($tipo === CobranzaMovimiento::VINCULO_PAT_REPARTO) {
            $fecha = $mov->fecha;
            foreach ($datos['reparto_filas'] as $f) {
                PatTransaccion::query()->create([
                    'propiedad_id' => $f['propiedad_id'],
                    'tipo' => $mov->esIngreso() ? 'ingreso' : 'gasto',
                    'categoria' => $f['categoria'],
                    'descripcion' => $mov->concepto,
                    'monto' => $f['monto_usd'],
                    'moneda' => 'usd',
                    'fecha' => $fecha->toDateString(),
                    'mes' => $fecha->month,
                    'anio' => $fecha->year,
                    'observaciones' => $datos['pat_observaciones'] ?? 'Reparto desde el flujo de caja de Cobranza',
                    'cobranza_movimiento_id' => $mov->id,
                ]);
            }

            return;
        }

        $formaPago = $this->formaPagoDeCuenta($mov, $datos['forma_pago'] ?? null);
        $bancoDestino = $this->esConciliable($mov->banco, $mov->titular) ? trim($mov->banco.' - '.$mov->titular) : null;
        $comun = [
            'fecha_pago' => $mov->fecha->toDateString(),
            'forma_pago' => $formaPago,
            'tasa_cambio' => (float) $mov->tasa_cambio > 0 ? (float) $mov->tasa_cambio : null,
            'banco_destino' => $bancoDestino,
            'banco_origen' => null,
            'referencia' => $mov->referencia,
            'comentario' => 'Desde el flujo de caja de Cobranza: '.$mov->concepto,
        ];
        $usd = (float) $mov->monto_usd;

        match ($tipo) {
            CobranzaMovimiento::VINCULO_CUOTA => $this->pagos->pagarCuota(
                ContratoCuota::query()->findOrFail($mov->vinculo_id),
                $comun + [
                    'monto_pagado' => round($usd - (float) ($datos['abono_capital'] ?? 0), 2),
                    'abono_capital' => round((float) ($datos['abono_capital'] ?? 0), 2),
                ],
                $user->id
            ),
            CobranzaMovimiento::VINCULO_CONTRATO => $this->pagos->abonarCapitalContrato(
                Contrato::query()->findOrFail($mov->vinculo_id),
                $comun + ['abono_capital' => round((float) ($datos['abono_capital'] ?? $usd), 2)],
                $user->id
            ),
            CobranzaMovimiento::VINCULO_ALQUILER => $this->pagos->abonarAlquiler(
                AlquilerPago::query()->findOrFail($mov->vinculo_id),
                $usd,
                $comun,
                (float) ($datos['comision_monto'] ?? 0),
                $user->id,
                $this->comisionLiquidadaDeDatos($datos)
            ),
            CobranzaMovimiento::VINCULO_RESERVA => $this->pagos->pagarReserva(
                Reserva::query()->findOrFail($mov->vinculo_id),
                $comun + ['monto_pagado' => $usd],
                $user->id,
                $this->comisionLiquidadaDeDatos($datos)
            ),
            default => null,
        };
    }

    /** Deshace en Contratos/Patrimonial el efecto del pago al borrar el movimiento del flujo. */
    private function revertirVinculoModulo(CobranzaMovimiento $mov): void
    {
        $usd = round((float) $mov->monto_usd, 2);
        $fecha = $mov->fecha?->toDateString();

        if ($mov->vinculo_tipo === CobranzaMovimiento::VINCULO_ALQUILER) {
            if ($pago = AlquilerPago::query()->find($mov->vinculo_id)) {
                $this->pagos->revertirAlquiler($pago, $usd);
            }

            return;
        }
        if ($mov->vinculo_tipo === CobranzaMovimiento::VINCULO_RESERVA) {
            if ($reserva = Reserva::query()->find($mov->vinculo_id)) {
                $this->pagos->revertirReserva($reserva, $usd, $fecha);
            }

            return;
        }
        if ($mov->vinculo_tipo === CobranzaMovimiento::VINCULO_CUOTA) {
            if ($cuota = ContratoCuota::query()->find($mov->vinculo_id)) {
                $this->pagos->revertirCuota($cuota, $usd);
            }

            return;
        }
        if ($mov->vinculo_tipo === CobranzaMovimiento::VINCULO_CONTRATO) {
            if ($contrato = Contrato::query()->find($mov->vinculo_id)) {
                $this->pagos->revertirAbonoCapital($contrato, $usd, $fecha);
            }

            return;
        }
        if ($mov->vinculo_tipo === CobranzaMovimiento::VINCULO_PAGO_REPARTO) {
            $this->revertirPagoReparto($mov);
        }
    }

    /** Cambió el total de un gasto repartido: cada propiedad conserva su proporción; la última absorbe el redondeo. */
    private function reescalarReparto(CobranzaMovimiento $mov): void
    {
        $partes = PatTransaccion::query()->where('cobranza_movimiento_id', $mov->id)->orderBy('id')->get();
        $total = round((float) $partes->sum('monto'), 2);
        $nuevo = round((float) $mov->monto_usd, 2);
        $acumulado = 0.0;
        foreach ($partes->values() as $i => $p) {
            $monto = $i === $partes->count() - 1
                ? round($nuevo - $acumulado, 2)
                : round($total > 0 ? (float) $p->monto * $nuevo / $total : $nuevo / $partes->count(), 2);
            $acumulado += $monto;
            $p->update([
                'monto' => $monto,
                'descripcion' => $mov->concepto,
                'fecha' => $mov->fecha->toDateString(),
                'mes' => $mov->fecha->month,
                'anio' => $mov->fecha->year,
            ]);
        }
    }

    private function formaPagoDeCuenta(CobranzaMovimiento $mov, ?string $elegida): string
    {
        if ($elegida) {
            return strtoupper($elegida);
        }
        if (CobranzaMovimiento::esBancoCruce($mov->banco)) {
            return 'CRUCE';
        }
        if (CobranzaMovimiento::esEfectivo($mov->banco)) {
            return 'EFECTIVO';
        }
        if (mb_strtoupper((string) $mov->banco, 'UTF-8') === CobranzaMovimiento::CUENTA_DESCUENTO_DIVISAS) {
            return 'DESCUENTO_DIVISAS';
        }
        if (mb_strtoupper((string) $mov->banco, 'UTF-8') === CobranzaMovimiento::CUENTA_DESCUENTO_NOMINA) {
            return 'DESCUENTO_NOMINA';
        }

        return (float) $mov->monto_bs > 0 ? 'TRANSFERENCIA_BCV' : 'TRANSFERENCIA_DIVISAS';
    }

    /**
     * Cuenta del flujo para un pago hecho en Contratos o Patrimonial.
     *
     * @return array{0: string, 1: ?string, 2: ?string}
     */
    private function cuentaDeModulo(?string $formaPago, ?string $bancoDestino): array
    {
        $formaPago = strtoupper(trim((string) $formaPago));
        if ($formaPago === 'CRUCE') {
            return [CobranzaMovimiento::BANCO_CRUCE_POR_DEFECTO, 'COBRANZA', FinanzasCatalogo::CATEGORIA_CRUCE];
        }
        if ($formaPago === 'EFECTIVO') {
            // Módulos no distinguen aún: por defecto divisa (cobros en $); Bs se elige en el flujo.
            return [CobranzaMovimiento::CUENTA_EFECTIVO_DIVISA, 'COBRANZA', CobranzaMovimiento::GRUPO_SIN_BANCO];
        }
        if ($formaPago === 'DESCUENTO_DIVISAS') {
            return [CobranzaMovimiento::CUENTA_DESCUENTO_DIVISAS, 'COBRANZA', CobranzaMovimiento::GRUPO_SIN_BANCO];
        }
        if ($formaPago === 'DESCUENTO_NOMINA') {
            return [CobranzaMovimiento::CUENTA_DESCUENTO_NOMINA, 'COBRANZA', CobranzaMovimiento::GRUPO_SIN_BANCO];
        }
        $bancoDestino = trim((string) $bancoDestino);
        if ($bancoDestino !== '' && str_contains($bancoDestino, ' - ')) {
            [$banco, $titular] = array_map('trim', explode(' - ', $bancoDestino, 2));
            foreach (FinanzasCatalogo::combinarCuentas(FinanzasController::cuentasBase()) as $c) {
                if (FinanzasCatalogo::clave($c['banco'], $c['titular']) === FinanzasCatalogo::clave($banco, $titular)) {
                    return [$c['banco'], $c['titular'], $c['categoria']];
                }
            }

            return [$banco, $titular, null];
        }

        return [CobranzaMovimiento::CUENTA_POR_IDENTIFICAR, 'COBRANZA', CobranzaMovimiento::GRUPO_SIN_BANCO];
    }

    /**
     * @param  array<string, mixed>  $datos
     */
    private function crear(array $datos, ?User $user): CobranzaMovimiento
    {
        $mov = CobranzaMovimiento::query()->create($this->camposMovimiento($datos) + [
            'cruce_id' => $datos['cruce_id'] ?? null,
            'vinculo_tipo' => $datos['vinculo_tipo'] ?? null,
            'vinculo_id' => $datos['vinculo_id'] ?? null,
            'user_id' => $user?->id,
        ] + (Schema::hasColumn('cobranza_movimientos', 'grupo_id')
            ? ['grupo_id' => $datos['grupo_id'] ?? null]
            : []));
        $this->sincronizarEspejo($mov);
        $this->sincronizarCajaTesoreria($mov);

        return $mov->fresh();
    }

    /**
     * @param  array<string, mixed>  $datos
     * @return array<string, mixed>
     */
    private function camposMovimiento(array $datos): array
    {
        return [
            'fecha' => $datos['fecha'],
            'tipo' => $datos['tipo'],
            'ambito' => $datos['ambito'],
            'banco' => $datos['banco'],
            'titular' => $datos['titular'],
            'categoria_cuenta' => $datos['categoria_cuenta'] ?? null,
            'monto_usd' => $datos['monto_usd'],
            'tasa_cambio' => $datos['tasa_cambio'] ?? 0,
            'monto_bs' => $datos['monto_bs'],
            'referencia' => $datos['referencia'] ?? null,
            'concepto' => $datos['concepto'],
            'contraparte' => $datos['contraparte'] ?? null,
            'observaciones' => $datos['observaciones'] ?? null,
        ] + (! empty($datos['forma_pago']) && Schema::hasColumn('cobranza_movimientos', 'forma_pago')
            ? ['forma_pago' => strtoupper((string) $datos['forma_pago'])]
            : [])
          + (array_key_exists('tipo_gasto', $datos) && Schema::hasColumn('cobranza_movimientos', 'tipo_gasto')
            ? ['tipo_gasto' => trim((string) $datos['tipo_gasto']) ?: null]
            : []);
    }

    /**
     * Montos como en Finanzas: con la tasa, el que falte (Bs o divisas) se calcula del otro.
     *
     * @param  array<string, mixed>  $datos
     * @return array<string, mixed>
     */
    private function normalizar(array $datos): array
    {
        $usd = round((float) ($datos['monto_usd'] ?? 0), 2);
        $bs = round((float) ($datos['monto_bs'] ?? 0), 2);
        $tasa = round((float) ($datos['tasa_cambio'] ?? 0), 4);
        $intl = FinanzasCatalogo::esBancaInternacional($datos['categoria_cuenta'] ?? null);
        $efectivoDivisa = CobranzaMovimiento::esEfectivoDivisa($datos['banco'] ?? null);
        if (($intl || $efectivoDivisa) && $usd > 0) {
            // Divisas / efectivo divisa: solo $, sin tasa ni Bs.
            $bs = 0.0;
            $tasa = 0.0;
        } elseif (CobranzaMovimiento::esEfectivoBs($datos['banco'] ?? null) && $bs > 0 && $usd <= 0 && $tasa > 0) {
            $usd = round($bs / $tasa, 2);
        } elseif ($usd <= 0 && $bs > 0 && $tasa > 0) {
            $usd = round($bs / $tasa, 2);
        } elseif ($bs <= 0 && $usd > 0 && $tasa > 0) {
            $bs = round($usd * $tasa, 2);
        }
        if ($usd <= 0 && $bs <= 0) {
            throw ValidationException::withMessages(['monto_bs' => 'Indica el monto en Bs o en divisas.']);
        }

        $datos['monto_usd'] = $usd;
        $datos['monto_bs'] = $bs;
        $datos['tasa_cambio'] = $tasa;
        $datos['banco'] = trim((string) $datos['banco']);
        $datos['titular'] = trim((string) ($datos['titular'] ?? '')) ?: null;
        $datos['concepto'] = trim((string) $datos['concepto']);
        $datos['ambito'] = array_key_exists((string) ($datos['ambito'] ?? ''), CobranzaMovimiento::AMBITOS) ? $datos['ambito'] : 'cobranza';

        return $datos;
    }

    /**
     * Reaplica en Tesorería todos los movimientos de Cobranza en efectivo (ingresos y egresos).
     * Idempotente: actualiza saldos si el movimiento de caja ya existía.
     */
    public function resincronizarEfectivoTesoreria(): int
    {
        if (! Schema::hasTable('tesoreria_caja_movimientos') || ! Schema::hasTable('tesoreria_cajas')) {
            return 0;
        }

        $n = 0;
        CobranzaMovimiento::query()
            ->whereIn('banco', [
                CobranzaMovimiento::CUENTA_EFECTIVO_DIVISA,
                CobranzaMovimiento::CUENTA_EFECTIVO_BS,
                CobranzaMovimiento::CUENTA_EFECTIVO_LEGACY,
            ])
            ->orderBy('id')
            ->each(function (CobranzaMovimiento $mov) use (&$n) {
                DB::transaction(function () use ($mov) {
                    $this->sincronizarCajaTesoreria($mov);
                });
                $n++;
            });

        return $n;
    }

    /**
     * Ingreso o egreso en EFECTIVO (DIVISA / BS) de Cobranza → se refleja en Caja de Tesorería.
     */
    private function sincronizarCajaTesoreria(CobranzaMovimiento $mov): void
    {
        if (! Schema::hasTable('tesoreria_caja_movimientos') || ! Schema::hasTable('tesoreria_cajas')) {
            return;
        }

        if (! CobranzaMovimiento::esEfectivo($mov->banco)) {
            $this->borrarCajaTesoreria($mov);

            return;
        }

        $montoBs = round((float) $mov->monto_bs, 2);
        $montoUsd = round((float) $mov->monto_usd, 2);
        if (CobranzaMovimiento::esEfectivoBs($mov->banco) || (! CobranzaMovimiento::esEfectivoDivisa($mov->banco) && $montoBs >= 0.01)) {
            if ($montoBs < 0.01) {
                $this->borrarCajaTesoreria($mov);

                return;
            }
            $codigoCaja = TesoreriaCaja::CODIGO_BS;
            $monto = $montoBs;
            $monedaDivisa = null;
        } elseif ($montoUsd >= 0.01) {
            $codigoCaja = TesoreriaCaja::CODIGO_USD;
            $monto = $montoUsd;
            $monedaDivisa = TesoreriaCajaMovimiento::DIVISA_USD;
        } else {
            $this->borrarCajaTesoreria($mov);

            return;
        }

        $esIngreso = $mov->esIngreso();
        $tipoCaja = $esIngreso ? TesoreriaCajaMovimiento::INGRESO : TesoreriaCajaMovimiento::EGRESO;
        $categoria = TesoreriaCajaMovimiento::categoriaDesdeTipo($tipoCaja);

        $this->asegurarCajasTesoreria();
        $caja = TesoreriaCaja::query()->where('codigo', $codigoCaja)->lockForUpdate()->firstOrFail();
        $ref = $this->refCajaTesoreria($mov);
        $sede = $this->sedeDeMovimiento($mov);
        $concepto = mb_substr('Cobranza · '.$mov->nombreAmbito().' · '.$mov->concepto, 0, 255);
        $payload = [
            'caja_id' => $caja->id,
            'tipo' => $tipoCaja,
            'categoria' => $categoria,
            'fecha' => $mov->fecha->toDateString(),
            'monto' => $monto,
            'moneda_divisa' => $monedaDivisa,
            'concepto' => $concepto,
            'sede' => $sede,
            'user_id' => $mov->user_id,
        ];
        if (Schema::hasColumn('tesoreria_caja_movimientos', 'tipo_gasto') && ! $esIngreso) {
            $payload['tipo_gasto'] = $mov->tipo_gasto ?: null;
        }
        if (Schema::hasColumn('tesoreria_caja_movimientos', 'beneficiario') && ! $esIngreso) {
            $payload['beneficiario'] = $mov->contraparte ?: null;
        }
        // Cobranza no mueve saldo hasta que Tesorería valide recepción/entrega.
        if (Schema::hasColumn('tesoreria_caja_movimientos', 'validado_at')) {
            $payload['validado_at'] = null;
            $payload['validado_por'] = null;
        }

        $existente = TesoreriaCajaMovimiento::query()
            ->where('origen', TesoreriaCajaMovimiento::ORIGEN_COBRANZA)
            ->where('referencia', $ref)
            ->lockForUpdate()
            ->first();

        if ($existente) {
            // Ya validado dentro de un día cerrado de la caja: solo se admite si no cambia nada que mueva el saldo.
            if ($existente->validado_at !== null && $caja->diaCerrado($existente->fecha)) {
                $igual = (int) $existente->caja_id === (int) $caja->id
                    && $existente->tipo === $tipoCaja
                    && abs((float) $existente->monto - $monto) < 0.005;
                if ($igual) {
                    return;
                }
                $this->rechazarPorCajaCerrada($caja);
            }

            // Si ya estaba validado, se deshace el saldo y vuelve a pendiente.
            $this->revertirSaldoCajaPorMovimiento($existente);
            $existente->update($payload);

            return;
        }

        TesoreriaCajaMovimiento::query()->create($payload + [
            'origen' => TesoreriaCajaMovimiento::ORIGEN_COBRANZA,
            'referencia' => $ref,
        ]);
    }

    private function sedeDeMovimiento(CobranzaMovimiento $mov): ?string
    {
        if ($mov->vinculo_tipo === CobranzaFactura::VINCULO && $mov->vinculo_id) {
            $factura = CobranzaFactura::query()->find($mov->vinculo_id);
            $sede = trim((string) ($factura?->sede ?? $factura?->sede_nombre ?? ''));
            if ($sede !== '') {
                return mb_strtoupper($sede, 'UTF-8');
            }
        }
        if ($mov->vinculo_tipo === CobranzaMovimiento::VINCULO_PAGO_REPARTO && Schema::hasTable('cobranza_movimiento_aplicaciones')) {
            $fid = CobranzaMovimientoAplicacion::query()->where('movimiento_id', $mov->id)->where('tipo', 'factura')->value('destino_id');
            if ($fid && ($factura = CobranzaFactura::query()->find($fid))) {
                $sede = trim((string) ($factura->sede_nombre ?? ''));
                if ($sede !== '') {
                    return mb_strtoupper($sede, 'UTF-8');
                }
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $datos
     * @return array<string, mixed>
     */
    private function prepararPagoReparto(array $datos): array
    {
        if ($datos['tipo'] !== CobranzaMovimiento::TIPO_INGRESO) {
            throw ValidationException::withMessages(['vinculo' => 'El reparto de un pago se registra desde un ingreso.']);
        }
        if (! Schema::hasTable('cobranza_movimiento_aplicaciones')) {
            throw ValidationException::withMessages(['vinculo' => 'Falta la tabla de aplicaciones del pago. Corre las migraciones.']);
        }

        $filas = [];
        $vistos = [];
        foreach ((array) ($datos['aplicaciones'] ?? []) as $i => $f) {
            $monto = round((float) ($f['monto_usd'] ?? 0), 2);
            $tipo = (string) ($f['tipo'] ?? '');
            if ($monto <= 0 && $tipo === '') {
                continue;
            }
            if ($monto <= 0) {
                throw ValidationException::withMessages(['aplicaciones' => 'Indica el monto de la línea '.($i + 1).'.']);
            }
            if ($tipo === 'factura') {
                $factura = $this->facturas->resolver((string) ($f['sede'] ?? ''), (string) ($f['doc'] ?? ''));
                $clave = 'factura:'.$factura->id;
                if (isset($vistos[$clave])) {
                    throw ValidationException::withMessages(['aplicaciones' => 'La factura '.$factura->etiqueta().' está repetida.']);
                }
                $saldo = $this->facturas->saldo($factura);
                if ($saldo <= 0.009) {
                    throw ValidationException::withMessages(['aplicaciones' => 'La factura '.$factura->etiqueta().' ya está saldada.']);
                }
                if ($monto - $saldo > 0.01) {
                    throw ValidationException::withMessages(['aplicaciones' => 'El abono a '.$factura->etiqueta().' supera lo que debe ($'.number_format($saldo, 2).').']);
                }
                $vistos[$clave] = true;
                $filas[] = ['tipo' => 'factura', 'destino_id' => $factura->id, 'modo' => 'abono', 'monto_usd' => $monto, 'cliente' => $factura->nombre_cliente];
            } elseif ($tipo === 'contrato') {
                $contrato = Contrato::query()->vigente()->whereKey((int) ($f['contrato_id'] ?? 0))->first();
                if (! $contrato) {
                    throw ValidationException::withMessages(['aplicaciones' => 'No se encontró el contrato de la línea '.($i + 1).'.']);
                }
                $clave = 'contrato:'.$contrato->id;
                if (isset($vistos[$clave])) {
                    throw ValidationException::withMessages(['aplicaciones' => 'El contrato '.$contrato->numero_contrato.' está repetido.']);
                }
                $modoPedido = (string) ($f['modo'] ?? 'abono');
                $modo = in_array($modoPedido, ['completo', 'cuotas', 'capital'], true) ? $modoPedido : 'abono';
                $cuotaIds = array_values(array_unique(array_map('intval', (array) ($f['cuota_ids'] ?? []))));
                $abonoCapital = round((float) ($f['abono_capital'] ?? 0), 2);
                $tope = $this->saldoCompletoContrato($contrato);
                $capital = round((float) $contrato->getRawOriginal('total_a_pagar'), 2);
                if ($modo === 'capital') {
                    $cuotaIds = [];
                    $abonoCapital = $monto;
                    $tope = $capital;
                }
                if ($modo === 'cuotas') {
                    if ($cuotaIds === []) {
                        throw ValidationException::withMessages(['aplicaciones' => 'Marca al menos una cuota del contrato '.$contrato->numero_contrato.'.']);
                    }
                    $saldoCuotas = $this->saldoCuotasSeleccionadas($contrato, $cuotaIds);
                    $interes0 = (float) $contrato->getRawOriginal('interes_porcentaje') == 0.0;
                    $maxCapital = $interes0 ? max(0, round($capital - $saldoCuotas, 2)) : $capital;
                    $resto = round($monto - $saldoCuotas, 2);
                    if ($resto > 0.009) {
                        $abonoCapital = $resto;
                    } elseif ($abonoCapital > 0.009 && abs($monto - round($saldoCuotas + $abonoCapital, 2)) <= 0.01) {
                        $abonoCapital = round($abonoCapital, 2);
                    } else {
                        $abonoCapital = 0;
                    }
                    if ($abonoCapital - $maxCapital > 0.01) {
                        throw ValidationException::withMessages(['aplicaciones' => 'El resto del pago supera el capital pendiente del contrato '.$contrato->numero_contrato.' ($'.number_format($maxCapital, 2).').']);
                    }
                    $tope = round($saldoCuotas + $maxCapital, 2);
                } else {
                    $abonoCapital = $modo === 'capital' ? $monto : 0;
                }
                if ($monto - $tope > 0.01) {
                    throw ValidationException::withMessages(['aplicaciones' => 'El monto del contrato '.$contrato->numero_contrato.' supera lo pendiente ($'.number_format($tope, 2).').']);
                }
                if ($modo === 'completo' && abs($monto - $tope) > 0.01) {
                    throw ValidationException::withMessages(['aplicaciones' => 'Para pagar completo el contrato '.$contrato->numero_contrato.' el monto debe ser $'.number_format($tope, 2).'.']);
                }
                if ($modo === 'capital' && $monto - $capital > 0.01) {
                    throw ValidationException::withMessages(['aplicaciones' => 'El abono a capital del contrato '.$contrato->numero_contrato.' supera el capital pendiente ($'.number_format($capital, 2).').']);
                }
                $vistos[$clave] = true;
                $filas[] = [
                    'tipo' => 'contrato',
                    'destino_id' => $contrato->id,
                    'modo' => $modo,
                    'monto_usd' => $monto,
                    'cuota_ids' => $modo === 'cuotas' ? $cuotaIds : [],
                    'abono_capital' => $abonoCapital,
                    'cliente' => $contrato->cliente,
                ];
            } else {
                throw ValidationException::withMessages(['aplicaciones' => 'La línea '.($i + 1).' no indica factura ni contrato.']);
            }
        }
        if ($filas === []) {
            throw ValidationException::withMessages(['aplicaciones' => 'Agrega al menos una factura o un contrato al pago.']);
        }
        $suma = round(array_sum(array_column($filas, 'monto_usd')), 2);
        if (abs($suma - (float) $datos['monto_usd']) >= 0.01) {
            throw ValidationException::withMessages([
                'aplicaciones' => 'Lo aplicado suma $'.number_format($suma, 2).' y el pago es $'.number_format((float) $datos['monto_usd'], 2).': tienen que ser iguales.',
            ]);
        }

        $tipos = array_unique(array_column($filas, 'tipo'));
        if (count($tipos) === 1) {
            $datos['ambito'] = $tipos[0] === 'factura' ? 'cobranza' : 'contratos';
        } elseif (! in_array((string) ($datos['ambito'] ?? ''), ['cobranza', 'contratos'], true)) {
            $datos['ambito'] = 'cobranza';
        }
        $datos['pago_filas'] = $filas;
        $datos['vinculo_id'] = null;
        $datos['contraparte'] = ($datos['contraparte'] ?? null) ?: ($filas[0]['cliente'] ?? null);

        return $datos;
    }

    /** @param  array<string, mixed>  $datos */
    private function aplicarPagoReparto(CobranzaMovimiento $mov, array $datos, User $user): void
    {
        $formaPago = $this->formaPagoDeCuenta($mov, $datos['forma_pago'] ?? null);
        $bancoDestino = $this->esConciliable($mov->banco, $mov->titular) ? trim($mov->banco.' - '.$mov->titular) : null;
        $comun = [
            'fecha_pago' => $mov->fecha->toDateString(),
            'forma_pago' => $formaPago,
            'tasa_cambio' => (float) $mov->tasa_cambio > 0 ? (float) $mov->tasa_cambio : null,
            'banco_destino' => $bancoDestino,
            'banco_origen' => null,
            'referencia' => $mov->referencia,
            'comentario' => 'Desde el flujo de caja de Cobranza: '.$mov->concepto,
        ];

        foreach ($datos['pago_filas'] as $f) {
            $detalle = null;
            if ($f['tipo'] === 'contrato') {
                $contratoPago = Contrato::query()->findOrFail($f['destino_id']);
                $detalle = match ((string) ($f['modo'] ?? '')) {
                    'cuotas' => $this->aplicarCuotasSeleccionadas(
                        $contratoPago,
                        (array) ($f['cuota_ids'] ?? []),
                        (float) $f['monto_usd'],
                        $comun,
                        $user,
                        (float) ($f['abono_capital'] ?? 0),
                    ),
                    'capital' => $this->aplicarSoloCapital($contratoPago, (float) $f['monto_usd'], $comun, $user),
                    default => $this->aplicarMontoAContrato($contratoPago, (float) $f['monto_usd'], $comun, $user),
                };
            }
            CobranzaMovimientoAplicacion::query()->create([
                'movimiento_id' => $mov->id,
                'tipo' => $f['tipo'],
                'destino_id' => $f['destino_id'],
                'modo' => $f['modo'],
                'monto_usd' => $f['monto_usd'],
                'detalle' => $detalle,
            ]);
            if ($f['tipo'] === 'factura') {
                $this->facturas->actualizarPagada(CobranzaFactura::query()->findOrFail($f['destino_id']));
            }
        }
    }

    private function revertirPagoReparto(CobranzaMovimiento $mov): void
    {
        if (! Schema::hasTable('cobranza_movimiento_aplicaciones')) {
            return;
        }
        $partes = CobranzaMovimientoAplicacion::query()->where('movimiento_id', $mov->id)->orderByDesc('id')->get();
        foreach ($partes as $p) {
            if ($p->tipo !== 'contrato') {
                continue;
            }
            $pasos = array_reverse((array) ($p->detalle ?? []));
            foreach ($pasos as $paso) {
                if (($paso['tipo'] ?? '') === 'cuota') {
                    if ($cuota = ContratoCuota::query()->find($paso['id'] ?? 0)) {
                        $this->pagos->revertirCuota($cuota, (float) ($paso['monto'] ?? 0));
                    }
                } elseif (($paso['tipo'] ?? '') === 'capital') {
                    if ($contrato = Contrato::query()->find($p->destino_id)) {
                        $this->pagos->revertirAbonoCapital(
                            $contrato,
                            (float) ($paso['monto'] ?? 0),
                            $mov->fecha?->toDateString(),
                            isset($paso['id']) ? (int) $paso['id'] : null,
                        );
                    }
                }
            }
        }
        CobranzaMovimientoAplicacion::query()->where('movimiento_id', $mov->id)->delete();
    }

    /**
     * Aplica un monto al contrato: cuotas abiertas de la más vieja a la más nueva, y el resto a capital.
     *
     * @param  array<string, mixed>  $comun
     * @return list<array{tipo: string, id?: int, monto: float}>
     */
    private function aplicarMontoAContrato(Contrato $contrato, float $monto, array $comun, User $user): array
    {
        $queda = round($monto, 2);
        $pasos = [];
        $cuotas = $contrato->cuotas()
            ->whereIn('estatus', ['pendiente', 'parcial', 'vencido'])
            ->orderBy('fecha_vencimiento')
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        foreach ($cuotas as $cuota) {
            if ($queda <= 0.009) {
                break;
            }
            $debe = round((float) $cuota->saldo > 0 ? (float) $cuota->saldo : max(0, (float) $cuota->monto - (float) $cuota->monto_pagado), 2);
            $pago = round(min($queda, $debe), 2);
            if ($pago <= 0) {
                continue;
            }
            $this->pagos->pagarCuota($cuota, $comun + ['monto_pagado' => $pago, 'abono_capital' => 0], $user->id);
            $pasos[] = ['tipo' => 'cuota', 'id' => (int) $cuota->id, 'monto' => $pago];
            $queda = round($queda - $pago, 2);
            $contrato->refresh();
        }

        if ($queda > 0.009) {
            $capital = round((float) $contrato->fresh()->getRawOriginal('total_a_pagar'), 2);
            $abono = round(min($queda, $capital), 2);
            if ($abono > 0.009) {
                $cuotaCapital = $this->pagos->abonarCapitalContrato($contrato->fresh(), $comun + ['abono_capital' => $abono], $user->id);
                $pasos[] = ['tipo' => 'capital', 'id' => $cuotaCapital, 'monto' => $abono];
                $queda = round($queda - $abono, 2);
            }
        }
        if ($queda > 0.01) {
            throw ValidationException::withMessages([
                'aplicaciones' => 'El monto supera lo pendiente del contrato '.$contrato->numero_contrato.'.',
            ]);
        }

        return $pasos;
    }

    private function saldoCompletoContrato(Contrato $contrato): float
    {
        $cuotas = $contrato->cuotas()->whereIn('estatus', ['pendiente', 'parcial', 'vencido'])->get();

        return app(CobranzaVinculos::class)->saldoCompleto($contrato, $cuotas);
    }

    /** @param  list<int>  $cuotaIds */
    private function saldoCuotasSeleccionadas(Contrato $contrato, array $cuotaIds): float
    {
        $cuotas = $this->cuotasDelContrato($contrato, $cuotaIds);

        return round($cuotas->sum(fn (ContratoCuota $q) => $this->debeCuota($q)), 2);
    }

    /**
     * @param  list<int>  $cuotaIds
     * @return \Illuminate\Support\Collection<int, ContratoCuota>
     */
    private function cuotasDelContrato(Contrato $contrato, array $cuotaIds)
    {
        $ids = array_values(array_unique(array_map('intval', $cuotaIds)));
        $cuotas = $contrato->cuotas()
            ->whereIn('id', $ids)
            ->whereIn('estatus', ['pendiente', 'parcial', 'vencido'])
            ->orderBy('fecha_vencimiento')
            ->orderBy('id')
            ->lockForUpdate()
            ->get();
        if ($cuotas->count() !== count($ids)) {
            throw ValidationException::withMessages([
                'aplicaciones' => 'Alguna cuota marcada no pertenece al contrato '.$contrato->numero_contrato.' o ya está pagada.',
            ]);
        }

        return $cuotas;
    }

    private function debeCuota(ContratoCuota $cuota): float
    {
        return round((float) $cuota->saldo > 0 ? (float) $cuota->saldo : max(0, (float) $cuota->monto - (float) $cuota->monto_pagado), 2);
    }

    /**
     * Aplica el monto solo a las cuotas marcadas, de la más vieja a la más nueva.
     *
     * @param  list<int>  $cuotaIds
     * @param  array<string, mixed>  $comun
     * @return list<array{tipo: string, id?: int, monto: float}>
     */
    private function aplicarCuotasSeleccionadas(Contrato $contrato, array $cuotaIds, float $monto, array $comun, User $user, float $abonoCapital = 0): array
    {
        $queda = round($monto, 2);
        $pasos = [];
        foreach ($this->cuotasDelContrato($contrato, $cuotaIds) as $cuota) {
            if ($queda <= 0.009) {
                break;
            }
            $pago = round(min($queda, $this->debeCuota($cuota)), 2);
            if ($pago <= 0) {
                continue;
            }
            $this->pagos->pagarCuota($cuota, $comun + ['monto_pagado' => $pago, 'abono_capital' => 0], $user->id);
            $pasos[] = ['tipo' => 'cuota', 'id' => (int) $cuota->id, 'monto' => $pago];
            $queda = round($queda - $pago, 2);
        }
        $abonoCapital = round($abonoCapital, 2);
        if ($queda > 0.009) {
            $capital = round((float) $contrato->fresh()->getRawOriginal('total_a_pagar'), 2);
            $abono = round(min($queda, $abonoCapital > 0.009 ? $abonoCapital : $queda, $capital), 2);
            if ($abono > 0.009) {
                $pasos = array_merge($pasos, $this->aplicarSoloCapital($contrato->fresh(), $abono, $comun, $user));
                $queda = round($queda - $abono, 2);
            }
        }
        if ($queda > 0.01) {
            throw ValidationException::withMessages([
                'aplicaciones' => 'El monto supera lo que deben las cuotas marcadas y el capital del contrato '.$contrato->numero_contrato.'.',
            ]);
        }

        return $pasos;
    }

    /**
     * @param  array<string, mixed>  $comun
     * @return list<array{tipo: string, monto: float}>
     */
    private function aplicarSoloCapital(Contrato $contrato, float $monto, array $comun, User $user): array
    {
        $monto = round($monto, 2);
        if ($monto <= 0.009) {
            return [];
        }
        $contrato = Contrato::query()->whereKey($contrato->id)->lockForUpdate()->firstOrFail();
        $cuotaId = $this->pagos->abonarCapitalContrato($contrato, $comun + ['abono_capital' => $monto], $user->id);

        return [['tipo' => 'capital', 'id' => $cuotaId, 'monto' => $monto]];
    }

    private function borrarCajaTesoreria(CobranzaMovimiento $mov): void
    {
        if (! Schema::hasTable('tesoreria_caja_movimientos')) {
            return;
        }

        $existente = TesoreriaCajaMovimiento::query()
            ->where('origen', TesoreriaCajaMovimiento::ORIGEN_COBRANZA)
            ->where('referencia', $this->refCajaTesoreria($mov))
            ->lockForUpdate()
            ->first();
        if (! $existente) {
            return;
        }

        if ($existente->validado_at !== null) {
            $caja = TesoreriaCaja::query()->find($existente->caja_id);
            if ($caja && $caja->diaCerrado($existente->fecha)) {
                $this->rechazarPorCajaCerrada($caja);
            }
        }

        $this->revertirSaldoCajaPorMovimiento($existente);
        $existente->delete();
    }

    private function rechazarPorCajaCerrada(TesoreriaCaja $caja): never
    {
        throw ValidationException::withMessages([
            'monto_usd' => 'Ese cobro en efectivo ya entró a la Caja Principal en un día cerrado (hasta el '
                .\Carbon\Carbon::parse((string) $caja->fechaCerradaHasta())->format('d/m/Y')
                .'). Para cambiarlo, Tesorería debe reabrir el cierre de caja con el código de la gerente.',
        ]);
    }

    /**
     * Deshace el efecto en saldo solo si Tesorería ya lo había validado
     * (ingreso restaba al borrar; egreso sumaba).
     */
    private function revertirSaldoCajaPorMovimiento(TesoreriaCajaMovimiento $mov): void
    {
        if (Schema::hasColumn('tesoreria_caja_movimientos', 'validado_at') && $mov->validado_at === null) {
            return;
        }
        $caja = TesoreriaCaja::query()->lockForUpdate()->find($mov->caja_id);
        if (! $caja) {
            return;
        }
        $signo = $mov->esIngreso() ? -1 : 1;
        $caja->update([
            'saldo' => round((float) $caja->saldo + ($signo * (float) $mov->monto), 2),
        ]);
    }

    private function refCajaTesoreria(CobranzaMovimiento $mov): string
    {
        return 'COBRANZA:'.$mov->id;
    }

    private function asegurarCajasTesoreria(): void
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

    /**
     * Banco real → copia en flujo_cajas para conciliar.
     * Egresos: visibles en el flujo de Finanzas. Ingresos: ocultos (solo conciliación).
     * Cruce, efectivo o cuenta por identificar: sin copia.
     */
    private function sincronizarEspejo(CobranzaMovimiento $mov): void
    {
        if (! Schema::hasColumn('flujo_cajas', 'origen')) {
            return;
        }
        if (! $this->esConciliable($mov->banco, $mov->titular)) {
            $this->borrarEspejo($mov);

            return;
        }

        if ($this->catalogo === null) {
            $this->catalogo = [];
            foreach (FinanzasCatalogo::combinarCuentas(FinanzasController::cuentasBase()) as $c) {
                $this->catalogo[FinanzasCatalogo::clave($c['banco'], $c['titular'])] = $c['categoria'];
            }
        }
        $categoriaCuenta = trim((string) ($mov->categoria_cuenta ?? ''));
        if ($categoriaCuenta === '') {
            $categoriaCuenta = (string) ($this->catalogo[FinanzasCatalogo::clave($mov->banco, $mov->titular)] ?? '');
        }
        $intl = FinanzasCatalogo::esCuentaInternacional(
            $categoriaCuenta,
            $mov->banco,
            $mov->titular,
            FinanzasController::cuentasBase()
        );
        $categoriaEgreso = $mov->esIngreso()
            ? 'ingresos'
            : ($intl ? 'egreso_divisas' : 'egreso_realizado');

        $datos = [
            'fecha' => $mov->fecha->toDateString(),
            'tipo' => $mov->tipo,
            'categoria_egreso' => $categoriaEgreso,
            'banco' => $mov->banco,
            'titular' => $mov->titular,
            'categoria_cuenta' => $categoriaCuenta !== '' ? $categoriaCuenta : $mov->categoria_cuenta,
            'titular_receptor' => $mov->contraparte,
            'referencia' => $mov->referencia,
            'monto_usd' => $mov->monto_usd,
            'tasa_cambio' => $intl ? 0 : $mov->tasa_cambio,
            'diferencial_cambiario' => 0,
            'monto_bs' => $intl ? 0 : $mov->monto_bs,
            'comision' => 0,
            'motivo' => mb_substr('Cobranza · '.$mov->nombreAmbito().' · '.$mov->concepto, 0, 255),
            // Egreso con banco real: se ve en Finanzas (internacional → egreso en divisas).
            // Ingreso: sigue oculto para no mezclar cobros en el flujo diario de Finanzas.
            'oculto' => $mov->esIngreso(),
            'origen' => FlujoCaja::ORIGEN_COBRANZA,
        ];
        if (Schema::hasColumn('flujo_cajas', 'tipo_gasto')) {
            $datos['tipo_gasto'] = $mov->esIngreso() ? null : ($mov->tipo_gasto ?? null);
        }

        $espejo = $mov->flujo_caja_id ? FlujoCaja::query()->find($mov->flujo_caja_id) : null;
        if ($espejo) {
            $espejo->update($datos);

            return;
        }
        $espejo = FlujoCaja::query()->create($datos);
        $espejo->forceFill(['es_conciliado' => false])->save();
        $mov->forceFill(['flujo_caja_id' => $espejo->id])->saveQuietly();
    }

    private function borrarEspejo(CobranzaMovimiento $mov): void
    {
        if (! $mov->flujo_caja_id) {
            return;
        }
        ConciliacionLinea::query()
            ->where('flujo_caja_id', $mov->flujo_caja_id)
            ->update(['flujo_caja_id' => null, 'estado' => 'pendiente']);
        FlujoCaja::query()->whereKey($mov->flujo_caja_id)->where('origen', FlujoCaja::ORIGEN_COBRANZA)->delete();
        $mov->forceFill(['flujo_caja_id' => null])->saveQuietly();
    }

    private function claveCuenta(?string $banco, ?string $titular): string
    {
        return mb_strtoupper(trim((string) $banco).'|'.trim((string) $titular), 'UTF-8');
    }
}
