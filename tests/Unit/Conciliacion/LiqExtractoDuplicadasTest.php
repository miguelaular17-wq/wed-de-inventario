<?php

namespace Tests\Unit\Conciliacion;

use App\Models\ConciliacionLinea;
use App\Services\Conciliacion\LiqExtractoDuplicadas;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class LiqExtractoDuplicadasTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        if (! Schema::hasTable('conciliacion_lineas')) {
            Schema::create('conciliacion_lineas', function (Blueprint $t) {
                $t->id();
                $t->string('banco')->nullable();
                $t->string('titular')->nullable();
                $t->date('fecha');
                $t->string('descripcion')->nullable();
                $t->string('referencia')->nullable();
                $t->decimal('monto', 15, 2);
                $t->string('estado')->default('pendiente');
                $t->string('tipo')->nullable();
                $t->unsignedBigInteger('tesoreria_ingreso_id')->nullable();
                $t->unsignedBigInteger('flujo_caja_id')->nullable();
                $t->timestamps();
            });
        }
    }

    public function test_oculta_pendiente_que_es_copia_de_conciliada(): void
    {
        $base = [
            'banco' => 'BANESCO',
            'titular' => 'DORAL',
            'fecha' => '2026-11-04',
            'descripcion' => 'TMD 0052320997 L145 20261103 145',
            'referencia' => '',
            'monto' => 4366.39,
            'tipo' => 'abono',
        ];
        $ok = ConciliacionLinea::create($base + ['estado' => 'conciliado', 'tesoreria_ingreso_id' => 1]);
        $dup = ConciliacionLinea::create($base + ['estado' => 'pendiente']);
        $otra = ConciliacionLinea::create([
            'banco' => 'BANESCO',
            'titular' => 'DORAL',
            'fecha' => '2026-11-04',
            'descripcion' => 'TMD 0052320997 L999 20261103 999',
            'referencia' => '',
            'monto' => 100.00,
            'estado' => 'pendiente',
            'tipo' => 'abono',
        ]);

        $svc = app(LiqExtractoDuplicadas::class);
        $filtradas = $svc->sinCopiasDeConciliadas(collect([$dup, $otra]));

        $this->assertSame([$otra->id], $filtradas->pluck('id')->all());
        $this->assertSame([$dup->id => $ok->id], $svc->idsCopiaDeConciliada(collect([$dup, $otra])));
    }

    public function test_copia_con_ceros_en_la_referencia_tambien_se_oculta(): void
    {
        $base = [
            'banco' => 'BANESCO',
            'titular' => 'GRUPO JRZ',
            'fecha' => '2026-08-03',
            'descripcion' => 'PAGO PROVE /EDI 00000079',
            'monto' => 149758.00,
            'tipo' => 'cargo',
        ];
        $ok = ConciliacionLinea::create($base + ['referencia' => '79', 'estado' => 'conciliado', 'flujo_caja_id' => 429]);
        $dup = ConciliacionLinea::create($base + ['referencia' => '00000000079', 'estado' => 'pendiente']);

        $svc = app(LiqExtractoDuplicadas::class);

        $this->assertSame([$dup->id => $ok->id], $svc->idsCopiaDeConciliada(collect([$dup])));
        $this->assertTrue($svc->sinCopiasDeConciliadas(collect([$dup]))->isEmpty());
    }
}
