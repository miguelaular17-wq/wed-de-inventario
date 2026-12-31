<?php

namespace Tests\Feature\Nomina;

use App\Models\Nomina\NominaCargo;
use App\Models\Nomina\NominaEmpleado;
use App\Models\Nomina\NominaSede;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CreatesNominaSchema;
use Tests\TestCase;
use ZipArchive;

class EmpleadoCrudTest extends TestCase
{
    use CreatesNominaSchema;

    private User $rrhh;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpNominaSchema();

        $this->rrhh = User::create([
            'name' => 'RRHH',
            'email' => 'rrhh-emp@test.local',
            'password' => 'password123',
            'role' => User::ROLE_RRHH,
        ]);
    }

    public function test_crea_empleado_con_sede_cargo_y_supervisor(): void
    {
        $sede = NominaSede::create(['nombre' => 'Centro', 'codigo' => 'CENTRO', 'estado' => 'ACTIVO']);
        $cargoSup = NominaCargo::create(['nombre' => 'Supervisor de sede', 'estado' => 'ACTIVO']);
        $cargoVen = NominaCargo::create(['nombre' => 'Vendedor', 'estado' => 'ACTIVO']);

        $this->actingAs($this->rrhh);

        $this->post(route('nomina.empleados.store'), [
            'cedula' => '19648944',
            'nombre' => 'Carlos Gomez',
            'salario_base' => 900,
            'tipo_salario' => 'QUINCENAL',
            'estado' => 'ACTIVO',
            'sede_id' => $sede->id,
            'cargo_id' => $cargoSup->id,
            'es_supervisor' => 1,
            'fecha_ingreso' => '2024-01-15',
        ])->assertRedirect();

        $supervisor = NominaEmpleado::query()->first();
        $this->assertTrue($supervisor->es_supervisor);
        $this->assertEquals('CENTRO', $supervisor->sede);

        $this->post(route('nomina.empleados.store'), [
            'cedula' => '28501943',
            'nombre' => 'Juan Perez',
            'salario_base' => 800,
            'tipo_salario' => 'QUINCENAL',
            'estado' => 'ACTIVO',
            'sede_id' => $sede->id,
            'cargo_id' => $cargoVen->id,
            'supervisor_id' => $supervisor->id,
            'codigo_vendedor' => 'Juan Perez',
            'modo_comision' => 'VENTAS_PROPIAS',
            'fecha_ingreso' => '2024-02-01',
        ])->assertRedirect();

        $juan = NominaEmpleado::query()->where('supervisor_id', $supervisor->id)->with('jefes')->first();
        $this->assertNotNull($juan);
        $this->assertEquals('Juan Perez', $juan->nombre());
        $this->assertEquals('JUAN PEREZ', $juan->fresh()->codigo_vendedor);
        $this->assertEquals($juan->id, NominaEmpleado::buscarPorVendedor('juan perez')?->id);
        $this->assertTrue($juan->jefes->contains('id', $supervisor->id));

        $this->get(route('nomina.empleados.show', ['empleado' => $juan, 'tab' => 'laboral']))
            ->assertOk()
            ->assertSee('JUAN PEREZ')
            ->assertSee('Carlos Gomez')
            ->assertSee('Códigos de vendedor');

        $this->get(route('nomina.empleados.show', ['empleado' => $juan, 'tab' => 'comisiones']))
            ->assertOk()
            ->assertSee('Comisiones de marca');
    }

    public function test_empleado_puede_tener_dos_supervisores_de_sede(): void
    {
        $sede = NominaSede::create(['nombre' => 'Virtudes', 'codigo' => 'VIRTUDES', 'estado' => 'ACTIVO']);
        $cargoSup = NominaCargo::create(['nombre' => 'Supervisor de sede', 'estado' => 'ACTIVO']);
        $cargoVen = NominaCargo::create(['nombre' => 'Asesor de venta', 'estado' => 'ACTIVO']);
        $this->actingAs($this->rrhh);

        $this->post(route('nomina.empleados.store'), [
            'cedula' => '26598293',
            'nombre' => 'Josmarly Velazquez',
            'salario_base' => 450,
            'tipo_salario' => 'QUINCENAL',
            'estado' => 'ACTIVO',
            'sede_id' => $sede->id,
            'cargo_id' => $cargoSup->id,
        ])->assertRedirect();
        $this->post(route('nomina.empleados.store'), [
            'cedula' => '25402263',
            'nombre' => 'Brandon Sanchez',
            'salario_base' => 250,
            'tipo_salario' => 'QUINCENAL',
            'estado' => 'ACTIVO',
            'sede_id' => $sede->id,
            'cargo_id' => $cargoSup->id,
        ])->assertRedirect();

        $josmarly = NominaEmpleado::query()->whereHas('cliente', fn ($q) => $q->where('cedula', '26598293'))->first();
        $brandon = NominaEmpleado::query()->whereHas('cliente', fn ($q) => $q->where('cedula', '25402263'))->first();
        $this->assertTrue($josmarly->es_supervisor);
        $this->assertTrue($brandon->es_supervisor);

        $this->post(route('nomina.empleados.store'), [
            'cedula' => '31852005',
            'nombre' => 'Juan Pablo Beaujon',
            'salario_base' => 200,
            'tipo_salario' => 'QUINCENAL',
            'estado' => 'ACTIVO',
            'sede_id' => $sede->id,
            'cargo_id' => $cargoVen->id,
        ])->assertRedirect();

        $juan = NominaEmpleado::query()->whereHas('cliente', fn ($q) => $q->where('cedula', '31852005'))->first();
        $this->assertEqualsCanonicalizing([$josmarly->id, $brandon->id], $juan->fresh()->jefes->pluck('id')->all());
        $this->assertEquals($josmarly->id, $juan->supervisor_id);
    }

    public function test_al_marcar_supervisora_de_sede_queda_como_jefa_del_resto(): void
    {
        $sede = NominaSede::create(['nombre' => 'Centro', 'codigo' => 'CENTRO', 'tipo' => 'SEDE', 'estado' => 'ACTIVO']);
        $otra = NominaSede::create(['nombre' => 'Virtudes', 'codigo' => 'VIRTUDES', 'tipo' => 'SEDE', 'estado' => 'ACTIVO']);
        $cargoSup = NominaCargo::create(['nombre' => 'Supervisor de sede', 'estado' => 'ACTIVO']);
        $cargoVen = NominaCargo::create(['nombre' => 'Asesor de venta', 'estado' => 'ACTIVO']);
        $this->actingAs($this->rrhh);

        $this->post(route('nomina.empleados.store'), [
            'cedula' => '27844739',
            'nombre' => 'Ivania Sanchez',
            'salario_base' => 500,
            'tipo_salario' => 'QUINCENAL',
            'estado' => 'ACTIVO',
            'sede_id' => $sede->id,
            'cargo_id' => $cargoVen->id,
        ])->assertRedirect();

        $this->post(route('nomina.empleados.store'), [
            'cedula' => '28501943',
            'nombre' => 'Juan Perez',
            'salario_base' => 200,
            'tipo_salario' => 'QUINCENAL',
            'estado' => 'ACTIVO',
            'sede_id' => $sede->id,
            'cargo_id' => $cargoVen->id,
        ])->assertRedirect();

        $this->post(route('nomina.empleados.store'), [
            'cedula' => '26598293',
            'nombre' => 'Maria Virtudes',
            'salario_base' => 200,
            'tipo_salario' => 'QUINCENAL',
            'estado' => 'ACTIVO',
            'sede_id' => $otra->id,
            'cargo_id' => $cargoVen->id,
        ])->assertRedirect();

        $ivania = NominaEmpleado::query()->whereHas('cliente', fn ($q) => $q->where('cedula', '27844739'))->firstOrFail();
        $juan = NominaEmpleado::query()->whereHas('cliente', fn ($q) => $q->where('cedula', '28501943'))->firstOrFail();
        $maria = NominaEmpleado::query()->whereHas('cliente', fn ($q) => $q->where('cedula', '26598293'))->firstOrFail();

        $this->put(route('nomina.empleados.update', $ivania), [
            'cedula' => '27844739',
            'nombre' => 'Ivania Sanchez',
            'salario_base' => 500,
            'tipo_salario' => 'QUINCENAL',
            'estado' => 'ACTIVO',
            'sede_id' => $sede->id,
            'cargo_id' => $cargoSup->id,
        ])->assertRedirect();

        $this->assertTrue($ivania->fresh()->es_supervisor);
        $this->assertTrue($juan->fresh()->jefes->contains('id', $ivania->id));
        $this->assertEquals($ivania->id, $juan->fresh()->supervisor_id);
        $this->assertFalse($maria->fresh()->jefes->contains('id', $ivania->id));
        $this->assertNull($maria->fresh()->supervisor_id);
    }

    public function test_supervisor_reporta_a_gerente_y_administracion_tambien(): void
    {
        $gerencia = NominaSede::create(['nombre' => 'Gerencia', 'codigo' => 'GERENCIA', 'tipo' => 'AREA', 'estado' => 'ACTIVO']);
        $admin = NominaSede::create(['nombre' => 'Administración', 'codigo' => 'ADMINISTRACION', 'tipo' => 'AREA', 'estado' => 'ACTIVO']);
        $centro = NominaSede::create(['nombre' => 'Centro', 'codigo' => 'CENTRO', 'tipo' => 'SEDE', 'estado' => 'ACTIVO']);
        $cargoGerente = NominaCargo::create(['nombre' => 'Gerente', 'estado' => 'ACTIVO']);
        $cargoSup = NominaCargo::create(['nombre' => 'Supervisor de sede', 'estado' => 'ACTIVO']);
        $cargoAdmin = NominaCargo::create(['nombre' => 'Asistente administrativo', 'estado' => 'ACTIVO']);
        $this->actingAs($this->rrhh);

        $this->post(route('nomina.empleados.store'), [
            'cedula' => '10000001',
            'nombre' => 'Auriles Lugo',
            'salario_base' => 1000,
            'tipo_salario' => 'QUINCENAL',
            'estado' => 'ACTIVO',
            'sede_id' => $gerencia->id,
            'cargo_id' => $cargoGerente->id,
        ])->assertRedirect();

        $this->post(route('nomina.empleados.store'), [
            'cedula' => '10000002',
            'nombre' => 'Carlos Supervisor',
            'salario_base' => 500,
            'tipo_salario' => 'QUINCENAL',
            'estado' => 'ACTIVO',
            'sede_id' => $centro->id,
            'cargo_id' => $cargoSup->id,
        ])->assertRedirect();

        $this->post(route('nomina.empleados.store'), [
            'cedula' => '10000003',
            'nombre' => 'Ana Admin',
            'salario_base' => 300,
            'tipo_salario' => 'QUINCENAL',
            'estado' => 'ACTIVO',
            'sede_id' => $admin->id,
            'cargo_id' => $cargoAdmin->id,
        ])->assertRedirect();

        $gerente = NominaEmpleado::query()->whereHas('cliente', fn ($q) => $q->where('cedula', '10000001'))->firstOrFail();
        $sup = NominaEmpleado::query()->whereHas('cliente', fn ($q) => $q->where('cedula', '10000002'))->firstOrFail();
        $ana = NominaEmpleado::query()->whereHas('cliente', fn ($q) => $q->where('cedula', '10000003'))->firstOrFail();

        $this->assertTrue($sup->es_supervisor);
        $this->assertEquals($gerente->id, $sup->supervisor_id);
        $this->assertEquals($gerente->id, $ana->supervisor_id);
        $this->assertFalse($ana->es_supervisor);
    }

    public function test_empleado_de_piso_hereda_supervisor_de_su_sede_sin_marcarlo(): void
    {
        $sede = NominaSede::create(['nombre' => 'Centro', 'codigo' => 'CENTRO', 'tipo' => 'SEDE', 'estado' => 'ACTIVO']);
        $cargoSup = NominaCargo::create(['nombre' => 'Supervisor de sede', 'estado' => 'ACTIVO']);
        $cargoVen = NominaCargo::create(['nombre' => 'Asesor de venta', 'estado' => 'ACTIVO']);
        $this->actingAs($this->rrhh);

        $this->post(route('nomina.empleados.store'), [
            'cedula' => '19648944',
            'nombre' => 'Carlos Gomez',
            'salario_base' => 900,
            'tipo_salario' => 'QUINCENAL',
            'estado' => 'ACTIVO',
            'sede_id' => $sede->id,
            'cargo_id' => $cargoSup->id,
            'es_supervisor' => 1,
        ])->assertRedirect();

        $supervisor = NominaEmpleado::query()->whereHas('cliente', fn ($q) => $q->where('cedula', '19648944'))->firstOrFail();

        $this->post(route('nomina.empleados.store'), [
            'cedula' => '28501943',
            'nombre' => 'Juan Perez',
            'salario_base' => 200,
            'tipo_salario' => 'QUINCENAL',
            'estado' => 'ACTIVO',
            'sede_id' => $sede->id,
            'cargo_id' => $cargoVen->id,
        ])->assertRedirect();

        $juan = NominaEmpleado::query()->whereHas('cliente', fn ($q) => $q->where('cedula', '28501943'))->firstOrFail();
        $this->assertEquals($supervisor->id, $juan->supervisor_id);
        $this->assertTrue($juan->jefes->contains('id', $supervisor->id));
    }

    public function test_index_carga_personas_desde_clientes(): void
    {
        \App\Models\Cliente::create(['cedula' => '28766068', 'nombre' => 'MIGUEL AULAR']);
        \App\Models\Cliente::create(['cedula' => '17500110', 'nombre' => 'DIANA BUSTILLO']);

        $this->actingAs($this->rrhh);

        $this->get(route('nomina.empleados.index'))
            ->assertOk()
            ->assertSee('MIGUEL AULAR')
            ->assertSee('DIANA BUSTILLO')
            ->assertSee('28766068')
            ->assertDontSee('Adelantos acumulado')
            ->assertDontSee('Total prestado')
            ->assertSee('Ventas quincena');

        $this->assertEquals(2, NominaEmpleado::query()->count());
    }

    public function test_muestra_ventas_por_codigo_de_vendedor(): void
    {
        $this->actingAs($this->rrhh);

        $this->post(route('nomina.empleados.store'), [
            'cedula' => '28369068',
            'nombre' => 'JOSEMAR MAVAREZ',
            'salario_base' => 80,
            'tipo_salario' => 'QUINCENAL',
            'estado' => 'ACTIVO',
            'codigo_vendedor' => 'JOSEMAR',
        ])->assertRedirect();

        $empleado = NominaEmpleado::query()->first();

        \Illuminate\Support\Facades\DB::table('ventas_detalle')->insert([
            'sede' => 'CENTRO',
            'tipo_documento' => 'FAC',
            'numero_documento' => '9901',
            'fecha' => now()->toDateString(),
            'cantidad' => 2,
            'precio_venta' => 40,
            'nombre_producto' => 'SET MICROFONOS INALAM. JBL WIRELESS',
            'cliente' => 'MARIETH BRACHO',
            'vendedor' => 'JOSEMAR',
            'anulado' => false,
        ]);

        $this->get(route('nomina.empleados.show', ['empleado' => $empleado, 'tab' => 'ventas']))
            ->assertOk()
            ->assertSee('FAC 9901')
            ->assertSee('80.00')
            ->assertSee('16.00')
            ->assertSee('64.00')
            ->assertSee('JOSEMAR');

        $this->get(route('nomina.empleados.show', [
            'empleado' => $empleado,
            'tab' => 'ventas',
            'fac_sede' => 'CENTRO',
            'fac_tipo' => 'FAC',
            'fac_numero' => '9901',
            'fac_fecha' => now()->toDateString(),
        ]))
            ->assertOk()
            ->assertSee('SET MICROFONOS INALAM. JBL WIRELESS')
            ->assertSee('MARIETH BRACHO')
            ->assertSee('Neto cobrado');
    }

    public function test_empleado_puede_tener_hasta_tres_codigos_de_vendedor(): void
    {
        $this->actingAs($this->rrhh);

        $this->post(route('nomina.empleados.store'), [
            'cedula' => '28501999',
            'nombre' => 'Abel Multi',
            'salario_base' => 100,
            'tipo_salario' => 'QUINCENAL',
            'estado' => 'ACTIVO',
            'modo_comision' => 'VENTAS_PROPIAS',
            'codigos_vendedor' => ['ABEL YAJURIS', 'ABEL Y.', 'AYAJURIS'],
        ])->assertRedirect();

        $empleado = NominaEmpleado::query()
            ->whereHas('cliente', fn ($q) => $q->where('cedula', '28501999'))
            ->with('vendedores')
            ->first();

        $this->assertNotNull($empleado);
        $this->assertSame('ABEL YAJURIS', $empleado->codigo_vendedor);
        $this->assertEqualsCanonicalizing(
            ['ABEL YAJURIS', 'ABEL Y.', 'AYAJURIS'],
            $empleado->codigosVendedor()
        );
        $this->assertEquals($empleado->id, NominaEmpleado::buscarPorVendedor('AYAJURIS')?->id);

        \Illuminate\Support\Facades\DB::table('ventas_detalle')->insert([
            [
                'sede' => 'CENTRO',
                'tipo_documento' => 'FAC',
                'numero_documento' => '8801',
                'fecha' => now()->toDateString(),
                'cantidad' => 1,
                'precio_venta' => 50,
                'nombre_producto' => 'Producto A',
                'vendedor' => 'ABEL YAJURIS',
                'anulado' => false,
            ],
            [
                'sede' => 'CENTRO',
                'tipo_documento' => 'FAC',
                'numero_documento' => '8802',
                'fecha' => now()->toDateString(),
                'cantidad' => 1,
                'precio_venta' => 30,
                'nombre_producto' => 'Producto B',
                'vendedor' => 'AYAJURIS',
                'anulado' => false,
            ],
        ]);

        $this->get(route('nomina.empleados.show', ['empleado' => $empleado, 'tab' => 'ventas']))
            ->assertOk()
            ->assertSee('FAC 8801')
            ->assertSee('FAC 8802');

        $this->get(route('nomina.empleados.show', ['empleado' => $empleado, 'tab' => 'laboral']))
            ->assertOk()
            ->assertSee('ABEL YAJURIS')
            ->assertSee('AYAJURIS');
    }

    public function test_registra_abono_de_sueldo_sin_prestamo(): void
    {
        $this->actingAs($this->rrhh);

        $this->post(route('nomina.empleados.store'), [
            'cedula' => '28501944',
            'nombre' => 'Abel Yajuris',
            'salario_base' => 100,
            'tipo_salario' => 'QUINCENAL',
            'estado' => 'ACTIVO',
        ])->assertRedirect();

        $empleado = NominaEmpleado::query()->first();

        $this->get(route('nomina.empleados.show', ['empleado' => $empleado, 'tab' => 'abonos']))
            ->assertOk()
            ->assertSee('Registrar adelanto de quincena')
            ->assertDontSee('No hay préstamos activos.');

        $this->post(route('nomina.abonos_sueldo.store', $empleado), [
            'fecha' => '2026-08-20',
            'monto' => 40,
            'motivo' => 'Adelanto',
        ])->assertRedirect(route('nomina.empleados.show', ['empleado' => $empleado, 'tab' => 'abonos']));

        $this->get(route('nomina.empleados.show', ['empleado' => $empleado, 'tab' => 'abonos']))
            ->assertOk()
            ->assertSee('40.00')
            ->assertSee('PENDIENTE')
            ->assertSee('Adelanto');

        $this->get(route('nomina.adelantos.index', ['q' => 'abel', 'fecha' => '2026-08-20']))
            ->assertOk()
            ->assertSee('Abel Yajuris')
            ->assertSee('Cargar adelanto');

        $this->post(route('nomina.adelantos.store'), [
            'empleado_id' => $empleado->id,
            'fecha' => '2026-08-20',
            'monto' => 15,
            'motivo' => 'Caja',
            'q' => 'Abel',
        ])->assertRedirect(route('nomina.adelantos.index', ['fecha' => '2026-08-20', 'q' => 'Abel']));

        $this->get(route('nomina.adelantos.index', ['fecha' => '2026-08-20']))
            ->assertOk()
            ->assertSee('15.00')
            ->assertSee('Caja');
    }

    public function test_registra_descuento_de_nomina_por_motivo(): void
    {
        $this->actingAs($this->rrhh);

        $this->post(route('nomina.empleados.store'), [
            'cedula' => '28501946',
            'nombre' => 'Ana Perez',
            'salario_base' => 100,
            'tipo_salario' => 'QUINCENAL',
            'estado' => 'ACTIVO',
        ])->assertRedirect();

        $empleado = NominaEmpleado::query()->first();

        $this->get(route('nomina.empleados.show', ['empleado' => $empleado, 'tab' => 'deducciones']))
            ->assertRedirect(route('nomina.empleados.show', ['empleado' => $empleado, 'tab' => 'ajustes']));

        $this->get(route('nomina.empleados.show', ['empleado' => $empleado, 'tab' => 'ajustes']))
            ->assertOk()
            ->assertSee('Deducciones y bonificaciones')
            ->assertDontSee('Sin adelantos de sueldo.');

        $this->post(route('nomina.ajustes.store', $empleado), [
            'fecha' => '2026-08-20',
            'tipo' => 'DEDUCCION',
            'destino' => 'NOMINA',
            'monto' => 12.5,
            'motivo' => 'Rotura de vitrina',
        ])->assertRedirect(route('nomina.empleados.show', ['empleado' => $empleado, 'tab' => 'ajustes']));

        $this->get(route('nomina.empleados.show', ['empleado' => $empleado, 'tab' => 'ajustes']))
            ->assertOk()
            ->assertSee('12.50')
            ->assertSee('Rotura de vitrina')
            ->assertSee('PENDIENTE')
            ->assertSee('Nómina');

        $this->get(route('nomina.ajustes.index', ['q' => 'ana', 'fecha' => '2026-08-20']))
            ->assertOk()
            ->assertSee('Ana Perez')
            ->assertSee('Cargar ajuste')
            ->assertSee('12.50');

        $this->post(route('nomina.ajustes.escritorio'), [
            'empleado_id' => $empleado->id,
            'fecha' => '2026-08-20',
            'tipo' => 'BONIFICACION',
            'destino' => 'NOMINA',
            'monto' => 8,
            'motivo' => 'Meta del mes',
            'q' => 'Ana',
        ])->assertRedirect(route('nomina.ajustes.index', ['fecha' => '2026-08-20', 'q' => 'Ana']));

        $this->get(route('nomina.ajustes.index', ['fecha' => '2026-08-20']))
            ->assertOk()
            ->assertSee('8.00')
            ->assertSee('Meta del mes')
            ->assertSee('Bonificación');
    }

    public function test_ajuste_escritorio_guarda_fecha_pasada_enviada(): void
    {
        $this->actingAs($this->rrhh);

        $this->post(route('nomina.empleados.store'), [
            'cedula' => '28369045',
            'nombre' => 'Josemar Del Carmen',
            'salario_base' => 100,
            'tipo_salario' => 'QUINCENAL',
            'estado' => 'ACTIVO',
            'modo_comision' => 'VENTAS_PROPIAS',
        ])->assertRedirect();

        $empleado = NominaEmpleado::query()->firstOrFail();

        $this->post(route('nomina.ajustes.escritorio'), [
            'empleado_id' => $empleado->id,
            'fecha' => '2026-08-10',
            'tipo' => 'BONIFICACION',
            'destino' => 'COMISION',
            'monto' => 30,
            'motivo' => 'carro',
            'q' => 'Josemar',
        ])->assertRedirect(route('nomina.ajustes.index', ['fecha' => '2026-08-10', 'q' => 'Josemar']));

        $this->assertDatabaseHas('nomina_empleado_ajustes', [
            'empleado_id' => $empleado->id,
            'tipo' => 'BONIFICACION',
            'destino' => 'COMISION',
            'monto' => 30,
            'motivo' => 'carro',
            'estado' => 'PENDIENTE',
        ]);
        $ajuste = $empleado->fresh()->ajustes()->firstOrFail();
        $this->assertSame('2026-08-10', $ajuste->fecha->toDateString());

        $this->get(route('nomina.ajustes.index', ['fecha' => '2026-08-10']))
            ->assertOk()
            ->assertSee('30.00')
            ->assertSee('carro');
    }

    public function test_registra_inasistencia_y_horas_extras_en_recibo(): void
    {
        $this->actingAs($this->rrhh);

        $this->post(route('nomina.empleados.store'), [
            'cedula' => '28501945',
            'nombre' => 'Abel Yajuris',
            'salario_base' => 100,
            'tipo_salario' => 'QUINCENAL',
            'estado' => 'ACTIVO',
        ])->assertRedirect();

        $empleado = NominaEmpleado::query()->first();

        $this->put(route('nomina.configuracion.update'), [
            'valor_hora_extra' => 4,
            'descuento_venta_pct' => 20,
        ])->assertRedirect(route('nomina.configuracion.index'));

        $this->post(route('nomina.inasistencias.hoy', $empleado))->assertRedirect();
        $this->post(route('nomina.horas_extras.store', $empleado), [
            'fecha' => now()->format('Y-m-d'),
            'horas' => 2,
            'motivo' => 'Cierre',
        ])->assertRedirect();

        $this->get(route('nomina.empleados.show', ['empleado' => $empleado, 'tab' => 'nomina']))
            ->assertOk()
            ->assertSee('Ausencias:')
            ->assertSee('6.67')
            ->assertSee('Horas extras:')
            ->assertSee('Faltó hoy');
    }

    public function test_no_permite_supervisor_circular(): void
    {
        $this->actingAs($this->rrhh);

        $this->post(route('nomina.empleados.store'), [
            'cedula' => '111',
            'nombre' => 'Ana',
            'salario_base' => 1,
            'tipo_salario' => 'QUINCENAL',
            'estado' => 'ACTIVO',
            'es_supervisor' => 1,
        ]);
        $this->post(route('nomina.empleados.store'), [
            'cedula' => '222',
            'nombre' => 'Luis',
            'salario_base' => 1,
            'tipo_salario' => 'QUINCENAL',
            'estado' => 'ACTIVO',
            'es_supervisor' => 1,
            'supervisor_id' => NominaEmpleado::query()->whereHas('cliente', fn ($q) => $q->where('cedula', '111'))->value('id'),
        ]);

        $ana = NominaEmpleado::query()->whereHas('cliente', fn ($q) => $q->where('cedula', '111'))->first();
        $luis = NominaEmpleado::query()->whereHas('cliente', fn ($q) => $q->where('cedula', '222'))->first();

        $this->put(route('nomina.empleados.update', $ana), [
            'cedula' => '111',
            'nombre' => 'Ana',
            'salario_base' => 1,
            'tipo_salario' => 'QUINCENAL',
            'estado' => 'ACTIVO',
            'es_supervisor' => 1,
            'supervisor_id' => $luis->id,
        ])->assertSessionHasErrors('supervisor_id');
    }

    public function test_sin_comision_no_muestra_mercancia_ni_comisiones(): void
    {
        $this->actingAs($this->rrhh);

        $this->post(route('nomina.empleados.store'), [
            'cedula' => '28501999',
            'nombre' => 'Maria Alejandra',
            'salario_base' => 300,
            'tipo_salario' => 'MENSUAL',
            'estado' => 'ACTIVO',
            'modo_comision' => 'SIN_COMISION',
        ])->assertRedirect();

        $empleado = NominaEmpleado::query()->first();

        $this->get(route('nomina.empleados.show', $empleado))
            ->assertOk()
            ->assertDontSee('Mercancía')
            ->assertDontSee('Mercancía pendiente')
            ->assertDontSee('>Comisiones</a>', false);

        $this->get(route('nomina.empleados.show', ['empleado' => $empleado, 'tab' => 'comisiones']))
            ->assertRedirect(route('nomina.empleados.show', ['empleado' => $empleado, 'tab' => 'personal']));

        $this->get(route('nomina.empleados.show', ['empleado' => $empleado, 'tab' => 'mercancia']))
            ->assertRedirect(route('nomina.faltante_caja.index'));
    }

    public function test_descarga_reporte_de_empleados_con_datos_laborales(): void
    {
        $sede = NominaSede::create(['nombre' => 'Doral', 'codigo' => 'DORAL', 'estado' => 'ACTIVO']);
        $cargo = NominaCargo::create(['nombre' => 'Asesor de ventas', 'estado' => 'ACTIVO']);
        $this->actingAs($this->rrhh);

        $this->post(route('nomina.empleados.store'), [
            'cedula' => '28123456',
            'nombre' => 'María Reporte',
            'salario_base' => 725.50,
            'tipo_salario' => 'MENSUAL',
            'estado' => 'ACTIVO',
            'sede_id' => $sede->id,
            'cargo_id' => $cargo->id,
        ])->assertRedirect();

        $this->post(route('nomina.empleados.store'), [
            'cedula' => '28999999',
            'nombre' => 'Pedro Inactivo',
            'salario_base' => 100,
            'tipo_salario' => 'MENSUAL',
            'estado' => 'INACTIVO',
            'sede_id' => $sede->id,
            'cargo_id' => $cargo->id,
        ])->assertRedirect();

        $this->get(route('nomina.empleados.index'))
            ->assertOk()
            ->assertSee('Descargar reporte');

        $response = $this->get(route('nomina.empleados.reporte', ['estado' => 'ACTIVO']))
            ->assertOk()
            ->assertHeader('content-type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');

        $temporary = tempnam(sys_get_temp_dir(), 'empleados_test_');
        file_put_contents($temporary, $response->getContent());
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($temporary) === true);
        $sheet = $zip->getFromName('xl/worksheets/sheet1.xml');
        $zip->close();
        @unlink($temporary);

        $this->assertIsString($sheet);
        $this->assertStringContainsString('Nombre del empleado', $sheet);
        $this->assertStringContainsString('Estado', $sheet);
        $this->assertStringContainsString('María Reporte', $sheet);
        $this->assertStringContainsString('28123456', $sheet);
        $this->assertStringContainsString('Doral', $sheet);
        $this->assertStringContainsString('Asesor de ventas', $sheet);
        $this->assertStringContainsString('<v>725.5</v>', $sheet);
        $this->assertStringNotContainsString('Pedro Inactivo', $sheet);

        $soloInactivos = $this->get(route('nomina.empleados.reporte', ['estado' => 'INACTIVO']))->assertOk();
        $temporary = tempnam(sys_get_temp_dir(), 'empleados_inact_');
        file_put_contents($temporary, $soloInactivos->getContent());
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($temporary) === true);
        $sheetInact = $zip->getFromName('xl/worksheets/sheet1.xml');
        $zip->close();
        @unlink($temporary);

        $this->assertStringContainsString('Pedro Inactivo', $sheetInact);
        $this->assertStringNotContainsString('María Reporte', $sheetInact);
    }

    public function test_eliminar_empleado_lo_deja_inactivo_y_libera_codigo(): void
    {
        $sede = NominaSede::create(['nombre' => 'Doral', 'codigo' => 'DORAL', 'estado' => 'ACTIVO']);
        $cargo = NominaCargo::create(['nombre' => 'Vendedor', 'estado' => 'ACTIVO']);

        $this->actingAs($this->rrhh)->post(route('nomina.empleados.store'), [
            'cedula' => '30111222',
            'nombre' => 'Ana Eliminar',
            'salario_base' => 500,
            'tipo_salario' => 'QUINCENAL',
            'estado' => 'ACTIVO',
            'sede_id' => $sede->id,
            'cargo_id' => $cargo->id,
            'codigo_vendedor' => 'Ana Eliminar',
            'modo_comision' => 'VENTAS_PROPIAS',
        ])->assertRedirect();

        $ana = NominaEmpleado::query()->whereHas('cliente', fn ($q) => $q->where('cedula', '30111222'))->firstOrFail();
        $this->assertTrue($ana->isActivo());
        $this->assertSame('ANA ELIMINAR', $ana->codigo_vendedor);

        $this->delete(route('nomina.empleados.destroy', $ana))
            ->assertRedirect(route('nomina.empleados.index', ['estado' => 'INACTIVO']));

        $ana->refresh();
        $this->assertFalse($ana->isActivo());
        $this->assertSame('INACTIVO', $ana->estado);
        $this->assertNull($ana->codigo_vendedor);
        $this->assertNull(NominaEmpleado::buscarPorVendedor('Ana Eliminar'));
    }

    public function test_busca_nombres_de_vendedor_parecidos_al_asignar_comision(): void
    {
        $this->actingAs($this->rrhh);

        foreach (['DANIEL SALAZAR', 'DANIEL CALATAYUD', 'REVECA JEREZ', 'OTRO VENDEDOR', 'CARLOS GOMEZ', 'GRABIELA GARCIA', 'GRABRIELA GARCIA'] as $i => $vendedor) {
            DB::table('ventas_documentos')->insert([
                'sede' => 'CENTRO',
                'tipo_documento' => 'FAC',
                'numero_documento' => 'P'.$i,
                'fecha' => now()->toDateString(),
                'estado' => 'registrado',
                'vendedor' => $vendedor,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $this->post(route('nomina.empleados.store'), [
            'cedula' => '10611085',
            'nombre' => 'Otro Empleado',
            'salario_base' => 100,
            'tipo_salario' => 'QUINCENAL',
            'estado' => 'ACTIVO',
            'modo_comision' => 'VENTAS_PROPIAS',
            'codigos_vendedor' => ['DANIEL CALATAYUD'],
        ])->assertRedirect();

        $daniel = $this->getJson(route('nomina.empleados.vendedores_parecidos', ['nombre' => 'DANIEL SALAZAR']));
        $daniel->assertOk();
        $codigosDaniel = collect($daniel->json('coincidencias'))->pluck('codigo');
        $this->assertTrue($codigosDaniel->contains('DANIEL SALAZAR'));
        $this->assertFalse($codigosDaniel->contains('DANIEL CALATAYUD'));
        $this->assertFalse($codigosDaniel->contains('OTRO VENDEDOR'));

        $rebeca = $this->getJson(route('nomina.empleados.vendedores_parecidos', ['nombre' => 'REBECA JEREZ']));
        $rebeca->assertOk();
        $this->assertSame(['REVECA JEREZ'], collect($rebeca->json('coincidencias'))->pluck('codigo')->all());

        $soloNombre = $this->getJson(route('nomina.empleados.vendedores_parecidos', ['nombre' => 'DANIEL']));
        $soloNombre->assertOk();
        $this->assertSame([], $soloNombre->json('coincidencias'));

        $tomado = collect($daniel->json('coincidencias'));
        $this->assertNull($tomado->firstWhere('codigo', 'DANIEL SALAZAR')['tomado_por'] ?? null);

        $calatayud = $this->getJson(route('nomina.empleados.vendedores_parecidos', ['nombre' => 'DANIEL CALATAYUD']));
        $calatayud->assertOk();
        $fila = collect($calatayud->json('coincidencias'))->firstWhere('codigo', 'DANIEL CALATAYUD');
        $this->assertSame('Otro Empleado', $fila['tomado_por'] ?? null);

        $gomez = $this->getJson(route('nomina.empleados.vendedores_parecidos', ['nombre' => 'CARLOS JAVIER GOMEZ JIMENEZ']));
        $gomez->assertOk();
        $this->assertTrue(collect($gomez->json('coincidencias'))->pluck('codigo')->contains('CARLOS GOMEZ'));

        $semeco = $this->getJson(route('nomina.empleados.vendedores_parecidos', ['nombre' => 'CARLOS ISAIAS SEMECO GOMEZ']));
        $semeco->assertOk();
        $this->assertFalse(collect($semeco->json('coincidencias'))->pluck('codigo')->contains('CARLOS GOMEZ'));

        $gabriela = $this->getJson(route('nomina.empleados.vendedores_parecidos', ['nombre' => 'GABRIELA VALENTINA GARCIA HERNANDEZ']));
        $gabriela->assertOk();
        $this->assertEqualsCanonicalizing(
            ['GRABIELA GARCIA', 'GRABRIELA GARCIA'],
            collect($gabriela->json('coincidencias'))->pluck('codigo')->all()
        );
    }
}
