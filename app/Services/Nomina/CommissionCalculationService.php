<?php

namespace App\Services\Nomina;

use App\Models\Nomina\NominaComisionRegistro;
use App\Models\Nomina\NominaConfig;
use App\Models\Nomina\NominaEmpleado;
use App\Models\Nomina\NominaPeriodo;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class CommissionCalculationService
{
    private const GASTO_SERVICIO_TECNICO = '058 - SERVICIO TECNICO (GARANTIAS)';

    private const SEDE_NUNES = 'NUNES';

    private const SEDE_SAMBIL = 'SAMBIL';

    private const SEDE_TECNOHOUSE = 'TECNOHOUSE';

    /** @var array<string, bool>|null */
    private ?array $flags = null;

    /** @var list<string>|null */
    private ?array $sedesExcluidas = null;

    /** @var list<array<string, mixed>> */
    private array $registrosPendientes = [];

    private bool $persistirRegistros = true;

    public function __construct(
        private EmployeeSalesService $sales,
        private CommissionCategoryService $categorias,
    ) {
    }

    public function limpiarPeriodo(NominaPeriodo $periodo): void
    {
        if ($this->flag('nomina_comision_registros')) {
            NominaComisionRegistro::query()->where('periodo_id', $periodo->id)->delete();
        }
    }

    /** @param  list<int>  $empleadoIds */
    public function limpiarEmpleados(NominaPeriodo $periodo, array $empleadoIds): void
    {
        if ($empleadoIds === [] || ! $this->flag('nomina_comision_registros')) {
            return;
        }

        NominaComisionRegistro::query()
            ->where('periodo_id', $periodo->id)
            ->whereIn('empleado_id', $empleadoIds)
            ->delete();
    }

    /**
     * @return array{
     *     total:float,modo:string,base:float,gastos:float,lineas:int,
     *     base_telefonia:float,base_otros:float,comision_telefonia:float,comision_otros:float,
     *     pct_telefonia:float,pct_otros:float,
     *     ventas_st?:float,base_st?:float,comision_st?:float,lineas_st?:int,pct_st?:float
     * }
     */
    public function calcular(NominaPeriodo $periodo, NominaEmpleado $empleado, bool $persistirRegistros = true): array
    {
        $persistia = $this->persistirRegistros;
        $this->persistirRegistros = $persistirRegistros;
        $vacio = $this->resultado($empleado, 0, 0, 0, 0);

        try {
            if (! $this->flag('ventas_detalle')) {
                return $vacio;
            }

            if ($this->sedeExcluida($empleado)
                && ! in_array($empleado->modo_comision, [
                    NominaEmpleado::COMISION_NUNES,
                    NominaEmpleado::COMISION_COLABORADOR,
                    NominaEmpleado::COMISION_SAMBIL_SIN_HS,
                    NominaEmpleado::COMISION_TECNOHOUSE_SIN_HS,
                ], true)
            ) {
                return $vacio;
            }

            return match ($empleado->modo_comision) {
                NominaEmpleado::COMISION_VENTAS_PROPIAS => $this->ventasVendedor($periodo, $empleado),
                NominaEmpleado::COMISION_VENTAS_PROPIAS_SIN_HS => $this->ventasVendedor($periodo, $empleado, false, true),
                NominaEmpleado::COMISION_VENTAS_4PCT => $this->ventasVendedorPctFijo(
                    $periodo,
                    $empleado,
                    'comision_ventas_4_pct',
                    4.0,
                    'VENTAS_4PCT'
                ),
                NominaEmpleado::COMISION_MOVISTAR => $this->ventasMovistar($periodo, $empleado),
                NominaEmpleado::COMISION_SUPERVISOR_SEDE => $this->supervisorSede($periodo, $empleado),
                NominaEmpleado::COMISION_ENCARGADO => $this->comisionEncargado($periodo, $empleado),
                NominaEmpleado::COMISION_SUPERVISOR_EQUIPO => $this->supervisorEquipo($periodo, $empleado),
                NominaEmpleado::COMISION_DIGITAL => $this->comisionDigital($periodo, $empleado),
                NominaEmpleado::COMISION_PCP => $this->comisionPcp($periodo, $empleado),
                NominaEmpleado::COMISION_SAMBIL => $this->comisionSambil($periodo, $empleado),
                NominaEmpleado::COMISION_SAMBIL_SIN_HS => $this->comisionSambilSinHs($periodo, $empleado),
                NominaEmpleado::COMISION_TECNOHOUSE_SIN_HS => $this->comisionTecnoHouseSinHs($periodo, $empleado),
                NominaEmpleado::COMISION_COLABORADOR => $this->comisionColaborador($periodo, $empleado),
                NominaEmpleado::COMISION_SERVICIO_TECNICO => $this->servicioTecnico($periodo, $empleado),
                NominaEmpleado::COMISION_NUNES => $this->comisionNunes($periodo, $empleado),
                default => $vacio,
            };
        } finally {
            $this->flushRegistros();
            $this->persistirRegistros = $persistia;
        }
    }

    private function ventasVendedor(
        NominaPeriodo $periodo,
        NominaEmpleado $empleado,
        bool $excluirFacturasSt = false,
        bool $excluirTelefonosHonorSamsung = false
    ): array {
        $claves = $this->sales->claves($empleado);
        if ($claves === []) {
            return $this->resultado($empleado, 0, 0, 0, 0);
        }

        $lineas = $this->lineasVentas($periodo, $claves)->get();
        $todasLasLineas = $lineas;
        if ($excluirFacturasSt) {
            $lineas = $this->excluirFacturasServicioTecnico($lineas);
        }
        $lineasHonorSamsung = collect();
        $ventasSamsung = 0.0;
        $ventasHonor = 0.0;
        if ($excluirTelefonosHonorSamsung) {
            $lineasHonorSamsung = $lineas
                ->filter(fn ($linea) => $this->esTelefonoHonorOSamsung($linea))
                ->values();
            foreach ($lineasHonorSamsung as $linea) {
                $monto = $this->baseVentaNeta($linea);
                if ($this->categorias->normalizar($linea->producto_subcategoria ?? null) === 'SAMSUNG') {
                    $ventasSamsung += $monto;
                } else {
                    $ventasHonor += $monto;
                }
            }
            $lineas = $this->excluirTelefonosHonorSamsung($lineas);
        }

        $pctTelefonia = $excluirTelefonosHonorSamsung
            ? NominaConfig::getDecimal('comision_telefonia_sin_hs_pct', 0.10)
            : null;
        $propias = $this->aplicarVentasPropias($periodo, $empleado, $lineas, $pctTelefonia);
        if ($this->flag('ventas_documentos') && $this->flag('ventas_documentos_vendedor')) {
            $lineasSt = $excluirFacturasSt
                ? $todasLasLineas->filter(fn ($linea) => $this->esLineaServicioTecnico($linea))->values()
                : collect();
            $lineasExcluidasDelNeto = $lineasSt->concat($lineasHonorSamsung)->values();
            $netoDocumentos = ($excluirFacturasSt || $excluirTelefonosHonorSamsung)
                ? $this->ventaNetaDocumentosDeLineas($periodo, $lineas, $lineasExcluidasDelNeto)
                : $this->ventaNetaVendedor($periodo, $claves);
            if ($netoDocumentos > 0) {
                $propias = $this->ajustarBasesAVentaDocumento($propias, $netoDocumentos);
            }
        }

        $resultado = $this->resultado(
            $empleado,
            $propias['comision_telefonia'] + $propias['comision_otros'],
            $propias['base_telefonia'] + $propias['base_otros'],
            0,
            $propias['lineas'],
            $propias['base_telefonia'],
            $propias['base_otros'],
            $propias['comision_telefonia'],
            $propias['comision_otros'],
            $propias['pct_telefonia'],
            $propias['pct_otros']
        );

        if ($excluirTelefonosHonorSamsung) {
            $resultado['ventas_samsung_excluidas'] = round($ventasSamsung, 2);
            $resultado['ventas_honor_excluidas'] = round($ventasHonor, 2);
            $resultado['ventas_honor_samsung_excluidas'] = round($ventasSamsung + $ventasHonor, 2);
        }

        return $resultado;
    }

    private function ventasMovistar(NominaPeriodo $periodo, NominaEmpleado $empleado): array
    {
        return $this->ventasVendedor($periodo, $empleado, true);
    }

    /** Venta neta propia del vendedor × un % fijo (sin separar telefonía/otros). */
    private function ventasVendedorPctFijo(
        NominaPeriodo $periodo,
        NominaEmpleado $empleado,
        string $configKey,
        float $defaultPct,
        string $modoRegistro
    ): array {
        $claves = $this->sales->claves($empleado);
        if ($claves === []) {
            return $this->resultado($empleado, 0, 0, 0, 0);
        }

        $lineas = $this->lineasVentas($periodo, $claves)->get();
        $base = 0.0;
        foreach ($lineas as $linea) {
            $base += $this->baseVentaNeta($linea);
        }
        $base = round($base, 2);

        if ($this->flag('ventas_documentos') && $this->flag('ventas_documentos_vendedor')) {
            $netoDocumentos = $this->ventaNetaVendedor($periodo, $claves);
            if ($netoDocumentos > 0) {
                $base = round($netoDocumentos, 2);
            }
        }

        $porcentaje = NominaConfig::getDecimal($configKey, $defaultPct);
        $total = round($base * $porcentaje / 100, 2);

        if ($base > 0 || $lineas->isNotEmpty()) {
            $this->registrarAgregado($periodo, $empleado, $modoRegistro, $empleado->sede, $base, $porcentaje, $total, [
                'lineas_venta' => $lineas->count(),
                'formula' => 'venta_neta_propia * '.$configKey,
                'fuente' => $this->flag('ventas_documentos') ? 'ventas_documentos' : 'ventas_detalle',
            ]);
        }

        return $this->resultado($empleado, $total, $base, 0, $lineas->count());
    }

    private function comisionNunes(NominaPeriodo $periodo, NominaEmpleado $empleado): array
    {
        if ($this->codigoSedeExcluido(self::SEDE_NUNES)) {
            return $this->resultado($empleado, 0, 0, 0, 0);
        }

        $lineas = $this->lineasVentas($periodo)
            ->whereRaw('UPPER(TRIM(vd.sede)) = ?', [self::SEDE_NUNES])
            ->get();
        $base = $this->ventaNetaSede($periodo, self::SEDE_NUNES, $lineas);
        $porcentaje = NominaConfig::getDecimal('comision_nunes_pct', 0.60);
        $total = round($base * $porcentaje / 100, 2);

        if ($base > 0 || $lineas->isNotEmpty()) {
            $this->registrarAgregado($periodo, $empleado, 'NUNES', self::SEDE_NUNES, $base, $porcentaje, $total, [
                'lineas_venta' => $lineas->count(),
                'formula' => 'venta_neta_sede_nunes * porcentaje_nunes',
                'fuente' => $this->flag('ventas_documentos') ? 'ventas_documentos' : 'ventas_detalle',
            ]);
        }

        return $this->resultado($empleado, $total, $base, 0, $lineas->count());
    }

    private function supervisorSede(NominaPeriodo $periodo, NominaEmpleado $empleado): array
    {
        return $this->comisionSobreSedeEmpleado(
            $periodo,
            $empleado,
            'comision_supervisor_pct',
            0.05,
            'SUPERVISOR_SEDE',
            'venta_neta_sede * porcentaje_supervisor'
        );
    }

    /** Encargado de tienda: igual que el supervisor de sede (venta neta de su tienda), con su propio porcentaje. */
    private function comisionEncargado(NominaPeriodo $periodo, NominaEmpleado $empleado): array
    {
        return $this->comisionSobreSedeEmpleado(
            $periodo,
            $empleado,
            'comision_encargado_pct',
            0.0,
            'ENCARGADO',
            'venta_neta_tienda * porcentaje_encargado'
        );
    }

    private function comisionPcp(NominaPeriodo $periodo, NominaEmpleado $empleado): array
    {
        return $this->comisionSobreSedeEmpleado(
            $periodo,
            $empleado,
            'comision_pcp_pct',
            0.015,
            'PCP',
            'venta_neta_tienda * porcentaje_pcp'
        );
    }

    private function comisionSambil(NominaPeriodo $periodo, NominaEmpleado $empleado): array
    {
        return $this->comisionSobreSedeEmpleado(
            $periodo,
            $empleado,
            'comision_sambil_pct',
            0.20,
            'SAMBIL',
            'venta_neta_tienda * porcentaje_sambil'
        );
    }

    /** Venta neta de la tienda Sambil, sin teléfonos Honor ni Samsung. */
    private function comisionSambilSinHs(NominaPeriodo $periodo, NominaEmpleado $empleado): array
    {
        return $this->comisionSobreSedeFijaSinHonorSamsung(
            $periodo,
            $empleado,
            self::SEDE_SAMBIL,
            'comision_sambil_sin_hs_pct',
            0.20,
            'SAMBIL_SIN_HS',
            'venta_neta_sambil_sin_honor_samsung * porcentaje_sambil_sin_hs'
        );
    }

    /** Venta neta de Tecno House, sin teléfonos Honor ni Samsung. */
    private function comisionTecnoHouseSinHs(NominaPeriodo $periodo, NominaEmpleado $empleado): array
    {
        return $this->comisionSobreSedeFijaSinHonorSamsung(
            $periodo,
            $empleado,
            self::SEDE_TECNOHOUSE,
            'comision_tecnohouse_sin_hs_pct',
            0.20,
            'TECNOHOUSE_SIN_HS',
            'venta_neta_tecnohouse_sin_honor_samsung * porcentaje_tecnohouse_sin_hs'
        );
    }

    /**
     * 0,25% de la venta neta sumada de Sambil, Doral, Zamora, Centro y Virtudes.
     */
    private function comisionColaborador(NominaPeriodo $periodo, NominaEmpleado $empleado): array
    {
        $sedes = array_values(array_filter(
            NominaEmpleado::sedesComisionColaborador(),
            fn (string $sede) => ! $this->codigoSedeExcluido($sede)
        ));
        if ($sedes === []) {
            return $this->resultado($empleado, 0, 0, 0, 0);
        }

        $lineas = $this->lineasVentas($periodo)
            ->whereRaw(
                'UPPER(TRIM(vd.sede)) IN ('.implode(',', array_fill(0, count($sedes), '?')).')',
                $sedes
            )
            ->get();

        $base = 0.0;
        $detalleSedes = [];
        foreach ($sedes as $sede) {
            $lineasSede = $lineas->filter(
                fn ($linea) => mb_strtoupper(trim((string) ($linea->sede ?? '')), 'UTF-8') === $sede
            );
            $netoSede = $this->ventaNetaSede($periodo, $sede, $lineasSede);
            $detalleSedes[$sede] = $netoSede;
            $base += $netoSede;
        }
        $base = round($base, 2);

        $porcentaje = NominaConfig::getDecimal('comision_colaborador_pct', 0.25);
        $total = round($base * $porcentaje / 100, 2);

        if ($base > 0 || $lineas->isNotEmpty()) {
            $this->registrarAgregado($periodo, $empleado, 'COLABORADOR', 'MULTI', $base, $porcentaje, $total, [
                'lineas_venta' => $lineas->count(),
                'sedes' => $detalleSedes,
                'formula' => 'suma_venta_neta(sambil+doral+zamora+centro+virtudes) * porcentaje_colaborador',
                'fuente' => $this->flag('ventas_documentos') ? 'ventas_documentos' : 'ventas_detalle',
            ]);
        }

        return $this->resultado($empleado, $total, $base, 0, $lineas->count());
    }

    private function comisionSobreSedeEmpleado(
        NominaPeriodo $periodo,
        NominaEmpleado $empleado,
        string $configKey,
        float $defaultPct,
        string $modoRegistro,
        string $formula
    ): array {
        $codigoSede = $empleado->sedeCatalogo?->codigo ?? $empleado->sede;
        if (! $codigoSede || $this->codigoSedeExcluido($codigoSede)) {
            return $this->resultado($empleado, 0, 0, 0, 0);
        }

        $codigoSede = mb_strtoupper(trim($codigoSede), 'UTF-8');
        $lineas = $this->lineasVentas($periodo)
            ->whereRaw('UPPER(TRIM(vd.sede)) = ?', [$codigoSede])
            ->get();
        $base = $this->ventaNetaSede($periodo, $codigoSede, $lineas);
        $porcentaje = NominaConfig::getDecimal($configKey, $defaultPct);
        $total = round($base * $porcentaje / 100, 2);

        if ($base > 0 || $lineas->isNotEmpty()) {
            $this->registrarAgregado($periodo, $empleado, $modoRegistro, $codigoSede, $base, $porcentaje, $total, [
                'lineas_venta' => $lineas->count(),
                'formula' => $formula,
                'fuente' => $this->flag('ventas_documentos') ? 'ventas_documentos' : 'ventas_detalle',
            ]);
        }

        return $this->resultado($empleado, $total, $base, 0, $lineas->count());
    }

    /**
     * Venta neta de una sede fija, quitando teléfonos Honor/Samsung de la base.
     *
     * @return array<string, mixed>
     */
    private function comisionSobreSedeFijaSinHonorSamsung(
        NominaPeriodo $periodo,
        NominaEmpleado $empleado,
        string $codigoSede,
        string $configKey,
        float $defaultPct,
        string $modoRegistro,
        string $formula
    ): array {
        $codigoSede = mb_strtoupper(trim($codigoSede), 'UTF-8');
        if ($codigoSede === '' || $this->codigoSedeExcluido($codigoSede)) {
            return $this->resultado($empleado, 0, 0, 0, 0);
        }

        $lineas = $this->lineasVentas($periodo)
            ->whereRaw('UPPER(TRIM(vd.sede)) = ?', [$codigoSede])
            ->get();

        $ventasSamsung = 0.0;
        $ventasHonor = 0.0;
        foreach ($lineas as $linea) {
            if (! $this->esTelefonoHonorOSamsung($linea)) {
                continue;
            }
            $monto = $this->baseVentaNeta($linea);
            if ($this->categorias->normalizar($linea->producto_subcategoria ?? null) === 'SAMSUNG') {
                $ventasSamsung += $monto;
            } else {
                $ventasHonor += $monto;
            }
        }
        $excluidas = round($ventasSamsung + $ventasHonor, 2);
        $lineasBase = $this->excluirTelefonosHonorSamsung($lineas);
        $netoSede = $this->ventaNetaSede($periodo, $codigoSede, $lineas);
        $base = round(max(0, $netoSede - $excluidas), 2);
        $porcentaje = NominaConfig::getDecimal($configKey, $defaultPct);
        $total = round($base * $porcentaje / 100, 2);

        if ($base > 0 || $lineasBase->isNotEmpty() || $excluidas > 0) {
            $this->registrarAgregado($periodo, $empleado, $modoRegistro, $codigoSede, $base, $porcentaje, $total, [
                'lineas_venta' => $lineasBase->count(),
                'formula' => $formula,
                'fuente' => $this->flag('ventas_documentos') ? 'ventas_documentos' : 'ventas_detalle',
                'venta_neta_sede' => $netoSede,
                'ventas_samsung_excluidas' => round($ventasSamsung, 2),
                'ventas_honor_excluidas' => round($ventasHonor, 2),
                'ventas_honor_samsung_excluidas' => $excluidas,
            ]);
        }

        $resultado = $this->resultado($empleado, $total, $base, 0, $lineasBase->count());
        $resultado['ventas_samsung_excluidas'] = round($ventasSamsung, 2);
        $resultado['ventas_honor_excluidas'] = round($ventasHonor, 2);
        $resultado['ventas_honor_samsung_excluidas'] = $excluidas;

        return $resultado;
    }

    /**
     * Venta neta de la sede: misma lógica que el dashboard gerencial sin filtros.
     *
     * @param  \Illuminate\Support\Collection<int, object>  $lineas
     */
    private function ventaNetaSede(NominaPeriodo $periodo, string $codigoSede, $lineas): float
    {
        if ($this->flag('ventas_documentos')) {
            $row = DB::table('ventas_documentos')
                ->whereBetween('fecha', [$periodo->fecha_inicio->toDateString(), $periodo->fecha_fin->toDateString()])
                ->whereRaw('UPPER(TRIM(sede)) = ?', [$codigoSede])
                ->whereRaw("LOWER(TRIM(COALESCE(estado, ''))) = 'registrado'")
                ->selectRaw("SUM(CASE WHEN UPPER(tipo_documento)='DEV' THEN -ABS(total_neto_usd) ELSE ABS(total_neto_usd) END) as venta_neta")
                ->first();

            return round((float) ($row->venta_neta ?? 0), 2);
        }

        return round($lineas->sum(fn ($linea) => $this->baseVentaNeta($linea)), 2);
    }

    /**
     * Venta neta del vendedor según cabeceras de documento (misma fuente que Profit).
     *
     * @param  list<string>  $claves
     */
    private function ventaNetaVendedor(NominaPeriodo $periodo, array $claves): float
    {
        if ($claves === []) {
            return 0.0;
        }

        $placeholders = implode(',', array_fill(0, count($claves), '?'));
        $query = DB::table('ventas_documentos')
            ->whereBetween('fecha', [$periodo->fecha_inicio->toDateString(), $periodo->fecha_fin->toDateString()])
            ->whereRaw('UPPER(TRIM(vendedor)) IN ('.$placeholders.')', $claves)
            ->whereRaw("LOWER(TRIM(COALESCE(estado, ''))) = 'registrado'");

        $excluidas = $this->sedesExcluidas();
        if ($excluidas !== []) {
            $query->whereNotIn(DB::raw('UPPER(TRIM(sede))'), $excluidas);
        }

        $row = $query
            ->selectRaw("SUM(CASE WHEN UPPER(tipo_documento)='DEV' THEN -ABS(total_neto_usd) ELSE ABS(total_neto_usd) END) as venta_neta")
            ->first();

        return round((float) ($row->venta_neta ?? 0), 2);
    }

    /**
     * Si la suma de líneas no coincide con ventas_documentos, reparte la diferencia
     * proporcionalmente entre telefonía y otros (misma base que Profit).
     *
     * @param  array{
     *     base_telefonia:float,base_otros:float,comision_telefonia:float,comision_otros:float,
     *     pct_telefonia:float,pct_otros:float,lineas:int
     * }  $propias
     * @return array{
     *     base_telefonia:float,base_otros:float,comision_telefonia:float,comision_otros:float,
     *     pct_telefonia:float,pct_otros:float,lineas:int
     * }
     */
    private function ajustarBasesAVentaDocumento(array $propias, float $netoDocumentos): array
    {
        $netoLineas = round($propias['base_telefonia'] + $propias['base_otros'], 2);
        if ($netoLineas <= 0 || abs($netoDocumentos - $netoLineas) < 0.01) {
            return $propias;
        }

        $factor = $netoDocumentos / $netoLineas;
        $baseTelefonia = round($propias['base_telefonia'] * $factor, 2);
        $baseOtros = round($netoDocumentos - $baseTelefonia, 2);
        $pctTelefonia = $propias['pct_telefonia'];
        $pctOtros = $propias['pct_otros'];

        return [
            'base_telefonia' => $baseTelefonia,
            'base_otros' => $baseOtros,
            'comision_telefonia' => round($baseTelefonia * $pctTelefonia / 100, 2),
            'comision_otros' => round($baseOtros * $pctOtros / 100, 2),
            'pct_telefonia' => $pctTelefonia,
            'pct_otros' => $pctOtros,
            'lineas' => $propias['lineas'],
        ];
    }

    /**
     * Quita solo las líneas de SERVICIO TECNICO (modo Movistar).
     * Pantallas/refacciones de la misma factura siguen como venta normal.
     *
     * @param  \Illuminate\Support\Collection<int, object>  $lineas
     * @return \Illuminate\Support\Collection<int, object>
     */
    private function excluirFacturasServicioTecnico(Collection $lineas): Collection
    {
        return $lineas
            ->reject(fn ($linea) => $this->esLineaServicioTecnico($linea))
            ->values();
    }

    /**
     * Quita teléfonos Honor/Samsung de la base de telefonía (modo ventas propias sin HS).
     * Accesorios (forros, relojes, etc.) siguen entrando normalmente.
     *
     * @param  \Illuminate\Support\Collection<int, object>  $lineas
     * @return \Illuminate\Support\Collection<int, object>
     */
    private function excluirTelefonosHonorSamsung(Collection $lineas): Collection
    {
        return $lineas
            ->reject(fn ($linea) => $this->esTelefonoHonorOSamsung($linea))
            ->values();
    }

    private function esTelefonoHonorOSamsung(object $linea): bool
    {
        return $this->categorias->esTelefonoHonorOSamsung(
            $linea->producto_categoria ?? null,
            $linea->producto_subcategoria ?? null
        );
    }

    /**
     * Solo las líneas marcadas como SERVICIO TECNICO van a ST.
     * El resto de la misma factura (pantalla, refacción, etc.) va a venta normal.
     *
     * @param  \Illuminate\Support\Collection<int, object>  $lineas
     * @return array{0:\Illuminate\Support\Collection<int, object>,1:\Illuminate\Support\Collection<int, object>}
     */
    private function separarLineasServicioTecnico(Collection $lineas): array
    {
        $lineasSt = $lineas
            ->filter(fn ($linea) => $this->esLineaServicioTecnico($linea))
            ->values();
        $lineasVenta = $lineas
            ->reject(fn ($linea) => $this->esLineaServicioTecnico($linea))
            ->values();

        return [$lineasSt, $lineasVenta];
    }

    /**
     * Venta neta por cabecera solo de los documentos presentes en las líneas filtradas.
     * Si se pasan $lineasExcluidasDelNeto (p. ej. SERVICIO TECNICO), se restan de la
     * cabecera para no inflar venta neta en facturas mixtas ST + producto.
     *
     * @param  \Illuminate\Support\Collection<int, object>  $lineas
     * @param  \Illuminate\Support\Collection<int, object>|null  $lineasExcluidasDelNeto
     */
    private function ventaNetaDocumentosDeLineas(
        NominaPeriodo $periodo,
        Collection $lineas,
        ?Collection $lineasExcluidasDelNeto = null
    ): float {
        if ($lineas->isEmpty() || ! $this->flag('ventas_documentos')) {
            return round($lineas->sum(fn ($linea) => $this->baseVentaNeta($linea)), 2);
        }

        $excluidasPorDoc = ($lineasExcluidasDelNeto ?? collect())
            ->groupBy(fn ($linea) => $this->claveDocumento($linea))
            ->map(fn (Collection $grupo) => round($grupo->sum(fn ($linea) => $this->baseVentaNeta($linea)), 2));

        $total = 0.0;
        $docs = $lineas
            ->map(fn ($linea) => [
                'sede' => mb_strtoupper(trim((string) ($linea->sede ?? '')), 'UTF-8'),
                'tipo' => mb_strtoupper(trim((string) ($linea->tipo_documento ?? 'FAC')), 'UTF-8'),
                'numero' => trim((string) ($linea->numero_documento ?? '')),
                'clave' => $this->claveDocumento($linea),
            ])
            ->unique(fn ($doc) => $doc['clave'])
            ->values();

        foreach ($docs as $doc) {
            if ($doc['sede'] === '' || $doc['numero'] === '') {
                continue;
            }

            $row = DB::table('ventas_documentos')
                ->whereBetween('fecha', [$periodo->fecha_inicio->toDateString(), $periodo->fecha_fin->toDateString()])
                ->whereRaw('UPPER(TRIM(sede)) = ?', [$doc['sede']])
                ->whereRaw('UPPER(TRIM(tipo_documento)) = ?', [$doc['tipo']])
                ->where('numero_documento', $doc['numero'])
                ->whereRaw("LOWER(TRIM(COALESCE(estado, ''))) = 'registrado'")
                ->first();

            if (! $row) {
                continue;
            }

            $signo = $doc['tipo'] === 'DEV' ? -1 : 1;
            $netoDoc = $signo * abs((float) ($row->total_neto_usd ?? 0));
            $netoExcluido = (float) ($excluidasPorDoc[$doc['clave']] ?? 0);
            $total += $netoDoc - $netoExcluido;
        }

        return round($total, 2);
    }

    private function claveDocumento(object $linea): string
    {
        return mb_strtoupper(trim((string) ($linea->sede ?? '')), 'UTF-8')
            .'|'.mb_strtoupper(trim((string) ($linea->tipo_documento ?? 'FAC')), 'UTF-8')
            .'|'.trim((string) ($linea->numero_documento ?? ''));
    }

    private function supervisorEquipo(NominaPeriodo $periodo, NominaEmpleado $empleado): array
    {
        return $this->comisionSobreEquipo(
            $periodo,
            $empleado,
            'comision_marketing_pct',
            0.10,
            'SUPERVISOR_EQUIPO',
            'venta_neta_equipo * porcentaje_marketing'
        );
    }

    private function comisionDigital(NominaPeriodo $periodo, NominaEmpleado $empleado): array
    {
        return $this->comisionSobreEquipo(
            $periodo,
            $empleado,
            'comision_digital_pct',
            0.30,
            'DIGITAL',
            'venta_neta_trabajadores * porcentaje_digital'
        );
    }

    private function comisionSobreEquipo(
        NominaPeriodo $periodo,
        NominaEmpleado $empleado,
        string $configKey,
        float $defaultPct,
        string $modoRegistro,
        string $formula
    ): array {
        $idsEquipo = NominaEmpleado::query()
            ->where('supervisor_id', $empleado->id)
            ->pluck('id');

        if ($this->flag('nomina_empleado_supervisores')) {
            $idsEquipo = $idsEquipo->merge(
                DB::table('nomina_empleado_supervisores')
                    ->where('supervisor_id', $empleado->id)
                    ->pluck('empleado_id')
            )->unique()->values();
        }

        $subordinados = NominaEmpleado::query()
            ->with('vendedores')
            ->whereIn('id', $idsEquipo)
            ->get();

        $claves = [];
        foreach ($subordinados as $subordinado) {
            $claves = array_merge($claves, $this->sales->claves($subordinado));
        }
        $claves = array_values(array_unique($claves));

        if ($claves === []) {
            return $this->resultado($empleado, 0, 0, 0, 0);
        }

        $lineas = $this->lineasVentas($periodo, $claves)->get();
        $base = round($lineas->sum(fn ($linea) => $this->baseVentaNeta($linea)), 2);
        $porcentaje = NominaConfig::getDecimal($configKey, $defaultPct);
        $total = round($base * $porcentaje / 100, 2);

        if ($lineas->isNotEmpty()) {
            $this->registrarAgregado($periodo, $empleado, $modoRegistro, $empleado->sede, $base, $porcentaje, $total, [
                'lineas_venta' => $lineas->count(),
                'subordinados' => $subordinados->count(),
                'formula' => $formula,
            ]);
        }

        return $this->resultado($empleado, $total, $base, 0, $lineas->count());
    }

    private function servicioTecnico(NominaPeriodo $periodo, NominaEmpleado $empleado): array
    {
        if (! $empleado->es_servicio_tecnico) {
            return $this->resultado($empleado, 0, 0, 0, 0);
        }

        $claves = $this->sales->claves($empleado);
        $lineas = $claves === []
            ? collect()
            : $this->lineasVentas($periodo, $claves)->get();

        [$lineasSt, $lineasVenta] = $this->separarLineasServicioTecnico($lineas);

        $ventasSt = round($lineasSt->sum(fn ($linea) => $this->baseLinea($linea, 'NETO')), 2);
        $egresosExcluidos = $this->egresos058Excluidos($periodo, $empleado);
        $gastosFlujo = $this->gastosServicioTecnico($periodo, $empleado);
        $ajusteEgresos = $this->ajusteManualEgresosSt($periodo, $empleado);
        $gastos = max(0, round($gastosFlujo + $ajusteEgresos, 2));
        $baseSt = max(0, round($ventasSt - $gastos, 2));
        $pctSt = NominaConfig::getDecimal('comision_servicio_tecnico_pct', 50);
        $comisionSt = round($baseSt * $pctSt / 100, 2);

        if ($lineasSt->isNotEmpty() || $gastos > 0 || $egresosExcluidos !== []) {
            $this->registrarAgregado($periodo, $empleado, 'SERVICIO_TECNICO', $empleado->sede, $baseSt, $pctSt, $comisionSt, [
                'ventas_usd' => $ventasSt,
                'egresos_058_usd' => $gastos,
                'egresos_058_flujo_usd' => $gastosFlujo,
                'egresos_058_ajuste_usd' => $ajusteEgresos,
                'egresos_058_excluidos_ids' => $egresosExcluidos,
                'lineas_venta' => $lineasSt->count(),
                'formula' => 'max(0, ventas_st - egresos_058_usd) * porcentaje_servicio_tecnico',
            ]);
        }

        $propias = $this->aplicarVentasPropias($periodo, $empleado, $lineasVenta);
        if ($this->flag('ventas_documentos') && $this->flag('ventas_documentos_vendedor') && $lineasVenta->isNotEmpty()) {
            $netoDocumentos = $this->ventaNetaDocumentosDeLineas($periodo, $lineasVenta, $lineasSt);
            if ($netoDocumentos > 0) {
                $propias = $this->ajustarBasesAVentaDocumento($propias, $netoDocumentos);
            }
        }
        $total = round($comisionSt + $propias['comision_telefonia'] + $propias['comision_otros'], 2);
        $base = round($baseSt + $propias['base_telefonia'] + $propias['base_otros'], 2);
        $lineasCount = $lineasSt->count() + $propias['lineas'];

        return $this->resultado(
            $empleado,
            $total,
            $base,
            $gastos,
            $lineasCount,
            $propias['base_telefonia'],
            $propias['base_otros'],
            $propias['comision_telefonia'],
            $propias['comision_otros'],
            $propias['pct_telefonia'],
            $propias['pct_otros']
        ) + [
            'ventas_st' => $ventasSt,
            'base_st' => $baseSt,
            'comision_st' => $comisionSt,
            'lineas_st' => $lineasSt->count(),
            'pct_st' => $pctSt,
        ];
    }

    /**
     * @param  Collection<int, object>  $lineas
     * @return array{
     *     base_telefonia:float,base_otros:float,comision_telefonia:float,comision_otros:float,
     *     pct_telefonia:float,pct_otros:float,lineas:int
     * }
     */
    private function aplicarVentasPropias(
        NominaPeriodo $periodo,
        NominaEmpleado $empleado,
        Collection $lineas,
        ?float $pctTelefonia = null
    ): array {
        $pctTelefonia ??= NominaConfig::getDecimal('comision_telefonia_pct', 0.20);
        $pctOtros = NominaConfig::getDecimal('comision_otros_pct', 1);
        $baseTelefonia = 0.0;
        $baseOtros = 0.0;
        $comisionTelefonia = 0.0;
        $comisionOtros = 0.0;

        foreach ($lineas as $linea) {
            $base = $this->baseVentaNeta($linea);
            $grupo = $this->categorias->grupo($linea->producto_categoria ?? null);
            $porcentaje = $grupo === CommissionCategoryService::TELEFONIA ? $pctTelefonia : $pctOtros;
            $comision = round($base * $porcentaje / 100, 2);

            if ($grupo === CommissionCategoryService::TELEFONIA) {
                $baseTelefonia += $base;
                $comisionTelefonia += $comision;
            } else {
                $baseOtros += $base;
                $comisionOtros += $comision;
            }

            $this->registrarLinea($periodo, $empleado, $linea, $grupo, $base, $porcentaje, $comision);
        }

        return [
            'base_telefonia' => round($baseTelefonia, 2),
            'base_otros' => round($baseOtros, 2),
            'comision_telefonia' => round($comisionTelefonia, 2),
            'comision_otros' => round($comisionOtros, 2),
            'pct_telefonia' => $pctTelefonia,
            'pct_otros' => $pctOtros,
            'lineas' => $lineas->count(),
        ];
    }

    private function esLineaServicioTecnico(object $linea): bool
    {
        foreach (['nombre_producto', 'codigo_producto', 'producto_categoria', 'producto_subcategoria'] as $campo) {
            $normalizado = $this->categorias->normalizar($linea->{$campo} ?? null);
            if ($normalizado !== 'SIN CATEGORIA' && str_contains($normalizado, 'SERVICIO TECNICO')) {
                return true;
            }
        }

        return false;
    }

    private function gastosServicioTecnico(NominaPeriodo $periodo, NominaEmpleado $empleado): float
    {
        if (! $this->flag('flujo_cajas_st')) {
            return 0.0;
        }

        $excluidos = $this->egresos058Excluidos($periodo, $empleado);

        $row = DB::table('flujo_cajas')
            ->where('nomina_empleado_id', $empleado->id)
            ->where('tipo_gasto', self::GASTO_SERVICIO_TECNICO)
            ->whereBetween('fecha', [$periodo->fecha_inicio->toDateString(), $periodo->fecha_fin->toDateString()])
            ->when(\Illuminate\Support\Facades\Schema::hasColumn('flujo_cajas', 'anulado'), fn ($q) => $q->where(fn ($w) => $w->where('anulado', false)->orWhereNull('anulado')))
            ->when($excluidos !== [], fn ($q) => $q->whereNotIn('id', $excluidos))
            ->selectRaw('COALESCE(SUM(CASE
                WHEN monto_usd IS NOT NULL AND monto_usd <> 0 THEN ABS(monto_usd)
                WHEN tasa_cambio IS NOT NULL AND tasa_cambio > 0 THEN ABS(monto_bs) / tasa_cambio
                ELSE 0 END), 0) AS total')
            ->first();

        return round((float) ($row->total ?? 0), 2);
    }

    /** @return list<int> */
    private function egresos058Excluidos(NominaPeriodo $periodo, NominaEmpleado $empleado): array
    {
        if (! $this->flag('nomina_st_egreso_exclusiones')) {
            return [];
        }

        return DB::table('nomina_st_egreso_exclusiones')
            ->where('periodo_id', $periodo->id)
            ->where('empleado_id', $empleado->id)
            ->pluck('flujo_caja_id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    private function ajusteManualEgresosSt(NominaPeriodo $periodo, NominaEmpleado $empleado): float
    {
        if (! $this->flag('nomina_st_egreso_ajustes')) {
            return 0.0;
        }

        return round((float) DB::table('nomina_st_egreso_ajustes')
            ->where('periodo_id', $periodo->id)
            ->where('empleado_id', $empleado->id)
            ->sum('monto'), 2);
    }

    private function lineasVentas(NominaPeriodo $periodo, array $claves = []): Builder
    {
        $query = DB::table('ventas_detalle as vd')
            ->whereBetween('vd.fecha', [$periodo->fecha_inicio->toDateString(), $periodo->fecha_fin->toDateString()])
            ->select('vd.*');

        $excluidas = $this->sedesExcluidas();
        if ($excluidas !== []) {
            $query->whereNotIn(DB::raw('UPPER(TRIM(vd.sede))'), $excluidas);
        }
        if ($this->flag('ventas_anulado')) {
            $query->where('vd.anulado', false);
        }
        if ($claves !== []) {
            $placeholders = implode(',', array_fill(0, count($claves), '?'));
            $query->whereRaw('UPPER(TRIM(vd.vendedor)) IN ('.$placeholders.')', $claves);
        }
        if ($this->flag('productos') && $this->flag('ventas_producto_id')) {
            $query->leftJoin('productos as p', 'p.id', '=', 'vd.producto_id')
                ->addSelect('p.categoria as producto_categoria', 'p.subcategoria as producto_subcategoria');
        }

        return $query->orderBy('vd.id');
    }

    /** Misma base que el dashboard gerencial: cantidad × precio_neto (o precio_venta si no hay neto). */
    private function baseVentaNeta(object $linea): float
    {
        $signo = strtoupper((string) ($linea->tipo_documento ?? 'FAC')) === 'DEV' ? -1 : 1;
        $cantidad = abs((float) ($linea->cantidad ?? 0));
        $precio = ($this->flag('ventas_precio_neto') && $linea->precio_neto !== null)
            ? (float) $linea->precio_neto
            : (float) ($linea->precio_venta ?? 0);

        return round($signo * $cantidad * $precio, 2);
    }

    private function baseLinea(object $linea, string $tipo): float
    {
        $signo = strtoupper((string) ($linea->tipo_documento ?? 'FAC')) === 'DEV' ? -1 : 1;
        $total = $signo * abs((float) ($linea->cantidad ?? 0) * (float) ($linea->precio_venta ?? 0));
        $netoReal = isset($linea->precio_neto)
            ? $signo * abs((float) ($linea->cantidad ?? 0) * (float) $linea->precio_neto)
            : null;

        return round(match ($tipo) {
            'MARGEN' => $this->flag('ventas_ganancia')
                ? $signo * abs((float) ($linea->ganancia ?? 0))
                : $total,
            'TOTAL' => $total,
            default => $netoReal ?? $total * (1 - $this->sales->porcentajeDescuento() / 100),
        }, 2);
    }

    private function registrarLinea(
        NominaPeriodo $periodo,
        NominaEmpleado $empleado,
        object $linea,
        string $grupo,
        float $base,
        float $porcentaje,
        float $comision
    ): void {
        if (! $this->persistirRegistros || ! $this->flag('nomina_comision_registros')) {
            return;
        }

        $this->registrosPendientes[] = [
            'periodo_id' => $periodo->id,
            'empleado_id' => $empleado->id,
            'ventas_detalle_id' => $linea->id,
            'sede' => $linea->sede,
            'tipo_documento' => $linea->tipo_documento,
            'numero_documento' => $linea->numero_documento,
            'factura_origen' => $linea->factura_origen ?? null,
            'fecha' => $linea->fecha instanceof \DateTimeInterface
                ? $linea->fecha->format('Y-m-d')
                : $linea->fecha,
            'cliente' => $linea->cliente ?? null,
            'vendedor' => $linea->vendedor ?? null,
            'producto_id' => $linea->producto_id ?? null,
            'codigo_producto' => $linea->codigo_producto ?? null,
            'nombre_producto' => $linea->nombre_producto ?? null,
            'categoria' => $linea->producto_categoria ?? null,
            'subcategoria' => $linea->producto_subcategoria ?? null,
            'cantidad' => round((float) ($linea->cantidad ?? 0), 4),
            'precio_unitario' => ($this->flag('ventas_precio_neto') && $linea->precio_neto !== null)
                ? $linea->precio_neto
                : ($linea->precio_venta ?? 0),
            'base_monto' => $base,
            'base_tipo' => 'NETO',
            'porcentaje' => $porcentaje,
            'monto_comision' => $comision,
            'regla_id' => null,
            'regla_snapshot' => [
                'modo' => $empleado->modo_comision ?: NominaEmpleado::COMISION_VENTAS_PROPIAS,
                'grupo' => $grupo,
            ],
            'origen' => strtoupper((string) $linea->tipo_documento) === 'DEV' ? 'DEVOLUCION' : 'CALCULO',
        ];

        if (count($this->registrosPendientes) >= 200) {
            $this->flushRegistros();
        }
    }

    private function registrarAgregado(
        NominaPeriodo $periodo,
        NominaEmpleado $empleado,
        string $modo,
        ?string $sede,
        float $base,
        float $porcentaje,
        float $total,
        array $detalle
    ): void {
        if (! $this->persistirRegistros || ! $this->flag('nomina_comision_registros')) {
            return;
        }

        NominaComisionRegistro::create([
            'periodo_id' => $periodo->id,
            'empleado_id' => $empleado->id,
            'ventas_detalle_id' => null,
            'sede' => $sede,
            'tipo_documento' => 'AJUSTE',
            'numero_documento' => 'PERIODO-'.$periodo->id,
            'fecha' => $periodo->fecha_fin,
            'cantidad' => 1,
            'precio_unitario' => $base,
            'base_monto' => $base,
            'base_tipo' => $modo === 'SERVICIO_TECNICO' ? 'NETO' : 'TOTAL',
            'porcentaje' => $porcentaje,
            'monto_comision' => $total,
            'regla_snapshot' => ['modo' => $modo] + $detalle,
            'origen' => 'CALCULO',
        ]);
    }

    private function sedeExcluida(NominaEmpleado $empleado): bool
    {
        return (bool) $empleado->sedeCatalogo?->excluir_comision;
    }

    private function codigoSedeExcluido(?string $codigo): bool
    {
        if (! $codigo) {
            return false;
        }

        return in_array(mb_strtoupper(trim($codigo), 'UTF-8'), $this->sedesExcluidas(), true);
    }

    private function flag(string $key): bool
    {
        $this->flags ??= [
            'ventas_detalle' => Schema::hasTable('ventas_detalle'),
            'ventas_documentos' => Schema::hasTable('ventas_documentos'),
            'ventas_documentos_vendedor' => Schema::hasTable('ventas_documentos') && Schema::hasColumn('ventas_documentos', 'vendedor'),
            'ventas_anulado' => Schema::hasTable('ventas_detalle') && Schema::hasColumn('ventas_detalle', 'anulado'),
            'ventas_producto_id' => Schema::hasTable('ventas_detalle') && Schema::hasColumn('ventas_detalle', 'producto_id'),
            'ventas_ganancia' => Schema::hasTable('ventas_detalle') && Schema::hasColumn('ventas_detalle', 'ganancia'),
            'ventas_precio_neto' => Schema::hasTable('ventas_detalle') && Schema::hasColumn('ventas_detalle', 'precio_neto'),
            'productos' => Schema::hasTable('productos'),
            'nomina_comision_registros' => Schema::hasTable('nomina_comision_registros'),
            'nomina_empleado_supervisores' => Schema::hasTable('nomina_empleado_supervisores'),
            'flujo_cajas_st' => Schema::hasTable('flujo_cajas') && Schema::hasColumn('flujo_cajas', 'nomina_empleado_id'),
            'nomina_st_egreso_ajustes' => Schema::hasTable('nomina_st_egreso_ajustes'),
            'nomina_st_egreso_exclusiones' => Schema::hasTable('nomina_st_egreso_exclusiones'),
            'nomina_sedes_excluir' => Schema::hasTable('nomina_sedes') && Schema::hasColumn('nomina_sedes', 'excluir_comision'),
        ];

        return $this->flags[$key] ?? false;
    }

    /**
     * @return list<string>
     */
    private function sedesExcluidas(): array
    {
        if ($this->sedesExcluidas !== null) {
            return $this->sedesExcluidas;
        }
        if (! $this->flag('nomina_sedes_excluir')) {
            return $this->sedesExcluidas = [];
        }

        $this->sedesExcluidas = DB::table('nomina_sedes')
            ->where('excluir_comision', true)
            ->pluck('codigo')
            ->map(fn ($codigo) => mb_strtoupper(trim((string) $codigo), 'UTF-8'))
            ->filter()
            ->values()
            ->all();

        return $this->sedesExcluidas;
    }

    private function flushRegistros(): void
    {
        if (! $this->persistirRegistros || $this->registrosPendientes === []) {
            $this->registrosPendientes = [];

            return;
        }

        $now = now();
        $filas = [];
        foreach ($this->registrosPendientes as $fila) {
            if (isset($fila['regla_snapshot']) && is_array($fila['regla_snapshot'])) {
                $fila['regla_snapshot'] = json_encode($fila['regla_snapshot']);
            }
            $fila['created_at'] = $now;
            $fila['updated_at'] = $now;
            $filas[] = $fila;
        }
        $this->registrosPendientes = [];

        foreach (array_chunk($filas, 200) as $lote) {
            NominaComisionRegistro::insert($lote);
        }
    }

    private function resultado(
        NominaEmpleado $empleado,
        float $total,
        float $base,
        float $gastos,
        int $lineas,
        float $baseTelefonia = 0,
        float $baseOtros = 0,
        float $comisionTelefonia = 0,
        float $comisionOtros = 0,
        float $pctTelefonia = 0,
        float $pctOtros = 0
    ): array {
        return [
            'total' => round($total, 2),
            'modo' => $empleado->modo_comision ?? NominaEmpleado::COMISION_NINGUNA,
            'base' => round($base, 2),
            'gastos' => round($gastos, 2),
            'lineas' => $lineas,
            'base_telefonia' => round($baseTelefonia, 2),
            'base_otros' => round($baseOtros, 2),
            'comision_telefonia' => round($comisionTelefonia, 2),
            'comision_otros' => round($comisionOtros, 2),
            'pct_telefonia' => $pctTelefonia,
            'pct_otros' => $pctOtros,
        ];
    }
}
