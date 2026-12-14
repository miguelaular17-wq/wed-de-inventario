<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('flujo_cajas')) {
            return;
        }
        if (! Schema::hasColumn('flujo_cajas', 'es_factura_fiscal')) {
            Schema::table('flujo_cajas', function (Blueprint $table) {
                $table->boolean('es_factura_fiscal')->default(false)->after('es_todoticket');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('flujo_cajas') && Schema::hasColumn('flujo_cajas', 'es_factura_fiscal')) {
            Schema::table('flujo_cajas', function (Blueprint $table) {
                $table->dropColumn('es_factura_fiscal');
            });
        }
    }
};
