<?php

namespace App\Http\Controllers\Nomina;

use App\Http\Controllers\Controller;
use App\Models\Cliente;
use App\Models\Nomina\NominaAuditLog;
use App\Models\Nomina\NominaCargo;
use App\Models\Nomina\NominaComisionAbono;
use App\Models\Nomina\NominaComisionDescuento;
use App\Models\Nomina\NominaEmpleado;
use App\Models\Nomina\NominaEmpresa;
use App\Models\Nomina\NominaLiquidacionComision;
use App\Models\Nomina\NominaSede;
use App\Models\User;
use App\Services\Nomina\AjusteService;
use App\Services\Nomina\AttendanceService;
use App\Services\Nomina\EmpleadoFotoStorage;
use App\Services\Nomina\EmployeeSalesService;
use App\Services\Nomina\EmployeeService;
use App\Services\Nomina\FaltanteCajaService;
use App\Services\Nomina\LoanDiscountPlanService;
use App\Services\Nomina\LoanService;
use App\Services\Nomina\OtherDeductionService;
use App\Services\Nomina\OrganizationService;
use App\Services\Nomina\SalaryAdvanceService;
use App\Services\Nomina\VendedorParecidoService;
use App\Support\SimpleXlsxWriter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Schema;
use Illuminate\View\View;

class EmpleadoController extends Controller
{
    public function __construct(
        private EmployeeService $employees,
        private OrganizationService $organization,
        private LoanService $loans,
        private LoanDiscountPlanService $loanPlans,
        private SalaryAdvanceService $advances,
        private AttendanceService $attendance,
        private EmployeeSalesService $sales,
        private FaltanteCajaService $faltanteCaja,
        private OtherDeductionService $otrasDeducciones,
        private AjusteService $ajustes,
        private EmpleadoFotoStorage $fotos,
    ) {
    }

    public function index(Request $request): View
    {
        $importados = $this->employees->syncFromClientes();

        $query = NominaEmpleado::query()
            ->with(['cliente', 'sedeCatalogo', 'cargoCatalogo', 'empresa', 'supervisor.cliente', 'jefes.cliente'])
            ->withSum([
                'abonosSueldo as adelantos_acumulado' => fn ($q) => $q->whereIn('estado', ['PENDIENTE', 'DESCONTADO']),
            ], 'monto')
            ->join('clientes', 'clientes.id', '=', 'nomina_empleados.cliente_id')
            ->select('nomina_empleados.*')
            ->orderBy('clientes.nombre');

        if ($search = trim((string) $request->query('q', ''))) {
            $query->buscar($search);
        }

        if ($request->filled('sede_id')) {
            $query->where('nomina_empleados.sede_id', $request->query('sede_id'));
        }
        if ($request->filled('empresa_id')) {
            $query->where('nomina_empleados.empresa_id', $request->query('empresa_id'));
        }
        if ($request->filled('cargo_id')) {
            $query->where('nomina_empleados.cargo_id', $request->query('cargo_id'));
        }
        if ($request->filled('supervisor_id')) {
            $query->where('nomina_empleados.supervisor_id', $request->query('supervisor_id'));
        }
        if ($request->filled('estado')) {
            $query->where('nomina_empleados.estado', $request->query('estado'));
        }

        $empleados = $query->paginate(24)->withQueryString();

        return view('nomina.empleados.index', [
            'empleados' => $empleados,
            'ventasHastaHoy' => $this->sales->netosHastaHoy($empleados->getCollection()),
            'quincenaVentas' => $this->advances->quincenaDe(now()),
            'sedes' => NominaSede::query()->ordenCatalogo()->get(),
            'empresas' => NominaEmpresa::query()->orderBy('nombre')->get(),
            'cargos' => NominaCargo::query()->orderBy('nombre')->get(),
            'supervisores' => $this->organization->supervisoresDisponibles(),
            'filters' => $request->only(['q', 'sede_id', 'empresa_id', 'cargo_id', 'supervisor_id', 'estado']),
            'importados' => $importados,
        ]);
    }

    public function reporte(Request $request): Response
    {
        $this->employees->syncFromClientes();

        $query = NominaEmpleado::query()
            ->with(['cliente', 'sedeCatalogo', 'cargoCatalogo'])
            ->join('clientes', 'clientes.id', '=', 'nomina_empleados.cliente_id')
            ->select('nomina_empleados.*')
            ->orderBy('clientes.nombre');

        if ($search = trim((string) $request->query('q', ''))) {
            $query->buscar($search);
        }
        if ($request->filled('sede_id')) {
            $query->where('nomina_empleados.sede_id', $request->query('sede_id'));
        }
        if ($request->filled('empresa_id')) {
            $query->where('nomina_empleados.empresa_id', $request->query('empresa_id'));
        }
        if ($request->filled('cargo_id')) {
            $query->where('nomina_empleados.cargo_id', $request->query('cargo_id'));
        }
        if ($request->filled('supervisor_id')) {
            $query->where('nomina_empleados.supervisor_id', $request->query('supervisor_id'));
        }
        if ($request->filled('estado')) {
            $query->where('nomina_empleados.estado', $request->query('estado'));
        }

        $rows = [[
            'Nombre del empleado',
            'Cédula',
            'Sede o área',
            'Cargo',
            'Estado',
            'Fecha de ingreso',
            'Salario mensual',
        ]];

        foreach ($query->get() as $empleado) {
            $rows[] = [
                $empleado->nombre(),
                $empleado->cedula(),
                $empleado->nombreSede(),
                $empleado->nombreCargo(),
                $empleado->estado === 'ACTIVO' ? 'Activo' : ($empleado->estado === 'INACTIVO' ? 'Inactivo' : (string) $empleado->estado),
                $empleado->fecha_ingreso?->format('d/m/Y') ?: '',
                round((float) $empleado->salario_base, 2),
            ];
        }

        $xlsx = SimpleXlsxWriter::toString(['Empleados' => $rows]);
        $filename = 'reporte_empleados_'.now()->format('Y-m-d').'.xlsx';

        return response($xlsx, 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
        ]);
    }

    public function create(): View
    {
        return view('nomina.empleados.form', $this->formData());
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validated($request);

        $this->validarFoto($request);

        if (! empty($data['cliente_id'])) {
            $existente = NominaEmpleado::query()->where('cliente_id', $data['cliente_id'])->first();
            if ($existente) {
                $this->employees->update($existente, $data);
                $this->aplicarFoto($request, $existente);

                return redirect()
                    ->route('nomina.empleados.show', $existente)
                    ->with('status', 'Ficha laboral actualizada.');
            }
        }

        $empleado = $this->employees->create($data);
        $this->aplicarFoto($request, $empleado);

        return redirect()
            ->route('nomina.empleados.show', $empleado)
            ->with('status', 'Empleado creado.');
    }

    public function show(Request $request, NominaEmpleado $empleado): View|RedirectResponse
    {
        $relaciones = [
            'cliente',
            'user',
            'sedeCatalogo',
            'empresa',
            'cargoCatalogo',
            'supervisor.cliente',
            'supervisor.cargoCatalogo',
            'jefes.cliente',
            'jefes.cargoCatalogo',
            'jefes.sedeCatalogo',
            'vendedores',
            'subordinados.cliente',
            'prestamos.cuotas',
            'prestamos.abonos.usuario',
            'abonosSueldo.creador',
            'inasistencias.creador',
            'horasExtras.creador',
        ];
        if (Schema::hasTable('nomina_deducciones')) {
            $relaciones[] = 'deducciones.creador';
        }
        if (Schema::hasTable('nomina_empleado_ajustes')) {
            $relaciones[] = 'ajustes.creador';
            $relaciones[] = 'ajustes.periodo';
        }
        $empleado->load($relaciones);
        if (! Schema::hasTable('nomina_deducciones')) {
            $empleado->setRelation('deducciones', collect());
        }
        if (! Schema::hasTable('nomina_empleado_ajustes')) {
            $empleado->setRelation('ajustes', collect());
        }

        $tab = $request->query('tab', 'personal');
        if ($tab === 'deducciones') {
            return redirect()->route('nomina.empleados.show', ['empleado' => $empleado, 'tab' => 'ajustes']);
        }
        if ($tab === 'deudas') {
            return redirect()->route('nomina.deudas.show', $empleado);
        }
        if ($tab === 'mercancia') {
            return redirect()->route('nomina.mercancia.index');
        }
        if ($tab === 'comisiones' && ! $empleado->generaComision()) {
            return redirect()->route('nomina.empleados.show', ['empleado' => $empleado, 'tab' => 'personal']);
        }
        $resumenPrestamos = $this->loans->resumenEmpleado($empleado);
        $quincenaActual = $this->advances->quincenaDe(now());
        $ventasResumen = $this->sales->resumen($empleado, $quincenaActual['inicio'], $quincenaActual['fin']);
        $ventasFacturas = $tab === 'ventas'
            ? $this->sales->facturas($empleado, $quincenaActual['inicio'], $quincenaActual['fin'])
            : collect();
        $comisionQuincena = (float) NominaLiquidacionComision::query()
            ->where('empleado_id', $empleado->id)
            ->whereHas('periodo', fn ($query) => $query
                ->whereDate('fecha_inicio', $quincenaActual['inicio']->toDateString())
                ->whereDate('fecha_fin', $quincenaActual['fin']->toDateString()))
            ->sum('total_pagar');
        $liquidaciones = $tab === 'comisiones'
            ? NominaLiquidacionComision::query()
                ->where('empleado_id', $empleado->id)
                ->with('periodo')
                ->orderByDesc('id')
                ->limit(24)
                ->get()
            : collect();
        $abonosComision = $tab === 'comisiones'
            ? NominaComisionAbono::query()->where('empleado_id', $empleado->id)->orderByDesc('fecha')->limit(50)->get()
            : collect();
        $descuentosComision = $tab === 'comisiones'
            ? NominaComisionDescuento::query()->where('empleado_id', $empleado->id)->orderByDesc('fecha')->limit(50)->get()
            : collect();
        $ventaDetalle = null;
        if ($tab === 'ventas' && $request->filled(['fac_sede', 'fac_tipo', 'fac_numero', 'fac_fecha'])) {
            $ventaDetalle = $this->sales->detalle(
                $empleado,
                (string) $request->query('fac_sede'),
                (string) $request->query('fac_tipo'),
                (string) $request->query('fac_numero'),
                (string) $request->query('fac_fecha')
            );
        }
        $historial = NominaAuditLog::query()
            ->where(function ($q) use ($empleado) {
                $q->where(function ($q) use ($empleado) {
                    $q->where('entidad', 'empleado')->where('entidad_id', $empleado->id);
                })->orWhere(function ($q) use ($empleado) {
                    $q->where('entidad', 'prestamo')
                        ->whereIn('entidad_id', $empleado->prestamos->pluck('id')->all() ?: [0]);
                })->orWhere(function ($q) use ($empleado) {
                    $q->where('entidad', 'abono_sueldo')
                        ->whereIn('entidad_id', $empleado->abonosSueldo->pluck('id')->all() ?: [0]);
                })->orWhere(function ($q) use ($empleado) {
                    $q->where('entidad', 'inasistencia')
                        ->whereIn('entidad_id', $empleado->inasistencias->pluck('id')->all() ?: [0]);
                })->orWhere(function ($q) use ($empleado) {
                    $q->where('entidad', 'hora_extra')
                        ->whereIn('entidad_id', $empleado->horasExtras->pluck('id')->all() ?: [0]);
                })->orWhere(function ($q) use ($empleado) {
                    $q->where('entidad', 'faltante_caja')
                        ->whereIn('entidad_id', NominaComisionDescuento::query()
                            ->where('empleado_id', $empleado->id)
                            ->where('tipo', 'FALTANTE')
                            ->pluck('id')
                            ->all() ?: [0]);
                })->orWhere(function ($q) use ($empleado) {
                    $q->where('entidad', 'deduccion')
                        ->whereIn('entidad_id', $empleado->deducciones->pluck('id')->all() ?: [0]);
                })->orWhere(function ($q) use ($empleado) {
                    $q->where('entidad', 'ajuste')
                        ->whereIn('entidad_id', $empleado->ajustes->pluck('id')->all() ?: [0]);
                });
            })
            ->with('user')
            ->orderByDesc('created_at')
            ->limit(100)
            ->get();

        return view('nomina.empleados.show', [
            'empleado' => $empleado,
            'tab' => $tab,
            'resumenPrestamos' => $resumenPrestamos,
            'planesPrestamo' => $this->loanPlans->planesDeEmpleado($empleado, $quincenaActual),
            'abonosPendientes' => $this->advances->pendientesDe($empleado),
            'resumenAdelantos' => $this->advances->resumenEmpleado($empleado),
            'faltanteCajaPendiente' => $this->faltanteCaja->pendienteDe($empleado),
            'resumenDeducciones' => $this->otrasDeducciones->resumenEmpleado($empleado),
            'deduccionesPendientes' => $this->otrasDeducciones->pendientesDe($empleado),
            'resumenAjustes' => $this->ajustes->resumenEmpleado($empleado, $quincenaActual),
            'quincenaActual' => $quincenaActual,
            'asistencia' => $this->attendance->resumenQuincena($empleado),
            'ventasResumen' => $ventasResumen,
            'ventasFacturas' => $ventasFacturas,
            'comisionQuincena' => $comisionQuincena,
            'liquidaciones' => $liquidaciones,
            'abonosComision' => $abonosComision,
            'descuentosComision' => $descuentosComision,
            'ventaDetalle' => $ventaDetalle,
            'historial' => $historial,
        ]);
    }

    public function vendedoresParecidos(Request $request, VendedorParecidoService $parecidos): JsonResponse
    {
        $data = $request->validate([
            'nombre' => ['required', 'string', 'max:255'],
            'empleado_id' => ['nullable', 'integer'],
        ]);

        return response()->json([
            'coincidencias' => $parecidos->buscar(
                $data['nombre'],
                isset($data['empleado_id']) ? (int) $data['empleado_id'] : null
            ),
        ]);
    }

    public function edit(NominaEmpleado $empleado): View
    {
        $empleado->load(['cliente', 'jefes', 'vendedores']);

        return view('nomina.empleados.form', $this->formData($empleado));
    }

    public function update(Request $request, NominaEmpleado $empleado): RedirectResponse
    {
        $data = $this->validated($request);
        $this->validarFoto($request);
        $this->employees->update($empleado, $data);
        $this->aplicarFoto($request, $empleado);

        return redirect()
            ->route('nomina.empleados.show', $empleado)
            ->with('status', 'Empleado actualizado.');
    }

    public function destroy(NominaEmpleado $empleado): RedirectResponse
    {
        if (! $empleado->isActivo()) {
            return redirect()
                ->route('nomina.empleados.show', $empleado)
                ->with('status', 'Ese empleado ya está inactivo.');
        }

        $nombre = $empleado->nombre();
        $this->employees->eliminar($empleado);

        return redirect()
            ->route('nomina.empleados.index', ['estado' => 'INACTIVO'])
            ->with('status', $nombre.' quedó eliminado (inactivo). El historial se conserva.');
    }

    private function validated(Request $request): array
    {
        return $request->validate([
            'cliente_id' => ['nullable', 'integer', 'exists:clientes,id'],
            'cedula' => ['required_without:cliente_id', 'nullable', 'string', 'max:32'],
            'nombre' => ['required_without:cliente_id', 'nullable', 'string', 'max:255'],
            'email' => ['nullable', 'email', 'max:255'],
            'telefono' => ['nullable', 'string', 'max:64'],
            'user_id' => ['nullable', 'integer', 'exists:users,id'],
            'sede_id' => ['nullable', 'integer', 'exists:nomina_sedes,id'],
            'empresa_id' => ['nullable', 'integer', 'exists:nomina_empresas,id'],
            'cargo_id' => ['nullable', 'integer', 'exists:nomina_cargos,id'],
            'supervisor_id' => ['nullable', 'integer', 'exists:nomina_empleados,id'],
            'supervisor_ids' => ['nullable', 'array', 'max:2'],
            'supervisor_ids.*' => ['integer', 'exists:nomina_empleados,id'],
            'salario_base' => ['required', 'numeric', 'min:0'],
            'tipo_salario' => ['required', 'in:MENSUAL,QUINCENAL,SOLO_COMISION'],
            'fecha_ingreso' => ['nullable', 'date'],
            'estado' => ['required', 'in:ACTIVO,INACTIVO'],
            'es_supervisor' => ['nullable', 'boolean'],
            'es_servicio_tecnico' => ['nullable', 'boolean'],
            'exento_retencion_comision' => ['nullable', 'boolean'],
            'modo_comision' => ['nullable', 'in:'.implode(',', array_keys(NominaEmpleado::modosComision()))],
            'codigo_vendedor' => ['nullable', 'string', 'max:255'],
            'codigos_vendedor' => ['nullable', 'array', 'max:3'],
            'codigos_vendedor.*' => ['nullable', 'string', 'max:255'],
        ]) + [
            'es_supervisor' => $request->boolean('es_supervisor'),
            'es_servicio_tecnico' => $request->boolean('es_servicio_tecnico'),
            'exento_retencion_comision' => $request->boolean('exento_retencion_comision'),
        ];
    }

    private function validarFoto(Request $request): void
    {
        $request->validate([
            'foto' => ['nullable', 'file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:10240'],
            'quitar_foto' => ['nullable', 'boolean'],
        ], [
            'foto.image' => 'La foto debe ser una imagen.',
            'foto.mimes' => 'La foto debe ser JPG, PNG o WEBP.',
            'foto.max' => 'La foto no puede pesar más de 10 MB.',
        ]);
    }

    private function aplicarFoto(Request $request, NominaEmpleado $empleado): void
    {
        if (! Schema::hasColumn('nomina_empleados', 'foto_url')) {
            return;
        }

        if ($request->hasFile('foto')) {
            $this->fotos->guardar($empleado, $request->file('foto'));
        } elseif ($request->boolean('quitar_foto')) {
            $this->fotos->quitar($empleado);
        }
    }

    private function formData(?NominaEmpleado $empleado = null): array
    {
        $sedes = NominaSede::query()->where('estado', 'ACTIVO')->ordenCatalogo()->get();
        $supervisores = $this->organization->supervisoresDisponibles($empleado?->id);
        $gerentes = NominaEmpleado::query()
            ->with(['cliente', 'cargoCatalogo', 'sedeCatalogo'])
            ->whereIn('id', $this->organization->idsGerentesActivos($empleado?->id) ?: [0])
            ->get();

        $jefesPorSede = [];
        foreach ($sedes as $sede) {
            $codigo = mb_strtoupper((string) $sede->codigo, 'UTF-8');
            $esAdmin = $codigo === 'ADMINISTRACION' || $codigo === 'ADMINISTRACIÓN';
            $lista = $esAdmin
                ? $gerentes
                : $supervisores->where('sede_id', $sede->id)->take(2)->values();

            $jefesPorSede[(string) $sede->id] = $lista->map(fn (NominaEmpleado $e) => [
                'id' => $e->id,
                'nombre' => $e->nombre(),
                'cargo' => $e->nombreCargo(),
            ])->values()->all();
        }

        return [
            'empleado' => $empleado,
            'sedes' => $sedes,
            'empresas' => NominaEmpresa::query()->where('estado', 'ACTIVO')->orderBy('nombre')->get(),
            'cargos' => NominaCargo::query()->where('estado', 'ACTIVO')->orderBy('nombre')->get(),
            'supervisores' => $supervisores,
            'jefesPorSede' => $jefesPorSede,
            'usuarios' => User::query()->orderBy('name')->get(['id', 'name', 'email', 'role']),
            'clientes' => Cliente::query()->orderBy('nombre')->get(['id', 'cedula', 'nombre']),
        ];
    }
}
