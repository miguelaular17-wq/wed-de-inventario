<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cierre diario de la Caja Principal: congela el saldo del día. Lo que cerró hoy es con lo que abre mañana.
 * Una fila por caja y día cerrado; un cierre reabierto queda anulado (no se borra) para la auditoría.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('tesoreria_caja_cierres')) {
            return;
        }

        Schema::create('tesoreria_caja_cierres', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('caja_id')->index();
            $table->date('fecha');
            $table->date('desde')->nullable();

            // Moneda principal de la caja (Bs en la caja de bolívares, USD en la de divisas).
            $table->decimal('saldo_inicial', 15, 2)->default(0);
            $table->decimal('ingresos', 15, 2)->default(0);
            $table->decimal('egresos', 15, 2)->default(0);
            $table->decimal('saldo_final', 15, 2)->default(0);

            // Solo la caja de divisas: euros.
            $table->decimal('saldo_inicial_eur', 15, 2)->default(0);
            $table->decimal('ingresos_eur', 15, 2)->default(0);
            $table->decimal('egresos_eur', 15, 2)->default(0);
            $table->decimal('saldo_final_eur', 15, 2)->default(0);

            // Conteo físico opcional al cerrar y su diferencia contra el sistema.
            $table->decimal('fisico', 15, 2)->nullable();
            $table->decimal('fisico_eur', 15, 2)->nullable();
            $table->decimal('diferencia', 15, 2)->nullable();
            $table->decimal('diferencia_eur', 15, 2)->nullable();

            $table->text('observacion')->nullable();
            $table->unsignedBigInteger('user_id')->nullable();

            $table->timestamp('anulado_at')->nullable();
            $table->unsignedBigInteger('anulado_por')->nullable();
            $table->timestamps();

            $table->index(['caja_id', 'fecha']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tesoreria_caja_cierres');
    }
};
