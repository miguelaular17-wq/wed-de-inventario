<?php

namespace App\Services;

use Illuminate\Support\Collection;

class RequisicionExportService
{
    public function sedesOrigen(string $sedeLocal): array
    {
        return collect(config('inventario.sedes_stock'))
            ->reject(fn (string $s) => $s === $sedeLocal)
            ->values()
            ->all();
    }

    public function previewExportRows(
        Collection $ventasRows,
        string $sedeOrigenDisplay,
        string $sedeLocal,
        bool $incluirParcial = false,
        string $categoria = 'Todas',
        string $subcategoria = 'Todas',
        array $excludeCategories = [],
        array $excludeCodes = [],
    ): Collection {
        return $this->getFilteredRequisitionRows(
            $ventasRows,
            $sedeOrigenDisplay,
            $sedeLocal,
            $incluirParcial,
            $categoria,
            $subcategoria,
            $excludeCategories,
            $excludeCodes,
        )
        ->map(fn (array $r) => [
            'codigo' => $this->normalizarCodigo($r['cod_centro']),
            'producto' => $r['producto'],
            'categoria' => $r['categoria'] ?? '—',
            'subcategoria' => $r['subcategoria'] ?? '—',
            'opc' => $r['opc'] ?? '—',
            'cantidad' => $r['cantidad'],
        ]);
    }

    public function buildExport(
        Collection $ventasRows,
        string $sedeOrigenDisplay,
        string $sedeLocal,
        bool $incluirParcial = false,
        string $categoria = 'Todas',
        string $subcategoria = 'Todas',
        array $excludeCategories = [],
        array $excludeCodes = [],
    ): Collection {
        return $this->getFilteredRequisitionRows(
            $ventasRows,
            $sedeOrigenDisplay,
            $sedeLocal,
            $incluirParcial,
            $categoria,
            $subcategoria,
            $excludeCategories,
            $excludeCodes,
        )
        ->map(fn (array $r) => [
            'codigo' => $this->normalizarCodigo($r['cod_centro']),
            'unidad' => 'UND',
            'cantidad' => $r['cantidad'],
            'producto' => $r['producto'],
        ]);
    }

    private function getFilteredRequisitionRows(
        Collection $ventasRows,
        string $sedeOrigenDisplay,
        string $sedeLocal,
        bool $incluirParcial = false,
        string $categoria = 'Todas',
        string $subcategoria = 'Todas',
        array $excludeCategories = [],
        array $excludeCodes = [],
    ): Collection {
        if ($sedeOrigenDisplay === 'Todas') {
            $allRows = collect();
            $sedes = $this->sedesOrigen($sedeLocal);
            foreach ($sedes as $s) {
                $display = config('inventario.display.'.$s, $s);
                $rows = $this->getFilteredRequisitionRowsSingle(
                    $ventasRows,
                    $display,
                    $sedeLocal,
                    $incluirParcial,
                    $categoria,
                    $subcategoria,
                    $excludeCategories,
                    $excludeCodes
                );
                $allRows = $allRows->concat($rows);
            }
            return $allRows;
        }

        return $this->getFilteredRequisitionRowsSingle(
            $ventasRows,
            $sedeOrigenDisplay,
            $sedeLocal,
            $incluirParcial,
            $categoria,
            $subcategoria,
            $excludeCategories,
            $excludeCodes
        );
    }

    private function getFilteredRequisitionRowsSingle(
        Collection $ventasRows,
        string $sedeOrigenDisplay,
        string $sedeLocal,
        bool $incluirParcial = false,
        string $categoria = 'Todas',
        string $subcategoria = 'Todas',
        array $excludeCategories = [],
        array $excludeCodes = [],
    ): Collection {
        $sedeOrigen = $this->resolveSedeKeyInternal($sedeOrigenDisplay);
        if (! $sedeOrigen) {
            return collect();
        }

        $display = config('inventario.display.'.$sedeOrigen, $sedeOrigen);
        $excludeCodes = array_values(array_unique(array_filter(
            array_map(fn ($codigo) => $this->normalizarCodigo($codigo), $excludeCodes),
            fn (string $codigo) => $codigo !== ''
        )));

        return $ventasRows
            ->filter(fn (array $r) => ($r['accion'] ?? '') === 'HACER REQUISICION')
            ->filter(function (array $r) use ($categoria, $excludeCategories) {
                $value = (string) ($r['categoria'] ?? '');
                if ($categoria !== 'Todas') {
                    return $value === $categoria;
                }

                return $excludeCategories === [] || ! in_array($value, $excludeCategories, true);
            })
            ->filter(function (array $r) use ($subcategoria) {
                if ($subcategoria === 'Todas') {
                    return true;
                }

                return (string) ($r['subcategoria'] ?? '') === $subcategoria;
            })
            ->filter(function (array $r) use ($display, $incluirParcial) {
                $opc = (string) ($r['opc'] ?? '');
                if ($incluirParcial) {
                    return str_contains($opc, $display);
                }

                return $opc === $display;
            })
            ->filter(function (array $r) use ($excludeCodes) {
                if ($excludeCodes === []) {
                    return true;
                }

                return ! in_array(
                    $this->normalizarCodigo($r['cod_centro'] ?? ''),
                    $excludeCodes,
                    true
                );
            })
            ->map(function (array $r) use ($sedeOrigen) {
                $nec = (int) ($r['sugerido_nec'] ?? 0);
                $exc = (int) ($r['excedentes'][$sedeOrigen] ?? 0);

                if ($nec <= 0 || $exc <= 0) {
                    return null;
                }

                $r['cantidad'] = $exc >= $nec ? $nec : $exc;

                return $r;
            })
            ->filter()
            ->filter(fn (array $r) => $r['cantidad'] > 0)
            ->values();
    }

    public function toCsv(Collection $lines, string $delimiter = ';'): string
    {
        if ($delimiter === '') {
            $delimiter = ';';
        }

        $out = implode($delimiter, ['codigo', 'unidad', 'cantidad'])."\n";
        foreach ($lines as $line) {
            $out .= implode($delimiter, [
                (string) $line['codigo'],
                (string) $line['unidad'],
                (string) ((int) $line['cantidad']),
            ])."\n";
        }

        return $out;
    }

    /**
     * Separador del CSV según la sede que descarga (sede local), no el origen.
     * Virtudes: coma. Cualquier otra sede: punto y coma, incluso si el archivo es de Virtudes.
     */
    public function csvDelimiterForSede(?string $sedeLocal): string
    {
        $key = strtoupper(trim((string) $sedeLocal));
        $label = strtoupper((string) config('inventario.display.'.$key, $key));

        if ($key === 'VIRTUDES' || str_contains($key, 'VIRTUD') || str_contains($label, 'VIRTUD')) {
            return ',';
        }

        return ';';
    }

    /**
     * Las dos versiones del mismo archivo: punto y coma y coma.
     *
     * @return array{punto_y_coma: string, coma: string}
     */
    public function csvPair(Collection $lines): array
    {
        return [
            'punto_y_coma' => $this->toCsv($lines, ';'),
            'coma' => $this->toCsv($lines, ','),
        ];
    }

    public function notaSeparadores(): string
    {
        return implode("\n", [
            'Este paquete trae dos versiones de cada requisición.',
            '',
            'Los archivos que terminan en _separador_punto_y_coma.csv separan las columnas con punto y coma (;).',
            'Los archivos que terminan en _separador_coma.csv separan las columnas con coma (,).',
            '',
        ]);
    }

    public function resolveSedeKey(string $displayOrKey): ?string
    {
        return $this->resolveSedeKeyInternal($displayOrKey);
    }

    public function codigoExport(mixed $codigo): string
    {
        return $this->normalizarCodigo($codigo);
    }

    private function resolveSedeKeyInternal(string $displayOrKey): ?string
    {
        foreach (config('inventario.display', []) as $key => $label) {
            if (strcasecmp($label, $displayOrKey) === 0 || strcasecmp($key, $displayOrKey) === 0) {
                return $key;
            }
        }

        return null;
    }

    private function normalizarCodigo(mixed $codigo): string
    {
        return trim(explode('/', (string) $codigo)[0]);
    }
}
