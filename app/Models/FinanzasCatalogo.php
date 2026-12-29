<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;

/**
 * Listas de Finanzas que se administran desde Configuración: tipos de gasto, beneficiarios y cuentas (banco + empresa).
 * Lo del código (config/finanzas_tipos_gasto.php, proveedores, cuentasBase()) sigue saliendo salvo que se desactive aquí;
 * lo agregado aquí se suma.
 */
class FinanzasCatalogo extends Model
{
    public const TIPO_GASTO = 'tipo_gasto';

    public const BENEFICIARIO = 'beneficiario';

    public const CUENTA = 'cuenta';

    /** nombre = placa; categoria = descripción opcional (marca, modelo…). */
    public const VEHICULO = 'vehiculo';

    public const CATEGORIAS_CUENTA = [
        'BANCA NACIONAL - ALTO Y MEDIANO MOVIMIENTO',
        'BANCA NACIONAL - BAJO MOVIMIENTO',
        'BANCA NACIONAL / TARJETAS MONEDA EXTRANJERA',
        'BANCA INTERNACIONAL / BILLETERAS',
        'TARJETAS INTERNACIONALES DE TERCEROS',
        self::CATEGORIA_CRUCE,
    ];

    /** Cuentas sin banco real: el dinero se cruza (entra y sale a la vez) y no pasa por la conciliación. */
    public const CATEGORIA_CRUCE = 'CUENTAS DE CRUCE';

    /** Banca en divisas (Panamá, Binance, Citizens…): sin tasa ni Bs; egreso → egreso_divisas. */
    public static function esBancaInternacional(?string $categoria): bool
    {
        $c = mb_strtoupper(trim((string) $categoria), 'UTF-8');

        return $c !== '' && str_contains($c, 'BANCA INTERNACIONAL');
    }

    /**
     * Categoría del catálogo por banco+titular (incluye cuentasBase + finanzas_catalogos).
     *
     * @return array<string, string> clave banco|titular => categoría
     */
    public static function mapaCategoriasCuenta(array $cuentasBase = []): array
    {
        static $cache = [];
        $key = md5(json_encode($cuentasBase) ?: '0');
        if (isset($cache[$key])) {
            return $cache[$key];
        }

        $map = [];
        foreach (self::combinarCuentas($cuentasBase) as $c) {
            $map[self::clave($c['banco'] ?? '', $c['titular'] ?? '')] = (string) ($c['categoria'] ?? '');
        }

        return $cache[$key] = $map;
    }

    /** Intl por categoria_cuenta o, si falta, por banco+titular del catálogo. */
    public static function esCuentaInternacional(
        ?string $categoriaCuenta,
        ?string $banco = null,
        ?string $titular = null,
        array $cuentasBase = []
    ): bool {
        if (self::esBancaInternacional($categoriaCuenta)) {
            return true;
        }
        if ($banco === null && $titular === null) {
            return false;
        }
        $map = self::mapaCategoriasCuenta($cuentasBase);

        return self::esBancaInternacional($map[self::clave($banco, $titular)] ?? null);
    }

    /** Secciones de cuentas_bancarias que usan Disponibilidad (las dos nacionales) y el reporte consolidado. */
    public const SECCIONES_REPORTE = [
        'BANCA NACIONAL - ALTO Y MEDIANO MOVIMIENTO' => 'Banca nacional (sale en Disponibilidad y en el reporte)',
        'BANCA NACIONAL - BAJO MOVIMIENTO' => 'Banca nacional · bajo movimiento (Disponibilidad y reporte)',
        'BANCA NACIONAL MONEDA EXTRANJERA - FONDOS OPERATIVOS' => 'Moneda extranjera · fondos operativos (reporte)',
        'BANCA NACIONAL MONEDA EXTRANJERA - FONDOS NO OPERATIVOS' => 'Moneda extranjera · fondos no operativos (reporte)',
        'BANCA INTERNACIONAL / BILLETERAS' => 'Banca internacional / billeteras (reporte)',
        'BANCA INTERNACIONAL - CUENTAS NO OPERATIVAS' => 'Banca internacional · no operativas (reporte)',
    ];

    public const SECCIONES_DISPONIBILIDAD = [
        'BANCA NACIONAL - ALTO Y MEDIANO MOVIMIENTO',
        'BANCA NACIONAL - BAJO MOVIMIENTO',
    ];

    /** Sección del reporte que corresponde a cada grupo del selector «Banco y Titular». */
    public const SECCION_POR_GRUPO = [
        'BANCA NACIONAL - ALTO Y MEDIANO MOVIMIENTO' => 'BANCA NACIONAL - ALTO Y MEDIANO MOVIMIENTO',
        'BANCA NACIONAL - BAJO MOVIMIENTO' => 'BANCA NACIONAL - BAJO MOVIMIENTO',
        'BANCA NACIONAL / TARJETAS MONEDA EXTRANJERA' => 'BANCA NACIONAL MONEDA EXTRANJERA - FONDOS OPERATIVOS',
        'BANCA INTERNACIONAL / BILLETERAS' => 'BANCA INTERNACIONAL / BILLETERAS',
    ];

    /**
     * Nombres cortos del reporte consolidado que ya salen en «Banco y Titular» con el nombre operativo.
     * Clave: banco|titular del reporte, plegado.
     *
     * @var array<string, string>
     */
    private const ALIAS_REPORTE = [
        'MERPANAMA|JOSEJEREZ' => 'MERCANTILPANAMA|JOSEJEREZ',
        'WELLSFARGO|INVDORAL' => 'WELLSFARGOINVESTMENT|DORAL',
        'AMERANT|INVDORAL' => 'AMERANTINVESTMENT|DORAL',
        'REGIONSBANK|INVDORAL' => 'REGIONSINVESTMENT|DORAL',
        'FIRSTHORIZON|INVDORAL' => 'FIRSTHORIZONINVESTMENT|DORAL',
        'CITIZENSMM|INVDORAL' => 'CITIZENSMONEYMARKET|DORAL',
        'CITIZENSCH|INVDORAL' => 'CITIZENSCHECKING|DORAL',
        'CITIZENSCH|NUNESSTORE' => 'CITIZENSCHECKING|NUNESSTORE',
        'CITIZENSSV|NUNESSTORE' => 'CITIZENSSAVINGS|NUNESSTORE',
        'BNCTIPOA|JOSEJEREZ' => 'BNC|TIPOAJOSEJEREZ',
        'BNCTIPOB|JOSEJEREZ' => 'BNC|TIPOBJOSEJEREZ',
        'TRJBNC|JOSEJEREZ' => 'BNC|TARJETAJOSEJEREZ',
        'BBVAUSD|JOSEJEREZ' => 'BBVA|JOSEJEREZUSD',
        'BBVAEUR|JOSEJEREZ' => 'BBVA|JOSEJEREZEUR',
        'TRJTESORO|JOSEJEREZ' => 'TESORO|TARJETAJOSEJEREZ',
    ];

    /** categoria_reporte de una cuenta que se quitó del reporte desde Configuración (no la lee ninguna sección). */
    public const SECCION_OCULTA = 'OCULTA DESDE CONFIGURACIÓN';

    protected $table = 'finanzas_catalogos';

    protected $fillable = ['tipo', 'nombre', 'banco', 'categoria', 'activo', 'origen', 'user_id', 'reporte_categoria', 'cuenta_bancaria_id'];

    protected $casts = ['activo' => 'boolean'];

    /**
     * Lleva la cuenta a cuentas_bancarias (Disponibilidad de Flujo de Caja y reporte consolidado) según la sección
     * elegida; si no tiene sección o está desactivada, la fila que creó deja de salir. Los saldos ya cargados se conservan.
     */
    public function sincronizarCuentaBancaria(?string $colorTc = null): void
    {
        if ($this->tipo !== self::CUENTA || ! Schema::hasTable('cuentas_bancarias')) {
            return;
        }
        $seccion = $this->activo ? $this->reporte_categoria : null;
        $cuenta = $this->cuenta_bancaria_id ? CuentaBancaria::query()->find($this->cuenta_bancaria_id) : null;

        if (! $seccion) {
            $cuenta?->update(['mostrar_en_principal' => false, 'categoria_reporte' => self::SECCION_OCULTA]);

            return;
        }

        $banco = mb_strtoupper(trim($this->banco), 'UTF-8');
        $titular = mb_strtoupper(trim($this->nombre), 'UTF-8');
        $cuenta ??= CuentaBancaria::query()
            ->whereRaw('UPPER(TRIM(banco)) = ? AND UPPER(TRIM(titular)) = ?', [$banco, $titular])
            ->where('categoria_reporte', $seccion)
            ->first();
        $datos = [
            'categoria_reporte' => $seccion,
            'mostrar_en_principal' => in_array($seccion, self::SECCIONES_DISPONIBILIDAD, true),
        ];
        if ($colorTc) {
            $datos['color_tc'] = $colorTc;
        }

        if ($cuenta) {
            $cuenta->update($datos);
        } else {
            $cuenta = CuentaBancaria::query()->create($datos + [
                'banco' => $banco,
                'titular' => $titular,
                'orden' => ((int) CuentaBancaria::query()->max('orden')) + 1,
            ]);
        }
        if ((int) $this->cuenta_bancaria_id !== (int) $cuenta->id) {
            $this->update(['cuenta_bancaria_id' => $cuenta->id]);
        }
    }

    /** Comparación sin mayúsculas ni espacios: «Grupo  JRZ» = «GRUPO JRZ». */
    public static function clave(?string ...$partes): string
    {
        return mb_strtoupper(preg_replace('/\s+/u', '', implode('|', array_map('strval', $partes))) ?? '', 'UTF-8');
    }

    /** «abc-123» = «ABC 123». */
    public static function clavePlaca(?string $placa): string
    {
        return str_replace('-', '', self::clave($placa));
    }

    /** Vehículos activos: placa => texto del selector. @return array<string, string> */
    public static function vehiculos(): array
    {
        $out = [];
        foreach (self::registros(self::VEHICULO)->where('activo', true) as $v) {
            $out[$v->nombre] = $v->categoria ? $v->nombre.' · '.$v->categoria : $v->nombre;
        }
        uksort($out, 'strnatcasecmp');

        return $out;
    }

    /** @return list<string> */
    public static function nombres(string $tipo): array
    {
        return self::registros($tipo)->where('activo', true)->pluck('nombre')->all();
    }

    /** @return array<string, true> claves de lo desactivado */
    private static function desactivados(string $tipo): array
    {
        return self::registros($tipo)->where('activo', false)
            ->mapWithKeys(fn ($c) => [$tipo === self::CUENTA ? self::clave($c->banco, $c->nombre, $c->categoria) : self::clave($c->nombre) => true])
            ->all();
    }

    private static function registros(string $tipo)
    {
        if (! Schema::hasTable('finanzas_catalogos')) {
            return collect();
        }

        return self::query()->where('tipo', $tipo)->orderBy('banco')->orderBy('nombre')->get();
    }

    /** Tipos de gasto del sistema (en su orden, sin los desactivados) y después los agregados. @return list<string> */
    public static function tiposGasto(): array
    {
        $fuera = self::desactivados(self::TIPO_GASTO);
        $base = array_values(array_filter(config('finanzas_tipos_gasto.tipos_gasto', []), fn ($t) => ! isset($fuera[self::clave($t)])));
        $enBase = array_flip(array_map(fn ($t) => self::clave($t), $base));
        $extra = array_values(array_filter(self::nombres(self::TIPO_GASTO), fn ($t) => ! isset($enBase[self::clave($t)])));
        usort($extra, 'strnatcasecmp');

        return array_values(array_merge($base, $extra));
    }

    /**
     * @param  list<array{banco: string, titular: string, categoria: string}>  $base  cuentas del sistema
     * @return list<array{banco: string, titular: string, categoria: string}>
     */
    public static function combinarCuentas(array $base): array
    {
        $fuera = self::desactivados(self::CUENTA);
        $out = [];
        $vistas = [];
        $activas = self::registros(self::CUENTA)->where('activo', true)
            ->map(fn ($c) => ['banco' => $c->banco, 'titular' => $c->nombre, 'categoria' => $c->categoria ?: self::CATEGORIAS_CUENTA[0]]);
        foreach ([...$base, ...$activas] as $c) {
            $k = self::clave($c['banco'], $c['titular'], $c['categoria']);
            if (isset($fuera[$k]) || isset($vistas[$k])) {
                continue;
            }
            $vistas[$k] = true;
            $out[] = $c;
        }

        foreach (self::cuentasDisponibilidadParaSelector($out) as $c) {
            $k = self::clave($c['banco'], $c['titular'], $c['categoria']);
            if (isset($fuera[$k]) || isset($vistas[$k])) {
                continue;
            }
            $vistas[$k] = true;
            $out[] = $c;
        }

        return $out;
    }

    /** Grupo de «Banco y Titular» que corresponde a la sección de Disponibilidad y reporte. */
    public static function grupoSelectorDesdeSeccion(?string $seccion): string
    {
        $s = mb_strtoupper(trim((string) $seccion), 'UTF-8');

        return match (true) {
            $s === 'BANCA NACIONAL - BAJO MOVIMIENTO' => 'BANCA NACIONAL - BAJO MOVIMIENTO',
            str_contains($s, 'TARJETAS INTERNACIONALES DE TERCEROS') => 'TARJETAS INTERNACIONALES DE TERCEROS',
            str_contains($s, 'BANCA INTERNACIONAL') || str_contains($s, 'INTERNACIONALES CERRADAS') => 'BANCA INTERNACIONAL / BILLETERAS',
            str_contains($s, 'MONEDA EXTRANJERA') || str_contains($s, 'TARJETAS') => 'BANCA NACIONAL / TARJETAS MONEDA EXTRANJERA',
            $s === self::CATEGORIA_CRUCE => self::CATEGORIA_CRUCE,
            default => self::CATEGORIAS_CUENTA[0],
        };
    }

    /**
     * Cuentas visibles en Disponibilidad y reporte que todavía no salen en «Banco y Titular».
     *
     * @param  list<array{banco: string, titular: string, categoria?: string}>  $ya
     * @return list<array{banco: string, titular: string, categoria: string}>
     */
    public static function cuentasDisponibilidadParaSelector(array $ya): array
    {
        if (! Schema::hasTable('cuentas_bancarias')) {
            return [];
        }

        $representadas = [];
        foreach ($ya as $c) {
            $representadas[self::claveBancoTitular($c['banco'] ?? '', $c['titular'] ?? $c['nombre'] ?? '')] = true;
        }

        $fuera = self::desactivados(self::CUENTA);
        $out = [];
        $filas = CuentaBancaria::query()->orderBy('orden')->orderBy('id')->get(['banco', 'titular', 'categoria_reporte']);
        foreach ($filas as $fila) {
            $seccion = (string) ($fila->categoria_reporte ?? '');
            if ($seccion === '' || $seccion === self::SECCION_OCULTA) {
                continue;
            }
            $grupo = self::grupoSelectorDesdeSeccion($seccion);
            if (isset($fuera[self::clave($fila->banco, $fila->titular, $grupo)])) {
                continue;
            }
            $clave = self::claveBancoTitular($fila->banco, $fila->titular);
            $alias = self::ALIAS_REPORTE[$clave] ?? null;
            if (isset($representadas[$clave]) || ($alias !== null && isset($representadas[$alias]))) {
                continue;
            }
            $representadas[$clave] = true;
            $out[] = ['banco' => $fila->banco, 'titular' => $fila->titular, 'categoria' => $grupo];
        }

        return $out;
    }

    /** Deja la cuenta en el selector de egresos, con el grupo de su sección. */
    public static function asegurarEnSelector(string $banco, string $titular, ?string $seccion, ?int $cuentaId = null, ?int $userId = null): void
    {
        if (! Schema::hasTable('finanzas_catalogos') || $seccion === null || $seccion === '' || $seccion === self::SECCION_OCULTA) {
            return;
        }

        $grupo = self::grupoSelectorDesdeSeccion($seccion);
        $clave = self::claveBancoTitular($banco, $titular);
        $ya = \App\Http\Controllers\FinanzasController::cuentasBase();
        foreach (self::registros(self::CUENTA)->where('activo', true) as $c) {
            $ya[] = ['banco' => $c->banco, 'titular' => $c->nombre];
        }
        foreach ($ya as $c) {
            if (self::claveBancoTitular($c['banco'], $c['titular']) === $clave) {
                return;
            }
        }

        $previo = self::query()->where('tipo', self::CUENTA)->get()
            ->first(fn (self $c) => self::clave($c->banco, $c->nombre, $c->categoria) === self::clave($banco, $titular, $grupo));
        if ($previo) {
            $previo->update([
                'activo' => true,
                'reporte_categoria' => $seccion,
                'cuenta_bancaria_id' => $cuentaId ?: $previo->cuenta_bancaria_id,
            ]);

            return;
        }

        self::query()->create([
            'tipo' => self::CUENTA,
            'banco' => $banco,
            'nombre' => $titular,
            'categoria' => $grupo,
            'activo' => true,
            'origen' => 'disponibilidad',
            'user_id' => $userId,
            'reporte_categoria' => $seccion,
            'cuenta_bancaria_id' => $cuentaId,
        ]);
    }

    /** Banco y titular sin mayúsculas, acentos, puntos ni el prefijo Grupo / L.S. */
    public static function claveBancoTitular(?string $banco, ?string $titular): string
    {
        $titular = self::plegar($titular);
        $titular = preg_replace('/^(GRUPO|LS)/', '', $titular) ?? $titular;

        return self::plegar($banco).'|'.$titular;
    }

    private static function plegar(?string $valor): string
    {
        $valor = mb_strtoupper(trim((string) $valor), 'UTF-8');
        $valor = strtr($valor, ['Á' => 'A', 'É' => 'E', 'Í' => 'I', 'Ó' => 'O', 'Ú' => 'U', 'Ü' => 'U', 'Ñ' => 'N']);
        $valor = str_replace(['.', ',', '(', ')'], '', $valor);

        return preg_replace('/\s+/u', '', $valor) ?? $valor;
    }

    /**
     * Beneficiarios del selector: proveedores del inventario y los de Configuración, sin los desactivados.
     *
     * @param  iterable<string>  $proveedores
     * @return list<string>
     */
    public static function beneficiarios(iterable $proveedores): array
    {
        $fuera = self::desactivados(self::BENEFICIARIO);
        $out = [];
        foreach ([...$proveedores, ...self::nombres(self::BENEFICIARIO)] as $n) {
            $k = self::clave($n);
            if ($k !== '' && ! isset($fuera[$k]) && ! isset($out[$k])) {
                $out[$k] = (string) $n;
            }
        }
        $lista = array_values($out);
        usort($lista, 'strnatcasecmp');

        return $lista;
    }
}
