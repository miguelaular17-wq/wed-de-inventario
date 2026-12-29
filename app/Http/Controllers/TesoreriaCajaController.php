<?php

namespace App\Http\Controllers;

use App\Models\CuadreCaja;
use App\Models\FinanzasCatalogo;
use App\Models\FlujoCaja;
use App\Models\TesoreriaCaja;
use App\Models\TesoreriaCajaCierre;
use App\Models\TesoreriaCajaMovimiento;
use App\Services\BcvRateService;
use App\Services\TesoreriaCajaCierreService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class TesoreriaCajaController extends Controller
{
    public function index(Request $request, BcvRateService $bcv): View
    {
        abort_unless(Schema::hasTable('tesoreria_cajas'), 503, 'Falta migrar las tablas de caja de tesorería.');

        $this->asegurarCajas();

        $hoy = now()->toDateString();
        if ($request->boolean('limpiar')) {
            $request->session()->forget('tesoreria.caja.filtros');
            $desde = $hoy;
            $hasta = $hoy;
            $cajaId = null;
            $q = '';
        } elseif ($request->hasAny(['desde', 'hasta', 'caja_id', 'q'])) {
            $cajaId = $request->filled('caja_id') ? (int) $request->query('caja_id') : null;
            $desde = $this->fecha($request->query('desde')) ?? $hoy;
            $hasta = $this->fecha($request->query('hasta')) ?? $hoy;
            if ($hasta < $desde) {
                [$desde, $hasta] = [$hasta, $desde];
            }
            $q = trim((string) $request->query('q', ''));
            $request->session()->put('tesoreria.caja.filtros', [
                'desde' => $desde,
                'hasta' => $hasta,
                'caja_id' => $cajaId,
                'q' => $q,
            ]);
        } else {
            $guardados = (array) $request->session()->get('tesoreria.caja.filtros', []);
            $desde = $this->fecha($guardados['desde'] ?? null) ?? $hoy;
            $hasta = $this->fecha($guardados['hasta'] ?? null) ?? $hoy;
            if ($hasta < $desde) {
                [$desde, $hasta] = [$hasta, $desde];
            }
            $cajaId = ! empty($guardados['caja_id']) ? (int) $guardados['caja_id'] : null;
            $q = trim((string) ($guardados['q'] ?? ''));
        }

        $cajas = TesoreriaCaja::query()->orderBy('orden')->orderBy('id')->get();
        $fechaCorte = $cajas->pluck('fecha_corte')->filter()->min()?->toDateString() ?: '2026-12-09';
        // El filtro puede mirar antes del corte. El saldo sigue anclado a fecha_corte.

        $base = TesoreriaCajaMovimiento::query()
            ->with(['caja', 'usuario:id,name'])
            ->when($cajaId, fn ($query) => $query->where('caja_id', $cajaId))
            ->whereDate('fecha', '>=', $desde)
            ->whereDate('fecha', '<=', $hasta)
            ->when($q !== '', function ($query) use ($q) {
                $like = $query->getConnection()->getDriverName() === 'pgsql' ? 'ilike' : 'like';
                $conTipoGasto = Schema::hasColumn('tesoreria_caja_movimientos', 'tipo_gasto');
                $conBenef = Schema::hasColumn('tesoreria_caja_movimientos', 'beneficiario');
                $conSede = Schema::hasColumn('tesoreria_caja_movimientos', 'sede');
                $conPlaca = Schema::hasColumn('tesoreria_caja_movimientos', 'placa_vehiculo');
                $query->where(function ($w) use ($q, $like, $conTipoGasto, $conBenef, $conSede, $conPlaca) {
                    $w->where('concepto', $like, '%'.$q.'%')
                        ->orWhere('referencia', $like, '%'.$q.'%')
                        ->when($conTipoGasto, fn ($x) => $x->orWhere('tipo_gasto', $like, '%'.$q.'%'))
                        ->when($conBenef, fn ($x) => $x->orWhere('beneficiario', $like, '%'.$q.'%'))
                        ->when($conSede, fn ($x) => $x->orWhere('sede', $like, '%'.$q.'%'))
                        ->when($conPlaca, fn ($x) => $x->orWhere('placa_vehiculo', $like, '%'.$q.'%'));
                });
            })
            ->orderByDesc('fecha')
            ->orderByDesc('id');

        // Cobranza pendiente de validar solo sale en el bloque de pendientes (no en el historial ni en totales).
        if (Schema::hasColumn('tesoreria_caja_movimientos', 'validado_at')) {
            $base->where(function ($w) {
                $w->whereNull('origen')
                    ->orWhere('origen', '!=', TesoreriaCajaMovimiento::ORIGEN_COBRANZA)
                    ->orWhereNotNull('validado_at');
            });
        }

        $egresos = (clone $base)->where('tipo', TesoreriaCajaMovimiento::EGRESO)->get();
        $ingresos = (clone $base)->where('tipo', TesoreriaCajaMovimiento::INGRESO)
            ->with([
                'detalles' => fn ($q) => $q->orderBy('sede')->orderBy('codigo_caja'),
                'detalles.cuadre:id,sede,codigo_caja,descripcion_caja,usuario,usuario_nombre,fecha_cierre',
            ])
            ->get();

        $pendientesCobranza = collect();
        if (Schema::hasColumn('tesoreria_caja_movimientos', 'validado_at')) {
            $pendientesCobranza = TesoreriaCajaMovimiento::query()
                ->with(['caja', 'usuario:id,name'])
                ->where('origen', TesoreriaCajaMovimiento::ORIGEN_COBRANZA)
                ->whereNull('validado_at')
                ->whereDate('fecha', '>=', $fechaCorte)
                ->orderByDesc('fecha')
                ->orderByDesc('id')
                ->get();
        }

        return view('tesoreria.caja', [
            'cierreInfo' => $this->infoCierre($cajas, $fechaCorte),
            'cajas' => $cajas,
            'egresos' => $egresos,
            'ingresos' => $ingresos,
            'pendientesCobranza' => $pendientesCobranza,
            'totalesEgreso' => $egresos->groupBy('caja_id')->map(fn ($g) => round($g->sum('monto'), 2)),
            'totalesIngreso' => $ingresos->groupBy('caja_id')->map(fn ($g) => round($g->sum('monto'), 2)),
            'tiposGasto' => FinanzasCatalogo::tiposGasto(),
            'beneficiarios' => FinanzasCatalogo::beneficiarios([]),
            'vehiculos' => FinanzasCatalogo::vehiculos(),
            'sedes' => array_values(array_unique(array_merge(
                config('inventario.sedes_locales', []),
                config('inventario.sedes_finanzas_extra', [])
            ))),
            'tasa_bcv' => (float) $bcv->getRateForToday(),
            'etiquetas' => config('inventario.display', []),
            'filtros' => [
                'caja_id' => $cajaId,
                'desde' => $desde,
                'hasta' => $hasta,
                'q' => $q,
            ],
            'fechaCorte' => $fechaCorte,
            'consultaAnterior' => $desde < $fechaCorte,
        ]);
    }

    public function reportePdf(Request $request, string $moneda)
    {
        abort_unless(Schema::hasTable('tesoreria_cajas'), 503, 'Falta migrar las tablas de caja de tesorería.');

        $this->asegurarCajas();

        $esBs = strtolower($moneda) === 'bs';
        $codigo = $esBs ? TesoreriaCaja::CODIGO_BS : TesoreriaCaja::CODIGO_USD;
        /** @var TesoreriaCaja $caja */
        $caja = TesoreriaCaja::query()->where('codigo', $codigo)->firstOrFail();

        $hoy = now()->toDateString();
        $desde = $this->fecha($request->query('desde')) ?? $hoy;
        $hasta = $this->fecha($request->query('hasta')) ?? $hoy;
        if ($hasta < $desde) {
            [$desde, $hasta] = [$hasta, $desde];
        }

        // El saldo_inicial ya resume todo lo anterior al corte. Los movimientos
        // previos se pueden listar para consulta, pero no entran al saldo del PDF.
        $fechaCorte = $caja->fecha_corte?->toDateString();
        $avisoCorte = null;
        $desdeSaldo = $desde;
        if ($fechaCorte && $desde < $fechaCorte) {
            $desdeSaldo = $fechaCorte;
            $avisoCorte = 'Los movimientos anteriores al corte del '
                .\Carbon\Carbon::parse($fechaCorte)->format('d/m/Y')
                .' son solo consulta. El saldo inicial del corte ya los incluye y no se vuelven a sumar.';
        }

        $soloValidados = function ($query): void {
            if (Schema::hasColumn('tesoreria_caja_movimientos', 'validado_at')) {
                $query->where(function ($w) {
                    $w->whereNull('origen')
                        ->orWhere('origen', '!=', TesoreriaCajaMovimiento::ORIGEN_COBRANZA)
                        ->orWhereNotNull('validado_at');
                });
            }
        };

        // Saldo inicial al comienzo del tramo que sí mueve el saldo (siempre >= corte).
        $prevQuery = TesoreriaCajaMovimiento::query()
            ->where('caja_id', $caja->id)
            ->whereDate('fecha', '<', $desdeSaldo);
        $soloValidados($prevQuery);
        if ($fechaCorte) {
            $prevQuery->whereDate('fecha', '>=', $fechaCorte);
        }

        if ($esBs) {
            $netoPrev = (float) ($prevQuery
                ->selectRaw('COALESCE(SUM(CASE WHEN tipo = ? THEN monto ELSE -monto END), 0) AS neto', [TesoreriaCajaMovimiento::INGRESO])
                ->value('neto') ?? 0);
            $saldoInicial = ['BS' => round((float) ($caja->saldo_inicial ?? 0) + $netoPrev, 2)];
        } else {
            $prevRows = $prevQuery
                ->selectRaw("COALESCE(moneda_divisa, 'USD') AS moneda, tipo, SUM(monto) AS total")
                ->groupByRaw("COALESCE(moneda_divisa, 'USD'), tipo")
                ->get();
            $saldoInicial = [
                'USD' => round((float) ($caja->saldo_inicial ?? 0), 2),
                'EUR' => round((float) ($caja->saldo_inicial_eur ?? 0), 2),
            ];
            foreach ($prevRows as $row) {
                $m = strtoupper((string) $row->moneda) === 'EUR' ? 'EUR' : 'USD';
                $signo = $row->tipo === TesoreriaCajaMovimiento::INGRESO ? 1 : -1;
                $saldoInicial[$m] = round($saldoInicial[$m] + $signo * (float) $row->total, 2);
            }
        }

        // Movimientos cronológicos del período.
        $movQuery = TesoreriaCajaMovimiento::query()
            ->with([
                'usuario:id,name',
                'detalles' => fn ($q) => $q->orderBy('sede')->orderBy('codigo_caja'),
                'detalles.cuadre:id,sede,codigo_caja,descripcion_caja,usuario,usuario_nombre,fecha_cierre',
            ])
            ->where('caja_id', $caja->id)
            ->whereDate('fecha', '>=', $desde)
            ->whereDate('fecha', '<=', $hasta)
            ->orderBy('fecha')
            ->orderBy('id');
        $soloValidados($movQuery);
        $movimientos = $movQuery->get();

        $saldo = $saldoInicial;
        $totales = $esBs
            ? ['BS' => ['ingresos' => 0.0, 'egresos' => 0.0]]
            : [
                'USD' => ['ingresos' => 0.0, 'egresos' => 0.0],
                'EUR' => ['ingresos' => 0.0, 'egresos' => 0.0],
            ];

        $filas = [];
        foreach ($movimientos as $m) {
            $clave = $esBs ? 'BS' : $m->monedaDivisa();
            $monto = round((float) $m->monto, 2);
            $soloConsulta = $fechaCorte && $m->fecha && $m->fecha->toDateString() < $fechaCorte;
            if ($soloConsulta) {
                $filas[] = [
                    'mov' => $m,
                    'moneda' => $clave,
                    'ingreso' => $m->esIngreso() ? $monto : null,
                    'egreso' => $m->esIngreso() ? null : $monto,
                    'saldo_linea' => null,
                    'solo_consulta' => true,
                ];
                continue;
            }
            if ($m->esIngreso()) {
                $saldo[$clave] = round($saldo[$clave] + $monto, 2);
                $totales[$clave]['ingresos'] = round($totales[$clave]['ingresos'] + $monto, 2);
            } else {
                $saldo[$clave] = round($saldo[$clave] - $monto, 2);
                $totales[$clave]['egresos'] = round($totales[$clave]['egresos'] + $monto, 2);
            }

            $filas[] = [
                'mov' => $m,
                'moneda' => $clave,
                'ingreso' => $m->esIngreso() ? $monto : null,
                'egreso' => $m->esIngreso() ? null : $monto,
                'saldo_linea' => $saldo[$clave],
                'solo_consulta' => false,
            ];
        }

        $etiquetas = config('inventario.display', []);
        $pdf = \Barryvdh\DomPDF\Facade\Pdf::loadView('tesoreria.caja_reporte_pdf', [
            'esBs' => $esBs,
            'caja' => $caja,
            'desde' => $desde,
            'hasta' => $hasta,
            'saldoInicial' => $saldoInicial,
            'saldoFinal' => $saldo,
            'totales' => $totales,
            'filas' => $filas,
            'etiquetas' => $etiquetas,
            'avisoCorte' => $avisoCorte,
            'generadoEn' => now()->format('d/m/Y H:i'),
        ])->setPaper('letter', 'landscape');

        $sufijo = $esBs ? 'Bs' : 'Divisas';
        $rango = $desde === $hasta ? $desde : $desde.'_a_'.$hasta;

        return $pdf->download("Reporte_Caja_{$sufijo}_{$rango}.pdf");
    }

    public function store(Request $request): RedirectResponse
    {
        abort_unless(Schema::hasTable('tesoreria_caja_movimientos'), 503);

        $data = $request->validate([
            'caja_id' => ['required', 'integer', 'exists:tesoreria_cajas,id'],
            'tipo' => ['required', 'in:ingreso,egreso'],
            'tipo_gasto' => ['nullable', 'string', 'max:120'],
            'fecha' => ['required', 'date', 'before_or_equal:today'],
            'monto' => ['nullable', 'numeric', 'min:0.01'],
            'monto_usd' => ['nullable', 'numeric', 'min:0'],
            'monto_bs' => ['nullable', 'numeric', 'min:0'],
            'monto_divisa' => ['nullable', 'numeric', 'min:0'],
            'moneda_divisa' => ['nullable', 'in:USD,EUR'],
            'concepto' => ['required', 'string', 'min:3', 'max:300'],
            'referencia' => ['nullable', 'string', 'max:120'],
            'beneficiario' => ['nullable', 'string', 'max:255'],
            'sede' => ['nullable', 'string', 'max:40'],
            'placa_vehiculo' => ['nullable', 'string', 'max:40'],
        ]);
        $data['tipo'] = $data['tipo'] === TesoreriaCajaMovimiento::INGRESO
            ? TesoreriaCajaMovimiento::INGRESO
            : TesoreriaCajaMovimiento::EGRESO;
        $data['categoria'] = TesoreriaCajaMovimiento::categoriaDesdeTipo($data['tipo']);
        $tipoGasto = trim((string) ($data['tipo_gasto'] ?? ''));
        if ($data['tipo'] === TesoreriaCajaMovimiento::EGRESO && $tipoGasto === '') {
            throw ValidationException::withMessages([
                'tipo_gasto' => 'Selecciona el tipo de gasto.',
            ]);
        }
        $data['tipo_gasto'] = $tipoGasto !== '' ? $tipoGasto : null;
        $data['beneficiario'] = ($t = trim((string) ($data['beneficiario'] ?? ''))) !== '' ? $t : null;
        $data['sede'] = $this->sedeGastoJrz($data['sede'] ?? null);
        $data['placa_vehiculo'] = ($t = trim((string) ($data['placa_vehiculo'] ?? ''))) !== '' ? mb_strtoupper($t, 'UTF-8') : null;

        /** @var TesoreriaCaja $cajaPreview */
        $cajaPreview = TesoreriaCaja::query()->findOrFail((int) $data['caja_id']);
        $monedaDivisa = null;
        if ($cajaPreview->esBolivares()) {
            $monto = $this->numero($request->input('monto_bs'));
            if ($monto < 0.01) {
                $monto = $this->numero($request->input('monto'));
            }
        } else {
            $monedaDivisa = strtoupper((string) ($data['moneda_divisa'] ?? TesoreriaCajaMovimiento::DIVISA_USD));
            if (! in_array($monedaDivisa, [TesoreriaCajaMovimiento::DIVISA_USD, TesoreriaCajaMovimiento::DIVISA_EUR], true)) {
                $monedaDivisa = TesoreriaCajaMovimiento::DIVISA_USD;
            }
            $monto = $this->numero($request->input('monto_divisa'));
            if ($monto < 0.01) {
                $monto = $this->numero($request->input('monto_usd'));
            }
            if ($monto < 0.01) {
                $monto = $this->numero($request->input('monto'));
            }
        }
        $monto = round($monto, 2);
        if ($monto < 0.01) {
            throw ValidationException::withMessages([
                'monto' => $cajaPreview->esBolivares()
                    ? 'Indica el Monto BS del movimiento.'
                    : 'Indica el monto en divisas.',
            ]);
        }
        if ($this->anteriorAlCorte($cajaPreview, $data['fecha'])) {
            throw ValidationException::withMessages([
                'fecha' => 'Antes del corte del '.$cajaPreview->fecha_corte->format('d/m/Y').' solo se puede consultar. El saldo no se modifica.',
            ]);
        }

        DB::transaction(function () use ($data, $monto, $monedaDivisa, $request) {
            /** @var TesoreriaCaja $caja */
            $caja = TesoreriaCaja::query()->lockForUpdate()->findOrFail((int) $data['caja_id']);
            $this->exigirDiaAbierto($caja, $data['fecha'], 'fecha');
            $delta = $data['tipo'] === TesoreriaCajaMovimiento::INGRESO ? $monto : -$monto;

            if (! $caja->esBolivares() && $monedaDivisa) {
                $saldos = $caja->saldosDivisa();
                $disponible = (float) ($saldos[$monedaDivisa] ?? 0);
                if ($data['tipo'] === TesoreriaCajaMovimiento::EGRESO && round($disponible - $monto, 2) < -0.009) {
                    $sim = $monedaDivisa === TesoreriaCajaMovimiento::DIVISA_EUR ? '€' : '$';
                    throw ValidationException::withMessages([
                        'monto' => 'El egreso dejaría '.$monedaDivisa.' en negativo (disponible '.$sim.number_format($disponible, 2, ',', '.').').',
                    ]);
                }
            } else {
                $nuevo = round((float) $caja->saldo + $delta, 2);
                if ($nuevo < -0.009) {
                    throw ValidationException::withMessages([
                        'monto' => 'El egreso dejaría la caja en negativo (saldo actual '.$caja->formatoSaldo().').',
                    ]);
                }
            }

            $payload = [
                'caja_id' => $caja->id,
                'tipo' => $data['tipo'],
                'origen' => TesoreriaCajaMovimiento::ORIGEN_MANUAL,
                'fecha' => $data['fecha'],
                'monto' => $monto,
                'moneda_divisa' => $caja->esBolivares() ? null : $monedaDivisa,
                'concepto' => trim($data['concepto']),
                'referencia' => ($data['referencia'] ?? null) ? trim($data['referencia']) : null,
                'user_id' => $request->user()?->id,
            ];
            if (Schema::hasColumn('tesoreria_caja_movimientos', 'categoria')) {
                $payload['categoria'] = $data['categoria'];
            }
            if (Schema::hasColumn('tesoreria_caja_movimientos', 'tipo_gasto')) {
                $payload['tipo_gasto'] = $data['tipo_gasto'];
            }
            if (Schema::hasColumn('tesoreria_caja_movimientos', 'beneficiario')) {
                $payload['beneficiario'] = $data['beneficiario'];
            }
            if (Schema::hasColumn('tesoreria_caja_movimientos', 'sede')) {
                $payload['sede'] = $data['sede'];
            }
            if (Schema::hasColumn('tesoreria_caja_movimientos', 'placa_vehiculo')) {
                $payload['placa_vehiculo'] = $data['tipo'] === TesoreriaCajaMovimiento::EGRESO
                    ? $data['placa_vehiculo']
                    : null;
            }
            $mov = TesoreriaCajaMovimiento::query()->create($payload);
            $caja->recalcularSaldo();
            $this->sincronizarEspejoFinanzas($mov->fresh(['caja']), app(BcvRateService::class));
        });

        $etiqueta = $data['tipo'] === TesoreriaCajaMovimiento::INGRESO ? 'Ingreso' : 'Egreso';

        return redirect()->route('tesoreria.caja.index', array_filter([
            'desde' => $request->input('volver_desde'),
            'hasta' => $request->input('volver_hasta'),
            'caja_id' => $request->input('volver_caja_id'),
            'q' => $request->input('volver_q'),
        ]))->with('success', $etiqueta.' registrado.');
    }

    /**
     * Tesorería confirma que recibió (ingreso) o entregó (egreso) el efectivo de Cobranza.
     * Solo entonces se afecta el saldo de la caja.
     */
    public function validarCobranza(Request $request, TesoreriaCajaMovimiento $movimiento): RedirectResponse
    {
        abort_unless(Schema::hasTable('tesoreria_caja_movimientos'), 503);
        abort_unless(Schema::hasColumn('tesoreria_caja_movimientos', 'validado_at'), 503);

        if (! $movimiento->esDeCobranza()) {
            return redirect()->route('tesoreria.caja.index')
                ->withErrors(['movimiento' => 'Solo se validan movimientos de Cobranza.']);
        }
        if ($movimiento->estaValidado()) {
            return redirect()->route('tesoreria.caja.index')
                ->with('success', 'Ese movimiento ya estaba validado.');
        }

        DB::transaction(function () use ($movimiento, $request) {
            /** @var TesoreriaCajaMovimiento $mov */
            $mov = TesoreriaCajaMovimiento::query()->lockForUpdate()->findOrFail($movimiento->id);
            if ($mov->validado_at !== null) {
                return;
            }
            /** @var TesoreriaCaja $caja */
            $caja = TesoreriaCaja::query()->lockForUpdate()->findOrFail($mov->caja_id);
            $delta = $mov->esIngreso() ? (float) $mov->monto : -(float) $mov->monto;
            $nuevo = round((float) $caja->saldo + $delta, 2);
            if ($nuevo < -0.009) {
                throw ValidationException::withMessages([
                    'movimiento' => 'Al validar, la caja quedaría en negativo (saldo actual '.$caja->formatoSaldo().').',
                ]);
            }
            $cambios = [
                'validado_at' => now(),
                'validado_por' => $request->user()?->id,
            ];
            // Si ese día ya se cerró, el movimiento entra con la fecha en que se valida (el día abierto),
            // para no alterar el saldo con el que cerró la caja.
            if ($caja->diaCerrado($mov->fecha)) {
                $cambios['fecha'] = $caja->fechaLibroMinima();
            }
            $mov->update($cambios);
            $caja->recalcularSaldo();
        });

        $msg = $movimiento->esIngreso()
            ? 'Ingreso de Cobranza confirmado: se sumó a la caja.'
            : 'Egreso de Cobranza confirmado: se descontó de la caja.';

        return redirect()->route('tesoreria.caja.index', array_filter([
            'desde' => $request->input('volver_desde'),
            'hasta' => $request->input('volver_hasta'),
            'caja_id' => $request->input('volver_caja_id'),
            'q' => $request->input('volver_q'),
        ]))->with('success', $msg);
    }

    public function destroy(TesoreriaCajaMovimiento $movimiento): RedirectResponse
    {
        abort_unless(Schema::hasTable('tesoreria_caja_movimientos'), 503);

        if ($movimiento->esDeCuadre()) {
            return redirect()->route('tesoreria.caja.index')
                ->withErrors(['movimiento' => 'Ese ingreso viene del cuadre de caja. Reabre el cuadre para quitarlo.']);
        }
        if ($movimiento->esDeCobranza()) {
            return redirect()->route('tesoreria.caja.index')
                ->withErrors(['movimiento' => 'Ese movimiento viene de Cobranza (efectivo). Corrígelo o elimínalo desde Cobranza.']);
        }
        $cajaMov = $movimiento->caja;
        if ($cajaMov && $this->anteriorAlCorte($cajaMov, $movimiento->fecha)) {
            return redirect()->route('tesoreria.caja.index')
                ->withErrors(['movimiento' => 'Ese movimiento es anterior al corte. Se puede consultar, pero no se borra ni cambia el saldo.']);
        }

        DB::transaction(function () use ($movimiento) {
            /** @var TesoreriaCaja $caja */
            $caja = TesoreriaCaja::query()->lockForUpdate()->findOrFail($movimiento->caja_id);
            $this->exigirDiaAbierto($caja, $movimiento->fecha, 'movimiento');
            $delta = $movimiento->esIngreso() ? -$movimiento->monto : $movimiento->monto;
            $nuevo = round((float) $caja->saldo + $delta, 2);
            $this->borrarEspejoFinanzas($movimiento);
            $movimiento->delete();
            $caja->recalcularSaldo();
        });

        return redirect()->route('tesoreria.caja.index')->with('success', 'Movimiento eliminado y saldo actualizado.');
    }

    /**
     * Egresos (e ingresos manuales) de Caja de Tesorería → copia visible en Flujo de Finanzas.
     */
    private function sincronizarEspejoFinanzas(TesoreriaCajaMovimiento $mov, BcvRateService $bcv): void
    {
        if (! Schema::hasTable('flujo_cajas') || ! Schema::hasColumn('flujo_cajas', 'origen')) {
            return;
        }
        if (! Schema::hasColumn('tesoreria_caja_movimientos', 'flujo_caja_id')) {
            return;
        }
        if ($mov->esDeCuadre()) {
            return;
        }

        $caja = $mov->caja;
        $tasa = max(0.0001, (float) $bcv->getRateForToday());
        $esBs = $caja?->esBolivares() ?? true;
        if ($esBs) {
            $montoBs = round((float) $mov->monto, 2);
            $montoUsd = round($montoBs / $tasa, 2);
        } else {
            $montoUsd = round((float) $mov->monto, 2);
            $montoBs = round($montoUsd * $tasa, 2);
        }

        $titular = $esBs ? 'BOLÍVARES' : 'DIVISAS';
        $datos = [
            'fecha' => $mov->fecha->toDateString(),
            'tipo' => $mov->tipo,
            'categoria_egreso' => $mov->esIngreso() ? 'ingresos' : 'egreso_realizado',
            'banco' => 'CAJA PRINCIPAL',
            'titular' => $titular,
            'categoria_cuenta' => 'TESORERÍA',
            'referencia' => $mov->referencia,
            'monto_usd' => $montoUsd,
            'tasa_cambio' => $tasa,
            'diferencial_cambiario' => 0,
            'monto_bs' => $montoBs,
            'comision' => 0,
            'motivo' => mb_substr('Tesorería · Caja · '.$mov->concepto, 0, 255),
            'oculto' => false,
            'origen' => FlujoCaja::ORIGEN_TESORERIA_CAJA,
        ];
        if (Schema::hasColumn('flujo_cajas', 'tipo_gasto')) {
            $datos['tipo_gasto'] = $mov->esIngreso() ? null : ($mov->tipo_gasto ?? null);
        }
        if (Schema::hasColumn('flujo_cajas', 'titular_receptor')) {
            $datos['titular_receptor'] = $mov->beneficiario;
        }
        if (Schema::hasColumn('flujo_cajas', 'sede')) {
            $datos['sede'] = $this->sedeGastoJrz($mov->sede);
        }
        if (Schema::hasColumn('flujo_cajas', 'placa_vehiculo')) {
            $datos['placa_vehiculo'] = $mov->placa_vehiculo;
        }

        $espejo = $mov->flujo_caja_id ? FlujoCaja::query()->find($mov->flujo_caja_id) : null;
        if ($espejo) {
            $espejo->update($datos);
        } else {
            $espejo = FlujoCaja::query()->create($datos);
            $espejo->forceFill(['es_conciliado' => false])->save();
            $mov->forceFill(['flujo_caja_id' => $espejo->id])->saveQuietly();
        }
    }

    private function borrarEspejoFinanzas(TesoreriaCajaMovimiento $mov): void
    {
        if (! $mov->flujo_caja_id || ! Schema::hasTable('flujo_cajas')) {
            return;
        }
        FlujoCaja::query()
            ->whereKey($mov->flujo_caja_id)
            ->where('origen', FlujoCaja::ORIGEN_TESORERIA_CAJA)
            ->delete();
        $mov->forceFill(['flujo_caja_id' => null])->saveQuietly();
    }

    /**
     * Vista previa del cierre de un día (JSON para el modal «Cerrar caja»).
     */
    public function cierrePrevia(Request $request, TesoreriaCajaCierreService $cierres): JsonResponse
    {
        abort_unless($cierres->disponible(), 503, 'Falta migrar la tabla de cierres de caja.');
        $this->asegurarCajas();

        $fecha = $this->fecha($request->query('fecha')) ?? now()->toDateString();
        if ($fecha > now()->toDateString()) {
            $fecha = now()->toDateString();
        }

        $cajas = [];
        foreach ($cierres->previsualizar($fecha) as $p) {
            $cajas[] = [
                'id' => $p['caja']->id,
                'es_bs' => $p['caja']->esBolivares(),
                'ultimo_cierre' => $p['ultimo_cierre'],
            ] + $p['calculo'];
        }

        return response()->json(['fecha' => $fecha, 'cajas' => $cajas]);
    }

    /**
     * Cierra el día en ambas cajas: congela el saldo y lo deja como apertura del día siguiente.
     */
    public function cerrarDia(Request $request, TesoreriaCajaCierreService $cierres): RedirectResponse
    {
        abort_unless($cierres->disponible(), 503, 'Falta migrar la tabla de cierres de caja.');
        $this->asegurarCajas();

        $data = $request->validate([
            'fecha' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'fisico_bs' => ['nullable', 'string', 'max:30'],
            'fisico_usd' => ['nullable', 'string', 'max:30'],
            'fisico_eur' => ['nullable', 'string', 'max:30'],
            'observacion' => ['nullable', 'string', 'max:500'],
        ]);

        try {
            $creados = $cierres->cerrar($data['fecha'], $request->user(), [
                'bs' => $data['fisico_bs'] ?? null,
                'usd' => $data['fisico_usd'] ?? null,
                'eur' => $data['fisico_eur'] ?? null,
            ], $data['observacion'] ?? null);
        } catch (\DomainException $e) {
            return redirect()->route('tesoreria.caja.index')->withInput()->withErrors(['cierre' => $e->getMessage()]);
        }

        $dia = Carbon::parse($data['fecha'])->format('d/m/Y');
        $sig = Carbon::parse($data['fecha'])->addDay()->format('d/m/Y');
        $resumen = $creados->map(function (TesoreriaCajaCierre $c) {
            $caja = $c->caja ?: TesoreriaCaja::query()->find($c->caja_id);
            if ($caja && $caja->esBolivares()) {
                return 'Bs. '.number_format($c->saldo_final, 2, ',', '.');
            }

            return '$'.number_format($c->saldo_final, 2, ',', '.').' · €'.number_format($c->saldo_final_eur, 2, ',', '.');
        })->implode(' | ');

        return redirect()->route('tesoreria.caja.index')
            ->with('success', "Caja cerrada al {$dia}. Saldo de cierre (apertura del {$sig}): {$resumen}.");
    }

    /**
     * Reabre el último día cerrado (código diario de la gerente).
     */
    public function reabrirDia(Request $request, TesoreriaCajaCierreService $cierres): RedirectResponse
    {
        abort_unless($cierres->disponible(), 503, 'Falta migrar la tabla de cierres de caja.');

        $data = $request->validate([
            'fecha' => ['required', 'date_format:Y-m-d'],
            'codigo_gerente' => ['nullable', 'string', 'max:20'],
        ]);

        try {
            $cierres->reabrir($data['fecha'], $request->user(), $data['codigo_gerente'] ?? null);
        } catch (\DomainException $e) {
            return redirect()->route('tesoreria.caja.index')->withErrors(['cierre' => $e->getMessage()]);
        }

        return redirect()->route('tesoreria.caja.index')
            ->with('success', 'Caja reabierta: el '.Carbon::parse($data['fecha'])->format('d/m/Y').' vuelve a estar abierto.');
    }

    /**
     * Datos del cierre para la vista: último cierre, historial reciente y arqueos pendientes.
     *
     * @param  \Illuminate\Support\Collection<int, TesoreriaCaja>  $cajas
     * @return array<string, mixed>
     */
    private function infoCierre($cajas, string $fechaCorte): array
    {
        $info = [
            'disponible' => Schema::hasTable('tesoreria_caja_cierres'),
            'ultimo' => null,
            'primer_cerrable' => null,
            'historial' => collect(),
            'arqueos_pendientes' => 0,
            'hoy_cerrado' => false,
        ];
        if (! $info['disponible']) {
            return $info;
        }

        foreach ($cajas as $caja) {
            $h = $caja->fechaCerradaHasta();
            if ($h !== null && ($info['ultimo'] === null || $h > $info['ultimo'])) {
                $info['ultimo'] = $h;
            }
        }
        $hoy = now()->toDateString();
        $info['hoy_cerrado'] = $info['ultimo'] !== null && $info['ultimo'] >= $hoy;
        $info['primer_cerrable'] = $info['ultimo'] ? Carbon::parse($info['ultimo'])->addDay()->toDateString() : null;

        $info['historial'] = TesoreriaCajaCierre::query()
            ->with(['caja:id,codigo,moneda', 'usuario:id,name'])
            ->orderByDesc('fecha')->orderByDesc('id')
            ->limit(24)
            ->get();

        if (Schema::hasTable('cuadres_caja')) {
            $excluidas = array_map(
                fn ($p) => mb_strtoupper(trim((string) $p), 'UTF-8'),
                array_merge((array) config('cuadre_caja.cajas_ocultas', []), (array) config('cuadre_caja.cajas_sin_efectivo_tesoreria', []))
            );
            $info['arqueos_pendientes'] = CuadreCaja::query()
                ->whereNull('conciliado_at')
                ->where(fn ($q) => $q->whereNull('estado_tesoreria')->orWhere('estado_tesoreria', CuadreCaja::PENDIENTE))
                ->whereDate('fecha_cierre', '>=', $fechaCorte)
                ->get(['descripcion_caja', 'codigo_caja'])
                ->reject(function ($c) use ($excluidas) {
                    $nombre = mb_strtoupper(trim((string) ($c->descripcion_caja ?: $c->codigo_caja)), 'UTF-8');
                    foreach ($excluidas as $p) {
                        if ($p !== '' && str_contains($nombre, $p)) {
                            return true;
                        }
                    }

                    return false;
                })
                ->count();
        }

        return $info;
    }

    /** Un día cerrado no admite altas ni bajas: el saldo con el que cerró no se puede mover. */
    private function exigirDiaAbierto(TesoreriaCaja $caja, mixed $fecha, string $campo): void
    {
        $caja->olvidarCierres();
        if (! $caja->diaCerrado($fecha instanceof \DateTimeInterface ? $fecha : (string) $fecha)) {
            return;
        }

        throw ValidationException::withMessages([
            $campo => 'La caja ya está cerrada hasta el '.Carbon::parse($caja->fechaCerradaHasta())->format('d/m/Y')
                .': no se pueden registrar ni quitar movimientos de un día cerrado. Para corregirlo reabre el cierre con el código de la gerente.',
        ]);
    }

    private function asegurarCajas(): void
    {
        foreach ([
            ['codigo' => TesoreriaCaja::CODIGO_BS, 'nombre' => 'Caja Principal Bolívares', 'moneda' => 'VES', 'orden' => 1],
            ['codigo' => TesoreriaCaja::CODIGO_USD, 'nombre' => 'Caja Principal Divisas', 'moneda' => 'USD', 'orden' => 2],
        ] as $def) {
            TesoreriaCaja::query()->firstOrCreate(
                ['codigo' => $def['codigo']],
                $def + ['saldo' => 0]
            );
        }
    }

    private function anteriorAlCorte(TesoreriaCaja $caja, mixed $fecha): bool
    {
        $corte = $caja->fecha_corte?->toDateString();
        if (! $corte || $fecha === null || $fecha === '') {
            return false;
        }
        $dia = $fecha instanceof \DateTimeInterface
            ? $fecha->format('Y-m-d')
            : substr((string) $fecha, 0, 10);

        return $dia < $corte;
    }

    private function fecha(mixed $valor): ?string
    {
        $valor = trim((string) $valor);
        if ($valor === '' || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $valor)) {
            return null;
        }

        return $valor;
    }

    private function numero(mixed $valor): float
    {
        if ($valor === null || $valor === '') {
            return 0.0;
        }
        if (is_string($valor)) {
            $valor = str_replace([' ', ','], ['', '.'], $valor);
        }

        return (float) $valor;
    }

    /** El depósito de JRZ se guarda como JRZ. */
    private function sedeGastoJrz(mixed $sede): ?string
    {
        $sede = trim((string) $sede);
        if ($sede === '') {
            return null;
        }
        $clave = mb_strtoupper($sede, 'UTF-8');
        $clave = str_replace(['Á', 'É', 'Í', 'Ó', 'Ú'], ['A', 'E', 'I', 'O', 'U'], $clave);
        if ($clave === 'DEPOSITO') {
            return 'JRZ';
        }

        return $clave;
    }
}
