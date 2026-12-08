<?php

namespace App\Models\Nomina;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class NominaPeriodoExclusion extends Model
{
    public const ENTIDAD_COMISION_DESCUENTO = 'comision_descuento';
    public const ENTIDAD_AJUSTE = 'ajuste';
    public const ENTIDAD_MERCANCIA = 'mercancia';
    public const ENTIDAD_PLAN = 'plan';
    public const ENTIDAD_ABONO_COMISION = 'abono_comision';
    public const ENTIDAD_ABONO_SUELDO = 'abono_sueldo';
    public const ENTIDAD_INASISTENCIA = 'inasistencia';
    public const ENTIDAD_HORA_EXTRA = 'hora_extra';
    public const ENTIDAD_OTRA_DEDUCCION = 'otra_deduccion';

    protected $table = 'nomina_periodo_exclusiones';

    protected $fillable = [
        'periodo_id',
        'entidad',
        'entidad_id',
        'usuario_id',
        'motivo',
    ];

    public function periodo(): BelongsTo
    {
        return $this->belongsTo(NominaPeriodo::class, 'periodo_id');
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'usuario_id');
    }
}
