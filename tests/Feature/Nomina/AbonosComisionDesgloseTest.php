<?php

namespace Tests\Feature\Nomina;

use App\Models\Cliente;
use App\Models\Nomina\NominaEmpleado;
use App\Models\Nomina\NominaEmpleadoAjuste;
use App\Models\Nomina\NominaLiquidacionComision;
use App\Models\Nomina\NominaPeriodo;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Tests\Concerns\CreatesNominaSchema;
use Tests\TestCase;

class AbonosComisionDesgloseTest extends TestCase
{
    use CreatesNominaSchema;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpNominaSchema();
        Cache::put('tasa_bcv_'.now()->toDateString(), 40, 3600);
    }

    public function test_agrega_un_bono_sin_borrar_los_anteriores_y_solo_actualiza_esa_persona(): void
    {
        [$user, $periodo, $ana, $luis, $liqAna, $liqLuis] = $this->escena();

        $this->actingAs($user)
            ->postJson(route('nomina.comisiones.bonos.agregar', [$periodo, $ana]), [
                'monto' => 15,
                'motivo' => 'Bono extra de caja',
            ])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('abonos', 45)
            ->assertJsonCount(2, 'lineas');

        $liqAna->refresh();
        $liqLuis->refresh();

        $this->assertSame('45.00', number_format((float) $liqAna->abonos, 2, '.', ''));
        $this->assertSame('100.00', number_format((float) $liqAna->base_total, 2, '.', ''));
        $this->assertSame('10.00', number_format((float) $liqAna->comision_total, 2, '.', ''));
        $this->assertSame('12.00', number_format((float) $liqLuis->abonos, 2, '.', ''));
        $this->assertSame('80.00', number_format((float) $liqLuis->base_total, 2, '.', ''));

        $this->assertSame(2, NominaEmpleadoAjuste::query()
            ->where('empleado_id', $ana->id)
            ->where('estado', NominaEmpleadoAjuste::APLICADO)
            ->count());
        $this->assertTrue(
            NominaEmpleadoAjuste::query()->where('empleado_id', $ana->id)->where('motivo', 'Bono de caja')->exists()
        );
    }

    public function test_anula_un_bono_y_deja_el_otro(): void
    {
        [$user, $periodo, $ana, $luis, $liqAna] = $this->escena();
        $queda = NominaEmpleadoAjuste::query()
            ->where('empleado_id', $ana->id)
            ->where('motivo', 'Bono de caja')
            ->firstOrFail();
        $seVa = NominaEmpleadoAjuste::create([
            'empleado_id' => $ana->id,
            'fecha' => '2026-10-10',
            'tipo' => NominaEmpleadoAjuste::TIPO_BONIFICACION,
            'destino' => NominaEmpleadoAjuste::DESTINO_COMISION,
            'monto' => 8,
            'quincena_inicio' => '2026-10-01',
            'quincena_fin' => '2026-10-15',
            'etiqueta' => '01/10/2026 al 15/10/2026',
            'estado' => NominaEmpleadoAjuste::APLICADO,
            'nomina_periodo_id' => $periodo->id,
            'motivo' => 'Bono a anular',
        ]);
        $liqAna->update(['abonos' => 38, 'retencion' => 4.8, 'total_pagar' => 43.2]);

        $this->actingAs($user)
            ->getJson(route('nomina.comisiones.bonos.opciones', [$periodo, $ana]))
            ->assertOk()
            ->assertJsonCount(2, 'lineas');

        $this->actingAs($user)
            ->postJson(route('nomina.comisiones.bonos.anular', [$periodo, $ana]), [
                'origen' => 'ajuste',
                'id' => $seVa->id,
            ])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('abonos', 30)
            ->assertJsonCount(1, 'lineas');

        $this->assertSame(NominaEmpleadoAjuste::CANCELADO, $seVa->fresh()->estado);
        $this->assertSame(NominaEmpleadoAjuste::APLICADO, $queda->fresh()->estado);
        $this->assertSame('30.00', number_format((float) $liqAna->fresh()->abonos, 2, '.', ''));
        $this->assertSame('100.00', number_format((float) $liqAna->fresh()->base_total, 2, '.', ''));
        $this->assertSame(12.0, (float) NominaLiquidacionComision::query()
            ->where('periodo_id', $periodo->id)
            ->where('empleado_id', $luis->id)
            ->value('abonos'));
    }

    public function test_la_pantalla_muestra_el_desglose_en_la_celda_de_bonos(): void
    {
        [$user, $periodo] = $this->escena();

        $this->actingAs($user)
            ->get(route('nomina.comisiones.show', $periodo))
            ->assertOk()
            ->assertSee('com-bono-celda', false)
            ->assertSee('Bono de caja');
    }

    /**
     * @return array{0: User, 1: NominaPeriodo, 2: NominaEmpleado, 3: NominaEmpleado, 4: NominaLiquidacionComision, 5: NominaLiquidacionComision}
     */
    private function escena(): array
    {
        $user = User::create([
            'name' => 'RRHH Abonos',
            'email' => 'rrhh-abonos-'.uniqid().'@test.local',
            'password' => 'password123',
            'role' => User::ROLE_RRHH,
        ]);
        $periodo = NominaPeriodo::create([
            'fecha_inicio' => '2026-10-01',
            'fecha_fin' => '2026-10-15',
            'etiqueta' => '01/10/2026 al 15/10/2026',
            'estado' => NominaPeriodo::CALCULADO,
            'tasa_bcv' => 40,
        ]);

        $ana = $this->empleado('Ana Abono', '28001001');
        $luis = $this->empleado('Luis Abono', '28001002');

        NominaEmpleadoAjuste::create([
            'empleado_id' => $ana->id,
            'fecha' => '2026-10-08',
            'tipo' => NominaEmpleadoAjuste::TIPO_BONIFICACION,
            'destino' => NominaEmpleadoAjuste::DESTINO_COMISION,
            'monto' => 30,
            'quincena_inicio' => '2026-10-01',
            'quincena_fin' => '2026-10-15',
            'etiqueta' => '01/10/2026 al 15/10/2026',
            'estado' => NominaEmpleadoAjuste::APLICADO,
            'nomina_periodo_id' => $periodo->id,
            'motivo' => 'Bono de caja',
        ]);
        NominaEmpleadoAjuste::create([
            'empleado_id' => $luis->id,
            'fecha' => '2026-10-08',
            'tipo' => NominaEmpleadoAjuste::TIPO_BONIFICACION,
            'destino' => NominaEmpleadoAjuste::DESTINO_COMISION,
            'monto' => 12,
            'quincena_inicio' => '2026-10-01',
            'quincena_fin' => '2026-10-15',
            'etiqueta' => '01/10/2026 al 15/10/2026',
            'estado' => NominaEmpleadoAjuste::APLICADO,
            'nomina_periodo_id' => $periodo->id,
            'motivo' => 'Bono de Luis',
        ]);

        $liqAna = NominaLiquidacionComision::create([
            'periodo_id' => $periodo->id,
            'empleado_id' => $ana->id,
            'modo' => NominaEmpleado::COMISION_VENTAS_PROPIAS,
            'base_total' => 100,
            'base_telefonia' => 40,
            'base_otros' => 60,
            'comision_total' => 10,
            'abonos' => 30,
            'retencion_pct' => 10,
            'retencion' => 4,
            'descuentos' => 0,
            'prestamos' => 0,
            'total_pagar' => 36,
            'snapshot' => ['bono_productos_meta' => 0],
        ]);
        $liqLuis = NominaLiquidacionComision::create([
            'periodo_id' => $periodo->id,
            'empleado_id' => $luis->id,
            'modo' => NominaEmpleado::COMISION_VENTAS_PROPIAS,
            'base_total' => 80,
            'base_telefonia' => 20,
            'base_otros' => 60,
            'comision_total' => 8,
            'abonos' => 12,
            'retencion_pct' => 10,
            'retencion' => 2,
            'descuentos' => 0,
            'prestamos' => 0,
            'total_pagar' => 18,
            'snapshot' => ['bono_productos_meta' => 0],
        ]);

        return [$user, $periodo, $ana, $luis, $liqAna, $liqLuis];
    }

    private function empleado(string $nombre, string $cedula): NominaEmpleado
    {
        $cliente = Cliente::create([
            'cedula' => $cedula,
            'nombre' => $nombre,
        ]);

        return NominaEmpleado::create([
            'cliente_id' => $cliente->id,
            'salario_base' => 500,
            'tipo_salario' => 'QUINCENAL',
            'estado' => 'ACTIVO',
            'modo_comision' => NominaEmpleado::COMISION_VENTAS_PROPIAS,
            'fecha_ingreso' => '2025-01-01',
        ]);
    }
}
