<?php

namespace App\Http\Controllers\Nomina;

use App\Http\Controllers\Controller;
use App\Models\Nomina\NominaPeriodo;
use App\Services\Nomina\OrganizationService;
use Illuminate\View\View;

class EquipoNominaController extends Controller
{
    public function __construct(private OrganizationService $organization)
    {
    }

    public function index(): View
    {
        $ids = $this->organization->idsPersonalACargo(auth()->user(), true);
        $filtro = $ids === [] ? [0] : $ids;
        $aCargoCount = count($this->organization->idsPersonalACargo(auth()->user()));

        $periodos = NominaPeriodo::query()
            ->whereIn('estado', [
                NominaPeriodo::CALCULADO,
                NominaPeriodo::APROBADO,
                NominaPeriodo::PAGADO,
                NominaPeriodo::CERRADO,
            ])
            ->withCount(['registros as equipo_count' => fn ($q) => $q->whereIn('empleado_id', $filtro)])
            ->withSum(['registros as equipo_total' => fn ($q) => $q->whereIn('empleado_id', $filtro)], 'total_pagar')
            ->orderByDesc('fecha_inicio')
            ->get();

        $ficha = $this->organization->empleadoDelUsuario(auth()->user());

        return view('nomina.equipo.index', [
            'periodos' => $periodos,
            'ficha' => $ficha,
            'tieneFicha' => (bool) $ficha,
            'esSupervisor' => (bool) ($ficha?->es_supervisor || ($ficha && $this->organization->esGerente($ficha))),
            'equipoCount' => $aCargoCount,
        ]);
    }

    public function show(NominaPeriodo $periodo): View
    {
        abort_unless(in_array($periodo->estado, [
            NominaPeriodo::CALCULADO,
            NominaPeriodo::APROBADO,
            NominaPeriodo::PAGADO,
            NominaPeriodo::CERRADO,
        ], true), 404);
        abort_unless($periodo->nominaVisibleParaEquipo(), 403);

        $ids = $this->organization->idsPersonalACargo(auth()->user(), true);
        $filtro = $ids === [] ? [0] : $ids;

        $registros = $periodo->registros()
            ->with(['empleado.cliente', 'empleado.sedeCatalogo', 'empleado.cargoCatalogo'])
            ->whereIn('empleado_id', $filtro)
            ->get();

        return view('nomina.equipo.show', [
            'periodo' => $periodo,
            'registros' => $registros,
        ]);
    }

    public function comisiones(NominaPeriodo $periodo): View
    {
        abort_unless(in_array($periodo->estado, [
            NominaPeriodo::CALCULADO,
            NominaPeriodo::APROBADO,
            NominaPeriodo::PAGADO,
            NominaPeriodo::CERRADO,
        ], true), 404);
        abort_unless($periodo->comisionesVisiblesParaEquipo(), 403);

        $ids = $this->organization->idsPersonalACargo(auth()->user(), true);
        $filtro = $ids === [] ? [0] : $ids;

        $liquidaciones = $periodo->liquidacionesComision()
            ->visibles()
            ->with(['empleado.cliente', 'empleado.sedeCatalogo', 'empleado.cargoCatalogo'])
            ->whereIn('empleado_id', $filtro)
            ->orderBy('id')
            ->get();

        return view('nomina.equipo.comisiones', [
            'periodo' => $periodo,
            'liquidaciones' => $liquidaciones,
        ]);
    }
}
