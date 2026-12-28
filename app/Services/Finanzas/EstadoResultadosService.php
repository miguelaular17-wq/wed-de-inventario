<?php

namespace App\Services\Finanzas;

use App\Models\FlujoCaja;
use App\Models\Nomina\NominaLiquidacionComision;
use App\Models\Nomina\NominaPeriodo;
use App\Services\GerencialDashboardService;
use App\Services\Nomina\PayrollSedeAreaTotals;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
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
     *   bloques: list<array{clave: string, titulo: ?string, lineas: list<array<string, mixed>>}>,
     *   nota: string
     * }
     */
    public function armar(Carbon $desde, Carbon $hasta, ?string $sedeFiltro = null): array
    {
        $desde = $desde->copy()->startOfDay();
        $hasta = $hasta->copy()->startOfDay();
        $columnas = $this->columnas($sedeFiltro);
        $sedesProrrateo = array_values(array_unique(array_map(
            'strtoupper',
            config('inventario.sedes_gerencial', [])
        )));
        $sedesVenta = array_values(array_filter(
            $columnas,
            fn ($c) => ! $this->esColumnaNoSede($c)
        ));
        $sedesKpi = array_values(array_unique([...$sedesProrrateo, ...$sedesVenta]));

        $kpis = $sedesKpi === []
            ? []
            : $this->gerencial->kpisPorSede($desde, $hasta, $sedesKpi, false, null, null, null);

        $ventaBruta = $this->mapaVacio($columnas);
        $devoluciones = $this->mapaVacio($columnas);
        $ventaNeta = $this->mapaVacio($columnas);
        $ventaNetaProrrateo = [];
        foreach ($sedesProrrateo as $sede) {
            $ventaNetaProrrateo[$sede] = 0.0;
        }

        foreach ($sedesKpi as $sede) {
            $kpi = $kpis[$sede] ?? [];
            $bruta = round((float) ($kpi['ventas_brutas'] ?? 0), 2);
            $dev = round((float) ($kpi['devoluciones_usd'] ?? 0), 2);
            $neta = round((float) ($kpi['ventas_usd'] ?? ($bruta - $dev)), 2);
            if (in_array($sede, $columnas, true)) {
                $ventaBruta[$sede] = $bruta;
                $devoluciones[$sede] = $dev;
                $ventaNeta[$sede] = $neta;
            }
            if (isset($ventaNetaProrrateo[$sede])) {
                $ventaNetaProrrateo[$sede] = $neta;
            }
        }
        $this->rellenarTotal($ventaBruta);
        $this->rellenarTotal($devoluciones);
        $this->rellenarTotal($ventaNeta);

        $flujo = $this->agregarFlujoPorConcepto($desde, $hasta, $columnas);
        $personalMaps = $this->personalPorSede($desde, $hasta, $columnas, $ventaNetaProrrateo);

        $bloques = [];

        // 1) INGRESOS OPERACIONALES
        $ingresosLineas = [
            $this->linea('ventas_brutas', 'VENTAS BRUTAS', $ventaBruta, $ventaNeta, false),
            $this->linea('devoluciones', 'DEVOLUCIONES EN VENTA', $this->negarMapa($devoluciones), $ventaNeta, false),
            $this->linea('ventas_netas', 'VENTAS NETAS', $ventaNeta, $ventaNeta, true),
            $this->linea('total_ingresos', 'TOTAL INGRESOS OPERACIONALES', $ventaNeta, $ventaNeta, true),
        ];
        $bloques[] = ['clave' => 'ingresos', 'titulo' => 'INGRESOS OPERACIONALES', 'lineas' => $ingresosLineas];

        // 2) COSTO DE VENTAS
        [$invInicial, $invFinal] = $this->inventariosManuales($desde->format('Y-m'), $columnas);
        $trasladosCosto = $this->trasladosCostoPorSede($desde, $hasta, $columnas);
        $costoDefs = config('estado_resultados.costo_ventas', []);
        $costoLineas = [
            $this->linea('inventario_inicial', 'INVENTARIO INICIAL', $invInicial, $ventaNeta, false),
        ];
        $mercanciaDisp = $this->mapaVacio($columnas);
        $this->sumarMapa($mercanciaDisp, $invInicial);
        foreach ($costoDefs as $def) {
            $clave = (string) ($def['clave'] ?? '');
            // Cada ficha usa su tipo_gasto del flujo (001, 018, 007, 058).
            // En compra_mercancia además se suman solo traslados que ENTRAN a la sede.
            $montos = $flujo['por_clave'][$clave] ?? $this->mapaVacio($columnas);
            if ($clave === 'compra_mercancia') {
                $this->sumarMapa($montos, $trasladosCosto);
            }
            $costoLineas[] = $this->linea($clave, $def['concepto'], $montos, $ventaNeta, false);
            $this->sumarMapa($mercanciaDisp, $montos);
        }
        $costoLineas[] = $this->linea('mercancia_disponible', 'MERCANCÍA DISPONIBLE PARA LA VENTA', $mercanciaDisp, $ventaNeta, true);
        $costoLineas[] = $this->linea('inventario_final', 'INVENTARIO FINAL', $invFinal, $ventaNeta, false);

        $totalCosto = $this->mapaVacio($columnas);
        foreach ($columnas as $col) {
            $totalCosto[$col] = round(($mercanciaDisp[$col] ?? 0) - ($invFinal[$col] ?? 0), 2);
        }
        $this->rellenarTotal($totalCosto);
        $costoLineas[] = $this->linea('total_costo_ventas', 'TOTAL COSTOS DE VENTAS', $totalCosto, $ventaNeta, true);
        $bloques[] = ['clave' => 'costo_ventas', 'titulo' => 'COSTO DE VENTAS', 'lineas' => $costoLineas];

        // 3) RESULTADO BRUTO
        $resultadoBruto = $this->mapaVacio($columnas);
        foreach ($columnas as $col) {
            $resultadoBruto[$col] = round(($ventaNeta[$col] ?? 0) - ($totalCosto[$col] ?? 0), 2);
        }
        $this->rellenarTotal($resultadoBruto);
        $bloques[] = [
            'clave' => 'resultado_bruto',
            'titulo' => null,
            'lineas' => [
                $this->linea('resultado_bruto', 'RESULTADO BRUTO EN OPERACIONES', $resultadoBruto, $ventaNeta, true),
            ],
        ];

        $gastosOperacionales = $this->mapaVacio($columnas);

        // 4) GASTOS OPERATIVOS (+ resto de secciones de config, con personal especial)
        foreach (config('estado_resultados.secciones', []) as $sec) {
            $lineasSec = [];

            if (($sec['clave'] ?? '') === 'gastos_personal_extra') {
                // Orden Excel: nómina sede → comisiones sede → fracción áreas → extras flujo → vac/liq
                $nominaOperativa = $personalMaps['nomina_sede'];
                $comisionesVentas = $personalMaps['comisiones_sede'];
                $fraccionAreas = $this->mapaVacio($columnas);
                $this->sumarMapa($fraccionAreas, $personalMaps['nomina_areas']);
                $this->sumarMapa($fraccionAreas, $personalMaps['comisiones_areas']);

                $lineasSec[] = $this->linea('nomina_operativa', 'NÓMINA OPERATIVA', $nominaOperativa, $ventaNeta, false);
                $lineasSec[] = $this->linea('comisiones_ventas', 'COMISIONES VENTAS', $comisionesVentas, $ventaNeta, false);
                $lineasSec[] = $this->linea('fraccion_nomina_admin', 'FRACCIÓN NÓMINA ADMINISTRATIVA', $fraccionAreas, $ventaNeta, false);
                $this->sumarMapa($gastosOperacionales, $nominaOperativa);
                $this->sumarMapa($gastosOperacionales, $comisionesVentas);
                $this->sumarMapa($gastosOperacionales, $fraccionAreas);
            }

            $subtotal = $this->mapaVacio($columnas);
            foreach ($sec['lineas'] as $def) {
                $montos = $flujo['por_clave'][$def['clave']] ?? $this->mapaVacio($columnas);
                $lineasSec[] = $this->linea($def['clave'], $def['concepto'], $montos, $ventaNeta, false);
                $this->sumarMapa($subtotal, $montos);
                $this->sumarMapa($gastosOperacionales, $montos);
            }

            if (($sec['clave'] ?? '') === 'gastos_personal_extra') {
                $vac = $flujo['por_clave']['vacaciones_motivo'] ?? $this->mapaVacio($columnas);
                $liq = $flujo['por_clave']['liquidaciones_motivo'] ?? $this->mapaVacio($columnas);
                // Insertar vacaciones/liquidaciones después de agasajos (posición Excel):
                // ya van al final de extras de flujo; se anteponen a utilidades si hace falta.
                // Aquí se agregan explícitamente con el nombre del Excel.
                array_splice($lineasSec, 5, 0, [
                    $this->linea('vacaciones_motivo', 'VACACIONES EMPLEADO', $vac, $ventaNeta, false),
                    $this->linea('liquidaciones_motivo', 'LIQUIDACIONES EMPLEADOS', $liq, $ventaNeta, false),
                ]);
                $this->sumarMapa($subtotal, $vac);
                $this->sumarMapa($subtotal, $liq);
                $this->sumarMapa($gastosOperacionales, $vac);
                $this->sumarMapa($gastosOperacionales, $liq);
            }

            $lineasSec[] = $this->linea(
                $sec['clave'].'_total',
                'TOTAL '.$sec['titulo'],
                $this->sumarLineasMontos($lineasSec, $columnas),
                $ventaNeta,
                true
            );

            $bloques[] = [
                'clave' => $sec['clave'],
                'titulo' => $sec['titulo'],
                'lineas' => $lineasSec,
            ];
        }

        // 5) GASTOS FINANCIEROS (estructura Excel; montos pendientes de tesorería/extractos)
        $cero = $this->mapaVacio($columnas);
        $finLineas = [
            $this->linea('comisiones_bancarias', 'COMISIONES BANCARIAS', $cero, $ventaNeta, false),
            $this->linea('comisiones_cashea', 'COMISIONES CASHEA', $cero, $ventaNeta, false),
            $this->linea('comisiones_pos', 'COMISIONES PUNTO DE VENTA', $cero, $ventaNeta, false),
        ];
        $finTotal = $this->mapaVacio($columnas);
        $finLineas[] = $this->linea('gastos_financieros_total', 'TOTAL GASTOS FINANCIEROS', $finTotal, $ventaNeta, true);
        $bloques[] = ['clave' => 'gastos_financieros', 'titulo' => 'GASTOS FINANCIEROS', 'lineas' => $finLineas];

        // 6) DIFERENCIAL CAMBIARIO
        $difCompras = $flujo['diferencial_compras'] ?? $this->mapaVacio($columnas);
        $difVentas = $flujo['diferencial_ventas'] ?? $this->mapaVacio($columnas);
        $difTotal = $this->mapaVacio($columnas);
        $this->sumarMapa($difTotal, $difCompras);
        $this->sumarMapa($difTotal, $difVentas);
        $this->sumarMapa($gastosOperacionales, $difTotal);
        $difLineas = [
            $this->linea('dif_compras', 'DIFERENCIAL CAMBIARIO COMPRAS', $difCompras, $ventaNeta, false),
            $this->linea('dif_ventas', 'DIFERENCIAL CAMBIARIO VENTAS', $difVentas, $ventaNeta, false),
            $this->linea('dif_total', 'TOTAL DIFERENCIAL CAMBIARIO', $difTotal, $ventaNeta, true),
        ];
        $bloques[] = ['clave' => 'diferencial', 'titulo' => 'DIFERENCIAL CAMBIARIO', 'lineas' => $difLineas];

        // 7) Otros egresos sin mapear
        $otrosLineas = [];
        foreach ($flujo['otros_detalle'] ?? [] as $det) {
            $otrosLineas[] = $this->linea(
                'otro_'.$det['codigo'],
                $det['etiqueta'],
                $det['montos'],
                $ventaNeta,
                false
            );
            $this->sumarMapa($gastosOperacionales, $det['montos']);
        }
        if ($otrosLineas !== []) {
            $otrosTotal = $this->sumarLineasMontos($otrosLineas, $columnas);
            $otrosLineas[] = $this->linea('otros_total', 'TOTAL OTROS EGRESOS', $otrosTotal, $ventaNeta, true);
            $bloques[] = ['clave' => 'otros', 'titulo' => 'OTROS EGRESOS SIN MAPEAR', 'lineas' => $otrosLineas];
        }

        $this->rellenarTotal($gastosOperacionales);
        $bloques[] = [
            'clave' => 'total_gastos',
            'titulo' => null,
            'lineas' => [
                $this->linea('total_gastos_operacionales', 'TOTAL GASTOS OPERACIONALES', $gastosOperacionales, $ventaNeta, true),
            ],
        ];

        // 8) Reserva legal + resultado del periodo
        $reserva = $this->mapaVacio($columnas);
        $resultadoPeriodo = $this->mapaVacio($columnas);
        foreach ($columnas as $col) {
            $resultadoPeriodo[$col] = round(
                ($resultadoBruto[$col] ?? 0) - ($gastosOperacionales[$col] ?? 0) - ($reserva[$col] ?? 0),
                2
            );
        }
        $this->rellenarTotal($resultadoPeriodo);

        $bloques[] = [
            'clave' => 'cierre',
            'titulo' => null,
            'lineas' => [
                $this->linea('reserva_legal', 'APARTADO DE RESERVA LEGAL', $reserva, $ventaNeta, false),
                $this->linea('resultado_periodo', 'RESULTADO DEL PERIODO', $resultadoPeriodo, $ventaNeta, true),
            ],
        ];

        return [
            'desde' => $desde->toDateString(),
            'hasta' => $hasta->toDateString(),
            'columnas' => $columnas,
            'bloques' => $bloques,
            // Compatibilidad export/vistas antiguas
            'ingresos' => $ingresosLineas,
            'personal' => [],
            'secciones' => [],
            'otros_flujo' => $otrosLineas,
            'totales' => [
                'venta_neta' => $this->linea('tn', 'TOTAL INGRESOS OPERACIONALES', $ventaNeta, $ventaNeta, true),
                'gastos' => $this->linea('tg', 'TOTAL GASTOS OPERACIONALES', $gastosOperacionales, $ventaNeta, true),
                'resultado' => $this->linea('tr', 'RESULTADO DEL PERIODO', $resultadoPeriodo, $ventaNeta, true),
            ],
            'nota' => '',
        ];
    }

    /**
     * Bucket interno (no es sede ni columna): gastos sin sede o de administración.
     * Solo se suman en GRUPO PALACIO (_TOTAL).
     */
    public const COL_SIN_SEDE = '_SIN_SEDE';

    /**
     * Columnas visibles del ER = solo sedes operativas.
     * Admin no es sede: esos gastos van al total Grupo Palacio.
     *
     * @return list<string>
     */
    public function columnas(?string $sedeFiltro = null): array
    {
        $sedes = array_values(array_unique(array_map(
            'strtoupper',
            config('inventario.sedes_gerencial', [])
        )));
        if ($sedeFiltro) {
            $f = $this->normalizarSede($sedeFiltro);
            if ($this->esColumnaNoSede($f) || $f === '' || $f === 'ADMON') {
                // No hay vista "Admin"; el consolidado ya incluye esos gastos en Grupo Palacio.
                return $sedes;
            }

            return [$f];
        }

        return $sedes;
    }

    private function esColumnaNoSede(string $col): bool
    {
        return in_array($col, [self::COL_SIN_SEDE, 'ADMON', 'OTROS', '_TOTAL'], true);
    }

    /** Destino contable de un gasto: sede operativa o bucket Grupo Palacio. */
    private function columnaDeSedeGasto(string $sedeNorm, array $columnas): string
    {
        if ($sedeNorm === '' || $sedeNorm === 'ADMON' || $this->esColumnaNoSede($sedeNorm)) {
            return self::COL_SIN_SEDE;
        }
        if (in_array($sedeNorm, $columnas, true)) {
            return $sedeNorm;
        }

        return self::COL_SIN_SEDE;
    }

    /**
     * @param  list<string>  $columnas
     * @param  array<string, float>  $ventaNetaProrrateo
     * @return array{
     *   nomina_sede: array<string, float>,
     *   nomina_areas: array<string, float>,
     *   comisiones_sede: array<string, float>,
     *   comisiones_areas: array<string, float>,
     *   nomina: array<string, float>,
     *   comisiones: array<string, float>,
     *   total: array<string, float>
     * }
     */
    private function personalPorSede(Carbon $desde, Carbon $hasta, array $columnas, array $ventaNetaProrrateo): array
    {
        $nominaSede = $this->mapaVacio($columnas);
        $comisionesSede = $this->mapaVacio($columnas);
        $poolNominaAreas = 0.0;
        $poolComisionesAreas = 0.0;

        $vacio = [
            'nomina_sede' => $nominaSede,
            'nomina_areas' => $this->mapaVacio($columnas),
            'comisiones_sede' => $comisionesSede,
            'comisiones_areas' => $this->mapaVacio($columnas),
            'nomina' => $this->mapaVacio($columnas),
            'comisiones' => $this->mapaVacio($columnas),
            'total' => $this->mapaVacio($columnas),
        ];

        if (! Schema::hasTable('nomina_periodos')) {
            return $vacio;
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
                $n = round((float) ($g['total_nomina'] ?? 0), 2);
                $c = round((float) ($g['total_comisiones'] ?? 0), 2);
                if (abs($n) < 0.005 && abs($c) < 0.005) {
                    continue;
                }

                if ($this->grupoEsArea($g)) {
                    $poolNominaAreas = round($poolNominaAreas + $n, 2);
                    $poolComisionesAreas = round($poolComisionesAreas + $c, 2);

                    continue;
                }

                $col = $this->columnaSedeDeGrupo($g, $columnas);
                if ($col === null) {
                    continue;
                }
                $nominaSede[$col] = round(($nominaSede[$col] ?? 0) + $n, 2);
                $comisionesSede[$col] = round(($comisionesSede[$col] ?? 0) + $c, 2);
            }
        }

        $nominaAreas = $this->prorratearPoolPorVentas($poolNominaAreas, $ventaNetaProrrateo, $columnas);
        $comisionesAreas = $this->prorratearPoolPorVentas($poolComisionesAreas, $ventaNetaProrrateo, $columnas);

        $this->rellenarTotal($nominaSede);
        $this->rellenarTotal($comisionesSede);

        $nomina = $this->mapaVacio($columnas);
        $comisiones = $this->mapaVacio($columnas);
        $total = $this->mapaVacio($columnas);
        $this->sumarMapa($nomina, $nominaSede);
        $this->sumarMapa($nomina, $nominaAreas);
        $this->sumarMapa($comisiones, $comisionesSede);
        $this->sumarMapa($comisiones, $comisionesAreas);
        $this->sumarMapa($total, $nomina);
        $this->sumarMapa($total, $comisiones);

        return [
            'nomina_sede' => $nominaSede,
            'nomina_areas' => $nominaAreas,
            'comisiones_sede' => $comisionesSede,
            'comisiones_areas' => $comisionesAreas,
            'nomina' => $nomina,
            'comisiones' => $comisiones,
            'total' => $total,
        ];
    }

    /** @param  array<string, mixed>  $grupo */
    private function grupoEsArea(array $grupo): bool
    {
        $tipo = (string) ($grupo['tipo'] ?? '');
        $clave = (string) ($grupo['clave'] ?? '');

        return $tipo === 'AREA' || str_starts_with($clave, 'AREA|');
    }

    /**
     * @param  array<string, mixed>  $grupo
     * @param  list<string>  $columnas
     */
    private function columnaSedeDeGrupo(array $grupo, array $columnas): ?string
    {
        $clave = (string) ($grupo['clave'] ?? '');
        $nombre = mb_strtoupper((string) ($grupo['nombre'] ?? ''), 'UTF-8');

        $codigo = $clave;
        if (str_contains($clave, '|')) {
            $codigo = substr($clave, strrpos($clave, '|') + 1);
        }
        $codigo = $this->normalizarSede($codigo);
        if (in_array($codigo, $columnas, true)) {
            return $codigo;
        }

        foreach ($columnas as $col) {
            if ($this->esColumnaNoSede($col)) {
                continue;
            }
            if ($col === $nombre || str_contains($nombre, $col) || str_contains($col, $nombre)) {
                return $col;
            }
        }

        return null;
    }

    /**
     * @param  array<string, float>  $ventaNetaProrrateo
     * @param  list<string>  $columnas
     * @return array<string, float>
     */
    private function prorratearPoolPorVentas(float $pool, array $ventaNetaProrrateo, array $columnas): array
    {
        $out = $this->mapaVacio($columnas);
        if (abs($pool) < 0.005) {
            return $out;
        }

        $sedesPeso = array_values(array_filter(
            array_keys($ventaNetaProrrateo),
            fn ($c) => ! $this->esColumnaNoSede((string) $c)
        ));
        if ($sedesPeso === []) {
            $sedesPeso = array_values(array_filter(
                $columnas,
                fn ($c) => ! $this->esColumnaNoSede($c)
            ));
        }
        if ($sedesPeso === []) {
            // Sin sedes operativas: el pool entra solo a Grupo Palacio.
            $out[self::COL_SIN_SEDE] = round($pool, 2);
            $this->rellenarTotal($out);

            return $out;
        }

        $pesos = [];
        $sumaPesos = 0.0;
        foreach ($sedesPeso as $sede) {
            $peso = max(0.0, (float) ($ventaNetaProrrateo[$sede] ?? 0));
            $pesos[$sede] = $peso;
            $sumaPesos += $peso;
        }

        $repartoCompleto = [];
        if ($sumaPesos < 0.01) {
            $igual = round($pool / count($sedesPeso), 2);
            $acum = 0.0;
            foreach ($sedesPeso as $i => $sede) {
                if ($i === count($sedesPeso) - 1) {
                    $repartoCompleto[$sede] = round($pool - $acum, 2);
                } else {
                    $repartoCompleto[$sede] = $igual;
                    $acum = round($acum + $igual, 2);
                }
            }
        } else {
            $partes = [];
            $asignado = 0.0;
            foreach ($sedesPeso as $sede) {
                $raw = ($pool * $pesos[$sede]) / $sumaPesos;
                $entero = floor($raw * 100) / 100;
                $partes[$sede] = ['monto' => $entero, 'frac' => $raw - $entero];
                $asignado = round($asignado + $entero, 2);
            }
            $restanteCents = (int) round(($pool - $asignado) * 100);
            uasort($partes, fn ($a, $b) => $b['frac'] <=> $a['frac']);
            foreach (array_keys($partes) as $sede) {
                if ($restanteCents === 0) {
                    break;
                }
                $delta = $restanteCents > 0 ? 0.01 : -0.01;
                $partes[$sede]['monto'] = round($partes[$sede]['monto'] + $delta, 2);
                $restanteCents += $restanteCents > 0 ? -1 : 1;
            }
            foreach ($partes as $sede => $p) {
                $repartoCompleto[$sede] = round((float) $p['monto'], 2);
            }
        }

        foreach ($repartoCompleto as $sede => $monto) {
            if (in_array($sede, $columnas, true)) {
                $out[$sede] = $monto;
            }
        }
        $this->rellenarTotal($out);

        return $out;
    }

    /**
     * @param  list<string>  $columnas
     * @return array{
     *   por_clave: array<string, array<string, float>>,
     *   otros: array<string, float>,
     *   otros_detalle: list<array{codigo: string, etiqueta: string, montos: array<string, float>}>,
     *   diferencial_compras: array<string, float>,
     *   diferencial_ventas: array<string, float>
     * }
     */
    private function agregarFlujoPorConcepto(Carbon $desde, Carbon $hasta, array $columnas): array
    {
        $porClave = [
            'vacaciones_motivo' => $this->mapaVacio($columnas),
            'liquidaciones_motivo' => $this->mapaVacio($columnas),
        ];
        $codigoAClave = [];
        $tipoAClave = [];

        foreach (config('estado_resultados.costo_ventas', []) as $linea) {
            $this->registrarFichaTipoGasto($linea, $columnas, $porClave, $codigoAClave, $tipoAClave);
        }
        foreach (config('estado_resultados.secciones', []) as $sec) {
            foreach ($sec['lineas'] as $linea) {
                $this->registrarFichaTipoGasto($linea, $columnas, $porClave, $codigoAClave, $tipoAClave);
            }
        }
        // Excel: vacaciones = motivo VACACIONAL y/o tipo 026 - VACACIONES PERSONAL
        $codigoAClave['026'] = 'vacaciones_motivo';
        foreach (config('finanzas_tipos_gasto.tipos_gasto', []) as $label) {
            if ($this->codigoDeTipoGasto((string) $label) === '026') {
                $tipoAClave[$this->normTipo((string) $label)] = 'vacaciones_motivo';
            }
        }

        $excluidos = array_map(fn ($c) => $this->normCodigo($c), config('estado_resultados.excluidos', []));
        $codigosConocidos = array_keys($codigoAClave);
        usort($codigosConocidos, fn ($a, $b) => strlen((string) $b) <=> strlen((string) $a));

        $otros = $this->mapaVacio($columnas);
        $otrosPorCodigo = [];
        $difCompras = $this->mapaVacio($columnas);
        $difVentas = $this->mapaVacio($columnas);

        if (! Schema::hasTable('flujo_cajas')) {
            return [
                'por_clave' => $porClave,
                'otros' => $otros,
                'otros_detalle' => [],
                'diferencial_compras' => $difCompras,
                'diferencial_ventas' => $difVentas,
            ];
        }

        $select = ['sede', 'tipo_gasto', 'monto_usd', 'motivo', 'diferencial_cambiario', 'tipo', 'categoria_egreso'];

        $rows = FlujoCaja::query()
            ->vigentes()
            ->where('oculto', false)
            ->whereBetween('fecha', [$desde->toDateString(), $hasta->toDateString()])
            ->get($select);

        $soloUna = count($columnas) === 1 ? $columnas[0] : null;

        foreach ($rows as $row) {
            $sedeNorm = $this->normalizarSede((string) ($row->sede ?? ''));
            $sede = $this->columnaDeSedeGasto($sedeNorm, $columnas);
            if ($soloUna !== null) {
                // Vista por sede: no incluye admin/sin sede (solo Grupo Palacio consolidado).
                if ($sede !== $soloUna) {
                    continue;
                }
            }

            $dif = round((float) ($row->diferencial_cambiario ?? 0), 2);
            if (abs($dif) >= 0.005) {
                $tipoMov = strtolower((string) ($row->tipo ?? ''));
                if ($tipoMov === 'ingreso') {
                    $difVentas[$sede] = round(($difVentas[$sede] ?? 0) + $dif, 2);
                } else {
                    $difCompras[$sede] = round(($difCompras[$sede] ?? 0) + $dif, 2);
                }
            }

            if (strtolower((string) ($row->tipo ?? '')) !== 'egreso') {
                continue;
            }

            $monto = round((float) ($row->monto_usd ?? 0), 2);
            if (abs($monto) < 0.005) {
                continue;
            }

            $motivo = mb_strtoupper(trim((string) ($row->motivo ?? '')), 'UTF-8');
            if ($motivo !== '' && (str_contains($motivo, 'VACACIONAL') || str_contains($motivo, 'VACACION'))) {
                $porClave['vacaciones_motivo'][$sede] = round(($porClave['vacaciones_motivo'][$sede] ?? 0) + $monto, 2);

                continue;
            }
            if ($motivo !== '' && str_contains($motivo, 'LIQUIDACION')) {
                $porClave['liquidaciones_motivo'][$sede] = round(($porClave['liquidaciones_motivo'][$sede] ?? 0) + $monto, 2);

                continue;
            }

            $tipoGasto = trim((string) ($row->tipo_gasto ?? ''));
            $codigo = $this->codigoDeTipoGasto($tipoGasto, $codigosConocidos);
            if ($codigo !== '' && in_array($codigo, $excluidos, true)) {
                continue;
            }

            $clave = $tipoAClave[$this->normTipo($tipoGasto)]
                ?? ($codigo !== '' ? ($codigoAClave[$codigo] ?? null) : null);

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
        $this->rellenarTotal($difCompras);
        $this->rellenarTotal($difVentas);

        $otrosDetalle = [];
        foreach ($otrosPorCodigo as $det) {
            $this->rellenarTotal($det['montos']);
            $otrosDetalle[] = $det;
        }
        usort($otrosDetalle, fn ($a, $b) => ($b['montos']['_TOTAL'] <=> $a['montos']['_TOTAL']));

        return [
            'por_clave' => $porClave,
            'otros' => $otros,
            'otros_detalle' => $otrosDetalle,
            'diferencial_compras' => $difCompras,
            'diferencial_ventas' => $difVentas,
        ];
    }

    /**
     * Registra una ficha del Excel: suma todos los tipo_gasto (código + etiqueta catálogo).
     *
     * @param  array{clave: string, concepto: string, codigos: list<string>, tipos?: list<string>}  $linea
     * @param  list<string>  $columnas
     * @param  array<string, array<string, float>>  $porClave
     * @param  array<string, string>  $codigoAClave
     * @param  array<string, string>  $tipoAClave
     */
    private function registrarFichaTipoGasto(
        array $linea,
        array $columnas,
        array &$porClave,
        array &$codigoAClave,
        array &$tipoAClave
    ): void {
        $clave = (string) $linea['clave'];
        if (! isset($porClave[$clave])) {
            $porClave[$clave] = $this->mapaVacio($columnas);
        }

        foreach ($linea['codigos'] ?? [] as $cod) {
            $c = $this->normCodigo((string) $cod);
            if ($c === '') {
                continue;
            }
            $codigoAClave[$c] = $clave;
            foreach (config('finanzas_tipos_gasto.tipos_gasto', []) as $label) {
                if ($this->codigoDeTipoGasto((string) $label) === $c) {
                    $tipoAClave[$this->normTipo((string) $label)] = $clave;
                }
            }
        }
        foreach ($linea['tipos'] ?? [] as $tipo) {
            $tipoAClave[$this->normTipo((string) $tipo)] = $clave;
        }
    }

    /**
     * @param  list<array<string, mixed>>  $lineas
     * @param  list<string>  $columnas
     * @return array<string, float>
     */
    private function sumarLineasMontos(array $lineas, array $columnas): array
    {
        $out = $this->mapaVacio($columnas);
        foreach ($lineas as $l) {
            if (! empty($l['es_total'])) {
                continue;
            }
            $this->sumarMapa($out, $l['montos'] ?? []);
        }

        return $out;
    }

    /**
     * Extrae el código del tipo_gasto. Si hay lista de códigos conocidos,
     * prioriza el más largo (0141 antes que 014).
     *
     * @param  list<string>  $codigosConocidos
     */
    private function codigoDeTipoGasto(string $tipoGasto, array $codigosConocidos = []): string
    {
        $t = trim($tipoGasto);
        if ($t === '') {
            return '';
        }

        foreach ($codigosConocidos as $cod) {
            $cod = (string) $cod;
            if ($cod !== '' && (str_starts_with($t, $cod.' ') || str_starts_with($t, $cod.'-') || $t === $cod)) {
                return $this->normCodigo($cod);
            }
        }

        if (preg_match('/^(\d+)/', $t, $m)) {
            return $this->normCodigo($m[1]);
        }

        return '';
    }

    private function normCodigo(string $codigo): string
    {
        return trim($codigo);
    }

    private function normTipo(string $tipo): string
    {
        $t = mb_strtoupper(trim($tipo), 'UTF-8');
        $t = str_replace(['Á', 'É', 'Í', 'Ó', 'Ú', 'Ñ'], ['A', 'E', 'I', 'O', 'U', 'N'], $t);
        $t = preg_replace('/\s+/', ' ', $t) ?? $t;

        return $t;
    }

    private function normalizarSede(string $sede): string
    {
        $s = mb_strtoupper(trim($sede), 'UTF-8');
        $s = str_replace(['Á', 'É', 'Í', 'Ó', 'Ú'], ['A', 'E', 'I', 'O', 'U'], $s);
        if (in_array($s, ['ADMIN', 'ADMINISTRACION', 'ADMON', 'ADMINISTRACIÓN'], true)) {
            return 'ADMON';
        }
        if ($s === 'DEPÓSITO' || $s === 'DEPOSITO') {
            return 'JRZ';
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
     * Inventario inicial y final ingresados manualmente por mes y sede.
     *
     * @param  list<string>  $columnas
     * @return array{0: array<string, float>, 1: array<string, float>}
     */
    private function inventariosManuales(string $mes, array $columnas): array
    {
        $ini = $this->mapaVacio($columnas);
        $fin = $this->mapaVacio($columnas);

        if (! Schema::hasTable('estado_resultados_inventarios')) {
            return [$ini, $fin];
        }

        $rows = DB::table('estado_resultados_inventarios')
            ->where('mes', $mes)
            ->get(['sede', 'inventario_inicial', 'inventario_final']);

        foreach ($rows as $row) {
            $sede = $this->normalizarSede((string) $row->sede);
            if ($this->esColumnaNoSede($sede) || $sede === 'ADMON') {
                continue;
            }
            if (array_key_exists($sede, $ini)) {
                $ini[$sede] = round((float) $row->inventario_inicial, 2);
                $fin[$sede] = round((float) $row->inventario_final, 2);
            }
        }

        $this->rellenarTotal($ini);
        $this->rellenarTotal($fin);

        return [$ini, $fin];
    }

    /**
     * Costo de traslados de mercancía que ENTRAN a cada sede (TRA con cantidad > 0).
     * Las salidas no se restan: el costo lo asume la sede receptora.
     *
     * @param  list<string>  $columnas
     * @return array<string, float>
     */
    private function trasladosCostoPorSede(Carbon $desde, Carbon $hasta, array $columnas): array
    {
        $mapa = $this->mapaVacio($columnas);

        if (! Schema::hasTable('ajustes_inventario') || ! Schema::hasColumn('ajustes_inventario', 'costo_unitario')) {
            return $mapa;
        }

        $rows = DB::table('ajustes_inventario')
            ->whereRaw("UPPER(TRIM(tipo_movimiento)) = 'TRA'")
            ->where('cantidad', '>', 0)
            ->whereBetween('fecha', [$desde->toDateString(), $hasta->toDateString()])
            ->selectRaw('UPPER(TRIM(sede)) as sede')
            ->selectRaw('SUM(cantidad * COALESCE(costo_unitario, 0)) as valor')
            ->groupBy(DB::raw('UPPER(TRIM(sede))'))
            ->get();

        foreach ($rows as $row) {
            $sede = strtoupper(trim((string) $row->sede));
            if (array_key_exists($sede, $mapa)) {
                $mapa[$sede] = round((float) $row->valor, 2);
            }
        }

        $this->rellenarTotal($mapa);

        return $mapa;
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
