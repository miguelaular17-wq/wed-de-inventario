<?php

namespace App\Services\Cashea;

use Illuminate\Support\Facades\DB;
use RuntimeException;
use Shuchkin\SimpleXLSX;
use ZipArchive;

/**
 * Lee el Excel de Edición masiva de Cashea (una hoja por categoría),
 * cruza cada fila con inventario local por SKU/código o nombre
 * y escribe solo la columna Stock sobre una copia del archivo original
 * (misma estructura, estilos y hojas).
 */
class CasheaStockExcelService
{
    /**
     * @return array{filas: list<array<string,mixed>>, hojas: list<string>, totales: array<string,int>}
     */
    public function revisar(string $path, ?string $sede = null): array
    {
        $xlsx = SimpleXLSX::parse($path);
        if (! $xlsx) {
            throw new RuntimeException(SimpleXLSX::parseError() ?: 'No se pudo leer el Excel de Cashea.');
        }

        $catalogo = $this->cargarCatalogo();
        $filas = [];
        $hojas = [];

        foreach ($xlsx->sheetNames() as $idx => $nombreHoja) {
            if ($this->esHojaInstrucciones((string) $nombreHoja)) {
                continue;
            }
            $hojas[] = (string) $nombreHoja;
            $rows = $xlsx->rows($idx);
            $meta = $this->detectarColumnas($rows);
            if ($meta === null) {
                continue;
            }

            for ($r = $meta['header'] + 1; $r < count($rows); $r++) {
                $row = $rows[$r];
                $id = $row[$meta['id']] ?? null;
                if ($id === null || $id === '' || ! is_numeric($id)) {
                    continue;
                }
                $sku = trim((string) ($row[$meta['sku']] ?? ''));
                $titulo = trim((string) ($row[$meta['titulo']] ?? ''));
                $stockCashea = $this->entero($row[$meta['stock']] ?? 0);
                $match = $this->buscarProducto($sku, $titulo, $catalogo);
                $stockLocal = $match ? $this->stockDe($match['producto_id'], $sede) : null;
                $nuevo = $match ? max(0, (int) $stockLocal) : $stockCashea;
                $cambia = $match && $nuevo !== $stockCashea;

                $filas[] = [
                    'hoja' => (string) $nombreHoja,
                    'fila_excel' => $r + 1,
                    'id_cashea' => (string) $id,
                    'sku' => $sku,
                    'titulo' => $titulo,
                    'stock_cashea' => $stockCashea,
                    'stock_nuevo' => $nuevo,
                    'cambia' => $cambia,
                    'match' => $match['via'] ?? null,
                    'codigo_local' => $match['codigo'] ?? null,
                    'nombre_local' => $match['nombre'] ?? null,
                    'producto_id' => $match['producto_id'] ?? null,
                    'estado' => $match ? ($cambia ? 'actualizar' : 'igual') : 'sin_match',
                    'manual' => false,
                    // match automático original (para poder deshacer una asignación manual)
                    'auto' => $match,
                    // datos originales para regenerar el Excel
                    'row' => $row,
                    'cols' => $meta,
                ];
            }
        }

        $totales = $this->totalesDe($filas);

        return compact('filas', 'hojas', 'totales');
    }

    /**
     * @param  list<array<string,mixed>>  $filas
     * @return array{total:int,actualizar:int,igual:int,sin_match:int}
     */
    public function totalesDe(array $filas): array
    {
        return [
            'total' => count($filas),
            'actualizar' => count(array_filter($filas, fn ($f) => $f['estado'] === 'actualizar')),
            'igual' => count(array_filter($filas, fn ($f) => $f['estado'] === 'igual')),
            'sin_match' => count(array_filter($filas, fn ($f) => $f['estado'] === 'sin_match')),
        ];
    }

    /**
     * Asigna a mano un producto local a una fila (toma su stock de la sede elegida).
     * Con $productoId = null vuelve al match automático original (o a "sin match").
     *
     * @param  array<string,mixed>  $fila
     * @return array<string,mixed> fila actualizada
     */
    public function asignar(array $fila, ?int $productoId, ?string $sede): array
    {
        if ($productoId === null) {
            $match = $fila['auto'] ?? null;
            $manual = false;
        } else {
            $p = DB::table('productos')
                ->where('id', $productoId)
                ->where('activo', true)
                ->first(['id', 'codigo', 'nombre']);
            if (! $p) {
                throw new RuntimeException('El producto elegido no existe o está inactivo.');
            }
            $match = $this->hit($p, 'manual');
            $manual = true;
        }

        $stockCashea = (int) $fila['stock_cashea'];
        $nuevo = $match ? max(0, $this->stockDe((int) $match['producto_id'], $sede)) : $stockCashea;
        $cambia = $match && $nuevo !== $stockCashea;

        $fila['match'] = $match['via'] ?? null;
        $fila['codigo_local'] = $match['codigo'] ?? null;
        $fila['nombre_local'] = $match['nombre'] ?? null;
        $fila['producto_id'] = $match['producto_id'] ?? null;
        $fila['stock_nuevo'] = $nuevo;
        $fila['cambia'] = $cambia;
        $fila['estado'] = $match ? ($cambia ? 'actualizar' : 'igual') : 'sin_match';
        $fila['manual'] = $manual;

        return $fila;
    }

    /**
     * Busca productos locales por código o nombre (todas las palabras) para asignarlos a mano.
     *
     * @return list<array{id:int,codigo:string,nombre:string,stock:int}>
     */
    public function buscarProductos(string $q, ?string $sede, int $limite = 15): array
    {
        $q = trim($q);
        if (mb_strlen($q) < 2) {
            return [];
        }

        $query = DB::table('productos')
            ->where('activo', true)
            ->where(fn ($w) => $w->where('oculto', false)->orWhereNull('oculto'));

        $palabras = preg_split('/\s+/', mb_strtoupper($q, 'UTF-8'), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        foreach (array_slice($palabras, 0, 6) as $w) {
            $like = '%'.$w.'%';
            $query->where(fn ($x) => $x
                ->whereRaw('UPPER(codigo) LIKE ?', [$like])
                ->orWhereRaw('UPPER(nombre) LIKE ?', [$like]));
        }

        $rows = $query->orderBy('nombre')->limit($limite)->get(['id', 'codigo', 'nombre']);
        if ($rows->isEmpty()) {
            return [];
        }

        $stocks = DB::table('stock_actual')
            ->whereIn('producto_id', $rows->pluck('id')->all())
            ->when($sede, fn ($s) => $s->whereRaw('UPPER(sede) = ?', [mb_strtoupper(trim((string) $sede), 'UTF-8')]))
            ->groupBy('producto_id')
            ->selectRaw('producto_id, SUM(existencia) as total')
            ->pluck('total', 'producto_id');

        return $rows->map(fn ($p) => [
            'id' => (int) $p->id,
            'codigo' => (string) $p->codigo,
            'nombre' => (string) $p->nombre,
            'stock' => max(0, (int) ($stocks[$p->id] ?? 0)),
        ])->all();
    }

    /**
     * Copia el Excel original y solo reemplaza los valores de la columna Stock.
     * No recrea hojas ni toca estilos, imágenes ni demás columnas.
     *
     * @param  list<array<string,mixed>>  $filas  resultado de revisar()
     */
    public function generarExcel(string $originalPath, array $filas): string
    {
        if (! is_file($originalPath)) {
            throw new RuntimeException('No está el Excel original de la revisión.');
        }

        $tmp = tempnam(sys_get_temp_dir(), 'cashea_stock_');
        if ($tmp === false) {
            throw new RuntimeException('No se pudo crear archivo temporal.');
        }
        $out = $tmp.'.xlsx';
        @unlink($tmp);
        if (! @copy($originalPath, $out)) {
            throw new RuntimeException('No se pudo copiar el Excel original.');
        }

        $porHoja = [];
        foreach ($filas as $f) {
            if (($f['estado'] ?? '') !== 'actualizar') {
                continue;
            }
            $hoja = (string) $f['hoja'];
            $col = (int) ($f['cols']['stock'] ?? -1);
            $row = (int) ($f['fila_excel'] ?? 0);
            if ($col < 0 || $row < 1) {
                continue;
            }
            $porHoja[$hoja][] = [
                'cell' => $this->colLetter($col).$row,
                'valor' => (int) $f['stock_nuevo'],
            ];
        }

        if ($porHoja === []) {
            $bin = file_get_contents($out) ?: '';
            @unlink($out);

            return $bin;
        }

        $zip = new ZipArchive;
        if ($zip->open($out) !== true) {
            @unlink($out);
            throw new RuntimeException('No se pudo abrir el Excel para editar el stock.');
        }

        try {
            $sheetFiles = $this->mapaHojasWorksheet($zip);
            foreach ($porHoja as $nombreHoja => $celdas) {
                $relPath = $sheetFiles[$nombreHoja] ?? null;
                if ($relPath === null) {
                    continue;
                }
                $xmlPath = 'xl/'.$relPath;
                $xml = $zip->getFromName($xmlPath);
                if ($xml === false) {
                    continue;
                }
                foreach ($celdas as $c) {
                    $xml = $this->reemplazarValorCelda($xml, $c['cell'], $c['valor']);
                }
                $zip->deleteName($xmlPath);
                $zip->addFromString($xmlPath, $xml);
            }
        } finally {
            $zip->close();
        }

        $bin = file_get_contents($out) ?: '';
        @unlink($out);

        return $bin;
    }

    /**
     * @return array<string, string> nombre hoja => worksheets/sheetN.xml
     */
    private function mapaHojasWorksheet(ZipArchive $zip): array
    {
        $wb = $zip->getFromName('xl/workbook.xml');
        $rels = $zip->getFromName('xl/_rels/workbook.xml.rels');
        if ($wb === false || $rels === false) {
            return [];
        }

        $ridToTarget = [];
        if (preg_match_all('/<Relationship[^>]+>/', $rels, $tags)) {
            foreach ($tags[0] as $tag) {
                if (! preg_match('/Id="(rId\d+)"/', $tag, $id)) {
                    continue;
                }
                if (! preg_match('/Target="([^"]+)"/', $tag, $tg)) {
                    continue;
                }
                if (! str_contains($tg[1], 'worksheets/')) {
                    continue;
                }
                $ridToTarget[$id[1]] = ltrim($tg[1], '/');
            }
        }

        $out = [];
        if (preg_match_all('/<sheet[^>]+>/', $wb, $sheets)) {
            foreach ($sheets[0] as $tag) {
                if (! preg_match('/name="([^"]+)"/', $tag, $nm)) {
                    continue;
                }
                if (! preg_match('/r:id="(rId\d+)"/', $tag, $rid)) {
                    continue;
                }
                $target = $ridToTarget[$rid[1]] ?? null;
                if ($target) {
                    $out[html_entity_decode($nm[1], ENT_QUOTES | ENT_XML1)] = $target;
                }
            }
        }

        return $out;
    }

    private function reemplazarValorCelda(string $xml, string $cellRef, int $valor): string
    {
        $ref = preg_quote($cellRef, '/');
        // Celda con valor: <c r="I6" s="61"><v>5</v></c> (o t="s")
        $pattern = '/<c r="'.$ref.'"([^>]*)>(?:<v>[^<]*<\/v>|<is>.*?<\/is>)*<\/c>/s';
        if (preg_match($pattern, $xml)) {
            return preg_replace_callback($pattern, function (array $m) use ($cellRef, $valor) {
                $attrs = preg_replace('/\s*t="[^"]*"/', '', $m[1]) ?? $m[1];

                return '<c r="'.$cellRef.'"'.$attrs.'><v>'.$valor.'</v></c>';
            }, $xml, 1) ?? $xml;
        }

        // Celda vacía solo con estilo: <c r="I6" s="61"/>
        $empty = '/<c r="'.$ref.'"([^>]*)\/>/';
        if (preg_match($empty, $xml)) {
            return preg_replace_callback($empty, function (array $m) use ($cellRef, $valor) {
                $attrs = preg_replace('/\s*t="[^"]*"/', '', $m[1]) ?? $m[1];

                return '<c r="'.$cellRef.'"'.$attrs.'><v>'.$valor.'</v></c>';
            }, $xml, 1) ?? $xml;
        }

        // Si no existe la celda, insertarla al final de la fila <row r="N" ...>
        $rowNum = (int) preg_replace('/\D+/', '', $cellRef);
        if ($rowNum < 1) {
            return $xml;
        }
        $rowPat = '/(<row r="'.$rowNum.'"[^>]*>)(.*?)(<\/row>)/s';
        if (! preg_match($rowPat, $xml, $m)) {
            return $xml;
        }
        $nuevo = $m[1].$m[2].'<c r="'.$cellRef.'"><v>'.$valor.'</v></c>'.$m[3];

        return preg_replace($rowPat, $nuevo, $xml, 1) ?? $xml;
    }

    private function colLetter(int $index0): string
    {
        $n = $index0 + 1;
        $s = '';
        while ($n > 0) {
            $n--;
            $s = chr(65 + ($n % 26)).$s;
            $n = intdiv($n, 26);
        }

        return $s;
    }

    private function esHojaInstrucciones(string $nombre): bool
    {
        $u = mb_strtoupper(trim($nombre), 'UTF-8');

        return $u === '' || str_contains($u, 'INSTRUCC');
    }

    /**
     * @param  list<list<mixed>>  $rows
     * @return array{header:int,id:int,sku:int,stock:int,titulo:int,estado?:int,descripcion?:int,marca?:int,modelo?:int,variante?:int,precio?:int}|null
     */
    private function detectarColumnas(array $rows): ?array
    {
        foreach ($rows as $i => $row) {
            $map = [];
            foreach ($row as $c => $v) {
                $key = $this->normHeader((string) $v);
                if ($key !== '') {
                    $map[$key] = (int) $c;
                }
            }
            if (! isset($map['SKU'], $map['STOCK'])) {
                continue;
            }
            $titulo = $map['TITULO DE LA PUBLICACION'] ?? $map['TITULO'] ?? $map['NOMBRE'] ?? null;
            $id = $map['ID PRODUCTO'] ?? $map['ID'] ?? null;
            if ($titulo === null || $id === null) {
                continue;
            }

            return array_filter([
                'header' => $i,
                'id' => $id,
                'sku' => $map['SKU'],
                'stock' => $map['STOCK'],
                'titulo' => $titulo,
                'estado' => $map['ESTADO'] ?? null,
                'descripcion' => $map['DESCRIPCION'] ?? null,
                'marca' => $map['MARCA'] ?? null,
                'modelo' => $map['MODELO'] ?? null,
                'variante' => $map['VARIANTE'] ?? null,
                'precio' => $map['PRECIO USD'] ?? $map['PRECIO (USD)'] ?? $map['PRECIO'] ?? null,
            ], fn ($v) => $v !== null);
        }

        return null;
    }

    private function normHeader(string $v): string
    {
        $s = mb_strtoupper(trim($v), 'UTF-8');
        $s = strtr($s, ['Á' => 'A', 'É' => 'E', 'Í' => 'I', 'Ó' => 'O', 'Ú' => 'U', 'Ü' => 'U', 'Ñ' => 'N']);
        $s = preg_replace('/\s+/', ' ', $s) ?? $s;

        return trim($s);
    }

    /**
     * @return array{by_codigo: array<string, object>, by_norm: array<string, object>, all: list<object>}
     */
    private function cargarCatalogo(): array
    {
        $all = DB::table('productos')
            ->where('activo', true)
            ->where(fn ($q) => $q->where('oculto', false)->orWhereNull('oculto'))
            ->get(['id', 'codigo', 'nombre']);

        $byCodigo = [];
        $byNorm = [];
        foreach ($all as $p) {
            $codigo = trim((string) $p->codigo);
            if ($codigo === '') {
                continue;
            }
            $byCodigo[$codigo] = $p;
            $byCodigo[mb_strtoupper($codigo, 'UTF-8')] = $p;
            $norm = $this->normCodigo($codigo);
            if ($norm !== '') {
                $byNorm[$norm] = $p;
            }
        }

        return ['by_codigo' => $byCodigo, 'by_norm' => $byNorm, 'all' => $all->all()];
    }

    /**
     * @param  array{by_codigo: array<string, object>, by_norm: array<string, object>, all: list<object>}  $cat
     * @return array{producto_id:int,codigo:string,nombre:string,via:string}|null
     */
    private function buscarProducto(string $sku, string $titulo, array $cat): ?array
    {
        $sku = trim($sku);
        $candidatos = array_values(array_filter(array_unique([
            $sku,
            preg_replace('/\s+/', '', $sku) ?? $sku,
            explode(' ', $sku)[0] ?? '',
        ])));

        foreach ($candidatos as $c) {
            if ($c === '') {
                continue;
            }
            if (isset($cat['by_codigo'][$c])) {
                return $this->hit($cat['by_codigo'][$c], 'sku');
            }
            $up = mb_strtoupper($c, 'UTF-8');
            if (isset($cat['by_codigo'][$up])) {
                return $this->hit($cat['by_codigo'][$up], 'sku');
            }
            $norm = $this->normCodigo($c);
            if ($norm !== '' && isset($cat['by_norm'][$norm])) {
                return $this->hit($cat['by_norm'][$norm], 'sku_norm');
            }
        }

        // Código local que contiene el SKU (o al revés) con suficiente longitud para evitar falsos.
        foreach ($candidatos as $c) {
            $norm = $this->normCodigo($c);
            if (strlen($norm) < 6) {
                continue;
            }
            $mejor = null;
            $mejorLen = 0;
            foreach ($cat['by_norm'] as $localNorm => $p) {
                if (strlen($localNorm) < 6) {
                    continue;
                }
                $hit = false;
                if (str_ends_with($localNorm, $norm) || str_starts_with($localNorm, $norm)) {
                    $hit = true;
                } elseif (strlen($norm) >= 8 && str_contains($localNorm, $norm)) {
                    $hit = true;
                } elseif (strlen($localNorm) >= 8 && (str_ends_with($norm, $localNorm) || str_contains($norm, $localNorm))) {
                    $hit = true;
                }
                if ($hit && strlen($norm) > $mejorLen) {
                    $mejor = $p;
                    $mejorLen = strlen($norm);
                }
            }
            if ($mejor) {
                return $this->hit($mejor, 'sku_parcial');
            }
        }

        $tituloUp = mb_strtoupper(trim($titulo), 'UTF-8');
        if (mb_strlen($tituloUp) < 12) {
            return null;
        }

        // Solo nombres casi exactos (evita cruzar consolas/impresoras por palabras sueltas).
        $tituloCompact = preg_replace('/\s+/', ' ', $tituloUp) ?? $tituloUp;
        foreach ($cat['all'] as $p) {
            $nom = preg_replace('/\s+/', ' ', mb_strtoupper(trim((string) $p->nombre), 'UTF-8')) ?? '';
            if ($nom === '' || mb_strlen($nom) < 12) {
                continue;
            }
            if ($nom === $tituloCompact) {
                return $this->hit($p, 'nombre');
            }
            // El título de Cashea empieza por el nombre local (o al revés) con buena longitud.
            if (str_starts_with($tituloCompact, $nom) || str_starts_with($nom, $tituloCompact)) {
                return $this->hit($p, 'nombre');
            }
        }

        return null;
    }

    /** @param  object{id:int|string,codigo:string,nombre:string}  $p */
    private function hit(object $p, string $via): array
    {
        return [
            'producto_id' => (int) $p->id,
            'codigo' => (string) $p->codigo,
            'nombre' => (string) $p->nombre,
            'via' => $via,
        ];
    }

    private function stockDe(int $productoId, ?string $sede): int
    {
        $q = DB::table('stock_actual')
            ->where('producto_id', $productoId);
        if ($sede) {
            $q->whereRaw('UPPER(sede) = ?', [mb_strtoupper(trim($sede), 'UTF-8')]);
        }

        return (int) $q->sum('existencia');
    }

    private function normCodigo(string $codigo): string
    {
        $s = preg_replace('/\s+/', '', trim($codigo)) ?? '';
        if ($s !== '' && ctype_digit($s)) {
            return ltrim($s, '0') ?: '0';
        }

        return mb_strtoupper($s, 'UTF-8');
    }

    private function entero(mixed $v): int
    {
        if (is_int($v) || is_float($v)) {
            return max(0, (int) round((float) $v));
        }
        $s = trim((string) $v);
        $s = str_replace([' ', ','], ['', '.'], $s);
        if ($s === '' || ! is_numeric($s)) {
            return 0;
        }

        return max(0, (int) round((float) $s));
    }
}
