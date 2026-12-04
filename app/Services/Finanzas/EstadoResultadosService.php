<?php

namespace App\Services\Finanzas;

use App\Models\FlujoCaja;
use App\Models\Nomina\NominaLiquidacionComision;
use App\Models\Nomina\NominaPeriodo;
use App\Services\GerencialDashboardService;
use App\Services\Nomina\PayrollSedeAreaTotals;
use Carbon\Carbon;
use Illuminate\Support\Facades\Schema;

class EstadoResultadosService
{
    public function __construct(
        private GerencialDashboardService $gerencial,
        private PayrollSedeAreaTotals $payroll,
    ) {}

    /**
     * @return array{
     *   desde: string,
     *   hasta: string,
     *   columnas: list<string>,
     *   ingresos: list<array<string, mixed>>,
     *   personal: list<array<string, mixed>>,
     *   secciones: list<array<string, mixed>>,
     *   otros_flujo: list<array<string, mixed>>,
     *   totales: array<string, mixed>,
     *   nota: string
     * }
     */
    public function armar(Carbon $desde, Carbon $hasta, ?string $sedeFiltro = null): array
    {
        $desde = $desde->copy()->startOfDay();
        $hasta = $hasta->copy()->startOfDay();
        $columnas = $this->columnas($sedeFiltro);
        $sedesVenta = array_values(array_filter(
            $columnas,
            fn ($c) => $c !== 'ADMON' && $c !== 'OTROS'
        ));

        $kpis = $sedesVenta === []
            ? []
            : $this->gerencial->kpisPorSede($desde, $hasta, $sedesVenta, false, null, null, null);

        $ventaBruta = $this->mapaVacio($columnas);
        $devoluciones = $this->mapaVacio($columnas);
        $ventaNeta = $this->mapaVacio($columnas);

        foreach ($sedesVenta as $sede) {
            $kpi = $kpis[$sede] ?? [];
            $bruta = round((float) ($kpi['ventas_brutas'] ?? 0), 2);
            $dev = round((float) ($kpi['devoluciones_usd'] ?? 0), 2);
            $neta = round((float) ($kpi['ventas_usd'] ?? ($bruta - $dev)), 2);
            $ventaBruta[$sede] = $bruta;
            $devoluciones[$sede] = $dev;
            $ventaNeta[$sede] = $neta;
        }
        $this->rellenarTotal($ventaBruta);
        $this->rellenarTotal($devoluciones);
        $this->rellenarTotal($ventaNeta);

        $ingresos = [
            $this->linea('ventas_brutas', 'VENTAS BRUTAS', $ventaBruta, $ventaNeta, false),
            $this->linea('devoluciones', 'DEVOLUCIONES EN VENTA', $this->negarMapa($devoluciones), $ventaNeta, false),
            $this->linea('ventas_netas', 'VENTAS NETAS', $ventaNeta, $ventaNeta, true),
        ];

        $personalMaps = $this->personalPorSede($desde, $hasta, $columnas);
        $personal = [
            $this->linea('nomina', 'NÓMINA (módulo nómina)', $personalMaps['nomina'], $ventaNeta, false),
            $this->linea('comisiones', 'COMISIONES VENTAS', $personalMaps['comisiones'], $ventaNeta, false),
            $this->linea('personal_total', 'TOTAL GASTOS DE PERSONAL (nómina+comisión)', $personalMaps['total'], $ventaNeta, true),
        ];

        $flujo = $this->agregarFlujoPorConcepto($desde, $hasta, $columnas);
        $config = config('estado_resultados.secciones', []);
        $secciones = [];
        $gastosAcum = $this->mapaVacio($columnas);

        foreach ($config as $sec) {
            $lineasSec = [];
            $subtotal = $this->mapaVacio($columnas);
            foreach ($sec['lineas'] as $def) {
                $montos = $flujo['por_clave'][$def['clave']] ?? $this->mapaVacio($columnas);
                $lineasSec[] = $this->linea($def['clave'], $def['concepto'], $montos, $ventaNeta, false);
                $this->sumarMapa($subtotal, $montos);
                $this->sumarMapa($gastosAcum, $montos);
            }
            $lineasSec[] = $this->linea(
                $sec['clave'].'_total',
                'TOTAL '.$sec['titulo'],
                $subtotal,
                $ventaNeta,
                true
            );
            $secciones[] = [
                'clave' => $sec['clave'],
                'titulo' => $sec['titulo'],
                'lineas' => $lineasSec,
            ];
        }

        $otrosLineas = [];
        foreach ($flujo['otros_detalle'] ?? [] as $det) {
            $otrosLineas[] = $this->linea(
                'otro_'.$det['codigo'],
                $det['etiqueta'],
                $det['montos'],
                $ventaNeta,
                false
            );
            $this->sumarMapa($gastosAcum, $det['montos']);
        }
        $otros = $flujo['otros'] ?? $this->mapaVacio($columnas);
        if (($otros['_TOTAL'] ?? 0) > 0.009 && $otrosLineas === []) {
            $otrosLineas[] = $this->linea('otros_flujo', 'OTROS EGRESOS (sin mapear)', $otros, $ventaNeta, false);
            $this->sumarMapa($gastosAcum, $otros);
        }

        $this->sumarMapa($gastosAcum, $personalMaps['total']);
        $this->rellenarTotal($gastosAcum);

        $resultado = $this->mapaVacio($columnas);
        foreach ($columnas as $col) {
            $resultado[$col] = round(($ventaNeta[$col] ?? 0) - ($gastosAcum[$col] ?? 0), 2);
        }
        $this->rellenarTotal($resultado);

        return [
            'desde' => $desde->toDateString(),
            'hasta' => $hasta->toDateString(),
            'columnas' => $columnas,
            'ingresos' => $ingresos,
            'personal' => $personal,
            'secciones' => $secciones,
            'otros_flujo' => $otrosLineas,
            'totales' => [
                'venta_neta' => $this->linea('tn', 'TOTAL INGRESOS (venta neta)', $ventaNeta, $ventaNeta, true),
                'gastos' => $this->linea('tg', 'TOTAL GASTOS (sin costo de ventas)', $gastosAcum, $ventaNeta, true),
                'resultado' => $this->linea('tr', 'RESULTADO OPERACIONAL (sin costo de ventas)', $resultado, $ventaNeta, true),
            ],
            'nota' => 'ER intermedio automático: ventas (FAC/DEV), gastos de flujo mapeados y nómina/comisiones del módulo. No incluye costo de ventas (inventario/compras/fletes) ni fracciones contables del Excel.',
        ];
    }

    /**
     * @return list<string>
     */
    public function columnas(?string $sedeFiltro = null): array
    {
        $sedes = array_values(array_unique(array_map(
            'strtoupper',
            config('inventario.sedes_gerencial', [])
        )));
        $extras = ['ADMON'];
        if ($sedeFiltro) {
            $f = $this->normalizarSede($sedeFiltro);
            if (in_array($f, $sedes, true) || $f === 'ADMON') {
                return [$f];
            }

            return [$f];
        }

        return array_values(array_unique([...$sedes, ...$extras]));
    }

    /**
     * @param  list<string>  $columnas
     * @return array{nomina: array<string, float>, comisiones: array<string, float>, total: array<string, float>}
     */
    private function personalPorSede(Carbon $desde, Carbon $hasta, array $columnas): array
    {
        $nomina = $this->mapaVacio($columnas);
        $comisiones = $this->mapaVacio($columnas);
        $total = $this->mapaVacio($columnas);

        if (! Schema::hasTable('nomina_periodos')) {
            return compact('nomina', 'comisiones', 'total');
        }

        $periodos = NominaPeriodo::query()
            ->whereDate('fecha_fin', '>=', $desde->toDateString())
            ->whereDate('fecha_inicio', '<=', $hasta->toDateString())
            ->with(['registros.empleado.sedeCatalogo'])
            ->get();

        $tasa = 1.0;
        foreach ($periodos as $periodo) {
            $regs = $periodo->registros ?? collect();
            $liqs = Schema::hasTable('nomina_liquidaciones_comision')
                ? NominaLiquidacionComision::query()
                    ->with('empleado.sedeCatalogo')
                    ->where('periodo_id', $periodo->id)
                    ->when(
                        method_exists(NominaLiquidacionComision::class, 'scopeVisibles'),
                        fn ($q) => $q->visibles()
                    )
                    ->get()
                : collect();

            $grupos = $this->payroll->gastosPersonal($regs, $liqs, $tasa);
            foreach ($grupos as $g) {
                $col = $this->columnaDesdeGrupo($g, $columnas);
                if ($col === null) {
                    continue;
                }
                $n = round((float) ($g['total_nomina'] ?? 0), 2);
                $c = round((float) ($g['total_comisiones'] ?? 0), 2);
                $nomina[$col] = round(($nomina[$col] ?? 0) + $n, 2);
                $comisiones[$col] = round(($comisiones[$col] ?? 0) + $c, 2);
                $total[$col] = round(($total[$col] ?? 0) + $n + $c, 2);
            }
        }

        $this->rellenarTotal($nomina);
        $this->rellenarTotal($comisiones);
        $this->rellenarTotal($total);

        return compact('nomina', 'comisiones', 'total');
    }

    /**
     * @param  array<string, mixed>  $grupo
     * @param  list<string>  $columnas
     */
    private function columnaDesdeGrupo(array $grupo, array $columnas): ?string
    {
        $tipo = (string) ($grupo['tipo'] ?? '');
        $clave = (string) ($grupo['clave'] ?? '');
        $nombre = mb_strtoupper((string) ($grupo['nombre'] ?? ''), 'UTF-8');

        if ($tipo === 'AREA' || str_starts_with($clave, 'AREA|')) {
            return in_array('ADMON', $columnas, true) ? 'ADMON' : ($columnas[0] ?? null);
        }

        $codigo = $clave;
        if (str_contains($clave, '|')) {
            $codigo = substr($clave, strrpos($clave, '|') + 1);
        }
        $codigo = $this->normalizarSede($codigo);
        if (in_array($codigo, $columnas, true)) {
            return $codigo;
        }

        // Alias por nombre
        foreach ($columnas as $col) {
            if ($col === $nombre || str_contains($nombre, $col)) {
                return $col;
            }
        }

        return in_array('ADMON', $columnas, true) ? 'ADMON' : null;
    }

    /**
     * @param  list<string>  $columnas
     * @return array{
     *   por_clave: array<string, array<string, float>>,
     *   otros: array<string, float>,
     *   otros_detalle: list<array{codigo: string, etiqueta: string, montos: array<string, float>}>
     * }
     */
    private function agregarFlujoPorConcepto(Carbon $desde, Carbon $hasta, array $columnas): array
    {
        $porClave = [];
        $codigoAClave = [];
        foreach (config('estado_resultados.secciones', []) as $sec) {
            foreach ($sec['lineas'] as $linea) {
                $porClave[$linea['clave']] = $this->mapaVacio($columnas);
                foreach ($linea['codigos'] as $cod) {
                    $codigoAClave[$this->normCodigo($cod)] = $linea['clave'];
                }
            }
        }
        $excluidos = array_map(fn ($c) => $this->normCodigo($c), config('estado_resultados.excluidos', []));
        $otros = $this->mapaVacio($columnas);
        $otrosPorCodigo = [];

        if (! Schema::hasTable('flujo_cajas')) {
            return ['por_clave' => $porClave, 'otros' => $otros, 'otros_detalle' => []];
        }

        $select = ['sede', 'tipo_gasto', 'monto_usd'];

        $rows = FlujoCaja::query()
            ->vigentes()
            ->where('oculto', false)
            ->where('tipo', 'egreso')
            ->whereBetween('fecha', [$desde->toDateString(), $hasta->toDateString()])
            ->get($select);

        $soloUna = count($columnas) === 1 ? $columnas[0] : null;

        foreach ($rows as $row) {
            $tipoGasto = trim((string) ($row->tipo_gasto ?? ''));
            $codigo = $this->codigoDeTipoGasto($tipoGasto);
            if ($codigo !== '' && in_array($codigo, $excluidos, true)) {
                continue;
            }

            $monto = round((float) ($row->monto_usd ?? 0), 2);
            if (abs($monto) < 0.005) {
                continue;
            }

            $sede = $this->normalizarSede((string) ($row->sede ?? ''));
            if ($sede === '') {
                $sede = 'ADMON';
            }
            if ($soloUna !== null) {
                if ($sede !== $soloUna) {
                    continue;
                }
            } elseif (! in_array($sede, $columnas, true)) {
                $sede = in_array('ADMON', $columnas, true) ? 'ADMON' : ($columnas[0] ?? 'ADMON');
            }

            $clave = $codigo !== '' ? ($codigoAClave[$codigo] ?? null) : null;
            if ($clave === null) {
                $otros[$sede] = round(($otros[$sede] ?? 0) + $monto, 2);
                $ck = $codigo !== '' ? $codigo : '_sin';
                if (! isset($otrosPorCodigo[$ck])) {
                    $otrosPorCodigo[$ck] = [
                        'codigo' => $ck,
                        'etiqueta' => $tipoGasto !== '' ? $tipoGasto : 'SIN TIPO DE GASTO',
                        'montos' => $this->mapaVacio($columnas),
                    ];
                }
                $otrosPorCodigo[$ck]['montos'][$sede] = round(
                    ($otrosPorCodigo[$ck]['montos'][$sede] ?? 0) + $monto,
                    2
                );
                continue;
            }
            $porClave[$clave][$sede] = round(($porClave[$clave][$sede] ?? 0) + $monto, 2);
        }

        foreach ($porClave as &$mapa) {
            $this->rellenarTotal($mapa);
        }
        unset($mapa);
        $this->rellenarTotal($otros);

        $otrosDetalle = [];
        foreach ($otrosPorCodigo as $det) {
            $this->rellenarTotal($det['montos']);
            $otrosDetalle[] = $det;
        }
        usort($otrosDetalle, fn ($a, $b) => ($b['montos']['_TOTAL'] <=> $a['montos']['_TOTAL']));

        return ['por_clave' => $porClave, 'otros' => $otros, 'otros_detalle' => $otrosDetalle];
    }

    private function codigoDeTipoGasto(string $tipoGasto): string
    {
        if (preg_match('/^(\d+)/', trim($tipoGasto), $m)) {
            return $this->normCodigo($m[1]);
        }

        return '';
    }

    private function normCodigo(string $codigo): string
    {
        return trim($codigo);
    }

    private function normalizarSede(string $sede): string
    {
        $s = mb_strtoupper(trim($sede), 'UTF-8');
        $s = str_replace(['Á', 'É', 'Í', 'Ó', 'Ú'], ['A', 'E', 'I', 'O', 'U'], $s);
        if (in_array($s, ['ADMIN', 'ADMINISTRACION', 'ADMON', 'ADMINISTRACIÓN'], true)) {
            return 'ADMON';
        }
        if ($s === 'DEPÓSITO' || $s === 'DEPOSITO') {
            return 'ADMON';
        }

        return $s;
    }

    /**
     * @param  list<string>  $columnas
     * @return array<string, float>
     */
    private function mapaVacio(array $columnas): array
    {
        $m = ['_TOTAL' => 0.0];
        foreach ($columnas as $c) {
            $m[$c] = 0.0;
        }

        return $m;
    }

    /** @param  array<string, float>  $mapa */
    private function rellenarTotal(array &$mapa): void
    {
        $sum = 0.0;
        foreach ($mapa as $k => $v) {
            if ($k === '_TOTAL') {
                continue;
            }
            $sum += (float) $v;
        }
        $mapa['_TOTAL'] = round($sum, 2);
    }

    /**
     * @param  array<string, float>  $destino
     * @param  array<string, float>  $fuente
     */
    private function sumarMapa(array &$destino, array $fuente): void
    {
        foreach ($fuente as $k => $v) {
            if ($k === '_TOTAL') {
                continue;
            }
            $destino[$k] = round(($destino[$k] ?? 0) + (float) $v, 2);
        }
        $this->rellenarTotal($destino);
    }

    /**
     * @param  array<string, float>  $mapa
     * @return array<string, float>
     */
    private function negarMapa(array $mapa): array
    {
        $out = [];
        foreach ($mapa as $k => $v) {
            $out[$k] = round(-1 * (float) $v, 2);
        }

        return $out;
    }

    /**
     * @param  array<string, float>  $montos
     * @param  array<string, float>  $basePct
     * @return array<string, mixed>
     */
    private function linea(string $clave, string $concepto, array $montos, array $basePct, bool $esTotal): array
    {
        $pcts = [];
        foreach ($montos as $k => $v) {
            $base = (float) ($basePct[$k] ?? 0);
            $pcts[$k] = $base > 0.009 ? round(((float) $v / $base) * 100, 2) : null;
        }

        return [
            'clave' => $clave,
            'concepto' => $concepto,
            'montos' => $montos,
            'pcts' => $pcts,
            'es_total' => $esTotal,
        ];
    }
}
