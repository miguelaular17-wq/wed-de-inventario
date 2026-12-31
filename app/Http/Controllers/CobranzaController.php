<?php
namespace App\Http\Controllers;

use App\Models\Cobranza;
use App\Models\CobranzaResumen;
use App\Services\Cobranza\CobranzaAlertaPagoService;
use App\Services\CobranzaHeaderHydrator;
use App\Services\CobranzaIndicatorService;
use Illuminate\Http\Request;
use Shuchkin\SimpleXLSX;
use Illuminate\Support\Facades\Log;

class CobranzaController extends Controller
{
    public function index(Request $request, CobranzaIndicatorService $indicadores, CobranzaHeaderHydrator $encabezados) {
        $t0 = microtime(true);

        // Listener de diagnóstico solo activo en modo debug
        if (config('app.debug')) {
            \Illuminate\Support\Facades\DB::listen(function ($query) use (&$queryCount) {
                $queryCount++;
                \Log::info(sprintf('[SQL #%d] %.2f ms | %s', $queryCount, $query->time, $query->sql));
            });
        }

        $t = microtime(true);
        $sedes = config('inventario.sedes_stock');
        
        // 1. Obtener la última fecha registrada en historial_cobranzas
        $ultimaFecha = \App\Models\HistorialCobranza::max('fecha_registro');
        
        // Filtro de tipo de cliente (según alcance del usuario)
        $mostrar_clientes = $this->resolverMostrarClientes($request);
        $puede_cambiar_tipo_cliente = auth()->user()?->puedeCambiarTipoClienteCobranza() ?? true;
        $personalCodes = \App\Models\ClientePersonal::pluck('codigo_cliente')->toArray();
        
        $historialActual = collect();
        if ($ultimaFecha) {
            $query = \App\Models\HistorialCobranza::cuentasOperativas()->ultimaFechaPorSede();
            $this->excludePagadasManualmente($query);
            if ($mostrar_clientes === 'regulares') {
                $query->whereNotIn('codigo_cliente', $personalCodes);
            } elseif ($mostrar_clientes === 'personales') {
                $query->whereIn('codigo_cliente', $personalCodes);
            }
            $historialActual = $encabezados->anexar($query->get(), $ultimaFecha);
            $this->abonosWeb()->aplicar($historialActual);
            $this->aplicarApartados($historialActual);
        }

        $resumenIndicadores = $indicadores->calcular($historialActual, $personalCodes);
        $porSede = $resumenIndicadores['por_sede'];
        $porEstatus = $resumenIndicadores['por_estatus'];
        $gran_total_saldo = $resumenIndicadores['total_saldo'];
        $gran_total_clientes = $resumenIndicadores['total_clientes'];

        // Comparativa: mismas reglas que los indicadores (sin EXP*, pagadas, encabezados).
        $fechas_semanal = [];
        $semanal_list = [];
        $estatusColors = ['CRITICO' => '#ef4444', 'MOROSO' => '#eab308', 'RECIENTE' => '#84cc16'];
        $ultimaFechaDia = $ultimaFecha ? \Carbon\Carbon::parse($ultimaFecha)->toDateString() : null;

        try {
            $fechasLunes = $this->fechasComparativaSemanal();

            if (count($fechasLunes) > 1) {
                $fechas_semanal = array_map(
                    fn ($f) => \Carbon\Carbon::parse($f)->format('d/m'),
                    $fechasLunes
                );

                $saldosPorFecha = [];
                foreach ($fechasLunes as $fecha) {
                    if ($ultimaFechaDia && $fecha === $ultimaFechaDia) {
                        $porEstatusFecha = collect($resumenIndicadores['por_estatus'])->keyBy('estatus');
                    } else {
                        $porEstatusFecha = collect(
                            $indicadores->calcular(
                                $this->snapshotCobranza($fecha, $encabezados, $personalCodes, $mostrar_clientes),
                                $personalCodes
                            )['por_estatus']
                        )->keyBy('estatus');
                    }
                    $saldosPorFecha[$fecha] = [
                        'CRITICO' => (float) ($porEstatusFecha->get('CRITICO')->total_saldo ?? 0),
                        'MOROSO' => (float) ($porEstatusFecha->get('MOROSO')->total_saldo ?? 0),
                        'RECIENTE' => (float) ($porEstatusFecha->get('RECIENTE')->total_saldo ?? 0),
                    ];
                }

                foreach (['CRITICO', 'MOROSO', 'RECIENTE'] as $est) {
                    $row = ['estatus' => $est, 'color' => $estatusColors[$est], 'lunes' => []];
                    $prevSaldo = null;
                    foreach ($fechasLunes as $fecha) {
                        $saldo = $saldosPorFecha[$fecha][$est];
                        $efectividad = '-';
                        if ($prevSaldo !== null && $prevSaldo > 0) {
                            $efectividad = round((($prevSaldo - $saldo) / $prevSaldo) * 100, 0) . '%';
                        }
                        $row['lunes'][] = ['saldo' => $saldo, 'efectividad' => $efectividad];
                        $prevSaldo = $saldo;
                    }
                    $semanal_list[] = $row;
                }
            }
        } catch (\Exception $e) {
            \Illuminate\Support\Facades\Log::error("Error en cobranzas semanal: " . $e->getMessage());
        }

        $t = microtime(true);
        // Filtrado de la tabla de clientes detallada
        $filtro_sede = request('filtro_sede');
        $buscar_cliente = request('buscar_cliente');
        $fecha_desde = request('fecha_desde');
        $fecha_hasta = request('fecha_hasta');
        $filtro_estatus = request('filtro_estatus');
        
        $queryClientes = \App\Models\HistorialCobranza::cuentasOperativas();

        // Fila cabecera (monto/saldo) del snapshot, o encabezado recuperado
        // cuando el sync solo trajo abonos de una NDD/FAC sin renglones.
        $idsLista = $historialActual
            ->filter(fn ($r) => (float) $r->saldo > 0.009)
            ->pluck('id')
            ->filter()
            ->unique()
            ->values();

        if ($idsLista->isNotEmpty()) {
            $queryClientes->whereIn('historial_cobranzas.id', $idsLista);
        } else {
            $queryClientes->where('historial_cobranzas.id', '<', 0);
        }

        // Columnas con la tabla: la lista cruza con notas e intermediarios, que también tienen id y codigo_cliente.
        if ($mostrar_clientes === 'regulares') {
            $queryClientes->whereNotIn('historial_cobranzas.codigo_cliente', $personalCodes);
        } elseif ($mostrar_clientes === 'personales') {
            $queryClientes->whereIn('historial_cobranzas.codigo_cliente', $personalCodes);
        }

        $this->aplicarFiltrosLista($queryClientes, request());
        
        // Solo se cargan las columnas que usa la vista y usamos alias para compatibilidad
        $clientes_lista = $queryClientes;
        $this->excludePagadasManualmente($clientes_lista);
        $this->joinNotas($clientes_lista);
        $conIntermediarios = \Illuminate\Support\Facades\Schema::connection('pgsql')->hasTable('cobranza_intermediarios');
        if ($conIntermediarios) {
            $clientes_lista->leftJoin('cobranza_intermediarios', function ($join) {
                $join->whereRaw('cobranza_intermediarios.id_documento IN (historial_cobranzas.numero_documento, historial_cobranzas.id_documento, historial_cobranzas.factura_padre)');
            })->addSelect([
                'cobranza_intermediarios.codigo_intermediario',
                'cobranza_intermediarios.nombre_intermediario',
            ]);
        }
        $alertasSvc = app(CobranzaAlertaPagoService::class);
        if ($alertasSvc->disponible()) {
            $this->joinAlertasPago($clientes_lista);
        }
        $clientes_lista = $clientes_lista
            ->addSelect([
                'historial_cobranzas.codigo_cliente as codigo', 
                'historial_cobranzas.nombre_cliente as cliente', 
                'historial_cobranzas.monto_neto',
                'historial_cobranzas.saldo as saldo_usd', 
                'historial_cobranzas.fecha_emision', 
                'historial_cobranzas.estatus',
                'historial_cobranzas.sede_nombre as sede',
                'historial_cobranzas.id_documento',
                'historial_cobranzas.numero_documento',
                'cobranza_notas.nota as nota_anclada'
            ])
            ->selectRaw('EXISTS(SELECT 1 FROM cliente_personals WHERE cliente_personals.codigo_cliente = historial_cobranzas.codigo_cliente) as es_personal')
            ->orderBy('historial_cobranzas.nombre_cliente', 'asc');
        if ($alertasSvc->disponible()) {
            $clientes_lista->addSelect('cobranza_alertas_pago.fecha_alerta as fecha_alerta_pago');
        }
        $clientes_lista = $clientes_lista->get();
        $this->abonosWeb()->aplicar($clientes_lista, 'saldo_usd', 'sede');
        $this->aplicarApartados($clientes_lista);
        $this->anexarTelefonos($clientes_lista);
        // Por si el cron no corrió: dispara campana al abrir Cobranza.
        $alertasSvc->dispararPendientes();
        $alertas_hoy = $alertasSvc->pendientesHastaHoy();

        if (config('app.debug')) {
            \Log::info(sprintf('Clientes => %d registros', $clientes_lista->count()));
        }

        // Para elegir al intermediario entre los clientes de cobranza (se puede escribir otro).
        $clientesConocidos = $historialActual
            ->filter(fn ($r) => trim((string) $r->codigo_cliente) !== '')
            ->map(fn ($r) => ['codigo' => trim((string) $r->codigo_cliente), 'nombre' => trim((string) $r->nombre_cliente)])
            ->unique('codigo')
            ->sortBy('nombre')
            ->values();

        $t = microtime(true);
        $view = view('cobranza.index', compact(
            'clientesConocidos',
            'porSede',
            'porEstatus',
            'gran_total_saldo',
            'gran_total_clientes',
            'sedes',
            'clientes_lista',
            'filtro_sede',
            'buscar_cliente',
            'fecha_desde',
            'fecha_hasta',
            'fechas_semanal',
            'semanal_list',
            'mostrar_clientes',
            'filtro_estatus',
            'puede_cambiar_tipo_cliente',
            'alertas_hoy'
        ));
        $html = $view->render();
        \Log::info(sprintf('Render Blade => %.2f ms', (microtime(true)-$t)*1000));
        
        \Log::info(sprintf('Memoria: %.2f MB', memory_get_peak_usage(true)/1024/1024));
        \Log::info(sprintf('TOTAL CONTROLADOR => %.2f ms', (microtime(true)-$t0)*1000));
        \Log::info('==============================');

        return response($html);
    }

    public function limpiarClientes(Request $request) {
        Cobranza::truncate();
        return redirect()->back()->with('success', 'La tabla detallada de clientes ha sido vaciada. Los indicadores globales se mantienen intactos.');
    }

    public function guardarNota(Request $request)
    {
        $request->validate([
            'id_documento' => 'required|string',
            'nota' => 'nullable|string'
        ]);

        $clave = $this->claveDocumento($request->id_documento);

        if (empty($request->nota)) {
            \App\Models\CobranzaNota::where('id_documento', $clave)->delete();
        } else {
            \App\Models\CobranzaNota::updateOrCreate(
                ['id_documento' => $clave],
                ['nota' => $request->nota, 'user_id' => auth()->id()]
            );
        }

        return response()->json(['success' => true]);
    }

    /** Programa (o quita) la fecha en que se supone deben cancelar la deuda. */
    public function guardarAlertaPago(Request $request, CobranzaAlertaPagoService $alertas)
    {
        $data = $request->validate([
            'id_documento' => 'required|string|max:255',
            'fecha_alerta' => 'nullable|date',
            'codigo_cliente' => 'nullable|string|max:255',
            'nombre_cliente' => 'nullable|string|max:255',
            'sede' => 'nullable|string|max:255',
            'saldo_usd' => 'nullable|numeric',
        ]);

        $resultado = $alertas->guardar(
            $this->claveDocumento($data['id_documento']),
            $data['fecha_alerta'] ?? null,
            auth()->id(),
            $data['codigo_cliente'] ?? null,
            $data['nombre_cliente'] ?? null,
            $data['sede'] ?? null,
            isset($data['saldo_usd']) ? (float) $data['saldo_usd'] : null,
        );

        return response()->json($resultado, $resultado['success'] ? 200 : 422);
    }

    /** Marca (o quita, si viene vacío) a la persona que intermedia la factura de otro cliente. */
    public function guardarIntermediario(Request $request)
    {
        $data = $request->validate([
            'id_documento' => 'required|string|max:255',
            'codigo_cliente' => 'nullable|string|max:255',
            'codigo_intermediario' => 'nullable|string|max:255',
            'nombre_intermediario' => 'nullable|string|max:255',
        ]);
        $clave = $this->claveDocumento($data['id_documento']);
        $codigo = strtoupper(trim((string) ($data['codigo_intermediario'] ?? '')));
        $nombre = trim((string) ($data['nombre_intermediario'] ?? ''));

        if ($codigo === '' && $nombre === '') {
            \App\Models\CobranzaIntermediario::where('id_documento', $clave)->delete();

            return response()->json(['success' => true, 'message' => 'Intermediario quitado.']);
        }
        if ($codigo === '') {
            return response()->json(['success' => false, 'message' => 'Indica la cédula o el código del intermediario.'], 422);
        }
        if ($codigo === strtoupper(trim((string) ($data['codigo_cliente'] ?? '')))) {
            return response()->json(['success' => false, 'message' => 'El intermediario no puede ser el mismo cliente de la factura.'], 422);
        }
        if ($nombre === '') {
            $nombre = (string) (\App\Models\HistorialCobranza::query()->where('codigo_cliente', $codigo)
                ->orderByDesc('fecha_registro')->value('nombre_cliente') ?? $codigo);
        }

        \App\Models\CobranzaIntermediario::updateOrCreate(
            ['id_documento' => $clave],
            [
                'codigo_cliente' => trim((string) ($data['codigo_cliente'] ?? '')) ?: null,
                'codigo_intermediario' => $codigo,
                'nombre_intermediario' => mb_strtoupper($nombre, 'UTF-8'),
                'user_id' => auth()->id(),
            ]
        );

        return response()->json(['success' => true, 'message' => 'Intermediario guardado.']);
    }

    public function importarExcel(Request $request) {
        $request->validate([
            'excel_file' => 'required|file|mimes:xlsx,xls',
            'sede_nombre' => 'required|string'
        ]);

        $sede_nombre = $request->input('sede_nombre');
        $file = $request->file('excel_file');
        
        if ( $xlsx = SimpleXLSX::parse($file->getPathname()) ) {
            $rows = $xlsx->rows();
            
            $headerRowIndex = -1;
            foreach($rows as $index => $row) {
                $rowStr = implode(' ', $row);
                if (stripos($rowStr, 'CÓDIGO') !== false && stripos($rowStr, 'CLIENTE') !== false) {
                    $headerRowIndex = $index;
                    break;
                }
            }

            if ($headerRowIndex === -1) {
                return redirect()->back()->with('error', 'No se encontraron los encabezados (CÓDIGO, CLIENTE) en el archivo Excel.');
            }

            $headerRow = $rows[$headerRowIndex];
            $idxCodigo = -1; $idxCliente = -1; $idxSaldoBs = -1; $idxSaldoUsd = -1; $idxMeses = -1;

            foreach($headerRow as $k => $v) {
                $vStr = strtoupper(trim((string)$v));
                if (str_contains($vStr, 'CÓDIGO') || str_contains($vStr, 'CODIGO')) $idxCodigo = $k;
                else if (str_contains($vStr, 'CLIENTE')) $idxCliente = $k;
                else if (str_contains($vStr, 'SALDO $') || str_contains($vStr, 'SALDO USD')) $idxSaldoUsd = $k;
                else if (str_contains($vStr, 'SALDO') && !str_contains($vStr, '$') && !str_contains($vStr, 'USD')) $idxSaldoBs = $k;
                else if (str_contains($vStr, 'MESES') || str_contains($vStr, 'ANTIGUEDAD')) $idxMeses = $k;
            }

            if ($idxCodigo == -1) $idxCodigo = 0;
            if ($idxCliente == -1) $idxCliente = 1;
            if ($idxSaldoBs == -1) $idxSaldoBs = 2;
            if ($idxSaldoUsd == -1) $idxSaldoUsd = 3;

            Cobranza::where('sede_nombre', $sede_nombre)->delete();

            $insertData = [];
            
            // Acumuladores para el Resumen
            $total_clientes = 0; $total_saldo = 0;
            $crit_c = 0; $crit_s = 0;
            $moro_c = 0; $moro_s = 0;
            $reci_c = 0; $reci_s = 0;
            $apar_c = 0; $apar_s = 0;
            
            for ($i = $headerRowIndex + 1; $i < count($rows); $i++) {
                $r = $rows[$i];
                
                $codigo = isset($r[$idxCodigo]) ? trim((string)$r[$idxCodigo]) : '';
                $cliente = isset($r[$idxCliente]) ? trim((string)$r[$idxCliente]) : '';
                $saldo_bs_str = isset($r[$idxSaldoBs]) ? trim((string)$r[$idxSaldoBs]) : '';
                $saldo_usd_str = isset($r[$idxSaldoUsd]) ? trim((string)$r[$idxSaldoUsd]) : '';
                $meses_str = ($idxMeses !== -1 && isset($r[$idxMeses])) ? trim((string)$r[$idxMeses]) : '0';

                if (empty($codigo) || empty($cliente)) continue;

                $cleanBs = str_replace(['Bs', ' ', '$'], '', $saldo_bs_str);
                $cleanBs = str_replace('.', '', $cleanBs);
                $cleanBs = str_replace(',', '.', $cleanBs);
                $saldo_bs = floatval($cleanBs);

                $cleanUsd = str_replace(['Bs', ' ', '$'], '', $saldo_usd_str);
                $cleanUsd = str_replace('.', '', $cleanUsd);
                $cleanUsd = str_replace(',', '.', $cleanUsd);
                $saldo_usd = floatval($cleanUsd);

                $meses = floatval(str_replace(',', '.', $meses_str));

                $estatus = 'RECIENTE';
                if ($meses > 9.3) {
                    $estatus = 'CRITICO';
                    $crit_c++; $crit_s += $saldo_usd;
                } elseif ($meses > 2 && $meses <= 9.3) {
                    $estatus = 'MOROSO';
                    $moro_c++; $moro_s += $saldo_usd;
                } else {
                    $reci_c++; $reci_s += $saldo_usd;
                }
                
                $total_clientes++;
                $total_saldo += $saldo_usd;

                $insertData[] = [
                    'sede_nombre' => $sede_nombre,
                    'codigo' => $codigo,
                    'cliente' => $cliente,
                    'saldo_bs' => $saldo_bs,
                    'saldo_usd' => $saldo_usd,
                    'meses_antiguedad' => $meses,
                    'estatus' => $estatus,
                    'fecha_emision' => now()->toDateString(),
                    'created_at' => now(),
                    'updated_at' => now(),
                ];
            }

            if (!empty($insertData)) {
                // Guardar Resumen en BD
                CobranzaResumen::updateOrCreate(
                    ['sede_nombre' => $sede_nombre],
                    [
                        'total_clientes' => $total_clientes,
                        'total_saldo' => $total_saldo,
                        'critico_clientes' => $crit_c,
                        'critico_saldo' => $crit_s,
                        'moroso_clientes' => $moro_c,
                        'moroso_saldo' => $moro_s,
                        'reciente_clientes' => $reci_c,
                        'reciente_saldo' => $reci_s,
                        'apartado_clientes' => $apar_c,
                        'apartado_saldo' => $apar_s,
                    ]
                );

                // Insert en lotes
                foreach(array_chunk($insertData, 500) as $chunk) {
                    Cobranza::insert($chunk);
                }
                // Invalidar caché de resumenes para que la pantalla muestre datos frescos inmediatamente
                \Illuminate\Support\Facades\Cache::forget('cobranza_resumenes');
                return redirect()->back()->with('success', 'Excel importado correctamente. Se cargaron ' . count($insertData) . ' saldos y se actualizó el resumen global.');
            } else {
                return redirect()->back()->with('error', 'No se encontraron datos válidos para importar.');
            }

        } else {
            return redirect()->back()->with('error', 'Error al leer el archivo Excel: ' . SimpleXLSX::parseError());
        }
    }

    public function guardarResumen(
        Request $request,
        CobranzaIndicatorService $indicadores,
        CobranzaHeaderHydrator $encabezados
    ) {
        try {
            $ultimaFecha = \App\Models\HistorialCobranza::max('fecha_registro');
            if (!$ultimaFecha) {
                return redirect()->back()->with('error', 'No hay datos en el historial para guardar el resumen.');
            }

            $fechaStr = \Carbon\Carbon::parse($ultimaFecha)->toDateString();
            $personalCodes = \App\Models\ClientePersonal::pluck('codigo_cliente')->toArray();
            $historialActual = $this->snapshotCobranza($fechaStr, $encabezados, $personalCodes, 'todos');

            if ($historialActual->isEmpty()) {
                return redirect()->back()->with('error', 'No se encontraron registros en el historial para la fecha ' . $fechaStr . '.');
            }

            \Illuminate\Support\Facades\DB::table('cobranza_resumenes')
                ->whereRaw('fecha_registro::date = ?', [$fechaStr])
                ->delete();

            $agrupadoPorSede = $historialActual->groupBy('sede_nombre');

            foreach ($agrupadoPorSede as $sede => $registrosSede) {
                $calc = $indicadores->calcular($registrosSede, $personalCodes);
                $porEst = collect($calc['por_estatus'])->keyBy('estatus');

                \Illuminate\Support\Facades\DB::table('cobranza_resumenes')->insert([
                    'fecha_registro'    => $fechaStr,
                    'sede_nombre'       => $sede,
                    'total_clientes'    => $calc['total_clientes'],
                    'total_saldo'       => $calc['total_saldo'],
                    'critico_clientes'  => (int) ($porEst->get('CRITICO')->total_clientes ?? 0),
                    'critico_saldo'     => (float) ($porEst->get('CRITICO')->total_saldo ?? 0),
                    'moroso_clientes'   => (int) ($porEst->get('MOROSO')->total_clientes ?? 0),
                    'moroso_saldo'      => (float) ($porEst->get('MOROSO')->total_saldo ?? 0),
                    'reciente_clientes' => (int) ($porEst->get('RECIENTE')->total_clientes ?? 0),
                    'reciente_saldo'    => (float) ($porEst->get('RECIENTE')->total_saldo ?? 0),
                    'apartado_clientes' => (int) ($porEst->get('APARTADO')->total_clientes ?? 0),
                    'apartado_saldo'    => (float) ($porEst->get('APARTADO')->total_saldo ?? 0),
                    'created_at'        => now(),
                    'updated_at'        => now(),
                ]);
            }

            return redirect()->back()->with('success',
                'Resumen del ' . \Carbon\Carbon::parse($fechaStr)->format('d/m/Y') .
                ' actualizado (' . $agrupadoPorSede->count() . ' sedes), igual a los indicadores de cobranza.'
            );

        } catch (\Exception $e) {
            \Illuminate\Support\Facades\Log::error('Error en guardarResumen: ' . $e->getMessage() . ' | ' . $e->getFile() . ':' . $e->getLine());
            return redirect()->back()->with('error', 'Error al guardar el resumen: ' . $e->getMessage());
        }
    }

    public function descargarReportePdf(Request $request, CobranzaHeaderHydrator $encabezados, CobranzaIndicatorService $indicadores) {
        $ultimaFecha = \App\Models\HistorialCobranza::max('fecha_registro');

        $mostrar_clientes = $this->resolverMostrarClientes($request);
        $personalCodes = \App\Models\ClientePersonal::pluck('codigo_cliente')->toArray();

        $historialActual = collect();
        if ($ultimaFecha) {
            $query = \App\Models\HistorialCobranza::cuentasOperativas()->ultimaFechaPorSede();
            $this->excludePagadasManualmente($query);
            if ($mostrar_clientes === 'regulares') {
                $query->whereNotIn('codigo_cliente', $personalCodes);
            } elseif ($mostrar_clientes === 'personales') {
                $query->whereIn('codigo_cliente', $personalCodes);
            }
            $historialActual = $encabezados->anexar($query->get(), $ultimaFecha);
            $this->abonosWeb()->aplicar($historialActual);
            $this->aplicarApartados($historialActual);
        }

        $resumenIndicadores = $indicadores->calcular($historialActual, $personalCodes);
        $porSede = $resumenIndicadores['por_sede'];
        $porEstatus = $resumenIndicadores['por_estatus'];
        $gran_total_saldo = $resumenIndicadores['total_saldo'];
        $gran_total_clientes = $resumenIndicadores['total_clientes'];

        // Detalle de clientes por sede (con notas), mismo alcance de tipo de cliente.
        $clientesPorSede = [];
        $historialConNotas = \App\Models\HistorialCobranza::cuentasOperativas()->ultimaFechaPorSede();
        $this->excludePagadasManualmente($historialConNotas);
        $this->joinNotas($historialConNotas);
        if ($mostrar_clientes === 'regulares') {
            $historialConNotas->whereNotIn('historial_cobranzas.codigo_cliente', $personalCodes);
        } elseif ($mostrar_clientes === 'personales') {
            $historialConNotas->whereIn('historial_cobranzas.codigo_cliente', $personalCodes);
        }
        $historialConNotas = $historialConNotas
            ->select([
                'historial_cobranzas.*',
                'cobranza_notas.nota as nota_anclada',
            ])
            ->selectRaw('EXISTS(SELECT 1 FROM cliente_personals WHERE cliente_personals.codigo_cliente = historial_cobranzas.codigo_cliente) as es_personal')
            ->get();
        $historialConNotas = $encabezados->anexar($historialConNotas, $ultimaFecha)
            ->filter(fn ($r) => (float) $r->saldo > 0.009)
            ->values();
        $this->abonosWeb()->aplicar($historialConNotas);
        $this->anexarTelefonos($historialConNotas);

        $agrupadoConNotas = $historialConNotas->groupBy('sede_nombre');
        foreach ($agrupadoConNotas as $sede => $clientesSede) {
            $clientesPorSede[$sede] = $clientesSede->sortBy('nombre_cliente')->values();
        }
        ksort($clientesPorSede);

        $clientesGlobalDesc = $historialConNotas->sortByDesc('saldo')->values();
        $alcanceLabel = \App\Models\User::COBRANZA_CLIENTES_OPCIONES[$mostrar_clientes] ?? 'Todos';

        $pdf = \Barryvdh\DomPDF\Facade\Pdf::loadView('cobranza.pdf', compact(
            'porSede',
            'porEstatus',
            'gran_total_saldo',
            'gran_total_clientes',
            'ultimaFecha',
            'clientesPorSede',
            'clientesGlobalDesc',
            'mostrar_clientes',
            'alcanceLabel'
        ));

        $pdf->setPaper('A4', 'portrait');

        return $pdf->download('Reporte_Cobranza_'.$mostrar_clientes.'_'.date('Y_m_d').'.pdf');
    }

    public function descargarDeudoresUnicosPdf(Request $request, CobranzaHeaderHydrator $encabezados, CobranzaIndicatorService $indicadores)
    {
        $ultimaFecha = \App\Models\HistorialCobranza::max('fecha_registro');
        $mostrar_clientes = $this->resolverMostrarClientes($request);
        $personalCodes = \App\Models\ClientePersonal::pluck('codigo_cliente')->toArray();

        $historial = collect();
        if ($ultimaFecha) {
            $query = \App\Models\HistorialCobranza::cuentasOperativas()->ultimaFechaPorSede();
            $this->excludePagadasManualmente($query);
            $this->joinNotas($query);
            if ($mostrar_clientes === 'regulares') {
                $query->whereNotIn('historial_cobranzas.codigo_cliente', $personalCodes);
            } elseif ($mostrar_clientes === 'personales') {
                $query->whereIn('historial_cobranzas.codigo_cliente', $personalCodes);
            }
            $this->aplicarFiltrosLista($query, $request);
            $historial = $query
                ->select([
                    'historial_cobranzas.*',
                    'cobranza_notas.nota as nota_anclada',
                ])
                ->selectRaw('EXISTS(SELECT 1 FROM cliente_personals WHERE cliente_personals.codigo_cliente = historial_cobranzas.codigo_cliente) as es_personal')
                ->get();
            $historial = $encabezados->anexar($historial, $ultimaFecha);
            $this->abonosWeb()->aplicar($historial);
            $this->aplicarApartados($historial);
        }

        $resumen = $indicadores->deudoresUnicos($historial, $personalCodes);
        $this->anexarTelefonos($resumen['deudores']);
        $alcanceLabel = \App\Models\User::COBRANZA_CLIENTES_OPCIONES[$mostrar_clientes] ?? 'Todos';

        $pdf = \Barryvdh\DomPDF\Facade\Pdf::loadView('cobranza.pdf_deudores_unicos', [
            'deudores' => $resumen['deudores'],
            'total_deudores' => $resumen['total_deudores'],
            'total_saldo' => $resumen['total_saldo'],
            'personales' => $resumen['personales'],
            'por_estatus' => $resumen['por_estatus'],
            'ultimaFecha' => $ultimaFecha,
            'mostrar_clientes' => $mostrar_clientes,
            'alcanceLabel' => $alcanceLabel,
            'filtros' => $this->etiquetasFiltros($request),
        ]);
        $pdf->setPaper('A4', 'portrait');

        return $pdf->download('Deudores_Unicos_'.$mostrar_clientes.'_'.date('Y_m_d').'.pdf');
    }

    public function marcarPersonal(Request $request) {
        $request->validate([
            'codigo' => 'required|string',
            'cliente' => 'nullable|string'
        ]);

        $clientePersonal = \App\Models\ClientePersonal::where('codigo_cliente', $request->codigo)->first();

        if ($clientePersonal) {
            $clientePersonal->delete();
            return response()->json(['success' => true, 'message' => 'El cliente ya no está marcado como personal.']);
        } else {
            \App\Models\ClientePersonal::create([
                'codigo_cliente' => $request->codigo,
                'nombre_cliente' => $request->cliente
            ]);
            return response()->json(['success' => true, 'message' => 'Cliente marcado como personal.']);
        }
    }
    
    public function marcarPagadoManualmente(Request $request)
    {
        $request->validate([
            'id_documento' => 'required|string',
        ]);
        
        $clave = $this->claveDocumento($request->id_documento);

        \Illuminate\Support\Facades\DB::connection('pgsql')
            ->table('cobranzas_pagadas_manualmente')
            ->insertOrIgnore([
                'id_documento' => $clave,
                'user_id' => auth()->id(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

        app(CobranzaAlertaPagoService::class)->quitarPorDocumento($clave);
            
        return response()->json([
            'success' => true,
            'message' => 'Documento marcado como pagado manualmente.',
        ]);
    }

    /** Marca / desmarca una deuda como APARTADO (aparece en el indicador de arriba). */
    public function marcarApartado(Request $request)
    {
        $request->validate([
            'id_documento' => 'required|string',
        ]);

        $clave = $this->claveDocumento($request->id_documento);
        if ($clave === '') {
            return response()->json(['success' => false, 'message' => 'Documento inválido.'], 422);
        }

        if (! \Illuminate\Support\Facades\Schema::connection('pgsql')->hasTable('cobranza_apartados')) {
            return response()->json(['success' => false, 'message' => 'Falta la tabla cobranza_apartados (correr migraciones).'], 500);
        }

        $db = \Illuminate\Support\Facades\DB::connection('pgsql')->table('cobranza_apartados');
        $existe = $db->where('id_documento', $clave)->exists();
        if ($existe) {
            $db->where('id_documento', $clave)->delete();

            return response()->json([
                'success' => true,
                'apartado' => false,
                'message' => 'La deuda ya no está marcada como apartado.',
            ]);
        }

        if (\Illuminate\Support\Facades\Schema::connection('pgsql')->hasTable('cobranza_ventas_mayor')) {
            \Illuminate\Support\Facades\DB::connection('pgsql')->table('cobranza_ventas_mayor')->where('id_documento', $clave)->delete();
        }

        $db->insert([
            'id_documento' => $clave,
            'user_id' => auth()->id(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return response()->json([
            'success' => true,
            'apartado' => true,
            'message' => 'Deuda marcada como apartado.',
        ]);
    }

    /** Marca / desmarca una deuda como VENTAS AL MAYOR (aparece en el indicador de arriba). */
    public function marcarVentasMayor(Request $request)
    {
        $request->validate([
            'id_documento' => 'required|string',
        ]);

        $clave = $this->claveDocumento($request->id_documento);
        if ($clave === '') {
            return response()->json(['success' => false, 'message' => 'Documento inválido.'], 422);
        }

        if (! \Illuminate\Support\Facades\Schema::connection('pgsql')->hasTable('cobranza_ventas_mayor')) {
            return response()->json(['success' => false, 'message' => 'Falta la tabla cobranza_ventas_mayor (correr migraciones).'], 500);
        }

        $db = \Illuminate\Support\Facades\DB::connection('pgsql')->table('cobranza_ventas_mayor');
        $existe = $db->where('id_documento', $clave)->exists();
        if ($existe) {
            $db->where('id_documento', $clave)->delete();

            return response()->json([
                'success' => true,
                'ventas_mayor' => false,
                'message' => 'La deuda ya no está marcada como ventas al mayor.',
            ]);
        }

        if (\Illuminate\Support\Facades\Schema::connection('pgsql')->hasTable('cobranza_apartados')) {
            \Illuminate\Support\Facades\DB::connection('pgsql')->table('cobranza_apartados')->where('id_documento', $clave)->delete();
        }

        $db->insert([
            'id_documento' => $clave,
            'user_id' => auth()->id(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return response()->json([
            'success' => true,
            'ventas_mayor' => true,
            'message' => 'Deuda marcada como ventas al mayor.',
        ]);
    }

    public function obtenerLlamadas($codigo_cliente)
    {
        $llamadas = \App\Models\CobranzaLlamada::with('user:id,name')
            ->where('codigo_cliente', $codigo_cliente)
            ->orderBy('fecha_llamada', 'desc')
            ->get();
            
        return response()->json($llamadas);
    }

    public function guardarLlamada(Request $request, $codigo_cliente)
    {
        $request->validate([
            'descripcion' => 'required|string',
            'fecha_llamada' => 'required|date'
        ]);

        $llamada = \App\Models\CobranzaLlamada::create([
            'codigo_cliente' => $codigo_cliente,
            'descripcion' => $request->descripcion,
            'fecha_llamada' => \Carbon\Carbon::parse($request->fecha_llamada)->format('Y-m-d H:i:s'),
            'user_id' => auth()->id()
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Llamada registrada correctamente.',
            'llamada' => $llamada->load('user:id,name')
        ]);
    }

    public function eliminarLlamada($id)
    {
        $llamada = \App\Models\CobranzaLlamada::findOrFail($id);
        $llamada->delete();
        return response()->json(['success' => true, 'message' => 'Llamada eliminada.']);
    }

    public function guardarConceptoEstadoCuenta(Request $request, string $codigo_cliente)
    {
        $codigo = trim($codigo_cliente);
        $datos = $request->validate([
            'clave' => ['required', 'string', 'max:180'],
            'concepto' => ['required', 'string', 'max:180'],
        ]);
        $concepto = trim($datos['concepto']);
        if ($concepto === '') {
            return response()->json(['ok' => false, 'message' => 'Escribe el concepto del pago.'], 422);
        }
        if (! \Illuminate\Support\Facades\Schema::hasTable('cobranza_conceptos_estado_cuenta')) {
            return response()->json(['ok' => false, 'message' => 'Falta crear la tabla de conceptos del estado de cuenta.'], 422);
        }

        $estado = $this->datosEstadoCuentaCliente($codigo);
        $existe = collect($estado['movimientos'] ?? [])->contains(
            fn ($mov) => ($mov['tipo'] ?? '') === 'abono' && ($mov['concepto_clave'] ?? '') === $datos['clave']
        );
        if (! $existe) {
            return response()->json(['ok' => false, 'message' => 'Ese pago no está en el estado de cuenta.'], 422);
        }

        $fila = \Illuminate\Support\Facades\DB::table('cobranza_conceptos_estado_cuenta')
            ->where('codigo_cliente', $codigo)
            ->where('clave', $datos['clave']);
        if ($fila->exists()) {
            $fila->update([
                'concepto' => $concepto,
                'user_id' => auth()->id(),
                'updated_at' => now(),
            ]);
        } else {
            \Illuminate\Support\Facades\DB::table('cobranza_conceptos_estado_cuenta')->insert([
                'codigo_cliente' => $codigo,
                'clave' => $datos['clave'],
                'concepto' => $concepto,
                'user_id' => auth()->id(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        return response()->json(['ok' => true, 'concepto' => $concepto]);
    }

    public function estadoCuentaCliente(string $codigo_cliente)
    {
        $data = $this->datosEstadoCuentaCliente(trim($codigo_cliente));
        $status = ($data['ok'] ?? true) === false ? 422 : 200;

        // El modal pide JSON; al abrir la URL en el navegador se muestra la vista comercial.
        if (request()->expectsJson() || request()->ajax() || request()->wantsJson()) {
            return response()->json($data, $status);
        }

        return response()->view('cobranza.estado_cuenta', $data + [
            'descuento_vista' => $this->modoDescuentoEstadoCuenta(),
        ], $status);
    }

    /** Estado de cuenta del cliente en PDF. ?detalle=1 → con artículos y cada pago. */
    public function estadoCuentaClientePdf(string $codigo_cliente)
    {
        $data = $this->datosEstadoCuentaCliente(trim($codigo_cliente));
        abort_if(($data['ok'] ?? true) === false, 422, $data['message'] ?? 'No se pudo armar el estado de cuenta.');

        $detallado = request()->boolean('detalle');
        $logo = is_file(public_path('logo.png'))
            ? 'data:image/png;base64,'.base64_encode((string) file_get_contents(public_path('logo.png')))
            : null;
        $pdf = \Barryvdh\DomPDF\Facade\Pdf::loadView('cobranza.pdf_estado_cuenta', $data + [
            'logo' => $logo,
            'detallado' => $detallado,
            'descuento_vista' => $this->modoDescuentoEstadoCuenta(),
        ])->setPaper('letter', 'landscape');
        $nombre = preg_replace('/[^A-Za-z0-9]+/', '_', \Illuminate\Support\Str::ascii((string) ($data['cliente'] ?: $data['codigo_cliente'])));
        $sufijo = $detallado ? '_detallado' : '';

        return $pdf->download('Estado_de_cuenta'.$sufijo.'_'.trim($nombre, '_').'_'.date('Y_m_d').'.pdf');
    }

    /** Estado de cuenta del cliente en Excel (facturas unificadas + abonos). */
    public function estadoCuentaClienteExcel(string $codigo_cliente)
    {
        $data = $this->datosEstadoCuentaCliente(trim($codigo_cliente));
        abort_if(($data['ok'] ?? true) === false, 422, $data['message'] ?? 'No se pudo armar el estado de cuenta.');

        $nombre = preg_replace('/[^A-Za-z0-9]+/', '_', \Illuminate\Support\Str::ascii((string) ($data['cliente'] ?: $data['codigo_cliente'])));
        $archivo = 'Estado_de_cuenta_'.trim($nombre, '_').'_'.date('Y_m_d').'.xlsx';

        return response(\App\Support\SimpleXlsxWriter::toString($this->excelEstadoCuenta($data)), 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="'.$archivo.'"',
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, list<list<string|int|float|null>>>
     */
    private function excelEstadoCuenta(array $data): array
    {
        $totales = $data['totales'] ?? [];
        $resumenComercial = $data['resumen'] ?? [];
        $resumen = [
            ['Estado de cuenta'],
            ['Empresa', $data['empresa']['razon_social'] ?? ''],
            ['RIF empresa', $data['empresa']['rif'] ?? ''],
            ['Cliente', $data['cliente'] ?? ''],
            ['RIF / CI', $data['rif'] ?? ''],
            ['Dirección', $data['direccion_cliente'] ?? ''],
            ['Código', $data['codigo_cliente'] ?? ''],
            ['Período', $data['periodo']['texto'] ?? ''],
            ['Total facturado USD', $resumenComercial['total_facturado'] ?? ($totales['cargos'] ?? 0)],
            ['Total abonado USD', $resumenComercial['total_abonado'] ?? ($totales['abonos'] ?? 0)],
            ['Saldo pendiente USD', $resumenComercial['saldo_pendiente'] ?? ($totales['saldo'] ?? 0)],
            ['Tasa BCV', $totales['tasa_bcv'] ?? ''],
            ['Saldo Bs', $totales['saldo_bs'] ?? ''],
            [],
        ];

        $modoDesc = $this->modoDescuentoEstadoCuenta();
        $filas = [['Fecha', 'Sede', 'Doc.', 'N.º documento', 'Descripción', 'Cant.', 'Precio regular', 'Total', $this->etiquetaColumnaDescuento($data, $modoDesc), 'Pagado', 'Total factura', 'Saldo']];
        foreach ($data['movimientos'] ?? [] as $mov) {
            $esProd = ($mov['tipo'] ?? '') === 'producto';
            $esAbono = ($mov['tipo'] ?? '') === 'abono';
            $desc = $modoDesc === 'unitario' ? ($mov['desc_divisas_unitario'] ?? null) : ($mov['desc_divisas'] ?? null);
            $filas[] = [
                $esProd ? '' : ($mov['fecha'] ?? ''),
                (! $esProd && ! $esAbono) ? ($mov['sede'] ?? '') : '',
                $esProd ? '' : ($mov['doc'] ?? ''),
                (! $esProd && ! $esAbono) ? ($mov['numero'] ?? '') : '',
                $mov['descripcion'] ?? '',
                $esProd ? ($mov['cantidad'] ?? '') : '',
                $esProd ? ($mov['precio'] ?? '') : '',
                $esProd ? ($mov['total'] ?? '') : '',
                $esProd && $desc !== null ? $desc : '',
                $esAbono ? ($mov['pagado'] ?? '') : '',
                (! $esProd && ! $esAbono) ? ($mov['total_factura'] ?? '') : '',
                $esProd ? '' : ($mov['saldo_acumulado'] ?? ''),
            ];
        }

        $estadoFac = [['Factura', 'Sede', 'Total', 'Abonado', 'Pendiente']];
        foreach ($data['estado_facturas'] ?? [] as $f) {
            $estadoFac[] = [
                $f['factura'] ?? '',
                $f['sede'] ?? '',
                $f['total'] ?? 0,
                $f['abonado'] ?? 0,
                $f['pendiente'] ?? 0,
            ];
        }
        $estadoFac[] = [
            'Total',
            '',
            $resumenComercial['total_facturado'] ?? 0,
            $resumenComercial['total_abonado'] ?? 0,
            $resumenComercial['saldo_pendiente'] ?? 0,
        ];

        $detalle = [['Factura', 'Fecha', 'Sede', 'Artículo', 'Cant.', 'Precio', 'Total']];
        $detallePagos = [['Factura', 'Fecha', 'Sede', 'Nº pago', 'Descripción', 'Abono (−)']];

        $bloques = ! empty($data['grupos']) ? $data['grupos'] : [[
            'propio' => true,
            'titulo' => $data['cliente'] ?? '',
            'lineas' => $data['lineas'] ?? [],
        ]];

        foreach ($bloques as $g) {
            foreach ($this->agruparLineasEstadoCuenta($g['lineas'] ?? []) as $bloque) {
                if (($bloque['tipo'] ?? '') === 'abono') {
                    continue;
                }
                $items = $bloque['items'] ?? [];
                $abonos = $bloque['abonos'] ?? [];
                $cab = $bloque['cabecera'] ?? ($items[0] ?? ($abonos[0] ?? []));
                $num = $cab['numero_documento'] ?? $cab['factura_padre'] ?? ($bloque['clave'] ?? '');
                foreach ($items as $it) {
                    $detalle[] = [
                        $num,
                        $it['fecha'] ?? '',
                        $it['sede'] ?? '',
                        $it['descripcion'] ?? '',
                        $it['cantidad'] ?? '',
                        $it['precio'] ?? '',
                        $it['total'] ?? '',
                    ];
                }
                foreach ($abonos as $l) {
                    $detallePagos[] = [
                        $num,
                        $l['fecha'] ?? '',
                        $l['sede'] ?? '',
                        $l['numero_documento'] ?? '',
                        $l['descripcion'] ?? '',
                        $l['pagado'] ?? '',
                    ];
                }
            }
        }

        return [
            'Resumen' => $resumen,
            'Movimientos' => $filas,
            'Estado facturas' => $estadoFac,
            'Detalle artículos' => $detalle,
            'Detalle pagos' => $detallePagos,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $lineas
     * @return list<array<string, mixed>>
     */
    private function agruparLineasEstadoCuenta(array $lineas): array
    {
        $facs = [];
        $orden = [];
        $huerfanos = [];
        $vistoAbono = [];

        foreach ($lineas as $l) {
            if (($l['tipo'] ?? '') === 'abono') {
                $claveAbono = implode('|', [
                    $l['numero_documento'] ?? '',
                    $l['factura_padre'] ?? '',
                    $l['fecha'] ?? '',
                    $l['pagado'] ?? '',
                    $l['descripcion'] ?? '',
                ]);
                if (isset($vistoAbono[$claveAbono])) {
                    continue;
                }
                $vistoAbono[$claveAbono] = true;
                $facKey = (string) ($l['factura_padre'] ?? '');
                if ($facKey !== '') {
                    if (! isset($facs[$facKey])) {
                        $orden[] = $facKey;
                        $facs[$facKey] = [
                            'tipo' => 'factura',
                            'clave' => $facKey,
                            'items' => [],
                            'cabecera' => null,
                            'abonos' => [],
                        ];
                    }
                    $facs[$facKey]['abonos'][] = $l;
                } else {
                    $huerfanos[] = ['tipo' => 'abono', 'mov' => $l, 'abonos' => []];
                }
                continue;
            }

            $clave = (string) ($l['factura_padre'] ?? $l['numero_documento'] ?? '');
            if (! isset($facs[$clave])) {
                $orden[] = $clave;
                $facs[$clave] = [
                    'tipo' => 'factura',
                    'clave' => $clave,
                    'items' => [],
                    'cabecera' => null,
                    'abonos' => [],
                ];
            }
            $facs[$clave]['items'][] = $l;
            if (($l['total_factura'] ?? null) !== null) {
                $facs[$clave]['cabecera'] = $l;
            }
        }

        $out = [];
        foreach ($orden as $clave) {
            $fac = $facs[$clave];
            usort($fac['abonos'], function ($a, $b) {
                return strcmp((string) ($a['fecha'] ?? ''), (string) ($b['fecha'] ?? ''))
                    ?: strcmp((string) ($a['numero_documento'] ?? ''), (string) ($b['numero_documento'] ?? ''));
            });
            $out[] = $fac;
        }

        return array_merge($out, $huerfanos);
    }

    private function datosEstadoCuentaCliente(string $codigo): array
    {
        if ($codigo === '') {
            return [
                'ok' => false,
                'message' => 'Falta el código de cliente.',
                'lineas' => [],
            ];
        }

        $queryFecha = \App\Models\HistorialCobranza::query()
            ->where('codigo_cliente', $codigo);
        $this->excludePagadasManualmente($queryFecha);
        $ultimaFechaSync = $queryFecha->max('fecha_registro');

        // Intermediarios: las facturas que esta persona lleva de otros y quién lleva las suyas.
        $intermediarios = \Illuminate\Support\Facades\Schema::connection('pgsql')->hasTable('cobranza_intermediarios')
            ? \App\Models\CobranzaIntermediario::query()
                ->where('codigo_intermediario', strtoupper($codigo))
                ->orWhere('codigo_cliente', $codigo)
                ->get()
            : collect();
        $quienLleva = $intermediarios->filter(fn ($i) => $i->codigo_intermediario !== strtoupper($codigo))
            ->mapWithKeys(fn ($i) => [trim((string) $i->id_documento) => $i->nombre_intermediario]);
        $facturasQueLleva = $intermediarios->filter(fn ($i) => $i->codigo_intermediario === strtoupper($codigo))
            ->pluck('id_documento')->map(fn ($d) => trim((string) $d))->filter()->values()->all();

        $detallesAjenos = collect();
        if ($facturasQueLleva !== []) {
            $scopeAjenas = fn ($q) => $q->where(fn ($w) => $w->whereIn('numero_documento', $facturasQueLleva)
                ->orWhereIn('factura_padre', $facturasQueLleva)
                ->orWhereIn('id_documento', $facturasQueLleva));
            $fechaAjenas = \App\Models\HistorialCobranza::query()->where($scopeAjenas)->max('fecha_registro');
            if ($fechaAjenas) {
                $q = \App\Models\HistorialCobranza::query()->where($scopeAjenas)
                    ->where('fecha_registro', $fechaAjenas)
                    ->where('codigo_cliente', '!=', $codigo);
                $this->excludePagadasManualmente($q);
                $detallesAjenos = app(CobranzaHeaderHydrator::class)->anexar($q->get(), $fechaAjenas);
                $ultimaFechaSync ??= $fechaAjenas;
            }
        }

        if (! $ultimaFechaSync) {
            return $this->estadoCuentaVacio($codigo);
        }

        $detalles = \App\Models\HistorialCobranza::query()
            ->where('codigo_cliente', $codigo)
            ->where('fecha_registro', $ultimaFechaSync);
        $this->excludePagadasManualmente($detalles);
        $detalles = $detalles
            ->orderBy('fecha_emision')
            ->orderBy('factura_padre')
            ->orderBy('tipo_fila')
            ->orderBy('id')
            ->get();
        $detalles = app(CobranzaHeaderHydrator::class)->anexar($detalles, $ultimaFechaSync)
            ->concat($detallesAjenos)
            ->sortBy([
                ['fecha_emision', 'asc'],
                ['factura_padre', 'asc'],
                ['tipo_fila', 'asc'],
                ['id', 'asc'],
            ])
            ->values();

        $facturasConSaldo = [];
        $documentosCabecera = [];
        $lineas = [];
        $porSede = [];
        $cargos = 0.0;
        $abonos = 0.0;
        $saldoAcumulado = 0.0;
        $saldoIntermediado = 0.0;

        foreach ($detalles as $row) {
            $tipoFila = (int) $row->tipo_fila;
            $esAbono = $tipoFila === 2 || strtoupper((string) $row->tipo_cxc) === 'ABONO'
                || strtoupper((string) $row->tipo_documento) === 'ABONO';
            $factura = trim((string) ($row->factura_padre ?: $row->numero_documento));
            $sede = strtoupper(trim((string) ($row->sede_nombre ?? '')));
            $detalle = trim((string) ($row->detalle ?? ''));
            $cantidad = $row->cantidad !== null ? (float) $row->cantidad : null;
            $precio = $row->precio_unitario !== null ? (float) $row->precio_unitario : null;
            $cargo = $esAbono ? 0.0 : round((float) ($row->total_renglon ?? 0), 2);
            $pagado = $esAbono ? round((float) ($row->total_abono ?? $row->total_renglon ?? 0), 2) : 0.0;

            if ($cargo <= 0 && $pagado <= 0 && $detalle === '') {
                continue;
            }

            $ajena = trim((string) $row->codigo_cliente) !== $codigo;
            $claveFactura = trim((string) $row->codigo_cliente).'|'.($factura !== '' ? $factura : ('row-'.$row->id));
            $esCabecera = ! $esAbono && ! array_key_exists($claveFactura, $facturasConSaldo)
                && ((float) $row->saldo_pendiente > 0 || (float) $row->total_factura > 0 || (float) $row->monto_neto > 0);

            $totalFactura = $esCabecera ? round((float) ($row->total_factura ?? $row->monto_neto ?? 0), 2) : null;
            $saldoFactura = $esCabecera ? round((float) ($row->saldo_pendiente ?? $row->saldo ?? 0), 2) : null;
            // En la cabecera de la factura: lo cobrado = tot. fac. − saldo Profit (aunque falten filas PAG).
            $pagadoFactura = ($esCabecera && $totalFactura !== null && $saldoFactura !== null)
                ? round(max(0, $totalFactura - $saldoFactura), 2)
                : null;

            if ($esCabecera) {
                $facturasConSaldo[$claveFactura] = $saldoFactura;
                $documentosCabecera[$claveFactura] = [
                    'sede' => trim((string) ($row->sede_nombre ?? '')), 'id_documento' => trim((string) $row->id_documento),
                    'factura' => $factura, 'ajena' => $ajena, 'codigo' => trim((string) $row->codigo_cliente),
                    'nombre' => trim((string) $row->nombre_cliente),
                ];
                if ($ajena) {
                    $saldoIntermediado = round($saldoIntermediado + $saldoFactura, 2);
                }
                $saldoAcumulado = round($saldoAcumulado + $saldoFactura, 2);
            }

            if ($esAbono) {
                $abonos += $pagado;
            } else {
                $cargos += $cargo;
            }

            if ($sede !== '') {
                if (! isset($porSede[$sede])) {
                    $porSede[$sede] = ['sede' => $sede, 'saldo' => 0.0, 'cargos' => 0.0];
                }
                $porSede[$sede]['cargos'] = round($porSede[$sede]['cargos'] + $cargo, 2);
                if ($esCabecera) {
                    $porSede[$sede]['saldo'] = round($porSede[$sede]['saldo'] + $saldoFactura, 2);
                }
            }

            $dias = (int) ($row->dias_deuda ?? 0);
            if ($row->fecha_emision && $dias <= 0) {
                $dias = (int) round(\Carbon\Carbon::parse($row->fecha_emision)->diffInDays(now()));
            }

            $descripcion = $detalle !== '' ? $detalle : ($esAbono ? 'Pago / Abono' : 'Artículo');
            if ($esAbono && $factura !== '' && $factura !== (string) ($row->numero_documento ?? '')) {
                $descripcion = trim($descripcion.' → FAC '.$factura);
            }

            $lineas[] = [
                'antiguedad' => $this->formatoAntiguedad($dias),
                'fecha' => $row->fecha_emision ? \Carbon\Carbon::parse($row->fecha_emision)->format('d/m/Y') : '',
                'sede' => $sede,
                'tipo_doc' => $esAbono ? 'PAG' : strtoupper((string) ($row->tipo_cxc ?: 'FAC')),
                'numero_documento' => (string) ($row->numero_documento ?? ''),
                'factura_padre' => $factura,
                'descripcion' => $descripcion,
                'detalle_origen' => $esAbono ? $detalle : null,
                'referencia' => $esAbono ? trim((string) ($row->referencia ?? '')) : null,
                'estacion' => $esAbono ? trim((string) ($row->estacion ?? '')) : null,
                'cantidad' => $cantidad,
                'precio' => $precio,
                'total' => $esAbono ? null : $cargo,
                'pagado' => $esAbono ? $pagado : $pagadoFactura,
                'total_factura' => $totalFactura,
                'saldo_factura' => $saldoFactura,
                // Solo en cabecera FAC: el abono Profit ya viene descontado en el saldo de la factura.
                'saldo_acumulado' => $esCabecera ? $saldoAcumulado : null,
                'efecto' => $esAbono ? 'resta' : 'suma',
                'tipo' => $esAbono ? 'abono' : 'cargo',
                'a_nombre_de' => $ajena ? trim((string) $row->nombre_cliente) : null,
                'intermediario' => $ajena ? null : ($quienLleva[$factura] ?? $quienLleva[(string) $row->numero_documento] ?? null),
                'grupo' => $ajena ? trim((string) $row->codigo_cliente) : $codigo,
                'grupo_nombre' => trim((string) $row->nombre_cliente),
            ];
        }

        // Abonos registrados en el flujo de caja de Cobranza (Profit ya no los trae).
        $servicioAbonos = $this->abonosWeb();
        if ($documentosCabecera !== [] && $servicioAbonos->disponible()) {
            foreach ($documentosCabecera as $claveFactura => $doc) {
                $facturaWeb = \App\Models\CobranzaFactura::query()
                    ->where('sede_nombre', $doc['sede'])->where('id_documento', $doc['id_documento'])->first();
                if (! $facturaWeb) {
                    continue;
                }
                $movs = \App\Models\CobranzaMovimiento::query()
                    ->where('vinculo_tipo', \App\Models\CobranzaFactura::VINCULO)->where('vinculo_id', $facturaWeb->id)
                    ->where('tipo', \App\Models\CobranzaMovimiento::TIPO_INGRESO)->orderBy('fecha')->orderBy('id')->get();
                if ($movs->isEmpty()) {
                    continue;
                }
                $antes = $facturasConSaldo[$claveFactura];
                $despues = min($antes, $servicioAbonos->saldo($facturaWeb));
                $baja = round($antes - $despues, 2);
                $facturasConSaldo[$claveFactura] = $despues;
                $saldoAcumulado = round($saldoAcumulado - $baja, 2);
                if ($doc['ajena']) {
                    $saldoIntermediado = round($saldoIntermediado - $baja, 2);
                }
                $sedeDoc = strtoupper($doc['sede']);
                if (isset($porSede[$sedeDoc])) {
                    $porSede[$sedeDoc]['saldo'] = round($porSede[$sedeDoc]['saldo'] - $baja, 2);
                }
                // Actualiza cabecera FAC: saldo y pagado (tot − saldo) tras abonos de la web.
                if ($baja > 0.009) {
                    foreach ($lineas as $i => $linea) {
                        if (($linea['factura_padre'] ?? '') !== $doc['factura'] || $linea['total_factura'] === null) {
                            continue;
                        }
                        if (($linea['grupo'] ?? '') !== ($doc['ajena'] ? $doc['codigo'] : $codigo)) {
                            continue;
                        }
                        $lineas[$i]['saldo_factura'] = $despues;
                        $lineas[$i]['pagado'] = round(max(0, (float) $linea['total_factura'] - $despues), 2);
                        if ($lineas[$i]['saldo_acumulado'] !== null) {
                            $lineas[$i]['saldo_acumulado'] = round((float) $lineas[$i]['saldo_acumulado'] - $baja, 2);
                        }
                    }
                }
                foreach ($movs as $mov) {
                    $abonos += (float) $mov->monto_usd;
                    $esDescuentoDivisas = $this->esMovimientoDescuentoDivisas($mov);
                    $lineas[] = [
                        'antiguedad' => '',
                        'fecha' => $mov->fecha->format('d/m/Y'),
                        'sede' => $sedeDoc,
                        'tipo_doc' => 'PAG',
                        'numero_documento' => (string) ($mov->referencia ?? ''),
                        'factura_padre' => $doc['factura'],
                        'descripcion' => $this->descripcionPagoEstadoCuenta($mov),
                        'descripcion_pago' => $this->descripcionPagoEstadoCuenta($mov),
                        'movimiento_id' => $mov->id,
                        'banco' => trim((string) $mov->banco),
                        'forma_pago' => trim((string) $mov->forma_pago),
                        'concepto_mov' => trim((string) $mov->concepto),
                        'contraparte' => trim((string) $mov->contraparte),
                        'referencia' => trim((string) $mov->referencia),
                        'titular' => trim((string) $mov->titular),
                        'observaciones' => trim((string) $mov->observaciones),
                        'monto_bs' => round((float) $mov->monto_bs, 2),
                        'descuento_divisas' => $esDescuentoDivisas,
                        'cantidad' => null,
                        'precio' => null,
                        'total' => null,
                        'pagado' => round((float) $mov->monto_usd, 2),
                        'total_factura' => null,
                        'saldo_factura' => null,
                        'saldo_acumulado' => $saldoAcumulado,
                        'efecto' => 'resta',
                        'tipo' => 'abono',
                        'a_nombre_de' => $doc['ajena'] ? $doc['nombre'] : null,
                        'intermediario' => null,
                        'grupo' => $doc['ajena'] ? $doc['codigo'] : $codigo,
                        'grupo_nombre' => $doc['nombre'],
                    ];
                }
            }
        }

        $tasaBcv = 0.0;
        try {
            $tasaBcv = (float) app(\App\Services\BcvRateService::class)->getRateForToday();
        } catch (\Throwable) {
            $tasaBcv = 0.0;
        }

        $saldo = round(array_sum($facturasConSaldo), 2);
        $cliente = $detalles->first(fn ($r) => trim((string) $r->codigo_cliente) === $codigo)?->nombre_cliente
            ?? $intermediarios->firstWhere('codigo_intermediario', strtoupper($codigo))?->nombre_intermediario;
        $fechaSyncFmt = \Carbon\Carbon::parse($ultimaFechaSync)->format('d/m/Y');
        $comercial = $this->presentacionComercial($lineas, $fechaSyncFmt, $saldo);
        $comercial['movimientos'] = $this->aplicarConceptosEstadoCuenta($codigo, $comercial['movimientos']);
        $saldo = round((float) $comercial['resumen']['saldo_pendiente'], 2);

        return [
            'ok' => true,
            'codigo_cliente' => $codigo,
            'cliente' => $cliente,
            'rif' => $this->formatoDocumentoCliente($codigo),
            'direccion_cliente' => $this->direccionClienteCobranza($codigo),
            'empresa' => $this->empresaCobranza(),
            'fecha_sync' => $fechaSyncFmt,
            'periodo' => $comercial['periodo'],
            'movimientos' => $comercial['movimientos'],
            'estado_facturas' => $comercial['estado_facturas'],
            'resumen' => $comercial['resumen'],
            'lineas' => $lineas,
            'grupos' => $this->gruposEstadoCuenta($lineas, $codigo, $cliente),
            'por_sede' => $comercial['por_sede'],
            'intermedia_de' => $detallesAjenos->pluck('nombre_cliente')->map(fn ($n) => trim((string) $n))->filter()->unique()->values()->all(),
            'intermediado_por' => $quienLleva->values()->unique()->values()->all(),
            'totales' => [
                'cargos' => round($cargos, 2),
                'abonos' => round($abonos, 2),
                'saldo' => $saldo,
                'saldo_propio' => round($saldo - $saldoIntermediado, 2),
                'saldo_intermediado' => $saldoIntermediado,
                'tasa_bcv' => $tasaBcv,
                'saldo_bs' => $tasaBcv > 1 ? round($saldo * $tasaBcv, 2) : 0,
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function estadoCuentaVacio(string $codigo): array
    {
        return [
            'ok' => true,
            'codigo_cliente' => $codigo,
            'cliente' => null,
            'rif' => $this->formatoDocumentoCliente($codigo),
            'direccion_cliente' => $this->direccionClienteCobranza($codigo),
            'empresa' => $this->empresaCobranza(),
            'fecha_sync' => null,
            'periodo' => ['desde' => null, 'hasta' => null, 'texto' => '—'],
            'movimientos' => [],
            'estado_facturas' => [],
            'resumen' => [
                'total_facturado' => 0,
                'total_abonado' => 0,
                'saldo_pendiente' => 0,
            ],
            'lineas' => [],
            'grupos' => [],
            'por_sede' => [],
            'intermedia_de' => [],
            'intermediado_por' => [],
            'totales' => [
                'cargos' => 0,
                'abonos' => 0,
                'saldo' => 0,
                'saldo_propio' => 0,
                'saldo_intermediado' => 0,
                'saldo_bs' => 0,
                'tasa_bcv' => 0,
            ],
        ];
    }

    /** @return array{razon_social: string, rif: string, direccion: list<string>} */
    private function empresaCobranza(): array
    {
        $clave = (string) config('recibos.cobranza', 'DORAL');
        $emp = (array) config('recibos.empresas.'.$clave, []);

        return [
            'razon_social' => (string) ($emp['razon_social'] ?? config('app.name', 'Empresa')),
            'rif' => (string) ($emp['rif'] ?? ''),
            'direccion' => array_values(array_filter((array) ($emp['direccion'] ?? []))),
        ];
    }

    private function direccionClienteCobranza(string $codigo): string
    {
        if ($codigo === '' || ! \Illuminate\Support\Facades\Schema::hasTable('mayor_clientes') || ! \Illuminate\Support\Facades\Schema::hasColumn('mayor_clientes', 'direccion')) {
            return '';
        }

        return trim((string) \Illuminate\Support\Facades\DB::table('mayor_clientes')->where('documento', $codigo)->value('direccion'));
    }

    private function esMovimientoDescuentoDivisas(\App\Models\CobranzaMovimiento $mov): bool
    {
        $banco = mb_strtoupper(trim((string) $mov->banco), 'UTF-8');
        $forma = strtoupper((string) $mov->forma_pago);
        $texto = mb_strtoupper(trim((string) $mov->referencia.' '.$mov->concepto), 'UTF-8');

        return $banco === \App\Models\CobranzaMovimiento::CUENTA_DESCUENTO_DIVISAS
            || $forma === 'DESCUENTO_DIVISAS'
            || str_contains($texto, 'DESC DIVISAS')
            || str_contains($texto, 'DESCUENTO EN DIVISAS');
    }

    private function descripcionPagoEstadoCuenta(\App\Models\CobranzaMovimiento $mov): string
    {
        if ($this->esMovimientoDescuentoDivisas($mov)) {
            return '';
        }

        $ref = trim((string) ($mov->referencia ?: ''));
        $banco = mb_strtoupper(trim((string) $mov->banco), 'UTF-8');
        $forma = strtoupper((string) $mov->forma_pago);

        if ($forma === 'EFECTIVO' || \App\Models\CobranzaMovimiento::esEfectivo($mov->banco)) {
            return 'EFECTIVO RECIBIDO';
        }
        if ($forma === 'ZELLE' || str_contains($banco, 'ZELLE') || str_contains($banco, 'WELLS')) {
            return trim('ZELLE '.$ref);
        }
        if (str_contains($banco, 'PANAMA') || str_contains($banco, 'PANAMÁ')) {
            return trim('PANAMA'.($ref !== '' ? ' - '.$ref : ''));
        }
        if ($forma === 'BINANCE' || str_contains($banco, 'BINANCE')) {
            return trim('BINANCE'.($ref !== '' ? ' - '.$ref : ''));
        }
        if ($mov->esCruce() || $forma === 'CRUCE') {
            return mb_strtoupper($mov->comoSePago(), 'UTF-8');
        }

        $base = $forma !== '' ? $forma : $banco;

        return trim($base.($ref !== '' ? ' - '.$ref : '')) ?: 'COBRO';
    }

    /** @param  array<string, mixed>  $abono */
    private function esAbonoDescuentoDivisas(array $abono, float $totFac, string $fechaFac): bool
    {
        if (! empty($abono['descuento_divisas'])) {
            return true;
        }

        $texto = mb_strtoupper(trim((string) (($abono['descripcion_pago'] ?? '').' '.($abono['descripcion'] ?? '').' '.($abono['numero_documento'] ?? ''))), 'UTF-8');
        if (str_contains($texto, 'DESC DIVISAS') || str_contains($texto, 'DESCUENTO EN DIVISAS') || preg_match('/(^|\D)25\s*%/', $texto)) {
            return true;
        }

        $monto = round((float) ($abono['pagado'] ?? 0), 2);
        $esperado = $totFac * 0.25;
        $mismoDia = $this->fechaOrdenEstadoCuenta((string) ($abono['fecha'] ?? '')) === $this->fechaOrdenEstadoCuenta($fechaFac);

        return $mismoDia && $totFac > 0 && (abs($monto - $esperado) <= 0.02 || abs($monto - round($esperado, 2)) <= 0.02);
    }

    /** @param  array<string, mixed>  $linea */
    private function textoPagoEstadoCuenta(array $linea): string
    {
        $texto = trim((string) ($linea['descripcion_pago'] ?? ''));
        if ($texto !== '') {
            return mb_strtoupper($texto, 'UTF-8');
        }

        $detalle = mb_strtoupper(trim((string) ($linea['descripcion'] ?? '')), 'UTF-8');
        if (str_contains($detalle, 'EFECTIVO')) {
            return 'EFECTIVO RECIBIDO';
        }

        return 'COBRO';
    }

    private function modoDescuentoEstadoCuenta(): string
    {
        return request()->query('descuento') === 'unitario' ? 'unitario' : 'cantidad';
    }

    /** @param  array<string, mixed>  $data */
    private function etiquetaColumnaDescuento(array $data, string $modo): string
    {
        $pct = $data['resumen']['descuento_pct'] ?? null;
        $base = $modo === 'unitario' ? 'Desc. unit.' : 'Desc. cant.';
        if ($pct) {
            return $base.' -'.rtrim(rtrim(number_format((float) $pct, 2, '.', ''), '0'), '.').'%';
        }

        return $base;
    }

    private function factorDescuentoYaEnFactura(float $sumaRegular, float $totFac): ?float
    {
        if ($sumaRegular <= 0 || $totFac <= 0) {
            return null;
        }

        $ratio = $totFac / $sumaRegular;
        if ($ratio >= 0.995 || $ratio < 0.5) {
            return null;
        }

        $pct = (1 - $ratio) * 100;
        $pctRedondo = (int) round($pct);
        if ($pctRedondo < 5 || $pctRedondo > 50 || abs($pct - $pctRedondo) > 0.2) {
            return null;
        }

        return round(1 - ($pctRedondo / 100), 4);
    }

    /**
     * @param  list<array<string, mixed>>  $productos
     * @return list<array<string, mixed>>
     */
    private function productosConDescuentoDivisas(array $productos, float $totFac, ?float $factor, bool $recortarExtras): array
    {
        if ($factor === null) {
            foreach ($productos as $i => $producto) {
                $productos[$i]['desc_divisas'] = null;
                $productos[$i]['desc_divisas_unitario'] = null;
                $productos[$i]['descuento_pct'] = null;
            }

            return $productos;
        }

        $suma = round(array_sum(array_map(fn ($p) => (float) ($p['total'] ?? 0), $productos)), 2);
        $cuentan = array_fill(0, count($productos), true);
        if ($recortarExtras) {
            $extra = round($suma - $totFac, 2);
            if ($extra > 0.05 && $productos !== []) {
                $orden = array_keys($productos);
                usort($orden, fn ($a, $b) => ((float) ($productos[$a]['total'] ?? 0)) <=> ((float) ($productos[$b]['total'] ?? 0)));
                $sacado = 0.0;
                foreach ($orden as $i) {
                    if ($sacado + 0.009 >= $extra) {
                        break;
                    }
                    $cuentan[$i] = false;
                    $sacado = round($sacado + (float) ($productos[$i]['total'] ?? 0), 2);
                }
                if (abs($sacado - $extra) > 0.05) {
                    $cuentan = array_fill(0, count($productos), true);
                }
            }
        }

        $pct = (int) round((1 - $factor) * 100);
        $ultimo = null;
        $sumaDesc = 0.0;
        foreach ($productos as $i => $producto) {
            $total = round((float) ($producto['total'] ?? 0), 2);
            $cant = (float) ($producto['cantidad'] ?? 0);
            $precio = $producto['precio'] !== null ? (float) $producto['precio'] : ($cant > 0 ? $total / $cant : $total);
            if (empty($cuentan[$i])) {
                $productos[$i]['desc_divisas'] = 0.0;
                $productos[$i]['desc_divisas_unitario'] = 0.0;
                $productos[$i]['descuento_pct'] = $pct;
                continue;
            }
            $linea = round($total * $factor, 2);
            $productos[$i]['desc_divisas'] = $linea;
            $productos[$i]['desc_divisas_unitario'] = round($precio * $factor, 2);
            $productos[$i]['descuento_pct'] = $pct;
            $sumaDesc = round($sumaDesc + $linea, 2);
            $ultimo = $i;
        }

        $objetivo = $recortarExtras ? round($totFac * $factor, 2) : round($totFac, 2);
        if ($ultimo !== null && abs($sumaDesc - $objetivo) > 0.001 && abs($sumaDesc - $objetivo) <= 0.05) {
            $productos[$ultimo]['desc_divisas'] = round((float) $productos[$ultimo]['desc_divisas'] + ($objetivo - $sumaDesc), 2);
        }

        return $productos;
    }

    private function formatoDocumentoCliente(string $codigo): string
    {
        $c = strtoupper(trim($codigo));
        if (preg_match('/^([VEJPGC])[- ]?(\d{6,9})[- ]?(\d)?$/i', $c, $m)) {
            $base = $m[1].'-'.$m[2];

            return isset($m[3]) && $m[3] !== '' ? $base.'-'.$m[3] : $base;
        }

        return $c;
    }

    /**
     * Estado de cuenta para el cliente: precio regular, desc. -25% en la factura,
     * pagos reales y saldo. El descuento en divisas no se lista como abono.
     *
     * @param  list<array<string, mixed>>  $lineas
     * @return array{periodo: array{desde:?string,hasta:?string,texto:string}, movimientos: list<array<string,mixed>>, estado_facturas: list<array<string,mixed>>, resumen: array{total_facturado:float,total_abonado:float,saldo_pendiente:float}, por_sede: list<array{sede:string,saldo:float}>}
     */
    private function presentacionComercial(array $lineas, string $fechaSync, float $saldoPendiente): array
    {
        $movimientos = [];
        $estadoFacturas = [];
        $totalFacturado = 0.0;
        $totalAbonadoMovs = 0.0;
        $fechas = [];
        $porSede = [];
        $huboDescuentoDivisas = false;
        $pctsDescuento = [];

        foreach ($this->agruparLineasEstadoCuenta($lineas) as $bloque) {
            if (($bloque['tipo'] ?? '') === 'abono') {
                continue;
            }

            $items = $bloque['items'] ?? [];
            $abonos = $bloque['abonos'] ?? [];
            $cab = $bloque['cabecera'] ?? ($items[0] ?? ($abonos[0] ?? []));
            $num = $this->numeroDocumentoLimpio((string) ($cab['numero_documento'] ?? $cab['factura_padre'] ?? $bloque['clave'] ?? ''));
            $tipoDoc = strtoupper((string) ($cab['tipo_doc'] ?? 'FAC'));
            if (in_array($tipoDoc, ['PAG', 'ABONO', 'AB'], true)) {
                $tipoDoc = 'FAC';
            }
            $etiquetaFac = $tipoDoc.($num !== '' ? '-'.$num : '');
            $cargoItems = round(array_sum(array_map(fn ($it) => (float) ($it['total'] ?? 0), $items)), 2);
            $totFac = isset($cab['total_factura']) ? round((float) $cab['total_factura'], 2) : $cargoItems;
            $fechaFac = (string) ($cab['fecha'] ?? '');

            $pagosReales = [];
            $descuentoDivisas = 0.0;
            foreach ($abonos as $abono) {
                $monto = round((float) ($abono['pagado'] ?? 0), 2);
                if ($monto <= 0) {
                    continue;
                }
                if ($this->esAbonoDescuentoDivisas($abono, $totFac, $fechaFac)) {
                    $descuentoDivisas = round($descuentoDivisas + $monto, 2);
                    continue;
                }
                $pagosReales[] = $abono;
            }

            $aplicaDesc = $descuentoDivisas > 0.009;
            $sumaRegular = round(array_sum(array_map(fn ($it) => (float) ($it['total'] ?? 0), $items)), 2);
            $factorFactura = $aplicaDesc ? null : $this->factorDescuentoYaEnFactura($sumaRegular > 0 ? $sumaRegular : $cargoItems, $totFac);
            $factorDesc = $aplicaDesc ? 0.75 : $factorFactura;
            $totalCobrar = $aplicaDesc ? round($totFac * 0.75, 2) : $totFac;
            $pagadoReal = round(array_sum(array_map(fn ($a) => (float) ($a['pagado'] ?? 0), $pagosReales)), 2);
            $pendiente = round(max(0, $totalCobrar - $pagadoReal), 2);

            // Si el saldo de la factura ya bajó más que los pagos listados, falta un cobro.
            $saldoSistema = isset($cab['saldo_factura']) ? round((float) $cab['saldo_factura'], 2) : null;
            if (! $aplicaDesc && $saldoSistema !== null && $saldoSistema + 0.009 < $pendiente) {
                $faltante = round($pendiente - $saldoSistema, 2);
                $pagosReales[] = [
                    'fecha' => $fechaFac,
                    'pagado' => $faltante,
                    'descripcion' => 'COBRO',
                    'descripcion_pago' => 'COBRO',
                    'sede' => (string) ($cab['sede'] ?? ''),
                    'numero_documento' => $num,
                    'factura_padre' => $num,
                    'pago_sintetico' => true,
                ];
                $pagadoReal = round($pagadoReal + $faltante, 2);
                $pendiente = $saldoSistema;
            }

            if ($pendiente <= 0.009) {
                continue;
            }

            if ($aplicaDesc) {
                $huboDescuentoDivisas = true;
            }
            if ($factorDesc !== null) {
                $pctsDescuento[(int) round((1 - $factorDesc) * 100)] = true;
            }
            $totalFacturado = round($totalFacturado + $totalCobrar, 2);
            $totalAbonadoMovs = round($totalAbonadoMovs + $pagadoReal, 2);
            $sede = strtoupper(trim((string) ($cab['sede'] ?? '')));
            if ($sede !== '') {
                $porSede[$sede] = round(($porSede[$sede] ?? 0) + $pendiente, 2);
            }

            $productos = $this->productosConDescuentoDivisas($this->productosFacturaEstado($items), $totFac, $factorDesc, $aplicaDesc);
            $movimientos[] = $this->movimientoEstadoCuenta([
                'fecha' => $fechaFac,
                'doc' => $tipoDoc,
                'numero' => $num,
                'descripcion' => '',
                'total' => $cargoItems > 0 ? $cargoItems : $totFac,
                'descuento' => $aplicaDesc ? round($totFac - $totalCobrar, 2) : null,
                'descuento_pct' => $aplicaDesc ? 25 : null,
                'total_factura' => $totalCobrar,
                'pagado' => null,
                'tipo' => 'factura',
                'sede' => (string) ($cab['sede'] ?? ''),
                'factura' => $num,
                'items' => $productos,
            ]);
            foreach ($productos as $pi => $prod) {
                $movimientos[] = $this->movimientoEstadoCuenta([
                    'fecha' => $fechaFac,
                    'doc' => '',
                    'numero' => '',
                    'descripcion' => $prod['descripcion'],
                    'total' => $prod['total'],
                    'desc_divisas' => $prod['desc_divisas'],
                    'desc_divisas_unitario' => $prod['desc_divisas_unitario'] ?? null,
                    'descuento_pct' => $prod['descuento_pct'] ?? null,
                    'total_factura' => null,
                    'pagado' => null,
                    'tipo' => 'producto',
                    'sede' => (string) ($cab['sede'] ?? ''),
                    'factura' => $num,
                    'orden_extra' => sprintf('.0%02d', $pi + 1),
                    'cantidad' => $prod['cantidad'],
                    'precio' => $prod['precio'],
                ]);
            }
            if ($fechaFac !== '') {
                $fechas[] = $this->fechaOrdenEstadoCuenta($fechaFac);
            }

            foreach ($pagosReales as $i => $l) {
                $abono = round((float) ($l['pagado'] ?? 0), 2);
                $infoPago = $this->infoPagoEstadoCuenta($l, $num);
                $movimientos[] = $this->movimientoEstadoCuenta([
                    'fecha' => (string) ($l['fecha'] ?? ''),
                    'doc' => 'PAG',
                    'numero' => '',
                    'descripcion' => $this->textoPagoEstadoCuenta($l),
                    'total_factura' => null,
                    'pagado' => $abono,
                    'tipo' => 'abono',
                    'sede' => (string) ($l['sede'] ?? $sede),
                    'factura' => $num,
                    'orden_extra' => sprintf('.%03d', $i + 1),
                    'concepto_clave' => $infoPago['clave'],
                    'pago_fuente' => $infoPago['fuente'],
                ]);
                if (! empty($l['fecha'])) {
                    $fechas[] = $this->fechaOrdenEstadoCuenta((string) $l['fecha']);
                }
            }

            $estadoFacturas[] = [
                'factura' => $etiquetaFac,
                'total' => $totalCobrar,
                'abonado' => $pagadoReal,
                'pendiente' => $pendiente,
                'sede' => (string) ($cab['sede'] ?? ''),
            ];
        }

        usort($movimientos, function ($a, $b) {
            $fechaA = substr((string) ($a['fecha_orden'] ?? ''), 0, 10);
            $fechaB = substr((string) ($b['fecha_orden'] ?? ''), 0, 10);
            $cmp = strcmp($fechaA, $fechaB);
            if ($cmp !== 0) {
                return $cmp;
            }
            // Misma fecha: primero facturas con sus productos juntos, luego pagos/abonos.
            $grupoA = ($a['tipo'] ?? '') === 'abono' ? 1 : 0;
            $grupoB = ($b['tipo'] ?? '') === 'abono' ? 1 : 0;
            if ($grupoA !== $grupoB) {
                return $grupoA <=> $grupoB;
            }
            if ($grupoA === 0) {
                $cmpFac = strcmp((string) ($a['factura'] ?? $a['numero'] ?? ''), (string) ($b['factura'] ?? $b['numero'] ?? ''));
                if ($cmpFac !== 0) {
                    return $cmpFac;
                }
                $subA = ($a['tipo'] ?? '') === 'factura' ? 0 : 1;
                $subB = ($b['tipo'] ?? '') === 'factura' ? 0 : 1;
                if ($subA !== $subB) {
                    return $subA <=> $subB;
                }
            }

            $cmpOrden = strcmp((string) ($a['fecha_orden'] ?? ''), (string) ($b['fecha_orden'] ?? ''));
            if ($cmpOrden !== 0) {
                return $cmpOrden;
            }

            return strcmp((string) ($a['factura'] ?? $a['numero'] ?? ''), (string) ($b['factura'] ?? $b['numero'] ?? ''));
        });

        // Saldo acumulado cronológico: FAC suma, PAG resta (productos no mueven saldo).
        $saldoRun = 0.0;
        foreach ($movimientos as $i => $mov) {
            $tipo = $mov['tipo'] ?? '';
            if ($tipo === 'factura') {
                $saldoRun = round($saldoRun + (float) ($mov['total_factura'] ?? 0), 2);
                $movimientos[$i]['saldo_acumulado'] = $saldoRun;
            } elseif ($tipo === 'abono') {
                $saldoRun = round($saldoRun - (float) ($mov['pagado'] ?? 0), 2);
                $movimientos[$i]['saldo_acumulado'] = $saldoRun;
            } else {
                // Producto: no mueve el saldo acumulado (ya contó la FAC).
                $movimientos[$i]['saldo_acumulado'] = null;
            }
            unset($movimientos[$i]['fecha_orden'], $movimientos[$i]['orden_extra']);
        }

        $fechas = array_values(array_filter($fechas));
        sort($fechas);
        $desde = $fechas[0] ?? null;
        $hasta = $fechas !== [] ? $fechas[count($fechas) - 1] : null;
        if ($fechaSync !== '') {
            $hastaSync = $this->fechaOrdenEstadoCuenta($fechaSync);
            if ($hastaSync !== '' && ($hasta === null || $hastaSync > $hasta)) {
                $hasta = $hastaSync;
            }
        }
        $fmt = fn (?string $iso) => $iso ? \Carbon\Carbon::createFromFormat('Y-m-d', substr($iso, 0, 10))->format('d/m/Y') : null;
        $desdeTxt = $fmt($desde);
        $hastaTxt = $fmt($hasta) ?: $fechaSync;
        $periodoTexto = ($desdeTxt && $hastaTxt)
            ? $desdeTxt.' al '.$hastaTxt
            : ($hastaTxt ?: '—');

        $saldoCalculado = round(array_sum($porSede), 2);

        return [
            'periodo' => [
                'desde' => $desdeTxt,
                'hasta' => $hastaTxt,
                'texto' => $periodoTexto,
            ],
            'movimientos' => $movimientos,
            'estado_facturas' => $estadoFacturas,
            'por_sede' => collect($porSede)->map(fn ($saldo, $sede) => ['sede' => $sede, 'saldo' => $saldo])->values()->all(),
            'resumen' => [
                'total_facturado' => $totalFacturado,
                'total_abonado' => $totalAbonadoMovs,
                'saldo_pendiente' => $saldoCalculado,
                'descuento_divisas' => $huboDescuentoDivisas,
                'descuento_pct' => count($pctsDescuento) === 1 ? array_key_first($pctsDescuento) : null,
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $datos
     * @return array<string, mixed>
     */
    private function movimientoEstadoCuenta(array $datos): array
    {
        $extra = (string) ($datos['orden_extra'] ?? '');

        return [
            'fecha' => $datos['fecha'],
            'fecha_orden' => $this->fechaOrdenEstadoCuenta((string) $datos['fecha']).$extra,
            'doc' => strtoupper((string) ($datos['doc'] ?? '')),
            'numero' => $datos['numero'] ?? '',
            'descripcion' => $datos['descripcion'] ?? '',
            'cantidad' => $datos['cantidad'] ?? null,
            'precio' => $datos['precio'] ?? null,
            'total' => $datos['total'] ?? null,
            'descuento' => $datos['descuento'] ?? null,
            'descuento_pct' => $datos['descuento_pct'] ?? null,
            'desc_divisas' => $datos['desc_divisas'] ?? null,
            'desc_divisas_unitario' => $datos['desc_divisas_unitario'] ?? null,
            'descuento_pct' => $datos['descuento_pct'] ?? null,
            'total_factura' => $datos['total_factura'] ?? null,
            'pagado' => $datos['pagado'] ?? null,
            'saldo_acumulado' => null,
            'tipo' => $datos['tipo'],
            'sede' => $datos['sede'] ?? '',
            'factura' => $datos['factura'] ?? '',
            'items' => $datos['items'] ?? [],
            'concepto_clave' => $datos['concepto_clave'] ?? null,
            'pago_fuente' => $datos['pago_fuente'] ?? null,
        ];
    }

    /** @param  array<string, mixed>  $linea */
    private function infoPagoEstadoCuenta(array $linea, string $factura): array
    {
        $monto = number_format((float) ($linea['pagado'] ?? 0), 2, '.', '');
        $fecha = (string) ($linea['fecha'] ?? '');
        $sede = strtoupper(trim((string) ($linea['sede'] ?? '')));
        $recibo = trim((string) ($linea['numero_documento'] ?? ''));
        $fac = trim((string) ($linea['factura_padre'] ?? $factura));

        if (! empty($linea['movimiento_id'])) {
            $partes = array_values(array_filter([
                'Caja',
                trim((string) ($linea['banco'] ?? '')),
                trim((string) ($linea['forma_pago'] ?? '')),
                trim((string) ($linea['titular'] ?? '')) !== '' ? 'titular '.trim((string) $linea['titular']) : '',
                trim((string) ($linea['concepto_mov'] ?? '')) !== '' ? 'concepto '.trim((string) $linea['concepto_mov']) : '',
                trim((string) ($linea['contraparte'] ?? '')) !== '' ? 'de '.trim((string) $linea['contraparte']) : '',
                trim((string) ($linea['referencia'] ?? '')) !== '' ? 'ref. '.trim((string) $linea['referencia']) : '',
                trim((string) ($linea['observaciones'] ?? '')) !== '' ? trim((string) $linea['observaciones']) : '',
                ((float) ($linea['monto_bs'] ?? 0)) > 0 ? 'Bs '.number_format((float) $linea['monto_bs'], 2, ',', '.') : '',
                $fac !== '' ? 'FAC '.$fac : '',
                '$'.$monto,
            ], fn ($parte) => $parte !== ''));

            return [
                'clave' => 'web:'.$linea['movimiento_id'],
                'fuente' => implode(' · ', $partes),
            ];
        }

        if (! empty($linea['pago_sintetico'])) {
            return [
                'clave' => 'saldo:'.$fac.':'.$fecha.':'.$monto,
                'fuente' => 'El saldo de la factura '.$fac.' bajó $'.$monto.' y Profit no trajo el renglón del pago.',
            ];
        }

        $detalle = trim((string) ($linea['detalle_origen'] ?? ''));
        $referencia = trim((string) ($linea['referencia'] ?? ''));
        $estacion = trim((string) ($linea['estacion'] ?? ''));
        $partes = array_values(array_filter([
            'Profit',
            $recibo !== '' ? 'recibo '.$recibo : '',
            $referencia !== '' ? $referencia : ($fac !== '' ? 'Aplica a FAC '.$fac : ''),
            $detalle !== '' ? 'detalle '.$detalle : '',
            $estacion !== '' ? 'estación '.$estacion : '',
            $sede !== '' ? $sede : '',
            '$'.$monto,
            'sin forma de pago, banco ni referencia bancaria',
        ], fn ($parte) => $parte !== ''));

        return [
            'clave' => 'profit:'.$sede.':'.$fac.':'.$recibo.':'.$fecha.':'.$monto,
            'fuente' => implode(' · ', $partes),
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $movimientos
     * @return list<array<string, mixed>>
     */
    private function aplicarConceptosEstadoCuenta(string $codigo, array $movimientos): array
    {
        if ($movimientos === [] || ! \Illuminate\Support\Facades\Schema::hasTable('cobranza_conceptos_estado_cuenta')) {
            return $movimientos;
        }

        $guardados = \Illuminate\Support\Facades\DB::table('cobranza_conceptos_estado_cuenta')
            ->where('codigo_cliente', $codigo)
            ->pluck('concepto', 'clave');

        foreach ($movimientos as $i => $mov) {
            $clave = (string) ($mov['concepto_clave'] ?? '');
            if (($mov['tipo'] ?? '') !== 'abono' || $clave === '' || ! $guardados->has($clave)) {
                continue;
            }
            $movimientos[$i]['descripcion'] = (string) $guardados->get($clave);
        }

        return $movimientos;
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @return list<array{descripcion:string,cantidad:?float,precio:?float,total:?float,etiqueta:string}>
     */
    private function productosFacturaEstado(array $items): array
    {
        $out = [];
        $vistos = [];
        foreach ($items as $it) {
            $nombre = trim((string) ($it['descripcion'] ?? ''));
            if ($nombre === '' || in_array(mb_strtolower($nombre), ['artículo', 'articulo', 'factura', 'productos'], true)) {
                continue;
            }
            $cant = isset($it['cantidad']) ? (float) $it['cantidad'] : null;
            $precio = isset($it['precio']) ? (float) $it['precio'] : null;
            $total = isset($it['total']) ? round((float) $it['total'], 2) : null;
            $clave = mb_strtolower($nombre).'|'.$cant.'|'.$precio.'|'.$total;
            if (isset($vistos[$clave])) {
                continue;
            }
            $vistos[$clave] = true;
            $etiqueta = $nombre;
            if ($cant !== null && abs($cant - 1) >= 0.001) {
                $cantTxt = fmod($cant, 1.0) < 0.001 ? (string) (int) $cant : rtrim(rtrim(number_format($cant, 2, '.', ''), '0'), '.');
                $etiqueta = $cantTxt.' × '.$nombre;
            }
            $out[] = [
                'descripcion' => $nombre,
                'cantidad' => $cant,
                'precio' => $precio,
                'total' => $total,
                'etiqueta' => $etiqueta,
            ];
        }

        return $out;
    }

    /** @param  list<array<string, mixed>>  $items */
    private function descripcionFacturaEstado(array $items, array $cab): string
    {
        $n = count($this->productosFacturaEstado($items));
        if ($n > 1) {
            return 'Productos ('.$n.')';
        }
        if ($n === 1) {
            return 'Factura';
        }
        $d = trim((string) ($cab['descripcion'] ?? ''));

        return $d !== '' && ! in_array(mb_strtolower($d), ['artículo', 'articulo', 'factura'], true)
            ? $d
            : 'Factura';
    }

    private function numeroDocumentoLimpio(string $numero): string
    {
        $numero = trim($numero);
        if ($numero === '') {
            return '';
        }
        if (preg_match('/^(?:FAC|AB|PAG|N[CG]|DEV)[- ]?(.+)$/i', $numero, $m)) {
            return trim($m[1]);
        }

        return $numero;
    }

    private function etiquetaDocumentoEstado(string $tipo, string $numero): string
    {
        $tipo = strtoupper(trim($tipo));
        $numero = $this->numeroDocumentoLimpio($numero);
        if ($numero === '') {
            return $tipo;
        }

        return $tipo.'-'.$numero;
    }

    private function fechaOrdenEstadoCuenta(string $fecha): string
    {
        $fecha = trim($fecha);
        if ($fecha === '') {
            return '';
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}/', $fecha)) {
            return substr($fecha, 0, 10);
        }
        try {
            return \Carbon\Carbon::createFromFormat('d/m/Y', $fecha)->format('Y-m-d');
        } catch (\Throwable) {
            try {
                return \Carbon\Carbon::parse($fecha)->format('Y-m-d');
            } catch (\Throwable) {
                return '';
            }
        }
    }

    public function estadoCuenta($numero_documento)
    {
        $numero = trim((string) $numero_documento);
        if ($numero === '') {
            return response()->json([
                'ok' => false,
                'message' => 'No hay número de documento para esta factura.',
                'lineas' => [],
            ], 422);
        }

        $scope = function ($query) use ($numero) {
            $query->where('numero_documento', $numero)
                ->orWhere('factura_padre', $numero)
                ->orWhere('id_documento', $numero);
        };

        $ultimaFechaSync = \App\Models\HistorialCobranza::query()
            ->where($scope)
            ->max('fecha_registro');

        if (! $ultimaFechaSync) {
            return response()->json([
                'ok' => true,
                'numero_documento' => $numero,
                'lineas' => [],
                'totales' => [
                    'articulos' => 0,
                    'abonos' => 0,
                    'saldo' => 0,
                ],
            ]);
        }

        $detalles = \App\Models\HistorialCobranza::query()
            ->where($scope)
            ->where('fecha_registro', $ultimaFechaSync)
            ->orderBy('fecha_emision')
            ->orderBy('tipo_fila')
            ->orderBy('id')
            ->get();
        $detalles = app(CobranzaHeaderHydrator::class)->anexar($detalles, $ultimaFechaSync);

        $cabecera = $detalles->first(function ($row) use ($numero) {
            return (string) $row->numero_documento === $numero
                && ((float) $row->saldo_pendiente > 0 || (float) $row->total_factura > 0 || (float) $row->monto_neto > 0);
        }) ?? $detalles->first(function ($row) {
            return (float) $row->saldo_pendiente > 0 || (float) $row->total_factura > 0;
        });

        $saldoReal = round((float) ($cabecera->saldo_pendiente ?? $cabecera->saldo ?? 0), 2);
        $totalFacturaReal = round((float) ($cabecera->total_factura ?? $cabecera->monto_neto ?? 0), 2);

        $lineas = [];
        $sumaArticulos = 0.0;
        $sumaAbonos = 0.0;

        foreach ($detalles as $row) {
            $tipoFila = (int) $row->tipo_fila;
            $esAbono = $tipoFila === 2 || strtoupper((string) $row->tipo_documento) === 'ABONO';
            $cargo = $esAbono ? 0.0 : round((float) ($row->total_renglon ?? 0), 2);
            $abono = $esAbono ? round((float) ($row->total_abono ?? $row->total_renglon ?? 0), 2) : 0.0;
            $detalle = trim((string) ($row->detalle ?? ''));

            if ($cargo <= 0 && $abono <= 0 && $detalle === '') {
                continue;
            }

            if ($esAbono && $abono <= 0) {
                continue;
            }

            if (! $esAbono && $cargo <= 0) {
                continue;
            }

            if ($esAbono) {
                $sumaAbonos += $abono;
            } else {
                $sumaArticulos += $cargo;
            }

            $fecha = $row->fecha_emision
                ? \Carbon\Carbon::parse($row->fecha_emision)->format('d/m/Y')
                : '';

            if ($esAbono && $detalle !== '' && abs($abono) > 0.009) {
                if (preg_match('/\$\s*[\d.,]+/', $detalle, $match)) {
                    $textoMonto = preg_replace('/[^\d,.\-]/', '', $match[0]);
                    $textoMonto = str_replace('.', '', $textoMonto);
                    $textoMonto = str_replace(',', '.', $textoMonto);
                    $montoEnTexto = (float) $textoMonto;
                    if ($montoEnTexto > 0 && abs($montoEnTexto - $abono) > 0.05) {
                        $detalle .= ' · aplicado a esta factura $ ' . number_format($abono, 2, ',', '.');
                    }
                }
            }

            $lineas[] = [
                'fecha' => $fecha,
                'fecha_iso' => $row->fecha_emision ? \Carbon\Carbon::parse($row->fecha_emision)->toDateString() : null,
                'detalle' => $detalle !== '' ? $detalle : ($esAbono ? 'Pago / Abono' : 'Artículo / Cargo'),
                'cargo' => $cargo,
                'abono' => $abono,
                'tipo' => $esAbono ? 'abono' : 'cargo',
            ];
        }

        $abonoInicial = 0.0;
        $cargosAdicionales = 0.0;
        $abonosNoDetallados = 0.0;

        if ($totalFacturaReal > 0) {
            $diffArticulos = round($sumaArticulos - $totalFacturaReal, 2);
            if ($diffArticulos > 0.05) {
                $abonoInicial = $diffArticulos;
                $sumaAbonos += $abonoInicial;
                $lineas[] = [
                    'fecha' => $cabecera && $cabecera->fecha_emision
                        ? \Carbon\Carbon::parse($cabecera->fecha_emision)->format('d/m/Y')
                        : '',
                    'fecha_iso' => $cabecera && $cabecera->fecha_emision
                        ? \Carbon\Carbon::parse($cabecera->fecha_emision)->toDateString()
                        : null,
                    'detalle' => 'Abono inicial (pago en caja al facturar)',
                    'cargo' => 0,
                    'abono' => $abonoInicial,
                    'tipo' => 'ajuste',
                ];
            } elseif ($diffArticulos < -0.05) {
                $cargosAdicionales = abs($diffArticulos);
                $sumaArticulos += $cargosAdicionales;
                $lineas[] = [
                    'fecha' => $cabecera && $cabecera->fecha_emision
                        ? \Carbon\Carbon::parse($cabecera->fecha_emision)->format('d/m/Y')
                        : '',
                    'fecha_iso' => $cabecera && $cabecera->fecha_emision
                        ? \Carbon\Carbon::parse($cabecera->fecha_emision)->toDateString()
                        : null,
                    'detalle' => 'Cargos adicionales (intereses / impuestos)',
                    'cargo' => $cargosAdicionales,
                    'abono' => 0,
                    'tipo' => 'ajuste',
                ];
            }

            $pagosTotales = round($totalFacturaReal - $saldoReal, 2);
            $faltanteAbonos = round($pagosTotales - $sumaAbonos, 2);
            if ($faltanteAbonos > 0.05) {
                $abonosNoDetallados = $faltanteAbonos;
                $sumaAbonos += $abonosNoDetallados;
                $lineas[] = [
                    'fecha' => '',
                    'fecha_iso' => null,
                    'detalle' => 'Pagos / abonos no detallados',
                    'cargo' => 0,
                    'abono' => $abonosNoDetallados,
                    'tipo' => 'ajuste',
                ];
            }
        }

        usort($lineas, function ($a, $b) {
            $fa = $a['fecha_iso'] ?? '9999-12-31';
            $fb = $b['fecha_iso'] ?? '9999-12-31';
            if ($fa !== $fb) {
                return strcmp($fa, $fb);
            }

            $orden = ['cargo' => 0, 'abono' => 1, 'ajuste' => 2];

            return ($orden[$a['tipo']] ?? 9) <=> ($orden[$b['tipo']] ?? 9);
        });

        $saldoCalculado = round($sumaArticulos - $sumaAbonos, 2);
        if ($cabecera === null) {
            $saldoReal = $saldoCalculado;
        }

        return response()->json([
            'ok' => true,
            'numero_documento' => $numero,
            'cliente' => $cabecera->nombre_cliente ?? null,
            'lineas' => $lineas,
            'totales' => [
                'articulos' => round($sumaArticulos, 2),
                'abonos' => round($sumaAbonos, 2),
                'saldo' => $saldoReal,
                'saldo_calculado' => $saldoCalculado,
                'total_factura' => $totalFacturaReal,
            ],
        ]);
    }

    private function formatoAntiguedad(int $dias): string
    {
        $dias = max(0, $dias);
        $anios = intdiv($dias, 365);
        $resto = $dias % 365;
        $meses = intdiv($resto, 30);
        $diasRestantes = $resto % 30;

        return $anios.'AÑOS;'.$meses.'MESES;'.$diasRestantes.'DIAS';
    }

    private function claveDocumento(?string $valor): string
    {
        return trim((string) $valor);
    }

    /**
     * Estado de cuenta por bloques: primero las facturas propias y luego las de cada cliente que la persona
     * intermedia. Cada bloque lleva su saldo acumulado y sus totales.
     *
     * @param  list<array<string, mixed>>  $lineas
     * @return list<array{codigo: string, titulo: string, propio: bool, lineas: list<array<string, mixed>>, totales: array{cargos: float, abonos: float, saldo: float}}>
     */
    private function gruposEstadoCuenta(array $lineas, string $codigo, ?string $cliente): array
    {
        $grupos = [];
        foreach ($lineas as $linea) {
            $clave = (string) ($linea['grupo'] ?? $codigo);
            $grupos[$clave] ??= [
                'codigo' => $clave,
                'titulo' => $clave === $codigo ? ($cliente ?: $codigo) : (string) ($linea['grupo_nombre'] ?: $clave),
                'propio' => $clave === $codigo,
                'lineas' => [],
                'totales' => ['cargos' => 0.0, 'abonos' => 0.0, 'saldo' => 0.0],
            ];
            $g = &$grupos[$clave];
            if ($linea['total_factura'] !== null) {
                $g['totales']['saldo'] = round($g['totales']['saldo'] + (float) $linea['saldo_factura'], 2);
            }
            $g['totales']['cargos'] = round($g['totales']['cargos'] + (float) ($linea['total'] ?? 0), 2);
            // Solo filas PAG: el "pagado" de la cabecera FAC es informativo (tot − saldo) y no se suma otra vez.
            if (($linea['tipo'] ?? '') === 'abono') {
                $g['totales']['abonos'] = round($g['totales']['abonos'] + (float) ($linea['pagado'] ?? 0), 2);
            }
            if ($linea['saldo_acumulado'] !== null) {
                $linea['saldo_acumulado'] = $g['totales']['saldo'];
            }
            $g['lineas'][] = $linea;
            unset($g);
        }

        return collect($grupos)
            ->sortBy(fn ($g) => [$g['propio'] ? 0 : 1, $g['titulo']])
            ->values()
            ->all();
    }

    /** Filtros de la tabla de clientes (sede, búsqueda, fechas de emisión y estatus). */
    private function aplicarFiltrosLista($query, Request $request): void
    {
        if ($sede = trim((string) $request->input('filtro_sede', ''))) {
            $query->where('historial_cobranzas.sede_nombre', $sede);
        }
        if ($buscar = trim((string) $request->input('buscar_cliente', ''))) {
            $like = '%'.mb_strtolower($buscar, 'UTF-8').'%';
            // Cédula o código sin guiones, puntos ni espacios: "V-4.521.771" encuentra "V4521771".
            $codigo = preg_replace('/[^A-Z0-9]/', '', mb_strtoupper($buscar, 'UTF-8'));
            $codigoSql = fn (string $col) => "UPPER(REPLACE(REPLACE(REPLACE(COALESCE({$col}, ''), '-', ''), '.', ''), ' ', ''))";
            $query->where(function ($q) use ($like, $codigo, $buscar, $codigoSql) {
                $q->whereRaw('LOWER(historial_cobranzas.nombre_cliente) LIKE ?', [$like]);
                if ($codigo !== '') {
                    $q->orWhereRaw($codigoSql('historial_cobranzas.codigo_cliente').' LIKE ?', ['%'.$codigo.'%']);
                }
                $q->orWhere('historial_cobranzas.numero_documento', $buscar);
                // Buscar al intermediario también trae las facturas que lleva de otras personas.
                if (\Illuminate\Support\Facades\Schema::connection('pgsql')->hasTable('cobranza_intermediarios')) {
                    $q->orWhereExists(fn ($e) => $e->selectRaw('1')
                        ->from('cobranza_intermediarios as ci')
                        ->whereRaw('ci.id_documento IN (historial_cobranzas.numero_documento, historial_cobranzas.id_documento, historial_cobranzas.factura_padre)')
                        ->where(function ($w) use ($like, $codigo, $codigoSql) {
                            $w->whereRaw('LOWER(ci.nombre_intermediario) LIKE ?', [$like]);
                            if ($codigo !== '') {
                                $w->orWhereRaw($codigoSql('ci.codigo_intermediario').' LIKE ?', ['%'.$codigo.'%']);
                            }
                        }));
                }
            });
        }
        if ($desde = $request->input('fecha_desde')) {
            $query->whereDate('historial_cobranzas.fecha_emision', '>=', $desde);
        }
        if ($hasta = $request->input('fecha_hasta')) {
            $query->whereDate('historial_cobranzas.fecha_emision', '<=', $hasta);
        }
        if ($estatus = trim((string) $request->input('filtro_estatus', ''))) {
            $estatus = strtoupper($estatus);
            $tieneApartados = \Illuminate\Support\Facades\Schema::connection('pgsql')->hasTable('cobranza_apartados');
            $tieneVentasMayor = \Illuminate\Support\Facades\Schema::connection('pgsql')->hasTable('cobranza_ventas_mayor');
            if ($estatus === 'APARTADO') {
                if ($tieneApartados) {
                    $query->whereExists(function ($q) {
                        $q->select(\Illuminate\Support\Facades\DB::raw(1))
                            ->from('cobranza_apartados as a')
                            ->where(function ($w) {
                                $w->whereColumn('a.id_documento', 'historial_cobranzas.numero_documento')
                                    ->orWhereColumn('a.id_documento', 'historial_cobranzas.id_documento')
                                    ->orWhereColumn('a.id_documento', 'historial_cobranzas.factura_padre');
                            });
                    });
                } else {
                    $query->where('historial_cobranzas.estatus', 'APARTADO');
                }
            } elseif ($estatus === 'VENTAS AL MAYOR') {
                if ($tieneVentasMayor) {
                    $query->whereExists(function ($q) {
                        $q->select(\Illuminate\Support\Facades\DB::raw(1))
                            ->from('cobranza_ventas_mayor as vm')
                            ->where(function ($w) {
                                $w->whereColumn('vm.id_documento', 'historial_cobranzas.numero_documento')
                                    ->orWhereColumn('vm.id_documento', 'historial_cobranzas.id_documento')
                                    ->orWhereColumn('vm.id_documento', 'historial_cobranzas.factura_padre');
                            });
                    });
                } else {
                    $query->where('historial_cobranzas.estatus', 'VENTAS AL MAYOR');
                }
            } else {
                $query->where('historial_cobranzas.estatus', $estatus);
                if ($tieneApartados) {
                    $query->whereNotExists(function ($q) {
                        $q->select(\Illuminate\Support\Facades\DB::raw(1))
                            ->from('cobranza_apartados as a')
                            ->where(function ($w) {
                                $w->whereColumn('a.id_documento', 'historial_cobranzas.numero_documento')
                                    ->orWhereColumn('a.id_documento', 'historial_cobranzas.id_documento')
                                    ->orWhereColumn('a.id_documento', 'historial_cobranzas.factura_padre');
                            });
                    });
                }
                if ($tieneVentasMayor) {
                    $query->whereNotExists(function ($q) {
                        $q->select(\Illuminate\Support\Facades\DB::raw(1))
                            ->from('cobranza_ventas_mayor as vm')
                            ->where(function ($w) {
                                $w->whereColumn('vm.id_documento', 'historial_cobranzas.numero_documento')
                                    ->orWhereColumn('vm.id_documento', 'historial_cobranzas.id_documento')
                                    ->orWhereColumn('vm.id_documento', 'historial_cobranzas.factura_padre');
                            });
                    });
                }
            }
        }
    }

    /** @return list<string> filtros aplicados, para mostrarlos en los reportes */
    private function etiquetasFiltros(Request $request): array
    {
        return array_values(array_filter([
            $request->filled('filtro_sede') ? 'Sede: '.$request->input('filtro_sede') : null,
            $request->filled('buscar_cliente') ? 'Búsqueda: '.$request->input('buscar_cliente') : null,
            $request->filled('fecha_desde') ? 'Desde: '.\Carbon\Carbon::parse($request->input('fecha_desde'))->format('d/m/Y') : null,
            $request->filled('fecha_hasta') ? 'Hasta: '.\Carbon\Carbon::parse($request->input('fecha_hasta'))->format('d/m/Y') : null,
            $request->filled('filtro_estatus') ? 'Estatus: '.strtoupper((string) $request->input('filtro_estatus')) : null,
        ]));
    }

    private function fechasComparativaSemanal(): array
    {
        $fechas = [];
        if (\Illuminate\Support\Facades\Schema::hasTable('cobranza_resumenes') &&
            \Illuminate\Support\Facades\Schema::hasColumn('cobranza_resumenes', 'fecha_registro')) {
            $fechas = \Illuminate\Support\Facades\DB::connection('pgsql')
                ->table('cobranza_resumenes')
                ->select('fecha_registro')
                ->whereNotNull('fecha_registro')
                ->distinct()
                ->orderByDesc('fecha_registro')
                ->limit(4)
                ->pluck('fecha_registro')
                ->map(fn ($f) => \Carbon\Carbon::parse($f)->toDateString())
                ->unique()
                ->values()
                ->all();
        }

        if (count($fechas) < 2) {
            $fechas = \App\Models\HistorialCobranza::query()
                ->select('fecha_registro')
                ->whereRaw('EXTRACT(DOW FROM fecha_registro::date) = 1')
                ->distinct()
                ->orderByDesc('fecha_registro')
                ->limit(4)
                ->pluck('fecha_registro')
                ->map(fn ($f) => \Carbon\Carbon::parse($f)->toDateString())
                ->unique()
                ->values()
                ->all();
        }

        sort($fechas);

        return $fechas;
    }

    private function resolverMostrarClientes(Request $request): string
    {
        $user = auth()->user();
        $permitido = $user?->alcanceCobranzaClientes() ?? \App\Models\User::COBRANZA_CLIENTES_TODOS;
        $solicitado = strtolower(trim((string) $request->input('mostrar_clientes', $permitido)));

        if (! array_key_exists($solicitado, \App\Models\User::COBRANZA_CLIENTES_OPCIONES)) {
            $solicitado = $permitido;
        }

        if ($permitido !== \App\Models\User::COBRANZA_CLIENTES_TODOS) {
            return $permitido;
        }

        return $solicitado;
    }

    private function snapshotCobranza(
        $dia,
        CobranzaHeaderHydrator $encabezados,
        array $personalCodes,
        string $mostrarClientes = 'todos'
    ) {
        $fechaStr = \Carbon\Carbon::parse($dia)->toDateString();
        $snap = \App\Models\HistorialCobranza::query()
            ->whereRaw('fecha_registro::date = ?', [$fechaStr])
            ->max('fecha_registro');

        if (! $snap) {
            return collect();
        }

        $query = \App\Models\HistorialCobranza::cuentasOperativas()->where('fecha_registro', $snap);
        $this->excludePagadasManualmente($query);
        if ($mostrarClientes === 'regulares') {
            $query->whereNotIn('codigo_cliente', $personalCodes);
        } elseif ($mostrarClientes === 'personales') {
            $query->whereIn('codigo_cliente', $personalCodes);
        }

        $rows = $encabezados->anexar($query->get(), $snap);
        $this->aplicarApartados($rows);

        return $rows;
    }

    /** Abonos registrados en el flujo de caja de Cobranza: bajan el saldo que trae Profit. */
    private function abonosWeb(): \App\Services\Cobranza\CobranzaFacturaService
    {
        return app(\App\Services\Cobranza\CobranzaFacturaService::class);
    }

    private function excludePagadasManualmente($query)
    {
        return $query->whereNotExists(function ($q) {
            $q->select(\Illuminate\Support\Facades\DB::raw(1))
                ->from('cobranzas_pagadas_manualmente as p')
                ->where(function ($w) {
                    $w->whereColumn('p.id_documento', 'historial_cobranzas.numero_documento')
                        ->orWhereColumn('p.id_documento', 'historial_cobranzas.id_documento')
                        ->orWhereColumn('p.id_documento', 'historial_cobranzas.factura_padre');
                });
        });
    }

    /**
     * Aplica marcas manuales de apartado y ventas al mayor sobre la colección.
     * Usa numero_documento, id_documento o factura_padre como clave.
     */
    private function aplicarApartados($filas): void
    {
        $lista = collect($filas);
        if ($lista->isEmpty()) {
            return;
        }

        $tieneApartados = \Illuminate\Support\Facades\Schema::connection('pgsql')->hasTable('cobranza_apartados');
        $tieneVentasMayor = \Illuminate\Support\Facades\Schema::connection('pgsql')->hasTable('cobranza_ventas_mayor');

        $clavesApartado = $tieneApartados
            ? \Illuminate\Support\Facades\DB::connection('pgsql')
                ->table('cobranza_apartados')
                ->pluck('id_documento')
                ->map(fn ($v) => $this->claveDocumento((string) $v))
                ->filter()
                ->flip()
            : collect();

        $clavesMayor = $tieneVentasMayor
            ? \Illuminate\Support\Facades\DB::connection('pgsql')
                ->table('cobranza_ventas_mayor')
                ->pluck('id_documento')
                ->map(fn ($v) => $this->claveDocumento((string) $v))
                ->filter()
                ->flip()
            : collect();

        foreach ($lista as $fila) {
            $candidatos = [
                $this->claveDocumento((string) ($fila->numero_documento ?? '')),
                $this->claveDocumento((string) ($fila->id_documento ?? '')),
                $this->claveDocumento((string) ($fila->factura_padre ?? '')),
            ];
            $marcadoApartado = false;
            $marcadoMayor = false;
            foreach ($candidatos as $clave) {
                if ($clave === '') {
                    continue;
                }
                if ($clavesApartado->has($clave)) {
                    $marcadoApartado = true;
                }
                if ($clavesMayor->has($clave)) {
                    $marcadoMayor = true;
                }
            }
            $fila->es_apartado = $marcadoApartado;
            $fila->es_ventas_mayor = ! $marcadoApartado && $marcadoMayor;
            if ($marcadoApartado) {
                $fila->estatus = 'APARTADO';
            } elseif ($marcadoMayor) {
                $fila->estatus = 'VENTAS AL MAYOR';
            }
        }
    }

    private function anexarTelefonos($filas): void
    {
        $lista = collect($filas);
        if ($lista->isEmpty() || ! \Illuminate\Support\Facades\Schema::hasTable('clientes_directorio')) {
            return;
        }

        $codigos = $lista->map(function ($fila) {
            return trim((string) ($fila->codigo_cliente ?? $fila->codigo ?? ''));
        })->filter()->unique()->values();
        if ($codigos->isEmpty()) {
            return;
        }

        $porSede = [];
        $porCodigo = [];
        $telefonos = \Illuminate\Support\Facades\DB::table('clientes_directorio')
            ->whereIn('codigo', $codigos->all())
            ->get(['sede_nombre', 'codigo', 'telefono_celular']);
        foreach ($telefonos as $tel) {
            $numero = trim((string) $tel->telefono_celular);
            if ($numero === '') {
                continue;
            }
            $porSede[$tel->sede_nombre.'|'.$tel->codigo] = $numero;
            $porCodigo[$tel->codigo][$numero] = $numero;
        }

        foreach ($lista as $fila) {
            $codigo = trim((string) ($fila->codigo_cliente ?? $fila->codigo ?? ''));
            $sede = trim((string) ($fila->sede_nombre ?? $fila->sede ?? ''));
            if ($sede !== '' && isset($porSede[$sede.'|'.$codigo])) {
                $fila->telefono_celular = $porSede[$sede.'|'.$codigo];
            } elseif (isset($porCodigo[$codigo])) {
                $fila->telefono_celular = implode(' / ', $porCodigo[$codigo]);
            } else {
                $fila->telefono_celular = null;
            }
        }
    }

    private function joinNotas($query)
    {
        return $query->leftJoin('cobranza_notas', function ($join) {
            $join->whereRaw(
                'cobranza_notas.id_documento IN (historial_cobranzas.numero_documento, historial_cobranzas.id_documento, historial_cobranzas.factura_padre)'
            );
        });
    }

    private function joinAlertasPago($query)
    {
        return $query->leftJoin('cobranza_alertas_pago', function ($join) {
            $join->whereRaw(
                'cobranza_alertas_pago.id_documento IN (historial_cobranzas.numero_documento, historial_cobranzas.id_documento, historial_cobranzas.factura_padre)'
            );
        });
    }
}
