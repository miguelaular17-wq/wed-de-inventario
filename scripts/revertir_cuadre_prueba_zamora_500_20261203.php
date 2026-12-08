<?php

/**
 * Revierte el TRF $500 de prueba en ZAMORA CAJA ADMON (cuadre #140548, 2026-12-03).
 * No había pago Suite de $500 ni movimiento de tesorería ligado.
 *
 *   php scripts/revertir_cuadre_prueba_zamora_500_20261203.php
 *   php scripts/revertir_cuadre_prueba_zamora_500_20261203.php --apply
 */

declare(strict_types=1);

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

$apply = in_array('--apply', $argv ?? [], true);
$cuadreId = 140548;
$connName = 'produccion';

config(['database.default' => $connName]);
DB::purge($connName);
DB::reconnect($connName);
DB::setDefaultConnection($connName);

$db = DB::connection($connName);

echo ($apply ? "=== APPLY PRODUCCIÓN ===\n" : "=== DRY-RUN PRODUCCIÓN (pasa --apply para escribir) ===\n");
echo 'DB host='.(string) config("database.connections.{$connName}.host").PHP_EOL;

$cuadre = $db->selectOne('SELECT * FROM inventario_v2.cuadres_caja WHERE id = ?', [$cuadreId]);
if (! $cuadre) {
    fwrite(STDERR, "No se encontró el cuadre #{$cuadreId}.\n");
    exit(1);
}

echo "Cuadre #{$cuadre->id} {$cuadre->sede} {$cuadre->codigo_caja} fecha={$cuadre->fecha_cierre} usuario={$cuadre->usuario} estado={$cuadre->estado_tesoreria}\n";
echo "obs={$cuadre->observacion_tesoreria}\n\n";

$pagos = $db->select('SELECT * FROM inventario_v2.cuadre_caja_pagos WHERE cuadre_caja_id = ? ORDER BY id', [$cuadreId]);
echo "Pagos:\n";
foreach ($pagos as $p) {
    echo "  #{$p->id} {$p->codigo_metodo} {$p->forma_pago} ingresos={$p->ingresos} usd={$p->ingresos_usd}\n";
}

$trf500 = null;
foreach ($pagos as $p) {
    if (strtoupper((string) $p->codigo_metodo) === 'TRF' && abs((float) $p->ingresos_usd - 500.0) < 0.51) {
        $trf500 = $p;
        break;
    }
}

if (! $trf500) {
    fwrite(STDERR, "No hay línea TRF ≈ \$500 en este cuadre (¿ya revertido?).\n");
    exit(1);
}

$detalles = $db->select('
    SELECT d.id, d.movimiento_id, d.moneda, d.monto
    FROM inventario_v2.tesoreria_caja_movimiento_detalles d
    WHERE d.cuadre_caja_id = ?
', [$cuadreId]);
echo "\nDetalles tesorería ligados: ".count($detalles).PHP_EOL;
foreach ($detalles as $d) {
    echo "  detalle #{$d->id} mov={$d->movimiento_id} {$d->moneda} {$d->monto}\n";
}

if (! $apply) {
    echo "\nSin cambios. Con --apply: borra el TRF \$500, deja el cuadre pendiente y anota la observación.\n";
    exit(0);
}

if ($detalles !== []) {
    fwrite(STDERR, "Hay movimientos de tesorería ligados; no se aplica automático. Revísalos a mano.\n");
    exit(1);
}

$admin = $db->selectOne("SELECT id FROM inventario_v2.users WHERE role = 'admin' ORDER BY id LIMIT 1")
    ?? $db->selectOne('SELECT id FROM inventario_v2.users ORDER BY id LIMIT 1');

$db->transaction(function () use ($db, $cuadre, $trf500, $admin, $cuadreId) {
    echo "Eliminando pago #{$trf500->id} TRF \$500...\n";
    $db->delete('DELETE FROM inventario_v2.cuadre_caja_pagos WHERE id = ?', [$trf500->id]);

    $obs = trim((string) ($cuadre->observacion_tesoreria ?? ''));
    $nota = 'Revertido TRF $500 de prueba (script 2026-12-08)';
    $nuevaObs = $obs === '' ? $nota : $obs.' | '.$nota;

    $db->update('
        UPDATE inventario_v2.cuadres_caja
        SET estado_tesoreria = ?,
            motivo_cierre = NULL,
            conciliado_at = NULL,
            conciliado_por = NULL,
            reabierto_at = NOW(),
            reabierto_por = ?,
            observacion_tesoreria = ?,
            updated_at = NOW()
        WHERE id = ?
    ', ['pendiente', $admin->id ?? null, $nuevaObs, $cuadreId]);
});

$quedan = $db->selectOne('SELECT COUNT(*)::int AS n FROM inventario_v2.cuadre_caja_pagos WHERE cuadre_caja_id = ?', [$cuadreId]);
$fresh = $db->selectOne('SELECT estado_tesoreria, observacion_tesoreria FROM inventario_v2.cuadres_caja WHERE id = ?', [$cuadreId]);
echo "\nTras apply: pagos restantes={$quedan->n} estado={$fresh->estado_tesoreria}\n";
echo "Listo.\n";
