<?php

namespace Tests\Feature;

use App\Models\Cliente;
use App\Models\CuadreCaja;
use App\Models\CuadreCajaLote;
use App\Models\CuadreCajaPago;
use App\Models\TesoreriaIngreso;
use App\Models\User;
use App\Models\UserPermission;
use App\Services\CuadreCajaService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\CreatesNominaSchema;
use Tests\TestCase;

class CuadreCajaTest extends TestCase
{
    use CreatesNominaSchema;

    private CuadreCaja $cierre;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpNominaSchema();
        (require database_path('migrations/2026_11_05_090000_create_cuadres_caja_tables.php'))->up();
        (require database_path('migrations/2026_11_05_130000_cuadres_caja_por_dia_de_caja.php'))->up();
        (require database_path('migrations/2026_11_06_100000_add_estado_tesoreria_to_cuadres_caja.php'))->up();
        (require database_path('migrations/2026_11_06_120000_create_cuadre_caja_lotes_table.php'))->up();
        (require database_path('migrations/2026_11_06_140000_add_banco_to_cuadre_caja_lotes.php'))->up();
        (require database_path('migrations/2026_11_07_100000_add_titular_to_cuadre_caja_lotes.php'))->up();
        (require database_path('migrations/2026_12_28_160000_add_efectivo_devolucion_suite_to_cuadres_caja.php'))->up();
        (require database_path('migrations/2026_12_28_171500_add_nota_credito_devolucion_to_ventas_documentos.php'))->up();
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

        $this->cierre = CuadreCaja::create([
            'sede' => 'DORAL', 'id_cierre' => 49929, 'fecha_cierre' => '2026-10-30', 'codigo_caja' => 'CJA02',
            'descripcion_caja' => 'CAJA 02', 'usuario' => '28738920', 'usuario_nombre' => 'ARIAMNA REYES',
            'estado' => 2, 'factor_cambio' => 889.26,
        ]);
        $this->pagosDeSuite($this->cierre);

        // Otro cierre de la sede donde sí se declaró Binance: queda disponible para agregarlo.
        $otro = CuadreCaja::create([
            'sede' => 'DORAL', 'id_cierre' => 49928, 'fecha_cierre' => '2026-10-30', 'codigo_caja' => 'CJA01',
            'usuario' => '28369458', 'factor_cambio' => 889.26,
        ]);
        CuadreCajaPago::create([
            'cuadre_caja_id' => $otro->id, 'codigo_metodo' => 'TRF', 'forma_pago' => 'TRANSF. $', 'codigo_cuenta' => 'BINANCE',
            'cuenta' => 'BINANCE', 'en_dolares' => true, 'ingresos' => 20, 'ingresos_usd' => 20,
        ]);
    }

    public function test_la_diferencia_es_lo_contado_por_tesoreria_menos_lo_declarado_en_suite(): void
    {
        $tesoreria = $this->usuario('tesoreria');
        $this->actingAs($tesoreria)
            ->post(route('cuadre_caja.conciliar', $this->cierre), [
                'accion' => 'procesar',
                'montos' => ['02|' => '810', 'TDD|PUNTOS' => '', 'TRF|BINANCE' => '22.50'],
                'lotes' => ['TDD|PUNTOS' => $this->lotesCompletos()],
                'observacion' => 'Faltan 5 en efectivo',
            ])
            ->assertRedirect();

        $resumen = app(CuadreCajaService::class)->resumen($this->cierre->fresh()->load(['pagos', 'conteos']));

        $this->assertSame(1637.64, $resumen['ingresos_usd']);
        $this->assertSame(1655.14, $resumen['tesoreria_usd']);
        $this->assertSame(17.5, $resumen['diferencia_usd']);
        $lineas = collect($resumen['lineas'])->keyBy('clave');
        $this->assertSame(-5.0, $lineas['02|']['diferencia_usd']);
        $this->assertSame(0.0, $lineas['TDD|PUNTOS']['diferencia_usd']);
        $this->assertSame(22.5, $lineas['TRF|BINANCE']['diferencia_usd']);
        $this->assertSame('Faltan 5 en efectivo', $this->cierre->fresh()->observacion_tesoreria);
        $this->assertSame($tesoreria->id, $this->cierre->fresh()->conciliado_por);

        $this->actingAs($tesoreria)
            ->get(route('cuadre_caja.index', ['desde' => '2026-10-30', 'hasta' => '2026-10-30']))
            ->assertOk()
            ->assertSee('ARIAMNA REYES')
            ->assertSee('$17,50');

        $this->actingAs($tesoreria)
            ->get(route('cuadre_caja.show', $this->cierre))
            ->assertOk()
            ->assertSee('-$5,00', false)
            ->assertSee('Caja procesada')
            ->assertSee('Reabrir caja');
    }

    public function test_procesar_se_puede_reabrir_y_volver_a_corregir(): void
    {
        $tesoreria = $this->usuario('tesoreria');
        $this->actingAs($tesoreria)->post(route('cuadre_caja.conciliar', $this->cierre), [
            'accion' => 'procesar', 'montos' => ['02|' => '810'], 'observacion' => 'Faltan 5',
        ]);
        $this->assertTrue($this->cierre->fresh()->procesado());

        $this->actingAs($tesoreria)->post(route('cuadre_caja.conciliar', $this->cierre), [
            'accion' => 'procesar', 'montos' => ['02|' => '1'], 'observacion' => 'Otro',
        ])->assertSessionHas('error');
        $this->assertSame(810.0, (float) $this->cierre->fresh()->conteos()->value('monto'));

        $this->actingAs($tesoreria)->post(route('cuadre_caja.reabrir', $this->cierre))->assertRedirect();
        $reabierta = $this->cierre->fresh();
        $this->assertTrue($reabierta->pendiente());
        $this->assertSame($tesoreria->id, (int) $reabierta->reabierto_por);
        $this->assertSame('Faltan 5', $reabierta->observacion_tesoreria);

        $this->actingAs($tesoreria)->post(route('cuadre_caja.conciliar', $this->cierre), [
            'accion' => 'procesar', 'montos' => ['02|' => '815'], 'observacion' => 'Ya repuso',
        ]);
        $this->assertTrue($this->cierre->fresh()->procesado());
        $this->assertSame(815.0, (float) $this->cierre->fresh()->conteos()->value('monto'));
    }

    public function test_pdf_solo_cerradas_y_separadas_por_sede(): void
    {
        $tesoreria = $this->usuario('tesoreria');
        $this->actingAs($tesoreria)->post(route('cuadre_caja.conciliar', $this->cierre), [
            'accion' => 'procesar', 'montos' => ['02|' => '810'], 'observacion' => 'Faltan 5',
        ]);

        // Procesada: no entra al PDF (solo cerradas).
        $resVacio = $this->actingAs($tesoreria)->get(route('cuadre_caja.pdf', [
            'desde' => '2026-10-30', 'hasta' => '2026-10-30', 'sede' => 'DORAL',
        ]));
        $resVacio->assertOk();
        $this->assertStringStartsWith('%PDF', $resVacio->getContent());
        $this->assertStringContainsString('Arqueo_caja_cerradas_2026-10-30_2026-10-30_DORAL.pdf', (string) $resVacio->headers->get('Content-Disposition'));

        $this->actingAs($tesoreria)->post(route('cuadre_caja.conciliar', $this->cierre), [
            'accion' => 'cerrar', 'motivo' => 'faltante',
            'observacion' => 'Cerrada para PDF',
        ])->assertSessionHasNoErrors();

        $res = $this->actingAs($tesoreria)->get(route('cuadre_caja.pdf', [
            'desde' => '2026-10-30', 'hasta' => '2026-10-30',
        ]));
        $res->assertOk();
        $this->assertStringStartsWith('%PDF', $res->getContent());

        $this->actingAs($tesoreria)->get(route('cuadre_caja.index', [
            'desde' => '2026-10-30', 'hasta' => '2026-10-30',
        ]))->assertOk()->assertSee('/cuadre-caja/pdf', false)->assertSee('PDF cerradas');
    }

    public function test_cerrar_pide_motivo_y_observacion_y_reabrir_exige_codigo_gerente(): void
    {
        $tesoreria = $this->usuario('tesoreria');

        $this->actingAs($tesoreria)->post(route('cuadre_caja.conciliar', $this->cierre), [
            'accion' => 'cerrar', 'montos' => ['02|' => '815'], 'observacion' => 'Todo bien',
        ])->assertSessionHasErrors('motivo');
        $this->actingAs($tesoreria)->post(route('cuadre_caja.conciliar', $this->cierre), [
            'accion' => 'cerrar', 'montos' => ['02|' => '815'], 'motivo' => 'faltante',
        ])->assertSessionHasErrors('observacion');
        $this->assertTrue($this->cierre->fresh()->pendiente());

        $this->actingAs($tesoreria)->post(route('cuadre_caja.conciliar', $this->cierre), [
            'accion' => 'cerrar', 'montos' => ['02|' => '815', 'TDD|PUNTOS' => ''],
            'lotes' => ['TDD|PUNTOS' => $this->lotesCompletos()],
            'motivo' => 'cuadrada', 'observacion' => 'Cuadró exacto',
        ])->assertSessionHasNoErrors();

        $cerrada = $this->cierre->fresh();
        $this->assertTrue($cerrada->cerrado());
        $this->assertSame('cuadrada', $cerrada->motivo_cierre);
        $this->assertSame('Cuadró exacto', $cerrada->observacion_tesoreria);

        $this->actingAs($tesoreria)->post(route('cuadre_caja.reabrir', $this->cierre))->assertSessionHas('error');
        $this->assertTrue($this->cierre->fresh()->cerrado());

        $this->actingAs($tesoreria)->post(route('cuadre_caja.reabrir', $this->cierre), [
            'codigo_gerente' => '000000',
        ])->assertSessionHas('error');
        $this->assertTrue($this->cierre->fresh()->cerrado());

        $codigo = app(\App\Services\CodigoReaperturaCajaDiario::class)->paraFecha();
        $this->actingAs($tesoreria)->post(route('cuadre_caja.reabrir', $this->cierre), [
            'codigo_gerente' => $codigo,
        ])->assertRedirect()->assertSessionHas('status');
        $this->assertTrue($this->cierre->fresh()->pendiente());

        $this->actingAs($tesoreria)->get(route('cuadre_caja.show', $this->cierre))
            ->assertOk()
            ->assertSee('name="montos[02|]"', false);

        $this->actingAs($tesoreria)->post(route('cuadre_caja.conciliar', $this->cierre), [
            'accion' => 'cerrar', 'motivo' => 'cuadrada', 'observacion' => 'Cuadró exacto otra vez',
            'montos' => ['02|' => '815', 'TDD|PUNTOS' => ''],
            'lotes' => ['TDD|PUNTOS' => $this->lotesCompletos()],
        ]);
        $this->actingAs($tesoreria)->get(route('cuadre_caja.show', $this->cierre))
            ->assertOk()
            ->assertSee('Caja cerrada')
            ->assertSee('Caja cuadrada, sin diferencia')
            ->assertSee('Código de la gerente')
            ->assertDontSee('↺ Reabrir caja');

        $this->actingAs($tesoreria)
            ->get(route('cuadre_caja.index', ['desde' => '2026-10-30', 'hasta' => '2026-10-30', 'estado' => 'cerrado']))
            ->assertOk()
            ->assertSee('ARIAMNA REYES');
    }

    public function test_gerente_ve_el_codigo_del_dia_y_tesoreria_no(): void
    {
        $codigo = app(\App\Services\CodigoReaperturaCajaDiario::class)->paraFecha();

        $this->actingAs($this->usuario('gerente'))
            ->get(route('cuadre_caja.codigo_reapertura'))
            ->assertOk()
            ->assertSee($codigo)
            ->assertSee('Código del día');

        $this->actingAs($this->usuario('tesoreria'))
            ->get(route('cuadre_caja.codigo_reapertura'))
            ->assertForbidden();
    }

    public function test_una_caja_procesada_se_puede_cerrar_sin_cambiar_los_montos(): void
    {
        $tesoreria = $this->usuario('tesoreria');
        $this->actingAs($tesoreria)->post(route('cuadre_caja.conciliar', $this->cierre), [
            'accion' => 'procesar', 'montos' => ['02|' => '810'], 'observacion' => 'Faltan 5',
        ]);

        $this->actingAs($tesoreria)->post(route('cuadre_caja.conciliar', $this->cierre), [
            'accion' => 'cerrar', 'motivo' => 'faltante',
            'observacion' => 'Se anota sin cargar a la cajera',
        ])->assertSessionHasNoErrors();

        $cerrada = $this->cierre->fresh();
        $this->assertTrue($cerrada->cerrado());
        $this->assertSame(810.0, (float) $cerrada->conteos()->value('monto'));
        $this->assertSame(0, \App\Models\Nomina\NominaComisionDescuento::query()->where('tipo', 'FALTANTE')->count());
    }

    public function test_una_forma_de_pago_sin_contar_cuenta_como_cero_al_conciliar(): void
    {
        $this->actingAs($this->usuario('tesoreria'))
            ->post(route('cuadre_caja.conciliar', $this->cierre), [
                'accion' => 'procesar', 'montos' => ['02|' => '815', 'TDD|PUNTOS' => ''], 'observacion' => 'Sin punto',
            ]);

        $resumen = app(CuadreCajaService::class)->resumen($this->cierre->fresh()->load(['pagos', 'conteos']));

        $this->assertSame(-822.64, $resumen['diferencia_usd']);
    }

    public function test_lo_contado_no_se_pierde_cuando_el_sincronizador_vuelve_a_subir_el_cierre(): void
    {
        $this->actingAs($this->usuario('tesoreria'))
            ->post(route('cuadre_caja.conciliar', $this->cierre), [
                'accion' => 'procesar', 'montos' => ['02|' => '810', 'TDD|PUNTOS' => ''],
                'lotes' => ['TDD|PUNTOS' => $this->lotesCompletos()], 'observacion' => 'Faltan 5',
            ]);

        CuadreCajaPago::query()->where('cuadre_caja_id', $this->cierre->id)->delete();
        $this->pagosDeSuite($this->cierre);

        $resumen = app(CuadreCajaService::class)->resumen($this->cierre->fresh()->load(['pagos', 'conteos']));
        $this->assertSame(-5.0, $resumen['diferencia_usd']);
    }

    public function test_sin_nombre_de_suite_muestra_el_de_la_ficha_del_empleado_por_cedula(): void
    {
        Cliente::create(['cedula' => '28369458', 'nombre' => 'MARIA PEREZ']);
        $sinNombre = CuadreCaja::create([
            'sede' => 'DORAL', 'fecha_cierre' => '2026-10-31', 'codigo_caja' => 'CJA03',
            'usuario' => 'V28369458', 'factor_cambio' => 889.26,
        ]);
        $tesoreria = $this->usuario('tesoreria');

        $this->actingAs($tesoreria)
            ->get(route('cuadre_caja.index', ['desde' => '2026-10-31', 'hasta' => '2026-10-31', 'cajera' => 'maria']))
            ->assertOk()
            ->assertSee('MARIA PEREZ')
            ->assertSee('V28369458');

        $this->actingAs($tesoreria)->get(route('cuadre_caja.show', $sinNombre))
            ->assertOk()
            ->assertSee('MARIA PEREZ')
            ->assertSee('sin cierre en Suite todavía');
        $this->assertSame('MARIA PEREZ', $sinNombre->fresh()->usuario_nombre);
    }

    public function test_si_usuario_nombre_es_la_cedula_busca_el_nombre_real(): void
    {
        Cliente::create(['cedula' => '28501917', 'nombre' => 'ANAIS HERMOSO']);
        CuadreCaja::create([
            'sede' => 'DORAL', 'fecha_cierre' => '2026-11-22', 'codigo_caja' => 'CJA02',
            'usuario' => '28501917', 'usuario_nombre' => '28501917', 'factor_cambio' => 919.82,
        ]);
        $tesoreria = $this->usuario('tesoreria');

        $this->actingAs($tesoreria)
            ->get(route('cuadre_caja.index', ['desde' => '2026-11-22', 'hasta' => '2026-11-22']))
            ->assertOk()
            ->assertSee('ANAIS HERMOSO')
            ->assertSee('28501917');
    }

    public function test_ver_no_deja_conciliar_y_sin_permiso_no_entra(): void
    {
        $sinPermiso = $this->usuario(User::ROLE_SUPERVISOR);
        $this->assertNotSame(200, $this->actingAs($sinPermiso)->get(route('cuadre_caja.index'))->status());

        $soloVer = $this->usuario(User::ROLE_SUPERVISOR);
        UserPermission::create(['user_id' => $soloVer->id, 'permission' => 'cuadre_caja']);
        $soloVer = $soloVer->fresh();

        $this->actingAs($soloVer)->get(route('cuadre_caja.show', $this->cierre))->assertOk()
            ->assertDontSee('Procesar caja')->assertDontSee('Cerrar caja');
        $this->actingAs($soloVer)->post(route('cuadre_caja.conciliar', $this->cierre), [
            'accion' => 'procesar', 'montos' => ['02|' => '1'], 'observacion' => 'x',
        ]);
        $this->actingAs($soloVer)->post(route('cuadre_caja.reabrir', $this->cierre));
        $this->assertFalse($this->cierre->fresh()->conciliado());
    }

    public function test_los_lotes_del_punto_de_venta_suman_su_monto_y_quedan_en_tesoreria(): void
    {
        $tesoreria = $this->usuario('tesoreria');
        $this->actingAs($tesoreria)->post(route('cuadre_caja.conciliar', $this->cierre), [
            'accion' => 'procesar', 'montos' => ['02|' => '815', 'TDD|PUNTOS' => '1'],
            'lotes' => ['TDD|PUNTOS' => [['lote' => '101', 'monto' => '500000'], ['lote' => '102', 'monto' => '200000']]],
            'observacion' => 'Falta un lote',
        ])->assertSessionHasNoErrors()->assertSessionHas('status');

        $resumen = app(CuadreCajaService::class)->resumen($this->cierre->fresh()->load(['pagos', 'conteos', 'lotes']));
        $pos = collect($resumen['lineas'])->keyBy('clave')['TDD|PUNTOS'];
        $this->assertSame(700000.0, (float) $pos['tesoreria']);
        $this->assertSame(['101', '102'], array_column($pos['lotes'], 'lote'));

        $ingresos = TesoreriaIngreso::query()->orderBy('lote_referencia')->get();
        $this->assertSame(['101', '102'], $ingresos->pluck('lote_referencia')->all());
        $this->assertSame(['BANESCO'], $ingresos->pluck('banco')->unique()->values()->all());
        $this->assertSame(['DORAL'], $ingresos->pluck('titular')->unique()->values()->all());
        $this->assertSame('punto_venta', $ingresos->first()->tipo);
        $this->assertSame('2026-10-30', substr((string) $ingresos->first()->fecha, 0, 10));

        $this->actingAs($tesoreria)->get(route('cuadre_caja.show', $this->cierre))
            ->assertOk()
            ->assertSee('Total puntos de venta')
            ->assertSee('Lote <b>101</b>', false);
    }

    public function test_reprocesar_actualiza_los_lotes_sin_duplicarlos_y_un_lote_conciliado_no_se_quita(): void
    {
        $tesoreria = $this->usuario('tesoreria');
        $procesar = fn (array $lotes) => $this->actingAs($tesoreria)->post(route('cuadre_caja.conciliar', $this->cierre), [
            'accion' => 'procesar', 'montos' => ['02|' => '815'], 'lotes' => ['TDD|PUNTOS' => $lotes], 'observacion' => 'ok',
        ]);

        $procesar([['lote' => '101', 'monto' => '500000'], ['lote' => '102', 'monto' => '200000']]);
        $this->actingAs($tesoreria)->post(route('cuadre_caja.reabrir', $this->cierre));
        $procesar([['lote' => '101', 'monto' => '500000'], ['lote' => '102', 'monto' => '231536.94']]);

        $this->assertSame(2, TesoreriaIngreso::query()->count());
        $this->assertSame(231536.94, (float) TesoreriaIngreso::query()->where('lote_referencia', '102')->value('monto'));

        TesoreriaIngreso::query()->where('lote_referencia', '101')->update(['es_conciliado' => true]);
        $this->actingAs($tesoreria)->post(route('cuadre_caja.reabrir', $this->cierre));
        $procesar([['lote' => '102', 'monto' => '231536.94']])->assertSessionHas('error');

        $this->assertTrue($this->cierre->fresh()->pendiente());
        $this->assertSame(2, CuadreCajaLote::query()->count());
        $this->assertSame(2, TesoreriaIngreso::query()->count());
    }

    public function test_un_lote_que_tesoreria_ya_cargo_a_mano_se_enlaza_en_vez_de_duplicarse(): void
    {
        $manual = TesoreriaIngreso::create([
            'tipo' => 'punto_venta', 'banco' => 'BANESCO', 'titular' => 'DORAL', 'fecha' => '2026-10-30',
            'monto' => 731536.94, 'lote_referencia' => '777',
        ]);

        $this->actingAs($this->usuario('tesoreria'))->post(route('cuadre_caja.conciliar', $this->cierre), [
            'accion' => 'procesar', 'montos' => ['02|' => '815'],
            'lotes' => ['TDD|PUNTOS' => [['lote' => '777', 'monto' => '731536.94']]], 'observacion' => 'ok',
        ])->assertSessionHasNoErrors();

        $this->assertSame(1, TesoreriaIngreso::query()->count());
        $this->assertSame($manual->id, (int) CuadreCajaLote::query()->value('tesoreria_ingreso_id'));
    }

    public function test_cada_lote_va_a_tesoreria_con_el_banco_elegido(): void
    {
        $tesoreria = $this->usuario('tesoreria');
        $this->actingAs($tesoreria)->post(route('cuadre_caja.conciliar', $this->cierre), [
            'accion' => 'procesar', 'montos' => ['02|' => '815'],
            'lotes' => ['TDD|PUNTOS' => [
                ['banco' => 'BANESCO', 'lote' => '9', 'monto' => '500000'],
                ['banco' => 'BNC', 'titular' => 'LNACEH', 'lote' => '9', 'monto' => '231536.94'],
            ]],
            'observacion' => 'Dos puntos',
        ])->assertSessionHasNoErrors()->assertSessionMissing('error');

        $this->assertSame(
            ['BANESCO' => 500000.0, 'BNC' => 231536.94],
            TesoreriaIngreso::query()->orderBy('banco')->get()->mapWithKeys(fn ($i) => [$i->banco => (float) $i->monto])->all()
        );
        $this->assertSame(
            ['BANESCO' => 'DORAL', 'BNC' => 'LNACEH'],
            TesoreriaIngreso::query()->orderBy('banco')->pluck('titular', 'banco')->all()
        );

        $this->actingAs($tesoreria)->get(route('cuadre_caja.show', $this->cierre))
            ->assertOk()
            ->assertSee('BNC · LNACEH · Lote <b>9</b>', false);

        $this->actingAs($tesoreria)->post(route('cuadre_caja.reabrir', $this->cierre));
        $this->actingAs($tesoreria)->post(route('cuadre_caja.conciliar', $this->cierre), [
            'accion' => 'procesar', 'montos' => ['02|' => '815'],
            'lotes' => ['TDD|PUNTOS' => [['banco' => 'BOGUS', 'lote' => '1', 'monto' => '5']]], 'observacion' => 'x',
        ])->assertSessionHas('error');
    }

    public function test_descuento_divisas_no_sale_en_el_arqueo_ni_suma(): void
    {
        $caja = CuadreCaja::create([
            'sede' => 'DORAL', 'fecha_cierre' => '2026-11-26', 'codigo_caja' => 'CJA01', 'descripcion_caja' => 'CAJA 01',
            'usuario' => '123', 'usuario_nombre' => 'CAJERA', 'factor_cambio' => 40,
        ]);
        CuadreCajaPago::create([
            'cuadre_caja_id' => $caja->id, 'codigo_metodo' => '02', 'forma_pago' => 'EFECTIVO $',
            'en_dolares' => true, 'ingresos' => 100, 'ingresos_usd' => 100,
        ]);
        CuadreCajaPago::create([
            'cuadre_caja_id' => $caja->id, 'codigo_metodo' => '12', 'forma_pago' => 'DESCUENTO DIVISAS 30%',
            'en_dolares' => true, 'ingresos' => 416.67, 'ingresos_usd' => 416.67,
        ]);

        $svc = app(CuadreCajaService::class);
        $lineas = collect($svc->lineas($caja->load(['pagos', 'conteos', 'lotes'])));
        $this->assertFalse($lineas->contains(fn ($l) => str_contains(mb_strtoupper((string) $l['forma_pago']), 'DESCUENTO DIVISAS')));
        $this->assertSame(100.0, $svc->resumen($caja->fresh()->load(['pagos', 'conteos', 'lotes']))['ingresos_usd']);

        $this->actingAs($this->usuario('tesoreria'))
            ->get(route('cuadre_caja.show', $caja))
            ->assertOk()
            ->assertDontSee('DESCUENTO DIVISAS');
    }

    public function test_nomina_no_sale_en_el_arqueo_ni_suma_al_cuadre(): void
    {
        $caja = CuadreCaja::create([
            'sede' => 'DORAL', 'fecha_cierre' => '2026-11-26', 'codigo_caja' => 'CJA03', 'descripcion_caja' => 'CAJA 03',
            'usuario' => '999', 'usuario_nombre' => 'CAJERA', 'factor_cambio' => 40,
        ]);
        CuadreCajaPago::create([
            'cuadre_caja_id' => $caja->id, 'codigo_metodo' => '02', 'forma_pago' => 'EFECTIVO $',
            'en_dolares' => true, 'ingresos' => 100, 'ingresos_usd' => 100,
        ]);
        CuadreCajaPago::create([
            'cuadre_caja_id' => $caja->id, 'codigo_metodo' => '03', 'forma_pago' => 'NOMINA',
            'en_dolares' => true, 'ingresos' => 31.50, 'ingresos_usd' => 31.50,
        ]);

        $svc = app(CuadreCajaService::class);
        $lineas = collect($svc->lineas($caja->load(['pagos', 'conteos', 'lotes'])));
        $this->assertFalse($lineas->contains(fn ($l) => strtoupper((string) ($l['codigo_metodo'] ?? '')) === '03'));
        $this->assertFalse($lineas->contains(fn ($l) => str_contains(mb_strtoupper((string) $l['forma_pago']), 'NOMINA')));
        $this->assertSame(100.0, $svc->resumen($caja->fresh()->load(['pagos', 'conteos', 'lotes']))['ingresos_usd']);

        $this->actingAs($this->usuario('tesoreria'))
            ->get(route('cuadre_caja.show', $caja))
            ->assertOk()
            ->assertDontSee('NOMINA');
    }

    public function test_nota_de_credito_no_suma_y_el_efectivo_devuelto_compensa_la_diferencia(): void
    {
        if (! Schema::hasColumn('ventas_documentos', 'usuario')) {
            Schema::table('ventas_documentos', fn (Blueprint $t) => $t->string('usuario')->nullable());
        }
        // Caja 04 de Jorgelis (10/11): dos devoluciones, una en efectivo (91.949,82) y otra con nota de crédito (6.717,55).
        $caja = CuadreCaja::create([
            'sede' => 'DORAL', 'fecha_cierre' => '2026-11-10', 'codigo_caja' => 'CJA04', 'descripcion_caja' => 'CAJA 04',
            'usuario' => '31234681', 'usuario_nombre' => 'JORGELIS VELAZQUEZ', 'factor_cambio' => 899.27,
        ]);
        foreach ([['02', 'EFECTIVO $', true, 535, 535], ['CASHEA', 'CASHEA', true, 1084.04, 1084.04], ['NDC', 'NOTA DE CRÉDITO', false, 6717.55, 7.47]] as [$m, $f, $usd, $bs, $u]) {
            CuadreCajaPago::create(['cuadre_caja_id' => $caja->id, 'codigo_metodo' => $m, 'forma_pago' => $f, 'en_dolares' => $usd, 'ingresos' => $bs, 'ingresos_usd' => $u]);
        }
        foreach ([['1699', 91949.82], ['1700', 6717.55]] as [$doc, $bs]) {
            \Illuminate\Support\Facades\DB::table('ventas_documentos')->insert([
                'sede' => 'DORAL', 'tipo_documento' => 'DEV', 'numero_documento' => $doc, 'fecha' => '2026-11-10', 'estado' => 'registrado',
                'total_neto_bs' => $bs, 'total_neto_usd' => 0, 'usuario' => '31234681', 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        $lineas = collect(app(CuadreCajaService::class)->lineas($caja->load(['pagos', 'conteos', 'lotes'])))->keyBy('clave');
        $this->assertSame('no_suma', $lineas['NDC|']['regla']);
        $this->assertSame('devolucion', $lineas['NDC1|']['regla']);
        $this->assertSame(91949.82, $lineas['NDC1|']['suite']);
        $this->assertSame(102.25, $lineas['NDC1|']['suite_usd']);

        // La cajera le dio $102,25 al cliente del efectivo y le faltan 2,75: contó 430.
        $this->actingAs($this->usuario('tesoreria'))->post(route('cuadre_caja.conciliar', $caja), [
            'accion' => 'procesar', 'montos' => ['02|' => '430', 'CASHEA|' => '1084.04'], 'observacion' => 'Faltante por tasa en devolución',
        ])->assertSessionHasNoErrors();
        $svc = app(CuadreCajaService::class);
        $caja = $caja->fresh()->load(['pagos', 'conteos', 'lotes']);
        $resumen = $svc->resumen($caja);
        $this->assertSame(1619.04, $resumen['ingresos_usd']);
        $this->assertSame(1616.29, $resumen['tesoreria_usd']);
        $this->assertSame(-2.75, $resumen['diferencia_usd']);

        // Dashboard / consolidado Suite: la devolución resta en ventas y no infla el contado.
        $dash = $svc->montosComoDashboard($caja);
        $this->assertEqualsWithDelta(1516.79, $dash['ingresos_usd'], 0.01);
        $this->assertEqualsWithDelta(1514.04, $dash['tesoreria_usd'], 0.01);
        $this->assertEqualsWithDelta(-2.75, $dash['diferencia_usd'], 0.01);
        $matriz = $svc->matrizDashboard(\Carbon\Carbon::parse('2026-11-10'), \Carbon\Carbon::parse('2026-11-10'), 'DORAL');
        $this->assertEqualsWithDelta($dash['ingresos_usd'], (float) $matriz['totales']['suite'] - (float) (collect($matriz['filas'])->firstWhere('clave', 'FACCRED|')['suite'] ?? 0), 0.01);
        $this->assertEqualsWithDelta($dash['tesoreria_usd'], (float) $matriz['totales']['tesoreria'], 0.01);
        $this->assertEqualsWithDelta($dash['diferencia_usd'], (float) $matriz['totales']['diferencia'], 0.01);

        $this->get(route('cuadre_caja.show', $caja))->assertOk()
            ->assertSee('No suma al cuadre')->assertSee('Devuelto en efectivo')->assertSee('-$2,75', false);
    }

    public function test_efectivo_devolucion_del_cierre_deja_fuera_la_devolucion_por_nota_de_credito(): void
    {
        if (! Schema::hasColumn('ventas_documentos', 'usuario')) {
            Schema::table('ventas_documentos', fn (Blueprint $t) => $t->string('usuario')->nullable());
        }
        // Sambil CAJA 01, Oscar, 22/12: Suite dejó en efectivo solo la DEV 200.
        // La DEV 199 salió por nota de crédito y ese día la nota todavía no se cobró.
        $caja = CuadreCaja::create([
            'sede' => 'SAMBIL', 'id_cierre' => 434, 'fecha_cierre' => '2026-12-22', 'codigo_caja' => 'CJA01',
            'descripcion_caja' => 'CAJA 01', 'usuario' => 'V27420921', 'usuario_nombre' => 'OSCAR PALOMO',
            'factor_cambio' => 948.46, 'efectivo_devolucion_bs' => 75167.15, 'efectivo_devolucion_usd' => 79.25,
        ]);
        CuadreCajaPago::create([
            'cuadre_caja_id' => $caja->id, 'codigo_metodo' => '02', 'forma_pago' => 'EFECTIVO $',
            'en_dolares' => true, 'ingresos' => 2524.91, 'ingresos_usd' => 2524.91,
        ]);
        foreach ([['199', 151585.60], ['200', 75167.15]] as [$doc, $bs]) {
            \Illuminate\Support\Facades\DB::table('ventas_documentos')->insert([
                'sede' => 'SAMBIL', 'tipo_documento' => 'DEV', 'numero_documento' => $doc, 'fecha' => '2026-12-22',
                'estado' => 'registrado', 'total_neto_bs' => $bs, 'total_neto_usd' => 0, 'usuario' => 'V27420921',
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        $lineas = collect(app(CuadreCajaService::class)->lineas($caja->load(['pagos', 'conteos', 'lotes'])))->keyBy('clave');
        $this->assertSame('devolucion', $lineas['NDC1|']['regla']);
        $this->assertEqualsWithDelta(75167.15, $lineas['NDC1|']['suite'], 0.01);
        $this->assertEqualsWithDelta(79.25, $lineas['NDC1|']['suite_usd'], 0.01);

        $caja->efectivo_devolucion_bs = 0;
        $caja->save();
        $lineasCero = collect(app(CuadreCajaService::class)->lineas($caja->fresh()->load(['pagos', 'conteos', 'lotes'])))->keyBy('clave');
        $this->assertEqualsWithDelta(0.0, $lineasCero['NDC1|']['suite'], 0.01);
    }

    public function test_devolucion_autorizada_resta_en_las_formas_de_pago_de_su_factura(): void
    {
        (require database_path('migrations/2026_11_07_120000_reportes_suite_ventas_pagos.php'))->up();
        if (! Schema::hasColumn('ventas_documentos', 'factura_origen')) {
            Schema::table('ventas_documentos', fn (Blueprint $t) => $t->string('factura_origen')->nullable());
        }
        $db = \Illuminate\Support\Facades\DB::class;
        $caja = CuadreCaja::create([
            'sede' => 'SAMBIL', 'id_cierre' => 434, 'fecha_cierre' => '2026-12-22', 'codigo_caja' => 'CJA01',
            'descripcion_caja' => 'CAJA 01', 'usuario' => 'V27420921', 'usuario_nombre' => 'OSCAR PALOMO',
            'factor_cambio' => 948.46, 'efectivo_devolucion_bs' => 75167.15, 'efectivo_devolucion_usd' => 79.25,
        ]);
        CuadreCajaPago::create(['cuadre_caja_id' => $caja->id, 'codigo_metodo' => 'CASHEA', 'forma_pago' => 'CASHEA', 'en_dolares' => true, 'ingresos' => 1000, 'ingresos_usd' => 1000]);
        CuadreCajaPago::create(['cuadre_caja_id' => $caja->id, 'codigo_metodo' => 'TRFBS', 'forma_pago' => 'TRANSFERENCIA BS', 'codigo_cuenta' => 'BAN01', 'cuenta' => 'BANESCO P.V. JRZ', 'en_dolares' => false, 'ingresos' => 94846, 'ingresos_usd' => 100]);
        foreach ([['199', '8918', 151585.60, 160], ['200', '8582', 75167.15, 80], ['201', '8600', 9484.60, 10]] as [$doc, $fac, $bs, $usd]) {
            $db::table('ventas_documentos')->insert([
                'sede' => 'SAMBIL', 'tipo_documento' => 'DEV', 'numero_documento' => $doc, 'factura_origen' => $fac, 'fecha' => '2026-12-22',
                'estado' => 'registrado', 'total_neto_bs' => $bs, 'total_neto_usd' => $usd, 'usuario' => 'V27420921',
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        $pago = fn (array $extra) => $db::table('ventas_pagos')->insert($extra + [
            'sede' => 'SAMBIL', 'fecha' => '2026-12-21 23:02:07', 'origen' => 'FACVEN', 'numero_documento' => '8918',
            'codigo_caja' => 'CJA01', 'usuario' => 'V27420921', 'tipo_movimiento' => 'INGRESO',
        ]);
        $pago(['id_movimiento' => 1, 'relacion_pago' => 1, 'codigo_metodo' => 'CASHEA', 'forma_pago' => 'CASHEA', 'en_dolares' => true, 'monto_bs' => 128, 'monto_usd' => 128, 'referencia' => '272324220']);
        $pago(['id_movimiento' => 2, 'relacion_pago' => 2, 'codigo_metodo' => 'TRFBS', 'forma_pago' => 'TRANSFERENCIA BS', 'codigo_cuenta' => 'BAN01', 'cuenta' => 'BANESCO P.V. JRZ', 'en_dolares' => false, 'monto_bs' => 30317.12, 'monto_usd' => 32, 'referencia' => '122040']);
        // Otra devolución fuera de la lista: no se reparte.
        $pago(['id_movimiento' => 3, 'numero_documento' => '8600', 'codigo_metodo' => 'TRF', 'forma_pago' => 'TRANSF. $', 'codigo_cuenta' => 'BINANCE', 'en_dolares' => true, 'monto_bs' => 10, 'monto_usd' => 10]);

        $this->actingAs($this->usuario('tesoreria'))->post(route('cuadre_caja.conciliar', $caja), [
            'accion' => 'procesar', 'montos' => ['CASHEA|' => '1000', 'TRFBS|TODAS_TRFBS' => '94846'], 'observacion' => 'rev',
        ])->assertSessionHasNoErrors();

        $svc = app(CuadreCajaService::class);
        $caja = $caja->fresh()->load(['pagos', 'conteos', 'lotes']);
        $resumen = $svc->resumen($caja);
        $lineas = collect($resumen['lineas'])->keyBy('clave');
        $this->assertSame(872.0, $lineas['CASHEA|']['suite']);
        $this->assertSame(1000.0, $lineas['CASHEA|']['tesoreria_usd']);
        $this->assertSame(128.0, $lineas['CASHEA|']['diferencia_usd']);
        $this->assertSame(64528.88, $lineas['TRFBS|TODAS_TRFBS']['suite']);
        $this->assertSame(68.04, $lineas['TRFBS|TODAS_TRFBS']['suite_usd']);
        $this->assertSame(31.96, $lineas['TRFBS|TODAS_TRFBS']['diferencia_usd']);
        $this->assertSame(0.0, $lineas['TRF|BINANCE']['suite_usd']);
        $this->assertSame(940.04, $resumen['ingresos_usd']);
        $this->assertSame(1179.25, $resumen['tesoreria_usd']);
        $this->assertSame(239.21, $resumen['diferencia_usd']);

        $dash = $svc->montosComoDashboard($caja);
        $this->assertSame(860.79, $dash['ingresos_usd']);
        $this->assertSame(1100.0, $dash['tesoreria_usd']);
        $this->assertSame(239.21, $dash['diferencia_usd']);

        $this->get(route('cuadre_caja.show', $caja))->assertOk()
            ->assertSee('$872,00', false)
            ->assertDontSee('DEV 199');

        // Si Suite ya la incluyó en el efectivo devuelto, no se cuenta dos veces.
        $caja->efectivo_devolucion_bs = 236237.35;
        $this->assertSame(1000.0, collect($svc->lineas($caja))->keyBy('clave')['CASHEA|']['suite_usd']);
        $caja->efectivo_devolucion_bs = 75167.15;

        // Si después se usa la nota de crédito, tampoco.
        $pago(['id_movimiento' => 4, 'fecha' => '2026-12-23 10:00:00', 'numero_documento' => '9000', 'codigo_metodo' => 'NDC', 'forma_pago' => 'NOTA DE CRÉDITO', 'monto_bs' => 151585.60, 'monto_usd' => 160, 'referencia' => '8918']);
        $this->assertSame(1000.0, collect($svc->lineas($caja))->keyBy('clave')['CASHEA|']['suite_usd']);
    }

    public function test_devolucion_con_nota_pendiente_no_entra_al_efectivo_devuelto(): void
    {
        if (! Schema::hasColumn('ventas_documentos', 'usuario')) {
            Schema::table('ventas_documentos', fn (Blueprint $t) => $t->string('usuario')->nullable());
        }
        if (! Schema::hasColumn('ventas_documentos', 'nota_credito_estado')) {
            Schema::table('ventas_documentos', function (Blueprint $t) {
                $t->decimal('nota_credito_bs', 18, 2)->nullable();
                $t->string('nota_credito_estado', 24)->nullable();
            });
        }
        // Doral 22/12: la devolución quedó en nota pendiente y ese día la nota no se cobró.
        $caja = CuadreCaja::create([
            'sede' => 'DORAL', 'fecha_cierre' => '2026-12-22', 'codigo_caja' => 'CJA03', 'descripcion_caja' => 'CAJA 03',
            'usuario' => '31629048', 'usuario_nombre' => 'JHOSMARLYN', 'factor_cambio' => 948.46,
        ]);
        \Illuminate\Support\Facades\DB::table('ventas_documentos')->insert([
            [
                'sede' => 'DORAL', 'tipo_documento' => 'DEV', 'numero_documento' => '1828', 'fecha' => '2026-12-22',
                'estado' => 'registrado', 'total_neto_bs' => 3009786.06, 'total_neto_usd' => 3173.34, 'usuario' => '31629048',
                'nota_credito_bs' => 3009786.06, 'nota_credito_estado' => 'PENDIENTE',
                'created_at' => now(), 'updated_at' => now(),
            ],
            [
                'sede' => 'DORAL', 'tipo_documento' => 'DEV', 'numero_documento' => '1808', 'fecha' => '2026-12-22',
                'estado' => 'registrado', 'total_neto_bs' => 1421115.00, 'total_neto_usd' => 1500, 'usuario' => '31629048',
                'nota_credito_bs' => 1421115.00, 'nota_credito_estado' => 'PROCESADO_DEV',
                'created_at' => now(), 'updated_at' => now(),
            ],
        ]);

        $lineas = collect(app(CuadreCajaService::class)->lineas($caja->load(['pagos', 'conteos', 'lotes'])))->keyBy('clave');
        $this->assertSame('devolucion', $lineas['NDC1|']['regla']);
        $this->assertEqualsWithDelta(1421115.00, $lineas['NDC1|']['suite'], 0.01);
    }

    public function test_efectivo_devolucion_solo_en_la_caja_de_la_estacion_no_en_admon_de_la_misma_cajera(): void
    {
        if (! Schema::hasColumn('ventas_documentos', 'usuario')) {
            Schema::table('ventas_documentos', fn (Blueprint $t) => $t->string('usuario')->nullable());
        }
        if (! Schema::hasColumn('ventas_documentos', 'estacion')) {
            Schema::table('ventas_documentos', fn (Blueprint $t) => $t->string('estacion')->nullable());
        }
        (require database_path('migrations/2026_11_07_120000_reportes_suite_ventas_pagos.php'))->up();

        $tasa = 919.82;
        $caja01 = CuadreCaja::create([
            'sede' => 'DORAL', 'fecha_cierre' => '2026-11-21', 'codigo_caja' => 'CJA01', 'descripcion_caja' => 'CAJA 01',
            'usuario' => '28369458', 'usuario_nombre' => 'ALEJANDRA PAOLA SALAS DIAZ', 'factor_cambio' => $tasa,
        ]);
        $admon = CuadreCaja::create([
            'sede' => 'DORAL', 'fecha_cierre' => '2026-11-21', 'codigo_caja' => 'CJAADMON', 'descripcion_caja' => 'CAJA ADMON',
            'usuario' => '28369458', 'usuario_nombre' => 'ALEJANDRA PAOLA SALAS DIAZ', 'factor_cambio' => $tasa,
        ]);
        CuadreCajaPago::create([
            'cuadre_caja_id' => $caja01->id, 'codigo_metodo' => 'NDC', 'forma_pago' => 'NOTA DE CRÉDITO',
            'en_dolares' => false, 'ingresos' => 109072.26, 'ingresos_usd' => 118.58,
        ]);
        CuadreCajaPago::create([
            'cuadre_caja_id' => $admon->id, 'codigo_metodo' => 'TRF', 'forma_pago' => 'TRANSF. $',
            'en_dolares' => true, 'ingresos' => 5, 'ingresos_usd' => 5,
        ]);

        // Venta en CAJA 01 que amarra la estación DESKTOP-O0DM8BV → CJA01.
        \Illuminate\Support\Facades\DB::table('ventas_documentos')->insert([
            'sede' => 'DORAL', 'tipo_documento' => 'FAC', 'numero_documento' => '156800', 'fecha' => '2026-11-21',
            'estado' => 'registrado', 'total_neto_bs' => 100, 'total_neto_usd' => 0.11, 'usuario' => '28369458',
            'estacion' => 'DESKTOP-O0DM8BV', 'created_at' => now(), 'updated_at' => now(),
        ]);
        \Illuminate\Support\Facades\DB::table('ventas_pagos')->insert([
            'sede' => 'DORAL', 'id_movimiento' => 900001, 'numero_documento' => '156800', 'fecha' => '2026-11-21',
            'codigo_caja' => 'CJA01', 'codigo_metodo' => 'TRFBS', 'forma_pago' => 'TRANSFERENCIA BS',
            'monto_bs' => 100, 'monto_usd' => 0.11, 'created_at' => now(), 'updated_at' => now(),
        ]);
        \Illuminate\Support\Facades\DB::table('ventas_documentos')->insert([
            'sede' => 'DORAL', 'tipo_documento' => 'DEV', 'numero_documento' => '1725', 'fecha' => '2026-11-21',
            'estado' => 'registrado', 'total_neto_bs' => 109079.15, 'total_neto_usd' => 119.34, 'usuario' => '28369458',
            'estacion' => 'DESKTOP-O0DM8BV', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $svc = app(CuadreCajaService::class);
        $lineas01 = collect($svc->lineas($caja01->load(['pagos', 'conteos', 'lotes'])))->keyBy('clave');
        $lineasAdmon = collect($svc->lineas($admon->load(['pagos', 'conteos', 'lotes'])))->keyBy('clave');

        // CAJA 01: DEV − NDC ≈ 6,89 Bs (efectivo devuelto real).
        $this->assertSame('devolucion', $lineas01['NDC1|']['regla']);
        $this->assertEqualsWithDelta(6.89, $lineas01['NDC1|']['suite'], 0.01);
        // CAJA ADMON: no debe heredar el DEV de la otra caja (~$118).
        $this->assertEqualsWithDelta(0.0, $lineasAdmon['NDC1|']['suite'], 0.01);
    }

    public function test_devolucion_con_estacion_caja_03_va_a_esa_caja_y_no_a_admon(): void
    {
        if (! Schema::hasColumn('ventas_documentos', 'usuario')) {
            Schema::table('ventas_documentos', fn (Blueprint $t) => $t->string('usuario')->nullable());
        }
        if (! Schema::hasColumn('ventas_documentos', 'estacion')) {
            Schema::table('ventas_documentos', fn (Blueprint $t) => $t->string('estacion')->nullable());
        }

        $tasa = 932.09;
        $caja03 = CuadreCaja::create([
            'sede' => 'CENTRO', 'fecha_cierre' => '2026-12-02', 'codigo_caja' => 'CJA03', 'descripcion_caja' => 'CAJA 03',
            'usuario' => 'V19648944', 'usuario_nombre' => 'CARLOS JAVIER GOMEZ JIMENEZ', 'factor_cambio' => $tasa,
            'estado_tesoreria' => 'cerrado',
        ]);
        $admon = CuadreCaja::create([
            'sede' => 'CENTRO', 'fecha_cierre' => '2026-12-02', 'codigo_caja' => 'CJA06', 'descripcion_caja' => 'CAJA ADMON',
            'usuario' => 'V19648944', 'usuario_nombre' => 'CARLOS JAVIER GOMEZ JIMENEZ', 'factor_cambio' => $tasa,
        ]);
        CuadreCajaPago::create([
            'cuadre_caja_id' => $caja03->id, 'codigo_metodo' => '02', 'forma_pago' => 'EFECTIVO $',
            'en_dolares' => true, 'ingresos' => 100, 'ingresos_usd' => 100,
        ]);

        \Illuminate\Support\Facades\DB::table('ventas_documentos')->insert([
            'sede' => 'CENTRO', 'tipo_documento' => 'DEV', 'numero_documento' => '99901', 'fecha' => '2026-12-02',
            'estado' => 'registrado', 'total_neto_bs' => 18641.8, 'total_neto_usd' => 20, 'usuario' => 'V19648944',
            'estacion' => 'caja-03', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $svc = app(CuadreCajaService::class);
        $lineas03 = collect($svc->lineas($caja03->load(['pagos', 'conteos', 'lotes'])))->keyBy('clave');
        $lineasAdmon = collect($svc->lineas($admon->load(['pagos', 'conteos', 'lotes'])))->keyBy('clave');

        $this->assertSame('devolucion', $lineas03['NDC1|']['regla']);
        $this->assertEqualsWithDelta(18641.8, $lineas03['NDC1|']['suite'], 0.01);
        $this->assertEqualsWithDelta(20.0, $lineas03['NDC1|']['suite_usd'], 0.01);
        $this->assertEqualsWithDelta(0.0, $lineasAdmon['NDC1|']['suite'], 0.01);
    }

    public function test_sin_mapeo_de_estacion_la_devolucion_va_a_la_caja_principal_no_a_admon(): void
    {
        if (! Schema::hasColumn('ventas_documentos', 'usuario')) {
            Schema::table('ventas_documentos', fn (Blueprint $t) => $t->string('usuario')->nullable());
        }
        if (! Schema::hasColumn('ventas_documentos', 'estacion')) {
            Schema::table('ventas_documentos', fn (Blueprint $t) => $t->string('estacion')->nullable());
        }

        $caja01 = CuadreCaja::create([
            'sede' => 'CENTRO', 'fecha_cierre' => '2026-12-03', 'codigo_caja' => 'CJA01', 'descripcion_caja' => 'CAJA 01',
            'usuario' => 'V19648944', 'usuario_nombre' => 'CARLOS', 'factor_cambio' => 900,
        ]);
        $admon = CuadreCaja::create([
            'sede' => 'CENTRO', 'fecha_cierre' => '2026-12-03', 'codigo_caja' => 'CJA06', 'descripcion_caja' => 'CAJA ADMON',
            'usuario' => 'V19648944', 'usuario_nombre' => 'CARLOS', 'factor_cambio' => 900,
        ]);
        \Illuminate\Support\Facades\DB::table('ventas_documentos')->insert([
            'sede' => 'CENTRO', 'tipo_documento' => 'DEV', 'numero_documento' => '99902', 'fecha' => '2026-12-03',
            'estado' => 'registrado', 'total_neto_bs' => 45000, 'total_neto_usd' => 50, 'usuario' => 'V19648944',
            'estacion' => 'DESKTOP-XYZ', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $svc = app(CuadreCajaService::class);
        $lineas01 = collect($svc->lineas($caja01->load(['pagos', 'conteos', 'lotes'])))->keyBy('clave');
        $lineasAdmon = collect($svc->lineas($admon->load(['pagos', 'conteos', 'lotes'])))->keyBy('clave');

        $this->assertEqualsWithDelta(45000.0, $lineas01['NDC1|']['suite'], 0.01);
        $this->assertEqualsWithDelta(0.0, $lineasAdmon['NDC1|']['suite'], 0.01);
    }

    public function test_lo_contado_antes_punto_por_punto_se_junta_en_una_linea_y_al_reprocesar_no_se_duplica(): void
    {
        $tesoreria = $this->usuario('tesoreria');
        foreach (['BAN02' => 500000, 'BNC02' => 231536.94] as $cuenta => $monto) {
            \App\Models\CuadreCajaConteo::create(['cuadre_caja_id' => $this->cierre->id, 'codigo_metodo' => 'TDD', 'codigo_cuenta' => $cuenta,
                'forma_pago' => 'TARJ. DÉBITO', 'cuenta' => config('cuadre_caja.formas_cuadre.DORAL')['TDD|'.$cuenta][1],
                'en_dolares' => false, 'monto' => $monto, 'user_id' => $tesoreria->id]);
        }
        $ingreso = TesoreriaIngreso::create(['tipo' => 'punto_venta', 'banco' => 'BNC', 'titular' => 'DORAL', 'fecha' => '2026-10-30', 'monto' => 231536.94, 'lote_referencia' => '55']);
        CuadreCajaLote::create(['cuadre_caja_id' => $this->cierre->id, 'codigo_metodo' => 'TDD', 'codigo_cuenta' => 'BNC02', 'banco' => 'BNC',
            'titular' => 'DORAL', 'lote' => '55', 'monto' => 231536.94, 'tesoreria_ingreso_id' => $ingreso->id, 'user_id' => $tesoreria->id]);

        $pos = collect(app(CuadreCajaService::class)->lineas($this->cierre->fresh()->load(['pagos', 'conteos', 'lotes'])))->keyBy('clave')['TDD|PUNTOS'];
        $this->assertSame(731536.94, round((float) $pos['tesoreria'], 2));
        $this->assertSame(['55'], array_column($pos['lotes'], 'lote'));

        $this->actingAs($tesoreria)->post(route('cuadre_caja.conciliar', $this->cierre), [
            'accion' => 'procesar', 'montos' => ['02|' => '815'],
            'lotes' => ['TDD|PUNTOS' => [['banco' => 'BNC', 'titular' => 'DORAL', 'lote' => '55', 'monto' => '231536.94'], ['banco' => 'BANESCO', 'lote' => '9', 'monto' => '500000']]],
            'observacion' => 'ok',
        ])->assertSessionHasNoErrors()->assertSessionMissing('error');

        $this->assertSame(['PUNTOS'], \App\Models\CuadreCajaConteo::query()->where('codigo_metodo', 'TDD')->pluck('codigo_cuenta')->all());
        $this->assertSame(731536.94, (float) \App\Models\CuadreCajaConteo::query()->where('codigo_metodo', 'TDD')->value('monto'));
        $this->assertSame(2, CuadreCajaLote::query()->count());
        $this->assertSame(['PUNTOS'], CuadreCajaLote::query()->distinct()->pluck('codigo_cuenta')->all());
        $this->assertSame(2, TesoreriaIngreso::query()->count());
    }

    public function test_un_lote_sin_numero_o_repetido_no_se_guarda(): void
    {
        $tesoreria = $this->usuario('tesoreria');
        foreach ([
            [['lote' => '', 'monto' => '10']],
            [['lote' => '5', 'monto' => '10'], ['lote' => '5', 'monto' => '20']],
        ] as $lotes) {
            $this->actingAs($tesoreria)->post(route('cuadre_caja.conciliar', $this->cierre), [
                'accion' => 'procesar', 'montos' => ['02|' => '815'], 'lotes' => ['TDD|PUNTOS' => $lotes], 'observacion' => 'ok',
            ])->assertSessionHas('error');
        }

        $this->assertTrue($this->cierre->fresh()->pendiente());
        $this->assertSame(0, TesoreriaIngreso::query()->count());
    }

    public function test_las_tarjetas_son_punto_de_venta_aunque_la_cuenta_no_diga_pv(): void
    {
        $s = app(CuadreCajaService::class);

        $this->assertTrue($s->esPuntoDeVenta('TDD', 'TARJ. DÉBITO', 'BANESCO P.V. JRZ'));
        $this->assertTrue($s->esPuntoDeVenta('TDD', 'TARJ. DÉBITO', 'BNC P.V. JRZ'));
        $this->assertFalse($s->esPuntoDeVenta('TRFBS', 'TRANSFERENCIA BS', 'BANESCO P.V. JRZ'));
        $this->assertTrue($s->esPuntoDeVenta('TDD', 'TARJ. DÉBITO', 'BANESCO INV. DORAL (4025)'));
        $this->assertFalse($s->esPuntoDeVenta('TRFBS', 'TRANSFERENCIA BS', 'BANESCO INV. DORAL (4025)'));
        // Suite a veces manda TDD en cuentas sin «P.V.» (p. ej. 3470): igual van a lotes.
        $this->assertTrue($s->esPuntoDeVenta('TDD', 'TARJ. DÉBITO', 'BANESCO DORAL'));
        $this->assertTrue($s->esPuntoDeVenta('TDD', 'TARJ. DÉBITO', 'BANESCO GRUPO JRZ-TECH (3470)'));
        $this->assertSame(['BNC', 'JRZ'], $s->bancoTitularPuntoVenta('BNC P.V. JRZ', 'DORAL'));
        $this->assertSame(['BANESCO', 'DORAL'], $s->bancoTitularPuntoVenta('BANESCO P.V. DORAL', 'JRZ'));
    }

    public function test_tdd_sin_pv_en_el_nombre_se_agrupa_con_los_lotes(): void
    {
        CuadreCajaPago::create([
            'cuadre_caja_id' => $this->cierre->id,
            'codigo_metodo' => 'TDD',
            'forma_pago' => 'TARJ. DÉBITO',
            'codigo_cuenta' => '3470',
            'cuenta' => 'BANESCO GRUPO JRZ-TECH (3470)',
            'en_dolares' => false,
            'ingresos' => 213496.89,
            'ingresos_usd' => 228.51,
        ]);

        $lineas = collect(app(CuadreCajaService::class)->lineas($this->cierre->fresh()->load(['pagos', 'conteos', 'lotes'])))
            ->keyBy('clave');

        $this->assertTrue($lineas->has('TDD|PUNTOS'));
        $this->assertFalse($lineas->has('TDD|3470'));
        $this->assertTrue($lineas['TDD|PUNTOS']['punto_venta']);
        $this->assertTrue($lineas['TDD|PUNTOS']['agrupada'] ?? false);
        $this->assertEqualsWithDelta(213496.89 + 731536.94, $lineas['TDD|PUNTOS']['suite'], 0.02);
    }

    /** @return list<array{lote: string, monto: string}> */
    public function test_muestra_las_formas_de_pago_de_la_pantalla_de_suite_aunque_esten_en_cero(): void
    {
        $otro = CuadreCaja::query()->where('codigo_caja', 'CJA01')->firstOrFail();
        CuadreCajaPago::create([
            'cuadre_caja_id' => $otro->id, 'codigo_metodo' => '03', 'forma_pago' => 'NOMINA',
            'en_dolares' => true, 'ingresos' => 10, 'ingresos_usd' => 10,
        ]);

        $lineas = collect(app(CuadreCajaService::class)->lineas($this->cierre->load(['pagos', 'conteos', 'lotes'])))->keyBy('clave');

        // Los puntos de venta (Banesco, BNC, Inv. Doral…) van en una sola línea TARJ. DÉBITO.
        $s = app(CuadreCajaService::class);
        $sinPuntos = array_values(array_filter(array_keys(config('cuadre_caja.formas_cuadre.DORAL')), function ($clave) use ($s) {
            [$forma, $cuenta, $usd] = config('cuadre_caja.formas_cuadre.DORAL')[$clave];

            return $usd || ! $s->esPuntoDeVenta(explode('|', $clave)[0], $forma, $cuenta);
        }));
        $esperadas = [];
        $pusoTrf = false;
        $pusoPm = false;
        foreach ($sinPuntos as $clave) {
            if (! str_starts_with($clave, 'TRFBS|')) {
                $esperadas[] = $clave;
                continue;
            }
            [, $cuenta] = config('cuadre_caja.formas_cuadre.DORAL')[$clave];
            if ($s->esPagoMovil($cuenta, explode('|', $clave)[1])) {
                if (! $pusoPm) {
                    $esperadas[] = 'TRFBS|'.CuadreCajaService::CUENTA_PAGO_MOVIL;
                    $pusoPm = true;
                }
                continue;
            }
            if (! $pusoTrf) {
                $esperadas[] = 'TRFBS|'.CuadreCajaService::CUENTA_TRANSF_BS;
                $pusoTrf = true;
            }
        }
        $this->assertSame($esperadas, $lineas->keys()->reject(fn ($k) => $k === 'TDD|PUNTOS')->values()->all());
        $this->assertSame(815.0, $lineas['02|']['suite']);
        $this->assertSame(0.0, $lineas['TRF|BINANCE']['suite']);
        $this->assertTrue($lineas['TDD|PUNTOS']['punto_venta']);
        $this->assertSame('TARJ. DÉBITO', $lineas['TDD|PUNTOS']['forma_pago']);
        $this->assertFalse($lineas->has('TDD|BNC02'));
        $this->assertFalse($lineas->has('TDD|4025'));
        $this->assertFalse($lineas['TRFBS|'.CuadreCajaService::CUENTA_TRANSF_BS]['punto_venta']);
        $this->assertFalse($lineas->has('TRFBS|4025'));
        $this->assertSame(['NDC|', 'NDC1|', 'IGTF|'], $lineas->keys()->slice(-3)->values()->all());
        $this->assertSame('EFECTIVO DEVOLUCION', $lineas['NDC1|']['forma_pago']);
        $this->assertSame('KRECE', $lineas['05|']['forma_pago']);
        $this->assertFalse($lineas->contains(fn ($l) => mb_strtoupper((string) ($l['forma_pago'] ?? ''), 'UTF-8') === 'FLEXPLAY'));
        // Orden obligatorio de bloques (métodos), independiente de montos.
        $metodos = $lineas->pluck('codigo_metodo')->unique()->values()->all();
        $this->assertSame(
            ['01', '02', 'TDD', 'TRFBS', 'TRF', '10', '11', 'CASHEA', '1212', '05', 'GIFTCARD', 'NDC', 'NDC1', 'IGTF'],
            $metodos
        );
        $this->assertSame('01|', $lineas->keys()->first());
        $this->assertSame('02|', $lineas->keys()->values()[1]);
        $this->assertSame('TDD|PUNTOS', $lineas->keys()->values()[2]);
        $this->assertFalse($lineas->has('03|'));
        $this->assertSame('BANESCO', app(CuadreCajaService::class)->bancoTitularPuntoVenta('BANESCO INV. DORAL (4025)', 'DORAL')[0]);

        $this->actingAs($this->usuario('tesoreria'))
            ->get(route('cuadre_caja.show', $this->cierre))
            ->assertOk()
            ->assertSee('TRANSF. $')
            ->assertSee('BINANCE')
            ->assertSee('KRECE')
            ->assertDontSee('FLEXPLAY');
    }

    public function test_krece_y_flexplay_salen_en_una_sola_linea(): void
    {
        $caja = CuadreCaja::create([
            'sede' => 'CENTRO', 'fecha_cierre' => '2026-12-09', 'codigo_caja' => 'CJA01', 'descripcion_caja' => 'CAJA 01',
            'usuario' => '333', 'usuario_nombre' => 'CAJERA', 'factor_cambio' => 100,
        ]);
        CuadreCajaPago::create([
            'cuadre_caja_id' => $caja->id, 'codigo_metodo' => '05', 'forma_pago' => 'FLEXPLAY',
            'en_dolares' => false, 'ingresos' => 2000, 'ingresos_usd' => 20,
        ]);
        CuadreCajaPago::create([
            'cuadre_caja_id' => $caja->id, 'codigo_metodo' => '04', 'forma_pago' => 'KRECE',
            'en_dolares' => false, 'ingresos' => 3000, 'ingresos_usd' => 30,
        ]);
        CuadreCajaPago::create([
            'cuadre_caja_id' => $caja->id, 'codigo_metodo' => '1212', 'forma_pago' => 'FLEXPAY',
            'en_dolares' => true, 'ingresos' => 15, 'ingresos_usd' => 15,
        ]);

        $lineas = collect(app(CuadreCajaService::class)->lineas($caja->load(['pagos', 'conteos', 'lotes'])))->keyBy('clave');
        $this->assertSame('KRECE', $lineas['05|']['forma_pago']);
        $this->assertFalse($lineas->has('04|'));
        $this->assertEqualsWithDelta(5000.0, $lineas['05|']['suite'], 0.01);
        $this->assertEqualsWithDelta(50.0, $lineas['05|']['suite_usd'], 0.01);
        $this->assertSame('FLEXPAY', $lineas['1212|']['forma_pago']);
        $this->assertEqualsWithDelta(15.0, $lineas['1212|']['suite'], 0.01);
    }

    public function test_orden_obligatorio_tambien_en_sede_sin_catalogo_propio(): void
    {
        $jrz = CuadreCaja::create([
            'sede' => 'JRZ', 'id_cierre' => 60001, 'fecha_cierre' => '2026-10-30', 'codigo_caja' => 'CJA10',
            'descripcion_caja' => 'CAJA JRZ', 'usuario' => '111', 'usuario_nombre' => 'CAJERA JRZ',
            'estado' => 2, 'factor_cambio' => 889.26,
        ]);
        CuadreCajaPago::create([
            'cuadre_caja_id' => $jrz->id, 'codigo_metodo' => '02', 'forma_pago' => 'EFECTIVO $',
            'en_dolares' => true, 'ingresos' => 10, 'ingresos_usd' => 10,
        ]);
        CuadreCajaPago::create([
            'cuadre_caja_id' => $jrz->id, 'codigo_metodo' => 'CASHEA', 'forma_pago' => 'CASHEA',
            'en_dolares' => true, 'ingresos' => 5, 'ingresos_usd' => 5,
        ]);
        CuadreCajaPago::create([
            'cuadre_caja_id' => $jrz->id, 'codigo_metodo' => 'TRFBS', 'forma_pago' => 'TRANSFERENCIA BS',
            'codigo_cuenta' => 'EXTRA99', 'cuenta' => 'CUENTA EXTRA JRZ', 'en_dolares' => false,
            'ingresos' => 100, 'ingresos_usd' => 0.11,
        ]);

        $lineas = collect(app(CuadreCajaService::class)->lineas($jrz->load(['pagos', 'conteos', 'lotes'])));
        $metodos = $lineas->pluck('codigo_metodo')->unique()->values()->all();

        $this->assertSame('01', $metodos[0]);
        $this->assertSame('02', $metodos[1]);
        $this->assertSame('TDD', $metodos[2]);
        $this->assertSame('TRFBS', $metodos[3]);
        $this->assertContains('CASHEA', $metodos);
        $this->assertLessThan(
            array_search('CASHEA', $metodos, true),
            array_search('TRFBS', $metodos, true)
        );
        $this->assertSame(['NDC', 'NDC1', 'IGTF'], array_slice($metodos, -3));
        $clavesTrfbs = $lineas->where('codigo_metodo', 'TRFBS')->pluck('clave')->values()->all();
        $this->assertContains('TRFBS|'.CuadreCajaService::CUENTA_TRANSF_BS, $clavesTrfbs);
        $this->assertFalse($lineas->contains(fn ($l) => ($l['clave'] ?? '') === 'TRFBS|EXTRA99'));
        $this->assertEqualsWithDelta(100.0, $lineas->firstWhere('clave', 'TRFBS|'.CuadreCajaService::CUENTA_TRANSF_BS)['suite'], 0.01);
    }

    public function test_transferencias_bs_se_unen_y_el_pago_movil_va_aparte(): void
    {
        $caja = CuadreCaja::create([
            'sede' => 'JRZ', 'fecha_cierre' => '2026-12-20', 'codigo_caja' => 'CJA01', 'descripcion_caja' => 'CAJA 01',
            'usuario' => '222', 'usuario_nombre' => 'CAJERA', 'factor_cambio' => 100,
        ]);
        foreach ([
            ['3470', 'BANESCO GRUPO JRZ-TECH (3470)', 50000, 500],
            ['BAN01', 'BANESCO P.V. JRZ', 20000, 200],
            ['BAN03', 'PAGO MOVIL JRZ', 8000, 80],
            ['TESOROPM', 'TESORO (PAGO MÓVIL)', 2000, 20],
        ] as [$cuenta, $nombre, $bs, $usd]) {
            CuadreCajaPago::create([
                'cuadre_caja_id' => $caja->id, 'codigo_metodo' => 'TRFBS', 'forma_pago' => 'TRANSFERENCIA BS',
                'codigo_cuenta' => $cuenta, 'cuenta' => $nombre, 'en_dolares' => false,
                'ingresos' => $bs, 'ingresos_usd' => $usd,
            ]);
        }
        \App\Models\CuadreCajaConteo::create([
            'cuadre_caja_id' => $caja->id, 'codigo_metodo' => 'TRFBS', 'forma_pago' => 'TRANSFERENCIA BS',
            'codigo_cuenta' => '3470', 'cuenta' => 'BANESCO GRUPO JRZ-TECH (3470)', 'en_dolares' => false, 'monto' => 48000,
        ]);
        \App\Models\CuadreCajaConteo::create([
            'cuadre_caja_id' => $caja->id, 'codigo_metodo' => 'TRFBS', 'forma_pago' => 'TRANSFERENCIA BS',
            'codigo_cuenta' => 'BAN01', 'cuenta' => 'BANESCO P.V. JRZ', 'en_dolares' => false, 'monto' => 20000,
        ]);
        \App\Models\CuadreCajaConteo::create([
            'cuadre_caja_id' => $caja->id, 'codigo_metodo' => 'TRFBS', 'forma_pago' => 'TRANSFERENCIA BS',
            'codigo_cuenta' => 'BAN03', 'cuenta' => 'PAGO MOVIL JRZ', 'en_dolares' => false, 'monto' => 8000,
        ]);

        $lineas = collect(app(CuadreCajaService::class)->lineas($caja->load(['pagos', 'conteos', 'lotes'])))->keyBy('clave');
        $trf = $lineas['TRFBS|'.CuadreCajaService::CUENTA_TRANSF_BS];
        $pm = $lineas['TRFBS|'.CuadreCajaService::CUENTA_PAGO_MOVIL];

        $this->assertFalse($lineas->has('TRFBS|3470'));
        $this->assertFalse($lineas->has('TRFBS|BAN03'));
        $this->assertSame('Todas las transferencias BS', $trf['cuenta']);
        $this->assertSame('Todos los pagos móviles', $pm['cuenta']);
        $this->assertEqualsWithDelta(70000.0, $trf['suite'], 0.01);
        $this->assertEqualsWithDelta(10000.0, $pm['suite'], 0.01);
        $this->assertEqualsWithDelta(68000.0, $trf['tesoreria'], 0.01);
        $this->assertEqualsWithDelta(8000.0, $pm['tesoreria'], 0.01);

        $this->actingAs($this->usuario('tesoreria'))
            ->get(route('cuadre_caja.show', $caja))
            ->assertOk()
            ->assertSee('Todas las transferencias BS')
            ->assertSee('Todos los pagos móviles')
            ->assertDontSee('BANESCO GRUPO JRZ-TECH (3470)')
            ->assertDontSee('PAGO MOVIL JRZ');
    }

    public function test_caja_cobranza_no_aparece_en_el_arqueo_ni_en_el_dashboard(): void
    {
        $cobranza = CuadreCaja::create([
            'sede' => 'DORAL', 'fecha_cierre' => '2026-10-30', 'codigo_caja' => 'CJA06',
            'descripcion_caja' => 'CAJA COBRANZA', 'usuario' => '999', 'usuario_nombre' => 'COBRANZA',
            'factor_cambio' => 889.26,
        ]);
        CuadreCajaPago::create([
            'cuadre_caja_id' => $cobranza->id, 'codigo_metodo' => '02', 'forma_pago' => 'EFECTIVO $',
            'en_dolares' => true, 'ingresos' => 500, 'ingresos_usd' => 500,
        ]);

        $svc = app(CuadreCajaService::class);
        $this->assertTrue($svc->esCajaOculta($cobranza));

        $lista = $svc->consolidado(\Carbon\Carbon::parse('2026-10-30'), \Carbon\Carbon::parse('2026-10-30'), 'DORAL');
        $ids = collect($lista['filas'])->map(fn ($f) => (int) $f['cierre']->id)->all();
        $this->assertNotContains($cobranza->id, $ids);
        $this->assertContains($this->cierre->id, $ids);

        $matriz = $svc->matrizDashboard(\Carbon\Carbon::parse('2026-10-30'), \Carbon\Carbon::parse('2026-10-30'), 'DORAL');
        $columnas = collect($matriz['columnas'])->pluck('etiqueta')->map(fn ($e) => mb_strtoupper((string) $e, 'UTF-8'))->all();
        $this->assertNotContains('CAJA COBRANZA', $columnas);

        $this->actingAs($this->usuario('tesoreria'))
            ->get(route('cuadre_caja.index', ['desde' => '2026-10-30', 'hasta' => '2026-10-30', 'sede' => 'DORAL']))
            ->assertOk()
            ->assertDontSee('CAJA COBRANZA');
    }

    public function test_caja_cobranza_no_roba_devoluciones_de_la_caja_visible(): void
    {
        if (! Schema::hasColumn('ventas_documentos', 'usuario')) {
            Schema::table('ventas_documentos', fn (Blueprint $t) => $t->string('usuario')->nullable());
        }
        if (! Schema::hasColumn('ventas_documentos', 'estacion')) {
            Schema::table('ventas_documentos', fn (Blueprint $t) => $t->string('estacion')->nullable());
        }

        $caja01 = CuadreCaja::create([
            'sede' => 'CENTRO', 'fecha_cierre' => '2026-12-04', 'codigo_caja' => 'CJA01', 'descripcion_caja' => 'CAJA 01',
            'usuario' => 'V19648944', 'usuario_nombre' => 'CARLOS', 'factor_cambio' => 900,
        ]);
        CuadreCaja::create([
            'sede' => 'CENTRO', 'fecha_cierre' => '2026-12-04', 'codigo_caja' => 'CJA99', 'descripcion_caja' => 'CAJA COBRANZA',
            'usuario' => 'V19648944', 'usuario_nombre' => 'CARLOS', 'factor_cambio' => 900,
        ]);
        \Illuminate\Support\Facades\DB::table('ventas_documentos')->insert([
            'sede' => 'CENTRO', 'tipo_documento' => 'DEV', 'numero_documento' => '99903', 'fecha' => '2026-12-04',
            'estado' => 'registrado', 'total_neto_bs' => 12000, 'total_neto_usd' => 12, 'usuario' => 'v19648944',
            'estacion' => 'DESKTOP-ABC', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $svc = app(CuadreCajaService::class);
        $lineas01 = collect($svc->lineas($caja01->load(['pagos', 'conteos', 'lotes'])))->keyBy('clave');
        $this->assertEqualsWithDelta(12000.0, $lineas01['NDC1|']['suite'], 0.01);
    }

    public function test_consolidado_incluye_cuentas_de_nunes_aunque_el_catalogo_fijo_sea_solo_doral(): void
    {
        $nunes = CuadreCaja::create([
            'sede' => 'NUNES', 'id_cierre' => 88001, 'fecha_cierre' => '2026-11-21', 'codigo_caja' => 'CJA01',
            'descripcion_caja' => 'CAJA NUNES', 'usuario' => '100', 'usuario_nombre' => 'CAJERA NUNES',
            'estado' => 2, 'factor_cambio' => 800, 'estado_tesoreria' => 'procesado',
        ]);
        // Cuenta propia de Nunes: no está en formas_cuadre.DORAL (solo hay cuentas Doral/JRZ).
        CuadreCajaPago::create([
            'cuadre_caja_id' => $nunes->id, 'codigo_metodo' => 'TDD', 'forma_pago' => 'TARJ. DÉBITO',
            'codigo_cuenta' => 'NUNES01', 'cuenta' => 'BANESCO P.V. NUNES', 'en_dolares' => false,
            'ingresos' => 120000, 'ingresos_usd' => 150,
        ]);
        CuadreCajaPago::create([
            'cuadre_caja_id' => $nunes->id, 'codigo_metodo' => 'CASHEA', 'forma_pago' => 'CASHEA',
            'codigo_cuenta' => '', 'cuenta' => null, 'en_dolares' => true,
            'ingresos' => 114.33, 'ingresos_usd' => 114.33,
        ]);
        CuadreCajaPago::create([
            'cuadre_caja_id' => $nunes->id, 'codigo_metodo' => 'TRF', 'forma_pago' => 'TRANSF. $',
            'codigo_cuenta' => 'ZELLE', 'cuenta' => 'ZELLE', 'en_dolares' => true,
            'ingresos' => 50.05, 'ingresos_usd' => 50.05,
        ]);
        CuadreCajaPago::create([
            'cuadre_caja_id' => $nunes->id, 'codigo_metodo' => 'TRF', 'forma_pago' => 'TRANSF. $',
            'codigo_cuenta' => 'CHASE', 'cuenta' => 'CHASE BANK', 'en_dolares' => true,
            'ingresos' => 96.43, 'ingresos_usd' => 96.43,
        ]);

        $svc = app(CuadreCajaService::class);

        // Filtrado por Nunes: mismas filas base que Doral + cuentas propias (no solo 4–5 formas).
        $formasNunes = collect($svc->formasDelCuadre('NUNES'));
        $this->assertTrue($formasNunes->contains(fn ($f) => $f['clave'] === 'CASHEA|'));
        $this->assertTrue($formasNunes->contains(fn ($f) => $f['clave'] === '02|'));
        $this->assertTrue($formasNunes->contains(fn ($f) => $f['clave'] === 'TRF|BINANCE'));
        $this->assertTrue($formasNunes->contains(fn ($f) => $f['clave'] === 'TRF|CHASE'));
        $this->assertGreaterThan(10, $formasNunes->count());

        $mSede = $svc->matrizDashboard(
            \Carbon\Carbon::parse('2026-11-21'),
            \Carbon\Carbon::parse('2026-11-21'),
            'NUNES'
        );
        $clavesSede = collect($mSede['filas'])->pluck('clave');
        $this->assertTrue($clavesSede->contains('CASHEA|'));
        $this->assertTrue($clavesSede->contains('02|'));
        // Transferencias $ de varias cuentas → una sola fila (como puntos de venta).
        $this->assertTrue($clavesSede->contains('TRF|'.CuadreCajaService::CUENTA_TRANSF_USD));
        $this->assertFalse($clavesSede->contains('TRF|CHASE'));
        $this->assertFalse($clavesSede->contains('TRF|ZELLE'));

        $m = $svc->matrizDashboard(
            \Carbon\Carbon::parse('2026-11-21'),
            \Carbon\Carbon::parse('2026-11-21'),
            null
        );

        $this->assertContains('NUNES', array_column($m['columnas'], 'clave'));
        $nunesPorClave = [];
        foreach ($m['filas'] as $f) {
            $v = (float) ($f['por_columna']['NUNES'] ?? 0);
            if (abs($v) >= 0.01) {
                $nunesPorClave[$f['clave']] = $v;
            }
        }
        // CASHEA; ZELLE+CHASE agrupados; el TDD P.V. Nunes se agrupa en TDD|PUNTOS.
        $claveTrf = 'TRF|'.CuadreCajaService::CUENTA_TRANSF_USD;
        $this->assertEqualsWithDelta(114.33, (float) ($nunesPorClave['CASHEA|'] ?? 0), 0.01);
        $this->assertEqualsWithDelta(146.48, (float) ($nunesPorClave[$claveTrf] ?? 0), 0.01);
        $this->assertEqualsWithDelta(150.0, (float) ($nunesPorClave['TDD|PUNTOS'] ?? 0), 0.01);
        $this->assertEqualsWithDelta(410.81, array_sum($nunesPorClave), 0.01);

        $filaTrf = collect($m['filas'])->firstWhere('clave', $claveTrf);
        $this->assertSame('Todas las transferencias $', $filaTrf['cuenta'] ?? null);

        $porClave = collect($m['filas'])->keyBy('clave');
        $this->assertSame('PUNTO DE VENTA', $porClave['TDD|PUNTOS']['forma'] ?? null);
        $this->assertSame('FLEXPAY', $porClave['1212|']['forma'] ?? null);
        $this->assertSame('KRECE', $porClave['05|']['forma'] ?? null);
        $this->assertSame('DEVOLUCION', $porClave['NDC1|']['forma'] ?? null);
        $this->assertFalse($porClave->has('IGTF|'));
        $this->assertSame('FACTURA A CREDITO', $porClave['FACCRED|']['forma'] ?? null);
        $this->assertTrue(! empty($porClave['FACCRED|']['excluir_de_diferencia']));
        $this->assertSame(0.0, (float) ($porClave['FACCRED|']['tesoreria'] ?? -1));
        $this->assertSame(0.0, (float) ($porClave['FACCRED|']['diferencia'] ?? -1));
    }

    public function test_el_arqueo_junta_debito_y_credito_en_una_sola_linea_de_punto(): void
    {
        CuadreCajaPago::create([
            'cuadre_caja_id' => $this->cierre->id, 'codigo_metodo' => 'TDC', 'forma_pago' => 'TARJ. DE CRÉDITO BS',
            'codigo_cuenta' => 'BAN02', 'cuenta' => 'BANESCO P.V. DORAL', 'en_dolares' => false,
            'ingresos' => 39584, 'ingresos_usd' => 49.48,
        ]);

        $lineas = collect(app(CuadreCajaService::class)->lineas($this->cierre->fresh()->load(['pagos', 'conteos', 'lotes'])))->keyBy('clave');

        $this->assertFalse($lineas->has('TDC|PUNTOS'));
        $this->assertSame([], $lineas->keys()->filter(fn ($k) => str_starts_with((string) $k, 'TDC'))->values()->all());
        $this->assertSame('TARJ. DÉBITO', $lineas['TDD|PUNTOS']['forma_pago']);
        $this->assertEqualsWithDelta(731536.94 + 39584, (float) $lineas['TDD|PUNTOS']['suite'], 0.02);
    }

    public function test_consolidado_junta_debito_y_credito_en_un_solo_punto_de_venta(): void
    {
        $centro = CuadreCaja::create([
            'sede' => 'CENTRO', 'id_cierre' => 88010, 'fecha_cierre' => '2026-12-24', 'codigo_caja' => 'CJA01',
            'descripcion_caja' => 'CAJA CENTRO', 'usuario' => '100', 'usuario_nombre' => 'CAJERA CENTRO',
            'estado' => 2, 'factor_cambio' => 800, 'estado_tesoreria' => 'pendiente',
        ]);
        CuadreCajaPago::create([
            'cuadre_caja_id' => $centro->id, 'codigo_metodo' => 'TDD', 'forma_pago' => 'TARJ. DÉBITO',
            'codigo_cuenta' => 'BAN01', 'cuenta' => 'BANESCO P.V. JRZ', 'en_dolares' => false,
            'ingresos' => 5399824, 'ingresos_usd' => 6749.78,
        ]);
        CuadreCajaPago::create([
            'cuadre_caja_id' => $centro->id, 'codigo_metodo' => 'TDC', 'forma_pago' => 'TARJ. DE CRÉDITO BS',
            'codigo_cuenta' => 'BAN01', 'cuenta' => 'BANESCO P.V. JRZ', 'en_dolares' => false,
            'ingresos' => 39584, 'ingresos_usd' => 49.48,
        ]);

        $m = app(CuadreCajaService::class)->matrizDashboard(
            \Carbon\Carbon::parse('2026-12-24'),
            \Carbon\Carbon::parse('2026-12-24'),
            null
        );
        $puntos = collect($m['filas'])->filter(fn ($f) => ($f['forma'] ?? '') === 'PUNTO DE VENTA');

        $this->assertCount(1, $puntos);
        $fila = $puntos->first();
        $this->assertSame('TDD|PUNTOS', $fila['clave']);
        $this->assertSame('Todos los puntos de venta', $fila['cuenta']);
        $this->assertEqualsWithDelta(6799.26, (float) ($fila['por_columna']['CENTRO'] ?? 0), 0.01);
        $this->assertEqualsWithDelta(6799.26, (float) ($fila['suite'] ?? 0), 0.01);
        $this->assertFalse(collect($m['filas'])->contains(fn ($f) => ($f['clave'] ?? '') === 'TDC|PUNTOS'));
    }

    public function test_cachea_mal_codificado_como_iphone_va_a_cashea_en_consolidado(): void
    {
        $nunes = CuadreCaja::create([
            'sede' => 'NUNES', 'id_cierre' => 88002, 'fecha_cierre' => '2026-12-14', 'codigo_caja' => 'CJA01',
            'descripcion_caja' => 'CAJA NUNES', 'usuario' => '200', 'usuario_nombre' => 'YORGELIS',
            'estado' => 2, 'factor_cambio' => 939.56, 'estado_tesoreria' => 'procesado',
        ]);
        // Suite tipó Cashea como CACHEA con el código 10 (el de IPHONE).
        CuadreCajaPago::create([
            'cuadre_caja_id' => $nunes->id, 'codigo_metodo' => '10', 'forma_pago' => 'CACHEA',
            'codigo_cuenta' => '', 'cuenta' => null, 'en_dolares' => true,
            'ingresos' => 206.86, 'ingresos_usd' => 206.86,
        ]);
        // IPHONE real en otra sede: mismo código 10, forma IPHONE — no debe remapease.
        $doral = CuadreCaja::create([
            'sede' => 'DORAL', 'id_cierre' => 88003, 'fecha_cierre' => '2026-12-14', 'codigo_caja' => 'CJA01',
            'descripcion_caja' => 'CAJA DORAL', 'usuario' => '300', 'usuario_nombre' => 'CAJERA',
            'estado' => 2, 'factor_cambio' => 939.56, 'estado_tesoreria' => 'procesado',
        ]);
        CuadreCajaPago::create([
            'cuadre_caja_id' => $doral->id, 'codigo_metodo' => '10', 'forma_pago' => 'IPHONE',
            'codigo_cuenta' => '', 'cuenta' => null, 'en_dolares' => true,
            'ingresos' => 800, 'ingresos_usd' => 800,
        ]);

        $svc = app(CuadreCajaService::class);
        $lineasNunes = collect($svc->lineas($nunes->load(['pagos', 'conteos', 'lotes'])))->keyBy('clave');
        $this->assertTrue($lineasNunes->has('CASHEA|'));
        $this->assertEqualsWithDelta(206.86, (float) $lineasNunes['CASHEA|']['suite_usd'], 0.01);
        // El catálogo puede dejar la fila 10| vacía; lo importante es que el monto no quede ahí.
        $this->assertEqualsWithDelta(0.0, (float) ($lineasNunes['10|']['suite_usd'] ?? 0), 0.01);

        $m = $svc->matrizDashboard(
            \Carbon\Carbon::parse('2026-12-14'),
            \Carbon\Carbon::parse('2026-12-14'),
            null
        );
        $porClave = collect($m['filas'])->keyBy('clave');
        $this->assertSame('CASHEA', $porClave['CASHEA|']['forma'] ?? null);
        $this->assertEqualsWithDelta(206.86, (float) ($porClave['CASHEA|']['por_columna']['NUNES'] ?? 0), 0.01);
        $this->assertEqualsWithDelta(800.0, (float) ($porClave['10|']['por_columna']['DORAL'] ?? 0), 0.01);
        $this->assertEqualsWithDelta(0.0, (float) ($porClave['10|']['por_columna']['NUNES'] ?? 0), 0.01);
    }

    public function test_factura_a_credito_suma_al_suite_del_dash_sin_mover_tesoreria_ni_diferencia(): void
    {
        \Illuminate\Support\Facades\DB::table('ventas_documentos')->insert([
            'sede' => 'DORAL',
            'tipo_documento' => 'FAC',
            'numero_documento' => 'FAC-CRED-1',
            'fecha' => '2026-10-30',
            'estado' => 'registrado',
            'total_neto_usd' => 50,
            'total_credito_usd' => 12.38,
            'credito' => true,
            'usuario' => '28738920',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $m = app(CuadreCajaService::class)->matrizDashboard(
            \Carbon\Carbon::parse('2026-10-30'),
            \Carbon\Carbon::parse('2026-10-30'),
            'DORAL'
        );

        $fila = collect($m['filas'])->firstWhere('clave', 'FACCRED|');
        $this->assertNotNull($fila);
        $this->assertSame('FACTURA A CREDITO', $fila['forma']);
        $this->assertTrue(! empty($fila['excluir_de_diferencia']));
        $this->assertEqualsWithDelta(12.38, (float) $fila['suite'], 0.01);
        $this->assertSame(0.0, (float) $fila['tesoreria']);
        $this->assertSame(0.0, (float) $fila['diferencia']);

        $suiteSinCredito = collect($m['filas'])
            ->reject(fn ($f) => ($f['clave'] ?? '') === 'FACCRED|')
            ->sum(fn ($f) => (float) $f['suite']);
        $this->assertEqualsWithDelta($suiteSinCredito + 12.38, (float) $m['totales']['suite'], 0.01);
        $this->assertEqualsWithDelta(
            (float) $m['totales']['tesoreria'] - $suiteSinCredito,
            (float) $m['totales']['diferencia'],
            0.01
        );
    }

    public function test_detalle_diferencia_del_dash_muestra_de_que_caja_sale_el_excedente(): void
    {
        $tesoreria = $this->usuario('tesoreria');
        $this->actingAs($tesoreria)
            ->post(route('cuadre_caja.conciliar', $this->cierre), [
                'accion' => 'procesar',
                'montos' => ['02|' => '820', 'TDD|PUNTOS' => ''],
                'observacion' => 'Sobra efectivo',
            ])
            ->assertRedirect();

        $detalle = app(CuadreCajaService::class)->detalleDiferenciaDashboard(
            \Carbon\Carbon::parse('2026-10-30'),
            \Carbon\Carbon::parse('2026-10-30'),
            '02|',
            'DORAL'
        );
        $fila = collect($detalle['filas'])->firstWhere('cuadre_id', $this->cierre->id);
        $this->assertNotNull($fila);
        $this->assertEqualsWithDelta(815.0, (float) $fila['suite'], 0.01);
        $this->assertEqualsWithDelta(820.0, (float) $fila['tesoreria'], 0.01);
        $this->assertEqualsWithDelta(5.0, (float) $fila['diferencia'], 0.01);
        $this->assertEqualsWithDelta(5.0, (float) $detalle['totales']['diferencia'], 0.01);

        $this->getJson(route('tesoreria.dash.diferencia', [
            'desde' => '2026-10-30', 'hasta' => '2026-10-30', 'sede' => 'DORAL', 'clave' => '02|',
        ]))
            ->assertOk()
            ->assertJsonPath('forma', 'EFECTIVO $')
            ->assertJsonFragment(['cuadre_id' => $this->cierre->id, 'diferencia' => 5])
            ->assertJsonPath('totales.diferencia', 5);

        $this->get(route('tesoreria.dash', [
            'desde' => '2026-10-30', 'hasta' => '2026-10-30', 'sede' => 'DORAL',
        ]))
            ->assertOk()
            ->assertSee('td-dif-btn', false)
            ->assertSee('data-clave="02|"', false);
    }

    private function lotesCompletos(): array
    {
        return [['lote' => '101', 'monto' => '500000'], ['lote' => '102', 'monto' => '231536.94']];
    }

    private function pagosDeSuite(CuadreCaja $cierre): void
    {
        CuadreCajaPago::create([
            'cuadre_caja_id' => $cierre->id, 'codigo_metodo' => '02', 'forma_pago' => 'EFECTIVO $',
            'en_dolares' => true, 'ingresos' => 815, 'ingresos_usd' => 815,
        ]);
        CuadreCajaPago::create([
            'cuadre_caja_id' => $cierre->id, 'codigo_metodo' => 'TDD', 'forma_pago' => 'TARJ. DÉBITO', 'codigo_cuenta' => 'BAN02',
            'cuenta' => 'BANESCO P.V. DORAL', 'en_dolares' => false, 'ingresos' => 731536.94, 'ingresos_usd' => 822.6356,
        ]);
    }

    private function usuario(string $rol): User
    {
        return User::create([
            'name' => 'Usuario '.$rol,
            'email' => 'u-'.uniqid().'@test.local',
            'password' => 'password123',
            'role' => $rol,
            'sede' => 'DORAL',
        ]);
    }
}
