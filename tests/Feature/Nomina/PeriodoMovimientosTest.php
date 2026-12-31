<?php

namespace Tests\Feature\Nomina;

use App\Models\Cliente;
use App\Models\Nomina\NominaAbonoSueldo;
use App\Models\Nomina\NominaEmpleado;
use App\Models\Nomina\NominaEmpleadoAjuste;
use App\Models\Nomina\NominaHoraExtra;
use App\Models\Nomina\NominaInasistencia;
use App\Models\Nomina\NominaPeriodo;
use App\Models\User;
use Tests\Concerns\CreatesNominaSchema;
use Tests\TestCase;

class PeriodoMovimientosTest extends TestCase
{
    use CreatesNominaSchema;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpNominaSchema();
    }

    public function test_registra_horas_ias_adelanto_y_bono_en_la_quincena(): void
    {
        [$user, $empleado, $periodo] = $this->escena();

        $this->actingAs($user)->post(route('nomina.periodos.movimientos.store', $periodo), [
            'concepto' => 'extras',
            'empleado_id' => $empleado->id,
            'unidad' => 'DIAS',
            'horas' => 1,
            'motivo' => 'Feriado',
        ])->assertRedirect(route('nomina.periodos.show', ['periodo' => $periodo, 'ajuste' => 'extras']));

        $this->actingAs($user)->post(route('nomina.periodos.movimientos.store', $periodo), [
            'concepto' => 'ias',
            'empleado_id' => $empleado->id,
            'cantidad' => 1,
            'motivo' => 'Falta',
        ])->assertRedirect(route('nomina.periodos.show', ['periodo' => $periodo, 'ajuste' => 'ias']));

        $this->actingAs($user)->post(route('nomina.periodos.movimientos.store', $periodo), [
            'concepto' => 'adelanto',
            'empleado_id' => $empleado->id,
            'monto' => 40,
            'motivo' => 'Adelanto',
        ])->assertRedirect(route('nomina.periodos.show', ['periodo' => $periodo, 'ajuste' => 'adelantos']));

        $this->actingAs($user)->post(route('nomina.periodos.movimientos.store', $periodo), [
            'concepto' => 'bono',
            'empleado_id' => $empleado->id,
            'monto' => 25,
            'motivo' => 'Bono de nómina',
        ])->assertRedirect(route('nomina.periodos.show', ['periodo' => $periodo, 'ajuste' => 'bonos']));

        $this->assertSame(1, NominaHoraExtra::query()->count());
        $this->assertSame('DIAS', NominaHoraExtra::query()->first()->unidad);
        $this->assertSame(1, NominaInasistencia::query()->count());
        $this->assertSame(1, NominaAbonoSueldo::query()->count());
        $bono = NominaEmpleadoAjuste::query()->first();
        $this->assertSame(NominaEmpleadoAjuste::TIPO_BONIFICACION, $bono->tipo);
        $this->assertSame(NominaEmpleadoAjuste::DESTINO_NOMINA, $bono->destino);
    }

    public function test_aplicar_seleccion_quita_el_adelanto_desmarcado(): void
    {
        [$user, $empleado, $periodo] = $this->escena();
        $queda = NominaAbonoSueldo::create([
            'empleado_id' => $empleado->id,
            'fecha' => '2026-10-10',
            'monto' => 10,
            'quincena_inicio' => '2026-10-01',
            'quincena_fin' => '2026-10-15',
            'etiqueta' => '01/10/2026 al 15/10/2026',
            'estado' => 'PENDIENTE',
            'motivo' => 'Se queda',
        ]);
        $sale = NominaAbonoSueldo::create([
            'empleado_id' => $empleado->id,
            'fecha' => '2026-10-11',
            'monto' => 20,
            'quincena_inicio' => '2026-10-01',
            'quincena_fin' => '2026-10-15',
            'etiqueta' => '01/10/2026 al 15/10/2026',
            'estado' => 'PENDIENTE',
            'motivo' => 'Sale',
        ]);

        $this->actingAs($user)->post(route('nomina.periodos.movimientos.aplicar', $periodo), [
            'tab' => 'adelantos',
            'adelanto_ids' => [$queda->id],
        ])->assertRedirect(route('nomina.periodos.show', ['periodo' => $periodo, 'ajuste' => 'adelantos']));

        $this->assertSame('PENDIENTE', $queda->fresh()->estado);
        // Omitir no cancela la deuda: queda pendiente y excluida de esta quincena.
        $this->assertSame('PENDIENTE', $sale->fresh()->estado);
        $this->assertNull($sale->fresh()->nomina_periodo_id);
        $this->assertDatabaseHas('nomina_periodo_exclusiones', [
            'periodo_id' => $periodo->id,
            'entidad' => 'abono_sueldo',
            'entidad_id' => $sale->id,
        ]);
    }

    public function test_registrar_en_calculado_no_recalcula_hasta_aplicar(): void
    {
        [$user, $empleado, $periodo] = $this->escena();
        $periodo->update(['estado' => NominaPeriodo::CALCULADO, 'calculado_at' => now()]);
        \App\Models\Nomina\NominaRegistro::create([
            'periodo_id' => $periodo->id,
            'empleado_id' => $empleado->id,
            'salario_base' => 600,
            'total_comisiones' => 0,
            'total_bonificaciones' => 0,
            'total_otros_ingresos' => 0,
            'total_deducciones' => 0,
            'total_ajustes' => 0,
            'total_pagar' => 600,
            'observaciones' => json_encode(['prestamos' => 0, 'prestamos_comision' => 0, 'horas_extras' => 0]),
        ]);

        $this->actingAs($user)->post(route('nomina.periodos.movimientos.store', $periodo), [
            'concepto' => 'extras',
            'empleado_id' => $empleado->id,
            'unidad' => 'HORAS',
            'horas' => 3,
            'motivo' => 'Extra pendiente',
        ])->assertRedirect();

        $extra = NominaHoraExtra::query()->firstOrFail();
        $this->assertSame('PENDIENTE', $extra->estado);
        $this->assertNull($extra->nomina_periodo_id);
        $this->assertEquals(0.0, (float) \App\Models\Nomina\NominaRegistro::query()->where('empleado_id', $empleado->id)->value('total_otros_ingresos'));

        $this->actingAs($user)->post(route('nomina.periodos.movimientos.aplicar', $periodo), [
            'tab' => 'extras',
            'extra_ids' => [$extra->id],
        ])->assertRedirect();

        $this->assertSame('APLICADO', $extra->fresh()->estado);
        $this->assertSame($periodo->id, $extra->fresh()->nomina_periodo_id);
        $this->assertGreaterThan(0, (float) \App\Models\Nomina\NominaRegistro::query()->where('empleado_id', $empleado->id)->value('total_otros_ingresos'));
    }

    public function test_destildar_hora_extra_en_calculado_no_la_vuelve_a_aplicar(): void
    {
        [$user, $empleado, $periodo] = $this->escena();
        $periodo->update(['estado' => NominaPeriodo::CALCULADO, 'calculado_at' => now()]);

        $queda = NominaHoraExtra::create([
            'empleado_id' => $empleado->id,
            'fecha' => '2026-10-10',
            'unidad' => 'HORAS',
            'horas' => 2,
            'valor_unitario' => 1,
            'monto' => 2,
            'quincena_inicio' => '2026-10-01',
            'quincena_fin' => '2026-10-15',
            'etiqueta' => '01/10/2026 al 15/10/2026',
            'estado' => 'APLICADO',
            'nomina_periodo_id' => $periodo->id,
            'motivo' => 'Se queda',
        ]);
        $sale = NominaHoraExtra::create([
            'empleado_id' => $empleado->id,
            'fecha' => '2026-10-11',
            'unidad' => 'HORAS',
            'horas' => 5,
            'valor_unitario' => 1,
            'monto' => 5,
            'quincena_inicio' => '2026-10-01',
            'quincena_fin' => '2026-10-15',
            'etiqueta' => '01/10/2026 al 15/10/2026',
            'estado' => 'APLICADO',
            'nomina_periodo_id' => $periodo->id,
            'motivo' => 'Sale',
        ]);

        $this->actingAs($user)->post(route('nomina.periodos.movimientos.aplicar', $periodo), [
            'tab' => 'extras',
            'extra_ids' => [$queda->id],
        ])->assertRedirect(route('nomina.periodos.show', ['periodo' => $periodo, 'ajuste' => 'extras']));

        $this->assertSame('APLICADO', $queda->fresh()->estado);
        $this->assertSame($periodo->id, $queda->fresh()->nomina_periodo_id);
        $this->assertSame('PENDIENTE', $sale->fresh()->estado);
        $this->assertNull($sale->fresh()->nomina_periodo_id);
        $this->assertDatabaseHas('nomina_periodo_exclusiones', [
            'periodo_id' => $periodo->id,
            'entidad' => 'hora_extra',
            'entidad_id' => $sale->id,
        ]);

        $this->actingAs($user)
            ->get(route('nomina.periodos.show', ['periodo' => $periodo, 'ajuste' => 'extras']))
            ->assertOk()
            ->assertSee('Se queda')
            ->assertDontSee('Sale');
    }

    public function test_destildar_deduccion_en_calculado_no_la_vuelve_a_aplicar(): void
    {
        [$user, $empleado, $periodo] = $this->escena();
        $periodo->update(['estado' => NominaPeriodo::CALCULADO, 'calculado_at' => now()]);
        \App\Models\Nomina\NominaRegistro::create([
            'periodo_id' => $periodo->id,
            'empleado_id' => $empleado->id,
            'salario_base' => 600,
            'total_comisiones' => 0,
            'total_bonificaciones' => 0,
            'total_otros_ingresos' => 0,
            'total_deducciones' => 35,
            'total_ajustes' => -35,
            'total_pagar' => 565,
            'observaciones' => json_encode(['deducciones_ajuste_nomina' => 35, 'prestamos' => 0]),
        ]);

        $deduccion = NominaEmpleadoAjuste::create([
            'empleado_id' => $empleado->id,
            'fecha' => '2026-10-10',
            'tipo' => NominaEmpleadoAjuste::TIPO_DEDUCCION,
            'destino' => NominaEmpleadoAjuste::DESTINO_NOMINA,
            'monto' => 35,
            'quincena_inicio' => '2026-10-01',
            'quincena_fin' => '2026-10-15',
            'etiqueta' => '01/10/2026 al 15/10/2026',
            'estado' => NominaEmpleadoAjuste::APLICADO,
            'nomina_periodo_id' => $periodo->id,
            'motivo' => 'ANTICIPO',
        ]);

        $this->actingAs($user)->post(route('nomina.periodos.movimientos.aplicar', $periodo), [
            'tab' => 'deducciones',
        ])->assertRedirect(route('nomina.periodos.show', ['periodo' => $periodo, 'ajuste' => 'deducciones']));

        $this->assertSame(NominaEmpleadoAjuste::PENDIENTE, $deduccion->fresh()->estado);
        $this->assertNull($deduccion->fresh()->nomina_periodo_id);
        $this->assertDatabaseHas('nomina_periodo_exclusiones', [
            'periodo_id' => $periodo->id,
            'entidad' => 'ajuste',
            'entidad_id' => $deduccion->id,
        ]);

        $registro = \App\Models\Nomina\NominaRegistro::query()->where('empleado_id', $empleado->id)->firstOrFail();
        $this->assertEquals(0.0, (float) $registro->total_deducciones);
        $this->assertEquals(600.0, (float) $registro->total_pagar);
        $this->assertEquals(0.0, (float) ($registro->desglose()['deducciones_ajuste_nomina'] ?? -1));

        app(\App\Services\Nomina\PayrollPeriodService::class)->recalcularEmpleados($periodo->fresh(), [$empleado->id], null);

        $this->assertSame(NominaEmpleadoAjuste::PENDIENTE, $deduccion->fresh()->estado);
        $this->assertNull($deduccion->fresh()->nomina_periodo_id);
        $registro = \App\Models\Nomina\NominaRegistro::query()->where('empleado_id', $empleado->id)->firstOrFail();
        $this->assertEquals(0.0, (float) ($registro->desglose()['deducciones_ajuste_nomina'] ?? -1));
        $this->assertEquals(600.0, (float) $registro->total_pagar);

        app(\App\Services\Nomina\PayrollPeriodService::class)->recalcular($periodo->fresh(), null);

        $this->assertSame(NominaEmpleadoAjuste::PENDIENTE, $deduccion->fresh()->estado);
        $this->assertNull($deduccion->fresh()->nomina_periodo_id);
        $registro = \App\Models\Nomina\NominaRegistro::query()->where('empleado_id', $empleado->id)->firstOrFail();
        $this->assertEquals(0.0, (float) ($registro->desglose()['deducciones_ajuste_nomina'] ?? -1));
        $this->assertEquals(600.0, (float) $registro->total_pagar);
    }

    public function test_la_pagina_muestra_los_apartados_del_ajuste(): void
    {
        [$user, , $periodo] = $this->escena();

        $this->actingAs($user)
            ->get(route('nomina.periodos.show', $periodo))
            ->assertOk()
            ->assertSee('Ajustes de la quincena')
            ->assertSee('Horas extras')
            ->assertSee('IAS')
            ->assertSee('Adelantos')
            ->assertSee('Bonificaciones')
            ->assertSee('Deducciones')
            ->assertSee('Totales por sede y área');
    }

    /**
     * @return array{0: User, 1: NominaEmpleado, 2: NominaPeriodo}
     */
    private function escena(): array
    {
        $user = User::create([
            'name' => 'RRHH Mov',
            'email' => 'rrhh-mov-'.uniqid().'@test.local',
            'password' => 'password123',
            'role' => User::ROLE_RRHH,
        ]);
        $cliente = Cliente::create([
            'cedula' => (string) random_int(41000000, 41999999),
            'nombre' => 'Luis Nomina',
        ]);
        $empleado = NominaEmpleado::create([
            'cliente_id' => $cliente->id,
            'salario_base' => 600,
            'tipo_salario' => 'QUINCENAL',
            'estado' => 'ACTIVO',
            'modo_comision' => NominaEmpleado::COMISION_NINGUNA,
            'fecha_ingreso' => '2025-01-01',
        ]);
        $periodo = NominaPeriodo::create([
            'fecha_inicio' => '2026-10-01',
            'fecha_fin' => '2026-10-15',
            'etiqueta' => '01/10/2026 al 15/10/2026',
            'estado' => NominaPeriodo::ABIERTO,
            'tasa_bcv' => 40,
        ]);

        return [$user, $empleado, $periodo];
    }
}
