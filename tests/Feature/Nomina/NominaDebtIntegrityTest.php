<?php

namespace Tests\Feature\Nomina;

use App\Models\Cliente;
use App\Models\Nomina\NominaAbonoSueldo;
use App\Models\Nomina\NominaComisionAbono;
use App\Models\Nomina\NominaComisionDescuento;
use App\Models\Nomina\NominaDiaLibre;
use App\Models\Nomina\NominaEmpleado;
use App\Models\Nomina\NominaEmpleadoAjuste;
use App\Models\Nomina\NominaPeriodo;
use App\Models\Nomina\NominaPeriodoExclusion;
use App\Models\Nomina\NominaRegistro;
use App\Models\User;
use App\Services\Nomina\AttendanceService;
use App\Services\Nomina\CommissionSettlementService;
use App\Services\Nomina\FaltanteCajaService;
use App\Services\Nomina\PayrollDebtLedgerService;
use App\Services\Nomina\PayrollPeriodService;
use App\Services\Nomina\SalaryAdvanceService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\CreatesNominaSchema;
use Tests\TestCase;

class NominaDebtIntegrityTest extends TestCase
{
    use CreatesNominaSchema;

    private User $rrhh;
    private NominaEmpleado $empleado;
    private NominaEmpleado $comisionista;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpNominaSchema();

        $this->rrhh = User::create([
            'name' => 'RRHH Deudas',
            'email' => 'deudas@test.local',
            'password' => 'password123',
            'role' => User::ROLE_RRHH,
        ]);
        $this->actingAs($this->rrhh);

        $this->empleado = NominaEmpleado::create([
            'cliente_id' => Cliente::create(['cedula' => '28000001', 'nombre' => 'Sin Comision'])->id,
            'salario_base' => 800,
            'tipo_salario' => 'QUINCENAL',
            'estado' => 'ACTIVO',
            'modo_comision' => NominaEmpleado::COMISION_NINGUNA,
            'cargo' => 'Cajero',
            'fecha_ingreso' => '2025-01-01',
        ]);

        $this->comisionista = NominaEmpleado::create([
            'cliente_id' => Cliente::create(['cedula' => '28000002', 'nombre' => 'Con Comision'])->id,
            'salario_base' => 500,
            'tipo_salario' => 'QUINCENAL',
            'estado' => 'ACTIVO',
            'modo_comision' => NominaEmpleado::COMISION_VENTAS_PROPIAS,
            'fecha_ingreso' => '2025-01-01',
        ]);
    }

    public function test_h1_omitir_seleccion_deja_deuda_pendiente_y_excluida(): void
    {
        $periodo = $this->abrirPeriodo();
        $marcado = NominaComisionDescuento::create([
            'empleado_id' => $this->comisionista->id,
            'fecha' => '2026-08-20',
            'tipo' => 'OTRO',
            'monto' => 15,
            'estado' => 'APLICADO',
            'periodo_id' => $periodo->id,
            'motivo' => 'Marcado',
        ]);
        $omitido = NominaComisionDescuento::create([
            'empleado_id' => $this->comisionista->id,
            'fecha' => '2026-08-20',
            'tipo' => 'OTRO',
            'monto' => 25,
            'estado' => 'APLICADO',
            'periodo_id' => $periodo->id,
            'motivo' => 'Omitido',
        ]);

        $this->post(route('nomina.comisiones.bonos.aplicar', $periodo), [
            'descuento_ids' => [],
            'faltante_ids' => [],
            'ajuste_ids' => [],
            'plan_ids' => [],
            'mercancia_ids' => [],
            'otro_ids' => [$marcado->id],
        ])->assertRedirect();

        $this->assertSame('APLICADO', $marcado->fresh()->estado);
        $this->assertSame('PENDIENTE', $omitido->fresh()->estado);
        $this->assertNull($omitido->fresh()->periodo_id);
        $this->assertDatabaseHas('nomina_periodo_exclusiones', [
            'periodo_id' => $periodo->id,
            'entidad' => NominaPeriodoExclusion::ENTIDAD_COMISION_DESCUENTO,
            'entidad_id' => $omitido->id,
        ]);

        // Reliquidar no debe volver a cobrar el omitido.
        $total = app(CommissionSettlementService::class)->liquidar(
            $periodo,
            $this->comisionista,
            ['total' => 100, 'modo' => NominaEmpleado::COMISION_VENTAS_PROPIAS],
            0
        );
        $this->assertSame('PENDIENTE', $omitido->fresh()->estado);
        $this->assertLessThan(25, (float) $total->descuentos);
    }

    public function test_h2_anular_deduccion_restaura_pendiente_no_cancela(): void
    {
        $periodo = $this->abrirPeriodo();
        $item = NominaComisionDescuento::create([
            'empleado_id' => $this->comisionista->id,
            'fecha' => '2026-08-20',
            'tipo' => 'OTRO',
            'monto' => 40,
            'estado' => 'APLICADO',
            'periodo_id' => $periodo->id,
        ]);

        $this->post(route('nomina.comisiones.deducciones.anular', [$periodo, $this->comisionista]), [
            'origen' => 'comision_descuento',
            'id' => $item->id,
        ])->assertOk()->assertJson(['ok' => true]);

        $this->assertSame('PENDIENTE', $item->fresh()->estado);
        $this->assertNull($item->fresh()->periodo_id);
        $this->assertDatabaseHas('nomina_periodo_exclusiones', [
            'periodo_id' => $periodo->id,
            'entidad_id' => $item->id,
        ]);
    }

    public function test_h2_anular_en_periodo_pagado_requiere_reversion(): void
    {
        $periodo = $this->abrirPeriodo();
        $periodo->update(['estado' => NominaPeriodo::PAGADO]);
        $item = NominaComisionDescuento::create([
            'empleado_id' => $this->comisionista->id,
            'fecha' => '2026-08-20',
            'tipo' => 'OTRO',
            'monto' => 10,
            'estado' => 'APLICADO',
            'periodo_id' => $periodo->id,
        ]);

        $this->post(route('nomina.comisiones.deducciones.anular', [$periodo, $this->comisionista]), [
            'origen' => 'comision_descuento',
            'id' => $item->id,
        ])->assertStatus(422);

        $this->assertSame('APLICADO', $item->fresh()->estado);
    }

    public function test_h3_recalcular_comisiones_no_reabre_faltante_nomina(): void
    {
        $periodo = $this->abrirPeriodo();
        app(FaltanteCajaService::class)->create($this->empleado, [
            'fecha' => '2026-08-20',
            'monto' => 40,
            'motivo' => 'Faltante',
        ], $this->rrhh->id);
        app(FaltanteCajaService::class)->descontarDeCuenta(
            $this->empleado->fresh(),
            40,
            $this->rrhh->id,
            null,
            '2026-08-20',
            NominaComisionDescuento::DESTINO_NOMINA
        );

        app(PayrollPeriodService::class)->calcular($periodo, $this->rrhh->id);
        $faltante = NominaComisionDescuento::query()
            ->where('empleado_id', $this->empleado->id)
            ->where('tipo', 'FALTANTE')
            ->where('destino', NominaComisionDescuento::DESTINO_NOMINA)
            ->firstOrFail();
        $this->assertSame('APLICADO', $faltante->estado);
        $this->assertEquals(40.0, (float) NominaRegistro::query()->where('empleado_id', $this->empleado->id)->value('total_deducciones'));

        app(PayrollPeriodService::class)->recalcularComisiones($periodo, $this->rrhh->id);

        $faltante->refresh();
        $this->assertSame('APLICADO', $faltante->estado);
        $this->assertSame((int) $periodo->id, (int) $faltante->periodo_id);

        // Segundo cálculo de nómina no debe duplicar (sigue APLICADO, no vuelve a PENDIENTE).
        app(PayrollPeriodService::class)->recalcular($periodo, $this->rrhh->id);
        $this->assertEquals(40.0, (float) NominaRegistro::query()->where('empleado_id', $this->empleado->id)->value('total_deducciones'));
        $this->assertSame(1, NominaComisionDescuento::query()
            ->where('empleado_id', $this->empleado->id)
            ->where('tipo', 'FALTANTE')
            ->where('estado', 'APLICADO')
            ->count());
    }

    public function test_h4_abono_fuera_de_rango_no_desaparece_y_se_puede_asignar(): void
    {
        $periodo = $this->abrirPeriodo();
        $dentro = NominaComisionAbono::create([
            'empleado_id' => $this->comisionista->id,
            'fecha' => '2026-08-20',
            'monto' => 10,
            'estado' => 'PENDIENTE',
            'motivo' => 'Dentro',
        ]);
        $fuera = NominaComisionAbono::create([
            'empleado_id' => $this->comisionista->id,
            'fecha' => '2026-07-01',
            'monto' => 50,
            'estado' => 'PENDIENTE',
            'motivo' => 'Fuera',
        ]);

        $ledger = app(PayrollDebtLedgerService::class);
        $huerfanos = $ledger->abonosComisionHuerfanos($periodo);
        $this->assertTrue($huerfanos->contains('id', $fuera->id));
        $this->assertFalse($huerfanos->contains('id', $dentro->id));

        $ledger->asignarAbonoAPeriodo($fuera, $periodo, $this->rrhh->id);
        $liq = app(CommissionSettlementService::class)->liquidar(
            $periodo,
            $this->comisionista,
            ['total' => 100, 'modo' => NominaEmpleado::COMISION_VENTAS_PROPIAS],
            0
        );
        $this->assertEquals(60.0, (float) $liq->abonos);
        $this->assertSame('APLICADO', $fuera->fresh()->estado);
        $this->assertSame('APLICADO', $dentro->fresh()->estado);

        // Reliquidar no duplica montos de abono.
        app(CommissionSettlementService::class)->limpiarPeriodo($periodo);
        $liq2 = app(CommissionSettlementService::class)->liquidar(
            $periodo,
            $this->comisionista,
            ['total' => 100, 'modo' => NominaEmpleado::COMISION_VENTAS_PROPIAS],
            0
        );
        $this->assertEquals(60.0, (float) $liq2->abonos);
        $this->assertSame(2, NominaComisionAbono::query()->where('estado', 'APLICADO')->count());
    }

    public function test_h5_no_cancela_adelanto_exportado_txt(): void
    {
        $abono = app(SalaryAdvanceService::class)->create($this->empleado, [
            'fecha' => '2026-08-20',
            'monto' => 30,
            'motivo' => 'Adelanto',
        ], $this->rrhh->id);
        $abono->update(['txt_exportado_at' => now()]);

        $this->expectException(ValidationException::class);
        app(SalaryAdvanceService::class)->cancelar($abono->fresh(), 'Intento indebido');
    }

    public function test_h6_dia_libre_aprobado_no_es_inasistencia(): void
    {
        NominaDiaLibre::create([
            'empleado_id' => $this->empleado->id,
            'fecha' => '2026-08-20',
            'estado' => NominaDiaLibre::APROBADO,
            'creado_por' => $this->rrhh->id,
            'aprobado_por' => $this->rrhh->id,
            'aprobado_at' => now(),
        ]);

        $this->expectException(ValidationException::class);
        app(AttendanceService::class)->registrarInasistencia($this->empleado, [
            'fecha' => '2026-08-20',
            'cantidad' => 1,
            'motivo' => 'Falta',
        ], $this->rrhh->id);
    }

    public function test_h6_dia_libre_pendiente_o_rechazado_no_bloquea_inasistencia(): void
    {
        NominaDiaLibre::create([
            'empleado_id' => $this->empleado->id,
            'fecha' => '2026-08-21',
            'estado' => NominaDiaLibre::PENDIENTE,
            'creado_por' => $this->rrhh->id,
        ]);
        NominaDiaLibre::create([
            'empleado_id' => $this->empleado->id,
            'fecha' => '2026-08-22',
            'estado' => NominaDiaLibre::RECHAZADO,
            'creado_por' => $this->rrhh->id,
        ]);

        $a = app(AttendanceService::class)->registrarInasistencia($this->empleado, [
            'fecha' => '2026-08-21',
            'cantidad' => 1,
        ], $this->rrhh->id);
        $b = app(AttendanceService::class)->registrarInasistencia($this->empleado, [
            'fecha' => '2026-08-22',
            'cantidad' => 1,
        ], $this->rrhh->id);

        $this->assertSame('PENDIENTE', $a->estado);
        $this->assertSame('PENDIENTE', $b->estado);
    }

    public function test_h7_cerrar_bloquea_si_hay_faltante_sin_decision(): void
    {
        $periodo = $this->abrirPeriodo();
        app(FaltanteCajaService::class)->create($this->empleado, [
            'fecha' => '2026-08-20',
            'monto' => 40,
            'motivo' => 'Sin decisión',
        ], $this->rrhh->id);
        app(PayrollPeriodService::class)->calcular($periodo, $this->rrhh->id);
        $periodo->update(['estado' => NominaPeriodo::PAGADO]);

        $this->post(route('nomina.periodos.cerrar', $periodo))
            ->assertRedirect()
            ->assertSessionHasErrors('faltantes');
        $this->assertSame(NominaPeriodo::PAGADO, $periodo->fresh()->estado);
    }

    public function test_descuento_parcial_conserva_saldo(): void
    {
        app(FaltanteCajaService::class)->create($this->empleado, [
            'fecha' => '2026-08-20',
            'monto' => 40,
            'motivo' => 'Deuda',
        ], $this->rrhh->id);

        app(FaltanteCajaService::class)->descontarDeCuenta(
            $this->empleado->fresh(),
            20,
            $this->rrhh->id,
            null,
            '2026-08-20',
            NominaComisionDescuento::DESTINO_NOMINA
        );

        $lineas = NominaComisionDescuento::query()
            ->where('empleado_id', $this->empleado->id)
            ->where('tipo', 'FALTANTE')
            ->where('estado', 'PENDIENTE')
            ->get();
        $this->assertEqualsWithDelta(40.0, (float) $lineas->sum('monto'), 0.01);
        $this->assertTrue($lineas->contains(fn ($l) => (float) $l->monto === 20.0 && $l->decision === NominaComisionDescuento::DECISION_DESCONTAR));
        $this->assertTrue($lineas->contains(fn ($l) => (float) $l->monto === 20.0 && in_array($l->decision, [NominaComisionDescuento::DECISION_PENDIENTE, null], true)));
    }

    private function abrirPeriodo(): NominaPeriodo
    {
        return app(PayrollPeriodService::class)->abrir('2026-08-20', $this->rrhh->id);
    }
}
