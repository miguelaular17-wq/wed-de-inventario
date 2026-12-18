<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('cobranza_movimiento_aplicaciones')) {
            return;
        }

        Schema::create('cobranza_movimiento_aplicaciones', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('movimiento_id')->index();
            $table->string('tipo', 20); // factura | contrato
            $table->unsignedBigInteger('destino_id');
            $table->string('modo', 20)->default('abono'); // abono | completo
            $table->decimal('monto_usd', 15, 2);
            $table->json('detalle')->nullable();
            $table->timestamps();

            $table->index(['tipo', 'destino_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cobranza_movimiento_aplicaciones');
    }
};
