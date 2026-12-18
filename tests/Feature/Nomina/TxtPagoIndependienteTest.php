<?php

namespace Tests\Feature\Nomina;

use App\Models\Cliente;
use App\Models\Nomina\NominaEmpleado;
use App\Models\Nomina\NominaEmpleadoAjuste;
use App\Models\Nomina\NominaEmpresa;
use App\Models\Nomina\NominaLiquidacionComision;
use App\Models\Nomina\NominaPeriodo;
use App\Models\Nomina\NominaRegistro;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Tests\Concerns\CreatesNominaSchema;
use Tests\TestCase;

class TxtPagoIndependienteTest extends TestCase
{
    use CreatesNominaSchema;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpNominaSchema();
        Cache::put('tasa_bcv_'.now()->toDateString(), 40, 3600);
    }

    public function test_txt_de_nomina_marca_pagada_la_nomina_y_deja_pendientes_las_comisiones(): void
    {
        [$user, $periodo, $empleado, $empresa] = $this->escena();

        $this->actingAs($user)
            ->get(route('nomina.periodos.banco', [$periodo, $empresa]))
            ->assertOk();

        $periodo->refresh();
        $this->assertSame(NominaPeriodo::PAGADO, $periodo->estado);
        $this->assertNotNull($periodo->pagado_at);
        $this->assertNull($periodo->comisiones_pagado_at);
        $this->assertTrue($periodo->nominaVisibleParaEquipo());
        $this->assertFalse($periodo->comisionesVisiblesParaEquipo());
        $this->assertTrue($periodo->comisionesEditables());

        $this->get(route('nomina.comisiones.index'))
            ->assertOk()
            ->assertSee('PAGADO')
            ->assertSee('PENDIENTES');

        $this->get(route('nomina.comisiones.show', $periodo))
            ->assertOk()
            ->assertSee('Nómina:')
            ->assertSee('PENDIENTES')
            ->assertSee('com-bono-celda', false);

        $this->postJson(route('nomina.comisiones.bonos.agregar', [$periodo, $empleado]), [
            'monto' => 5,
            'motivo' => 'Bono después del TXT de nómina',
        ])->assertOk()->assertJsonPath('ok', true);

        $this->post(route('nomina.periodos.movimientos.store', $periodo), [
            'concepto' => 'bono',
            'empleado_id' => $empleado->id,
            'monto' => 10,
            'motivo' => 'No debe entrar en nómina pagada',
        ])->assertRedirect()->assertSessionHasErrors('estado');
    }

    public function test_txt_de_comisiones_marca_pagadas_las_comisiones_y_deja_la_nomina_igual(): void
    {
        [$user, $periodo, $empleado, $empresa] = $this->escena();

        $this->actingAs($user)
            ->get(route('nomina.comisiones.banco', [$periodo, $empresa]))
            ->assertOk();

        $periodo->refresh();
        $this->assertSame(NominaPeriodo::CALCULADO, $periodo->estado);
        $this->assertNull($periodo->pagado_at);
        $this->assertNotNull($periodo->comisiones_pagado_at);
        $this->assertFalse($periodo->nominaVisibleParaEquipo());
        $this->assertTrue($periodo->comisionesVisiblesParaEquipo());
        $this->assertFalse($periodo->comisionesEditables());

        $this->get(route('nomina.comisiones.index'))
            ->assertOk()
            ->assertSee('CALCULADO')
            ->assertSee('PAGADAS');

        $this->get(route('nomina.comisiones.show', $periodo))
            ->assertOk()
            ->assertSee('PAGADAS')
            ->assertDontSee('data-url-agregar="', false)
            ->assertSee('$9.00');

        $this->from(route('nomina.comisiones.show', $periodo))
            ->post(route('nomina.comisiones.ajustes.store', $periodo), [
                'concepto' => 'bono',
                'empleado_id' => $empleado->id,
                'monto' => 5,
                'motivo' => 'No debe entrar tras TXT de comisiones',
            ])
            ->assertRedirect(route('nomina.comisiones.show', ['periodo' => $periodo, 'ajuste' => 'bonos']))
            ->assertSessionHasErrors('estado');

        $this->assertSame(0, NominaEmpleadoAjuste::query()->count());

        $this->post(route('nomina.periodos.movimientos.store', $periodo), [
            'concepto' => 'bono',
            'empleado_id' => $empleado->id,
            'monto' => 10,
            'motivo' => 'Bono de nómina con comisiones ya pagadas',
        ])->assertRedirect()->assertSessionHas('status');
    }

    public function test_los_dos_txt_de_la_misma_quincena_marcan_cada_pago_por_separado(): void
    {
        [$user, $periodo, , $empresa] = $this->escena();

        $this->actingAs($user)
            ->get(route('nomina.periodos.banco', [$periodo, $empresa]))
            ->assertOk();
        $this->get(route('nomina.comisiones.banco', [$periodo, $empresa]))
            ->assertOk();

        $periodo->refresh();
        $this->assertSame(NominaPeriodo::PAGADO, $periodo->estado);
        $this->assertNotNull($periodo->pagado_at);
        $this->assertNotNull($periodo->comisiones_pagado_at);
        $this->assertTrue($periodo->nominaVisibleParaEquipo());
        $this->assertTrue($periodo->comisionesVisiblesParaEquipo());
        $this->assertFalse($periodo->comisionesEditables());

        $this->get(route('nomina.periodos.show', $periodo))
            ->assertOk()
            ->assertSee('Nómina:')
            ->assertSee('PAGADO')
            ->assertSee('PAGADAS');
    }

    /**
     * @return array{0: User, 1: NominaPeriodo, 2: NominaEmpleado, 3: NominaEmpresa}
     */
    private function escena(): array
    {
        $user = User::create([
            'name' => 'RRHH TXT',
            'email' => 'rrhh-txt-'.uniqid().'@test.local',
            'password' => 'password123',
            'role' => User::ROLE_RRHH,
        ]);
        $empresa = NominaEmpresa::create([
            'codigo' => 'TXT'.substr(uniqid(), -6),
            'nombre' => 'Empresa TXT',
            'estado' => 'ACTIVO',
        ]);
        $cliente = Cliente::create([
            'cedula' => '27'.substr((string) random_int(1000000, 9999999), 0, 7),
            'nombre' => 'Ana TXT',
        ]);
        $empleado = NominaEmpleado::create([
            'cliente_id' => $cliente->id,
            'empresa_id' => $empresa->id,
            'salario_base' => 800,
            'tipo_salario' => 'QUINCENAL',
            'estado' => 'ACTIVO',
            'modo_comision' => NominaEmpleado::COMISION_VENTAS_PROPIAS,
            'fecha_ingreso' => '2025-01-01',
        ]);
        $periodo = NominaPeriodo::create([
            'fecha_inicio' => '2026-12-01',
            'fecha_fin' => '2026-12-15',
            'etiqueta' => '01/12/2026 al 15/12/2026',
            'estado' => NominaPeriodo::CALCULADO,
            'tasa_bcv' => 40,
        ]);
        NominaRegistro::create([
            'periodo_id' => $periodo->id,
            'empleado_id' => $empleado->id,
            'salario_base' => 800,
            'total_pagar' => 800,
        ]);
        NominaLiquidacionComision::create([
            'periodo_id' => $periodo->id,
            'empleado_id' => $empleado->id,
            'modo' => NominaEmpleado::COMISION_VENTAS_PROPIAS,
            'base_total' => 100,
            'comision_total' => 10,
            'abonos' => 0,
            'retencion_pct' => 10,
            'retencion' => 1,
            'descuentos' => 0,
            'prestamos' => 0,
            'total_pagar' => 9,
        ]);

        return [$user, $periodo, $empleado, $empresa];
    }
}
