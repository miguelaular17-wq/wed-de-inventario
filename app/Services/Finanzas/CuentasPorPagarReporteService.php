<?php

namespace App\Services\Finanzas;

use App\Models\CuentaPorPagar;
use App\Support\SimpleXlsxWriter;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

/** Reportes de vencimiento y de cuentas por pagar sobre las cuentas de CXP. */
class CuentasPorPagarReporteService
{
    public const TRAMOS = [
        'v60' => ['Vencidas +60 días', '#991b1b'],
        'v31' => ['Vencidas 31–60 días', '#dc2626'],
        'v1' => ['Vencidas 1–30 días', '#ea580c'],
        'p7' => ['Vencen en 0–7 días', '#ca8a04'],
        'p30' => ['Vencen en 8–30 días', '#0284c7'],
        'p31' => ['Vencen en +30 días', '#16a34a'],
        'sin' => ['Sin fecha de pago', '#64748b'],
    ];

    public const ESTADOS = ['abierta' => 'Abiertas', 'pendiente' => 'Pendientes', 'parcial' => 'Con abono parcial', 'pagada' => 'Pagadas', 'todas' => 'Todas'];

    private const NOMBRE_ESTADO = ['pendiente' => 'Pendiente', 'parcial' => 'Abono parcial', 'pagada' => 'Pagada'];

    public function __construct(private CuentasPorPagarDashboardService $dash) {}

    public function vencimiento(array $q): array
    {
        [$f, $base, $opciones] = $this->filtrar($q, true);
        $f['tramo'] = isset(self::TRAMOS[$q['tramo'] ?? '']) ? $q['tramo'] : '';

        $kpis = [];
        foreach (self::TRAMOS as $k => [$nombre, $color]) {
            $g = $base->where('tramo', $k);
            $kpis[] = ['nombre' => $nombre, 'color' => $color, 'monto' => $this->suma($g, 'saldo'), 'n' => $g->count(), 'tramo' => $k];
        }
        $filas = ($f['tramo'] ? $base->where('tramo', $f['tramo']) : $base)
            ->sortBy(fn ($r) => [$r['vence'] ?: '9999', -$r['saldo']])->values();

        $porTramo = fn (Collection $g) => array_merge(
            array_map(fn ($k) => $this->suma($g->where('tramo', $k), 'saldo'), array_keys(self::TRAMOS)),
            [$this->suma($g, 'saldo')]
        );

        return $this->reporte('vencimiento', 'Reporte de vencimiento', $f, $opciones, $kpis, [
            $this->tabla('Resumen por proveedor',
                array_merge([['Proveedor', 't']], array_map(fn ($t) => [$t[0], 'm'], array_values(self::TRAMOS)), [['Total', 'm']]),
                $filas->groupBy('clave')->sortByDesc(fn ($g) => $g->sum('saldo'))
                    ->map(fn ($g) => array_merge([$g->first()['proveedor']], $porTramo($g)))->values()->all(),
                array_merge(['Total'], $porTramo($filas))),
            $this->tabla('Detalle de vencimientos',
                [['Vencimiento', 't'], ['Plazo', 't'], ['Proveedor', 't'], ['Detalle', 't'], ['Emisión', 't'], ['Total', 'm'], ['Pagado', 'm'], ['Saldo', 'm']],
                $filas->map(fn ($r) => [$r['vence'] ?: '—', $this->plazo($r['dias']), $r['proveedor'], $r['detalle'], $r['fecha'], $r['total'] - $r['descuento'], $r['pagado'], $r['saldo']])->all(),
                ['Total', '', '', '', '', round($this->suma($filas, 'total') - $this->suma($filas, 'descuento'), 2), $this->suma($filas, 'pagado'), $this->suma($filas, 'saldo')],
                $filas->pluck('pagar')->all(),
                'El total ya tiene restados los descuentos.'),
        ]);
    }

    public function general(array $q): array
    {
        [$f, $base, $opciones] = $this->filtrar($q, false);
        $f['estado'] = isset(self::ESTADOS[$q['estado'] ?? '']) ? $q['estado'] : 'abierta';
        $f['origen'] = in_array($q['origen'] ?? '', ['suite', 'finanzas'], true) ? $q['origen'] : '';

        $filas = $base
            ->when($f['origen'], fn ($c) => $c->where('origen', $f['origen']))
            ->filter(fn ($r) => match ($f['estado']) {
                'todas' => true,
                'abierta' => $r['estado'] !== 'pagada',
                default => $r['estado'] === $f['estado'],
            })->sortBy(fn ($r) => [$r['clave'], $r['fecha']])->values();

        $montos = fn (Collection $g) => array_map(fn ($k) => $this->suma($g, $k), ['total', 'descuento', 'pagado', 'saldo']);
        $cols = [['Total', 'm'], ['Descuento', 'm'], ['Pagado', 'm'], ['Saldo', 'm']];
        [$t, $d, $p, $s] = $montos($filas);
        $vencidas = $filas->filter(fn ($r) => $r['dias'] !== null && $r['dias'] < 0 && $r['saldo'] > 0);

        return $this->reporte('general', 'Reporte de cuentas por pagar', $f, $opciones, [
            ['nombre' => 'Total', 'color' => '#1a4273', 'monto' => $t, 'n' => $filas->count()],
            ['nombre' => 'Descuentos', 'color' => '#0d9488', 'monto' => $d, 'n' => $filas->where('descuento', '>', 0)->count()],
            ['nombre' => 'Pagado', 'color' => '#16a34a', 'monto' => $p, 'n' => $filas->where('pagado', '>', 0)->count()],
            ['nombre' => 'Saldo por pagar', 'color' => '#ea580c', 'monto' => $s, 'n' => $filas->where('saldo', '>', 0)->count()],
            ['nombre' => 'Saldo vencido', 'color' => '#dc2626', 'monto' => $this->suma($vencidas, 'saldo'), 'n' => $vencidas->count()],
        ], [
            $this->tabla('Resumen por proveedor', array_merge([['Proveedor', 't'], ['Cuentas', 'i']], $cols),
                $filas->groupBy('clave')->sortByDesc(fn ($g) => [$g->sum('saldo'), $g->sum('total')])
                    ->map(fn ($g) => array_merge([$g->first()['proveedor'], $g->count()], $montos($g)))->values()->all(),
                array_merge(['Total', $filas->count()], $montos($filas))),
            $this->tabla('Detalle de cuentas',
                array_merge([['Fecha', 't'], ['Proveedor', 't'], ['Detalle', 't'], ['Tipo de gasto', 't'], ['Vencimiento', 't']], $cols, [['Estado', 't']]),
                $filas->map(fn ($r) => [$r['fecha'], $r['proveedor'], $r['detalle'], $r['tipo'], $r['vence'] ?: '—', $r['total'], $r['descuento'], $r['pagado'], $r['saldo'], self::NOMBRE_ESTADO[$r['estado']]])->all(),
                array_merge(['Total', '', '', '', ''], $montos($filas), ['']),
                $filas->pluck('pagar')->all()),
        ]);
    }

    public function excel(array $r): string
    {
        $hojas = [];
        foreach ($r['tablas'] as $t) {
            $hojas[$t['titulo']] = array_merge(
                [[$r['titulo']], [$r['subtitulo']], array_column($t['cols'], 0)],
                $t['filas'],
                [$t['pie']]
            );
        }

        return SimpleXlsxWriter::toString($hojas);
    }

    private function filtrar(array $q, bool $venc): array
    {
        $todas = $this->cuentas();
        if ($venc) {
            $todas = $todas->where('saldo', '>', 0);
        }
        $monedas = $todas->pluck('moneda')->push('USD')->unique()->sort()->values()->all();
        $fecha = fn ($k) => preg_match('/^\d{4}-\d{2}-\d{2}$/', $q[$k] ?? '') ? $q[$k] : '';
        $f = ['moneda' => in_array($q['moneda'] ?? '', $monedas, true) ? $q['moneda'] : 'USD', 'desde' => $fecha('desde'), 'hasta' => $fecha('hasta')];
        $base = $todas->where('moneda', $f['moneda']);
        $proveedores = $base->pluck('proveedor', 'clave')->sort(SORT_NATURAL | SORT_FLAG_CASE)->all();
        $f['proveedor'] = isset($proveedores[$q['proveedor'] ?? '']) ? $q['proveedor'] : '';

        $campo = $venc ? 'vence' : 'fecha';
        $base = $base
            ->when($f['proveedor'], fn ($c) => $c->where('clave', $f['proveedor']))
            ->when($f['desde'], fn ($c) => $c->filter(fn ($r) => $r[$campo] !== '' && $r[$campo] >= $f['desde']))
            ->when($f['hasta'], fn ($c) => $c->filter(fn ($r) => $r[$campo] !== '' && $r[$campo] <= $f['hasta']));

        return [$f, $base->values(), ['monedas' => $monedas, 'proveedores' => $proveedores]];
    }

    private function cuentas(): Collection
    {
        if (! Schema::hasTable('cuentas_por_pagar')) {
            return collect();
        }
        $hoy = today();

        return CuentaPorPagar::query()->enCpp()->get()->map(function (CuentaPorPagar $c) use ($hoy) {
            $prov = trim((string) preg_replace('/\s+/u', ' ', (string) $c->beneficiario)) ?: 'Sin proveedor';
            $saldo = $c->estaAbierta() ? round((float) $c->saldo, 2) : 0.0;
            $pagado = round((float) $c->monto_pagado, 2);
            $dias = $c->fecha_pago ? (int) round($hoy->diffInDays($c->fecha_pago->copy()->startOfDay(), false)) : null;

            return [
                'fecha' => $c->fecha?->format('Y-m-d') ?? '',
                'vence' => $c->fecha_pago?->format('Y-m-d') ?? '',
                'dias' => $dias,
                'tramo' => match (true) {
                    $dias === null => 'sin', $dias < -60 => 'v60', $dias < -30 => 'v31', $dias < 0 => 'v1',
                    $dias <= 7 => 'p7', $dias <= 30 => 'p30', default => 'p31',
                },
                'proveedor' => $prov,
                'clave' => $this->dash->clave($prov),
                'detalle' => (string) ($c->motivo ?: 'Cuenta #'.$c->id),
                'tipo' => (string) $c->tipo_gasto,
                'origen' => $c->esSuiteJrz() ? 'suite' : 'finanzas',
                'moneda' => strtoupper((string) $c->moneda) === 'BS' ? 'BS' : 'USD',
                'total' => round((float) $c->monto_total, 2),
                'descuento' => $c->descuentoAplicado(),
                'pagado' => $pagado,
                'saldo' => $saldo,
                'estado' => $saldo <= 0 ? 'pagada' : ($pagado > 0.01 ? 'parcial' : 'pendiente'),
                'pagar' => $saldo > 0 ? route('finanzas.flujo_caja', ['pagar_cuenta' => $c->id]) : null,
            ];
        });
    }

    private function plazo(?int $d): string
    {
        $n = abs((int) $d).' '.(abs((int) $d) === 1 ? 'día' : 'días');

        return match (true) { $d === null => 'Sin fecha', $d < 0 => "Vencida hace $n", $d === 0 => 'Vence hoy', default => "Vence en $n" };
    }

    private function suma(Collection $g, string $k): float
    {
        return round((float) $g->sum($k), 2);
    }

    private function tabla(string $titulo, array $cols, array $filas, array $pie, array $pagar = [], string $nota = ''): array
    {
        return compact('titulo', 'cols', 'filas', 'pie', 'pagar', 'nota');
    }

    private function reporte(string $tipo, string $titulo, array $f, array $opciones, array $kpis, array $tablas): array
    {
        $partes = array_filter([
            'Generado el '.now()->format('Y-m-d H:i'),
            'Moneda '.$f['moneda'],
            isset($f['estado']) ? 'Estado: '.self::ESTADOS[$f['estado']] : null,
            ! empty($f['tramo']) ? self::TRAMOS[$f['tramo']][0] : null,
            ! empty($f['origen']) ? ($f['origen'] === 'suite' ? 'Suite JRZ' : 'Finanzas') : null,
            $f['proveedor'] ? $opciones['proveedores'][$f['proveedor']] : null,
            $f['desde'] ? 'Desde '.$f['desde'] : null,
            $f['hasta'] ? 'Hasta '.$f['hasta'] : null,
        ]);

        return $opciones + [
            'tipo' => $tipo, 'titulo' => $titulo, 'f' => $f, 'kpis' => $kpis, 'tablas' => $tablas,
            'sim' => $f['moneda'] === 'BS' ? 'Bs. ' : '$', 'subtitulo' => implode(' · ', $partes),
        ];
    }
}
