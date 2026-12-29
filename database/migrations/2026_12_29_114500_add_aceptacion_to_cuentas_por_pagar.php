<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Las facturas de Suite JRZ quedan en tránsito hasta que alguien las acepta. */
return new class extends Migration
{
    private const COLUMNAS = ['aceptada_at', 'aceptada_por', 'descuento', 'descuento_motivo', 'fecha_pago'];

    public function up(): void
    {
        if (! Schema::hasTable('cuentas_por_pagar') || Schema::hasColumn('cuentas_por_pagar', 'aceptada_at')) {
            return;
        }
        Schema::table('cuentas_por_pagar', function (Blueprint $table) {
            $table->timestamp('aceptada_at')->nullable();
            $table->unsignedBigInteger('aceptada_por')->nullable();
            $table->decimal('descuento', 18, 2)->default(0);
            $table->string('descuento_motivo', 255)->nullable();
            $table->date('fecha_pago')->nullable();
        });

        // Las que ya recibieron pagos desde la web siguen en cuentas por pagar.
        if (Schema::hasColumn('cuentas_por_pagar', 'origen')) {
            DB::table('cuentas_por_pagar')->where('origen', 'suite_jrz')
                ->where(fn ($q) => $q->where('monto_pagado', '>', 0)->orWhere('estado', 'pagada'))
                ->update(['aceptada_at' => now()]);
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('cuentas_por_pagar', 'aceptada_at')) {
            Schema::table('cuentas_por_pagar', fn (Blueprint $table) => $table->dropColumn(self::COLUMNAS));
        }
    }
};
