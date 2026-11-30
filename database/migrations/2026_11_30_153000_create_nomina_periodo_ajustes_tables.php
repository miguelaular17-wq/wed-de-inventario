<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('nomina_periodo_ajustes')) {
            Schema::create('nomina_periodo_ajustes', function (Blueprint $table) {
                $table->id();
                $table->foreignId('periodo_id')->constrained('nomina_periodos')->cascadeOnDelete();
                $table->string('motivo', 255);
                $table->date('fecha_pago');
                $table->decimal('tasa_bcv', 12, 4)->default(0);
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();

                $table->index('periodo_id');
            });
        }

        if (! Schema::hasTable('nomina_periodo_ajuste_lineas')) {
            Schema::create('nomina_periodo_ajuste_lineas', function (Blueprint $table) {
                $table->id();
                $table->foreignId('ajuste_id')->constrained('nomina_periodo_ajustes')->cascadeOnDelete();
                $table->foreignId('empleado_id')->constrained('nomina_empleados')->cascadeOnDelete();
                $table->string('tipo', 20); // SALARIO | INASISTENCIA | BONIFICACION | DEDUCCION
                $table->decimal('monto', 14, 2)->default(0);
                $table->boolean('no_pagado')->default(true);
                $table->decimal('total_nomina', 14, 2)->default(0)->comment('total_pagar del recibo al momento del ajuste');
                $table->decimal('a_pagar', 14, 2)->default(0)->comment('USD que entra al TXT (bonos no pagados)');
                $table->string('detalle', 255)->nullable();
                $table->foreignId('empleado_ajuste_id')->nullable()->constrained('nomina_empleado_ajustes')->nullOnDelete();
                $table->timestamps();

                $table->index(['ajuste_id', 'empleado_id']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('nomina_periodo_ajuste_lineas');
        Schema::dropIfExists('nomina_periodo_ajustes');
    }
};
