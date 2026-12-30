<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('cobranza_movimientos') || Schema::hasColumn('cobranza_movimientos', 'grupo_id')) {
            return;
        }

        Schema::table('cobranza_movimientos', function (Blueprint $table) {
            // Egreso del banco, abono al contrato y gasto de las propiedades registrados juntos.
            $table->string('grupo_id', 36)->nullable()->index();
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('cobranza_movimientos') && Schema::hasColumn('cobranza_movimientos', 'grupo_id')) {
            Schema::table('cobranza_movimientos', function (Blueprint $table) {
                $table->dropIndex(['grupo_id']);
                $table->dropColumn('grupo_id');
            });
        }
    }
};
