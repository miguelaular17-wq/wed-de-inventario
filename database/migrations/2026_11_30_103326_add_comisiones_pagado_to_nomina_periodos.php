<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('nomina_periodos')) {
            return;
        }

        Schema::table('nomina_periodos', function (Blueprint $table) {
            if (! Schema::hasColumn('nomina_periodos', 'comisiones_pagado_at')) {
                $table->timestamp('comisiones_pagado_at')->nullable()->after('pagado_por');
            }
            if (! Schema::hasColumn('nomina_periodos', 'comisiones_pagado_por')) {
                $table->unsignedBigInteger('comisiones_pagado_por')->nullable()->after('comisiones_pagado_at');
            }
        });

        // Quincenas ya pagadas/cerradas: el equipo ya podía ver comisiones; no se las quitamos.
        if (Schema::hasColumn('nomina_periodos', 'comisiones_pagado_at')) {
            DB::table('nomina_periodos')
                ->whereIn('estado', ['PAGADO', 'CERRADO'])
                ->whereNull('comisiones_pagado_at')
                ->update([
                    'comisiones_pagado_at' => DB::raw('COALESCE(pagado_at, cerrado_at, updated_at, NOW())'),
                    'comisiones_pagado_por' => DB::raw('COALESCE(pagado_por, cerrado_por)'),
                ]);
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('nomina_periodos')) {
            return;
        }

        Schema::table('nomina_periodos', function (Blueprint $table) {
            if (Schema::hasColumn('nomina_periodos', 'comisiones_pagado_por')) {
                $table->dropColumn('comisiones_pagado_por');
            }
            if (Schema::hasColumn('nomina_periodos', 'comisiones_pagado_at')) {
                $table->dropColumn('comisiones_pagado_at');
            }
        });
    }
};
