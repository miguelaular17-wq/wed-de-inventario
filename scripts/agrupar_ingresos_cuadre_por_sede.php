<?php
/**
 * Agrupa movimientos origen cuadre_diario: UN ingreso por (caja_id, fecha_cierre, sede, moneda).
 * Varias cajas del mismo día de caja se suman; días distintos NO se juntan aunque
 * el arqueo haya sido el mismo día (fecha del movimiento en libro).
 *
 * Uso:
 *   php scripts/agrupar_ingresos_cuadre_por_sede.php          (dry-run)
 *   php scripts/agrupar_ingresos_cuadre_por_sede.php --apply  (aplica en produccion)
 */

require __DIR__.'/../vendor/autoload.php';
$app = require_once __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

$apply = in_array('--apply', $argv, true);
$conn = DB::connection('produccion');

echo 'Modo: '.($apply ? 'APPLY (produccion)' : 'DRY-RUN')."\n";

$detalles = $conn->table('inventario_v2.tesoreria_caja_movimiento_detalles as d')
    ->join('inventario_v2.tesoreria_caja_movimientos as m', 'm.id', '=', 'd.movimiento_id')
    ->leftJoin('inventario_v2.cuadres_caja as c', 'c.id', '=', 'd.cuadre_caja_id')
    ->join('inventario_v2.tesoreria_cajas as ca', 'ca.id', '=', 'm.caja_id')
    ->where('m.origen', 'cuadre_diario')
    ->select([
        'd.id as detalle_id',
        'd.movimiento_id',
        'd.cuadre_caja_id',
        'd.moneda',
        'd.monto',
        'd.sede as det_sede',
        'm.caja_id',
        'm.fecha',
        'm.user_id',
        'm.sede as mov_sede',
        'ca.moneda as caja_moneda',
        'c.sede as cuadre_sede',
        'c.fecha_cierre',
    ])
    ->orderBy('m.fecha')
    ->orderBy('m.id')
    ->get();

echo 'Detalles encontrados: '.$detalles->count()."\n";

// Agrupar por (caja_id, fecha_cierre, sede, moneda) — no por fecha de libro/arqueo
$grupos = [];
$movsOriginales = [];

foreach ($detalles as $d) {
    $movsOriginales[$d->movimiento_id] = true;
    $fechaLibro = substr((string) $d->fecha, 0, 10);
    $fechaCierre = ! empty($d->fecha_cierre)
        ? substr((string) $d->fecha_cierre, 0, 10)
        : $fechaLibro;
    $sedeRaw = strtoupper(trim((string) ($d->cuadre_sede ?: $d->det_sede ?: $d->mov_sede ?: '')));
    $sedeKey = $sedeRaw !== '' ? $sedeRaw : 'SIN_SEDE';
    $moneda = strtoupper((string) ($d->moneda ?: ($d->caja_moneda === 'USD' ? 'USD' : 'VES')));
    $key = $d->caja_id.'|'.$fechaCierre.'|'.$sedeKey.'|'.$moneda;

    if (! isset($grupos[$key])) {
        $grupos[$key] = [
            'caja_id' => (int) $d->caja_id,
            'fecha' => $fechaLibro,
            'fecha_cierre' => $fechaCierre,
            'sede' => $sedeKey,
            'moneda' => $moneda,
            'caja_moneda' => (string) $d->caja_moneda,
            'user_id' => $d->user_id,
            'detalles' => [],
            'monto' => 0.0,
        ];
    }

    $grupos[$key]['detalles'][] = $d;
    $grupos[$key]['monto'] = round($grupos[$key]['monto'] + (float) $d->monto, 2);
    // Conservar la fecha de libro más reciente del grupo (día en que entró a tesorería).
    if ($fechaLibro > $grupos[$key]['fecha']) {
        $grupos[$key]['fecha'] = $fechaLibro;
    }
}

echo 'Movimientos originales con detalles: '.count($movsOriginales)."\n";
echo 'Grupos por sede resultantes: '.count($grupos)."\n";

if (! $apply) {
    $sample = array_slice(array_values($grupos), -10);
    foreach ($sample as $g) {
        $n = count($g['detalles']);
        echo sprintf(
            "  libro=%s | caja=%s | %-12s | %s | %2d cajas | %10.2f\n",
            $g['fecha'],
            $g['fecha_cierre'],
            $g['sede'],
            $g['moneda'],
            $n,
            $g['monto']
        );
    }
    echo "\nDry-run listo. Ejecuta con --apply para aplicar.\n";
    exit(0);
}

$creados = 0;
$eliminados = 0;

$conn->transaction(function () use ($conn, $grupos, $movsOriginales, &$creados, &$eliminados) {
    $now = now()->format('Y-m-d H:i:s');
    $nuevosIds = [];

    foreach ($grupos as $g) {
        if ($g['monto'] < 0.01) {
            continue;
        }
        $n = count($g['detalles']);
        $labelCajas = $n === 1 ? '1 caja' : $n.' cajas';
        $dia = date('d/m/Y', strtotime($g['fecha_cierre']));
        $concepto = 'Efectivo contado · Total sede ('.$labelCajas.') · Del '.$dia;
        $referencia = 'CUADRE_SEDE:'.$g['fecha_cierre'].':'.$g['sede'].':'.$g['moneda'];

        $movId = $conn->table('inventario_v2.tesoreria_caja_movimientos')->insertGetId([
            'caja_id' => $g['caja_id'],
            'tipo' => 'ingreso',
            'origen' => 'cuadre_diario',
            'fecha' => $g['fecha'],
            'monto' => $g['monto'],
            'moneda_divisa' => $g['caja_moneda'] === 'VES' ? null : 'USD',
            'concepto' => $concepto,
            'referencia' => $referencia,
            'sede' => $g['sede'] === 'SIN_SEDE' ? null : $g['sede'],
            'user_id' => $g['user_id'],
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $detIds = array_map(fn ($d) => (int) $d->detalle_id, $g['detalles']);
        $conn->table('inventario_v2.tesoreria_caja_movimiento_detalles')
            ->whereIn('id', $detIds)
            ->update([
                'movimiento_id' => $movId,
                'sede' => $g['sede'],
                'updated_at' => $now,
            ]);

        $nuevosIds[$movId] = true;
        $creados++;
    }

    // Borrar los movimientos originales que quedaron sin detalles
    $idsBorrar = array_diff(array_keys($movsOriginales), array_keys($nuevosIds));
    if ($idsBorrar !== []) {
        $eliminados = $conn->table('inventario_v2.tesoreria_caja_movimientos')
            ->whereIn('id', $idsBorrar)
            ->delete();
    }

    // Recalcular saldos de cajas
    $cajas = $conn->table('inventario_v2.tesoreria_cajas')->get();
    foreach ($cajas as $caja) {
        $ing = (float) $conn->table('inventario_v2.tesoreria_caja_movimientos')
            ->where('caja_id', $caja->id)->where('tipo', 'ingreso')->sum('monto');
        $egr = (float) $conn->table('inventario_v2.tesoreria_caja_movimientos')
            ->where('caja_id', $caja->id)->where('tipo', 'egreso')->sum('monto');
        $conn->table('inventario_v2.tesoreria_cajas')->where('id', $caja->id)->update([
            'saldo' => round($ing - $egr, 2),
            'updated_at' => $now,
        ]);
    }
});

echo "Aplicado: {$creados} ingresos por sede creados, {$eliminados} movimientos individuales reemplazados.\n";
