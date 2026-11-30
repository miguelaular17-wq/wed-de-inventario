<?php

namespace App\Models\Nomina;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Ajuste de nómina de una quincena: bonos/deducciones + TXT complementario. */
class NominaPeriodoAjuste extends Model
{
    protected $table = 'nomina_periodo_ajustes';

    protected $fillable = [
        'periodo_id',
        'motivo',
        'fecha_pago',
        'tasa_bcv',
        'created_by',
    ];

    protected $casts = [
        'fecha_pago' => 'date',
        'tasa_bcv' => 'decimal:4',
    ];

    public function periodo(): BelongsTo
    {
        return $this->belongsTo(NominaPeriodo::class, 'periodo_id');
    }

    public function lineas(): HasMany
    {
        return $this->hasMany(NominaPeriodoAjusteLinea::class, 'ajuste_id');
    }

    public function creador(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
