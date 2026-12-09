<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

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
}
