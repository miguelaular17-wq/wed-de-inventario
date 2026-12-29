<?php

namespace App\Services;

use App\Models\Cliente;
use App\Models\CuadreCaja;
use App\Models\CuadreCajaConteo;
use App\Models\CuadreCajaLote;
use App\Models\CuadreCajaPago;
use App\Models\Nomina\NominaEmpleado;
use App\Models\TesoreriaIngreso;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Cuadre de caja: lo que cobró cada caja en el día según Suite contra lo que
 * Tesorería contó a mano de cada forma de pago. Diferencia = Tesorería − Suite (en USD).
 */
class CuadreCajaService
{
    /** Código de cuenta de la línea que junta todos los puntos de venta de una forma de pago. */
    public const CUENTA_PUNTOS = 'PUNTOS';

    /** Una fila por todas las transferencias BS / en divisas (como PUNTOS en tarjetas). */
    public const CUENTA_TRANSF_BS = 'TODAS_TRFBS';

    public const CUENTA_TRANSF_USD = 'TODAS_TRF';

    /** Pago móvil en Bs: va aparte de las demás transferencias. */
    public const CUENTA_PAGO_MOVIL = 'TODOS_PM';

    public const ESTADOS = [
        CuadreCaja::PENDIENTE => 'Pendiente',
        CuadreCaja::PROCESADO => 'Procesado',
        CuadreCaja::CERRADO => 'Cerrado',
    ];

    /** @var array<string, list<array<string, mixed>>> */
    private array $formasPorSede = [];

    /** @var array<string, bool> cache de Schema::hasTable / hasColumn (carísimo en PG remoto) */
    private array $schemaCache = [];

    /** @var array<string, array{0: float, 1: bool}|null> sede|fecha|usuario|caja → [Bs, ya sin notas pendientes] */
    private array $devolucionesCache = [];

    /** @var array<string, list<string>|null> sede|fecha|caja → estaciones */
    private array $estacionesCache = [];

    /** @var array<string, bool|null> sede|fecha → si hay mapeo estación↔caja */
    private array $hayMapeoEstacionCache = [];

    private function tieneTabla(string $tabla): bool
    {
        return $this->schemaCache['t:'.$tabla] ??= Schema::hasTable($tabla);
    }

    private function tieneColumna(string $tabla, string $columna): bool
    {
        return $this->schemaCache['c:'.$tabla.'.'.$columna] ??= Schema::hasColumn($tabla, $columna);
    }

    /**
     * Dashboard Tesorería: filas = formas de pago; columnas = sedes (o cajas si hay sede);
     * más «Ingreso tesorería» (global o de la sede) y «Diferencia» (tesorería − Suite).
     *
     * @return array{
     *   modo: string,
     *   columnas: list<array{clave:string,etiqueta:string}>,
     *   filas: list<array<string,mixed>>,
     *   totales: array<string,mixed>
     * }
     */
    public function matrizDashboard(Carbon $desde, Carbon $hasta, ?string $sede = null): array
    {
        $vacio = [
            'modo' => $sede ? 'cajas' : 'sedes',
            'columnas' => [],
            'filas' => [],
            'totales' => ['por_columna' => [], 'suite' => 0.0, 'tesoreria' => 0.0, 'diferencia' => 0.0],
        ];
        if (! $this->tieneTabla('cuadres_caja')) {
            return $vacio;
        }

        $sede = $sede ? strtoupper(trim($sede)) : null;
        $query = CuadreCaja::query()
            ->with(['pagos', 'conteos', 'lotes'])
            ->whereBetween('fecha_cierre', [$desde->toDateString(), $hasta->toDateString().' 23:59:59']);
        if ($sede) {
            $this->aplicarFiltroSede($query, $sede);
        }
        $cierres = $query->orderBy('sede')->orderBy('codigo_caja')->orderBy('id')->get()
            ->reject(fn (CuadreCaja $c) => $this->esCajaUnificadaEnDoral($c))
            ->values();
        if ($cierres->isEmpty()) {
            return $vacio;
        }

        $modo = $sede ? 'cajas' : 'sedes';
        $etiquetas = config('inventario.display', []);
        $metodosCuadre = config('cuadre_caja.metodos_cuadre', []);
        // Consolidado: unir el catálogo de cada sede presente (antes solo se usaba DORAL y se
        // perdían cuentas de Nunes, Tecnohouse, etc.). Con sede filtrada: catálogo de esa sede.
        $filas = [];
        if ($sede) {
            $filas = $this->filasBaseDashboard($sede);
        } else {
            foreach ($cierres->pluck('sede')->map(fn ($s) => strtoupper(trim((string) $s)))->unique()->filter() as $sedeCierre) {
                foreach ($this->filasBaseDashboard($sedeCierre) as $claveBase => $filaBase) {
                    $filas[$claveBase] ??= $filaBase;
                }
            }
            if ($filas === []) {
                $filas = $this->filasBaseDashboard('DORAL');
            }
        }
        $clavesCol = [];

        foreach ($cierres as $cierre) {
            if ($this->esCajaOculta($cierre)) {
                continue;
            }
            if ($modo === 'sedes') {
                $col = $this->sedeEfectiva($cierre);
                $etiquetaCol = $etiquetas[$col] ?? $col;
            } else {
                if ($this->esCajaUnificadaEnDoral($cierre)) {
                    $col = 'CAJA COBRANZA';
                    $etiquetaCol = 'Caja Cobranza';
                } else {
                    $col = trim((string) ($cierre->codigo_caja ?: $cierre->descripcion_caja ?: 'SIN CAJA'));
                    $etiquetaCol = trim((string) ($cierre->descripcion_caja ?: $cierre->codigo_caja ?: 'Sin caja'));
                }
            }
            if ($col === '') {
                $col = 'SIN';
                $etiquetaCol = 'Sin caja';
            }
            $clavesCol[$col] = $etiquetaCol;

            foreach ($this->lineas($cierre) as $linea) {
                $meta = $this->metaLineaDashboard($linea, $metodosCuadre);
                if ($meta === null) {
                    continue;
                }
                $clave = $meta['clave'];
                $metodo = (string) ($linea['codigo_metodo'] ?? '');
                $codigoCuentaDash = (string) ($linea['codigo_cuenta'] ?? '');
                if (! empty($linea['punto_venta']) || $codigoCuentaDash === self::CUENTA_PUNTOS) {
                    $codigoCuentaDash = self::CUENTA_PUNTOS;
                } else {
                    $transfDash = $this->cuentaTransferenciaDashboard($metodo, $linea);
                    if ($transfDash !== null) {
                        $codigoCuentaDash = $transfDash;
                    }
                }

                // Si la forma/cuenta no estaba en el catálogo base, créala (no silenciar montos de otras sedes).
                if (! isset($filas[$clave])) {
                    $filas[$clave] = [
                        'clave' => $clave,
                        'orden_clave' => $clave,
                        'codigo_metodo' => $metodo,
                        'codigo_cuenta' => $codigoCuentaDash,
                        'forma_pago' => $meta['forma'],
                        'forma' => $meta['forma'],
                        'cuenta' => $meta['cuenta'],
                        'por_columna' => [],
                        'suite' => 0.0,
                        'tesoreria' => 0.0,
                    ];
                }

                $suite = $meta['suite'];
                $tesoreria = $meta['tesoreria'];
                $filas[$clave]['por_columna'][$col] = round(($filas[$clave]['por_columna'][$col] ?? 0) + $suite, 2);
                $filas[$clave]['suite'] = round($filas[$clave]['suite'] + $suite, 2);
                $filas[$clave]['tesoreria'] = round($filas[$clave]['tesoreria'] + $tesoreria, 2);
            }
        }

        // Por si quedó alguna cuenta TDD suelta con el mismo nombre visible.
        $filas = $this->fusionarFilasPuntoVentaDashboard($filas);

        $filas = $this->ordenarComoSuite(array_values($filas), $sede ?: 'DORAL');
        $filas = array_column($filas, null, 'clave');

        if ($modo === 'sedes') {
            $preferidas = config('inventario.sedes_gerencial', []);
            uksort($clavesCol, function (string $a, string $b) use ($preferidas) {
                $ia = array_search($a, $preferidas, true);
                $ib = array_search($b, $preferidas, true);
                if ($ia === false && $ib === false) {
                    return strnatcasecmp($a, $b);
                }
                if ($ia === false) {
                    return 1;
                }
                if ($ib === false) {
                    return -1;
                }

                return $ia <=> $ib;
            });
        } else {
            ksort($clavesCol, SORT_NATURAL | SORT_FLAG_CASE);
        }

        $columnas = [];
        foreach ($clavesCol as $clave => $etiqueta) {
            $columnas[] = ['clave' => $clave, 'etiqueta' => $etiqueta];
        }

        $credito = $this->filaFacturasCreditoDashboard($desde, $hasta, $modo, $sede, $cierres, array_keys($clavesCol));
        if ($credito !== null) {
            $filas['FACCRED|'] = $credito;
        }

        $lista = [];
        $totCol = array_fill_keys(array_keys($clavesCol), 0.0);
        $totSuite = 0.0;
        $totSuiteParaDif = 0.0;
        $totTesoreria = 0.0;
        foreach ($filas as $fila) {
            $excluirDif = ! empty($fila['excluir_de_diferencia']);
            $dif = $excluirDif ? 0.0 : round($fila['tesoreria'] - $fila['suite'], 2);
            $lista[] = $fila + ['diferencia' => $dif];
            foreach ($fila['por_columna'] as $col => $monto) {
                $totCol[$col] = round(($totCol[$col] ?? 0) + $monto, 2);
            }
            $totSuite = round($totSuite + $fila['suite'], 2);
            if (! $excluirDif) {
                $totSuiteParaDif = round($totSuiteParaDif + $fila['suite'], 2);
            }
            $totTesoreria = round($totTesoreria + $fila['tesoreria'], 2);
        }

        return [
            'modo' => $modo,
            'columnas' => $columnas,
            'filas' => $lista,
            'totales' => [
                'por_columna' => $totCol,
                'suite' => $totSuite,
                'tesoreria' => $totTesoreria,
                // Créditos suman al total Suite pero no mueven la diferencia Tesorería − Suite.
                'diferencia' => round($totTesoreria - $totSuiteParaDif, 2),
            ],
        ];
    }

    /**
     * Desglose de una diferencia del dashboard: qué cierres de caja aportan a esa forma de pago.
     *
     * @return array{
     *   clave: string,
     *   forma: string,
     *   cuenta: string|null,
     *   filas: list<array<string,mixed>>,
     *   totales: array{suite: float, tesoreria: float, diferencia: float}
     * }
     */
    public function detalleDiferenciaDashboard(Carbon $desde, Carbon $hasta, string $clave, ?string $sede = null): array
    {
        $vacio = [
            'clave' => $clave,
            'forma' => $clave,
            'cuenta' => null,
            'filas' => [],
            'totales' => ['suite' => 0.0, 'tesoreria' => 0.0, 'diferencia' => 0.0],
        ];
        if ($clave === '' || $clave === 'FACCRED|' || ! $this->tieneTabla('cuadres_caja')) {
            return $vacio;
        }

        $sede = $sede ? strtoupper(trim($sede)) : null;
        $query = CuadreCaja::query()
            ->with(['pagos', 'conteos', 'lotes'])
            ->whereBetween('fecha_cierre', [$desde->toDateString(), $hasta->toDateString().' 23:59:59']);
        if ($sede) {
            $this->aplicarFiltroSede($query, $sede);
        }
        $cierres = $query->orderBy('fecha_cierre')->orderBy('sede')->orderBy('codigo_caja')->orderBy('id')->get()
            ->reject(fn (CuadreCaja $c) => $this->esCajaUnificadaEnDoral($c))
            ->values();
        if ($cierres->isEmpty()) {
            return $vacio;
        }

        $this->completarNombres($cierres);

        $metodosCuadre = config('cuadre_caja.metodos_cuadre', []);
        $etiquetas = config('inventario.display', []);
        $forma = $clave;
        $cuenta = null;
        $porCierre = [];

        foreach ($cierres as $cierre) {
            if ($this->esCajaOculta($cierre)) {
                continue;
            }

            $suite = 0.0;
            $tesoreria = 0.0;
            foreach ($this->lineas($cierre) as $linea) {
                $meta = $this->metaLineaDashboard($linea, $metodosCuadre);
                if ($meta === null || $meta['clave'] !== $clave) {
                    continue;
                }
                $forma = $meta['forma'];
                $cuenta = $meta['cuenta'];
                $suite += $meta['suite'];
                $tesoreria += $meta['tesoreria'];
            }
            $suite = round($suite, 2);
            $tesoreria = round($tesoreria, 2);
            $dif = round($tesoreria - $suite, 2);
            if (abs($suite) < 0.005 && abs($tesoreria) < 0.005) {
                continue;
            }
            $porCierre[] = [
                'cuadre_id' => (int) $cierre->id,
                'fecha' => $cierre->fecha_cierre?->format('d/m/Y') ?? '',
                'sede' => $etiquetas[strtoupper(trim((string) $cierre->sede))] ?? strtoupper(trim((string) $cierre->sede)),
                'caja' => trim((string) ($cierre->codigo_caja ?: $cierre->descripcion_caja ?: '—')),
                'cajero' => trim((string) ($cierre->usuario_nombre ?: $cierre->usuario ?: '—')),
                'suite' => $suite,
                'tesoreria' => $tesoreria,
                'diferencia' => $dif,
            ];
        }

        usort($porCierre, fn (array $a, array $b) => abs($b['diferencia']) <=> abs($a['diferencia']) ?: strcmp($a['fecha'], $b['fecha']));

        $totSuite = round(array_sum(array_column($porCierre, 'suite')), 2);
        $totTesoreria = round(array_sum(array_column($porCierre, 'tesoreria')), 2);

        return [
            'clave' => $clave,
            'forma' => $forma,
            'cuenta' => $cuenta,
            'filas' => $porCierre,
            'totales' => [
                'suite' => $totSuite,
                'tesoreria' => $totTesoreria,
                'diferencia' => round($totTesoreria - $totSuite, 2),
            ],
        ];
    }

    /**
     * Junta filas sueltas de punto de venta (p. ej. TDD|3470, TDC) en una sola TDD|PUNTOS.
     * Débito y crédito se cobran en el mismo punto: la cajera declara un solo total.
     *
     * @param  array<string, array<string, mixed>>  $filas
     * @return array<string, array<string, mixed>>
     */
    private function fusionarFilasPuntoVentaDashboard(array $filas): array
    {
        $destino = [];
        foreach ($filas as $clave => $fila) {
            $metodo = strtoupper((string) ($fila['codigo_metodo'] ?? ''));
            $forma = mb_strtoupper(trim((string) ($fila['forma'] ?? $fila['forma_pago'] ?? '')), 'UTF-8');
            $cuenta = strtoupper((string) ($fila['codigo_cuenta'] ?? ''));
            $esPos = $cuenta === self::CUENTA_PUNTOS
                || in_array($metodo, ['TDD', 'TDC'], true)
                || $forma === 'PUNTO DE VENTA'
                || str_contains($forma, 'TARJ');
            if (! $esPos) {
                $destino[$clave] = $fila;

                continue;
            }
            $clavePos = $this->clave('TDD', self::CUENTA_PUNTOS);
            if (! isset($destino[$clavePos])) {
                $fila['clave'] = $clavePos;
                $fila['codigo_metodo'] = 'TDD';
                $fila['codigo_cuenta'] = self::CUENTA_PUNTOS;
                $fila['cuenta'] = 'Todos los puntos de venta';
                $fila['forma'] = 'PUNTO DE VENTA';
                $fila['forma_pago'] = 'PUNTO DE VENTA';
                $destino[$clavePos] = $fila;

                continue;
            }
            foreach ($fila['por_columna'] ?? [] as $col => $monto) {
                $destino[$clavePos]['por_columna'][$col] = round(($destino[$clavePos]['por_columna'][$col] ?? 0) + (float) $monto, 2);
            }
            $destino[$clavePos]['suite'] = round(($destino[$clavePos]['suite'] ?? 0) + (float) ($fila['suite'] ?? 0), 2);
            $destino[$clavePos]['tesoreria'] = round(($destino[$clavePos]['tesoreria'] ?? 0) + (float) ($fila['tesoreria'] ?? 0), 2);
        }

        return $destino;
    }

    /**
     * Misma clave / montos que usa matrizDashboard para una línea de arqueo.
     *
     * @param  array<string, mixed>  $linea
     * @param  list<string>  $metodosCuadre
     * @return array{clave:string,forma:string,cuenta:?string,suite:float,tesoreria:float}|null
     */
    private function metaLineaDashboard(array $linea, array $metodosCuadre): ?array
    {
        if (($linea['regla'] ?? null) === 'no_suma') {
            return null;
        }
        $metodo = (string) ($linea['codigo_metodo'] ?? '');
        if ($metodosCuadre !== [] && ! in_array($metodo, $metodosCuadre, true)) {
            return null;
        }
        $forma = mb_strtoupper(trim((string) ($linea['forma_pago'] ?: $metodo ?: 'OTRO')), 'UTF-8');
        if (str_contains($forma, 'CAJA PRINCIPAL') || $this->esFormaOculta($forma, $metodo) || $this->esFormaOcultaDashboard($forma, $metodo)) {
            return null;
        }
        $formaVisible = $this->etiquetaDashboard($forma);
        // TDD, TDC y etiqueta PUNTO DE VENTA: una sola fila (el crédito entra en el mismo punto).
        $esPos = ! empty($linea['punto_venta']) || ! empty($linea['agrupada'])
            || (($linea['codigo_cuenta'] ?? '') === self::CUENTA_PUNTOS)
            || in_array(strtoupper($metodo), ['TDD', 'TDC'], true)
            || $formaVisible === 'PUNTO DE VENTA'
            || $this->esPuntoDeVenta($metodo, $linea['forma_pago'] ?? null, $linea['cuenta'] ?? null);
        $transfDash = $this->cuentaTransferenciaDashboard($metodo, $linea);
        if ($esPos) {
            $clave = $this->clave('TDD', self::CUENTA_PUNTOS);
            $formaVisible = 'PUNTO DE VENTA';
            $cuentaDash = 'Todos los puntos de venta';
        } elseif ($transfDash !== null) {
            $clave = $this->clave($metodo, $transfDash);
            $formaVisible = $transfDash === self::CUENTA_PAGO_MOVIL ? 'PAGO MÓVIL' : $formaVisible;
            $cuentaDash = match ($transfDash) {
                self::CUENTA_PAGO_MOVIL => 'Todos los pagos móviles',
                self::CUENTA_TRANSF_BS => 'Todas las transferencias BS',
                default => 'Todas las transferencias $',
            };
        } else {
            $clave = (string) ($linea['clave'] ?? $this->clave($metodo, $linea['codigo_cuenta'] ?? ''));
            $cuentaDash = trim((string) ($linea['cuenta'] ?? '')) ?: null;
        }

        $suite = (float) ($linea['suite_usd'] ?? 0);
        $tesoreria = $linea['tesoreria_usd'] !== null ? (float) $linea['tesoreria_usd'] : 0.0;
        $esDevolucion = ($linea['regla'] ?? null) === 'devolucion'
            || $metodo === strtoupper((string) config('cuadre_caja.metodo_devolucion_efectivo', 'NDC1'));
        if ($esDevolucion) {
            $suite = $suite > 0 ? -$suite : $suite;
            $tesoreria = 0.0;
        }

        return [
            'clave' => $clave,
            'forma' => $formaVisible,
            'cuenta' => $cuentaDash,
            'suite' => $suite,
            'tesoreria' => $tesoreria,
        ];
    }

    /**
     * Fila solo del dashboard: facturas a crédito de Suite (ventas_documentos).
     * Suma a Suite / columnas de sede o caja; Tesorería y Diferencia quedan en 0.
     *
     * @param  Collection<int, CuadreCaja>  $cierres
     * @param  list<string>  $clavesCol
     * @return array<string, mixed>|null
     */
    private function filaFacturasCreditoDashboard(
        Carbon $desde,
        Carbon $hasta,
        string $modo,
        ?string $sede,
        Collection $cierres,
        array $clavesCol
    ): ?array {
        if (! $this->tieneTabla('ventas_documentos') || ! $this->tieneColumna('ventas_documentos', 'credito')) {
            return null;
        }

        $docs = DB::table('ventas_documentos')
            ->when($sede, fn ($q) => $q->whereRaw('UPPER(TRIM(sede)) = ?', [strtoupper($sede)]))
            ->whereBetween('fecha', [$desde->toDateString(), $hasta->toDateString()])
            ->where(fn ($q) => $q->whereNull('estado')->orWhereRaw("LOWER(estado) = 'registrado'"))
            ->where(fn ($q) => $q
                ->where(fn ($fac) => $fac->where('tipo_documento', 'FAC')->whereRaw('credito IS TRUE'))
                ->orWhere(fn ($dev) => $dev->where('tipo_documento', 'DEV')->where('total_credito_usd', '<>', 0)))
            ->get(['sede', 'usuario', 'tipo_documento', 'fecha', 'total_credito_usd']);

        if ($docs->isEmpty()) {
            return [
                'clave' => 'FACCRED|',
                'orden_clave' => 'ZZZ|FACCRED',
                'codigo_metodo' => 'FACCRED',
                'codigo_cuenta' => '',
                'forma_pago' => 'FACTURA A CREDITO',
                'forma' => 'FACTURA A CREDITO',
                'cuenta' => null,
                'por_columna' => [],
                'suite' => 0.0,
                'tesoreria' => 0.0,
                'excluir_de_diferencia' => true,
            ];
        }

        // usuario (cédula) → códigos de caja del día (para modo cajas).
        $cajasPorUsuario = [];
        foreach ($cierres as $cierre) {
            $u = preg_replace('/\D/', '', (string) $cierre->usuario) ?: trim((string) $cierre->usuario);
            if ($u === '') {
                continue;
            }
            $caja = trim((string) ($cierre->codigo_caja ?: ''));
            if ($caja === '') {
                continue;
            }
            $cajasPorUsuario[$u][] = $caja;
        }

        $porColumna = [];
        $suite = 0.0;
        foreach ($docs as $d) {
            $signo = strtoupper((string) $d->tipo_documento) === 'DEV' ? -1.0 : 1.0;
            $monto = round($signo * abs((float) $d->total_credito_usd), 2);
            if (abs($monto) < 0.005) {
                continue;
            }
            $suite = round($suite + $monto, 2);

            if ($modo === 'sedes') {
                $col = strtoupper(trim((string) $d->sede));
            } else {
                $u = preg_replace('/\D/', '', (string) $d->usuario) ?: trim((string) $d->usuario);
                $cajas = array_values(array_unique($cajasPorUsuario[$u] ?? []));
                if (count($cajas) === 1) {
                    $col = $cajas[0];
                } elseif (count($cajas) > 1) {
                    $noAdmon = array_values(array_filter($cajas, fn ($c) => ! str_contains(strtoupper($c), 'ADMON')));
                    $col = $noAdmon[0] ?? $cajas[0];
                } else {
                    $col = null;
                }
            }

            if ($col !== null && $col !== '' && in_array($col, $clavesCol, true)) {
                $porColumna[$col] = round(($porColumna[$col] ?? 0) + $monto, 2);
            }
        }

        return [
            'clave' => 'FACCRED|',
            'orden_clave' => 'ZZZ|FACCRED',
            'codigo_metodo' => 'FACCRED',
            'codigo_cuenta' => '',
            'forma_pago' => 'FACTURA A CREDITO',
            'forma' => 'FACTURA A CREDITO',
            'cuenta' => null,
            'por_columna' => $porColumna,
            'suite' => $suite,
            'tesoreria' => 0.0,
            'excluir_de_diferencia' => true,
        ];
    }

    /**
     * @return array{filas: list<array<string, mixed>>, totales: array<string, float|int>, ultimaCarga: array<string, string>}
     */
    public function consolidado(Carbon $desde, Carbon $hasta, ?string $sede = null, ?string $cajera = null, ?string $estado = null): array
    {
        if (! $this->tieneTabla('cuadres_caja')) {
            return ['filas' => [], 'totales' => $this->totales([]), 'ultimaCarga' => []];
        }

        // Calienta el cache de schema una sola vez (evita N viajes a information_schema).
        $this->tieneTabla('ventas_documentos');
        $this->tieneColumna('ventas_documentos', 'usuario');
        $this->tieneColumna('ventas_documentos', 'estacion');
        $this->tieneTabla('ventas_pagos');
        $this->tieneColumna('ventas_pagos', 'codigo_caja');

        $query = CuadreCaja::query()
            ->with(['pagos', 'conteos', 'lotes', 'conciliador'])
            ->whereBetween('fecha_cierre', [$desde->toDateString(), $hasta->toDateString().' 23:59:59']);
        if ($sede) {
            $this->aplicarFiltroSede($query, strtoupper(trim($sede)));
        }
        $cajera = trim((string) $cajera);
        if ($cajera !== '') {
            $like = '%'.mb_strtoupper($cajera, 'UTF-8').'%';
            $cedulas = Cliente::query()->whereRaw('UPPER(nombre) LIKE ?', [$like])->pluck('cedula')
                ->map(fn ($c) => $this->cedula((string) $c))
                ->filter()
                ->flatMap(fn ($c) => [$c, 'V'.$c, 'E'.$c])
                ->unique()
                ->values()
                ->all();
            $query->where(fn ($q) => $q->whereRaw('UPPER(usuario_nombre) LIKE ?', [$like])
                ->orWhereRaw('UPPER(usuario) LIKE ?', [$like])
                ->orWhereIn('usuario', $cedulas));
        }
        if ($estado === CuadreCaja::PENDIENTE) {
            $query->whereNull('conciliado_at');
        } elseif ($estado === CuadreCaja::CERRADO) {
            $query->where('estado_tesoreria', CuadreCaja::CERRADO);
        } elseif ($estado === CuadreCaja::PROCESADO) {
            $query->whereNotNull('conciliado_at')->where('estado_tesoreria', '<>', CuadreCaja::CERRADO);
        }

        $cierres = $query->orderBy('fecha_cierre')->orderBy('sede')->orderBy('codigo_caja')->orderBy('id_cierre')->get()
            ->reject(fn (CuadreCaja $c) => $this->esCajaOculta($c))
            ->values();
        $this->completarNombres($cierres);
        $this->prefetchDevolucionesParaCierres($cierres);
        $filas = $cierres
            ->map(function (CuadreCaja $c) {
                $r = $this->resumen($c);
                // El listado no pinta formas de pago; evita arrastrar arrays enormes.
                unset($r['lineas']);

                return ['cierre' => $c] + $r;
            })
            ->all();

        return [
            'filas' => $filas,
            'totales' => $this->totales($filas),
            'ultimaCarga' => $this->ultimaCarga(),
        ];
    }

    /**
     * Suite no siempre manda el nombre de la cajera, solo su cédula (a veces con "V"):
     * se toma de clientes / nómina (user) / otros cuadres y se persiste para no volver a mostrar la cédula.
     *
     * @param  iterable<CuadreCaja>  $cierres
     */
    public function completarNombres(iterable $cierres): void
    {
        $sinNombre = collect($cierres)->filter(function (CuadreCaja $c) {
            return $c->usuario && $this->nombreCajeraIncompleto($c->usuario_nombre, $c->usuario);
        });
        if ($sinNombre->isEmpty()) {
            return;
        }

        $cedulas = $sinNombre
            ->map(fn (CuadreCaja $c) => $this->cedula((string) $c->usuario))
            ->filter(fn ($c) => $c !== '')
            ->unique()
            ->values();

        $nombres = $this->nombresCajeraPorCedula($cedulas);

        foreach ($sinNombre as $cierre) {
            $nombre = $nombres[$this->cedula((string) $cierre->usuario)] ?? null;
            if ($nombre && ! $this->nombreCajeraIncompleto($nombre, (string) $cierre->usuario)) {
                $cierre->usuario_nombre = $nombre;
                if ($cierre->exists && $cierre->isDirty('usuario_nombre')) {
                    $cierre->saveQuietly();
                }
            }
        }
    }

    /**
     * True si no hay nombre útil (vacío o es la misma cédula).
     */
    private function nombreCajeraIncompleto(?string $nombre, string $usuario): bool
    {
        $nombre = trim((string) $nombre);
        if ($nombre === '') {
            return true;
        }

        $cedNombre = $this->cedula($nombre);
        $cedUsuario = $this->cedula($usuario);

        return $cedNombre !== '' && $cedUsuario !== '' && $cedNombre === $cedUsuario;
    }

    /**
     * Busca el nombre por cédula en clientes, usuarios de nómina y cuadres previos.
     *
     * @param  Collection<int, string>  $cedulas
     * @return array<string, string>
     */
    private function nombresCajeraPorCedula(Collection $cedulas): array
    {
        if ($cedulas->isEmpty()) {
            return [];
        }

        $nombres = [];
        $variantes = fn (Collection $ceds) => $ceds
            ->flatMap(fn ($c) => [$c, 'V'.$c, 'E'.$c, 'v'.$c, 'e'.$c])
            ->unique()
            ->values()
            ->all();

        // Clientes/nómina pueden guardar la cédula con puntos o guiones (27.590.436).
        // Se compara sin separadores para que coincida con la cédula de Suite (27590436).
        $whereCedula = function ($query, string $columna, Collection $ceds) use ($variantes): void {
            $vals = $variantes($ceds);
            $expr = "REPLACE(REPLACE(REPLACE(TRIM({$columna}), '.', ''), '-', ''), ' ', '')";
            $query->whereRaw($expr.' IN ('.implode(',', array_fill(0, count($vals), '?')).')', $vals);
        };

        if ($this->tieneTabla('clientes')) {
            $consultaClientes = Cliente::query();
            $whereCedula($consultaClientes, 'cedula', $cedulas);
            $clientes = $consultaClientes->get(['cedula', 'nombre']);
            foreach ($clientes as $cliente) {
                $ced = $this->cedula((string) $cliente->cedula);
                $nombre = trim((string) $cliente->nombre);
                if ($ced !== '' && $nombre !== '' && ! $this->nombreCajeraIncompleto($nombre, $ced)) {
                    $nombres[$ced] = $nombre;
                }
            }
        }

        $faltan = $cedulas->reject(fn ($c) => isset($nombres[$c]))->values();
        if ($faltan->isNotEmpty() && $this->tieneTabla('nomina_empleados')) {
            $empleados = NominaEmpleado::query()
                ->with(['cliente:id,cedula,nombre', 'user:id,name'])
                ->whereHas('cliente', fn ($q) => $whereCedula($q, 'cedula', $faltan))
                ->get();
            foreach ($empleados as $empleado) {
                $ced = $this->cedula((string) ($empleado->cliente?->cedula ?? ''));
                if ($ced === '' || isset($nombres[$ced])) {
                    continue;
                }
                $nombre = trim((string) ($empleado->cliente?->nombre ?: $empleado->user?->name));
                if ($nombre !== '' && ! $this->nombreCajeraIncompleto($nombre, $ced)) {
                    $nombres[$ced] = $nombre;
                }
            }
        }

        $faltan = $cedulas->reject(fn ($c) => isset($nombres[$c]))->values();
        if ($faltan->isNotEmpty() && $this->tieneTabla('cuadres_caja')) {
            $previos = CuadreCaja::query()
                ->whereNotNull('usuario_nombre')
                ->where('usuario_nombre', '!=', '')
                ->whereIn('usuario', $variantes($faltan))
                ->orderByDesc('id')
                ->get(['usuario', 'usuario_nombre']);
            foreach ($previos as $previo) {
                $ced = $this->cedula((string) $previo->usuario);
                $nombre = trim((string) $previo->usuario_nombre);
                if ($ced === '' || isset($nombres[$ced])) {
                    continue;
                }
                if ($nombre !== '' && ! $this->nombreCajeraIncompleto($nombre, (string) $previo->usuario)) {
                    $nombres[$ced] = $nombre;
                }
            }
        }

        // Users de la web: a veces el email (o el name) trae la cédula.
        $faltan = $cedulas->reject(fn ($c) => isset($nombres[$c]))->values();
        if ($faltan->isNotEmpty() && $this->tieneTabla('users')) {
            $users = User::query()
                ->where(function ($q) use ($faltan) {
                    foreach ($faltan as $ced) {
                        $q->orWhere('email', 'like', '%'.$ced.'%')
                            ->orWhere('name', 'like', '%'.$ced.'%');
                    }
                })
                ->get(['name', 'email']);
            foreach ($users as $user) {
                foreach ($faltan as $ced) {
                    if (isset($nombres[$ced])) {
                        continue;
                    }
                    $hay = str_contains((string) $user->email, $ced) || str_contains((string) $user->name, $ced);
                    $nombre = trim((string) $user->name);
                    if ($hay && $nombre !== '' && ! $this->nombreCajeraIncompleto($nombre, $ced)) {
                        $nombres[$ced] = $nombre;
                    }
                }
            }
        }

        return $nombres;
    }

    /**
     * Una línea por forma de pago y cuenta: lo de Suite y lo que contó Tesorería.
     *
     * @return list<array<string, mixed>>
     */
    public function lineas(CuadreCaja $cuadre): array
    {
        $factor = $cuadre->factor_cambio > 0 ? $cuadre->factor_cambio : null;
        $lineas = [];

        foreach ($cuadre->pagos as $pago) {
            /** @var CuadreCajaPago $pago */
            [$metodoPago, $formaPago] = $this->corregirCasheaMalCodificado($pago->codigo_metodo, $pago->forma_pago);
            if ($this->esFormaOculta($formaPago, $metodoPago)) {
                continue;
            }
            $clave = $this->clave($metodoPago, $pago->codigo_cuenta);
            $lineas[$clave] ??= $this->lineaVacia($clave, $metodoPago, $pago->codigo_cuenta, $formaPago, $pago->cuenta, $pago->en_dolares);
            $lineas[$clave]['suite'] += $pago->ingresos;
            $lineas[$clave]['suite_usd'] += $pago->ingresos_usd;
        }

        // Restar cobros clonados que Suite metió dos veces (mismo doc/monto/ref, otro id_movimiento).
        $fecha = $cuadre->fecha_cierre?->toDateString();
        if ($fecha) {
            $clones = app(VentasPagosClones::class)->montosClonPorMetodoCuenta(
                (string) $cuadre->sede,
                $fecha,
                $cuadre->codigo_caja ? (string) $cuadre->codigo_caja : null,
                $cuadre->usuario ? (string) $cuadre->usuario : null
            );
            foreach ($clones as $claveClon => $montos) {
                if (! isset($lineas[$claveClon])) {
                    continue;
                }
                $lineas[$claveClon]['suite'] = max(0, (float) $lineas[$claveClon]['suite'] - $montos['bs']);
                $lineas[$claveClon]['suite_usd'] = max(0, (float) $lineas[$claveClon]['suite_usd'] - $montos['usd']);
            }
        }

        foreach ($cuadre->conteos as $conteo) {
            /** @var CuadreCajaConteo $conteo */
            [$metodoConteo, $formaConteo] = $this->corregirCasheaMalCodificado($conteo->codigo_metodo, $conteo->forma_pago);
            if ($this->esFormaOculta($formaConteo, $metodoConteo)) {
                continue;
            }
            $clave = $this->clave($metodoConteo, $conteo->codigo_cuenta);
            $lineas[$clave] ??= $this->lineaVacia($clave, $metodoConteo, $conteo->codigo_cuenta, $formaConteo, $conteo->cuenta, $conteo->en_dolares);
            $lineas[$clave]['tesoreria'] = $conteo->monto;
        }

        // Las formas de pago de la pantalla de cierre de Suite, aunque la cajera no haya declarado nada en ellas.
        foreach ($this->formasDelCuadre((string) $cuadre->sede) as $forma) {
            $lineas[$forma['clave']] ??= $this->lineaVacia($forma['clave'], $forma['codigo_metodo'], $forma['codigo_cuenta'], $forma['forma_pago'], $forma['cuenta'], $forma['en_dolares']);
        }

        foreach ($cuadre->lotes as $lote) {
            /** @var CuadreCajaLote $lote */
            $clave = $this->clave($lote->codigo_metodo, $lote->codigo_cuenta);
            if ($lote->codigo_cuenta === self::CUENTA_PUNTOS) {
                $lineas[$clave] ??= $this->lineaVacia($clave, $lote->codigo_metodo, self::CUENTA_PUNTOS, null, null, false);
            }
            if (isset($lineas[$clave])) {
                $lineas[$clave]['lotes'][] = [
                    'banco' => $lote->banco,
                    'titular' => $lote->titular,
                    'lote' => $lote->lote,
                    'monto' => round((float) $lote->monto, 2),
                    'conciliado' => (bool) $lote->ingreso?->es_conciliado,
                ];
            }
        }
        $lineas = $this->agruparPuntosDeVenta($lineas);
        $lineas = $this->agruparTransferenciasBs($lineas);
        $lineas = $this->agruparKrece($lineas);
        $lineas = $this->aplicarReglasSuite($lineas, $cuadre, $factor);
        $lineas = $this->aplicarDevolucionesPorMetodo($lineas, $cuadre, $factor);

        foreach ($lineas as &$linea) {
            $linea['suite'] = round($linea['suite'], 2);
            $linea['suite_usd'] = round($linea['suite_usd'], 2);
            $regla = $linea['regla'] ?? null;
            if ($regla === 'devolucion') {
                // Solo lectura: lo contado es lo devuelto, y entra entero a la diferencia.
                $linea['tesoreria'] = $linea['suite'];
                $linea['tesoreria_usd'] = $linea['suite_usd'];
                $linea['diferencia_usd'] = $linea['suite_usd'];

                continue;
            }
            if ($regla === 'no_suma') {
                continue;
            }
            if ($linea['tesoreria'] !== null) {
                $usd = $linea['en_dolares'] ? $linea['tesoreria'] : ($factor ? $linea['tesoreria'] / $factor : 0.0);
                $linea['tesoreria_usd'] = round($usd, 2);
            } elseif ($cuadre->conciliado()) {
                $linea['tesoreria_usd'] = 0.0;
            }
            if ($linea['tesoreria_usd'] !== null) {
                $linea['diferencia_usd'] = round($linea['tesoreria_usd'] - $linea['suite_usd'], 2);
            }
        }
        unset($linea);

        return $this->ordenarComoSuite(array_values($lineas), (string) $cuadre->sede);
    }

    /**
     * Reglas de las formas de pago de Suite (config cuadre_caja): la nota de crédito no suma y el efectivo
     * devuelto se calcula de las devoluciones de la cajera y suma a lo contado.
     *
     * @param  array<string, array<string, mixed>>  $lineas
     * @return array<string, array<string, mixed>>
     */
    private function aplicarReglasSuite(array $lineas, CuadreCaja $cuadre, ?float $factor): array
    {
        $noSuman = array_map('strtoupper', config('cuadre_caja.metodos_no_suman', []));
        $metodoDevolucion = strtoupper((string) config('cuadre_caja.metodo_devolucion_efectivo', ''));

        $notaCreditoBs = 0.0;
        foreach ($lineas as &$l) {
            $metodo = strtoupper((string) $l['codigo_metodo']);
            if (in_array($metodo, $noSuman, true)) {
                $l['regla'] = 'no_suma';
                $notaCreditoBs += $l['en_dolares'] ? $l['suite'] * (float) $factor : $l['suite'];
            }
        }
        unset($l);

        if ($metodoDevolucion === '') {
            return $lineas;
        }
        $clave = $this->clave($metodoDevolucion, '');
        $devueltoSuite = $this->efectivoDevolucionSuite($cuadre);
        $devolucion = $devueltoSuite === null ? $this->devolucionesBs($cuadre) : null;
        $devueltoBs = $devolucion[0] ?? null;
        $yaSinNotas = (bool) ($devolucion[1] ?? false);
        $estimadoBs = $devueltoBs !== null ? ($yaSinNotas ? $devueltoBs : $devueltoBs - $notaCreditoBs) : 0.0;
        if (! isset($lineas[$clave]) && (
            ($devueltoSuite !== null && abs($devueltoSuite) > 0.009)
            || ($devueltoSuite === null && $estimadoBs > 0.009)
        )) {
            $lineas[$clave] = $this->lineaVacia($clave, $metodoDevolucion, '', 'EFECTIVO DEVOLUCION', null, false);
        }
        if (isset($lineas[$clave])) {
            $linea = &$lineas[$clave];
            $linea['regla'] = 'devolucion';
            if ($devueltoSuite !== null) {
                // El cierre de Suite ya separó lo devuelto en efectivo de lo que salió por nota de crédito.
                $bs = round($devueltoSuite, 2);
                $linea['suite'] = $bs;
                $linea['suite_usd'] = $factor ? round($bs / $factor, 2) : 0.0;
            } elseif (abs($linea['suite']) < 0.009 && $devueltoBs !== null) {
                // Sin el monto del cierre: si ya se sabe qué devolución quedó en nota pendiente,
                // esa no entra. Si todavía no está ese dato, devoluciones del día − notas cobradas hoy.
                $bs = max(0.0, round($yaSinNotas ? $devueltoBs : $devueltoBs - $notaCreditoBs, 2));
                $linea['suite'] = $bs;
                $linea['suite_usd'] = $factor ? round($bs / $factor, 2) : 0.0;
            }
            unset($linea);
        }

        return $lineas;
    }

    /**
     * Reparte las devoluciones de config cuadre_caja.devoluciones_por_metodo entre las formas de pago
     * de su factura original, restándolas de lo declarado en Suite. Lo pagado en Bs se convierte con la tasa del cierre.
     *
     * @param  array<string, array<string, mixed>>  $lineas
     * @return array<string, array<string, mixed>>
     */
    private function aplicarDevolucionesPorMetodo(array $lineas, CuadreCaja $cuadre, ?float $factor): array
    {
        $sede = strtoupper(trim((string) $cuadre->sede));
        $fecha = $cuadre->fecha_cierre?->toDateString();
        $caja = strtoupper(trim((string) $cuadre->codigo_caja));
        $numeros = [];
        foreach (config('cuadre_caja.devoluciones_por_metodo', []) as $d) {
            if (strtoupper((string) $d['sede']) === $sede && $d['fecha'] === $fecha && strtoupper((string) $d['caja']) === $caja) {
                $numeros[] = (string) $d['devolucion'];
            }
        }
        if ($numeros === []) {
            return $lineas;
        }

        // Sin el monto del cierre de Suite, la estimación ya incluye estas devoluciones.
        $devueltoSuite = $this->efectivoDevolucionSuite($cuadre);
        if ($devueltoSuite === null
            || ! $this->tieneTabla('ventas_pagos')
            || ! $this->tieneColumna('ventas_documentos', 'usuario')
            || ! $this->tieneColumna('ventas_documentos', 'factura_origen')) {
            return $lineas;
        }

        $ced = $this->cedula((string) $cuadre->usuario);
        $devs = DB::table('ventas_documentos')
            ->where('sede', $cuadre->sede)
            ->whereBetween('fecha', [$fecha, $fecha.' 23:59:59'])
            ->where('tipo_documento', 'DEV')
            ->where(fn ($q) => $q->whereNull('estado')->orWhereRaw("LOWER(estado) = 'registrado'"))
            ->get(['numero_documento', 'factura_origen', 'usuario', 'total_neto_bs', 'total_neto_usd'])
            ->filter(fn ($d) => $ced !== '' && $this->cedula((string) $d->usuario) === $ced);
        $fueraBs = (float) $devs->sum('total_neto_bs') - $devueltoSuite;
        $noSuman = array_map('strtoupper', config('cuadre_caja.metodos_no_suman', []));

        foreach ($devs as $dev) {
            $numero = trim((string) $dev->numero_documento);
            $factura = trim((string) $dev->factura_origen);
            if (! in_array($numero, $numeros, true) || $factura === '' || $fueraBs < (float) $dev->total_neto_bs - 1) {
                continue;
            }
            $notaUsada = $noSuman !== [] && DB::table('ventas_pagos')
                ->where('sede', $cuadre->sede)
                ->where('fecha', '>=', $fecha)
                ->whereIn('codigo_metodo', $noSuman)
                ->where('referencia', $factura)
                ->exists();
            if ($notaUsada) {
                continue;
            }

            $pagos = DB::table('ventas_pagos')
                ->where('sede', $cuadre->sede)
                ->where('numero_documento', $factura)
                ->where(fn ($q) => $q->whereNull('origen')->orWhere('origen', 'FACVEN'))
                ->orderBy('id')
                ->get();
            $clones = array_flip(app(VentasPagosClones::class)->idsClon($pagos));
            $pagos = $pagos->reject(fn ($p) => isset($clones[(int) $p->id]));
            $pagadoUsd = (float) $pagos->sum('monto_usd');
            if ($pagadoUsd <= 0) {
                continue;
            }
            $devueltoUsd = (float) $dev->total_neto_usd;
            $proporcion = $devueltoUsd > 0 && $devueltoUsd < $pagadoUsd - 0.05 ? $devueltoUsd / $pagadoUsd : 1.0;
            $fueraBs -= (float) $dev->total_neto_bs;

            foreach ($pagos as $p) {
                [$metodo, $forma] = $this->corregirCasheaMalCodificado($p->codigo_metodo, $p->forma_pago);
                $metodo = strtoupper(trim($metodo));
                if ($this->esFormaOculta($forma, $metodo) || in_array($metodo, $noSuman, true)) {
                    continue;
                }
                $enDolares = (bool) $p->en_dolares;
                $clave = $this->clave($metodo, $p->codigo_cuenta);
                $nueva = $this->lineaVacia($clave, $metodo, $p->codigo_cuenta, $forma, $p->cuenta, $enDolares);
                if ($nueva['punto_venta'] && ! $enDolares) {
                    $clave = $this->clave('TDD', self::CUENTA_PUNTOS);
                } elseif ($metodo === 'TRFBS' && ! $enDolares) {
                    $clave = $this->clave('TRFBS', $this->esPagoMovil($p->cuenta, $p->codigo_cuenta) ? self::CUENTA_PAGO_MOVIL : self::CUENTA_TRANSF_BS);
                } elseif ($this->esLineaKrece($nueva)) {
                    $clave = '05|';
                }
                if (! isset($lineas[$clave])) {
                    if ($clave !== $nueva['clave']) {
                        continue;
                    }
                    $lineas[$clave] = $nueva;
                }

                $monto = round((float) ($enDolares ? $p->monto_usd : $p->monto_bs) * $proporcion, 2);
                $usd = $enDolares ? $monto : ($factor ? round($monto / $factor, 2) : 0.0);
                if ($usd <= 0) {
                    continue;
                }
                $lineas[$clave]['suite'] -= $monto;
                $lineas[$clave]['suite_usd'] -= $usd;
            }
        }

        return $lineas;
    }

    /**
     * Precarga devoluciones/estaciones de todos los cierres del listado (pocas queries
     * por sede+día en vez de 2–3 por caja).
     *
     * @param  Collection<int, CuadreCaja>  $cierres
     */
    private function prefetchDevolucionesParaCierres(Collection $cierres): void
    {
        if ($cierres->isEmpty()
            || ! $this->tieneTabla('ventas_documentos')
            || ! $this->tieneColumna('ventas_documentos', 'usuario')) {
            return;
        }

        $porDia = $cierres->filter(fn (CuadreCaja $c) => $c->usuario && $c->fecha_cierre)
            ->groupBy(fn (CuadreCaja $c) => strtoupper((string) $c->sede).'|'.$c->fecha_cierre->toDateString());

        foreach ($porDia as $claveDia => $grupo) {
            [$sede, $fecha] = explode('|', $claveDia, 2);
            /** @var Collection<int, CuadreCaja> $grupo */
            $this->cargarMapeoEstacionesDelDia($sede, $fecha, $grupo);

            $devs = DB::table('ventas_documentos')
                ->where('sede', $sede)
                ->whereBetween('fecha', [$fecha, $fecha.' 23:59:59'])
                ->where('tipo_documento', 'DEV')
                ->where(fn ($q) => $q->whereNull('estado')->orWhereRaw("LOWER(estado) = 'registrado'"))
                ->get($this->columnasDevolucion());

            $hermanas = $this->cuadresDelDiaPorUsuario($sede, $fecha, $grupo);

            foreach ($grupo as $c) {
                $ced = $this->cedula((string) $c->usuario);
                $cacheKey = $claveDia.'|'.$ced.'|'.(string) $c->codigo_caja;
                if (array_key_exists($cacheKey, $this->devolucionesCache)) {
                    continue;
                }
                $this->devolucionesCache[$cacheKey] = $this->sumarDevolucionesDeCaja(
                    $c,
                    $fecha,
                    $devs,
                    $hermanas[$ced] ?? collect([$c])
                );
            }
        }
    }

    /**
     * EFECTIVO DEVOLUCIÓN que Suite guardó en el cierre. Null si todavía no se subió:
     * en ese caso el arqueo lo estima con las devoluciones de la cajera.
     */
    private function efectivoDevolucionSuite(CuadreCaja $cuadre): ?float
    {
        if (! $this->tieneColumna('cuadres_caja', 'efectivo_devolucion_bs')) {
            return null;
        }
        $monto = $cuadre->efectivo_devolucion_bs;
        if ($monto === null || $monto === '') {
            return null;
        }

        return (float) $monto;
    }

    /**
     * Total en Bs de las devoluciones de esa cajera ese día, atribuidas a esta caja.
     * Suite no guarda codigo_caja en el DEV: se usa (1) nombre de estación tipo caja-03,
     * (2) estación de ventas del día vía pagos, (3) la caja principal del cajero si la
     * estación no está reclamada por otra caja. Así CAJA 01 y CAJA ADMON no comparten el monto.
     */
    private function devolucionesBs(CuadreCaja $cuadre): ?array
    {
        if (! $this->tieneTabla('ventas_documentos') || ! $this->tieneColumna('ventas_documentos', 'usuario') || ! $cuadre->usuario || ! $cuadre->fecha_cierre) {
            return null;
        }
        $fecha = $cuadre->fecha_cierre->toDateString();
        $cedula = $this->cedula((string) $cuadre->usuario);
        $cacheKey = strtoupper((string) $cuadre->sede).'|'.$fecha.'|'.$cedula.'|'.(string) $cuadre->codigo_caja;
        if (array_key_exists($cacheKey, $this->devolucionesCache)) {
            return $this->devolucionesCache[$cacheKey];
        }

        $devs = DB::table('ventas_documentos')
            ->where('sede', $cuadre->sede)
            ->whereBetween('fecha', [$fecha, $fecha.' 23:59:59'])
            ->where('tipo_documento', 'DEV')
            ->where(fn ($q) => $q->whereNull('estado')->orWhereRaw("LOWER(estado) = 'registrado'"))
            ->get($this->columnasDevolucion());

        $hermanas = $this->cuadresDelDiaPorUsuario((string) $cuadre->sede, $fecha, collect([$cuadre]))[$cedula] ?? collect([$cuadre]);

        return $this->devolucionesCache[$cacheKey] = $this->sumarDevolucionesDeCaja($cuadre, $fecha, $devs, $hermanas);
    }

    /** @return list<string> */
    private function columnasDevolucion(): array
    {
        $columnas = ['usuario', 'estacion', 'total_neto_bs'];
        if ($this->tieneColumna('ventas_documentos', 'nota_credito_estado')) {
            $columnas[] = 'nota_credito_estado';
            $columnas[] = 'nota_credito_bs';
        }

        return $columnas;
    }

    /**
     * Efectivo de una devolución. Null si Suite todavía no subió el estado de la nota.
     * PENDIENTE o PROCESADO: la nota quedó, no salió de caja. PROCESADO_DEV o sin nota: sí se liquidó.
     */
    private function efectivoDeLaDevolucion(object $dev): ?float
    {
        if (! $this->tieneColumna('ventas_documentos', 'nota_credito_estado')) {
            return null;
        }
        $estado = strtoupper(trim((string) ($dev->nota_credito_estado ?? '')));
        if ($estado === '') {
            return null;
        }
        $total = (float) ($dev->total_neto_bs ?? 0);
        if (in_array($estado, ['PROCESADO_DEV', 'SIN_NOTA'], true)) {
            return $total;
        }
        $nota = (float) ($dev->nota_credito_bs ?? 0);

        return max(0.0, $total - $nota);
    }

    /**
     * @param  Collection<int, object{usuario?: mixed, estacion?: mixed, total_neto_bs?: mixed}>  $devs
     * @param  Collection<int, CuadreCaja>  $hermanas
     */
    private function sumarDevolucionesDeCaja(CuadreCaja $cuadre, string $fecha, Collection $devs, Collection $hermanas): array
    {
        $ced = $this->cedula((string) $cuadre->usuario);
        $suma = 0.0;
        $efectivo = 0.0;
        $separadas = true;
        $hubo = false;
        foreach ($devs as $d) {
            // Comparar por dígitos (ignora V/E, guiones y mayúsculas).
            if ($ced === '' || $this->cedula((string) ($d->usuario ?? '')) !== $ced) {
                continue;
            }
            if (! $this->devolucionPerteneceACaja((string) ($d->estacion ?? ''), $cuadre, $fecha, $hermanas)) {
                continue;
            }
            $hubo = true;
            $suma += (float) ($d->total_neto_bs ?? 0);
            $parte = $this->efectivoDeLaDevolucion($d);
            if ($parte === null) {
                $separadas = false;
            } else {
                $efectivo += $parte;
            }
        }
        if (! $hubo) {
            $separadas = $this->tieneColumna('ventas_documentos', 'nota_credito_estado');
        }

        return [round($separadas ? $efectivo : $suma, 2), $separadas];
    }

    /**
     * @param  Collection<int, CuadreCaja>  $hermanas  cajas del mismo cajero ese día
     */
    private function devolucionPerteneceACaja(string $estacion, CuadreCaja $cuadre, string $fecha, Collection $hermanas): bool
    {
        $estacion = trim($estacion);
        $hermanasVisibles = $hermanas->reject(fn (CuadreCaja $c) => $this->esCajaOculta($c))->values();
        if ($hermanasVisibles->isEmpty()) {
            $hermanasVisibles = collect([$cuadre]);
        }

        if ($estacion !== '' && $this->estacionCoincideConCaja($estacion, $cuadre)) {
            return true;
        }

        $mapeadas = $this->estacionesDeLaCaja($cuadre, $fecha);
        if ($mapeadas !== null && $mapeadas !== [] && $estacion !== '' && in_array($estacion, $mapeadas, true)) {
            // Misma estación en varias cajas del cajero: solo la principal la cuenta (evita doble NDC1).
            if ($this->estacionMapeadaEnVariasHermanas($estacion, $fecha, $hermanasVisibles)) {
                return $this->esCajaPrincipalDelUsuario($cuadre, $hermanasVisibles);
            }

            return true;
        }

        if ($estacion !== '' && $this->estacionReclamadaPorOtraCaja($estacion, $cuadre, $fecha, $hermanasVisibles)) {
            return false;
        }

        // Estación vacía o sin dueño claro: solo la caja principal del cajero (no ADMON si hay otra).
        return $this->esCajaPrincipalDelUsuario($cuadre, $hermanasVisibles);
    }

    private function estacionCoincideConCaja(string $estacion, CuadreCaja $cuadre): bool
    {
        $est = mb_strtolower(trim($estacion), 'UTF-8');
        $codigo = mb_strtoupper(trim((string) $cuadre->codigo_caja), 'UTF-8');
        $desc = mb_strtoupper(trim((string) ($cuadre->descripcion_caja ?: '')), 'UTF-8');
        $esAdmon = str_contains($codigo, 'ADMON') || str_contains($desc, 'ADMON') || str_contains($desc, 'ADMIN');

        if ($esAdmon) {
            return str_contains($est, 'admon') || str_contains($est, 'admin');
        }

        $num = null;
        if (preg_match('/(\d+)/', $codigo, $m)) {
            $num = (int) $m[1];
        } elseif (preg_match('/(\d+)/', $desc, $m)) {
            $num = (int) $m[1];
        }
        if ($num === null) {
            return false;
        }

        $n = (string) $num;
        $nPad = str_pad($n, 2, '0', STR_PAD_LEFT);

        return (bool) preg_match(
            '/(?:^|[^a-z0-9])(?:caja|cja|sti[\s\-_#\.]*caja)[\s\-_\/#\.]*0*'.$n.'(?:[^0-9]|$)/u',
            $est
        ) || (bool) preg_match('/(?:^|[^a-z0-9])caja'.$nPad.'(?:[^0-9]|$)/u', $est);
    }

    /**
     * @param  Collection<int, CuadreCaja>  $hermanas
     */
    private function estacionMapeadaEnVariasHermanas(string $estacion, string $fecha, Collection $hermanas): bool
    {
        $hits = 0;
        foreach ($hermanas as $otra) {
            $lista = $this->estacionesDeLaCaja($otra, $fecha);
            if ($lista !== null && in_array($estacion, $lista, true)) {
                $hits++;
                if ($hits > 1) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param  Collection<int, CuadreCaja>  $hermanas
     */
    private function estacionReclamadaPorOtraCaja(string $estacion, CuadreCaja $cuadre, string $fecha, Collection $hermanas): bool
    {
        foreach ($hermanas as $otra) {
            if ((string) $otra->codigo_caja === (string) $cuadre->codigo_caja) {
                continue;
            }
            if ($this->estacionCoincideConCaja($estacion, $otra)) {
                return true;
            }
            $mapeadas = $this->estacionesDeLaCaja($otra, $fecha);
            if ($mapeadas !== null && in_array($estacion, $mapeadas, true)) {
                return true;
            }
        }

        // También estaciones mapeadas a otras cajas del día (aunque sea otro cajero).
        $sede = strtoupper((string) $cuadre->sede);
        $mapeoKey = $sede.'|'.$fecha;
        if (! empty($this->hayMapeoEstacionCache[$mapeoKey])) {
            foreach ($this->estacionesCache as $key => $lista) {
                if (! is_array($lista) || $lista === []) {
                    continue;
                }
                if (! str_starts_with((string) $key, $sede.'|'.$fecha.'|')) {
                    continue;
                }
                $cajaKey = substr((string) $key, strlen($sede.'|'.$fecha.'|'));
                if ($cajaKey === (string) $cuadre->codigo_caja) {
                    continue;
                }
                if (in_array($estacion, $lista, true)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param  Collection<int, CuadreCaja>  $hermanas
     */
    private function esCajaPrincipalDelUsuario(CuadreCaja $cuadre, Collection $hermanas): bool
    {
        $ordenadas = $hermanas->sortBy(function (CuadreCaja $c) {
            $codigo = mb_strtoupper(trim((string) $c->codigo_caja), 'UTF-8');
            $desc = mb_strtoupper(trim((string) ($c->descripcion_caja ?: '')), 'UTF-8');
            $admon = str_contains($codigo, 'ADMON') || str_contains($desc, 'ADMON') || str_contains($desc, 'ADMIN') ? 1 : 0;
            $num = 999;
            if (preg_match('/(\d+)/', $codigo, $m) || preg_match('/(\d+)/', $desc, $m)) {
                $num = (int) $m[1];
            }

            return sprintf('%d-%03d-%s', $admon, $num, $codigo);
        })->values();

        $principal = $ordenadas->first();

        return $principal && (string) $principal->codigo_caja === (string) $cuadre->codigo_caja;
    }

    /**
     * Cajas del mismo día/sede indexadas por cédula del cajero.
     *
     * @param  Collection<int, CuadreCaja>  $conocidas
     * @return array<string, Collection<int, CuadreCaja>>
     */
    private function cuadresDelDiaPorUsuario(string $sede, string $fecha, Collection $conocidas): array
    {
        $todos = CuadreCaja::query()
            ->where('sede', $sede)
            ->whereDate('fecha_cierre', $fecha)
            ->get(['id', 'sede', 'fecha_cierre', 'codigo_caja', 'descripcion_caja', 'usuario']);

        if ($todos->isEmpty()) {
            $todos = $conocidas;
        } else {
            foreach ($conocidas as $c) {
                if (! $todos->contains(fn (CuadreCaja $x) => (int) $x->id === (int) $c->id)) {
                    $todos->push($c);
                }
            }
        }

        $out = [];
        foreach ($todos as $c) {
            if ($this->esCajaOculta($c)) {
                continue;
            }
            $ced = $this->cedula((string) $c->usuario);
            if ($ced === '') {
                continue;
            }
            $out[$ced] ??= collect();
            $out[$ced]->push($c);
        }

        return $out;
    }

    /**
     * @param  Collection<int, CuadreCaja>  $grupo
     */
    private function cargarMapeoEstacionesDelDia(string $sede, string $fecha, Collection $grupo): void
    {
        $puedeEstacion = $this->tieneColumna('ventas_documentos', 'estacion')
            && $this->tieneTabla('ventas_pagos')
            && $this->tieneColumna('ventas_pagos', 'codigo_caja');
        if (! $puedeEstacion) {
            return;
        }

        $claveDia = strtoupper($sede).'|'.$fecha;
        if (array_key_exists($claveDia, $this->hayMapeoEstacionCache)) {
            return;
        }

        $pares = DB::table('ventas_pagos as p')
            ->join('ventas_documentos as d', function ($j) {
                $j->on('p.sede', '=', 'd.sede')
                    ->on('p.numero_documento', '=', 'd.numero_documento');
            })
            ->where('p.sede', $sede)
            ->whereBetween('p.fecha', [$fecha, $fecha.' 23:59:59'])
            ->whereBetween('d.fecha', [$fecha, $fecha.' 23:59:59'])
            ->whereNotNull('d.estacion')->where('d.estacion', '!=', '')
            ->whereNotNull('p.codigo_caja')->where('p.codigo_caja', '!=', '')
            ->select('d.estacion', 'p.codigo_caja')
            ->distinct()
            ->get();
        $this->hayMapeoEstacionCache[$claveDia] = $pares->isNotEmpty();
        $porCaja = [];
        foreach ($pares as $p) {
            $porCaja[(string) $p->codigo_caja][(string) $p->estacion] = true;
        }
        foreach ($grupo as $c) {
            $caja = (string) $c->codigo_caja;
            $this->estacionesCache[$claveDia.'|'.$caja] = isset($porCaja[$caja])
                ? array_keys($porCaja[$caja])
                : ($this->hayMapeoEstacionCache[$claveDia] ? [] : null);
        }
    }

    /**
     * Estaciones (PCs) que ese día cobraron con el codigo_caja del cuadre.
     * null = no hay mapeo ese día en la sede. [] = hay mapeo pero esta caja no aparece.
     *
     * @return list<string>|null
     */
    private function estacionesDeLaCaja(CuadreCaja $cuadre, string $fecha): ?array
    {
        if (! $this->tieneColumna('ventas_documentos', 'estacion')
            || ! $this->tieneTabla('ventas_pagos')
            || ! $this->tieneColumna('ventas_pagos', 'codigo_caja')
            || ! $cuadre->codigo_caja) {
            return null;
        }

        $sede = (string) $cuadre->sede;
        $caja = (string) $cuadre->codigo_caja;
        $cacheKey = strtoupper($sede).'|'.$fecha.'|'.$caja;
        if (array_key_exists($cacheKey, $this->estacionesCache)) {
            return $this->estacionesCache[$cacheKey];
        }

        $this->cargarMapeoEstacionesDelDia($sede, $fecha, collect([$cuadre]));
        if (array_key_exists($cacheKey, $this->estacionesCache)) {
            return $this->estacionesCache[$cacheKey];
        }

        $mapeoKey = strtoupper($sede).'|'.$fecha;
        if (empty($this->hayMapeoEstacionCache[$mapeoKey])) {
            return $this->estacionesCache[$cacheKey] = null;
        }

        return $this->estacionesCache[$cacheKey] = DB::table('ventas_pagos as p')
            ->join('ventas_documentos as d', function ($j) {
                $j->on('p.sede', '=', 'd.sede')
                    ->on('p.numero_documento', '=', 'd.numero_documento');
            })
            ->where('p.sede', $sede)
            ->whereBetween('p.fecha', [$fecha, $fecha.' 23:59:59'])
            ->whereBetween('d.fecha', [$fecha, $fecha.' 23:59:59'])
            ->where('p.codigo_caja', $caja)
            ->whereNotNull('d.estacion')
            ->where('d.estacion', '!=', '')
            ->distinct()
            ->pluck('d.estacion')
            ->map(fn ($e) => (string) $e)
            ->values()
            ->all();
    }

    /**
     * Todos los puntos de venta en Bs, débito y crédito, van en una sola línea TARJ. DÉBITO.
     * Se cobran en el mismo punto: se suman lo de Suite, lo contado y los lotes. Cada lote conserva
     * su banco y titular, que es con lo que se concilia.
     *
     * @param  array<string, array<string, mixed>>  $lineas
     * @return array<string, array<string, mixed>>
     */
    private function agruparPuntosDeVenta(array $lineas): array
    {
        $grupo = [];
        foreach ($lineas as $clave => $l) {
            if ($l['punto_venta'] && ! $l['en_dolares']) {
                $grupo[$clave] = $l;
            }
        }
        if ($grupo === []) {
            return $lineas;
        }

        $reales = array_filter($grupo, fn ($l) => $l['codigo_cuenta'] !== self::CUENTA_PUNTOS);
        $principal = collect($reales ?: $grupo)->sortByDesc(fn ($l) => $l['suite'])->first();
        $contados = array_filter($grupo, fn ($l) => $l['tesoreria'] !== null);
        $claveGrupo = $this->clave('TDD', self::CUENTA_PUNTOS);
        $formaDebito = collect($grupo)->first(
            fn ($l) => strtoupper((string) $l['codigo_metodo']) === 'TDD' && $l['forma_pago'] && $l['forma_pago'] !== 'TDD'
        );
        $forma = $formaDebito['forma_pago']
            ?? collect($grupo)->pluck('forma_pago')->first(fn ($f) => $f && ! in_array($f, ['TDD', 'TDC'], true))
            ?? $principal['forma_pago'];

        foreach (array_keys($grupo) as $c) {
            unset($lineas[$c]);
        }
        $lineas[$claveGrupo] = [
            'clave' => $claveGrupo,
            'codigo_metodo' => 'TDD',
            'codigo_cuenta' => self::CUENTA_PUNTOS,
            'forma_pago' => $forma,
            'cuenta' => $principal['cuenta'],
            'en_dolares' => false,
            'suite' => array_sum(array_column($grupo, 'suite')),
            'suite_usd' => array_sum(array_column($grupo, 'suite_usd')),
            'tesoreria' => $contados ? array_sum(array_column($contados, 'tesoreria')) : null,
            'tesoreria_usd' => null,
            'diferencia_usd' => null,
            'punto_venta' => true,
            'regla' => null,
            'agrupada' => true,
            'origenes' => array_values(array_unique(array_map(fn ($l) => $l['codigo_cuenta'], $reales))),
            'orden_clave' => $principal['clave'],
            'lotes' => array_merge(...array_values(array_map(fn ($l) => $l['lotes'], $grupo))),
        ];

        return $lineas;
    }

    /**
     * Transferencias en Bs: una línea con todas las cuentas, y otra aparte con las de pago móvil.
     * Lo ya contado cuenta por cuenta se suma, para que una caja procesada conserve su diferencia.
     *
     * @param  array<string, array<string, mixed>>  $lineas
     * @return array<string, array<string, mixed>>
     */
    private function agruparTransferenciasBs(array $lineas): array
    {
        $grupos = [
            self::CUENTA_TRANSF_BS => [],
            self::CUENTA_PAGO_MOVIL => [],
        ];
        foreach ($lineas as $clave => $l) {
            if (strtoupper((string) ($l['codigo_metodo'] ?? '')) !== 'TRFBS' || ! empty($l['en_dolares'])) {
                continue;
            }
            $cuentaGrupo = $this->esPagoMovil($l['cuenta'] ?? null, $l['codigo_cuenta'] ?? null)
                || ($l['codigo_cuenta'] ?? '') === self::CUENTA_PAGO_MOVIL
                ? self::CUENTA_PAGO_MOVIL
                : self::CUENTA_TRANSF_BS;
            $grupos[$cuentaGrupo][$clave] = $l;
        }

        foreach ($grupos as $cuentaGrupo => $grupo) {
            if ($grupo === []) {
                continue;
            }
            $reales = array_filter(
                $grupo,
                fn ($l) => ! in_array($l['codigo_cuenta'], [self::CUENTA_TRANSF_BS, self::CUENTA_PAGO_MOVIL], true)
            );
            $principal = collect($reales ?: $grupo)->sortByDesc(fn ($l) => $l['suite'])->first();
            $contados = array_filter($grupo, fn ($l) => $l['tesoreria'] !== null);
            $claveGrupo = $this->clave('TRFBS', $cuentaGrupo);
            $esPm = $cuentaGrupo === self::CUENTA_PAGO_MOVIL;

            foreach (array_keys($grupo) as $c) {
                unset($lineas[$c]);
            }
            $lineas[$claveGrupo] = [
                'clave' => $claveGrupo,
                'codigo_metodo' => 'TRFBS',
                'codigo_cuenta' => $cuentaGrupo,
                'forma_pago' => $esPm ? 'PAGO MÓVIL' : 'TRANSFERENCIA BS',
                'cuenta' => $esPm ? 'Todos los pagos móviles' : 'Todas las transferencias BS',
                'en_dolares' => false,
                'suite' => array_sum(array_column($grupo, 'suite')),
                'suite_usd' => array_sum(array_column($grupo, 'suite_usd')),
                'tesoreria' => $contados ? array_sum(array_column($contados, 'tesoreria')) : null,
                'tesoreria_usd' => null,
                'diferencia_usd' => null,
                'punto_venta' => false,
                'regla' => null,
                'agrupada' => true,
                'origenes' => array_values(array_unique(array_map(fn ($l) => (string) $l['codigo_cuenta'], $reales))),
                'orden_clave' => $esPm ? 'TRFBS|BNC01' : 'TRFBS|4025',
                'lotes' => [],
            ];
        }

        return $lineas;
    }

    /**
     * Suite manda Krece como FLEXPLAY (05) o como KRECE (04). En el arqueo es una sola línea KRECE,
     * para que no se vea Flexplay dos veces junto a Flexpay.
     *
     * @param  array<string, array<string, mixed>>  $lineas
     * @return array<string, array<string, mixed>>
     */
    private function agruparKrece(array $lineas): array
    {
        $grupo = [];
        foreach ($lineas as $clave => $l) {
            if ($this->esLineaKrece($l)) {
                $grupo[$clave] = $l;
            }
        }
        if ($grupo === []) {
            return $lineas;
        }

        $conPlata = array_filter($grupo, fn ($l) => abs((float) $l['suite']) > 0.009 || $l['tesoreria'] !== null);
        $base = $conPlata !== [] ? collect($conPlata)->sortByDesc(fn ($l) => abs((float) $l['suite_usd']))->first() : ($grupo['05|'] ?? reset($grupo));
        $monedas = array_values(array_unique(array_map(fn ($l) => ! empty($l['en_dolares']) ? 'usd' : 'bs', $conPlata ?: [$base])));
        $enDolares = count($monedas) === 1 ? ($monedas[0] === 'usd') : true;
        $suiteUsd = array_sum(array_column($grupo, 'suite_usd'));
        $suite = $enDolares ? $suiteUsd : array_sum(array_map(fn ($l) => ! empty($l['en_dolares']) ? (float) $l['suite_usd'] : (float) $l['suite'], $grupo));
        $contados = array_filter($grupo, fn ($l) => $l['tesoreria'] !== null);
        $tesoreria = null;
        if ($contados !== []) {
            $tesoreria = $enDolares
                ? array_sum(array_map(fn ($l) => ! empty($l['en_dolares']) ? (float) $l['tesoreria'] : (float) ($l['tesoreria_usd'] ?? 0), $contados))
                : array_sum(array_map(fn ($l) => ! empty($l['en_dolares']) ? (float) ($l['tesoreria_usd'] ?? 0) : (float) $l['tesoreria'], $contados));
        }

        foreach (array_keys($grupo) as $clave) {
            unset($lineas[$clave]);
        }
        $lineas['05|'] = [
            'clave' => '05|',
            'codigo_metodo' => '05',
            'codigo_cuenta' => '',
            'forma_pago' => 'KRECE',
            'cuenta' => null,
            'en_dolares' => $enDolares,
            'suite' => $suite,
            'suite_usd' => $suiteUsd,
            'tesoreria' => $tesoreria,
            'tesoreria_usd' => null,
            'diferencia_usd' => null,
            'punto_venta' => false,
            'regla' => null,
            'agrupada' => count($grupo) > 1,
            'origenes' => [],
            'metodos_origen' => array_values(array_unique(array_map(fn ($l) => (string) $l['codigo_metodo'], $grupo))),
            'orden_clave' => '05|',
            'lotes' => [],
        ];

        return $lineas;
    }

    /** @param  array<string, mixed>  $linea */
    private function esLineaKrece(array $linea): bool
    {
        $metodo = strtoupper(trim((string) ($linea['codigo_metodo'] ?? '')));
        $forma = mb_strtoupper(trim((string) ($linea['forma_pago'] ?? '')), 'UTF-8');

        return in_array($metodo, ['04', '05'], true) || $forma === 'KRECE' || $forma === 'FLEXPLAY';
    }

    /** La cuenta o el código dicen pago móvil (PAGO MOVIL JRZ, TESORO (PAGO MÓVIL), BANESCOPM). */
    public function esPagoMovil(?string $cuenta, ?string $codigoCuenta = null): bool
    {
        $texto = mb_strtoupper(trim((string) $cuenta.' '.(string) $codigoCuenta), 'UTF-8');
        $texto = strtr($texto, ['Á' => 'A', 'É' => 'E', 'Í' => 'I', 'Ó' => 'O', 'Ú' => 'U']);
        if (str_contains($texto, 'PAGO MOVIL') || str_contains($texto, 'PAGOMOVIL') || str_contains($texto, 'PAGO-MOVIL')) {
            return true;
        }
        $codigo = strtoupper(trim((string) $codigoCuenta));

        return $codigo !== '' && str_ends_with($codigo, 'PM');
    }

    /**
     * Formas de pago fijas del cuadre de una sede (las de la pantalla de cierre de Suite).
     * Si la sede no tiene lista propia, hereda la de DORAL (mismo aspecto) y añade las cuentas
     * reales de sus cierres (p. ej. BANESCO NUNES, CHASE) para que no «falten» filas.
     *
     * @return list<array{clave:string, codigo_metodo:string, codigo_cuenta:string, forma_pago:?string, cuenta:?string, en_dolares:bool, punto_venta:bool, lotes:array}>
     */
    public function formasDelCuadre(string $sede): array
    {
        $sede = strtoupper(trim($sede));
        $propia = config('cuadre_caja.formas_cuadre.'.$sede);
        $tienePropia = is_array($propia) && $propia !== [];
        $lista = $tienePropia ? $propia : config('cuadre_caja.formas_cuadre.DORAL', []);
        $formas = [];
        foreach ($lista as $clave => [$forma, $cuenta, $enDolares]) {
            [$metodo, $codigoCuenta] = array_pad(explode('|', (string) $clave, 2), 2, '');
            $formas[] = [
                'clave' => (string) $clave,
                'codigo_metodo' => $metodo,
                'codigo_cuenta' => $codigoCuenta,
                'forma_pago' => $forma,
                'cuenta' => $cuenta,
                'en_dolares' => (bool) $enDolares,
                'punto_venta' => $this->esPuntoDeVenta($metodo, $forma, $cuenta),
                'lotes' => [],
            ];
        }

        if ($tienePropia || $formas === []) {
            return $formas;
        }

        // Sede sin catálogo: completa con lo que ya salió en sus cierres (cuentas propias).
        $metodos = config('cuadre_caja.metodos_cuadre', []);
        $conocidas = array_fill_keys(array_column($formas, 'clave'), true);
        foreach ($this->formasDePago($sede) as $f) {
            if (! in_array($f['codigo_metodo'], $metodos, true) || isset($conocidas[$f['clave']])) {
                continue;
            }
            $formas[] = $f;
            $conocidas[$f['clave']] = true;
        }

        return $formas;
    }

    /**
     * Filas del dashboard = mismas del arqueo (formas_cuadre), con puntos de venta y
     * transferencias BS/$ en una sola fila global cada una.
     *
     * @return array<string, array<string, mixed>>
     */
    private function filasBaseDashboard(string $sede): array
    {
        $noSuman = config('cuadre_caja.metodos_no_suman', []);
        $filas = [];
        $posHecho = false;
        $transfHecho = [];

        foreach ($this->formasDelCuadre($sede) as $f) {
            $metodo = (string) $f['codigo_metodo'];
            if (in_array($metodo, $noSuman, true)) {
                continue;
            }
            $forma = mb_strtoupper(trim((string) ($f['forma_pago'] ?: $metodo)), 'UTF-8');
            if ($this->esFormaOculta($forma, $metodo) || $this->esFormaOcultaDashboard($forma, $metodo)) {
                continue;
            }
            $formaVisible = $this->etiquetaDashboard($forma);
            if (! empty($f['punto_venta']) && empty($f['en_dolares'])) {
                if ($posHecho) {
                    continue;
                }
                $posHecho = true;
                $clave = $this->clave('TDD', self::CUENTA_PUNTOS);
                $filas[$clave] = [
                    'clave' => $clave,
                    'orden_clave' => (string) $f['clave'],
                    'codigo_metodo' => 'TDD',
                    'codigo_cuenta' => self::CUENTA_PUNTOS,
                    'forma_pago' => 'PUNTO DE VENTA',
                    'forma' => 'PUNTO DE VENTA',
                    'cuenta' => 'Todos los puntos de venta',
                    'por_columna' => [],
                    'suite' => 0.0,
                    'tesoreria' => 0.0,
                ];

                continue;
            }

            $transfDash = $this->cuentaTransferenciaDashboard($metodo, $f);
            if ($transfDash !== null) {
                if (isset($transfHecho[$transfDash])) {
                    continue;
                }
                $transfHecho[$transfDash] = true;
                $clave = $this->clave($metodo, $transfDash);
                $formaFila = $transfDash === self::CUENTA_PAGO_MOVIL ? 'PAGO MÓVIL' : $formaVisible;
                $filas[$clave] = [
                    'clave' => $clave,
                    'orden_clave' => $transfDash === self::CUENTA_PAGO_MOVIL ? 'TRFBS|BNC01' : (string) $f['clave'],
                    'codigo_metodo' => $metodo,
                    'codigo_cuenta' => $transfDash,
                    'forma_pago' => $formaFila,
                    'forma' => $formaFila,
                    'cuenta' => match ($transfDash) {
                        self::CUENTA_PAGO_MOVIL => 'Todos los pagos móviles',
                        self::CUENTA_TRANSF_BS => 'Todas las transferencias BS',
                        default => 'Todas las transferencias $',
                    },
                    'por_columna' => [],
                    'suite' => 0.0,
                    'tesoreria' => 0.0,
                ];

                continue;
            }

            $clave = (string) $f['clave'];
            $cuenta = trim((string) ($f['cuenta'] ?? ''));
            $filas[$clave] = [
                'clave' => $clave,
                'orden_clave' => $clave,
                'codigo_metodo' => $metodo,
                'codigo_cuenta' => (string) ($f['codigo_cuenta'] ?? ''),
                'forma_pago' => $formaVisible,
                'forma' => $formaVisible,
                'cuenta' => $cuenta !== '' ? $cuenta : null,
                'por_columna' => [],
                'suite' => 0.0,
                'tesoreria' => 0.0,
            ];
        }

        return $filas;
    }

    /**
     * Código de cuenta agrupada para transferencias BS, pago móvil o transferencias en divisas.
     *
     * @param  array<string, mixed>  $linea
     */
    private function cuentaTransferenciaDashboard(string $metodo, array $linea = []): ?string
    {
        $m = strtoupper(trim($metodo));
        if ($m === 'TRFBS') {
            $codigo = (string) ($linea['codigo_cuenta'] ?? '');
            if ($codigo === self::CUENTA_PAGO_MOVIL || $this->esPagoMovil($linea['cuenta'] ?? null, $codigo)) {
                return self::CUENTA_PAGO_MOVIL;
            }

            return self::CUENTA_TRANSF_BS;
        }
        if ($m === 'TRF') {
            return self::CUENTA_TRANSF_USD;
        }

        return null;
    }

    /**
     * Orden obligatorio del cuadre (todas las sedes):
     * EFECTIVO BS → EFECTIVO $ → Puntos de venta (TDD) → TRANSFERENCIA BS → TRANSF. $ →
     * IPHONE → PREVENTA → CASHEA → FLEXPAY → KRECE → GIFT CARD → NOTA DE CRÉDITO →
     * EFECTIVO DEVOLUCION → RECARGO FACTURA.
     * Ancla siempre al catálogo DORAL; cuentas propias de otra sede van al final de su mismo método.
     *
     * @param  list<array<string, mixed>>  $lineas
     * @return list<array<string, mixed>>
     */
    private function ordenarComoSuite(array $lineas, string $sede = ''): array
    {
        $sede = strtoupper(trim($sede));
        $catalogoSede = config('cuadre_caja.formas_cuadre.'.$sede, []);
        $catalogoDoral = config('cuadre_caja.formas_cuadre.DORAL', []);
        // Nunca dejar el ancla vacío: sin lista propia se usa DORAL (orden obligatorio).
        $fijas = array_flip(array_keys(is_array($catalogoSede) && $catalogoSede !== [] ? $catalogoSede : $catalogoDoral));
        $metodos = array_flip(config('cuadre_caja.orden_metodos', []));
        $cuentas = array_flip(config('cuadre_caja.orden_cuentas', []));
        $fuera = count($fijas) + 1000;

        // Última posición fija de cada método → las cuentas extras quedan justo después de ese bloque.
        $finMetodo = [];
        foreach ($fijas as $clave => $pos) {
            $metodo = explode('|', (string) $clave, 2)[0];
            $finMetodo[$metodo] = $pos;
        }

        $orden = function (array $l) use ($fijas, $metodos, $cuentas, $fuera, $finMetodo): array {
            $claveOrden = (string) ($l['orden_clave'] ?? $l['clave'] ?? '');
            $metodo = strtoupper(trim((string) ($l['codigo_metodo'] ?? '')));
            $cuenta = (string) ($l['codigo_cuenta'] ?? '');

            if (isset($fijas[$claveOrden])) {
                $pos = (float) $fijas[$claveOrden];
            } elseif (isset($finMetodo[$metodo])) {
                $pos = (float) $finMetodo[$metodo]
                    + 0.5
                    + (($cuentas[$cuenta] ?? 500) / 1000);
            } else {
                $pos = (float) $fuera + (float) ($metodos[$metodo] ?? $fuera);
            }

            return [
                $pos,
                $metodos[$metodo] ?? $fuera,
                $cuentas[$cuenta] ?? ($cuenta === '' || $cuenta === self::CUENTA_PUNTOS ? -1 : $fuera),
                mb_strtoupper((string) ($l['forma_pago'] ?? ''), 'UTF-8'),
                (string) ($l['cuenta'] ?? ''),
            ];
        };

        usort($lineas, fn ($a, $b) => $orden($a) <=> $orden($b));

        return $lineas;
    }

    /** @return array{ingresos_usd: float, tesoreria_usd: float|null, diferencia_usd: float|null, lineas: list<array<string, mixed>>} */
    public function resumen(CuadreCaja $cuadre): array
    {
        $lineas = $this->lineas($cuadre);
        // La nota de crédito no suma; el efectivo devuelto solo suma a lo contado (no a lo declarado).
        $declaradas = array_filter($lineas, fn ($l) => ($l['regla'] ?? null) === null);
        $contadas = array_filter($lineas, fn ($l) => ($l['regla'] ?? null) !== 'no_suma');
        $ingresos = round(array_sum(array_column($declaradas, 'suite_usd')), 2);
        if (! $cuadre->conciliado()) {
            return ['lineas' => $lineas, 'ingresos_usd' => $ingresos, 'tesoreria_usd' => null, 'diferencia_usd' => null];
        }
        $tesoreria = round(array_sum(array_map(fn ($l) => $l['tesoreria_usd'] ?? 0.0, $contadas)), 2);

        return [
            'lineas' => $lineas,
            'ingresos_usd' => $ingresos,
            'tesoreria_usd' => $tesoreria,
            'diferencia_usd' => round($tesoreria - $ingresos, 2),
        ];
    }

    /**
     * Totales de un cierre con la misma regla del dashboard Tesorería (devolución resta en
     * ingresos caja y no suma a tesorería; mismos filtros de formas/métodos).
     *
     * @return array{ingresos_usd: float, tesoreria_usd: float|null, diferencia_usd: float|null}
     */
    public function montosComoDashboard(CuadreCaja $cuadre): array
    {
        $metodosCuadre = config('cuadre_caja.metodos_cuadre', []);
        $suite = 0.0;
        $tesoreria = 0.0;
        foreach ($this->lineas($cuadre) as $linea) {
            $meta = $this->metaLineaDashboard($linea, $metodosCuadre);
            if ($meta === null) {
                continue;
            }
            $suite += $meta['suite'];
            $tesoreria += $meta['tesoreria'];
        }
        $suite = round($suite, 2);
        $tesoreria = round($tesoreria, 2);
        if (! $cuadre->conciliado()) {
            return ['ingresos_usd' => $suite, 'tesoreria_usd' => null, 'diferencia_usd' => null];
        }

        return [
            'ingresos_usd' => $suite,
            'tesoreria_usd' => $tesoreria,
            'diferencia_usd' => round($tesoreria - $suite, 2),
        ];
    }

    /**
     * Formas de pago con cuenta que ya aparecieron en los cierres de la sede, para que Tesorería
     * pueda anotar una que la cajera no declaró.
     *
     * @return list<array{clave:string, codigo_metodo:string, codigo_cuenta:string, forma_pago:?string, cuenta:?string, en_dolares:bool, punto_venta:bool, lotes:array}>
     */
    public function formasDePago(string $sede): array
    {
        return $this->formasPorSede[$sede] ??= CuadreCajaPago::query()
            ->join('cuadres_caja as c', 'c.id', '=', 'cuadre_caja_pagos.cuadre_caja_id')
            ->where('c.sede', $sede)
            ->whereNotNull('cuadre_caja_pagos.codigo_metodo')
            ->select('cuadre_caja_pagos.codigo_metodo', 'cuadre_caja_pagos.codigo_cuenta', 'cuadre_caja_pagos.en_dolares')
            ->selectRaw('MAX(cuadre_caja_pagos.forma_pago) as forma_pago, MAX(cuadre_caja_pagos.cuenta) as cuenta')
            ->groupBy('cuadre_caja_pagos.codigo_metodo', 'cuadre_caja_pagos.codigo_cuenta', 'cuadre_caja_pagos.en_dolares')
            ->orderByRaw('MAX(cuadre_caja_pagos.forma_pago)')
            ->get()
            ->map(fn ($r) => [
                'clave' => $this->clave($r->codigo_metodo, $r->codigo_cuenta),
                'codigo_metodo' => (string) $r->codigo_metodo,
                'codigo_cuenta' => (string) ($r->codigo_cuenta ?? ''),
                'forma_pago' => $r->forma_pago,
                'cuenta' => $r->cuenta,
                'en_dolares' => (bool) $r->en_dolares,
                'punto_venta' => $this->esPuntoDeVenta($r->codigo_metodo, $r->forma_pago, $r->cuenta),
                'lotes' => [],
            ])
            ->unique('clave')
            ->values()
            ->all();
    }

    /**
     * Guarda lo que contó Tesorería y deja la caja procesada: se puede reabrir para corregirla.
     *
     * Los puntos de venta se cuentan por lotes: su monto es la suma de los lotes y cada lote queda en Tesorería.
     *
     * @param  array<string, string|float|int|null>  $montos  clave (metodo|cuenta) => monto en la moneda de la forma de pago
     * @param  array<string, list<array{lote?: mixed, monto?: mixed}>>  $lotes  clave => lotes del punto de venta
     */
    public function procesar(CuadreCaja $cuadre, array $montos, array $lotes, string $observacion, User $user): void
    {
        if (! $cuadre->pendiente()) {
            throw new \DomainException($cuadre->cerrado()
                ? 'Esta caja ya está cerrada y no se puede cambiar.'
                : 'Esta caja ya está procesada. Reábrela para cambiarla.');
        }

        DB::transaction(function () use ($cuadre, $montos, $lotes, $observacion, $user) {
            $this->guardarConteos($cuadre, $montos, $lotes, $user);
            $this->marcar($cuadre, CuadreCaja::PROCESADO, null, $observacion, $user);
            app(TesoreriaCajaEfectivoService::class)->sincronizarDesdeCuadre($cuadre->fresh(['conteos']), $user);
        });
    }

    /**
     * Cierre definitivo con motivo. Desde pendiente guarda también los montos y lotes; desde procesada los deja como están.
     *
     * @param  array<string, string|float|int|null>|null  $montos
     * @param  array<string, list<array{lote?: mixed, monto?: mixed}>>  $lotes
     */
    public function cerrar(
        CuadreCaja $cuadre,
        ?array $montos,
        array $lotes,
        string $motivo,
        string $observacion,
        User $user,
    ): void {
        if ($cuadre->cerrado()) {
            throw new \DomainException('Esta caja ya está cerrada.');
        }
        if (! array_key_exists($motivo, config('cuadre_caja.motivos_cierre', []))) {
            throw new \DomainException('Elige un motivo de cierre de la lista.');
        }

        DB::transaction(function () use ($cuadre, $montos, $lotes, $motivo, $observacion, $user) {
            if ($cuadre->pendiente() && $montos !== null) {
                $this->guardarConteos($cuadre, $montos, $lotes, $user);
            }
            $this->marcar($cuadre, CuadreCaja::CERRADO, $motivo, $observacion, $user);
            $fresco = $cuadre->fresh(['pagos', 'conteos', 'lotes.ingreso']);
            app(TesoreriaCajaEfectivoService::class)->sincronizarDesdeCuadre($fresco, $user);
        });
    }

    /**
     * Vuelve a dejar pendiente una caja procesada o cerrada.
     * Si está cerrada, exige el código diario de la gerente.
     */
    public function reabrir(CuadreCaja $cuadre, User $user, ?string $codigoGerente = null): void
    {
        if ($cuadre->pendiente()) {
            throw new \DomainException('Esta caja ya está abierta.');
        }

        if ($cuadre->cerrado()) {
            if (! app(CodigoReaperturaCajaDiario::class)->esValido($codigoGerente)) {
                throw new \DomainException(
                    'Para reabrir una caja cerrada llama a la gerente y escribe el código del día.'
                );
            }
        } elseif (! $cuadre->procesado()) {
            throw new \DomainException('Esta caja no se puede reabrir.');
        }

        DB::transaction(function () use ($cuadre, $user) {
            app(TesoreriaCajaEfectivoService::class)->quitarDesdeCuadre($cuadre);
            $cuadre->forceFill([
                'estado_tesoreria' => CuadreCaja::PENDIENTE,
                'motivo_cierre' => null,
                'conciliado_at' => null,
                'conciliado_por' => null,
                'reabierto_at' => now(),
                'reabierto_por' => $user->id,
            ])->save();
        });
    }

    private function marcar(CuadreCaja $cuadre, string $estado, ?string $motivo, string $observacion, User $user): void
    {
        $cuadre->forceFill([
            'estado_tesoreria' => $estado,
            'motivo_cierre' => $motivo,
            'observacion_tesoreria' => trim($observacion) ?: null,
            'conciliado_at' => now(),
            'conciliado_por' => $user->id,
        ])->save();
        $cuadre->unsetRelation('conteos');
    }

    /**
     * Un monto vacío borra el conteo de esa forma de pago.
     *
     * @param  array<string, string|float|int|null>  $montos
     * @param  array<string, list<array{lote?: mixed, monto?: mixed}>>  $lotes
     */
    private function guardarConteos(CuadreCaja $cuadre, array $montos, array $lotes, User $user): void
    {
        $conocidas = collect($this->lineas($cuadre))->keyBy('clave')
            ->union(collect($this->formasDelCuadre((string) $cuadre->sede))->keyBy('clave'))
            ->union(collect($this->formasDePago($cuadre->sede))->keyBy('clave'));

        $lotesPorLinea = [];
        foreach ($conocidas as $clave => $linea) {
            $tieneLotes = $linea['lotes'] ?? [];
            if (! $linea['punto_venta'] || (! array_key_exists($clave, $montos) && ! array_key_exists($clave, $lotes) && ! $tieneLotes)) {
                continue;
            }
            $lista = $this->normalizarLotes($lotes[$clave] ?? [], $linea, (string) $cuadre->sede);
            $lotesPorLinea[$clave] = $lista;
            $montos[$clave] = $lista ? array_sum(array_column($lista, 'monto')) : '';
        }

        foreach ($montos as $clave => $monto) {
            $linea = $conocidas->get($clave);
            if (! $linea) {
                continue;
            }
            $buscar = [
                'cuadre_caja_id' => $cuadre->id,
                'codigo_metodo' => (string) $linea['codigo_metodo'],
                'codigo_cuenta' => (string) ($linea['codigo_cuenta'] ?? ''),
            ];
            // La línea que junta los puntos reemplaza lo que se había contado punto por punto,
            // incluido lo que haya quedado aparte como tarjeta de crédito.
            if (! empty($linea['origenes']) || (($linea['codigo_cuenta'] ?? '') === self::CUENTA_PUNTOS && ! empty($linea['agrupada']))) {
                $cuentasPunto = array_values(array_unique(array_merge($linea['origenes'] ?? [], [self::CUENTA_PUNTOS])));
                CuadreCajaConteo::query()->where('cuadre_caja_id', $cuadre->id)
                    ->where('codigo_metodo', (string) $linea['codigo_metodo'])
                    ->whereIn('codigo_cuenta', $linea['origenes'] ?? [])->delete();
                if (($linea['codigo_cuenta'] ?? '') === self::CUENTA_PUNTOS) {
                    CuadreCajaConteo::query()->where('cuadre_caja_id', $cuadre->id)
                        ->where('codigo_metodo', 'TDC')
                        ->whereIn('codigo_cuenta', $cuentasPunto)
                        ->delete();
                }
            }
            if (! empty($linea['metodos_origen'])) {
                CuadreCajaConteo::query()->where('cuadre_caja_id', $cuadre->id)
                    ->whereIn('codigo_metodo', $linea['metodos_origen'])
                    ->where('codigo_metodo', '!=', (string) $linea['codigo_metodo'])
                    ->delete();
            }
            if ($monto === null || trim((string) $monto) === '') {
                CuadreCajaConteo::query()->where($buscar)->delete();

                continue;
            }
            CuadreCajaConteo::query()->updateOrCreate($buscar, [
                'forma_pago' => $linea['forma_pago'],
                'cuenta' => ! empty($linea['punto_venta']) && ($linea['agrupada'] ?? false) ? 'PUNTOS DE VENTA' : $linea['cuenta'],
                'en_dolares' => (bool) $linea['en_dolares'],
                'monto' => round((float) $monto, 2),
                'user_id' => $user->id,
            ]);
        }

        foreach ($lotesPorLinea as $clave => $lista) {
            $this->sincronizarLotes($cuadre, $conocidas->get($clave), $lista, $user);
        }
        $cuadre->unsetRelation('lotes');
    }

    /**
     * @param  list<array{banco?: mixed, lote?: mixed, monto?: mixed}>  $lotes
     * @param  array<string, mixed>  $linea
     * @return list<array{banco: string, lote: string, monto: float}>
     */
    private function normalizarLotes(array $lotes, array $linea, string $sede): array
    {
        [$bancoCuenta, $titularCuenta] = $this->bancoTitularPuntoVenta($linea['cuenta'], $sede);
        $bancos = config('cuadre_caja.bancos_punto_venta', []);
        $titulares = config('cuadre_caja.titulares_punto_venta', []);
        $out = [];
        foreach ($lotes as $l) {
            $numero = trim((string) ($l['lote'] ?? ''));
            $monto = $l['monto'] ?? null;
            if ($numero === '' && ($monto === null || trim((string) $monto) === '')) {
                continue;
            }
            if ($numero === '') {
                throw new \DomainException('Falta el número de un lote de '.$linea['forma_pago'].($linea['cuenta'] && empty($linea['agrupada']) ? ' · '.$linea['cuenta'] : '').'.');
            }
            if (! is_numeric($monto) || (float) $monto <= 0) {
                throw new \DomainException("El lote {$numero} necesita un monto mayor que cero.");
            }
            $banco = strtoupper(trim((string) ($l['banco'] ?? ''))) ?: $bancoCuenta;
            if (! in_array($banco, $bancos, true) && $banco !== $bancoCuenta) {
                throw new \DomainException("Elige el banco del lote {$numero}.");
            }
            $titular = strtoupper(trim((string) ($l['titular'] ?? ''))) ?: $titularCuenta;
            if (! in_array($titular, $titulares, true) && $titular !== $titularCuenta) {
                throw new \DomainException("Elige el titular del lote {$numero}.");
            }
            $llave = $banco.'|'.$titular.'|'.mb_strtoupper($numero, 'UTF-8');
            if (isset($out[$llave])) {
                throw new \DomainException("El lote {$numero} de {$banco} · {$titular} está repetido en ".(empty($linea['agrupada']) && $linea['cuenta'] ? $linea['cuenta'] : $linea['forma_pago']).'.');
            }
            $out[$llave] = ['banco' => $banco, 'titular' => $titular, 'lote' => $numero, 'monto' => round((float) $monto, 2)];
        }

        return array_values($out);
    }

    /**
     * Deja los lotes del cuadre y sus lotes POS en Tesorería iguales a la lista. Un lote que el banco ya
     * concilió no se quita ni cambia de monto. Si Tesorería ya lo había cargado a mano, se enlaza ese.
     *
     * @param  array<string, mixed>  $linea
     * @param  list<array{banco: string, titular: string, lote: string, monto: float}>  $lista
     */
    private function sincronizarLotes(CuadreCaja $cuadre, array $linea, array $lista, User $user): void
    {
        [$bancoCuenta, $titularCuenta] = $this->bancoTitularPuntoVenta($linea['cuenta'], (string) $cuadre->sede);
        $fecha = $cuadre->fecha_cierre->toDateString();
        $descripcion = trim('Cuadre de caja '.$cuadre->sede.' · '.($cuadre->descripcion_caja ?: $cuadre->codigo_caja)
            .' · '.($cuadre->usuario_nombre ?: $cuadre->usuario));

        $cuentas = array_values(array_unique(array_merge([(string) ($linea['codigo_cuenta'] ?? '')], $linea['origenes'] ?? [])));
        $metodosLote = [(string) $linea['codigo_metodo']];
        if (($linea['codigo_cuenta'] ?? '') === self::CUENTA_PUNTOS && ! empty($linea['agrupada'])) {
            $metodosLote[] = 'TDC';
        }
        $existentes = CuadreCajaLote::query()
            ->with('ingreso')
            ->where('cuadre_caja_id', $cuadre->id)
            ->whereIn('codigo_metodo', array_values(array_unique($metodosLote)))
            ->whereIn('codigo_cuenta', $cuentas)
            ->get()
            ->keyBy(fn (CuadreCajaLote $l) => ($l->banco ?: $bancoCuenta).'|'.($l->titular ?: $titularCuenta).'|'.mb_strtoupper($l->lote, 'UTF-8'));
        $nuevos = collect($lista)->keyBy(fn ($l) => $l['banco'].'|'.$l['titular'].'|'.mb_strtoupper($l['lote'], 'UTF-8'));

        foreach ($existentes as $llave => $existente) {
            if ($nuevos->has($llave)) {
                continue;
            }
            if ($existente->ingreso?->es_conciliado) {
                throw new \DomainException("El lote {$existente->lote} ya está conciliado con el banco: no se puede quitar.");
            }
            $existente->ingreso?->delete();
            $existente->delete();
        }

        foreach ($nuevos as $llave => $nuevo) {
            $registro = $existentes->get($llave) ?? new CuadreCajaLote([
                'cuadre_caja_id' => $cuadre->id,
                'codigo_metodo' => (string) $linea['codigo_metodo'],
                'codigo_cuenta' => (string) ($linea['codigo_cuenta'] ?? ''),
            ]);
            $banco = $nuevo['banco'];
            $titular = $nuevo['titular'];
            $ingreso = $registro->ingreso ?? $this->loteTesoreriaSinEnlazar($banco, $titular, $fecha, $nuevo['lote']);

            if ($ingreso && $ingreso->es_conciliado && abs((float) $ingreso->monto - $nuevo['monto']) > 0.004) {
                throw new \DomainException("El lote {$nuevo['lote']} ya está conciliado con el banco por Bs "
                    .number_format((float) $ingreso->monto, 2, ',', '.').': no se puede cambiar el monto.');
            }
            if ($ingreso) {
                $ingreso->update(['monto' => $nuevo['monto']]);
            } else {
                $ingreso = TesoreriaIngreso::create([
                    'tipo' => 'punto_venta',
                    'banco' => $banco,
                    'titular' => $titular,
                    'fecha' => $fecha,
                    'monto' => $nuevo['monto'],
                    'lote_referencia' => $nuevo['lote'],
                    'descripcion' => $descripcion,
                    'user_id' => $user->id,
                ]);
            }

            $registro->fill([
                'codigo_metodo' => (string) $linea['codigo_metodo'],
                'codigo_cuenta' => (string) ($linea['codigo_cuenta'] ?? ''),
                'banco' => $banco,
                'titular' => $titular,
                'lote' => $nuevo['lote'],
                'monto' => $nuevo['monto'],
                'tesoreria_ingreso_id' => $ingreso->id,
                'user_id' => $user->id,
            ])->save();
        }
    }

    private function loteTesoreriaSinEnlazar(string $banco, string $titular, string $fecha, string $lote): ?TesoreriaIngreso
    {
        return TesoreriaIngreso::query()
            ->where('tipo', 'punto_venta')
            ->where('banco', $banco)
            ->where('titular', $titular)
            ->whereDate('fecha', $fecha)
            ->whereRaw('UPPER(TRIM(lote_referencia)) = ?', [mb_strtoupper(trim($lote), 'UTF-8')])
            ->whereNotIn('id', CuadreCajaLote::query()->whereNotNull('tesoreria_ingreso_id')->select('tesoreria_ingreso_id'))
            ->first();
    }

    /**
     * @param  list<array<string, mixed>>  $filas
     * @return array<string, float|int>
     */
    public function totales(array $filas): array
    {
        $conciliadas = array_filter($filas, fn (array $f) => $f['diferencia_usd'] !== null);
        $diferencias = array_column($conciliadas, 'diferencia_usd');

        return [
            'cierres' => count($filas),
            'pendientes' => count($filas) - count($conciliadas),
            'ingresos_usd' => round(array_sum(array_column($filas, 'ingresos_usd')), 2),
            'tesoreria_usd' => round(array_sum(array_map(fn ($f) => $f['tesoreria_usd'] ?? 0.0, $conciliadas)), 2),
            'diferencia_usd' => round(array_sum($diferencias), 2),
            'faltantes_usd' => round(array_sum(array_filter($diferencias, fn ($d) => $d < 0)), 2),
            'sobrantes_usd' => round(array_sum(array_filter($diferencias, fn ($d) => $d > 0)), 2),
        ];
    }

    public function clave(?string $metodo, ?string $cuenta): string
    {
        return strtoupper(trim((string) $metodo)).'|'.strtoupper(trim((string) $cuenta));
    }

    /** Cajas que no deben salir en el arqueo ni en el dashboard (RRHH, etc.). */
    public function esCajaOculta(CuadreCaja $cuadre): bool
    {
        $nombre = mb_strtoupper(trim((string) ($cuadre->descripcion_caja ?: $cuadre->codigo_caja ?: '')), 'UTF-8');
        if ($nombre === '') {
            return false;
        }
        foreach (config('cuadre_caja.cajas_ocultas', []) as $patron) {
            $patron = mb_strtoupper(trim((string) $patron), 'UTF-8');
            if ($patron !== '' && ($nombre === $patron || str_contains($nombre, $patron))) {
                return true;
            }
        }

        return false;
    }

    /** Cajas que se muestran unificadas bajo DORAL (p. ej. CAJA COBRANZA de todas las sedes). */
    public function esCajaUnificadaEnDoral(CuadreCaja $cuadre): bool
    {
        $nombre = mb_strtoupper(trim((string) ($cuadre->descripcion_caja ?: $cuadre->codigo_caja ?: '')), 'UTF-8');
        if ($nombre === '') {
            return false;
        }
        foreach (config('cuadre_caja.cajas_unificadas_en_doral', []) as $patron) {
            $patron = mb_strtoupper(trim((string) $patron), 'UTF-8');
            if ($patron !== '' && ($nombre === $patron || str_contains($nombre, $patron))) {
                return true;
            }
        }

        return false;
    }

    /** Sede bajo la cual se agrupa el cierre en arqueo y dashboard (DORAL para cajas unificadas). */
    public function sedeEfectiva(CuadreCaja $cuadre): string
    {
        if ($this->esCajaUnificadaEnDoral($cuadre)) {
            return 'DORAL';
        }

        return strtoupper(trim((string) $cuadre->sede));
    }

    /**
     * Filtra por sede respetando cajas unificadas en DORAL:
     * - Si sede = DORAL: trae DORAL + todas las CAJA COBRANZA de cualquier sede.
     * - Si sede != DORAL: trae esa sede excluyendo CAJA COBRANZA (que vive en DORAL).
     */
    private function aplicarFiltroSede($query, string $sede): void
    {
        $patrones = array_values(array_filter(array_map(
            fn ($p) => mb_strtoupper(trim((string) $p), 'UTF-8'),
            (array) config('cuadre_caja.cajas_unificadas_en_doral', [])
        )));

        if ($patrones === []) {
            $query->where('sede', $sede);

            return;
        }

        if ($sede === 'DORAL') {
            $query->where(function ($q) use ($patrones) {
                $q->where('sede', 'DORAL');
                foreach ($patrones as $p) {
                    $like = '%'.$p.'%';
                    $q->orWhereRaw("UPPER(COALESCE(descripcion_caja, codigo_caja, '')) LIKE ?", [$like]);
                }
            });
        } else {
            $query->where('sede', $sede);
            foreach ($patrones as $p) {
                $like = '%'.$p.'%';
                $query->whereRaw("UPPER(COALESCE(descripcion_caja, codigo_caja, '')) NOT LIKE ?", [$like]);
            }
        }
    }

    /** Descuentos u otras formas de Suite que no son dinero a cuadrar. */
    private function esFormaOculta(?string $forma, ?string $metodo = null): bool
    {
        return $this->coincideFormaOculta(config('cuadre_caja.formas_ocultas', []), $forma, $metodo);
    }

    private function esFormaOcultaDashboard(?string $forma, ?string $metodo = null): bool
    {
        return $this->coincideFormaOculta(config('cuadre_caja.formas_ocultas_dashboard', []), $forma, $metodo);
    }

    /** @param  list<string>  $patrones */
    private function coincideFormaOculta(array $patrones, ?string $forma, ?string $metodo = null): bool
    {
        $forma = mb_strtoupper(trim((string) $forma), 'UTF-8');
        $metodo = strtoupper(trim((string) $metodo));
        foreach ($patrones as $patron) {
            $patron = mb_strtoupper(trim((string) $patron), 'UTF-8');
            if ($patron === '') {
                continue;
            }
            if ($metodo === $patron || ($forma !== '' && str_contains($forma, $patron))) {
                return true;
            }
        }

        return false;
    }

    /** Nombre visible en el consolidado del dashboard (el arqueo conserva el de Suite). */
    private function etiquetaDashboard(string $forma): string
    {
        $mapa = config('cuadre_caja.etiquetas_dashboard', []);
        foreach ($mapa as $origen => $destino) {
            if (mb_strtoupper(trim((string) $origen), 'UTF-8') === $forma) {
                return (string) $destino;
            }
        }

        return $forma;
    }

    /**
     * Suite a veces registra Cashea como «CACHEA» con código 10 (el de IPHONE).
     * Si el nombre dice Cashea/Cachea, se trata como CASHEA; el IPHONE real sigue en 10 + «IPHONE».
     *
     * @return array{0: string, 1: ?string} [codigo_metodo, forma_pago]
     */
    private function corregirCasheaMalCodificado(?string $metodo, ?string $forma): array
    {
        $formaUp = mb_strtoupper(trim((string) $forma), 'UTF-8');
        $formaUp = strtr($formaUp, ['Á' => 'A', 'É' => 'E', 'Í' => 'I', 'Ó' => 'O', 'Ú' => 'U']);
        if ($formaUp !== '' && (str_contains($formaUp, 'CACHEA') || preg_match('/\bCASHEA\b/', $formaUp))) {
            return ['CASHEA', 'CASHEA'];
        }

        return [(string) $metodo, $forma];
    }

    private function cedula(string $usuario): string
    {
        return (string) preg_replace('/\D/', '', $usuario);
    }

    /** @return array<string, mixed> */
    private function lineaVacia(string $clave, ?string $metodo, ?string $cuenta, ?string $forma, ?string $nombreCuenta, bool $enDolares): array
    {
        return [
            'clave' => $clave,
            'codigo_metodo' => (string) $metodo,
            'codigo_cuenta' => (string) ($cuenta ?? ''),
            'forma_pago' => $forma ?: $metodo,
            'cuenta' => $nombreCuenta,
            'en_dolares' => $enDolares,
            'suite' => 0.0,
            'suite_usd' => 0.0,
            'tesoreria' => null,
            'tesoreria_usd' => null,
            'diferencia_usd' => null,
            'punto_venta' => $cuenta === self::CUENTA_PUNTOS || $this->esPuntoDeVenta($metodo, $forma, $nombreCuenta),
            'lotes' => [],
            'regla' => null,
        ];
    }

    /**
     * Cobro con tarjeta = lote de punto de venta. Incluye cuentas sin «P.V.» en el nombre
     * (p. ej. BANESCO GRUPO JRZ-TECH (3470)) para que Suite y los lotes cuadren en una sola línea.
     * Una transferencia a la misma cuenta no es lote del punto.
     */
    public function esPuntoDeVenta(?string $metodo, ?string $formaPago, ?string $cuenta): bool
    {
        $metodoUp = strtoupper(trim((string) $metodo));
        $forma = mb_strtoupper((string) $formaPago, 'UTF-8');

        if (str_starts_with($metodoUp, 'TRF')
            || str_contains($forma, 'TRANSF')
            || str_contains($forma, 'PAGO M')) {
            return false;
        }

        // Débito/crédito de Suite: siempre punto de venta, aunque el nombre de cuenta no diga P.V.
        if (in_array($metodoUp, ['TDD', 'TDC'], true) || str_contains($forma, 'TARJ')) {
            return true;
        }

        $extra = array_map(fn ($c) => mb_strtoupper(trim((string) $c), 'UTF-8'), config('cuadre_caja.cuentas_punto_venta', []));

        return (bool) preg_match('/\bP\s*\.\s*V\b\.?|\bPUNTO DE VENTA\b/iu', (string) $cuenta)
            || in_array(mb_strtoupper(trim((string) $cuenta), 'UTF-8'), $extra, true);
    }

    /**
     * Banco y titular del lote POS en Tesorería: "BANESCO P.V. JRZ" → BANESCO / JRZ.
     *
     * @return array{0: string, 1: string}
     */
    public function bancoTitularPuntoVenta(?string $cuenta, string $sede): array
    {
        $sinPv = trim((string) preg_replace('/\bP\s*\.\s*V\b\.?|\bPUNTO DE VENTA\b/iu', ' ', (string) $cuenta));
        $sinPv = (string) preg_replace('/\s+/', ' ', $sinPv);
        [$banco, $titular] = app(BankReconciliationMatcher::class)->partesCuenta($sinPv, '');

        return [$banco, $titular !== '' ? $titular : strtoupper(trim($sede))];
    }

    /** @return array<string, string> sede => fecha y hora de la última subida */
    private function ultimaCarga(): array
    {
        return CuadreCaja::query()
            ->selectRaw('sede, MAX(updated_at) as ultima')
            ->groupBy('sede')
            ->pluck('ultima', 'sede')
            ->map(fn ($v) => Carbon::parse($v)->format('d/m/Y H:i'))
            ->all();
    }
}
