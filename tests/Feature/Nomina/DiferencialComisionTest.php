<?php

namespace Tests\Feature\Nomina;

use App\Models\Cliente;
use App\Models\Nomina\NominaComisionDiferencial;
use App\Models\Nomina\NominaEmpleado;
use App\Models\Nomina\NominaEmpresa;
use App\Models\Nomina\NominaLiquidacionComision;
use App\Models\Nomina\NominaPeriodo;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Tests\Concerns\CreatesNominaSchema;
use Tests\TestCase;

class DiferencialComisionTest extends TestCase
{
    use CreatesNominaSchema;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpNominaSchema();
        Cache::put('tasa_bcv_'.now()->toDateString(), 40, 3600);
    }

    public function test_diferencial_paga_no_pagados_completo_y_al_resto_solo_la_diferencia(): void
    {
        $user = User::create([
            'name' => 'RRHH Diferencial',
            'email' => 'rrhh-dif@test.local',
            'password' => 'password123',
            'role' => User::ROLE_RRHH,
        ]);
        $empresa = NominaEmpresa::create(['codigo' => 'E1', 'nombre' => 'Empresa Uno']);
        $periodo = NominaPeriodo::create([
            'fecha_inicio' => '2026-10-16',
            'fecha_fin' => '2026-10-31',
            'etiqueta' => '16/10/2026 al 31/10/2026',
            'estado' => NominaPeriodo::CALCULADO,
            'tasa_bcv' => 40,
        ]);

        $vendedor = $this->empleado('28100001', 'Ana Vendedora', NominaEmpleado::COMISION_VENTAS_PROPIAS, $empresa);
        $supervisor = $this->empleado('28100002', 'Luis Supervisor', NominaEmpleado::COMISION_SUPERVISOR_SEDE, $empresa);
        $otro = $this->empleado('28100003', 'Eva Fuera', NominaEmpleado::COMISION_VENTAS_PROPIAS, $empresa);

        NominaLiquidacionComision::create([
            'periodo_id' => $periodo->id, 'empleado_id' => $vendedor->id, 'modo' => NominaEmpleado::COMISION_VENTAS_PROPIAS,
            'base_total' => 1500, 'base_telefonia' => 1000, 'base_otros' => 500,
            'pct_telefonia' => 0.1, 'pct_otros' => 1, 'comision_telefonia' => 1.00, 'comision_otros' => 5.00,
            'comision_total' => 6.00, 'abonos' => 0, 'retencion_pct' => 10, 'retencion' => 0.60,
            'descuentos' => 0, 'prestamos' => 0, 'total_pagar' => 5.40,
        ]);
        NominaLiquidacionComision::create([
            'periodo_id' => $periodo->id, 'empleado_id' => $supervisor->id, 'modo' => NominaEmpleado::COMISION_SUPERVISOR_SEDE,
            'base_total' => 10000, 'comision_total' => 5.00, 'abonos' => 0, 'retencion_pct' => 10, 'retencion' => 0.50,
            'descuentos' => 1.00, 'prestamos' => 0, 'total_pagar' => 3.50,
        ]);
        NominaLiquidacionComision::create([
            'periodo_id' => $periodo->id, 'empleado_id' => $otro->id, 'modo' => NominaEmpleado::COMISION_VENTAS_PROPIAS,
            'base_total' => 100, 'base_otros' => 100, 'pct_otros' => 1, 'comision_otros' => 1,
            'comision_total' => 1, 'retencion_pct' => 10, 'retencion' => 0.10, 'total_pagar' => 0.90,
        ]);

        $this->actingAs($user)
            ->get(route('nomina.comisiones.diferenciales.create', $periodo))
            ->assertOk()
            ->assertSee('Eva Fuera');

        $payload = [
            'motivo' => 'Ajuste telefonía',
            'fecha_pago' => '2026-11-05',
            'tasa_bcv' => 40,
            'fuente' => 'porcentajes',
            'config' => [
                'comision_telefonia_pct' => 0.2,
                'comision_otros_pct' => 1,
                'comision_supervisor_pct' => 0.05,
                'retencion_comision_pct' => 10,
            ],
            'empleados' => [$vendedor->id, $supervisor->id],
            'pagado' => [$vendedor->id => 'si', $supervisor->id => 'no', $otro->id => 'no'],
        ];

        $this->actingAs($user)
            ->post(route('nomina.comisiones.diferenciales.store', $periodo), $payload + ['accion' => 'previsualizar'])
            ->assertOk()
            ->assertSee('Vista previa');
        $this->assertSame(0, NominaComisionDiferencial::count());

        $respuesta = $this->actingAs($user)
            ->post(route('nomina.comisiones.diferenciales.store', $periodo), $payload + ['accion' => 'guardar']);

        $diferencial = NominaComisionDiferencial::firstOrFail();
        $respuesta->assertRedirect(route('nomina.comisiones.diferenciales.show', [$periodo, $diferencial]));

        $lineas = $diferencial->lineas->keyBy('empleado_id');
        $this->assertCount(2, $lineas);

        // Telefonía 0,1% → 0,2%: comisión 7,00, retención 0,70, total 6,30; ya cobró 5,40.
        $this->assertSame('7.00', $lineas[$vendedor->id]->comision_ajustada);
        $this->assertSame('6.30', $lineas[$vendedor->id]->total_ajustado);
        $this->assertSame('0.90', $lineas[$vendedor->id]->diferencia);
        $this->assertFalse($lineas[$vendedor->id]->no_pagado);

        // No cobró: se le paga completo (5,00 − 0,50 ret − 1,00 desc).
        $this->assertSame('3.50', $lineas[$supervisor->id]->diferencia);
        $this->assertTrue($lineas[$supervisor->id]->no_pagado);

        $this->actingAs($user)
            ->get(route('nomina.comisiones.diferenciales.show', [$periodo, $diferencial]))
            ->assertOk()
            ->assertSee('Ana Vendedora')
            ->assertSee('Descargar TXT');

        $pdf = $this->actingAs($user)
            ->get(route('nomina.comisiones.diferenciales.reporte', [$periodo, $diferencial]))
            ->assertOk();
        $this->assertStringContainsString('.pdf', (string) $pdf->headers->get('content-disposition'));
        $this->assertStringStartsWith('%PDF', $pdf->getContent());

        $xlsx = $this->actingAs($user)
            ->get(route('nomina.comisiones.diferenciales.reporte', [$periodo, $diferencial, 'formato' => 'xlsx']))
            ->assertOk();
        $this->assertStringContainsString('.xlsx', (string) $xlsx->headers->get('content-disposition'));

        $txt = $this->actingAs($user)
            ->get(route('nomina.comisiones.diferenciales.banco', [$periodo, $diferencial, $empresa]))
            ->assertOk()
            ->streamedContent();

        $this->assertSame(
            'V028100001  '.str_pad('3600', 21, '0', STR_PAD_LEFT)."05112026\r\n"
            .'V028100002  '.str_pad('14000', 21, '0', STR_PAD_LEFT)."05112026\r\n",
            $txt
        );
    }

    public function test_ajuste_desde_ventas_paga_diferencia_si_ya_cobro_y_total_si_no(): void
    {
        $user = User::create([
            'name' => 'RRHH Ventas',
            'email' => 'rrhh-ventas@test.local',
            'password' => 'password123',
            'role' => User::ROLE_RRHH,
        ]);
        $empresa = NominaEmpresa::create(['codigo' => 'E2', 'nombre' => 'Empresa Dos']);
        $periodo = NominaPeriodo::create([
            'fecha_inicio' => '2026-10-16',
            'fecha_fin' => '2026-10-31',
            'etiqueta' => '16/10/2026 al 31/10/2026',
            'estado' => NominaPeriodo::PAGADO,
            'tasa_bcv' => 40,
        ]);

        $pagado = $this->empleado('29100001', 'Pedro Pagado', NominaEmpleado::COMISION_VENTAS_PROPIAS, $empresa);
        $pendiente = $this->empleado('29100002', 'Nina Pendiente', NominaEmpleado::COMISION_VENTAS_PROPIAS, $empresa);

        NominaLiquidacionComision::create([
            'periodo_id' => $periodo->id, 'empleado_id' => $pagado->id, 'modo' => NominaEmpleado::COMISION_VENTAS_PROPIAS,
            'base_total' => 100, 'comision_total' => 10, 'abonos' => 0, 'retencion_pct' => 10, 'retencion' => 1,
            'descuentos' => 0, 'prestamos' => 0, 'total_pagar' => 9,
        ]);
        NominaLiquidacionComision::create([
            'periodo_id' => $periodo->id, 'empleado_id' => $pendiente->id, 'modo' => NominaEmpleado::COMISION_VENTAS_PROPIAS,
            'base_total' => 50, 'comision_total' => 5, 'abonos' => 0, 'retencion_pct' => 10, 'retencion' => 0.5,
            'descuentos' => 0, 'prestamos' => 0, 'total_pagar' => 4.5,
        ]);

        // Sin ventas: el recálculo deja comisión 0; ya pagado → diferencia 0; no pagado → 0 a pagar.
        $this->actingAs($user)
            ->post(route('nomina.comisiones.diferenciales.store', $periodo), [
                'motivo' => 'Recálculo post pago',
                'fecha_pago' => '2026-11-06',
                'tasa_bcv' => 40,
                'fuente' => 'ventas',
                'empleados' => [$pagado->id, $pendiente->id],
                'pagado' => [$pagado->id => 'si', $pendiente->id => 'no'],
                'accion' => 'guardar',
            ])
            ->assertRedirect();

        $diferencial = NominaComisionDiferencial::query()->latest('id')->firstOrFail();
        $lineas = $diferencial->lineas->keyBy('empleado_id');
        $this->assertFalse($lineas[$pagado->id]->no_pagado);
        $this->assertSame('9.00', $lineas[$pagado->id]->pagado);
        $this->assertTrue($lineas[$pendiente->id]->no_pagado);
        $this->assertSame('0.00', $lineas[$pendiente->id]->pagado);
    }

    public function test_ajuste_puede_aplicar_bono_y_pagar_la_diferencia(): void
    {
        $user = User::create([
            'name' => 'RRHH Bono',
            'email' => 'rrhh-bono-dif@test.local',
            'password' => 'password123',
            'role' => User::ROLE_RRHH,
        ]);
        $empresa = NominaEmpresa::create(['codigo' => 'E3', 'nombre' => 'Empresa Tres']);
        $periodo = NominaPeriodo::create([
            'fecha_inicio' => '2026-10-16',
            'fecha_fin' => '2026-10-31',
            'etiqueta' => '16/10/2026 al 31/10/2026',
            'estado' => NominaPeriodo::CALCULADO,
            'tasa_bcv' => 40,
            'comisiones_pagado_at' => '2026-11-03 10:00:00',
        ]);
        $vendedor = $this->empleado('30100001', 'Ana Con Bono', NominaEmpleado::COMISION_VENTAS_PROPIAS, $empresa);
        NominaLiquidacionComision::create([
            'periodo_id' => $periodo->id, 'empleado_id' => $vendedor->id, 'modo' => NominaEmpleado::COMISION_VENTAS_PROPIAS,
            'base_total' => 1500, 'base_telefonia' => 1000, 'base_otros' => 500,
            'pct_telefonia' => 0.1, 'pct_otros' => 1, 'comision_telefonia' => 1.00, 'comision_otros' => 5.00,
            'comision_total' => 6.00, 'abonos' => 0, 'retencion_pct' => 10, 'retencion' => 0.60,
            'descuentos' => 0, 'prestamos' => 0, 'total_pagar' => 5.40,
        ]);

        $payload = [
            'motivo' => 'Bono pendiente',
            'fecha_pago' => '2026-11-05',
            'tasa_bcv' => 40,
            'fuente' => 'porcentajes',
            'config' => [
                'comision_telefonia_pct' => 0.2,
                'comision_otros_pct' => 1,
                'retencion_comision_pct' => 10,
            ],
            'empleados' => [$vendedor->id],
            'pagado' => [$vendedor->id => 'si'],
            'bono' => [$vendedor->id => 10],
            'bono_motivo' => [$vendedor->id => 'Bono de quincena'],
        ];

        $this->actingAs($user)
            ->get(route('nomina.comisiones.diferenciales.create', $periodo))
            ->assertOk()
            ->assertSee('Motivo del bono');

        $this->actingAs($user)
            ->post(route('nomina.comisiones.diferenciales.store', $periodo), $payload + ['accion' => 'previsualizar'])
            ->assertOk()
            ->assertSee('Vista previa')
            ->assertSee('$10.00');
        $this->assertDatabaseMissing('nomina_empleado_ajustes', [
            'empleado_id' => $vendedor->id,
            'monto' => 10,
        ]);

        $this->actingAs($user)
            ->post(route('nomina.comisiones.diferenciales.store', $periodo), $payload + ['accion' => 'guardar'])
            ->assertRedirect();

        $this->assertDatabaseHas('nomina_empleado_ajustes', [
            'empleado_id' => $vendedor->id,
            'tipo' => 'BONIFICACION',
            'destino' => 'COMISION',
            'monto' => 10,
            'motivo' => 'Bono de quincena',
        ]);

        $linea = NominaComisionDiferencial::query()->latest('id')->firstOrFail()->lineas->first();
        // Comisión 7 + bono 10 = 17; retención 1,70; total 15,30; ya cobró 5,40.
        $this->assertSame('7.00', $linea->comision_ajustada);
        $this->assertSame('10.00', $linea->abonos);
        $this->assertSame('15.30', $linea->total_ajustado);
        $this->assertSame('5.40', $linea->pagado);
        $this->assertSame('9.90', $linea->diferencia);

        $liq = NominaLiquidacionComision::query()->where('empleado_id', $vendedor->id)->firstOrFail();
        $this->assertSame('10.00', number_format((float) $liq->abonos, 2, '.', ''));
    }

    public function test_vista_previa_desde_ventas_incluye_bono_sin_reescribir_lineas(): void
    {
        $user = User::create([
            'name' => 'RRHH Previa Bono',
            'email' => 'rrhh-previa-bono@test.local',
            'password' => 'password123',
            'role' => User::ROLE_RRHH,
        ]);
        $empresa = NominaEmpresa::create(['codigo' => 'E4', 'nombre' => 'Empresa Cuatro']);
        $periodo = NominaPeriodo::create([
            'fecha_inicio' => '2026-10-16',
            'fecha_fin' => '2026-10-31',
            'etiqueta' => '16/10/2026 al 31/10/2026',
            'estado' => NominaPeriodo::PAGADO,
            'tasa_bcv' => 40,
            'comisiones_pagado_at' => '2026-11-03 10:00:00',
        ]);
        $vendedor = $this->empleado('30100002', 'Beto Con Bono', NominaEmpleado::COMISION_VENTAS_PROPIAS, $empresa);
        $vendedor->update(['codigo_vendedor' => 'BETO-BONO']);

        $detalleId = \Illuminate\Support\Facades\DB::table('ventas_detalle')->insertGetId([
            'sede' => 'CENTRO',
            'tipo_documento' => 'FAC',
            'numero_documento' => '88001',
            'fecha' => '2026-10-20',
            'cantidad' => 1,
            'precio_venta' => 1000,
            'costo_unitario' => 0,
            'ganancia' => 1000,
            'vendedor' => 'BETO-BONO',
            'anulado' => false,
        ]);
        \App\Models\Nomina\NominaComisionRegistro::query()->create([
            'periodo_id' => $periodo->id,
            'empleado_id' => $vendedor->id,
            'ventas_detalle_id' => $detalleId,
            'sede' => 'CENTRO',
            'tipo_documento' => 'FAC',
            'numero_documento' => '88001',
            'fecha' => '2026-10-20',
            'cantidad' => 1,
            'precio_unitario' => 1000,
            'base_monto' => 1000,
            'porcentaje' => 1,
            'monto_comision' => 10,
            'origen' => 'CALCULO',
        ]);
        NominaLiquidacionComision::create([
            'periodo_id' => $periodo->id, 'empleado_id' => $vendedor->id, 'modo' => NominaEmpleado::COMISION_VENTAS_PROPIAS,
            'base_total' => 1000, 'base_otros' => 1000, 'pct_otros' => 1, 'comision_otros' => 10,
            'comision_total' => 10, 'abonos' => 0, 'retencion_pct' => 10, 'retencion' => 1,
            'descuentos' => 0, 'prestamos' => 0, 'total_pagar' => 9,
        ]);

        $this->actingAs($user)
            ->post(route('nomina.comisiones.diferenciales.store', $periodo), [
                'motivo' => 'Bono en ajuste',
                'fecha_pago' => '2026-11-05',
                'tasa_bcv' => 40,
                'fuente' => 'ventas',
                'empleados' => [$vendedor->id],
                'pagado' => [$vendedor->id => 'si'],
                'bono' => [$vendedor->id => 10],
                'bono_motivo' => [$vendedor->id => 'Bono de quincena'],
                'accion' => 'previsualizar',
            ])
            ->assertOk()
            ->assertSee('Vista previa')
            ->assertSee('Beto Con Bono')
            ->assertSee('$10.00');

        $this->assertSame(1, \App\Models\Nomina\NominaComisionRegistro::query()->count());
        $this->assertDatabaseMissing('nomina_empleado_ajustes', [
            'empleado_id' => $vendedor->id,
            'monto' => 10,
        ]);
        $this->assertSame(0, NominaComisionDiferencial::count());
    }

    private function empleado(string $cedula, string $nombre, string $modo, NominaEmpresa $empresa): NominaEmpleado
    {
        $cliente = Cliente::create(['cedula' => $cedula, 'nombre' => $nombre]);

        return NominaEmpleado::create([
            'cliente_id' => $cliente->id,
            'empresa_id' => $empresa->id,
            'salario_base' => 500,
            'tipo_salario' => 'QUINCENAL',
            'estado' => 'ACTIVO',
            'modo_comision' => $modo,
            'fecha_ingreso' => '2025-01-01',
        ]);
    }
}
