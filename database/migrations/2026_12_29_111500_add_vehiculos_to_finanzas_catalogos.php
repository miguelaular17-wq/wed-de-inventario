<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Pasa a Configuración de Finanzas las placas que ya se usaban en los egresos. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('finanzas_catalogos') || ! Schema::hasColumn('flujo_cajas', 'placa_vehiculo')) {
            return;
        }
        $clave = fn ($p) => preg_replace('/[\s\-]+/u', '', mb_strtoupper((string) $p, 'UTF-8'));
        $vistas = DB::table('finanzas_catalogos')->where('tipo', 'vehiculo')->pluck('nombre')->mapWithKeys(fn ($p) => [$clave($p) => true])->all();

        $placas = DB::table('flujo_cajas')->whereNotNull('placa_vehiculo')->distinct()->pluck('placa_vehiculo');
        foreach ($placas as $placa) {
            $placa = mb_strtoupper(trim(preg_replace('/\s+/u', ' ', (string) $placa)), 'UTF-8');
            $k = $clave($placa);
            if ($k === '' || isset($vistas[$k]) || mb_strlen($placa) > 40) {
                continue;
            }
            $vistas[$k] = true;
            DB::table('finanzas_catalogos')->insert([
                'tipo' => 'vehiculo', 'nombre' => $placa, 'banco' => '', 'categoria' => '',
                'activo' => true, 'origen' => 'historial', 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('finanzas_catalogos')) {
            DB::table('finanzas_catalogos')->where('tipo', 'vehiculo')->where('origen', 'historial')->delete();
        }
    }
};
