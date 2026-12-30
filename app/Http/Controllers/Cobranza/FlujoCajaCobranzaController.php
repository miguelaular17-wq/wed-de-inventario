<?php

namespace App\Http\Controllers\Cobranza;

use App\Http\Controllers\Controller;
use App\Models\CobranzaAsiento;
use App\Models\CobranzaFactura;
use App\Models\CobranzaMovimiento;
use App\Models\HistorialCobranza;
use App\Services\BcvRateService;
use App\Services\Cobranza\CobranzaAsientoService;
use App\Services\Cobranza\CobranzaFacturaService;
use App\Services\Cobranza\CobranzaFlujoService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class FlujoCajaCobranzaController extends Controller
{
    public function __construct(
        private CobranzaFlujoService $flujo,
        private CobranzaFacturaService $facturas,
        private CobranzaAsientoService $asientos,
        private \App\Services\Cobranza\CobranzaVinculos $vinculos,
        private BcvRateService $bcv,
    ) {}

    public function index(Request $request): View
    {
        $filtros = $this->filtros($request);
        [$desde, $hasta] = [$filtros['desde'], $filtros['hasta']];
        $movimientos = $this->movimientos($filtros);

        $asientos = Schema::hasTable('cobranza_asientos')
            ? CobranzaAsiento::query()->with(['lineas', 'usuario'])
                ->when(Schema::hasColumn('cobranza_asientos', 'movimiento_id'), fn ($q) => $q->with('movimiento'))
                ->whereBetween('fecha', [$desde, $hasta])
                ->when($filtros['ambito'], fn ($q, $a) => $q->where('ambito', $a))
                ->when($filtros['q'] !== '', function ($q) use ($filtros) {
                    $term = '%'.mb_strtolower($filtros['q'], 'UTF-8').'%';
                    $q->where(function ($w) use ($term) {
                        $w->whereRaw('LOWER(COALESCE(descripcion, \'\')) LIKE ?', [$term])
                            ->orWhereHas('lineas', function ($l) use ($term) {
                                $l->whereRaw('LOWER(COALESCE(cuenta, \'\')) LIKE ?', [$term])
                                    ->orWhereRaw('LOWER(COALESCE(detalle, \'\')) LIKE ?', [$term])
                                    ->orWhereRaw('CAST(debe_usd AS TEXT) LIKE ?', [$term])
                                    ->orWhereRaw('CAST(haber_usd AS TEXT) LIKE ?', [$term])
                                    ->orWhereRaw('CAST(debe_bs AS TEXT) LIKE ?', [$term])
                                    ->orWhereRaw('CAST(haber_bs AS TEXT) LIKE ?', [$term]);
                            });
                    });
                })
                ->orderByDesc('fecha')->orderByDesc('id')->get()
            : collect();
        $cuentas = $this->flujo->cuentasParaElegir();

        // Contrapartida del asiento registrado junto con cada movimiento.
        $asientoDeMovimiento = [];
        foreach ($asientos->whereNotNull('movimiento_id') as $a) {
            $asientoDeMovimiento[$a->movimiento_id] = $this->asientos->contrapartida($a);
        }

        return view('cobranza.flujo.index', [
            'asientoDeMovimiento' => $asientoDeMovimiento,
            'movimientos' => $movimientos,
            'pagos' => $this->vinculos->describir($movimientos),
            'totales' => $this->totales($movimientos),
            'filtros' => $filtros,
            'cuentas' => $cuentas,
            'ambitos' => CobranzaMovimiento::AMBITOS,
            'tasaHoy' => $this->bcv->getRateForToday(),
            'bancoCruce' => CobranzaMovimiento::BANCO_CRUCE_POR_DEFECTO,
            'factura' => $this->facturaPrecargada($request),
            'contratos' => $this->vinculos->contratosConCuotas(),
            'propiedades' => $this->vinculos->propiedades(),
            'comisionesPendientes' => $this->flujo->comisionesPendientes(),
            'categoriasPropiedad' => \App\Models\Patrimonial\PatTransaccion::categorias(),
            'asientos' => $asientos,
            'saldosCuentas' => $this->asientos->saldosPorCuenta($movimientos, $asientos),
            'cuentasAsiento' => $this->cuentasAsiento($cuentas),
            'tiposGasto' => \App\Models\FinanzasCatalogo::tiposGasto(),
        ]);
    }

    /** Buscador de facturas con saldo de Cobranza (cliente, código o número). */
    public function buscarFacturas(Request $request): \Illuminate\Http\JsonResponse
    {
        return response()->json([
            'facturas' => $this->vinculos->buscarFacturas((string) $request->query('q', '')),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $datos = $this->validar($request, true);
        $movs = $this->flujo->registrar($datos, $request->user());
        // El comprobante es del mismo dinero: en un cruce va en el ingreso y en el egreso.
        $urls = $this->subirComprobantes($request, 'cobranza_'.$movs[0]->id);
        if ($urls !== []) {
            foreach ($movs as $m) {
                $m->forceFill(['comprobantes' => $urls])->saveQuietly();
            }
        }

        $mensaje = count($movs) === 3
            ? 'Egreso registrado. Del banco sale el pago al trabajador; la otra parte abona el contrato y el gasto queda en las propiedades.'
            : (count($movs) === 2
                ? 'Cruce registrado: el ingreso y el egreso del mismo dinero quedaron enlazados.'
                : ($movs[0]->esIngreso() ? 'Ingreso registrado.' : 'Egreso registrado.'));
        if ($vinculo = $movs[0]->descripcionVinculo()) {
            $mensaje .= ' Aplicado a: '.$vinculo.'.';
        }
        if ($datos['asiento']) {
            $mensaje .= ' Con su asiento contable contra '.mb_strtoupper(trim((string) $datos['asiento_cuenta']), 'UTF-8').'.';
        }

        $redireccion = redirect()->route('cobranza.flujo.index', $this->filtrosVuelta($request))->with('status', $mensaje);

        // Cada ingreso de dinero sale con su recibo de pago.
        return $movs[0]->esIngreso() ? $redireccion->with('recibo_id', $movs[0]->id) : $redireccion;
    }

    /** @return list<string> URLs de los comprobantes subidos (imagen o PDF, hasta 6). */
    private function subirComprobantes(Request $request, string $prefijo): array
    {
        if (! Schema::hasColumn('cobranza_movimientos', 'comprobantes') || ! $request->hasFile('comprobantes')) {
            return [];
        }
        $storage = app(\App\Services\ComprobantesStorage::class);

        return array_map(fn ($archivo) => $storage->subir($archivo, $prefijo), $request->file('comprobantes'));
    }

    /** Recibo de pago: ticket (Cobranza/Doral) o formato Je Nu (Contratos/Patrimonial). */
    public function recibo(CobranzaMovimiento $movimiento): \Illuminate\Http\Response
    {
        abort_unless($movimiento->esIngreso(), 404);
        $movimiento->loadMissing('usuario');
        $datos = app(\App\Services\Cobranza\CobranzaReciboService::class)->datos($movimiento);
        $esJenu = ($datos['plantilla'] ?? '') === 'jenu';
        $vista = $esJenu ? 'cobranza.flujo.recibo_jenu' : 'cobranza.flujo.recibo';
        $pdf = \Barryvdh\DomPDF\Facade\Pdf::loadView($vista, ['r' => $datos]);
        if ($esJenu) {
            $pdf->setPaper('letter', 'portrait');
        } else {
            $pdf->setPaper([0, 0, 226.77, 600]);
        }

        return $pdf->stream('recibo_'.$datos['numero'].'.pdf');
    }

    public function update(Request $request, CobranzaMovimiento $movimiento): RedirectResponse
    {
        $this->flujo->actualizar($movimiento, $this->validar($request, false), $request->user());

        $quitar = array_filter((array) $request->input('comprobantes_quitar', []), 'is_string');
        $nuevos = $this->subirComprobantes($request, 'cobranza_'.$movimiento->id);
        if ($quitar !== [] || $nuevos !== []) {
            $lista = array_values(array_merge(array_diff($movimiento->fresh()->comprobantes ?? [], $quitar), $nuevos));
            $movimiento->forceFill(['comprobantes' => $lista ?: null])->saveQuietly();
        }

        return redirect()->route('cobranza.flujo.index', $this->filtrosVuelta($request))->with('status', 'Movimiento actualizado.');
    }

    public function destroy(Request $request, CobranzaMovimiento $movimiento): RedirectResponse
    {
        $n = $this->flujo->eliminar($movimiento);

        return redirect()->route('cobranza.flujo.index', $this->filtrosVuelta($request))
            ->with('status', $n === 3
                ? 'Pago eliminado: el egreso del banco, el abono al contrato y el gasto de las propiedades.'
                : ($n === 2 ? 'Cruce eliminado (ingreso y egreso).' : 'Movimiento eliminado.'));
    }

    public function storeAsiento(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'fecha' => ['required', 'date'],
            'descripcion' => ['required', 'string', 'max:255'],
            'ambito' => ['required', Rule::in(array_keys(CobranzaMovimiento::AMBITOS))],
            'debe_cuenta' => ['required', 'string', 'max:255'],
            'debe_detalle' => ['nullable', 'string', 'max:255'],
            'debe_monto' => ['required', 'numeric', 'gt:0'],
            'haber' => ['required', 'array', 'min:1', 'max:30'],
            'haber.*.cuenta' => ['nullable', 'string', 'max:255'],
            'haber.*.detalle' => ['nullable', 'string', 'max:255'],
            'haber.*.monto' => ['nullable', 'numeric', 'min:0'],
        ], [
            'descripcion.required' => 'Escribe la descripción del asiento.',
            'debe_cuenta.required' => 'Indica la cuenta del debe.',
            'debe_monto.required' => 'Indica el monto del debe.',
        ]);

        // Una cuenta al debe y una o varias al haber, todo en dólares.
        $lineas = [['cuenta' => $data['debe_cuenta'], 'detalle' => $data['debe_detalle'] ?? null, 'debe_usd' => $data['debe_monto']]];
        foreach ($data['haber'] as $h) {
            $lineas[] = ['cuenta' => $h['cuenta'] ?? null, 'detalle' => $h['detalle'] ?? null, 'haber_usd' => $h['monto'] ?? 0];
        }

        $this->asientos->registrar([
            'fecha' => $data['fecha'],
            'descripcion' => $data['descripcion'],
            'ambito' => $data['ambito'],
            'lineas' => $lineas,
        ], $request->user());

        return redirect()->route('cobranza.flujo.index', $this->filtrosVuelta($request))->with('status', 'Asiento contable registrado.');
    }

    public function destroyAsiento(Request $request, CobranzaAsiento $asiento): RedirectResponse
    {
        $asiento->lineas()->delete();
        $asiento->delete();

        return redirect()->route('cobranza.flujo.index', $this->filtrosVuelta($request))->with('status', 'Asiento eliminado.');
    }

    /**
     * @return array<string, mixed>
     */
    private function validar(Request $request, bool $nuevo): array
    {
        $data = $request->validate([
            'fecha' => ['required', 'date'],
            'tipo' => [$nuevo ? 'required' : 'nullable', Rule::in(['ingreso', 'egreso'])],
            'ambito' => ['required', Rule::in(array_keys(CobranzaMovimiento::AMBITOS))],
            'cuenta' => ['required', 'string', 'max:300'],
            'monto_usd' => ['nullable', 'numeric', 'min:0', 'max:9999999999999'],
            'tasa_cambio' => ['nullable', 'numeric', 'min:0', 'max:99999999999'],
            'monto_bs' => ['nullable', 'numeric', 'min:0', 'max:9999999999999'],
            'referencia' => ['nullable', 'string', 'max:120'],
            'concepto' => ['required', 'string', 'max:255'],
            'contraparte' => ['nullable', 'string', 'max:255'],
            'observaciones' => ['nullable', 'string', 'max:2000'],
            'cruce' => ['nullable', 'boolean'],
            'cruce_destino' => ['nullable', 'string', 'max:255'],
            'cruce_ambito' => ['nullable', Rule::in(array_keys(CobranzaMovimiento::AMBITOS))],
            'cruce_beneficiario' => ['nullable', 'string', 'max:255'],
            'cruce_tipo_gasto' => ['nullable', 'string', 'max:255'],
            'comprobantes' => ['nullable', 'array', 'max:6'],
            'comprobantes.*' => ['file', 'mimes:jpg,jpeg,png,webp,heic,pdf', 'max:10240'],
            'comprobantes_quitar' => ['nullable', 'array'],
            'tipo_gasto' => ['nullable', 'string', 'max:255'],
            'vinculo' => ['nullable', 'string', 'max:60'],
            'factura_sede' => ['nullable', 'string', 'max:60'],
            'factura_doc' => ['nullable', 'string', 'max:60'],
            'forma_pago' => ['nullable', Rule::in(CobranzaMovimiento::FORMAS_PAGO)],
            'destino_pago' => ['nullable', Rule::in(['capital', 'cuota', 'ambas'])],
            'abono_capital' => ['nullable', 'numeric', 'min:0'],
            'pat_categoria' => ['nullable', 'string', 'max:60'],
            'reserva_cliente' => ['nullable', 'string', 'max:256'],
            'reserva_contacto' => ['nullable', 'string', 'max:256'],
            'reserva_entrada' => ['nullable', 'date'],
            'reserva_salida' => ['nullable', 'date'],
            'reserva_precio_noche' => ['nullable', 'numeric', 'min:0'],
            'reserva_comision' => ['nullable', 'numeric', 'min:0'],
            'comision_estado' => ['nullable', Rule::in(['pagada', 'pendiente'])],
            'comision_monto' => ['nullable', 'numeric', 'min:0'],
            'comisiones_pendientes' => ['nullable', 'array', 'max:100'],
            'comisiones_pendientes.*' => ['integer'],
            'reparto' => ['nullable', 'array', 'max:50'],
            'reparto.*.propiedad_id' => ['nullable', 'integer'],
            'reparto.*.categoria' => ['nullable', 'string', 'max:60'],
            'reparto.*.monto_usd' => ['nullable', 'numeric', 'min:0'],
            'aplicaciones' => ['nullable', 'array', 'max:40'],
            'aplicaciones.*.tipo' => ['nullable', Rule::in(['factura', 'contrato'])],
            'aplicaciones.*.sede' => ['nullable', 'string', 'max:60'],
            'aplicaciones.*.doc' => ['nullable', 'string', 'max:60'],
            'aplicaciones.*.contrato_id' => ['nullable', 'integer'],
            'aplicaciones.*.modo' => ['nullable', Rule::in(['abono', 'completo', 'cuotas', 'capital'])],
            'aplicaciones.*.cuota_ids' => ['nullable', 'array', 'max:80'],
            'aplicaciones.*.cuota_ids.*' => ['integer'],
            'aplicaciones.*.abono_capital' => ['nullable', 'numeric', 'min:0'],
            'aplicaciones.*.monto_usd' => ['nullable', 'numeric', 'min:0'],
            'asiento' => ['nullable', 'boolean'],
            'asiento_cuenta' => ['nullable', 'string', 'max:255', 'required_if:asiento,1'],
            'asiento_descripcion' => ['nullable', 'string', 'max:255'],
            'contrato_compensa' => ['nullable', 'boolean'],
            'contrato_id' => ['nullable', 'integer'],
            'contrato_monto' => ['nullable', 'numeric', 'min:0'],
        ], [
            'concepto.required' => 'Escribe el concepto del movimiento.',
            'cuenta.required' => 'Elige la cuenta.',
            'comprobantes.*.mimes' => 'El comprobante debe ser una imagen o un PDF.',
            'comprobantes.*.max' => 'Cada comprobante puede pesar hasta 10 MB.',
        ]);

        [$banco, $titular, $categoria] = array_pad(explode('|', $data['cuenta'], 3), 3, null);
        $data['banco'] = $banco;
        $data['titular'] = $titular;
        $data['categoria_cuenta'] = $categoria;
        $data['cruce'] = $nuevo && $request->boolean('cruce');
        $data['contrato_compensa'] = $nuevo && $request->boolean('contrato_compensa');
        $data['asiento'] = $nuevo && $request->boolean('asiento');
        unset($data['cuenta']);

        // Vínculo: la factura de Cobranza llega por sede + documento; cuotas, alquileres y reservas como «tipo:id».
        $data['vinculo_tipo'] = null;
        $data['vinculo_id'] = null;
        if ($nuevo && trim((string) ($data['factura_doc'] ?? '')) !== '') {
            $data['vinculo_tipo'] = CobranzaFactura::VINCULO;
        } elseif ($nuevo && ! empty($data['vinculo']) && str_contains($data['vinculo'], ':')) {
            [$tipo, $id] = explode(':', $data['vinculo'], 2);
            if (in_array($tipo, [CobranzaMovimiento::VINCULO_CUOTA, CobranzaMovimiento::VINCULO_CONTRATO, CobranzaMovimiento::VINCULO_ALQUILER, CobranzaMovimiento::VINCULO_RESERVA, 'pat_propiedad', 'pat_reserva_nueva', CobranzaMovimiento::VINCULO_PAT_REPARTO, CobranzaMovimiento::VINCULO_PAGO_REPARTO], true)) {
                $data['vinculo_tipo'] = $tipo;
                $data['vinculo_id'] = (int) $id;
            }
        }
        unset($data['vinculo']);

        return $data;
    }

    /**
     * Factura que llega desde «Abonar» en Cobranza.
     *
     * @return array{sede: string, doc: string, numero: string, cliente: string, saldo: float}|null
     */
    private function facturaPrecargada(Request $request): ?array
    {
        $sede = trim((string) $request->query('factura_sede', ''));
        $doc = trim((string) $request->query('factura_doc', ''));
        if ($sede === '' || $doc === '') {
            return null;
        }
        $fila = HistorialCobranza::query()->cuentasOperativas()
            ->where('sede_nombre', $sede)->where('id_documento', $doc)->where('saldo', '>', 0)
            ->orderByDesc('fecha_registro')->orderByDesc('id')->first();
        if (! $fila) {
            return null;
        }
        $saldo = (float) $fila->saldo;
        if ($this->facturas->disponible()) {
            $factura = CobranzaFactura::query()->where('sede_nombre', $sede)->where('id_documento', $doc)->first();
            if ($factura) {
                $saldo = min($saldo, $this->facturas->saldo($factura));
            }
        }

        return [
            'sede' => $sede,
            'doc' => $doc,
            'numero' => trim(($fila->tipo_cxc ?: 'FAC').' '.($fila->numero_documento ?: $doc)),
            'cliente' => (string) $fila->nombre_cliente,
            'saldo' => round($saldo, 2),
        ];
    }

    /**
     * @param  array<string, list<array{banco: string, titular: string}>>  $cuentas
     * @return list<string>
     */
    private function cuentasAsiento(array $cuentas): array
    {
        $out = CobranzaAsiento::CUENTAS_CONTABLES;
        foreach ($cuentas as $lista) {
            foreach ($lista as $c) {
                $out[] = CobranzaAsientoService::nombreCuenta($c['banco'], $c['titular']);
            }
        }

        return array_values(array_unique($out));
    }

    /**
     * @return array{ingresos_usd: float, ingresos_bs: float, egresos_usd: float, egresos_bs: float, por_ambito: array<string, array{ingresos_usd: float, egresos_usd: float}>, cruces: int}
     */
    private function totales($movimientos): array
    {
        $ingresos = $movimientos->where('tipo', 'ingreso');
        $egresos = $movimientos->where('tipo', 'egreso');
        $porAmbito = [];
        foreach (CobranzaMovimiento::AMBITOS as $clave => $nombre) {
            $porAmbito[$clave] = [
                'ingresos_usd' => round((float) $ingresos->where('ambito', $clave)->sum('monto_usd'), 2),
                'egresos_usd' => round((float) $egresos->where('ambito', $clave)->sum('monto_usd'), 2),
            ];
        }

        return [
            'ingresos_usd' => round((float) $ingresos->sum('monto_usd'), 2),
            'ingresos_bs' => round((float) $ingresos->sum('monto_bs'), 2),
            'egresos_usd' => round((float) $egresos->sum('monto_usd'), 2),
            'egresos_bs' => round((float) $egresos->sum('monto_bs'), 2),
            'por_ambito' => $porAmbito,
            'cruces' => $movimientos->whereNotNull('cruce_id')->pluck('cruce_id')->unique()->count(),
        ];
    }

    /** Reporte en Excel del flujo de caja con los mismos filtros de la pantalla. */
    public function excel(Request $request): \Symfony\Component\HttpFoundation\Response
    {
        $filtros = $this->filtros($request);
        $movimientos = $this->movimientos($filtros)->sortBy([['fecha', 'asc'], ['id', 'asc']])->values();
        $pagos = $this->vinculos->describir($movimientos);
        $totales = $this->totales($movimientos);

        $filas = [['Fecha', 'Tipo', 'Apartado', 'Cruce', 'Cuenta', 'Titular', 'Qué se paga', 'Detalle', 'Concepto',
            'Quién paga / A quién', 'Tipo de gasto', 'Forma de pago', 'Ref.', 'Monto Bs', 'Monto USD', 'Tasa', 'Banco', 'Registrado por', 'Observaciones']];
        foreach ($movimientos as $m) {
            $pago = $pagos[$m->id] ?? null;
            $filas[] = [
                $m->fecha->format('d/m/Y'),
                $m->esIngreso() ? 'Ingreso' : 'Egreso',
                $m->nombreAmbito(),
                $m->esCruce() ? 'Sí' : '',
                (string) $m->banco,
                (string) $m->titular,
                $pago['titulo'] ?? '',
                $pago['detalle'] ?? '',
                (string) $m->concepto,
                (string) $m->contraparte,
                $m->esIngreso() ? '' : (string) $m->tipo_gasto,
                str_replace('_', ' ', (string) $m->forma_pago),
                (string) $m->referencia,
                round((float) $m->monto_bs, 2),
                round((float) $m->monto_usd, 2),
                (float) $m->tasa_cambio > 0 ? round((float) $m->tasa_cambio, 4) : '',
                $this->estadoBanco($m),
                (string) $m->usuario?->name,
                (string) $m->observaciones,
            ];
        }

        $resumen = [
            ['Flujo de caja · Cobranza'],
            ['Desde', \Carbon\Carbon::parse($filtros['desde'])->format('d/m/Y'), 'Hasta', \Carbon\Carbon::parse($filtros['hasta'])->format('d/m/Y')],
            ['Apartado', $filtros['ambito'] !== '' ? CobranzaMovimiento::AMBITOS[$filtros['ambito']] : 'Todos'],
            ['Cuenta', $filtros['cuenta'] !== '' ? str_replace('|', ' - ', $filtros['cuenta']) : 'Todas'],
            [],
            ['', 'USD', 'Bs'],
            ['Ingresos', $totales['ingresos_usd'], $totales['ingresos_bs']],
            ['Egresos', $totales['egresos_usd'], $totales['egresos_bs']],
            ['Neto', round($totales['ingresos_usd'] - $totales['egresos_usd'], 2), round($totales['ingresos_bs'] - $totales['egresos_bs'], 2)],
            [],
            ['Por apartado', 'Ingresos $', 'Egresos $', 'Neto $'],
        ];
        foreach (CobranzaMovimiento::AMBITOS as $clave => $nombre) {
            $a = $totales['por_ambito'][$clave];
            $resumen[] = [$nombre, $a['ingresos_usd'], $a['egresos_usd'], round($a['ingresos_usd'] - $a['egresos_usd'], 2)];
        }
        $resumen[] = [];
        $resumen[] = ['Cruces del período', $totales['cruces']];
        $resumen[] = ['Movimientos', $movimientos->count()];

        $archivo = 'flujo_caja_cobranza_'.$filtros['desde'].'_'.$filtros['hasta'].'.xlsx';

        return response(\App\Support\SimpleXlsxWriter::toString(['Movimientos' => $filas, 'Resumen' => $resumen]), 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="'.$archivo.'"',
        ]);
    }

    /** Reporte en PDF del flujo de caja con los mismos filtros de la pantalla. */
    public function pdf(Request $request): \Symfony\Component\HttpFoundation\Response
    {
        $filtros = $this->filtros($request);
        $movimientos = $this->movimientos($filtros)->sortBy([['fecha', 'asc'], ['id', 'asc']])->values();

        return \Barryvdh\DomPDF\Facade\Pdf::loadView('cobranza.flujo.reporte', [
            'filtros' => $filtros,
            'ingresos' => $movimientos->where('tipo', 'ingreso')->values(),
            'egresos' => $movimientos->where('tipo', 'egreso')->values(),
            'pagos' => $this->vinculos->describir($movimientos),
            'totales' => $this->totales($movimientos),
            'cantidad' => $movimientos->count(),
            'ambitos' => CobranzaMovimiento::AMBITOS,
            'estadoBanco' => fn (CobranzaMovimiento $m) => $this->estadoBanco($m),
            'generadoPor' => $request->user()?->name,
        ])->setPaper('letter', 'landscape')
            ->stream('flujo_caja_cobranza_'.$filtros['desde'].'_'.$filtros['hasta'].'.pdf');
    }

    private function estadoBanco(CobranzaMovimiento $m): string
    {
        return match (true) {
            CobranzaMovimiento::esBancoCruce($m->banco) => 'Cruce',
            ! $m->flujo_caja_id => 'Sin banco',
            $m->estaConciliado() => 'En el banco',
            default => 'En tránsito',
        };
    }

    /** Un pago mixto baja Cobranza y Contratos: aparece al filtrar cualquiera de los dos. */
    private function filtrarAmbito($query, string $ambito)
    {
        return $query->where(function ($w) use ($ambito) {
            $w->where('ambito', $ambito);
            if (! in_array($ambito, ['cobranza', 'contratos'], true) || ! Schema::hasTable('cobranza_movimiento_aplicaciones')) {
                return;
            }
            $tipo = $ambito === 'cobranza' ? 'factura' : 'contrato';
            $w->orWhere(function ($mix) use ($tipo) {
                $mix->where('vinculo_tipo', CobranzaMovimiento::VINCULO_PAGO_REPARTO)
                    ->whereIn('id', function ($sub) use ($tipo) {
                        $sub->select('movimiento_id')->from('cobranza_movimiento_aplicaciones')->where('tipo', $tipo);
                    });
            });
        });
    }

    /** @return array{desde: string, hasta: string, tipo: string, ambito: string, cuenta: string, solo_cruces: bool} */
    private function filtros(Request $request): array
    {
        return [
            'desde' => $this->fecha($request->query('desde'), now()->toDateString()),
            'hasta' => $this->fecha($request->query('hasta'), now()->toDateString()),
            'tipo' => in_array($request->query('tipo'), ['ingreso', 'egreso'], true) ? $request->query('tipo') : '',
            'ambito' => array_key_exists((string) $request->query('ambito'), CobranzaMovimiento::AMBITOS) ? (string) $request->query('ambito') : '',
            'cuenta' => (string) $request->query('cuenta', ''),
            'solo_cruces' => $request->boolean('solo_cruces'),
            'q' => trim((string) $request->query('q', '')),
        ];
    }

    /** @param  array{desde: string, hasta: string, tipo: string, ambito: string, cuenta: string, solo_cruces: bool, q: string}  $filtros */
    private function movimientos(array $filtros): \Illuminate\Support\Collection
    {
        return CobranzaMovimiento::query()
            ->with(['usuario', 'flujoCaja'])
            ->whereBetween('fecha', [$filtros['desde'], $filtros['hasta']])
            ->when($filtros['tipo'], fn ($q, $t) => $q->where('tipo', $t))
            ->when($filtros['ambito'], fn ($q, $a) => $this->filtrarAmbito($q, $a))
            ->when($filtros['solo_cruces'], fn ($q) => $q->whereNotNull('cruce_id'))
            ->when($filtros['cuenta'] !== '', function ($q) use ($filtros) {
                [$banco, $titular] = array_pad(explode('|', $filtros['cuenta'], 2), 2, '');
                $q->whereRaw('UPPER(TRIM(banco)) = ?', [mb_strtoupper(trim($banco), 'UTF-8')]);
                if (trim($titular) !== '') {
                    $q->whereRaw("UPPER(TRIM(COALESCE(titular, ''))) = ?", [mb_strtoupper(trim($titular), 'UTF-8')]);
                }
            })
            ->when($filtros['q'] !== '', function ($q) use ($filtros) {
                $term = '%'.mb_strtolower($filtros['q'], 'UTF-8').'%';
                $q->where(function ($w) use ($term) {
                    $w->whereRaw('LOWER(COALESCE(banco, \'\')) LIKE ?', [$term])
                        ->orWhereRaw('LOWER(COALESCE(titular, \'\')) LIKE ?', [$term])
                        ->orWhereRaw('LOWER(COALESCE(concepto, \'\')) LIKE ?', [$term])
                        ->orWhereRaw('LOWER(COALESCE(referencia, \'\')) LIKE ?', [$term])
                        ->orWhereRaw('LOWER(COALESCE(contraparte, \'\')) LIKE ?', [$term])
                        ->orWhereRaw('LOWER(COALESCE(tipo_gasto, \'\')) LIKE ?', [$term])
                        ->orWhereRaw('LOWER(COALESCE(observaciones, \'\')) LIKE ?', [$term])
                        ->orWhereRaw('LOWER(COALESCE(ambito, \'\')) LIKE ?', [$term])
                        ->orWhereRaw('CAST(monto_usd AS TEXT) LIKE ?', [$term])
                        ->orWhereRaw('CAST(monto_bs AS TEXT) LIKE ?', [$term]);
                });
            })
            ->orderByDesc('fecha')
            ->orderByDesc('id')
            ->get();
    }

    private function fecha($valor, string $porDefecto): string
    {
        return is_string($valor) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $valor) ? $valor : $porDefecto;
    }

    /** @return array<string, string> */
    private function filtrosVuelta(Request $request): array
    {
        return array_filter([
            'desde' => $request->input('f_desde'),
            'hasta' => $request->input('f_hasta'),
            'tipo' => $request->input('f_tipo'),
            'ambito' => $request->input('f_ambito'),
            'cuenta' => $request->input('f_cuenta'),
            'q' => $request->input('f_q'),
        ], fn ($v) => $v !== null && $v !== '');
    }
}
