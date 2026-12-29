<?php

namespace App\Http\Controllers;

use App\Models\CuentaPorPagar;
use App\Models\CuentaPorPagarSuite;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\View\View;

class CuentaPorPagarController extends Controller
{
    public function dashboard(Request $request, \App\Services\Finanzas\CuentasPorPagarDashboardService $servicio): View
    {
        $q = fn (string $k, string $def = '') => is_string($request->query($k)) ? $request->query($k) : $def;

        return view('finanzas.cuentas_por_pagar_dashboard', $servicio->armar($q('mes'), $q('origen', 'todas'), $q('moneda', 'USD')) + [
            'puedeEditar' => auth()->user()?->canAccess('finanzas.editar') && ! auth()->user()?->isAuditor(),
        ]);
    }

    public function reporteVencimiento(Request $request, \App\Services\Finanzas\CuentasPorPagarReporteService $s)
    {
        return $this->reporte($request, $s, 'vencimiento', 'reporte_vencimiento');
    }

    public function reporteGeneral(Request $request, \App\Services\Finanzas\CuentasPorPagarReporteService $s)
    {
        return $this->reporte($request, $s, 'general', 'reporte_cuentas_por_pagar');
    }

    private function reporte(Request $request, \App\Services\Finanzas\CuentasPorPagarReporteService $s, string $tipo, string $archivo)
    {
        $q = array_filter($request->query(), 'is_string');
        $r = $s->{$tipo}($q);
        $archivo .= '_'.now()->format('Y-m-d');

        return match ($q['formato'] ?? '') {
            'excel' => response($s->excel($r), 200, [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'Content-Disposition' => 'attachment; filename="'.$archivo.'.xlsx"',
            ]),
            'pdf' => \Barryvdh\DomPDF\Facade\Pdf::loadView('finanzas.pdf.cuentas_por_pagar_reporte', $r)
                ->setPaper('a4', 'landscape')->download($archivo.'.pdf'),
            default => view('finanzas.cuentas_por_pagar_reporte', $r + ['puedeEditar' => $this->puedeEditar()]),
        };
    }

    public function index(): View
    {
        $cuentas_por_pagar = collect();
        if (Schema::hasTable('cuentas_por_pagar')) {
            $cuentas_por_pagar = CuentaPorPagar::query()
                ->with(['pagos' => function ($query) {
                    $query->orderBy('fecha')->orderBy('id');
                }])
                ->enCpp()
                ->when(! CuentaPorPagar::conAceptacion() && Schema::hasColumn('cuentas_por_pagar', 'origen'), function ($q) {
                    $q->where(function ($inner) {
                        $inner->whereNull('origen')
                            ->orWhere('origen', '!=', CuentaPorPagarSuite::ORIGEN_CUENTA);
                    });
                })
                ->orderByRaw("CASE WHEN estado = 'abierta' THEN 0 ELSE 1 END")
                ->orderByDesc('id')
                ->get();
        }

        // Solo el detalle de las facturas de JRZ ya aceptadas.
        $cuentas_suite = collect();
        $suite_synced_at = null;
        $aceptadas = $cuentas_por_pagar->filter->esSuiteJrz()->pluck('id');
        if ($aceptadas->isNotEmpty() && Schema::hasTable('cuentas_por_pagar_suite')) {
            $cuentas_suite = CuentaPorPagarSuite::query()
                ->with([
                    'items',
                    'pagosSuite',
                    'cuentaPorPagar.pagos' => function ($query) {
                        $query->orderBy('fecha')->orderBy('id');
                    },
                ])
                ->whereIn('cuenta_por_pagar_id', $aceptadas)
                ->get();
        }

        $proveedores = collect();
        try {
            $proveedores = DB::table('inventario_v2.productos')
                ->whereNotNull('proveedor')
                ->where('proveedor', '!=', '')
                ->distinct()
                ->orderBy('proveedor')
                ->pluck('proveedor');
        } catch (\Throwable) {
            // Catálogo de proveedores no disponible
        }

        $beneficiariosCxp = $cuentas_por_pagar
            ->pluck('beneficiario')
            ->filter(fn ($nombre) => filled($nombre))
            ->unique()
            ->values();

        $beneficiariosSuite = $cuentas_suite
            ->pluck('proveedor')
            ->filter(fn ($nombre) => filled($nombre))
            ->unique()
            ->values();

        $beneficiarios = $proveedores
            ->merge($beneficiariosCxp)
            ->merge($beneficiariosSuite)
            ->unique()
            ->sort()
            ->values();

        return view('finanzas.cuentas_por_pagar', [
            'cuentas_por_pagar' => $cuentas_por_pagar,
            'cuentas_suite' => $cuentas_suite,
            'suite_synced_at' => $suite_synced_at,
            'tiposGasto' => \App\Models\FinanzasCatalogo::tiposGasto(),
            'sedes' => config('inventario.sedes_locales', []),
            'beneficiarios' => $beneficiarios,
            'puedeEditar' => auth()->user()?->canAccess('finanzas.editar') && ! auth()->user()?->isAuditor(),
        ]);
    }

    /**
     * Abre una cuenta por pagar sin registrar egreso (solo el gasto pendiente).
     */
    public function store(Request $request): RedirectResponse
    {
        if (! Schema::hasTable('cuentas_por_pagar')) {
            return back()->with('error', 'La tabla de cuentas por pagar no está disponible.');
        }

        if (! auth()->user()?->canAccess('finanzas.editar') || auth()->user()?->isAuditor()) {
            abort(403, 'No tienes permiso para abrir cuentas por pagar.');
        }

        $data = $request->validate([
            'fecha' => ['required', 'date'],
            'beneficiario' => ['required', 'string', 'max:255'],
            'tipo_gasto' => ['required', 'string', 'max:255'],
            'motivo' => ['nullable', 'string', 'max:1000'],
            'sede' => ['nullable', 'string', 'max:50'],
            'moneda' => ['required', 'in:USD,BS'],
            'monto_total' => ['required', 'numeric', 'min:0.01'],
        ], [
            'beneficiario.required' => 'Indica el beneficiario.',
            'tipo_gasto.required' => 'Selecciona el tipo de gasto.',
            'monto_total.required' => 'Indica el monto total del gasto.',
            'monto_total.min' => 'El monto total debe ser mayor a cero.',
        ]);

        $total = round((float) $data['monto_total'], 2);

        CuentaPorPagar::query()->create([
            'fecha' => $data['fecha'],
            'beneficiario' => trim($data['beneficiario']),
            'tipo_gasto' => $data['tipo_gasto'],
            'motivo' => trim((string) ($data['motivo'] ?? '')) ?: null,
            'sede' => $this->sedeGastoJrz($data['sede'] ?? null),
            'moneda' => $data['moneda'],
            'monto_total' => $total,
            'monto_pagado' => 0,
            'saldo' => $total,
            'estado' => 'abierta',
            'created_by' => auth()->id(),
        ]);

        return redirect()
            ->route('finanzas.cuentas_por_pagar')
            ->with('success', 'Cuenta por pagar abierta. Aún no se generó ningún egreso; podrás pagarla desde Flujo de Caja.');
    }

    /**
     * Abre Flujo de Caja listo para pagar una FAC Suite JRZ.
     */
    public function pagarSuite(int $id): RedirectResponse
    {
        if (! Schema::hasTable('cuentas_por_pagar_suite')) {
            return back()->with('error', 'Las facturas Suite aún no están disponibles.');
        }

        if (! auth()->user()?->canAccess('finanzas.editar') || auth()->user()?->isAuditor()) {
            abort(403, 'No tienes permiso para pagar cuentas por pagar.');
        }

        $fac = CuentaPorPagarSuite::query()->findOrFail($id);
        $cuenta = $fac->ensureCuentaPorPagar(auth()->id())->fresh();

        if ($cuenta->enTransito()) {
            return redirect()->route('finanzas.cuentas_por_pagar.transito')
                ->with('error', 'Acepta primero la factura '.$fac->numero_documento.' para poder pagarla.');
        }

        if (! $cuenta->estaAbierta()) {
            return redirect()
                ->route('finanzas.cuentas_por_pagar')
                ->with('error', 'Esa factura ya está saldada en la web.');
        }

        return redirect()->route('finanzas.flujo_caja', ['pagar_cuenta' => $cuenta->id]);
    }

    /** Facturas de Suite JRZ pendientes de aceptar. */
    public function transito(): View
    {
        $listo = CuentaPorPagar::conAceptacion() && Schema::hasTable('cuentas_por_pagar_suite');
        $facturas = $listo
            ? CuentaPorPagarSuite::query()->enTransito()->with('cuentaPorPagar')->withSum(['pagosSuite' => fn ($q) => $q->reorder()], 'monto_usd')
                ->orderByDesc('fecha')->orderByDesc('id')->get()
            : collect();

        return view('finanzas.cuentas_por_pagar_transito', [
            'listo' => $listo,
            'facturas' => $facturas,
            'syncedAt' => $listo ? CuentaPorPagarSuite::query()->where('sede', 'JRZ')->max('synced_at') : null,
            'puedeEditar' => $this->puedeEditar(),
        ]);
    }

    public function detalleTransito(int $id)
    {
        $fac = CuentaPorPagarSuite::query()->where('sede', 'JRZ')->with(['items', 'pagosSuite'])->findOrFail($id);

        return response()->json([
            'items' => $fac->items->map(fn ($i) => [$i->articulo, $i->descripcion, (float) $i->cantidad, (float) $i->costo_usd, (float) $i->total_usd]),
            'pagos' => $fac->pagosSuite->map(fn ($p) => [$p->fecha?->format('Y-m-d'), $p->numero_pago, $p->metodo_pago ?: $p->codigo_metodo, $p->referencia, (float) $p->monto_usd]),
        ]);
    }

    /** Pasa una factura en tránsito a CXP. */
    public function aceptar(Request $request, int $id): RedirectResponse
    {
        abort_unless($this->puedeEditar(), 403);
        abort_unless(CuentaPorPagar::conAceptacion(), 404);
        $data = $this->validarCondiciones($request);

        return $this->guardarCondiciones($data, function () use ($id) {
            $fac = CuentaPorPagarSuite::query()->where('sede', 'JRZ')->lockForUpdate()->findOrFail($id);
            if (! $fac->estaAbierta() || $fac->saldoPorPagarUsd() <= 0.01) {
                return [null, 'La factura '.$fac->numero_documento.' no tiene saldo pendiente.'];
            }
            $cuenta = CuentaPorPagar::query()->lockForUpdate()->findOrFail($fac->ensureCuentaPorPagar(auth()->id())->id);
            if (! $cuenta->enTransito()) {
                return [null, 'La factura '.$fac->numero_documento.' ya fue aceptada.'];
            }

            return [$cuenta, null];
        }, 'aceptada y pasada a CXP');
    }

    public function condiciones(Request $request, int $id): RedirectResponse
    {
        abort_unless($this->puedeEditar(), 403);
        abort_unless(CuentaPorPagar::conAceptacion(), 404);

        return $this->guardarCondiciones($this->validarCondiciones($request), function () use ($id) {
            $cuenta = CuentaPorPagar::query()->lockForUpdate()->findOrFail($id);

            return $cuenta->enTransito() || ! $cuenta->estaAbierta()
                ? [null, 'Solo se pueden cambiar las condiciones de una cuenta abierta en CXP.']
                : [$cuenta, null];
        }, 'actualizada');
    }

    public function devolver(int $id): RedirectResponse
    {
        abort_unless($this->puedeEditar(), 403);
        abort_unless(CuentaPorPagar::conAceptacion(), 404);

        return DB::transaction(function () use ($id) {
            $cuenta = CuentaPorPagar::query()->lockForUpdate()->findOrFail($id);
            if (! $cuenta->esSuiteJrz() || $cuenta->pagos()->exists() || ! $cuenta->facturaSuite()->exists()) {
                return back()->with('error', 'Solo se pueden devolver a tránsito las facturas de JRZ que no tienen pagos en la web.');
            }
            $cuenta->forceFill(['aceptada_at' => null, 'aceptada_por' => null, 'descuento' => 0, 'descuento_motivo' => null, 'fecha_pago' => null])->recalcular();

            return back()->with('success', ($cuenta->motivo ?: 'La factura').' volvió a Cuentas en tránsito.');
        });
    }

    private function puedeEditar(): bool
    {
        return (bool) auth()->user()?->canAccess('finanzas.editar') && ! auth()->user()?->isAuditor();
    }

    private function validarCondiciones(Request $request): array
    {
        return $request->validate([
            'tiene_descuento' => ['required', 'in:0,1'],
            'descuento' => ['exclude_unless:tiene_descuento,1', 'required', 'numeric', 'min:0.01'],
            'descuento_motivo' => ['exclude_unless:tiene_descuento,1', 'required', 'string', 'max:255'],
            'tiene_fecha' => ['required', 'in:0,1'],
            'fecha_pago' => ['exclude_unless:tiene_fecha,1', 'required', 'date_format:Y-m-d'],
        ], [
            'tiene_descuento.required' => 'Indica si la factura tiene descuento.',
            'descuento.required' => 'Indica el monto del descuento.',
            'descuento.min' => 'El descuento debe ser mayor a cero.',
            'descuento_motivo.required' => 'Indica el motivo del descuento.',
            'tiene_fecha.required' => 'Indica si hay una fecha para el pago.',
            'fecha_pago.required' => 'Elige la fecha de pago.',
        ]);
    }

    private function guardarCondiciones(array $data, \Closure $buscar, string $accion): RedirectResponse
    {
        return DB::transaction(function () use ($data, $buscar, $accion) {
            [$cuenta, $error] = $buscar();
            if ($error) {
                return back()->with('error', $error);
            }
            $descuento = round((float) ($data['descuento'] ?? 0), 2);
            $anterior = (float) $cuenta->descuento;
            $cuenta->descuento = $descuento;
            if ($descuento > 0 && abs($descuento - $anterior) > 0.001 && $cuenta->disponibleSin() <= 0.01) {
                return back()->with('error', 'El descuento debe ser menor que el saldo de la factura.');
            }
            $cuenta->forceFill([
                'aceptada_at' => $cuenta->aceptada_at ?? now(),
                'aceptada_por' => $cuenta->aceptada_por ?? auth()->id(),
                'descuento_motivo' => $descuento > 0 ? trim($data['descuento_motivo']) : null,
                'fecha_pago' => $data['fecha_pago'] ?? null,
            ])->recalcular();

            return back()->with('success', ($cuenta->motivo ?: $cuenta->beneficiario).': cuenta '.$accion.'.');
        });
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
