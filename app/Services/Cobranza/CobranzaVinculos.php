<?php

namespace App\Services\Cobranza;

use App\Models\CobranzaFactura;
use App\Models\CobranzaMovimiento;
use App\Models\Contrato;
use App\Models\ContratoCuota;
use App\Models\HistorialCobranza;
use App\Models\Patrimonial\AlquilerPago;
use App\Models\Patrimonial\PatTransaccion;
use App\Models\Patrimonial\Propiedad;
use App\Models\Patrimonial\Reserva;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Qué se está pagando en cada movimiento, y lo que se puede elegir para pagar. */
class CobranzaVinculos
{
    public function __construct(private readonly CobranzaFacturaService $facturas) {}

    /**
     * Descripción de lo que paga cada movimiento, cargada en bloque.
     *
     * @param  Collection<int, CobranzaMovimiento>  $movimientos
     * @return array<int, array{apartado: string, titulo: string, detalle: string}>
     */
    public function describir(Collection $movimientos): array
    {
        $ids = fn (string $tipo) => $movimientos->where('vinculo_tipo', $tipo)->pluck('vinculo_id')->filter()->unique()->values();
        $cargar = fn (string $tipo, callable $consulta) => ($l = $ids($tipo))->isEmpty() ? collect() : $consulta($l)->keyBy('id');

        $facturas = $cargar(CobranzaFactura::VINCULO, fn ($l) => CobranzaFactura::query()->whereIn('id', $l)->get());
        $cuotas = $cargar(CobranzaMovimiento::VINCULO_CUOTA, fn ($l) => ContratoCuota::query()->with('contrato')->whereIn('id', $l)->get());
        $contratosCap = $cargar(CobranzaMovimiento::VINCULO_CONTRATO, fn ($l) => Contrato::query()->whereIn('id', $l)->get());
        $alquileres = $cargar(CobranzaMovimiento::VINCULO_ALQUILER, fn ($l) => AlquilerPago::query()->with('alquiler.propiedad')->whereIn('id', $l)->get());
        $reservas = $cargar(CobranzaMovimiento::VINCULO_RESERVA, fn ($l) => Reserva::query()->with('propiedad')->whereIn('id', $l)->get());
        $transacciones = $cargar(CobranzaMovimiento::VINCULO_PAT_TRANSACCION, fn ($l) => PatTransaccion::query()->with('propiedad')->whereIn('id', $l)->get());
        $idsReparto = $movimientos->where('vinculo_tipo', CobranzaMovimiento::VINCULO_PAT_REPARTO)->pluck('id');
        $repartos = $idsReparto->isEmpty() || ! Schema::hasColumn('pat_transacciones', 'cobranza_movimiento_id')
            ? collect()
            : PatTransaccion::query()->with('propiedad')->whereIn('cobranza_movimiento_id', $idsReparto)->orderBy('id')->get()->groupBy('cobranza_movimiento_id');
        $idsPago = $movimientos->where('vinculo_tipo', CobranzaMovimiento::VINCULO_PAGO_REPARTO)->pluck('id');
        $pagosReparto = $idsPago->isEmpty() || ! Schema::hasTable('cobranza_movimiento_aplicaciones')
            ? collect()
            : \App\Models\CobranzaMovimientoAplicacion::query()->whereIn('movimiento_id', $idsPago)->orderBy('id')->get()->groupBy('movimiento_id');
        $facturasReparto = $pagosReparto->flatten()->where('tipo', 'factura')->pluck('destino_id')->unique();
        $contratosReparto = $pagosReparto->flatten()->where('tipo', 'contrato')->pluck('destino_id')->unique();
        $facturasR = $facturasReparto->isEmpty() ? collect() : CobranzaFactura::query()->whereIn('id', $facturasReparto)->get()->keyBy('id');
        $contratosR = $contratosReparto->isEmpty() ? collect() : Contrato::query()->whereIn('id', $contratosReparto)->get()->keyBy('id');

        $out = [];
        foreach ($movimientos as $m) {
            $id = (int) $m->vinculo_id;
            $d = match ($m->vinculo_tipo) {
                CobranzaFactura::VINCULO => ($f = $facturas->get($id)) ? [
                    'apartado' => 'Cobranza',
                    'titulo' => $f->nombre_cliente.($f->codigo_cliente ? ' ('.$f->codigo_cliente.')' : ''),
                    'detalle' => trim(($f->tipo_cxc ?: 'FAC').' '.($f->numero_documento ?: $f->id_documento)).' · '.$f->sede_nombre
                        .($f->fecha_emision ? ' · emitida '.$f->fecha_emision->format('d/m/Y') : ''),
                ] : null,
                CobranzaMovimiento::VINCULO_CUOTA => ($c = $cuotas->get($id)) ? [
                    'apartado' => 'Contratos',
                    'titulo' => 'Contrato '.($c->contrato?->numero_contrato ?? '—').' · '.($c->contrato?->cliente ?? ''),
                    'detalle' => 'Cuota #'.$c->numero_cuota.($c->fecha_vencimiento ? ' · vence '.$c->fecha_vencimiento->format('d/m/Y') : '')
                        .' · cuota $'.number_format((float) $c->monto, 2),
                ] : null,
                CobranzaMovimiento::VINCULO_CONTRATO => ($ct = $contratosCap->get($id)) ? [
                    'apartado' => 'Contratos',
                    'titulo' => 'Contrato '.($ct->numero_contrato ?? '—').' · '.($ct->cliente ?? ''),
                    'detalle' => 'Abono a capital · pendiente $'.number_format((float) $ct->getRawOriginal('total_a_pagar'), 2),
                ] : null,
                CobranzaMovimiento::VINCULO_ALQUILER => ($p = $alquileres->get($id)) ? [
                    'apartado' => 'Patrimonial',
                    'titulo' => ($p->alquiler?->propiedad?->nombre ?? 'Propiedad').' · Alquiler',
                    'detalle' => 'Período '.$p->periodo.' · inquilino '.($p->alquiler?->inquilino_nombre ?? '—')
                        .' · canon $'.number_format((float) $p->monto, 2),
                ] : null,
                CobranzaMovimiento::VINCULO_RESERVA => ($r = $reservas->get($id)) ? [
                    'apartado' => 'Patrimonial',
                    'titulo' => ($r->propiedad?->nombre ?? 'Propiedad').' · Reserva',
                    'detalle' => $r->cliente_nombre.' · '.optional($r->fecha_entrada)->format('d/m/Y').' al '.optional($r->fecha_salida)->format('d/m/Y'),
                ] : null,
                CobranzaMovimiento::VINCULO_PAT_TRANSACCION => ($t = $transacciones->get($id)) ? [
                    'apartado' => 'Patrimonial',
                    'titulo' => ($t->propiedad?->nombre ?? 'Propiedad').' · '.($t->tipo === 'gasto' ? 'Gasto' : 'Ingreso'),
                    'detalle' => (string) $t->categoria,
                ] : null,
                CobranzaMovimiento::VINCULO_PAT_REPARTO => ($partes = $repartos->get($m->id)) ? [
                    'apartado' => 'Patrimonial',
                    'titulo' => ($m->esIngreso() ? 'Ingreso' : 'Gasto').' repartido entre '.$partes->count().' propiedad'.($partes->count() === 1 ? '' : 'es'),
                    'detalle' => $partes->map(fn ($p) => ($p->propiedad?->nombre ?? 'Propiedad').' $'.number_format((float) $p->monto, 2).' ('.$p->categoria.')')->implode(' · '),
                ] : null,
                CobranzaMovimiento::VINCULO_PAGO_REPARTO => ($partes = $pagosReparto->get($m->id)) ? $this->describirPagoReparto($partes, $facturasR, $contratosR) : null,
                default => null,
            };
            if ($d) {
                $out[$m->id] = $d;
            }
            if ($completo = $this->describirReparacionConContrato($m)) {
                $out[$m->id] = $completo;
            }
        }

        return $out;
    }

    /**
     * En el egreso del banco, el gasto de cada propiedad es el costo completo: la parte del banco más la del contrato.
     *
     * @return array{apartado: string, titulo: string, detalle: string}|null
     */
    private function describirReparacionConContrato(CobranzaMovimiento $m): ?array
    {
        if (! Schema::hasColumn('cobranza_movimientos', 'grupo_id') || (string) $m->grupo_id === '' || $m->esIngreso() || $m->esCruce()) {
            return null;
        }
        $hermanos = CobranzaMovimiento::query()->where('grupo_id', $m->grupo_id)->where('id', '!=', $m->id)->get();
        $gastoContrato = $hermanos->first(fn (CobranzaMovimiento $h) => ! $h->esIngreso());
        $abono = $hermanos->first(fn (CobranzaMovimiento $h) => $h->esIngreso());
        if (! $gastoContrato || ! $abono) {
            return null;
        }

        $partes = $this->gastosDePropiedad($m)->concat($this->gastosDePropiedad($gastoContrato));
        if ($partes->isEmpty()) {
            return null;
        }
        $porPropiedad = $partes->groupBy('propiedad_id')->map(function ($filas) {
            $primera = $filas->first();

            return [
                'nombre' => $primera->propiedad?->nombre ?? 'Propiedad',
                'categoria' => $primera->categoria,
                'monto' => round((float) $filas->sum('monto'), 2),
            ];
        })->values();
        $n = $porPropiedad->count();
        $contrato = '';
        if ($abono->vinculo_tipo === CobranzaMovimiento::VINCULO_PAGO_REPARTO && Schema::hasTable('cobranza_movimiento_aplicaciones')) {
            $aplicacion = \App\Models\CobranzaMovimientoAplicacion::query()->where('movimiento_id', $abono->id)->where('tipo', 'contrato')->first();
            $ct = $aplicacion ? Contrato::query()->find($aplicacion->destino_id) : null;
            if ($ct) {
                $contrato = ' · contrato '.$ct->numero_contrato;
            }
        }

        return [
            'apartado' => 'Patrimonial',
            'titulo' => 'Gasto repartido entre '.$n.' propiedad'.($n === 1 ? '' : 'es'),
            'detalle' => $porPropiedad->map(fn ($p) => $p['nombre'].' $'.number_format($p['monto'], 2).' ('.$p['categoria'].')')->implode(' · ')
                .$contrato.' $'.number_format((float) $abono->monto_usd, 2)
                .' · sale del banco $'.number_format((float) $m->monto_usd, 2),
        ];
    }

    /** @return \Illuminate\Support\Collection<int, PatTransaccion> */
    private function gastosDePropiedad(CobranzaMovimiento $m)
    {
        if ($m->vinculo_tipo === CobranzaMovimiento::VINCULO_PAT_REPARTO && Schema::hasColumn('pat_transacciones', 'cobranza_movimiento_id')) {
            return PatTransaccion::query()->with('propiedad')->where('cobranza_movimiento_id', $m->id)->orderBy('id')->get();
        }
        if ($m->vinculo_tipo === CobranzaMovimiento::VINCULO_PAT_TRANSACCION && $m->vinculo_id) {
            return PatTransaccion::query()->with('propiedad')->whereKey($m->vinculo_id)->get();
        }

        return collect();
    }

    /**
     * Contratos vigentes con capital pendiente y/o cuotas abiertas (para pagar cuota o abonar capital).
     *
     * @return list<array<string, mixed>>
     */
    public function contratosConCuotas(): array
    {
        if (! Schema::hasTable('contratos')) {
            return [];
        }

        $cuotas = Schema::hasTable('contrato_cuotas')
            ? ContratoCuota::query()
                ->whereIn('estatus', ['pendiente', 'parcial', 'vencido'])
                ->whereHas('contrato', fn ($q) => $q->vigente())
                ->orderBy('fecha_vencimiento')
                ->get()
                ->groupBy('contrato_id')
            : collect();

        // Incluye contratos con capital pendiente aunque todas las cuotas estén pagadas.
        $contratos = Contrato::query()
            ->vigente()
            ->where(function ($q) use ($cuotas) {
                $q->where('total_a_pagar', '>', 0.009);
                if ($cuotas->isNotEmpty()) {
                    $q->orWhereIn('id', $cuotas->keys());
                }
            })
            ->orderBy('cliente')
            ->get();

        return $contratos->map(fn (Contrato $c) => [
            'id' => $c->id,
            'numero' => $c->numero_contrato,
            'cliente' => $c->cliente,
            'capital' => round((float) $c->getRawOriginal('total_a_pagar'), 2),
            'interes' => round((float) $c->getRawOriginal('interes_porcentaje'), 6),
            'valor_capital' => CobranzaMovimiento::VINCULO_CONTRATO.':'.$c->id,
            'saldo_completo' => $this->saldoCompleto($c, $cuotas->get($c->id) ?? collect()),
            'cuotas' => ($cuotas->get($c->id) ?? collect())->map(fn (ContratoCuota $q) => [
                'id' => (int) $q->id,
                'valor' => CobranzaMovimiento::VINCULO_CUOTA.':'.$q->id,
                'numero' => $q->numero_cuota,
                'vence' => optional($q->fecha_vencimiento)->format('d/m/Y'),
                'monto' => round((float) $q->monto, 2),
                'pagado' => round((float) $q->monto_pagado, 2),
                'debe' => round((float) $q->saldo > 0 ? (float) $q->saldo : max(0, (float) $q->monto - (float) $q->monto_pagado), 2),
                'estatus' => $q->estatus,
            ])->filter(fn (array $q) => $q['debe'] > 0.009)->values()->all(),
        ])->filter(fn (array $c) => $c['capital'] > 0.009 || $c['cuotas'] !== [])->values()->all();
    }

    /**
     * Propiedades con alquileres por cobrar y reservas con saldo.
     *
     * @return list<array<string, mixed>>
     */
    public function propiedades(): array
    {
        if (! Schema::hasTable('pat_propiedades')) {
            return [];
        }
        $alquileres = Schema::hasTable('pat_alquiler_pagos')
            ? AlquilerPago::query()->with('alquiler')->where('estado', '!=', 'pagado')->orderBy('fecha_vencimiento')->get()
                ->groupBy(fn ($p) => $p->alquiler?->propiedad_id)
            : collect();
        $reservas = Schema::hasTable('pat_reservas')
            ? Reserva::query()->withSum('pagos', 'monto_pagado')->whereNotIn('estado', ['cancelada'])->orderByDesc('fecha_entrada')->limit(300)->get()
                ->filter(fn ($r) => $r->getTotal() - (float) ($r->pagos_sum_monto_pagado ?? 0) > 0.009)
                ->groupBy('propiedad_id')
            : collect();

        return Propiedad::query()->orderBy('nombre')->get()
            ->map(fn (Propiedad $p) => [
                'id' => $p->id,
                'nombre' => $p->nombre,
                'codigo' => $p->codigo,
                'alquileres' => ($alquileres->get($p->id) ?? collect())->map(function (AlquilerPago $a) {
                    $comisionContrato = round((float) ($a->alquiler?->getComision() ?? 0), 2);
                    $ya = round((float) ($a->comision_pagada ?? 0), 2);

                    return [
                        'valor' => CobranzaMovimiento::VINCULO_ALQUILER.':'.$a->id,
                        'periodo' => $a->periodo,
                        'inquilino' => $a->alquiler?->inquilino_nombre,
                        'vence' => optional($a->fecha_vencimiento)->format('d/m/Y'),
                        'debe' => round((float) $a->getSaldo(), 2),
                        'estado' => $a->estado,
                        'comision' => round(max(0, $comisionContrato - $ya), 2),
                    ];
                })->values()->all(),
                'reservas' => ($reservas->get($p->id) ?? collect())->map(fn (Reserva $r) => [
                    'valor' => CobranzaMovimiento::VINCULO_RESERVA.':'.$r->id,
                    'cliente' => $r->cliente_nombre,
                    'fechas' => optional($r->fecha_entrada)->format('d/m').' al '.optional($r->fecha_salida)->format('d/m/Y'),
                    'debe' => round($r->getTotal() - (float) ($r->pagos_sum_monto_pagado ?? 0), 2),
                    'comision' => round((float) ($r->getComision() ?? 0), 2),
                ])->values()->all(),
            ])->values()->all();
    }

    /**
     * @param  \Illuminate\Support\Collection<int, \App\Models\CobranzaMovimientoAplicacion>  $partes
     * @param  \Illuminate\Support\Collection<int, CobranzaFactura>  $facturas
     * @param  \Illuminate\Support\Collection<int, Contrato>  $contratos
     * @return array{apartado: string, titulo: string, detalle: string}
     */
    private function describirPagoReparto($partes, $facturas, $contratos): array
    {
        $esFactura = $partes->contains(fn ($p) => $p->tipo === 'factura');
        $esContrato = $partes->contains(fn ($p) => $p->tipo === 'contrato');
        $mixto = $esFactura && $esContrato;
        $n = $partes->count();
        $lineas = $partes->map(function ($p) use ($facturas, $contratos) {
            $monto = '$'.number_format((float) $p->monto_usd, 2);
            if ($p->tipo === 'factura') {
                $f = $facturas->get($p->destino_id);

                return ($f ? trim(($f->tipo_cxc ?: 'FAC').' '.($f->numero_documento ?: $f->id_documento)).' · '.$f->nombre_cliente : 'Factura').' '.$monto;
            }
            $c = $contratos->get($p->destino_id);
            $etiq = match ($p->modo) {
                'completo' => 'completo',
                'cuotas' => 'cuotas',
                'capital' => 'capital',
                default => 'abono',
            };

            return ($c ? 'Contrato '.$c->numero_contrato.' · '.$c->cliente : 'Contrato').' '.$monto.' ('.$etiq.')';
        });

        $titulo = $n === 1
            ? ($partes->first()->modo === 'completo' ? 'Pago completo de contrato' : 'Pago aplicado')
            : ($mixto
                ? 'Pago repartido entre Cobranza y Contratos'
                : ($esFactura ? 'Pago repartido entre '.$n.' facturas' : 'Pago repartido entre '.$n.' contratos'));

        return [
            'apartado' => $mixto ? 'Cobranza y Contratos' : ($esFactura ? 'Cobranza' : 'Contratos'),
            'titulo' => $titulo,
            'detalle' => $lineas->implode(' · '),
        ];
    }

    /** Lo que falta para dejar el contrato en cero: capital, más intereses de cuotas abiertas si hay interés. */
    public function saldoCompleto(Contrato $c, $cuotasAbiertas): float
    {
        $capital = round((float) $c->getRawOriginal('total_a_pagar'), 2);
        if ((float) $c->getRawOriginal('interes_porcentaje') == 0.0) {
            return $capital;
        }
        $cuotas = collect($cuotasAbiertas)->sum(function ($q) {
            if ($q instanceof ContratoCuota) {
                return (float) $q->saldo > 0 ? (float) $q->saldo : max(0, (float) $q->monto - (float) $q->monto_pagado);
            }

            return (float) ($q['debe'] ?? 0);
        });

        return round($capital + $cuotas, 2);
    }

    /**
     * Facturas de Cobranza con saldo (última carga de Profit, sin las pagadas y con los abonos de la web).
     *
     * @return list<array{sede: string, doc: string, numero: string, cliente: string, codigo: string, emision: ?string, monto: float, saldo: float}>
     */
    public function buscarFacturas(string $texto, int $limite = 25): array
    {
        $ultima = HistorialCobranza::query()->max('fecha_registro');
        if (! $ultima) {
            return [];
        }
        $q = HistorialCobranza::query()->cuentasOperativas()
            ->where('fecha_registro', $ultima)
            ->where('saldo', '>', 0)
            ->whereNotExists(function ($w) {
                $w->select(DB::raw(1))->from('cobranzas_pagadas_manualmente as p')
                    ->where(fn ($x) => $x->whereColumn('p.id_documento', 'historial_cobranzas.numero_documento')
                        ->orWhereColumn('p.id_documento', 'historial_cobranzas.id_documento')
                        ->orWhereColumn('p.id_documento', 'historial_cobranzas.factura_padre'));
            });
        $texto = trim($texto);
        if ($texto !== '') {
            $like = '%'.mb_strtolower($texto, 'UTF-8').'%';
            $q->where(fn ($w) => $w->whereRaw('LOWER(nombre_cliente) LIKE ?', [$like])
                ->orWhereRaw('LOWER(codigo_cliente) LIKE ?', [$like])
                ->orWhereRaw('LOWER(numero_documento) LIKE ?', [$like])
                ->orWhereRaw('LOWER(id_documento) LIKE ?', [$like]));
        }
        $filas = $q->orderBy('nombre_cliente')->orderBy('fecha_emision')->limit($limite)->get();
        $this->facturas->aplicar($filas);

        return $filas->filter(fn ($f) => (float) $f->saldo > 0.009)->map(fn ($f) => [
            'sede' => (string) $f->sede_nombre,
            'doc' => (string) $f->id_documento,
            'numero' => trim(($f->tipo_cxc ?: 'FAC').' '.($f->numero_documento ?: $f->id_documento)),
            'cliente' => (string) $f->nombre_cliente,
            'codigo' => (string) $f->codigo_cliente,
            'emision' => $f->fecha_emision ? \Carbon\Carbon::parse($f->fecha_emision)->format('d/m/Y') : null,
            'monto' => round((float) $f->monto_neto, 2),
            'saldo' => round((float) $f->saldo, 2),
        ])->values()->all();
    }
}
