<?php

namespace Tests\Feature\Nomina;

use App\Models\Cliente;
use App\Models\Nomina\NominaComisionDescuento;
use App\Models\Nomina\NominaEmpleado;
use App\Models\Nomina\NominaLiquidacionComision;
use App\Models\Nomina\NominaPeriodo;
use App\Models\Nomina\NominaPrestamoPlan;
use App\Models\Nomina\NominaRegistro;
use App\Models\User;
use App\Services\Nomina\LoanDiscountPlanService;
use App\Services\Nomina\LoanService;
use App\Services\Nomina\PayrollPeriodService;
use Carbon\Carbon;
use Tests\Concerns\CreatesNominaSchema;
use Tests\TestCase;

class PrestamoComisionAplicaTest extends TestCase
{
    use CreatesNominaSchema;

    private User $rrhh;

    private NominaEmpleado $empleado;

    private NominaPeriodo $periodo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpNominaSchema();
        Carbon::setTestNow('2026-12-18 14:00:00');

        $this->rrhh = User::create([
            'name' => 'RRHH Prestamo',
            'email' => 'rrhh-prestamo-comision@test.local',
            'password' => 'password123',
            'role' => User::ROLE_RRHH,
        ]);
        $this->empleado = NominaEmpleado::create([
            'cliente_id' => Cliente::create([
                'cedula' => '19944238',
                'nombre' => 'Francis Prestamo',
            ])->id,
            'salario_base' => 800,
            'tipo_salario' => 'QUINCENAL',
            'estado' => 'ACTIVO',
            'modo_comision' => NominaEmpleado::COMISION_SUPERVISOR_SEDE,
            'fecha_ingreso' => '2025-01-01',
        ]);
        $this->periodo = NominaPeriodo::create([
            'fecha_inicio' => '2026-12-01',
            'fecha_fin' => '2026-12-15',
            'etiqueta' => '01/12/2026 al 15/12/2026',
            'estado' => NominaPeriodo::CALCULADO,
            'tasa_bcv' => 40,
        ]);
        NominaRegistro::create([
            'periodo_id' => $this->periodo->id,
            'empleado_id' => $this->empleado->id,
            'salario_base' => 800,
            'total_comisiones' => 42.28,
            'total_pagar' => 800,
            'observaciones' => json_encode([
                'prestamos_comision' => 0,
                'liquidacion' => [
                    'comision_total' => 46.98,
                    'prestamos' => 0,
                    'total_pagar' => 42.28,
                ],
            ]),
        ]);
        NominaLiquidacionComision::create([
            'periodo_id' => $this->periodo->id,
            'empleado_id' => $this->empleado->id,
            'modo' => NominaEmpleado::COMISION_SUPERVISOR_SEDE,
            'base_total' => 93960,
            'comision_total' => 46.98,
            'abonos' => 0,
            'retencion_pct' => 10,
            'retencion' => 4.70,
            'descuentos' => 0,
            'prestamos' => 0,
            'total_pagar' => 42.28,
            'snapshot' => ['descuentos_lineas' => []],
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_programar_descuento_de_comision_lo_aplica_sin_releer_ventas(): void
    {
        $prestamo = app(LoanService::class)->create($this->empleado, [
            'fecha' => '2026-10-01',
            'monto_original' => 38,
            'motivo' => 'PRESTAMO PERSONAL',
        ], $this->rrhh->id);

        $this->actingAs($this->rrhh)
            ->post(route('nomina.prestamos.cobrar', $this->empleado), [
                'modo' => 'COMISION',
                'fecha' => '2026-12-10',
                'monto' => 38,
                'prestamo_id' => $prestamo->id,
            ])
            ->assertRedirect()
            ->assertSessionHas('status', fn (string $status) => str_contains($status, 'Se descontaron $38.00'));

        $plan = NominaPrestamoPlan::query()->first();
        $this->assertNotNull($plan);
        $this->assertSame(NominaPrestamoPlan::APLICADO, $plan->estado);
        $this->assertSame($this->periodo->id, (int) $plan->nomina_periodo_id);
        $this->assertSame('38.00', number_format((float) $plan->monto, 2, '.', ''));

        $this->assertSame('0.00', number_format((float) $prestamo->fresh()->saldo_pendiente, 2, '.', ''));
        $this->assertSame('PAGADO', $prestamo->fresh()->estado);

        $liq = NominaLiquidacionComision::query()->first();
        $this->assertSame('46.98', number_format((float) $liq->comision_total, 2, '.', ''));
        $this->assertSame('38.00', number_format((float) $liq->prestamos, 2, '.', ''));
        $this->assertSame('4.28', number_format((float) $liq->total_pagar, 2, '.', ''));

        $registro = NominaRegistro::query()->first();
        $this->assertSame('4.28', number_format((float) $registro->total_comisiones, 2, '.', ''));
        $this->assertSame(38.0, (float) ($registro->desglose()['prestamos_comision'] ?? 0));

        $this->assertSame(1, NominaComisionDescuento::query()->where('tipo', 'PRESTAMO')->count());
        $this->assertDatabaseHas('nomina_prestamo_abonos', [
            'prestamo_id' => $prestamo->id,
            'monto' => 38,
            'observacion' => 'Descuento de comisión período #'.$this->periodo->id,
        ]);
    }

    public function test_plan_pendiente_ya_programado_se_puede_aplicar_despues(): void
    {
        $prestamo = app(LoanService::class)->create($this->empleado, [
            'fecha' => '2026-10-01',
            'monto_original' => 38,
        ], $this->rrhh->id);

        app(LoanDiscountPlanService::class)->programarLibreEmpleado(
            $this->empleado,
            38,
            NominaPrestamoPlan::DESTINO_COMISION,
            [
                'inicio' => $this->periodo->fecha_inicio,
                'fin' => $this->periodo->fecha_fin,
                'etiqueta' => $this->periodo->etiqueta,
            ],
            $this->rrhh->id,
            $prestamo->id
        );

        $this->assertSame(NominaPrestamoPlan::PENDIENTE, NominaPrestamoPlan::query()->value('estado'));
        $this->assertSame('42.28', number_format((float) NominaLiquidacionComision::query()->value('total_pagar'), 2, '.', ''));

        $aplicado = app(PayrollPeriodService::class)->aplicarPrestamosComisionSiCalculado(
            $this->empleado,
            [
                'inicio' => $this->periodo->fecha_inicio,
                'fin' => $this->periodo->fecha_fin,
            ],
            $this->rrhh->id
        );

        $this->assertSame(38.0, $aplicado);
        $this->assertSame('4.28', number_format((float) NominaLiquidacionComision::query()->value('total_pagar'), 2, '.', ''));
        $this->assertSame(NominaPrestamoPlan::APLICADO, NominaPrestamoPlan::query()->value('estado'));
    }

    public function test_no_descuenta_si_las_comisiones_ya_estan_pagadas(): void
    {
        $this->periodo->update(['comisiones_pagado_at' => now()]);
        $prestamo = app(LoanService::class)->create($this->empleado, [
            'fecha' => '2026-10-01',
            'monto_original' => 38,
        ], $this->rrhh->id);

        $this->actingAs($this->rrhh)
            ->post(route('nomina.prestamos.cobrar', $this->empleado), [
                'modo' => 'COMISION',
                'fecha' => '2026-12-10',
                'monto' => 38,
                'prestamo_id' => $prestamo->id,
            ])
            ->assertRedirect()
            ->assertSessionHas('status', fn (string $status) => str_contains($status, 'Quedó programado'));

        $this->assertSame(NominaPrestamoPlan::PENDIENTE, NominaPrestamoPlan::query()->value('estado'));
        $this->assertSame('38.00', number_format((float) $prestamo->fresh()->saldo_pendiente, 2, '.', ''));
        $this->assertSame('0.00', number_format((float) NominaLiquidacionComision::query()->value('prestamos'), 2, '.', ''));
        $this->assertSame('42.28', number_format((float) NominaLiquidacionComision::query()->value('total_pagar'), 2, '.', ''));
    }

    public function test_lista_muestra_el_descuento_pendiente_de_la_quincena_de_comision(): void
    {
        $prestamo = app(LoanService::class)->create($this->empleado, [
            'fecha' => '2026-10-01',
            'monto_original' => 38,
        ], $this->rrhh->id);

        app(LoanDiscountPlanService::class)->programarLibreEmpleado(
            $this->empleado,
            38,
            NominaPrestamoPlan::DESTINO_COMISION,
            [
                'inicio' => $this->periodo->fecha_inicio,
                'fin' => $this->periodo->fecha_fin,
                'etiqueta' => $this->periodo->etiqueta,
            ],
            $this->rrhh->id,
            $prestamo->id
        );

        $this->actingAs($this->rrhh)
            ->get(route('nomina.prestamos.index', ['q' => 'Francis']))
            ->assertOk()
            ->assertSee('Francis Prestamo')
            ->assertSee('38.00');
    }
}
