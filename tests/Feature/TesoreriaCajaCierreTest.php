<?php

namespace Tests\Feature;

use App\Models\CuadreCaja;
use App\Models\CuadreCajaPago;
use App\Models\TesoreriaCaja;
use App\Models\TesoreriaCajaCierre;
use App\Models\TesoreriaCajaMovimiento;
use App\Models\TesoreriaCajaMovimientoDetalle;
use App\Models\User;
use App\Services\BcvRateService;
use App\Services\CodigoReaperturaCajaDiario;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\CreatesNominaSchema;
use Tests\TestCase;

class TesoreriaCajaCierreTest extends TestCase
{
    use CreatesNominaSchema;

    private User $user;

    private TesoreriaCaja $bs;

    private TesoreriaCaja $usd;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpNominaSchema();
        (require database_path('migrations/2026_11_16_130000_create_tesoreria_caja_tables.php'))->up();
        (require database_path('migrations/2026_11_16_140000_tesoreria_caja_cuadre_efectivo.php'))->up();
        (require database_path('migrations/2026_11_16_150000_add_moneda_divisa_to_tesoreria_caja_movimientos.php'))->up();
        (require database_path('migrations/2026_11_17_160000_add_categoria_to_tesoreria_caja_movimientos.php'))->up();
        (require database_path('migrations/2026_11_18_123000_add_tipo_gasto_to_tesoreria_caja_movimientos.php'))->up();
        (require database_path('migrations/2026_11_18_124000_add_flujo_caja_id_to_tesoreria_caja_movimientos.php'))->up();
        (require database_path('migrations/2026_11_19_150000_add_beneficiario_placa_to_tesoreria_caja_movimientos.php'))->up();
        (require database_path('migrations/2026_12_17_120000_create_tesoreria_caja_cierres_table.php'))->up();
        $this->asegurarColumnasFlujoCaja();
        $this->mock(BcvRateService::class, fn ($m) => $m->shouldReceive('getRateForToday')->andReturn(40.0));

        $this->user = User::create([
            'name' => 'Tesorería',
            'email' => 'tesoreria-cierre-'.uniqid().'@test.local',
            'password' => 'password123',
            'role' => User::ROLE_TESORERIA,
        ]);

        // La pantalla crea las cajas la primera vez que se abre.
        $this->actingAs($this->user)->get(route('tesoreria.caja.index'))->assertOk();
        $this->bs = TesoreriaCaja::query()->where('codigo', TesoreriaCaja::CODIGO_BS)->firstOrFail();
        $this->usd = TesoreriaCaja::query()->where('codigo', TesoreriaCaja::CODIGO_USD)->firstOrFail();
    }

    private function asegurarColumnasFlujoCaja(): void
    {
        $columnas = [
            'banco' => 'string', 'titular' => 'string', 'categoria_cuenta' => 'string',
            'categoria_egreso' => 'string', 'referencia' => 'string', 'motivo' => 'string',
            'origen' => 'string', 'oculto' => 'bool', 'es_conciliado' => 'bool',
            'comision' => 'decimal', 'diferencial_cambiario' => 'decimal',
            'tipo_gasto' => 'string', 'titular_receptor' => 'string', 'sede' => 'string', 'placa_vehiculo' => 'string',
        ];
        $faltan = array_filter($columnas, fn ($tipo, $col) => ! Schema::hasColumn('flujo_cajas', $col), ARRAY_FILTER_USE_BOTH);
        if ($faltan === []) {
            return;
        }
        Schema::table('flujo_cajas', function (Blueprint $table) use ($faltan) {
            foreach ($faltan as $col => $tipo) {
                match ($tipo) {
                    'bool' => $table->boolean($col)->default(false),
                    'decimal' => $table->decimal($col, 15, 2)->default(0),
                    default => $table->string($col)->nullable(),
                };
            }
        });
    }

    private function movimientoManual(TesoreriaCaja $caja, string $tipo, float $monto, string $concepto, ?string $divisa = null): void
    {
        $payload = [
            'caja_id' => $caja->id,
            'tipo' => $tipo,
            'fecha' => now()->toDateString(),
            'concepto' => $concepto,
        ];
        if ($caja->esBolivares()) {
            $payload['monto_bs'] = $monto;
        } else {
            $payload['moneda_divisa'] = $divisa ?? 'USD';
            $payload['monto_divisa'] = $monto;
        }
        if ($tipo === 'egreso') {
            $payload['tipo_gasto'] = '087 - PAGO PROVEEDORES';
        }
        $this->actingAs($this->user)->post(route('tesoreria.caja.store'), $payload)->assertSessionHasNoErrors();
    }

    private function sembrarSaldos(): void
    {
        $this->movimientoManual($this->bs, 'ingreso', 1000, 'Apertura Bs');
        $this->movimientoManual($this->usd, 'ingreso', 200, 'Apertura USD');
        $this->movimientoManual($this->usd, 'ingreso', 50, 'Apertura EUR', 'EUR');
        $this->movimientoManual($this->bs, 'egreso', 250, 'Pago proveedor');
    }

    public function test_cerrar_caja_congela_el_dia_y_el_saldo_de_cierre_queda_como_apertura(): void
    {
        $this->sembrarSaldos();
        $hoy = now()->toDateString();

        $this->actingAs($this->user)->getJson(route('tesoreria.caja.cierre.previa', ['fecha' => $hoy]))
            ->assertOk()
            ->assertJsonPath('cajas.0.saldo_final', 750)
            ->assertJsonPath('cajas.0.ingresos', 1000)
            ->assertJsonPath('cajas.0.egresos', 250)
            ->assertJsonPath('cajas.1.saldo_final', 200)
            ->assertJsonPath('cajas.1.saldo_final_eur', 50);

        $this->actingAs($this->user)->post(route('tesoreria.caja.cierre.store'), [
            'fecha' => $hoy,
            'fisico_bs' => '750,00',
            'fisico_usd' => '200',
            'fisico_eur' => '50',
        ])->assertRedirect(route('tesoreria.caja.index'))->assertSessionHas('success');

        $cierreBs = TesoreriaCajaCierre::query()->where('caja_id', $this->bs->id)->firstOrFail();
        $cierreUsd = TesoreriaCajaCierre::query()->where('caja_id', $this->usd->id)->firstOrFail();
        $this->assertEquals(750.0, $cierreBs->saldo_final);
        $this->assertEquals(0.0, $cierreBs->diferencia);
        $this->assertEquals(200.0, $cierreUsd->saldo_final);
        $this->assertEquals(50.0, $cierreUsd->saldo_final_eur);
        $this->assertEquals(0.0, $cierreUsd->diferencia_eur);

        // El día cerrado no admite más movimientos...
        $saldoAntes = (float) $this->bs->fresh()->saldo;
        $this->actingAs($this->user)->post(route('tesoreria.caja.store'), [
            'caja_id' => $this->bs->id, 'tipo' => 'ingreso', 'fecha' => $hoy,
            'monto_bs' => 5, 'concepto' => 'Fuera de hora',
        ])->assertSessionHasErrors('fecha');
        $this->assertEquals($saldoAntes, (float) $this->bs->fresh()->saldo);

        // ...ni quitar los que ya estaban.
        $egreso = TesoreriaCajaMovimiento::query()->where('concepto', 'Pago proveedor')->firstOrFail();
        $this->actingAs($this->user)->delete(route('tesoreria.caja.destroy', $egreso))->assertSessionHasErrors('movimiento');
        $this->assertNotNull(TesoreriaCajaMovimiento::query()->find($egreso->id));
        $this->assertEquals(750.0, (float) $this->bs->fresh()->saldo);

        // No se puede cerrar dos veces el mismo día.
        $this->actingAs($this->user)->post(route('tesoreria.caja.cierre.store'), ['fecha' => $hoy])
            ->assertSessionHasErrors('cierre');
        $this->assertSame(2, TesoreriaCajaCierre::query()->count());

        // Lo que llega tarde entra con la fecha del día siguiente, no dentro del día congelado.
        $this->assertSame(now()->addDay()->toDateString(), $this->bs->fresh()->fechaLibroMinima());

        $this->actingAs($this->user)->get(route('tesoreria.caja.index'))
            ->assertOk()
            ->assertSee('Caja cerrada al '.now()->format('d/m/Y'))
            ->assertSee('CIERRES DE CAJA');
    }

    public function test_el_conteo_fisico_distinto_exige_observacion_y_guarda_la_diferencia(): void
    {
        $this->sembrarSaldos();
        $hoy = now()->toDateString();

        $this->actingAs($this->user)->post(route('tesoreria.caja.cierre.store'), [
            'fecha' => $hoy, 'fisico_bs' => '700',
        ])->assertSessionHasErrors('cierre');
        $this->assertSame(0, TesoreriaCajaCierre::query()->count());

        $this->actingAs($this->user)->post(route('tesoreria.caja.cierre.store'), [
            'fecha' => $hoy, 'fisico_bs' => '700', 'observacion' => 'Faltan Bs 50 de vuelto',
        ])->assertSessionHasNoErrors();

        $cierre = TesoreriaCajaCierre::query()->where('caja_id', $this->bs->id)->firstOrFail();
        $this->assertEquals(-50.0, $cierre->diferencia);
        $this->assertSame('Faltan Bs 50 de vuelto', $cierre->observacion);
        // El saldo del sistema no se toca por el conteo físico: la diferencia queda registrada.
        $this->assertEquals(750.0, $cierre->saldo_final);
    }

    public function test_reabrir_exige_el_codigo_de_la_gerente_y_vuelve_a_permitir_movimientos(): void
    {
        $this->sembrarSaldos();
        $hoy = now()->toDateString();
        $this->actingAs($this->user)->post(route('tesoreria.caja.cierre.store'), ['fecha' => $hoy])->assertSessionHasNoErrors();

        $this->actingAs($this->user)->post(route('tesoreria.caja.cierre.reabrir'), [
            'fecha' => $hoy, 'codigo_gerente' => '000000',
        ])->assertSessionHasErrors('cierre');
        $this->assertSame(2, TesoreriaCajaCierre::query()->vigentes()->count());

        $codigo = app(CodigoReaperturaCajaDiario::class)->paraFecha();
        $this->actingAs($this->user)->post(route('tesoreria.caja.cierre.reabrir'), [
            'fecha' => $hoy, 'codigo_gerente' => $codigo,
        ])->assertSessionHasNoErrors()->assertSessionHas('success');

        $this->assertSame(0, TesoreriaCajaCierre::query()->vigentes()->count());
        // El cierre reabierto se conserva para la auditoría.
        $this->assertSame(2, TesoreriaCajaCierre::query()->whereNotNull('anulado_at')->count());

        $this->movimientoManual($this->bs, 'ingreso', 10, 'Ya se puede de nuevo');
        $this->assertEquals(760.0, (float) $this->bs->fresh()->saldo);
    }

    public function test_el_cierre_siguiente_abre_con_el_saldo_con_el_que_cerro_el_anterior(): void
    {
        $this->sembrarSaldos();
        // Cierre de AYER: solo cuenta lo de ese día (los movimientos de hoy quedan fuera).
        $ayer = now()->subDay()->toDateString();
        TesoreriaCajaMovimiento::query()->where('caja_id', $this->bs->id)->update(['fecha' => $ayer]);
        TesoreriaCajaMovimiento::query()->where('caja_id', $this->usd->id)->update(['fecha' => $ayer]);
        $this->movimientoManual($this->bs, 'ingreso', 100, 'Venta de hoy');

        $this->actingAs($this->user)->post(route('tesoreria.caja.cierre.store'), ['fecha' => $ayer])->assertSessionHasNoErrors();
        $cierreAyer = TesoreriaCajaCierre::query()->where('caja_id', $this->bs->id)->firstOrFail();
        $this->assertEquals(750.0, $cierreAyer->saldo_final);

        // Hoy sigue abierto: el movimiento de hoy se puede registrar y el cierre de hoy abre con 750.
        $this->movimientoManual($this->bs, 'egreso', 30, 'Gasto de hoy');
        $this->actingAs($this->user)->post(route('tesoreria.caja.cierre.store'), ['fecha' => now()->toDateString()])->assertSessionHasNoErrors();

        $cierreHoy = TesoreriaCajaCierre::query()->where('caja_id', $this->bs->id)->orderByDesc('id')->firstOrFail();
        $this->assertEquals(750.0, $cierreHoy->saldo_inicial);
        $this->assertEquals(100.0, $cierreHoy->ingresos);
        $this->assertEquals(30.0, $cierreHoy->egresos);
        $this->assertEquals(820.0, $cierreHoy->saldo_final);
        $this->assertEquals(now()->toDateString(), $cierreHoy->desde->toDateString());
        $this->assertEquals(820.0, (float) $this->bs->fresh()->saldo);

        // Solo el último día cerrado se puede reabrir.
        $codigo = app(CodigoReaperturaCajaDiario::class)->paraFecha();
        $this->actingAs($this->user)->post(route('tesoreria.caja.cierre.reabrir'), [
            'fecha' => $ayer, 'codigo_gerente' => $codigo,
        ])->assertSessionHasErrors('cierre');
    }

    public function test_arqueos_ya_cerrados_no_se_reabren_y_los_que_llegan_despues_entran_al_dia_siguiente(): void
    {
        $this->migrarCuadreMinimo();

        $antes = $this->cuadreConEfectivo(92001, 'CJA01', 100);
        $despues = $this->cuadreConEfectivo(92002, 'CJA02', 40);

        $this->actingAs($this->user)->post(route('cuadre_caja.conciliar', $antes), [
            'accion' => 'procesar', 'montos' => ['02|' => '100'], 'observacion' => 'Antes del cierre',
        ])->assertRedirect();
        $this->assertEquals(100.0, (float) $this->usd->fresh()->saldo);

        $this->actingAs($this->user)->post(route('tesoreria.caja.cierre.store'), ['fecha' => now()->toDateString()])->assertSessionHasNoErrors();

        // El efectivo de ese arqueo está en un día cerrado: no se puede reabrir ni quitar.
        $this->actingAs($this->user)->post(route('cuadre_caja.reabrir', $antes))->assertSessionHas('error');
        $this->assertNotNull(TesoreriaCajaMovimientoDetalle::query()->where('cuadre_caja_id', $antes->id)->first());
        $this->assertEquals(100.0, (float) $this->usd->fresh()->saldo);
        $this->assertTrue($antes->fresh()->procesado());

        // Un arqueo procesado después del cierre entra con la fecha del día siguiente.
        $this->actingAs($this->user)->post(route('cuadre_caja.conciliar', $despues), [
            'accion' => 'procesar', 'montos' => ['02|' => '40'], 'observacion' => 'Después del cierre',
        ])->assertRedirect();
        $this->assertEquals(140.0, (float) $this->usd->fresh()->saldo);

        $mov = TesoreriaCajaMovimiento::query()
            ->where('caja_id', $this->usd->id)
            ->whereHas('detalles', fn ($q) => $q->where('cuadre_caja_id', $despues->id))
            ->firstOrFail();
        $this->assertSame(now()->addDay()->toDateString(), $mov->fecha->toDateString());

        // El cierre de hoy sigue valiendo lo mismo: lo tardío no lo movió.
        $this->assertEquals(100.0, TesoreriaCajaCierre::query()->where('caja_id', $this->usd->id)->firstOrFail()->saldo_final);

        // Y ese arqueo tardío, al estar en un día abierto, sí se puede reabrir.
        $this->actingAs($this->user)->post(route('cuadre_caja.reabrir', $despues))->assertSessionHasNoErrors();
        $this->assertEquals(100.0, (float) $this->usd->fresh()->saldo);
    }

    private function cuadreConEfectivo(int $idCierre, string $caja, float $usd): CuadreCaja
    {
        $c = CuadreCaja::create([
            'sede' => 'DORAL', 'id_cierre' => $idCierre, 'fecha_cierre' => now()->toDateString(), 'codigo_caja' => $caja,
            'descripcion_caja' => 'CAJA '.substr($caja, -2), 'usuario' => '111', 'usuario_nombre' => 'CAJERA',
            'estado' => 2, 'factor_cambio' => 100,
        ]);
        CuadreCajaPago::create([
            'cuadre_caja_id' => $c->id, 'codigo_metodo' => '02', 'forma_pago' => 'EFECTIVO $',
            'en_dolares' => true, 'ingresos' => $usd, 'ingresos_usd' => $usd,
        ]);

        return $c;
    }

    private function migrarCuadreMinimo(): void
    {
        (require database_path('migrations/2026_11_05_090000_create_cuadres_caja_tables.php'))->up();
        (require database_path('migrations/2026_11_05_130000_cuadres_caja_por_dia_de_caja.php'))->up();
        (require database_path('migrations/2026_11_06_100000_add_estado_tesoreria_to_cuadres_caja.php'))->up();
        (require database_path('migrations/2026_11_06_120000_create_cuadre_caja_lotes_table.php'))->up();
        (require database_path('migrations/2026_11_06_140000_add_banco_to_cuadre_caja_lotes.php'))->up();
        (require database_path('migrations/2026_11_07_100000_add_titular_to_cuadre_caja_lotes.php'))->up();
        if (! Schema::hasTable('tesoreria_ingresos')) {
            Schema::create('tesoreria_ingresos', function (Blueprint $t) {
                $t->id();
                $t->string('tipo');
                $t->string('banco')->nullable();
                $t->string('titular')->nullable();
                $t->date('fecha');
                $t->decimal('monto', 15, 2);
                $t->string('lote_referencia')->nullable();
                $t->text('descripcion')->nullable();
                $t->string('comprobante_path')->nullable();
                $t->unsignedBigInteger('user_id')->nullable();
                $t->boolean('es_conciliado')->default(false);
                $t->date('conciliar_en')->nullable();
                $t->timestamps();
            });
        }
    }
}
