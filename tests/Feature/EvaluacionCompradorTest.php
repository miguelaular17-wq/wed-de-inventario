<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\EvaluacionCompradorService;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\CreatesNominaSchema;
use Tests\TestCase;

class EvaluacionCompradorTest extends TestCase
{
    use CreatesNominaSchema;

    private int $doc = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpNominaSchema();
        Carbon::setTestNow('2026-12-20 10:00:00');

        $cols = [
            'proveedor' => fn (Blueprint $t) => $t->string('proveedor')->nullable(),
            'activo' => fn (Blueprint $t) => $t->boolean('activo')->default(true),
            'oculto' => fn (Blueprint $t) => $t->boolean('oculto')->nullable(),
            'excluir_compras' => fn (Blueprint $t) => $t->boolean('excluir_compras')->nullable(),
            'ultimo_costo_compra' => fn (Blueprint $t) => $t->decimal('ultimo_costo_compra', 12, 2)->nullable(),
            'ultima_cantidad_compra' => fn (Blueprint $t) => $t->decimal('ultima_cantidad_compra', 12, 2)->nullable(),
        ];
        foreach ($cols as $c => $def) {
            if (! Schema::hasColumn('productos', $c)) {
                Schema::table('productos', $def);
            }
        }
        if (! Schema::hasTable('ventas_historicas')) {
            Schema::create('ventas_historicas', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('producto_id');
                $t->string('sede');
                $t->date('ultima_venta')->nullable();
                $t->date('ultima_compra')->nullable();
            });
        }
        (require database_path('migrations/2026_10_16_210000_create_proveedor_compradores_table.php'))->up();

        $paola = $this->usuario('paola colina', User::ROLE_COMPRADOR);
        DB::table('proveedor_compradores')->insert([
            ['proveedor' => 'ACME', 'comprador_clave' => 'PAOLA', 'user_id' => $paola->id],
            ['proveedor' => 'BETA', 'comprador_clave' => 'MAVO', 'user_id' => null],
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_clasifica_la_cartera_de_cada_comprador(): void
    {
        $this->sembrar();
        $svc = app(EvaluacionCompradorService::class);
        $d = $svc->evaluar($this->filtros(['comprador' => 'PAOLA']));
        $k = $d['kpis'];

        $this->assertSame(6, $k['productos']);
        $this->assertSame(4, $k['stock']);
        $this->assertSame(4, $k['vende']);
        $this->assertSame(2, $k['no_vende']);
        $this->assertSame(2, $k['rotan']);
        $this->assertSame(1, $k['no_rotan']);
        $this->assertSame(1, $k['quiebre']);
        $this->assertSame(1, $k['sobrestock']);
        $this->assertSame(1, $k['antiguos']);
        $this->assertSame(1, $k['compras']);
        // SANO: 22 - 2 = 20 und a $10; el resto 20 + 4 + 10.
        $this->assertEqualsWithDelta(540, $k['ventas'], 0.01);
        $this->assertEqualsWithDelta(270, $k['utilidad'], 0.01);
        // EXCESO vende 2/mes: sobran 100 - 8 = 92 und a $5.
        $this->assertEqualsWithDelta(460, $k['exceso'], 0.01);
        $this->assertSame(1, $d['rotacion']['nuevo']['n']);

        $nombres = fn ($v, $o = 'nombre', ...$r) => array_column($svc->listar($d['productos'], $v, $o, ...$r), 'nombre');
        $this->assertSame(['AGOTADO'], $nombres('quiebre'));
        $this->assertSame(['DORMIDO'], $nombres('antiguos'));
        $this->assertSame(['NUEVO', 'SANO', 'EXCESO', 'AGOTADO', 'EXCLUIDO', 'DORMIDO', 'VIEJO'], $nombres('compras', 'compra'));
        $this->assertSame(['VIEJO'], $nombres('compras', 'compra', '', '', '2024-01-01', '2024-12-31'));
        $this->assertSame(['SANO'], $nombres('todos', 'nombre', '7700'));

        $todos = $svc->evaluar($this->filtros());
        $this->assertSame(7, $todos['kpis']['productos']);
        $this->assertSame(1, $todos['sinAsignar']['productos']);

        $centro = $svc->evaluar($this->filtros(['comprador' => 'PAOLA', 'sede' => 'CENTRO']));
        $this->assertSame(0, $centro['kpis']['vende']);
    }

    public function test_usa_la_ultima_venta_si_los_datos_estan_atrasados(): void
    {
        $p = $this->producto('X', 'ACME', 5, null, null);
        $this->venta($p, 2, '2026-11-01');
        $periodo = app(EvaluacionCompradorService::class)->periodo(30);
        $this->assertSame(['corte' => '2026-11-01', 'desde' => '2026-10-03', 'dias' => 30, 'desfasado' => true], $periodo);
    }

    public function test_gerencia_ve_el_dashboard_y_exporta(): void
    {
        $this->sembrar();
        $admin = $this->usuario('Admin', User::ROLE_ADMIN);

        $this->actingAs($admin)->get(route('gerencial.compradores'))
            ->assertOk()->assertSee('Evaluación de compradores')->assertSee('Paola Colina')->assertSee('Sin comprador asignado');

        foreach (array_keys(EvaluacionCompradorService::VISTAS) as $vista) {
            $this->actingAs($admin)->get(route('gerencial.compradores', ['comprador' => 'PAOLA', 'vista' => $vista]))->assertOk();
        }
        $this->actingAs($admin)->get(route('gerencial.compradores', ['comprador' => ['x'], 'dias' => 'zz', 'vista' => 'compras', 'compra_desde' => 'mal']))->assertOk();

        $res = $this->actingAs($admin)->get(route('gerencial.compradores.export', ['comprador' => 'PAOLA', 'vista' => 'quiebre']));
        $res->assertOk();
        $ruta = tempnam(sys_get_temp_dir(), 'xlsx');
        file_put_contents($ruta, $res->getContent());
        $zip = new \ZipArchive;
        $zip->open($ruta);
        $xml = (string) $zip->getFromName('xl/worksheets/sheet1.xml');
        $zip->close();
        @unlink($ruta);
        $this->assertStringContainsString('AGOTADO', $xml);
        $this->assertStringNotContainsString('DORMIDO', $xml);
    }

    public function test_sin_permiso_gerencial_no_entra(): void
    {
        $u = $this->usuario('Mkt', User::ROLE_MARKETING);
        $this->actingAs($u)->get(route('gerencial.compradores'))->assertRedirect('/');
        $this->actingAs($u)->get(route('gerencial.compradores.export'))->assertRedirect('/');
    }

    private function sembrar(): void
    {
        $sano = $this->producto('SANO', ' acme ', 15, null, '2026-10-10', ['codigo' => 'S1 / 7700']);
        $this->venta($sano, 22, '2026-12-20');
        $this->venta($sano, 2, '2026-12-19', 'DEV');
        $this->venta($sano, 50, '2026-12-19', 'FAC', true);
        $this->venta($sano, 50, '2026-09-01');

        $exceso = $this->producto('EXCESO', 'ACME', 100, null, '2026-10-01');
        $this->venta($exceso, 4, '2026-12-01');

        $agotado = $this->producto('AGOTADO', 'ACME', 0, null, '2026-09-20');
        $this->venta($agotado, 20, '2026-12-01');

        $excluido = $this->producto('EXCLUIDO', 'ACME', 0, null, '2026-09-10', ['excluir_compras' => true]);
        $this->venta($excluido, 10, '2026-12-01');

        $this->producto('DORMIDO', 'ACME', 10, '2026-03-01', '2026-01-01');
        $this->producto('NUEVO', 'ACME', 8, null, '2026-12-15');
        $this->producto('VIEJO', 'ACME', 0, '2024-07-01', '2024-06-01');
        $this->producto('OCULTO', 'ACME', 8, null, null, ['oculto' => true]);
        $this->producto('OTRO', 'BETA', 3, null, null);
        $this->producto('HUERFANO', null, 3, null, null);
    }

    private function producto(string $nombre, ?string $prov, int $stock, ?string $uv, ?string $uc, array $extra = []): int
    {
        $id = DB::table('productos')->insertGetId($extra + ['codigo' => $nombre, 'nombre' => $nombre, 'categoria' => 'CAPILAR',
            'proveedor' => $prov, 'costo_actual' => 5, 'ultimo_costo_compra' => 5, 'ultima_cantidad_compra' => 10]);
        DB::table('stock_actual')->insert(['producto_id' => $id, 'sede' => 'DORAL', 'existencia' => $stock]);
        DB::table('ventas_historicas')->insert(['producto_id' => $id, 'sede' => 'DORAL', 'ultima_venta' => $uv, 'ultima_compra' => $uc]);

        return $id;
    }

    private function venta(int $id, int $cant, string $fecha, string $tipo = 'FAC', bool $anulado = false): void
    {
        DB::table('ventas_detalle')->insert(['sede' => 'DORAL', 'tipo_documento' => $tipo, 'numero_documento' => 'N'.(++$this->doc),
            'fecha' => $fecha, 'producto_id' => $id, 'cantidad' => $cant, 'precio_venta' => 12, 'precio_neto' => 10,
            'costo_unitario' => 5, 'anulado' => $anulado]);
    }

    private function filtros(array $f = []): array
    {
        return $f + ['comprador' => '', 'dias' => 60, 'sede' => '', 'categoria' => '', 'proveedor' => '', 'antiguedad' => 180];
    }

    private function usuario(string $name, string $role): User
    {
        return User::create(['name' => $name, 'email' => uniqid().'@test.local', 'password' => 'password123', 'role' => $role]);
    }
}
