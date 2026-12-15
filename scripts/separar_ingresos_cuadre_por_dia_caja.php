<?php
/**
 * Separa ingresos CUADRE_SEDE que juntan varios fecha_cierre en un ingreso por día de caja.
 * Mantiene varias cajas del MISMO día juntas. La fecha de libro (arqueo) no cambia.
 *
 *   php scripts/separar_ingresos_cuadre_por_dia_caja.php
 *   php scripts/separar_ingresos_cuadre_por_dia_caja.php --apply
 */

declare(strict_types=1);

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

$apply = in_array('--apply', $argv, true);

$pass = null;
foreach (file(__DIR__.'/../.env') as $l) {
    if (str_starts_with(trim($l), 'SYNC_DESKTOP_DB_PASSWORD=')) {
        $pass = trim(explode('=', $l, 2)[1], " \t\n\r\"'");
        break;
    }
}

$pdo = new PDO(
    'pgsql:host='.env('SYNC_DESKTOP_DB_HOST', 'aws-1-us-east-2.pooler.supabase.com')
        .';port='.env('SYNC_DESKTOP_DB_PORT', '6543')
        .';dbname='.env('SYNC_DESKTOP_DB_DATABASE', 'postgres')
        .';sslmode=require',
    env('SYNC_DESKTOP_DB_USER', 'postgres.hbhqbmzixgcvxkilwsau'),
    $pass,
    [PDO::ATTR_EMULATE_PREPARES => true, PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);
$S = 'inventario_v2';

function q(PDO $pdo, string $sql, array $params = []): array
{
    $st = $pdo->prepare($sql);
    $st->execute($params);

    return $st->fetchAll(PDO::FETCH_ASSOC);
}

echo 'Modo: '.($apply ? 'APPLY' : 'DRY-RUN')."\n";

// Padres con más de una fecha_cierre distinta entre sus detalles
$padres = q($pdo, "
    SELECT m.id, m.caja_id, m.fecha::text AS fecha, m.referencia, m.monto, m.moneda_divisa, m.user_id, m.sede,
           COUNT(DISTINCT c.fecha_cierre::date) AS n_dias,
           COUNT(d.id) AS n_det
    FROM {$S}.tesoreria_caja_movimientos m
    JOIN {$S}.tesoreria_caja_movimiento_detalles d ON d.movimiento_id = m.id
    LEFT JOIN {$S}.cuadres_caja c ON c.id = d.cuadre_caja_id
    WHERE m.origen = 'cuadre_diario'
    GROUP BY m.id
    HAVING COUNT(DISTINCT c.fecha_cierre::date) > 1
    ORDER BY m.fecha DESC, m.id DESC
");

echo 'Padres con varios días de caja: '.count($padres)."\n";
foreach (array_slice($padres, 0, 20) as $p) {
    echo "  #{$p['id']} libro=".substr($p['fecha'], 0, 10)." {$p['referencia']} monto={$p['monto']} dias={$p['n_dias']} det={$p['n_det']}\n";
}

// También normalizar referencias que usan fecha de libro en vez de fecha_cierre (un solo día)
$aNormalizar = q($pdo, "
    SELECT m.id, m.referencia, m.fecha::text AS fecha, m.sede, m.moneda_divisa,
           MIN(c.fecha_cierre::date)::text AS fecha_cierre,
           COUNT(d.id) AS n_det
    FROM {$S}.tesoreria_caja_movimientos m
    JOIN {$S}.tesoreria_caja_movimiento_detalles d ON d.movimiento_id = m.id
    JOIN {$S}.cuadres_caja c ON c.id = d.cuadre_caja_id
    WHERE m.origen = 'cuadre_diario'
      AND m.referencia LIKE 'CUADRE_SEDE:%'
    GROUP BY m.id
    HAVING COUNT(DISTINCT c.fecha_cierre::date) = 1
       AND MIN(c.fecha_cierre::date)::text <> split_part(m.referencia, ':', 2)
");
echo 'Referencias a alinear con fecha_cierre: '.count($aNormalizar)."\n";

if (! $apply) {
    echo "\nDry-run. Usa --apply para escribir en producción.\n";
    exit(0);
}

$creados = 0;
$borrados = 0;
$norm = 0;

foreach ($padres as $padre) {
    $pdo->beginTransaction();
    try {
        $detalles = q($pdo, "
            SELECT d.id, d.cuadre_caja_id, d.sede, d.codigo_caja, d.moneda, d.monto,
                   c.fecha_cierre::date::text AS fecha_cierre, c.sede AS sede_cuadre
            FROM {$S}.tesoreria_caja_movimiento_detalles d
            LEFT JOIN {$S}.cuadres_caja c ON c.id = d.cuadre_caja_id
            WHERE d.movimiento_id = ?
            ORDER BY c.fecha_cierre, d.id
        ", [(int) $padre['id']]);

        $porDia = [];
        foreach ($detalles as $d) {
            $fc = substr((string) ($d['fecha_cierre'] ?: $padre['fecha']), 0, 10);
            $porDia[$fc][] = $d;
        }

        $esBs = $padre['moneda_divisa'] === null || $padre['moneda_divisa'] === '';
        $fechaLibro = substr($padre['fecha'], 0, 10);

        foreach ($porDia as $fechaCierre => $dets) {
            $suma = round(array_sum(array_map(fn ($d) => (float) $d['monto'], $dets)), 2);
            if ($suma < 0.01) {
                continue;
            }
            $n = count($dets);
            $label = $n === 1 ? '1 caja' : $n.' cajas';
            $dia = date('d/m/Y', strtotime($fechaCierre));
            $sede = strtoupper(trim((string) ($dets[0]['sede_cuadre'] ?: $dets[0]['sede'] ?: $padre['sede']))) ?: null;
            $moneda = strtoupper((string) ($dets[0]['moneda'] ?: ($esBs ? 'VES' : 'USD')));
            $concepto = "Efectivo contado · Total sede ({$label}) · Del {$dia}";
            $ref = 'CUADRE_SEDE:'.$fechaCierre.':'.($sede ?: 'SIN_SEDE').':'.$moneda;

            $st = $pdo->prepare("
                INSERT INTO {$S}.tesoreria_caja_movimientos
                    (caja_id, tipo, origen, fecha, monto, moneda_divisa, concepto, referencia, sede, user_id, created_at, updated_at)
                VALUES (?, 'ingreso', 'cuadre_diario', ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())
                RETURNING id
            ");
            $st->execute([
                (int) $padre['caja_id'],
                $fechaLibro,
                $suma,
                $esBs ? null : ($padre['moneda_divisa'] ?: 'USD'),
                $concepto,
                $ref,
                $sede,
                $padre['user_id'],
            ]);
            $nuevoId = (int) $st->fetchColumn();
            $creados++;

            $ids = array_map(fn ($d) => (int) $d['id'], $dets);
            $in = implode(',', $ids);
            $pdo->exec("UPDATE {$S}.tesoreria_caja_movimiento_detalles SET movimiento_id = {$nuevoId}, updated_at = NOW() WHERE id IN ({$in})");
        }

        $pdo->exec('DELETE FROM '.$S.'.tesoreria_caja_movimientos WHERE id = '.(int) $padre['id']);
        $borrados++;
        $pdo->commit();
        echo "OK separado #{$padre['id']} → ".count($porDia)." ingresos\n";
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

foreach ($aNormalizar as $m) {
    $fc = substr($m['fecha_cierre'], 0, 10);
    $sede = strtoupper(trim((string) $m['sede'])) ?: 'SIN_SEDE';
    $moneda = ($m['moneda_divisa'] === null || $m['moneda_divisa'] === '') ? 'VES' : 'USD';
    $ref = 'CUADRE_SEDE:'.$fc.':'.$sede.':'.$moneda;
    $dia = date('d/m/Y', strtotime($fc));
    $n = (int) $m['n_det'];
    $label = $n === 1 ? '1 caja' : $n.' cajas';
    $concepto = "Efectivo contado · Total sede ({$label}) · Del {$dia}";
    $st = $pdo->prepare("
        UPDATE {$S}.tesoreria_caja_movimientos
        SET referencia = ?, concepto = ?, updated_at = NOW()
        WHERE id = ?
    ");
    $st->execute([$ref, $concepto, (int) $m['id']]);
    $norm++;
}

// Recalcular saldos
foreach (q($pdo, "SELECT id FROM {$S}.tesoreria_cajas") as $c) {
    $saldo = (float) q($pdo, "
        SELECT COALESCE(SUM(CASE WHEN tipo='ingreso' THEN monto ELSE -monto END),0) AS s
        FROM {$S}.tesoreria_caja_movimientos WHERE caja_id = ?
    ", [(int) $c['id']])[0]['s'];
    $pdo->prepare("UPDATE {$S}.tesoreria_cajas SET saldo = ?, updated_at = NOW() WHERE id = ?")
        ->execute([round($saldo, 2), (int) $c['id']]);
}

echo "\nCreados: {$creados} · Padres borrados: {$borrados} · Refs normalizadas: {$norm}\n";
echo "Listo.\n";
