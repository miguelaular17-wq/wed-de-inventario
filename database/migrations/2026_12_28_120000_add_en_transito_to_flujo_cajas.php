<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('flujo_cajas') || Schema::hasColumn('flujo_cajas', 'en_transito')) {
            return;
        }

        Schema::table('flujo_cajas', function (Blueprint $table) {
            $table->boolean('en_transito')->default(false);
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('flujo_cajas') && Schema::hasColumn('flujo_cajas', 'en_transito')) {
            Schema::table('flujo_cajas', function (Blueprint $table) {
                $table->dropColumn('en_transito');
            });
        }
    }
};
