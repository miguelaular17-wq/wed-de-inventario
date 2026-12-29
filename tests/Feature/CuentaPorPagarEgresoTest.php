<?php

namespace Tests\Feature;

use App\Models\CobranzaMovimiento;
use App\Models\CuentaPorPagar;
use App\Models\CuentaPorPagarSuite;
use App\Models\CuentaPorPagarSuiteItem;
use App\Models\CuentaPorPagarSuitePago;
use App\Models\FlujoCaja;
use App\Models\GastoFijo;
use App\Models\GastoFijoPago;
use App\Models\Patrimonial\PatTransaccion;
use App\Models\Patrimonial\Propiedad;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\CreatesNominaSchema;
use Tests\TestCase;

class CuentaPorPagarEgresoTest extends TestCase
{
    use CreatesNominaSchema;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpNominaSchema();
        $this->ensureFlujoCajaColumns();
        $this->ensureFinanzasResumenTable();
        (require database_path('migrations/2026_12_29_114500_add_aceptacion_to_cuentas_por_pagar.php'))->up();
    }

    public function test_reportes_de_vencimiento_y_de_cuentas_por_pagar(): void
    {
        $this->actingAs($this->finanzasUser());
        $crear = fn ($prov, $total, $pagado, $dias, $extra = []) => CuentaPorPagar::create($extra + [
            'fecha' => '2026-11-03', 'beneficiario' => $prov, 'tipo_gasto' => '087 - PAGO PROVEEDORES', 'moneda' => 'USD',
            'monto_total' => $total, 'monto_pagado' => $pagado, 'saldo' => $total - $pagado, 'estado' => $pagado >= $total ? 'pagada' : 'abierta',
            'fecha_pago' => $dias === null ? null : today()->addDays($dias)->toDateString(),
        ]);
        $crear('ALFA', 500, 100, -40);
        $crear('ALFA', 200, 0, 5);
        $crear('BETA', 50, 0, null);
        $crear('GAMMA', 300, 300, -10);
        $crear('TRANSITO', 999, 0, null, ['origen' => 'suite_jrz']);

        $s = app(\App\Services\Finanzas\CuentasPorPagarReporteService::class);
        $v = $s->vencimiento([]);
        $k = collect($v['kpis'])->pluck('monto', 'tramo');
        $this->assertEquals([400, 200, 50, 0], [$k['v31'], $k['p7'], $k['sin'], $k['v1']]);
        $this->assertSame('Vencida hace 40 días', $v['tablas'][1]['filas'][0][1]);
        $this->assertCount(1, $s->vencimiento(['tramo' => 'p7'])['tablas'][1]['filas']);

        $g = $s->general([]);
        $this->assertEquals([750, 0, 100, 650, 400], array_column($g['kpis'], 'monto'));
        $this->assertCount(4, $s->general(['estado' => 'todas'])['tablas'][1]['filas']);
        $this->assertCount(0, $s->general(['desde' => '2026-12-01'])['tablas'][1]['filas']);

        foreach (['reporte_vencimiento', 'reporte'] as $r) {
            $this->get(route('finanzas.cuentas_por_pagar.'.$r))->assertOk()->assertSee('ALFA')->assertDontSee('TRANSITO');
            $this->get(route('finanzas.cuentas_por_pagar.'.$r, ['desde' => '2099-01-01']))->assertOk()->assertSee('No hay cuentas con este filtro.');
            $this->assertStringStartsWith('%PDF', $this->get(route('finanzas.cuentas_por_pagar.'.$r, ['formato' => 'pdf']))->assertOk()->getContent());
            $this->assertStringStartsWith('PK', $this->get(route('finanzas.cuentas_por_pagar.'.$r, ['formato' => 'excel']))->assertOk()->getContent());
        }
    }

    public function test_factura_en_transito_pasa_a_cpp_al_aceptarla(): void
    {
        $this->actingAs($this->finanzasUser());
        $fac = CuentaPorPagarSuite::create(['sede' => 'JRZ', 'tipo_documento' => 'FAC', 'numero_documento' => '9001', 'fecha' => '2026-11-15',
            'proveedor' => 'PROV TRANSITO', 'total_usd' => 1000, 'saldo_usd' => 1000, 'synced_at' => now()]);
        $cuenta = $fac->ensureCuentaPorPagar();
        $pagar = fn ($m) => $this->post(route('finanzas.store_egreso'), $this->egresoPayload(['cuenta_por_pagar_id' => $cuenta->id, 'monto_usd' => $m]));
        $url = route('finanzas.cuentas_por_pagar.aceptar', $fac->id);
        $no = ['tiene_descuento' => '0', 'tiene_fecha' => '0'];
        $si = ['tiene_descuento' => '1', 'descuento' => '100', 'descuento_motivo' => 'Pronto pago', 'tiene_fecha' => '1', 'fecha_pago' => '2026-01-15'];

        $this->get(route('finanzas.cuentas_por_pagar'))->assertOk()->assertDontSee('PROV TRANSITO')->assertSee('Cuentas en tránsito (1)')->assertSee('class="nav-subdrop is-current" open', false);
        $this->get(route('finanzas.cuentas_por_pagar.dashboard'))->assertOk()->assertSee('Revisar y aceptar');
        $s = app(\App\Services\Finanzas\CuentasPorPagarDashboardService::class);
        $this->assertSame([0, 1], [$s->armar('todos', 'cpp')['resumen']['n'], $s->armar('todos', 'transito')['resumen']['n']]);
        $pagar(100)->assertSessionHas('error');
        $this->post(route('finanzas.cuentas_por_pagar.condiciones', $cuenta->id), $no)->assertSessionHas('error');

        $this->post($url, [])->assertSessionHasErrors(['tiene_descuento', 'tiene_fecha']);
        $this->post($url, ['tiene_descuento' => '1', 'tiene_fecha' => '1'])->assertSessionHasErrors(['descuento', 'descuento_motivo', 'fecha_pago']);
        $this->post($url, ['descuento' => '1000'] + $si)->assertSessionHas('error');

        $this->post($url, $si)->assertSessionHas('success');
        $this->post($url, $si)->assertSessionHas('error');
        $cuenta->refresh();
        $this->assertEquals([900, 100, '2026-01-15', 900], [$cuenta->saldo, $cuenta->descuentoAplicado(), $cuenta->fecha_pago->toDateString(), $fac->fresh()->saldo_usd]);
        $this->get(route('finanzas.cuentas_por_pagar'))->assertOk()->assertSee('PROV TRANSITO')->assertSee('2026-01-15')->assertSee('Vencida');
        $this->get(route('finanzas.cuentas_por_pagar.transito'))->assertOk()->assertDontSee('PROV TRANSITO');

        $this->post(route('finanzas.cuentas_por_pagar.condiciones', $cuenta->id), $no)->assertSessionHas('success');
        $this->assertEquals([1000, null], [$cuenta->fresh()->saldo, $cuenta->fresh()->fecha_pago]);
        $this->post(route('finanzas.cuentas_por_pagar.devolver', $cuenta->id))->assertSessionHas('success');
        $this->assertTrue($cuenta->fresh()->enTransito());

        $this->post($url, $si)->assertSessionHas('success');
        $pagar(950)->assertSessionHas('error');
        $pagar(900)->assertSessionMissing('error');
        $this->assertSame('pagada', $cuenta->fresh()->estado);
        $this->post(route('finanzas.cuentas_por_pagar.devolver', $cuenta->id))->assertSessionHas('error');
    }

    public function test_egreso_marcado_crea_cuenta_por_pagar_con_saldo(): void
    {
        $user = $this->finanzasUser();

        $this->actingAs($user)->post(route('finanzas.store_egreso'), $this->egresoPayload([
            'es_cuenta_por_pagar' => 1,
            'monto_total_gasto' => 1000,
            'monto_usd' => 200,
            'motivo' => 'Abono proveedor',
        ]));

        $this->assertDatabaseCount('cuentas_por_pagar', 1);
        $cuenta = CuentaPorPagar::query()->first();
        $this->assertSame('USD', $cuenta->moneda);
        $this->assertEquals(1000, (float) $cuenta->monto_total);
        $this->assertEquals(200, (float) $cuenta->monto_pagado);
        $this->assertEquals(800, (float) $cuenta->saldo);
        $this->assertTrue($cuenta->estaAbierta());
        $this->assertEquals($cuenta->id, FlujoCaja::query()->first()->cuenta_por_pagar_id);
    }

    public function test_abrir_cuenta_sin_egreso_deja_saldo_completo(): void
    {
        $user = $this->finanzasUser();

        $this->actingAs($user)->post(route('finanzas.cuentas_por_pagar.store'), [
            'fecha' => '2026-09-24',
            'beneficiario' => 'Proveedor Solo Gasto',
            'tipo_gasto' => '087 - PAGO PROVEEDORES',
            'motivo' => 'Factura pendiente',
            'sede' => 'DORAL',
            'moneda' => 'USD',
            'monto_total' => 1500.50,
        ])->assertRedirect(route('finanzas.cuentas_por_pagar'));

        $this->assertDatabaseCount('cuentas_por_pagar', 1);
        $this->assertDatabaseCount('flujo_cajas', 0);

        $cuenta = CuentaPorPagar::query()->first();
        $this->assertSame('Proveedor Solo Gasto', $cuenta->beneficiario);
        $this->assertEquals(1500.50, (float) $cuenta->monto_total);
        $this->assertEquals(0, (float) $cuenta->monto_pagado);
        $this->assertEquals(1500.50, (float) $cuenta->saldo);
        $this->assertSame('abierta', $cuenta->estado);
        $this->assertTrue($cuenta->estaAbierta());
    }

    public function test_pago_siguiente_reduce_saldo_y_cierra_cuenta(): void
    {
        $user = $this->finanzasUser();

        $this->actingAs($user)->post(route('finanzas.store_egreso'), $this->egresoPayload([
            'es_cuenta_por_pagar' => 1,
            'monto_total_gasto' => 500,
            'monto_usd' => 200,
            'motivo' => 'Primera cuota',
        ]))->assertRedirect();

        $cuenta = CuentaPorPagar::query()->first();

        $this->actingAs($user)->post(route('finanzas.store_egreso'), $this->egresoPayload([
            'cuenta_por_pagar_id' => $cuenta->id,
            'monto_usd' => 300,
            'motivo' => 'Segunda cuota',
        ]))->assertRedirect(route('finanzas.cuentas_por_pagar'));

        $cuenta->refresh();
        $this->assertEquals(500, (float) $cuenta->monto_pagado);
        $this->assertEquals(0, (float) $cuenta->saldo);
        $this->assertSame('pagada', $cuenta->estado);
        $this->assertSame(2, $cuenta->pagos()->count());
    }

    public function test_un_egreso_paga_varios_gastos_fijos_cada_uno_en_su_mes(): void
    {
        $this->ensureGastosFijosTables();
        $terranova = GastoFijo::create(['grupo_id' => 0, 'servicio' => 'CONDOMINIO', 'empresa' => 'TERRANOVA', 'fecha' => '8-15 de cada mes', 'costo' => 65]);
        $balcones = GastoFijo::create(['grupo_id' => 0, 'servicio' => 'CONDOMINIO', 'empresa' => 'BALCONES', 'fecha' => '8-15 de cada mes', 'costo' => 10]);

        $this->actingAs($this->finanzasUser())->post(route('finanzas.store_egreso'), $this->egresoPayload([
            'monto_usd' => 75,
            'motivo' => 'Factura condominios',
            'gf_items' => [
                ['id' => $terranova->id, 'mes_idx' => 8, 'anio' => 2026, 'monto' => 65],
                ['id' => $balcones->id, 'mes_idx' => 9, 'anio' => 2026, 'monto' => 10],
            ],
        ]))->assertRedirect();

        $this->assertDatabaseHas('gasto_fijo_pagos', ['gasto_fijo_id' => $terranova->id, 'mes_idx' => 8, 'anio' => 2026, 'pagado' => true]);
        $this->assertDatabaseHas('gasto_fijo_pagos', ['gasto_fijo_id' => $balcones->id, 'mes_idx' => 9, 'anio' => 2026, 'pagado' => true]);
        $this->assertEquals(10, (float) GastoFijoPago::query()->where('gasto_fijo_id', $balcones->id)->value('monto'));
    }

    public function test_egreso_con_asiento_contable_un_debe_y_varios_haber(): void
    {
        $user = $this->finanzasUser();
        // El debe sale del egreso (Banesco · Grupo JRZ, el motivo y los $100); el haber es detalle y monto.
        $asiento = [
            'asiento_activo' => 1,
            'motivo' => 'Mantenimiento aire',
            'asiento_haber' => [
                ['detalle' => 'Repuestos', 'monto' => 60],
                ['detalle' => 'Mano de obra', 'monto' => 40],
            ],
        ];

        // No cuadra: no se guarda.
        $this->actingAs($user)->post(route('finanzas.store_egreso'), $this->egresoPayload(array_replace_recursive($asiento, [
            'asiento_haber' => [1 => ['monto' => 30]],
        ])))->assertSessionHas('error');
        $this->assertDatabaseCount('flujo_cajas', 0);

        $this->actingAs($user)->post(route('finanzas.store_egreso'), $this->egresoPayload($asiento))->assertSessionMissing('error');

        $mov = FlujoCaja::query()->firstOrFail();
        $this->assertSame(['cuenta' => 'BANESCO · GRUPO JRZ', 'detalle' => 'Mantenimiento aire', 'monto' => 100], $mov->asiento['debe']);
        $this->assertSame([['detalle' => 'Repuestos', 'monto' => 60], ['detalle' => 'Mano de obra', 'monto' => 40]], $mov->asiento['haber']);

        // Un haber sin detalle no se guarda.
        $this->actingAs($user)->post(route('finanzas.store_egreso'), $this->egresoPayload(array_replace_recursive($asiento, [
            'asiento_haber' => [1 => ['detalle' => '']],
        ])))->assertSessionHas('error');
        $this->assertDatabaseCount('flujo_cajas', 1);

        // Al editar sin asiento se quita; el desglose viejo se conserva.
        $mov->forceFill(['desglose' => [['cedula' => 'V-1', 'monto' => 10, 'monto_usd' => 1]]])->save();
        $this->actingAs($user)->post(route('finanzas.update_egreso', $mov->id), $this->egresoPayload())->assertSessionMissing('error');
        $mov->refresh();
        $this->assertNull($mov->asiento);
        $this->assertSame('V-1', $mov->desglose[0]['cedula']);
    }

    public function test_asiento_con_varios_tipos_de_gasto_marca_el_egreso_como_varios(): void
    {
        $user = $this->finanzasUser();
        $this->actingAs($user)->post(route('finanzas.store_egreso'), $this->egresoPayload([
            'asiento_activo' => 1,
            'tipo_gasto' => '003 - ALQUILERES',
            'asiento_haber' => [
                ['detalle' => 'Alquiler', 'monto' => 60, 'tipo_gasto' => '003 - ALQUILERES', 'sede' => 'CENTRO'],
                ['detalle' => 'Internet', 'monto' => 40, 'tipo_gasto' => '014 - GASTOS INTERNET TIENDAS', 'sede' => 'DORAL'],
            ],
        ]))->assertSessionMissing('error');

        $mov = FlujoCaja::query()->firstOrFail();
        $this->assertSame('VARIOS', $mov->tipo_gasto);
        $this->assertSame('VARIOS', $mov->sede);

        $this->actingAs($user)->post(route('finanzas.update_egreso', $mov->id), $this->egresoPayload([
            'asiento_activo' => 1,
            'tipo_gasto' => 'VARIOS',
            'sede' => 'VARIOS',
            'asiento_haber' => [
                ['detalle' => 'Alquiler', 'monto' => 100, 'tipo_gasto' => '003 - ALQUILERES', 'sede' => 'CENTRO'],
            ],
        ]))->assertSessionMissing('error');

        $this->assertSame('003 - ALQUILERES', $mov->fresh()->tipo_gasto);
        $this->assertSame('CENTRO', $mov->fresh()->sede);
    }

    public function test_egreso_en_transito_sale_en_el_dia_y_se_puede_terminar_despues(): void
    {
        $user = $this->finanzasUser();
        $this->actingAs($user)->post(route('finanzas.store_egreso'), $this->egresoPayload([
            'en_transito' => 1,
            'tipo_gasto' => null,
            'motivo' => 'Falta el asiento',
            'asiento_activo' => 1,
            'asiento_haber' => [
                ['detalle' => 'Alquiler', 'monto' => 40],
            ],
        ]))->assertSessionMissing('error');

        $mov = FlujoCaja::query()->firstOrFail();
        $this->assertTrue((bool) $mov->en_transito);
        $this->assertSame('100.00', number_format((float) $mov->monto_usd, 2, '.', ''));
        $this->assertTrue((bool) ($mov->asiento['borrador'] ?? false));

        $delDia = FlujoCaja::query()
            ->whereBetween('fecha', ['2026-09-05', '2026-09-05'])
            ->where('oculto', false)
            ->vigentes()
            ->where('id', $mov->id)
            ->first();
        $this->assertNotNull($delDia);
        $this->assertTrue((bool) $delDia->en_transito);
        $this->assertEquals(100, (float) $delDia->monto_usd);

        $pendientesOtroDia = FlujoCaja::query()
            ->vigentes()
            ->where('oculto', false)
            ->where('tipo', 'egreso')
            ->where('en_transito', true)
            ->where('id', $mov->id)
            ->exists();
        $this->assertTrue($pendientesOtroDia);
        $this->assertFalse(
            FlujoCaja::query()->whereBetween('fecha', ['2026-09-06', '2026-09-06'])->where('id', $mov->id)->exists()
        );

        $this->actingAs($user)->post(route('finanzas.update_egreso', $mov->id), $this->egresoPayload([
            'tipo_gasto' => '003 - ALQUILERES',
            'motivo' => 'Asiento completo',
            'asiento_activo' => 1,
            'asiento_haber' => [
                ['detalle' => 'Alquiler', 'monto' => 100, 'tipo_gasto' => '003 - ALQUILERES', 'sede' => 'CENTRO'],
            ],
        ]))->assertSessionMissing('error');

        $mov->refresh();
        $this->assertFalse((bool) $mov->en_transito);
        $this->assertSame('003 - ALQUILERES', $mov->tipo_gasto);
        $this->assertArrayNotHasKey('borrador', $mov->asiento ?? []);
    }

    public function test_descuento_en_pago_a_proveedor_se_guarda_edita_y_quita(): void
    {
        (require database_path('migrations/2026_12_29_110000_add_descuento_proveedor_to_flujo_cajas.php'))->up();
        $user = $this->finanzasUser();
        $base = ['tipo_gasto' => '087 - PAGO PROVEEDORES', 'dp_form' => 1];
        $dp = $base + ['dp_activo' => 1, 'dp_moneda' => 'USD', 'dp_total' => '1.200', 'dp_descuento' => '150,50', 'dp_motivo' => 'Pronto pago'];

        foreach ([['dp_motivo' => ''], ['dp_total' => '0'], ['dp_descuento' => '0'], ['dp_descuento' => '2000']] as $malo) {
            $this->actingAs($user)->post(route('finanzas.store_egreso'), $this->egresoPayload($malo + $dp))->assertSessionHas('error');
        }
        $this->assertDatabaseCount('flujo_cajas', 0);

        // Pagar más de lo que queda con descuento no se permite.
        $this->actingAs($user)->post(route('finanzas.store_egreso'), $this->egresoPayload(['monto_usd' => 1100] + $dp))->assertSessionHas('error');

        $this->actingAs($user)->post(route('finanzas.store_egreso'), $this->egresoPayload($dp))->assertSessionMissing('error');
        $mov = FlujoCaja::query()->firstOrFail();
        $this->assertEquals(['moneda' => 'USD', 'total_factura' => 1200, 'descuento' => 150.5, 'restante' => 1049.5, 'motivo' => 'Pronto pago', 'aplicado' => true, 'pendiente' => 949.5], $mov->descuento_proveedor);
        $this->assertEquals(100, (float) $mov->monto_usd);
        $this->assertStringContainsString('$1.049,50', view('finanzas.partials.descuento_proveedor_badge', ['mov' => $mov])->render());

        // Lo no pagado hoy queda como cuenta por pagar.
        $cuenta = CuentaPorPagar::query()->sole();
        $this->assertEquals([1200, 100, 949.5, 150.5], [$cuenta->monto_total, $cuenta->monto_pagado, $cuenta->saldo, $cuenta->descuentoAplicado()]);

        $url = route('finanzas.update_egreso', $mov->id);
        $this->actingAs($user)->post($url, $this->egresoPayload(['dp_descuento' => '200'] + $dp))->assertSessionMissing('error');
        $this->assertEquals(1000, $mov->fresh()->descuento_proveedor['restante']);
        $this->assertEquals(900, $cuenta->fresh()->saldo);

        // Una edición desde otro formulario conserva el descuento.
        $this->actingAs($user)->post($url, $this->egresoPayload(['tipo_gasto' => $base['tipo_gasto']]))->assertSessionMissing('error');
        $this->assertNotNull($mov->fresh()->descuento_proveedor);

        $this->actingAs($user)->post($url, $this->egresoPayload($base))->assertSessionMissing('error');
        $this->assertNull($mov->fresh()->descuento_proveedor);
        $this->assertEquals(1100, $cuenta->fresh()->saldo);

        // Sobre una cuenta existente la base es el saldo pendiente; pagar todo lo descontado la salda.
        $abono = ['cuenta_por_pagar_id' => $cuenta->id, 'dp_descuento' => '100', 'dp_total' => '5'] + $dp;
        $this->actingAs($user)->post(route('finanzas.store_egreso'), $this->egresoPayload(['monto_usd' => 1050] + $abono))->assertSessionHas('error');
        $this->actingAs($user)->post(route('finanzas.store_egreso'), $this->egresoPayload(['monto_usd' => 1000] + $abono))->assertSessionMissing('error');
        $this->assertSame('pagada', $cuenta->fresh()->estado);
        $ultimo = FlujoCaja::query()->latest('id')->first();
        $this->assertEquals(1100, $ultimo->descuento_proveedor['total_factura']);
        $this->actingAs($user)->delete(route('finanzas.destroy_egreso', $ultimo->id));
        $this->assertEquals(1100, $cuenta->fresh()->saldo);

        // Pagando hoy todo lo descontado no se abre cuenta.
        $this->actingAs($user)->post(route('finanzas.store_egreso'), $this->egresoPayload(['dp_moneda' => 'BS', 'monto_bs' => 1049.5] + $dp))->assertSessionMissing('error');
        $this->assertDatabaseCount('cuentas_por_pagar', 1);

        // Otros tipos de gasto lo ignoran.
        $this->actingAs($user)->post(route('finanzas.store_egreso'), $this->egresoPayload(['tipo_gasto' => '003 - ALQUILERES'] + $dp))->assertSessionMissing('error');
        $this->assertNull(FlujoCaja::query()->latest('id')->first()->descuento_proveedor);
    }

    public function test_dashboard_resume_facturas_y_participacion_por_proveedor(): void
    {
        $user = $this->finanzasUser();
        $crear = fn ($prov, $fecha, $total, $pagado) => CuentaPorPagar::create([
            'fecha' => $fecha, 'beneficiario' => $prov, 'tipo_gasto' => '087 - PAGO PROVEEDORES', 'moneda' => 'USD',
            'monto_total' => $total, 'monto_pagado' => $pagado, 'saldo' => $total - $pagado, 'estado' => $pagado >= $total ? 'pagada' : 'abierta',
        ]);
        $crear('ALFA, C.A.', '2026-11-03', 500, 0);
        $crear('Alfa CA', '2026-11-10', 100, 100);
        $crear('BETA', '2026-10-10', 900, 0);
        $fac = CuentaPorPagarSuite::create(['sede' => 'JRZ', 'tipo_documento' => 'FAC', 'numero_documento' => '77', 'fecha' => '2026-11-15',
            'proveedor' => 'BETA', 'total_usd' => 400, 'saldo_usd' => 300, 'synced_at' => now()]);
        $fac->ensureCuentaPorPagar();

        $s = app(\App\Services\Finanzas\CuentasPorPagarDashboardService::class);
        $d = $s->armar('2026-11');
        $this->assertEquals(1000, $d['resumen']['total']);
        $this->assertEquals([3, 2, 1, 1, 1], [$d['resumen']['n'], $d['estados']['abierta']['n'], $d['estados']['pendiente']['n'], $d['estados']['parcial']['n'], $d['estados']['pagada']['n']]);
        $this->assertEquals([200, 800], [$d['resumen']['pagado'], $d['resumen']['saldo']]);
        $this->assertEquals([60, 40], $d['proveedores']->pluck('pct')->all());
        $this->assertEquals(1700, $d['cartera']['saldo']);
        $this->assertEquals(1900, $s->armar('todos')['resumen']['total']);
        $this->assertEquals(400, $s->armar('2026-11', 'suite')['resumen']['total']);

        $this->actingAs($user)->get(route('finanzas.cuentas_por_pagar.dashboard', ['mes' => '2026-11']))
            ->assertOk()->assertSee('Monto por proveedor')->assertSee('60.0%');
        $this->actingAs($user)->get(route('finanzas.cuentas_por_pagar.dashboard', ['mes' => '2020-01']))
            ->assertOk()->assertSee('No hay facturas en este período.');
    }

    public function test_sede_deposito_se_guarda_como_jrz(): void
    {
        $user = $this->finanzasUser();
        $this->actingAs($user)->post(route('finanzas.store_egreso'), $this->egresoPayload([
            'sede' => 'DEPÓSITO',
            'asiento_activo' => 1,
            'asiento_haber' => [
                ['detalle' => 'Almacén', 'monto' => 100, 'sede' => 'DEPOSITO', 'tipo_gasto' => 'Compras'],
            ],
        ]))->assertSessionMissing('error');

        $mov = FlujoCaja::query()->firstOrFail();
        $this->assertSame('JRZ', $mov->sede);
        $this->assertSame('JRZ', $mov->asiento['haber'][0]['sede']);
    }

    public function test_asiento_incompleto_sigue_rechazado_si_el_egreso_no_esta_en_transito(): void
    {
        $user = $this->finanzasUser();
        $this->actingAs($user)->post(route('finanzas.store_egreso'), $this->egresoPayload([
            'asiento_activo' => 1,
            'asiento_haber' => [
                ['detalle' => 'Alquiler', 'monto' => 40],
            ],
        ]))->assertSessionHas('error');

        $this->assertSame(0, FlujoCaja::query()->count());
    }

    public function test_haber_patrimonial_se_refleja_en_caja_de_cobranza(): void
    {
        $this->ensureCobranzaYPatrimonial();
        $user = $this->finanzasUser();
        $propiedad = Propiedad::create([
            'codigo' => 'VIV-1',
            'nombre' => 'Casa Patrimonio',
            'tipo' => 'casa',
            'estado' => 'disponible',
        ]);

        $this->actingAs($user)->post(route('finanzas.store_egreso'), $this->egresoPayload([
            'asiento_activo' => 1,
            'motivo' => 'Reparación casa',
            'monto_usd' => 80,
            'asiento_haber' => [[
                'detalle' => 'Pintura',
                'monto' => 80,
                'es_patrimonio' => 1,
                'propiedad_id' => $propiedad->id,
                'pat_categoria' => 'Reparación',
            ]],
        ]))->assertSessionMissing('error');

        $flujo = FlujoCaja::query()->firstOrFail();
        $this->assertSame(1, CobranzaMovimiento::query()->count());
        $mov = CobranzaMovimiento::query()->firstOrFail();
        $this->assertSame('egreso', $mov->tipo);
        $this->assertSame('patrimonial', $mov->ambito);
        $this->assertSame('80.00', $mov->monto_usd);
        $this->assertSame($flujo->id, $mov->flujo_caja_id);
        $this->assertSame(1, FlujoCaja::query()->count(), 'No debe crear otra salida de banco');

        $tx = PatTransaccion::query()->findOrFail($mov->vinculo_id);
        $this->assertSame('gasto', $tx->tipo);
        $this->assertSame('Reparación', $tx->categoria);
        $this->assertSame($propiedad->id, $tx->propiedad_id);
        $this->assertSame('80.00', $tx->monto);

        $this->actingAs($user)->delete(route('finanzas.destroy_egreso', $flujo->id))->assertSessionMissing('error');
        $this->assertSame(0, CobranzaMovimiento::query()->count());
        $this->assertSame(0, PatTransaccion::query()->count());
    }

    public function test_desactivar_gasto_fijo_lo_saca_de_la_lista_para_vincular(): void
    {
        $this->ensureGastosFijosTables();
        $gasto = GastoFijo::create(['grupo_id' => 0, 'servicio' => 'CONDOMINIO', 'empresa' => 'SALAMAR', 'fecha' => '8', 'costo' => 100]);
        $user = $this->finanzasUser();

        $this->actingAs($user)->postJson(route('finanzas.gastos_fijos.config'), [
            'gasto_fijo_id' => $gasto->id,
            'activo' => false,
            'meses_atraso' => 1,
        ])->assertOk()->assertJson(['activo' => false, 'meses_atraso' => 1]);

        $lista = $this->actingAs($user)->getJson(route('finanzas.gastos_fijos.pendientes'))->assertOk()->json();
        $this->assertNotContains($gasto->id, array_column($lista, 'id'));
    }

    public function test_index_muestra_facturas_suite_solo_jrz_con_saldo(): void
    {
        $user = $this->finanzasUser();

        CuentaPorPagarSuite::query()->create([
            'sede' => 'JRZ',
            'tipo_documento' => 'FAC',
            'numero_documento' => '4766',
            'fecha' => '2026-11-24',
            'codigo_proveedor' => 'J01010101',
            'proveedor' => 'BEBESITOS',
            'total_usd' => 16404.60,
            'total_bs' => 15089279.17,
            'saldo_usd' => 16404.60,
            'saldo_bs' => 15089279.17,
            'estado_suite' => 'registrado',
            'credito' => false,
            'synced_at' => now(),
        ]);
        CuentaPorPagarSuite::query()->create([
            'sede' => 'JRZ',
            'tipo_documento' => 'FAC',
            'numero_documento' => '4761',
            'fecha' => '2026-11-24',
            'codigo_proveedor' => 'J411227099',
            'proveedor' => 'SULIMAR',
            'total_usd' => 5183.14,
            'total_bs' => 4000000,
            'saldo_usd' => 80.24,
            'saldo_bs' => 73478.22,
            'estado_suite' => 'registrado',
            'credito' => false,
            'synced_at' => now(),
        ]);
        // Otra sede no debe aparecer aunque tenga saldo.
        CuentaPorPagarSuite::query()->create([
            'sede' => 'DORAL',
            'tipo_documento' => 'FAC',
            'numero_documento' => '999',
            'fecha' => '2026-11-24',
            'proveedor' => 'NO DEBE SALIR',
            'total_usd' => 100,
            'saldo_usd' => 100,
            'synced_at' => now(),
        ]);
        // JRZ sin saldo no debe aparecer.
        CuentaPorPagarSuite::query()->create([
            'sede' => 'JRZ',
            'tipo_documento' => 'FAC',
            'numero_documento' => '1',
            'fecha' => '2026-01-01',
            'proveedor' => 'YA PAGADA',
            'total_usd' => 50,
            'saldo_usd' => 0,
            'synced_at' => now(),
        ]);

        $this->actingAs($user)
            ->get(route('finanzas.cuentas_por_pagar.transito'))
            ->assertOk()
            ->assertSee('Cuentas en tránsito — JRZ')
            ->assertSee('BEBESITOS')
            ->assertSee('SULIMAR')
            ->assertSee('4766')
            ->assertSee('Aceptar')
            ->assertDontSee('NO DEBE SALIR')
            ->assertDontSee('YA PAGADA');
    }

    public function test_historial_suite_incluye_items_y_pagos_en_payload(): void
    {
        $user = $this->finanzasUser();
        $fac = CuentaPorPagarSuite::query()->create([
            'sede' => 'JRZ',
            'tipo_documento' => 'FAC',
            'numero_documento' => '4766',
            'fecha' => '2026-11-24',
            'proveedor' => 'BEBESITOS',
            'total_usd' => 850,
            'saldo_usd' => 500,
            'synced_at' => now(),
        ]);
        CuentaPorPagarSuiteItem::query()->create([
            'cuenta_por_pagar_suite_id' => $fac->id,
            'sede' => 'JRZ',
            'tipo_documento' => 'FAC',
            'numero_documento' => '4766',
            'item_numero' => 1,
            'articulo' => 'EML-1073',
            'descripcion' => 'ANDADERA CON TECHO',
            'cantidad' => 8,
            'costo_usd' => 46,
            'total_usd' => 368,
        ]);
        CuentaPorPagarSuitePago::query()->create([
            'cuenta_por_pagar_suite_id' => $fac->id,
            'sede' => 'JRZ',
            'tipo_documento' => 'FAC',
            'numero_documento' => '4766',
            'numero_pago' => 'P2321',
            'fecha' => '2026-11-19',
            'monto_usd' => 350,
            'monto_bs' => 100000,
            'metodo_pago' => 'TRANSFERENCIA',
            'referencia' => 'OW00007686293607',
        ]);

        $this->actingAs($user)->getJson(route('finanzas.cuentas_por_pagar.transito.detalle', $fac->id))
            ->assertOk()->assertJsonPath('items.0.0', 'EML-1073')->assertJsonPath('pagos.0.1', 'P2321');
        $this->actingAs($user)->post(route('finanzas.cuentas_por_pagar.aceptar', $fac->id), ['tiene_descuento' => '0', 'tiene_fecha' => '0']);

        $html = $this->actingAs($user)
            ->get(route('finanzas.cuentas_por_pagar'))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('ANDADERA CON TECHO', $html);
        $this->assertStringContainsString('EML-1073', $html);
        $this->assertStringContainsString('P2321', $html);
        $this->assertStringContainsString('OW00007686293607', $html);
        $this->assertStringContainsString('Ítems de la factura (Suite)', $html);
        $this->assertStringContainsString('Pagos en Suite', $html);
    }

    public function test_pagar_suite_abre_flujo_con_cuenta_vinculada(): void
    {
        $user = $this->finanzasUser();
        $fac = CuentaPorPagarSuite::query()->create([
            'sede' => 'JRZ',
            'tipo_documento' => 'FAC',
            'numero_documento' => '5001',
            'fecha' => '2026-11-24',
            'proveedor' => 'EWIRELESS',
            'total_usd' => 800,
            'saldo_usd' => 800,
            'synced_at' => now(),
        ]);

        $this->actingAs($user)
            ->get(route('finanzas.cuentas_por_pagar.suite.pagar', $fac->id))
            ->assertRedirect(route('finanzas.cuentas_por_pagar.transito'));
        $this->actingAs($user)->post(route('finanzas.cuentas_por_pagar.aceptar', $fac->id), ['tiene_descuento' => '0', 'tiene_fecha' => '0']);

        $fac->refresh();
        $this->assertNotNull($fac->cuenta_por_pagar_id);
        $cuenta = CuentaPorPagar::query()->findOrFail($fac->cuenta_por_pagar_id);
        $this->assertSame('suite_jrz', $cuenta->origen);
        $this->assertSame('5001', $cuenta->referencia);
        $this->assertEquals(800.0, (float) $cuenta->saldo);
        $this->assertTrue($cuenta->estaAbierta());

        $this->actingAs($user)
            ->get(route('finanzas.cuentas_por_pagar.suite.pagar', $fac->id))
            ->assertRedirect(route('finanzas.flujo_caja', ['pagar_cuenta' => $cuenta->id]));
    }

    private function ensureGastosFijosTables(): void
    {
        if (! Schema::hasTable('gastos_fijos')) {
            Schema::create('gastos_fijos', function (Blueprint $table) {
                $table->id();
                $table->unsignedTinyInteger('grupo_id');
                $table->string('sede', 200)->default('');
                $table->string('servicio', 200);
                $table->string('fecha', 100)->default('');
                $table->string('empresa', 200)->default('');
                $table->decimal('costo', 10, 2)->default(0);
                $table->integer('orden')->default(0);
                $table->boolean('visible')->default(true);
                $table->timestamps();
            });
        }
        foreach (['activo' => fn (Blueprint $t) => $t->boolean('activo')->default(true), 'meses_atraso' => fn (Blueprint $t) => $t->unsignedTinyInteger('meses_atraso')->default(0)] as $col => $def) {
            if (! Schema::hasColumn('gastos_fijos', $col)) {
                Schema::table('gastos_fijos', $def);
            }
        }
        if (! Schema::hasTable('gasto_fijo_pagos')) {
            Schema::create('gasto_fijo_pagos', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('gasto_fijo_id')->nullable();
                $table->integer('tabla_idx')->nullable();
                $table->integer('fila_idx')->nullable();
                $table->integer('mes_idx');
                $table->integer('anio');
                $table->decimal('monto', 10, 2)->nullable();
                $table->boolean('pagado')->default(false);
                $table->timestamp('pagado_at')->nullable();
                $table->timestamps();
            });
        }
    }

    private function finanzasUser(): User
    {
        return User::create([
            'name' => 'Finanzas CxP',
            'email' => 'finanzas-cxp-'.uniqid().'@test.local',
            'password' => 'password123',
            'role' => User::ROLE_FINANZAS,
        ]);
    }

    private function egresoPayload(array $extra = []): array
    {
        return array_merge([
            'categoria_egreso' => 'egreso_realizado',
            'banco_titular' => 'Banesco|Grupo JRZ|BANCA NACIONAL',
            'fecha' => '2026-09-05',
            'monto_usd' => 100,
            'monto_bs' => 0,
            'tipo_gasto' => 'Compras',
            'motivo' => 'Pago',
            'beneficiario' => 'Proveedor Demo',
        ], $extra);
    }

    private function ensureFlujoCajaColumns(): void
    {
        $columns = [
            'categoria_egreso' => fn (Blueprint $table) => $table->string('categoria_egreso')->nullable(),
            'banco' => fn (Blueprint $table) => $table->string('banco')->nullable(),
            'titular' => fn (Blueprint $table) => $table->string('titular')->nullable(),
            'categoria_cuenta' => fn (Blueprint $table) => $table->string('categoria_cuenta')->nullable(),
            'banco_receptor' => fn (Blueprint $table) => $table->string('banco_receptor')->nullable(),
            'titular_receptor' => fn (Blueprint $table) => $table->string('titular_receptor')->nullable(),
            'referencia' => fn (Blueprint $table) => $table->string('referencia')->nullable(),
            'motivo' => fn (Blueprint $table) => $table->text('motivo')->nullable(),
            'diferencial_cambiario' => fn (Blueprint $table) => $table->decimal('diferencial_cambiario', 14, 2)->nullable(),
            'comision' => fn (Blueprint $table) => $table->decimal('comision', 14, 2)->nullable(),
            'sede' => fn (Blueprint $table) => $table->string('sede')->nullable(),
            'placa_vehiculo' => fn (Blueprint $table) => $table->string('placa_vehiculo')->nullable(),
            'oculto' => fn (Blueprint $table) => $table->boolean('oculto')->default(false),
            'comprobante_url' => fn (Blueprint $table) => $table->string('comprobante_url')->nullable(),
            'comprobantes' => fn (Blueprint $table) => $table->text('comprobantes')->nullable(),
            'desglose' => fn (Blueprint $table) => $table->text('desglose')->nullable(),
            'asiento' => fn (Blueprint $table) => $table->text('asiento')->nullable(),
            'en_transito' => fn (Blueprint $table) => $table->boolean('en_transito')->default(false),
            'es_todoticket' => fn (Blueprint $table) => $table->boolean('es_todoticket')->default(false),
            'detalle_todoticket' => fn (Blueprint $table) => $table->text('detalle_todoticket')->nullable(),
            'cuenta_por_pagar_id' => fn (Blueprint $table) => $table->unsignedBigInteger('cuenta_por_pagar_id')->nullable(),
        ];

        foreach ($columns as $name => $define) {
            if (! Schema::hasColumn('flujo_cajas', $name)) {
                Schema::table('flujo_cajas', $define);
            }
        }
    }

    private function ensureFinanzasResumenTable(): void
    {
        if (Schema::hasTable('finanzas_resumen')) {
            return;
        }

        Schema::create('finanzas_resumen', function (Blueprint $table) {
            $table->id();
            $table->date('fecha')->nullable();
            $table->decimal('tasa_bcv_usd', 14, 4)->default(1);
            $table->decimal('saldo_inicial', 14, 2)->default(0);
            $table->decimal('queda_dia_anterior', 14, 2)->default(0);
            $table->decimal('porcentaje_total_diferencial', 14, 4)->default(0);
            $table->decimal('total_egresos_usd', 14, 2)->default(0);
            $table->decimal('total_egresos_bs_usd', 14, 2)->default(0);
            $table->decimal('total_otros_usd', 14, 2)->default(0);
            $table->decimal('total_otros_bs_usd', 14, 2)->default(0);
            $table->decimal('total_salidas_usd', 14, 2)->default(0);
            $table->decimal('total_salidas_bs_en_usd', 14, 2)->default(0);
            $table->timestamps();
        });
    }

    private function ensureCobranzaYPatrimonial(): void
    {
        if (! Schema::hasTable('cobranza_movimientos')) {
            (require database_path('migrations/2026_11_11_210000_create_cobranza_movimientos_table.php'))->up();
            (require database_path('migrations/2026_11_12_170000_add_forma_pago_to_cobranza_movimientos.php'))->up();
            (require database_path('migrations/2026_11_12_180000_add_tipo_gasto_to_cobranza_movimientos.php'))->up();
            (require database_path('migrations/2026_11_12_190000_add_comprobantes_to_cobranza_movimientos.php'))->up();
        }
        if (! Schema::hasTable('pat_propiedades')) {
            (require database_path('migrations/2026_08_08_200000_create_patrimonial_tables.php'))->up();
        }
        if (Schema::hasTable('pat_transacciones') && ! Schema::hasColumn('pat_transacciones', 'cobranza_movimiento_id')) {
            (require database_path('migrations/2026_11_12_100000_add_cobranza_movimiento_id_to_pat_transacciones.php'))->up();
        }
        if (! Schema::hasColumn('flujo_cajas', 'origen') && Schema::hasTable('flujo_cajas')) {
            Schema::table('flujo_cajas', function (Blueprint $table) {
                $table->string('origen')->nullable();
            });
        }
    }
}
