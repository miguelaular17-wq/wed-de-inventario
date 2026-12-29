<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\PanelGerencialService;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\CreatesNominaSchema;
use Tests\TestCase;

class PanelGerencialTest extends TestCase
{
    use CreatesNominaSchema;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpNominaSchema();
        $this->tablasOperativas();
        Carbon::setTestNow(Carbon::parse('2026-12-29', 'America/Caracas'));
    }

    private function tablasOperativas(): void
    {
        if (! Schema::hasTable('products')) {
            Schema::create('products', function (Blueprint $table) {
                $table->id();
                $table->string('cod_centro')->nullable();
                $table->string('producto')->nullable();
                $table->timestamps();
            });
        }
        if (! Schema::hasTable('product_sede_metrics')) {
            Schema::create('product_sede_metrics', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('product_id')->nullable();
                $table->string('sede', 20)->nullable();
                $table->integer('existencia')->default(0);
                $table->timestamps();
            });
        }
        if (! Schema::hasTable('stock_movements')) {
            Schema::create('stock_movements', function (Blueprint $table) {
                $table->id();
                $table->string('tipo', 40)->default('requisicion');
                $table->string('sede_destino', 20)->nullable();
                $table->string('usuario')->nullable();
                $table->timestamps();
            });
        }
        if (! Schema::hasTable('requisiciones_manuales')) {
            Schema::create('requisiciones_manuales', function (Blueprint $table) {
                $table->id();
                $table->string('sede_local', 16);
                $table->string('usuario')->nullable();
                $table->timestamps();
            });
        }
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_panel_admin_muestra_ventas_stock_y_productos_del_mes_anterior(): void
    {
        $producto = DB::table('productos')->insertGetId([
            'codigo' => 'IP18',
            'nombre' => 'IPHONE 18 PRO MAX',
            'categoria' => 'TELEFONIA',
            'costo_actual' => 800,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('stock_actual')->insert([
            'producto_id' => $producto,
            'sede' => 'DORAL',
            'existencia' => 12,
        ]);
        DB::table('ventas_documentos')->insert([
            ['sede' => 'DORAL', 'tipo_documento' => 'FAC', 'numero_documento' => '10', 'fecha' => '2026-11-05', 'estado' => 'registrado', 'total_neto_usd' => 1500, 'total_neto_bs' => 1, 'created_at' => now(), 'updated_at' => now()],
            ['sede' => 'DORAL', 'tipo_documento' => 'DEV', 'numero_documento' => '11', 'fecha' => '2026-11-06', 'estado' => 'registrado', 'total_neto_usd' => 100, 'total_neto_bs' => 1, 'created_at' => now(), 'updated_at' => now()],
            ['sede' => 'CENTRO', 'tipo_documento' => 'FAC', 'numero_documento' => '12', 'fecha' => '2026-11-08', 'estado' => 'registrado', 'total_neto_usd' => 400, 'total_neto_bs' => 1, 'created_at' => now(), 'updated_at' => now()],
            ['sede' => 'DORAL', 'tipo_documento' => 'FAC', 'numero_documento' => '9', 'fecha' => '2026-10-05', 'estado' => 'registrado', 'total_neto_usd' => 1000, 'total_neto_bs' => 1, 'created_at' => now(), 'updated_at' => now()],
        ]);
        DB::table('ventas_detalle')->insert([
            ['sede' => 'DORAL', 'tipo_documento' => 'FAC', 'numero_documento' => '10', 'fecha' => '2026-11-05', 'producto_id' => $producto, 'codigo_producto' => 'IP18', 'nombre_producto' => 'IPHONE 18 PRO MAX', 'cantidad' => 2, 'precio_venta' => 750, 'precio_neto' => 750, 'costo_unitario' => 800, 'vendedor' => 'ANA', 'anulado' => false],
            ['sede' => 'DORAL', 'tipo_documento' => 'DEV', 'numero_documento' => '11', 'fecha' => '2026-11-06', 'producto_id' => $producto, 'codigo_producto' => 'IP18', 'nombre_producto' => 'IPHONE 18 PRO MAX', 'cantidad' => 1, 'precio_venta' => 100, 'precio_neto' => 100, 'costo_unitario' => 800, 'vendedor' => 'ANA', 'anulado' => false],
            ['sede' => 'CENTRO', 'tipo_documento' => 'FAC', 'numero_documento' => '12', 'fecha' => '2026-11-08', 'producto_id' => $producto, 'codigo_producto' => 'IP18', 'nombre_producto' => 'IPHONE 18 PRO MAX', 'cantidad' => 1, 'precio_venta' => 400, 'precio_neto' => 400, 'costo_unitario' => 800, 'vendedor' => 'LUIS', 'anulado' => false],
        ]);

        $admin = User::create([
            'name' => 'Admin Panel',
            'email' => 'admin-panel@test.local',
            'password' => 'password123',
            'role' => User::ROLE_ADMIN,
        ]);

        $panel = app(PanelGerencialService::class)->armar('mes_anterior', null);
        $this->assertSame(1800.0, $panel['total']['ventas_usd']);
        $this->assertSame(2, $panel['total']['facturas']);
        $this->assertSame(9600.0, $panel['total']['inventario_valor']);
        $this->assertSame('IPHONE 18 PRO MAX', $panel['tops']['productos'][0]['nombre']);
        $this->assertSame('TELEFONIA', $panel['categorias'][0]['nombre']);

        $this->actingAs($admin)
            ->get(route('admin.dashboard', ['periodo' => 'mes_anterior']))
            ->assertOk()
            ->assertSee('Panel gerencial')
            ->assertSee('Resumen gerencial')
            ->assertSee('Venta neta')
            ->assertSee('$1,800')
            ->assertSee('DORAL')
            ->assertSee('IPHONE 18 PRO MAX')
            ->assertSee('TELEFONIA')
            ->assertSee('Sin venta hace 90 días');

        $this->actingAs($admin)
            ->get(route('admin.dashboard', ['periodo' => 'mes_anterior', 'sede' => 'DORAL']))
            ->assertOk()
            ->assertSee('Resumen gerencial · DORAL')
            ->assertSee('$1,400');
    }
}
