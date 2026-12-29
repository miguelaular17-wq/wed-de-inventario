<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('flujo_cajas') && ! Schema::hasColumn('flujo_cajas', 'descuento_proveedor')) {
            Schema::table('flujo_cajas', function (Blueprint $table) {
                $table->json('descuento_proveedor')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('flujo_cajas') && Schema::hasColumn('flujo_cajas', 'descuento_proveedor')) {
            Schema::table('flujo_cajas', function (Blueprint $table) {
                $table->dropColumn('descuento_proveedor');
            });
        }
    }
};
