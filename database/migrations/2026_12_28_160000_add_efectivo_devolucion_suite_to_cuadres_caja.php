<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Efectivo devolución (NDC1) que Suite ya calculó en el cierre.
 * Nulo mientras el cierre no se ha subido: la web sigue estimándolo con las devoluciones del día.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('cuadres_caja')) {
            return;
        }
        if (! Schema::hasColumn('cuadres_caja', 'efectivo_devolucion_bs')) {
            Schema::table('cuadres_caja', function (Blueprint $t) {
                $t->decimal('efectivo_devolucion_bs', 18, 2)->nullable();
            });
        }
        if (! Schema::hasColumn('cuadres_caja', 'efectivo_devolucion_usd')) {
            Schema::table('cuadres_caja', function (Blueprint $t) {
                $t->decimal('efectivo_devolucion_usd', 18, 2)->nullable();
            });
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('cuadres_caja')) {
            return;
        }
        $existentes = array_values(array_filter(
            ['efectivo_devolucion_bs', 'efectivo_devolucion_usd'],
            fn ($c) => Schema::hasColumn('cuadres_caja', $c)
        ));
        if ($existentes !== []) {
            Schema::table('cuadres_caja', fn (Blueprint $t) => $t->dropColumn($existentes));
        }
    }
};
