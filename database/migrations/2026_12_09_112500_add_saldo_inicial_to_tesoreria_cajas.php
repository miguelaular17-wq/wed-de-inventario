<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('tesoreria_cajas')) {
            return;
        }

        Schema::table('tesoreria_cajas', function (Blueprint $table) {
            if (! Schema::hasColumn('tesoreria_cajas', 'saldo_inicial')) {
                $table->decimal('saldo_inicial', 15, 2)->default(0)->after('saldo');
            }
            if (! Schema::hasColumn('tesoreria_cajas', 'saldo_inicial_eur')) {
                $table->decimal('saldo_inicial_eur', 15, 2)->default(0)->after('saldo_inicial');
            }
            if (! Schema::hasColumn('tesoreria_cajas', 'fecha_corte')) {
                $table->date('fecha_corte')->nullable()->after('saldo_inicial_eur');
            }
        });

        $corte = '2026-12-09';

        // Asegurar las dos cajas principales y fijar saldos iniciales al cierre del 2026-12-08.
        DB::table('tesoreria_cajas')
            ->where('codigo', 'CAJA_BS')
            ->update([
                'saldo_inicial' => 53549.00,
                'saldo_inicial_eur' => 0.00,
                'fecha_corte' => $corte,
            ]);

        DB::table('tesoreria_cajas')
            ->where('codigo', 'CAJA_USD')
            ->update([
                'saldo_inicial' => 30054.00,
                'saldo_inicial_eur' => 60.00,
                'fecha_corte' => $corte,
            ]);

        // Recalcular saldo actual = saldo_inicial + movimientos desde fecha_corte (excluyendo viejos).
        if (Schema::hasTable('tesoreria_caja_movimientos')) {
            $cajas = DB::table('tesoreria_cajas')->get();
            foreach ($cajas as $caja) {
                $q = DB::table('tesoreria_caja_movimientos')
                    ->where('caja_id', $caja->id)
                    ->where(function ($w) {
                        $w->whereNull('origen')
                            ->orWhere('origen', '!=', 'cobranza')
                            ->orWhereNotNull('validado_at');
                    });
                if ($caja->fecha_corte) {
                    $q->whereDate('fecha', '>=', $caja->fecha_corte);
                }
                $movs = $q->selectRaw("SUM(CASE WHEN tipo = 'ingreso' THEN monto ELSE -monto END) AS neto")->first();
                $neto = (float) ($movs->neto ?? 0);
                $base = (float) ($caja->saldo_inicial ?? 0) + (float) ($caja->saldo_inicial_eur ?? 0);
                DB::table('tesoreria_cajas')
                    ->where('id', $caja->id)
                    ->update(['saldo' => round($base + $neto, 2)]);
            }
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('tesoreria_cajas')) {
            return;
        }

        Schema::table('tesoreria_cajas', function (Blueprint $table) {
            foreach (['fecha_corte', 'saldo_inicial_eur', 'saldo_inicial'] as $col) {
                if (Schema::hasColumn('tesoreria_cajas', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
