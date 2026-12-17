<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Schema;

class TesoreriaCaja extends Model
{
    public const CODIGO_BS = 'CAJA_BS';

    public const CODIGO_USD = 'CAJA_USD';

    protected $table = 'tesoreria_cajas';

    protected $fillable = ['codigo', 'nombre', 'moneda', 'saldo', 'saldo_inicial', 'saldo_inicial_eur', 'fecha_corte', 'orden'];

    protected $casts = [
        'saldo' => 'float',
        'saldo_inicial' => 'float',
        'saldo_inicial_eur' => 'float',
        'fecha_corte' => 'date',
        'orden' => 'integer',
    ];

    public function movimientos(): HasMany
    {
        return $this->hasMany(TesoreriaCajaMovimiento::class, 'caja_id')->orderByDesc('fecha')->orderByDesc('id');
    }

    public function esBolivares(): bool
    {
        return $this->moneda === 'VES' || $this->codigo === self::CODIGO_BS;
    }

    public function simbolo(): string
    {
        return $this->esBolivares() ? 'Bs.' : '$';
    }

    public function formatoSaldo(): string
    {
        $n = number_format((float) $this->saldo, 2, ',', '.');

        return $this->esBolivares() ? 'Bs. '.$n : '$'.$n;
    }

    /** Recalcula y guarda el saldo desde saldo_inicial + movimientos >= fecha_corte. */
    public function recalcularSaldo(): float
    {
        $q = TesoreriaCajaMovimiento::query()
            ->where('caja_id', $this->id)
            ->where(function ($w) {
                $w->whereNull('origen')
                    ->orWhere('origen', '!=', TesoreriaCajaMovimiento::ORIGEN_COBRANZA)
                    ->orWhereNotNull('validado_at');
            });

        if ($this->fecha_corte) {
            $q->whereDate('fecha', '>=', $this->fecha_corte->toDateString());
        }

        $row = $q->selectRaw("SUM(CASE WHEN tipo = ? THEN monto ELSE -monto END) AS neto", [TesoreriaCajaMovimiento::INGRESO])
            ->first();

        $base = (float) ($this->saldo_inicial ?? 0) + ($this->esBolivares() ? 0.0 : (float) ($this->saldo_inicial_eur ?? 0));
        $nuevo = round($base + (float) ($row->neto ?? 0), 2);
        $this->update(['saldo' => $nuevo]);

        return $nuevo;
    }

    /** @return array{USD: float, EUR: float} */
    public function saldosDivisa(): array
    {
        if ($this->esBolivares()) {
            return ['USD' => 0.0, 'EUR' => 0.0];
        }

        $q = TesoreriaCajaMovimiento::query()
            ->where('caja_id', $this->id)
            ->where(function ($w) {
                $w->whereNull('origen')
                    ->orWhere('origen', '!=', TesoreriaCajaMovimiento::ORIGEN_COBRANZA)
                    ->orWhereNotNull('validado_at');
            });

        if ($this->fecha_corte) {
            $q->whereDate('fecha', '>=', $this->fecha_corte->toDateString());
        }

        $rows = $q->selectRaw("COALESCE(moneda_divisa, 'USD') as moneda, tipo, SUM(monto) as total")
            ->groupByRaw("COALESCE(moneda_divisa, 'USD'), tipo")
            ->get();

        $out = [
            'USD' => round((float) ($this->saldo_inicial ?? 0), 2),
            'EUR' => round((float) ($this->saldo_inicial_eur ?? 0), 2),
        ];
        foreach ($rows as $row) {
            $moneda = strtoupper((string) $row->moneda) === 'EUR' ? 'EUR' : 'USD';
            $signo = $row->tipo === TesoreriaCajaMovimiento::INGRESO ? 1 : -1;
            $out[$moneda] = round($out[$moneda] + $signo * (float) $row->total, 2);
        }

        return $out;
    }

    public function formatoSaldoDivisas(): string
    {
        $s = $this->saldosDivisa();
        $usd = number_format($s['USD'], 2, ',', '.');
        $eur = number_format($s['EUR'], 2, ',', '.');

        return '$'.$usd.' · €'.$eur;
    }

    // ---------------------------------------------------------------------
    // Cierre diario: congela el saldo del día; lo que cerró hoy abre mañana.
    // ---------------------------------------------------------------------

    /** @var array{0: bool, 1: ?string}|null memo de fechaCerradaHasta() */
    private ?array $cerradaHastaMemo = null;

    public function cierres(): HasMany
    {
        return $this->hasMany(TesoreriaCajaCierre::class, 'caja_id')->orderByDesc('fecha')->orderByDesc('id');
    }

    public function olvidarCierres(): void
    {
        $this->cerradaHastaMemo = null;
    }

    /** Último día cerrado (Y-m-d) o null si nunca se ha cerrado. */
    public function fechaCerradaHasta(): ?string
    {
        if ($this->cerradaHastaMemo !== null) {
            return $this->cerradaHastaMemo[1];
        }
        $fecha = null;
        if (Schema::hasTable('tesoreria_caja_cierres')) {
            $max = TesoreriaCajaCierre::query()->vigentes()->where('caja_id', $this->id)->max('fecha');
            $fecha = $max ? substr((string) $max, 0, 10) : null;
        }
        $this->cerradaHastaMemo = [true, $fecha];

        return $fecha;
    }

    /** ¿Ese día ya está cerrado (no se puede tocar)? */
    public function diaCerrado(\DateTimeInterface|string|null $fecha): bool
    {
        if ($fecha === null || $fecha === '') {
            return false;
        }
        $dia = $fecha instanceof \DateTimeInterface ? $fecha->format('Y-m-d') : substr((string) $fecha, 0, 10);
        $hasta = $this->fechaCerradaHasta();

        return $hasta !== null && $dia <= $hasta;
    }

    /**
     * Fecha con la que se registra lo que llega solo (arqueos, cobranza validada): hoy, o el día
     * siguiente al último cierre si hoy ya se cerró. Así nunca cae dentro de un día congelado.
     */
    public function fechaLibroMinima(): string
    {
        $hoy = now()->toDateString();
        $hasta = $this->fechaCerradaHasta();
        if ($hasta !== null && $hoy <= $hasta) {
            return Carbon::parse($hasta)->addDay()->toDateString();
        }

        return $hoy;
    }

    /**
     * Ingresos y egresos válidos (cobranza solo si ya está validada) entre dos fechas, por moneda.
     * `P` = moneda principal de la caja (Bs o USD); `EUR` solo en la caja de divisas.
     *
     * @return array{P: array{ing: float, egr: float}, EUR: array{ing: float, egr: float}}
     */
    public function sumasPeriodo(?string $desde, ?string $hasta): array
    {
        $q = TesoreriaCajaMovimiento::query()
            ->where('caja_id', $this->id)
            ->where(function ($w) {
                $w->whereNull('origen')
                    ->orWhere('origen', '!=', TesoreriaCajaMovimiento::ORIGEN_COBRANZA)
                    ->orWhereNotNull('validado_at');
            });
        if ($this->fecha_corte) {
            $q->whereDate('fecha', '>=', $this->fecha_corte->toDateString());
        }
        if ($desde) {
            $q->whereDate('fecha', '>=', $desde);
        }
        if ($hasta) {
            $q->whereDate('fecha', '<=', $hasta);
        }

        $out = ['P' => ['ing' => 0.0, 'egr' => 0.0], 'EUR' => ['ing' => 0.0, 'egr' => 0.0]];
        $rows = $q->selectRaw("COALESCE(moneda_divisa, 'USD') AS md, tipo, SUM(monto) AS total")
            ->groupByRaw("COALESCE(moneda_divisa, 'USD'), tipo")
            ->get();
        foreach ($rows as $r) {
            $k = (! $this->esBolivares() && strtoupper((string) $r->md) === 'EUR') ? 'EUR' : 'P';
            $out[$k][$r->tipo === TesoreriaCajaMovimiento::INGRESO ? 'ing' : 'egr'] += (float) $r->total;
        }

        return $out;
    }

    /**
     * Cómo quedaría el cierre del día `$fecha`: saldo con el que abre el periodo (el cierre anterior),
     * lo que entró y salió, y el saldo final. Todo se calcula de los movimientos reales.
     *
     * @return array{desde: ?string, saldo_inicial: float, ingresos: float, egresos: float, saldo_final: float, saldo_inicial_eur: float, ingresos_eur: float, egresos_eur: float, saldo_final_eur: float}
     */
    public function calcularCierre(string $fecha): array
    {
        $ultimo = $this->fechaCerradaHasta();
        $desde = $ultimo ? Carbon::parse($ultimo)->addDay()->toDateString() : null;

        $prev = $desde
            ? $this->sumasPeriodo(null, Carbon::parse($desde)->subDay()->toDateString())
            : ['P' => ['ing' => 0.0, 'egr' => 0.0], 'EUR' => ['ing' => 0.0, 'egr' => 0.0]];
        $per = $this->sumasPeriodo($desde, $fecha);

        $baseP = (float) ($this->saldo_inicial ?? 0);
        $baseEur = $this->esBolivares() ? 0.0 : (float) ($this->saldo_inicial_eur ?? 0);

        $iniP = $baseP + $prev['P']['ing'] - $prev['P']['egr'];
        $iniEur = $baseEur + $prev['EUR']['ing'] - $prev['EUR']['egr'];

        return [
            'desde' => $desde ?? $this->fecha_corte?->toDateString(),
            'saldo_inicial' => round($iniP, 2),
            'ingresos' => round($per['P']['ing'], 2),
            'egresos' => round($per['P']['egr'], 2),
            'saldo_final' => round($iniP + $per['P']['ing'] - $per['P']['egr'], 2),
            'saldo_inicial_eur' => round($iniEur, 2),
            'ingresos_eur' => round($per['EUR']['ing'], 2),
            'egresos_eur' => round($per['EUR']['egr'], 2),
            'saldo_final_eur' => round($iniEur + $per['EUR']['ing'] - $per['EUR']['egr'], 2),
        ];
    }
}
