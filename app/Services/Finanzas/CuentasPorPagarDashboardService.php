<?php

namespace App\Services\Finanzas;

use App\Models\CuentaPorPagar;
use App\Models\CuentaPorPagarSuite;
use App\Models\FlujoCaja;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

/** Resumen de facturas por pagar (Finanzas + Suite JRZ), agrupadas por el mes de la factura. */
class CuentasPorPagarDashboardService
{
    public const ORIGENES = ['todas' => 'Todas', 'cpp' => 'Solo CPP', 'transito' => 'En tránsito', 'suite' => 'Suite JRZ', 'finanzas' => 'Finanzas'];

    private const MESES = [1 => 'Enero', 'Febrero', 'Marzo', 'Abril', 'Mayo', 'Junio', 'Julio', 'Agosto', 'Septiembre', 'Octubre', 'Noviembre', 'Diciembre'];

    public static function nombreMes(string $mes): string
    {
        if ($mes === 'todos') {
            return 'Todos los meses';
        }
        [$a, $m] = array_map('intval', explode('-', $mes));

        return self::MESES[$m].' '.$a;
    }

    public function armar(?string $mes, string $origen = 'todas', string $moneda = 'USD'): array
    {
        $origen = isset(self::ORIGENES[$origen]) ? $origen : 'todas';
        $todas = $this->facturas();
        $monedas = $todas->pluck('moneda')->push('USD')->unique()->sort()->values()->all();
        $moneda = in_array($moneda, $monedas, true) ? $moneda : 'USD';
        $base = $todas->where('moneda', $moneda)
            ->when(in_array($origen, ['suite', 'finanzas'], true), fn ($c) => $c->where('origen', $origen))
            ->when($origen === 'cpp', fn ($c) => $c->where('transito', false))
            ->when($origen === 'transito', fn ($c) => $c->where('transito', true));

        $actual = now()->format('Y-m');
        $meses = $base->pluck('mes')->filter()->push($actual)->unique()->sortDesc()->values()->all();
        if ($mes !== 'todos' && ! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', (string) $mes)) {
            // Sin movimiento este mes se abre el último que tenga facturas.
            $mes = $base->pluck('mes')->filter()->max() ?: $actual;
        }
        if ($mes !== 'todos' && ! in_array($mes, $meses, true)) {
            $meses[] = $mes;
            rsort($meses);
        }

        $filas = ($mes === 'todos' ? $base : $base->where('mes', $mes))->sortByDesc('total')->values();
        $resumen = $this->sumar($filas);

        $proveedores = $filas->groupBy('clave')->map(fn ($g, $clave) => $this->sumar($g) + [
            'clave' => (string) $clave,
            'proveedor' => $g->first()['proveedor'],
            'pct' => $this->pct($g->sum('total'), $resumen['total']),
            'pct_saldo' => $this->pct($g->sum('saldo'), $resumen['saldo']),
        ])->sortByDesc('total')->values();

        $estados = [];
        foreach (['pendiente', 'parcial', 'pagada'] as $e) {
            $estados[$e] = $this->sumar($filas->where('estado', $e));
        }
        $estados['abierta'] = $this->sumar($filas->where('estado', '!=', 'pagada'));

        $evolucion = $base->where('mes', '!=', '')->groupBy('mes')->sortKeysDesc()->take(12)->reverse()
            ->map(fn ($g, $m) => $this->sumar($g) + ['mes' => $m, 'nombre' => self::nombreMes($m)])->values();

        return [
            'mes' => $mes,
            'meses' => $meses,
            'origen' => $origen,
            'moneda' => $moneda,
            'monedas' => $monedas,
            'resumen' => $resumen,
            'estados' => $estados,
            'proveedores' => $proveedores,
            'facturas' => $filas,
            'evolucion' => $evolucion,
            'cartera' => $this->sumar($base->where('estado', '!=', 'pagada')),
            'enTransito' => $this->sumar($filas->where('transito', true)),
            'haySuite' => $base->contains('origen', 'suite'),
            'pagos' => $moneda === 'USD' ? $this->pagosProveedores($mes) : null,
        ];
    }

    private function facturas(): Collection
    {
        $out = collect();
        $vinculadas = [];
        $conAceptacion = CuentaPorPagar::conAceptacion();

        if (Schema::hasTable('cuentas_por_pagar_suite')) {
            $suite = CuentaPorPagarSuite::query()->with('cuentaPorPagar')->where('sede', 'JRZ')
                ->where('tipo_documento', 'FAC')->get();
            foreach ($suite as $f) {
                if (str_contains(mb_strtolower((string) $f->estado_suite), 'anulad')) {
                    continue;
                }
                $c = $f->cuentaPorPagar;
                if ($c) {
                    $vinculadas[$c->id] = true;
                }
                $saldo = $f->estaAbierta() ? max(0, $f->saldoPorPagarUsd()) : 0.0;
                $descuento = $c ? $c->descuentoAplicado() : 0.0;
                $total = max((float) $f->total_usd, $saldo + $descuento);
                if ($total <= 0.01) {
                    continue;
                }
                $out->push($this->fila('suite', $f->fecha, $f->proveedor ?: $f->codigo_proveedor, 'FAC '.$f->numero_documento, 'USD',
                    $total, $total - $saldo - $descuento, $descuento, $saldo,
                    $c ? route('finanzas.flujo_caja', ['pagar_cuenta' => $c->id]) : route('finanzas.cuentas_por_pagar.suite.pagar', $f->id),
                    $conAceptacion && $saldo > 0.01 && (! $c || $c->enTransito()) ? (string) $f->numero_documento : null));
            }
        }

        if (Schema::hasTable('cuentas_por_pagar')) {
            foreach (CuentaPorPagar::query()->get() as $c) {
                if (isset($vinculadas[$c->id]) || (float) $c->monto_total <= 0.01 || $c->enTransito()) {
                    continue;
                }
                $suite = $c->esSuiteJrz();
                $out->push($this->fila($suite ? 'suite' : 'finanzas', $c->fecha, $c->beneficiario,
                    $c->motivo ?: ($c->tipo_gasto ?: 'Cuenta #'.$c->id),
                    strtoupper((string) $c->moneda) === 'BS' ? 'BS' : 'USD',
                    (float) $c->monto_total, (float) $c->monto_pagado, $c->descuentoAplicado(),
                    $c->estaAbierta() ? (float) $c->saldo : 0.0,
                    route('finanzas.flujo_caja', ['pagar_cuenta' => $c->id])));
            }
        }

        return $out;
    }

    private function fila(string $origen, $fecha, ?string $proveedor, string $detalle, string $moneda, float $total, float $pagado, float $descuento, float $saldo, string $pagar, ?string $transito = null): array
    {
        $fecha = $fecha ? Carbon::parse($fecha)->format('Y-m-d') : '';
        $proveedor = trim((string) preg_replace('/\s+/u', ' ', (string) $proveedor)) ?: 'Sin proveedor';
        $pagado = round(max(0, $pagado), 2);
        $saldo = $saldo > 0.01 ? round($saldo, 2) : 0.0;

        return [
            'origen' => $origen,
            'fecha' => $fecha,
            'mes' => substr($fecha, 0, 7),
            'proveedor' => $proveedor,
            'clave' => $this->clave($proveedor),
            'detalle' => $detalle,
            'moneda' => $moneda,
            'total' => round($total, 2),
            'pagado' => $pagado,
            'descuento' => round($descuento, 2),
            'saldo' => $saldo,
            'estado' => $saldo <= 0 ? 'pagada' : ($pagado > 0.01 ? 'parcial' : 'pendiente'),
            'transito' => $transito !== null && $saldo > 0,
            'pagar' => $saldo <= 0 ? null : ($transito !== null ? route('finanzas.cuentas_por_pagar.transito', ['q' => $transito]) : $pagar),
        ];
    }

    /** «DISACA FALCON, C.A.» = «DISACA FALCON CA». */
    public function clave(string $nombre): string
    {
        $k = preg_replace('/[^A-Z0-9&]/', '', strtoupper(\Illuminate\Support\Str::ascii($nombre)));

        return 'p'.(preg_replace('/(?<=.{3})(CA|SA)$/', '', $k) ?: $k);
    }

    private function sumar(Collection $g): array
    {
        $r = ['n' => $g->count(), 'abiertas' => $g->where('estado', '!=', 'pagada')->count(), 'pagadas' => $g->where('estado', 'pagada')->count()];
        foreach (['total', 'pagado', 'descuento', 'saldo'] as $k) {
            $r[$k] = round((float) $g->sum($k), 2);
        }

        return $r;
    }

    private function pct(float $parte, float $total): float
    {
        return $total > 0 ? round($parte / $total * 100, 2) : 0.0;
    }

    /** Pagos a proveedores registrados en Flujo de Caja en el período. */
    private function pagosProveedores(string $mes): array
    {
        if (! Schema::hasColumn('flujo_cajas', 'titular_receptor')) {
            return ['total' => 0.0, 'n' => 0, 'proveedores' => collect()];
        }
        $q = FlujoCaja::query()->vigentes()->where('tipo', 'egreso')
            ->where(fn ($w) => $w->whereRaw('UPPER(tipo_gasto) LIKE ?', ['%PAGO PROVEEDOR%'])
                ->orWhereRaw('UPPER(tipo_gasto) LIKE ?', ['%COMPRA DE MERCANC%']));
        if (Schema::hasColumn('flujo_cajas', 'oculto')) {
            $q->where(fn ($w) => $w->where('oculto', false)->orWhereNull('oculto'));
        }
        if (Schema::hasColumn('flujo_cajas', 'categoria_egreso')) {
            $q->where(fn ($w) => $w->whereNull('categoria_egreso')->orWhere('categoria_egreso', '!=', 'traslados'));
        }
        if ($mes !== 'todos') {
            $ini = Carbon::createFromFormat('!Y-m', $mes);
            $q->where('fecha', '>=', $ini->toDateString())->where('fecha', '<', $ini->copy()->addMonth()->toDateString());
        }
        $movs = $q->get(['titular_receptor', 'monto_usd']);
        $total = round((float) $movs->sum('monto_usd'), 2);
        $prov = $movs->groupBy(fn ($m) => $this->clave(trim((string) $m->titular_receptor) ?: 'Sin proveedor'))
            ->map(fn ($g) => [
                'proveedor' => trim((string) $g->first()->titular_receptor) ?: 'Sin proveedor',
                'n' => $g->count(),
                'total' => round((float) $g->sum('monto_usd'), 2),
                'pct' => $this->pct((float) $g->sum('monto_usd'), $total),
            ])->sortByDesc('total')->values();

        return ['total' => $total, 'n' => $movs->count(), 'proveedores' => $prov];
    }
}
