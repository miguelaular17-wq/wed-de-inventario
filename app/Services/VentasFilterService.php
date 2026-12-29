<?php

namespace App\Services;

use Illuminate\Support\Collection;

class VentasFilterService
{
    /** @var array<string, string> */
    private const REQ_COLOR_MAP = [
        'Verde' => 'req_ok',
        'Amarillo' => 'req_parcial',
        'Rojo' => 'req_insuf',
    ];

    public function apply(Collection $rows, array $filters): Collection
    {
        $out = $rows;

        if (($filters['categoria'] ?? '') !== '' && ($filters['categoria'] ?? '') !== 'Ninguno') {
            $cat = $filters['categoria'];
            $out = $out->filter(fn (array $r) => ($r['categoria'] ?? '') === $cat);
        }

        if (($filters['subcategoria'] ?? '') !== '' && ($filters['subcategoria'] ?? '') !== 'Ninguno') {
            $sub = $filters['subcategoria'];
            $out = $out->filter(fn (array $r) => ($r['subcategoria'] ?? '') === $sub);
        }

        $accion = (string) ($filters['accion'] ?? '');
        $compararSede = self::esAccionComparar($accion);
        $sedeComparar = (string) ($filters['comparar_sede'] ?? '');
        $tpComparar = (float) ($filters['tiempo_pronostico'] ?? config('inventario.tiempo_pronostico_default', 15));

        if ($compararSede) {
            $out = $out->filter(fn (array $r) => self::esCompararSede($r, $sedeComparar, $tpComparar));
        } elseif ($accion !== '' && $accion !== 'Ninguno' && $accion !== 'SIN VENTA') {
            $out = $out->filter(fn (array $r) => ($r['accion'] ?? '') === $accion);
        }

        $q = trim((string) ($filters['q'] ?? ''));
        if ($q !== '') {
            $qLower = mb_strtolower($q);
            $out = $out->filter(function (array $r) use ($qLower) {
                return str_contains(mb_strtolower((string) ($r['cod_centro'] ?? '')), $qLower)
                    || str_contains(mb_strtolower((string) ($r['producto'] ?? '')), $qLower);
            });
        }

        $reqOpc = (string) ($filters['req_opc'] ?? '');
        $reqColor = (string) ($filters['req_color'] ?? '');
        $reqFiltersActive = ! $compararSede
            && ($accion === 'HACER REQUISICION' || $reqOpc !== '' || $reqColor !== '');

        if ($reqFiltersActive) {
            $out = $out->filter(fn (array $r) => ($r['accion'] ?? '') === 'HACER REQUISICION');

            if ($reqOpc !== '' && $reqOpc !== 'Todos') {
                $out = $out->filter(fn (array $r) => $this->filaSedeEnOpc($r, $reqOpc));
            }

            if ($reqColor !== '' && $reqColor !== 'Todos' && isset(self::REQ_COLOR_MAP[$reqColor])) {
                $want = self::REQ_COLOR_MAP[$reqColor];
                $out = $out->filter(fn (array $r) => ($r['req_tag'] ?? '') === $want);
            }
        }

        return $out->values();
    }

    public static function esAccionComparar(string $accion): bool
    {
        return in_array($accion, ['COMPARAR CON SEDE', 'COMPARAR CON DEPOSITO'], true);
    }

    /** Sedes con las que esta tienda puede comparar, sin incluirse a sí misma. */
    public static function sedesComparables(string $sedeLocal): array
    {
        return collect(config('inventario.sedes_stock', []))
            ->reject(fn ($sede) => $sede === $sedeLocal)
            ->values()
            ->all();
    }

    public static function sedeCompararDefault(string $sedeLocal): string
    {
        $central = (string) config('inventario.sede_central', 'JRZ');
        $sedes = self::sedesComparables($sedeLocal);
        if (in_array($central, $sedes, true)) {
            return $central;
        }

        return $sedes[0] ?? $central;
    }

    public static function sedeCompararValida(?string $sede, string $sedeLocal): ?string
    {
        $sede = strtoupper(trim((string) $sede));
        if ($sede === '') {
            return null;
        }

        return in_array($sede, self::sedesComparables($sedeLocal), true) ? $sede : null;
    }

    /**
     * Unidades que la otra sede puede ceder sin quedarse corta para su propia venta.
     */
    public static function excedenteSede(array $row, string $sede, float $tiempoPronostico): int
    {
        $tv = max((float) config('inventario.tiempo_venta_sede', 15), 1.0);
        $tp = max($tiempoPronostico, 1.0);
        $stock = (int) ($row['stocks'][$sede] ?? 0);
        $venta = (float) ($row['ventas_internas'][$sede] ?? 0);
        $demanda = ($venta / $tv) * $tp;

        return max(0, (int) floor($stock - $demanda));
    }

    public static function necesidadLocal(array $row, float $tiempoPronostico): int
    {
        $tp = max($tiempoPronostico, 1.0);
        $demanda = (((float) ($row['ventas_60d'] ?? 0)) / 60) * $tp;
        $existencia = (int) ($row['existencia'] ?? 0);

        return max(0, (int) round($demanda - $existencia));
    }

    /** Lo que se puede pedir: la necesidad local, sin pasar el excedente de la otra sede. */
    public static function cantidadComparar(array $row, string $sede, float $tiempoPronostico): int
    {
        return min(
            self::necesidadLocal($row, $tiempoPronostico),
            self::excedenteSede($row, $sede, $tiempoPronostico)
        );
    }

    /**
     * Vende en la sede, existencia local en 0 y la sede comparada tiene excedente
     * después de reservar lo que ella misma necesita vender.
     */
    public static function esCompararSede(array $row, string $sede, float $tiempoPronostico): bool
    {
        if ($sede === '') {
            return false;
        }

        $vende = ((float) ($row['venta'] ?? 0)) > 0 || ((float) ($row['ventas_60d'] ?? 0)) > 0;

        return $vende
            && (int) ($row['existencia'] ?? 0) === 0
            && self::cantidadComparar($row, $sede, $tiempoPronostico) > 0;
    }

    /**
     * Vende en la sede, existencia local en 0 y el depósito (JRZ) tiene stock.
     * Se mantiene para la requisición personalizada, que compara contra el depósito.
     */
    public static function esCompararDeposito(array $row): bool
    {
        $deposito = (string) config('inventario.sede_central', 'JRZ');
        $vende = ((float) ($row['venta'] ?? 0)) > 0 || ((float) ($row['ventas_60d'] ?? 0)) > 0;

        return $vende
            && (int) ($row['existencia'] ?? 0) === 0
            && (int) (($row['stocks'][$deposito] ?? 0)) > 0;
    }

    public function categorias(Collection $rows): array
    {
        return $rows->pluck('categoria')
            ->filter(fn ($c) => trim((string) $c) !== '')
            ->unique()
            ->sort()
            ->values()
            ->all();
    }

    public function subcategorias(Collection $rows, ?string $categoria): array
    {
        $filtered = $rows;
        if ($categoria && $categoria !== 'Ninguno') {
            $filtered = $rows->filter(fn (array $r) => ($r['categoria'] ?? '') === $categoria);
        }

        return $filtered->pluck('subcategoria')
            ->filter(fn ($s) => trim((string) $s) !== '')
            ->unique()
            ->sort()
            ->values()
            ->all();
    }

    public function sedesOpc(Collection $rows): array
    {
        $sedes = [];
        foreach ($rows as $row) {
            if (($row['accion'] ?? '') !== 'HACER REQUISICION') {
                continue;
            }
            foreach ($this->parseOpcToSedes((string) ($row['opc'] ?? '')) as $sede) {
                $label = config('inventario.display.'.$sede, $sede);
                $sedes[$label] = true;
            }
        }

        $labels = array_keys($sedes);
        sort($labels, SORT_NATURAL | SORT_FLAG_CASE);

        return $labels;
    }

    public function accionesCombo(): array
    {
        return collect(config('inventario.acciones'))
            ->reject(fn ($a) => $a === 'SIN VENTA')
            ->prepend('Ninguno')
            ->push('COMPARAR CON SEDE')
            ->values()
            ->all();
    }

    /** @return array<int, string> */
    private function parseOpcToSedes(string $opc): array
    {
        $out = [];
        foreach (explode('+', $opc) as $chunk) {
            $part = trim($chunk);
            if ($part === '') {
                continue;
            }
            $sede = $this->sedeFromDisplay($part);
            if ($sede && ! in_array($sede, $out, true)) {
                $out[] = $sede;
            }
        }

        return $out;
    }

    private function filaSedeEnOpc(array $row, string $sedeLabel): bool
    {
        $target = $this->sedeFromDisplay($sedeLabel);
        if (! $target) {
            return false;
        }

        return in_array($target, $this->parseOpcToSedes((string) ($row['opc'] ?? '')), true);
    }

    private function sedeFromDisplay(string $display): ?string
    {
        $display = trim($display);
        foreach (config('inventario.display', []) as $key => $label) {
            if (strcasecmp($label, $display) === 0 || strcasecmp($key, $display) === 0) {
                return $key;
            }
        }

        return null;
    }
}
