<?php

namespace Tests\Feature;

use App\Services\Cashea\CasheaStockExcelService;
use App\Support\SimpleXlsxWriter;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class CasheaStockExcelTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->crearTablas();
    }

    public function test_revisa_hojas_y_solo_propone_cambio_de_stock(): void
    {
        DB::table('productos')->insert([
            'codigo' => 'SKU-AAA',
            'nombre' => 'PRODUCTO DE PRUEBA AAA',
            'activo' => true,
            'oculto' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $id = (int) DB::table('productos')->where('codigo', 'SKU-AAA')->value('id');
        DB::table('stock_actual')->insert([
            'producto_id' => $id,
            'sede' => 'DORAL',
            'existencia' => 12,
            'updated_at' => now(),
        ]);

        $bin = SimpleXlsxWriter::toString([
            'Instrucciones' => [['Ignorar']],
            'Tecnología' => [
                ['Tecnología'],
                ['Características'],
                ['ID producto', 'Estado', 'Título de la publicación', 'SKU', 'Stock', 'Precio (USD)'],
                ['Obligatorio', 'Obligatorio', null, 'Obligatorio', 'Obligatorio', 'Obligatorio'],
                ['Notas', null, null, null, null, null],
                [1001, 'Activa', 'PRODUCTO DE PRUEBA AAA', 'SKU-AAA', 3, 99],
                [1002, 'Activa', 'OTRO SIN MATCH XYZ', 'NO-EXISTE', 5, 50],
            ],
        ]);
        $tmp = tempnam(sys_get_temp_dir(), 'cashea').'.xlsx';
        file_put_contents($tmp, $bin);

        $plan = app(CasheaStockExcelService::class)->revisar($tmp, null);

        $this->assertSame(2, $plan['totales']['total']);
        $this->assertSame(1, $plan['totales']['actualizar']);
        $this->assertSame(1, $plan['totales']['sin_match']);

        $ok = collect($plan['filas'])->firstWhere('sku', 'SKU-AAA');
        $this->assertNotNull($ok);
        $this->assertSame(3, $ok['stock_cashea']);
        $this->assertSame(12, $ok['stock_nuevo']);
        $this->assertTrue($ok['cambia']);

        $out = app(CasheaStockExcelService::class)->generarExcel($tmp, $plan['filas']);
        $this->assertNotSame('', $out);
        $this->assertGreaterThan(100, strlen($out));

        // Misma estructura de archivos dentro del xlsx (no se regenera de cero).
        $z1 = new \ZipArchive;
        $z2 = new \ZipArchive;
        $b = tempnam(sys_get_temp_dir(), 'b').'.xlsx';
        file_put_contents($b, $out);
        $this->assertTrue($z1->open($tmp));
        $this->assertTrue($z2->open($b));
        $names1 = [];
        $names2 = [];
        for ($i = 0; $i < $z1->numFiles; $i++) {
            $names1[] = $z1->getNameIndex($i);
        }
        for ($i = 0; $i < $z2->numFiles; $i++) {
            $names2[] = $z2->getNameIndex($i);
        }
        sort($names1);
        sort($names2);
        $this->assertSame($names1, $names2);
        $z1->close();
        $z2->close();
        @unlink($tmp);
        @unlink($b);
    }

    public function test_asigna_a_mano_un_producto_a_una_fila_sin_match_y_se_puede_deshacer(): void
    {
        $id = DB::table('productos')->insertGetId([
            'codigo' => 'LOC-777',
            'nombre' => 'ROUTER INALAMBRICO DOBLE BANDA',
            'activo' => true,
            'oculto' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('stock_actual')->insert(['producto_id' => $id, 'sede' => 'DORAL', 'existencia' => 9, 'updated_at' => now()]);
        DB::table('stock_actual')->insert(['producto_id' => $id, 'sede' => 'MIAMI', 'existencia' => 4, 'updated_at' => now()]);

        $bin = SimpleXlsxWriter::toString([
            'Tecnología' => [
                ['Tecnología'],
                ['Características'],
                ['ID producto', 'Estado', 'Título de la publicación', 'SKU', 'Stock', 'Precio (USD)'],
                ['Obligatorio', 'Obligatorio', null, 'Obligatorio', 'Obligatorio', 'Obligatorio'],
                ['Notas', null, null, null, null, null],
                [2001, 'Activa', 'Router Inalámbrico Doble Banda AC1300', '99787', 2, 40],
            ],
        ]);
        $tmp = tempnam(sys_get_temp_dir(), 'cashea').'.xlsx';
        file_put_contents($tmp, $bin);

        $svc = app(CasheaStockExcelService::class);
        $plan = $svc->revisar($tmp, 'DORAL');
        $this->assertSame('sin_match', $plan['filas'][0]['estado']);

        $encontrados = $svc->buscarProductos('router doble', 'DORAL');
        $this->assertCount(1, $encontrados);
        $this->assertSame(9, $encontrados[0]['stock']);

        $fila = $svc->asignar($plan['filas'][0], $id, 'DORAL');
        $this->assertSame('actualizar', $fila['estado']);
        $this->assertSame('manual', $fila['match']);
        $this->assertSame(9, $fila['stock_nuevo']);
        $this->assertTrue($fila['manual']);

        $plan['filas'][0] = $fila;
        $this->assertSame(1, $svc->totalesDe($plan['filas'])['actualizar']);
        $this->assertSame(0, $svc->totalesDe($plan['filas'])['sin_match']);
        $this->assertGreaterThan(100, strlen($svc->generarExcel($tmp, $plan['filas'])));

        $deshecha = $svc->asignar($fila, null, 'DORAL');
        $this->assertSame('sin_match', $deshecha['estado']);
        $this->assertFalse($deshecha['manual']);
        $this->assertSame(2, $deshecha['stock_nuevo']);

        @unlink($tmp);
    }

    private function crearTablas(): void
    {
        if (! Schema::hasTable('productos')) {
            Schema::create('productos', function (Blueprint $t) {
                $t->id();
                $t->string('codigo')->nullable();
                $t->string('nombre')->nullable();
                $t->string('categoria')->nullable();
                $t->boolean('activo')->default(true);
                $t->boolean('oculto')->nullable();
                $t->timestamps();
            });
        }
        if (! Schema::hasTable('stock_actual')) {
            Schema::create('stock_actual', function (Blueprint $t) {
                $t->unsignedBigInteger('producto_id');
                $t->string('sede');
                $t->integer('existencia')->default(0);
                $t->timestamp('updated_at')->nullable();
            });
        }
    }
}
