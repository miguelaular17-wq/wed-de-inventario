<?php

namespace App\Models\Nomina;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class NominaComisionDescuento extends Model
{
    public const TIPOS = ['FALTANTE', 'PERDIDA', 'DANO', 'PRESTAMO', 'OTRO'];

    public const DECISION_PENDIENTE = 'PENDIENTE';

    public const DECISION_DESCONTAR = 'DESCONTAR';

    public const DECISION_NO_DESCONTAR = 'NO_DESCONTAR';

    public const DESTINO_NOMINA = 'NOMINA';

    public const DESTINO_COMISION = 'COMISION';

    protected $table = 'nomina_comision_descuentos';

    protected $fillable = [
        'empleado_id', 'fecha', 'tipo', 'monto', 'motivo', 'estado', 'decision', 'destino', 'periodo_id', 'created_by',
    ];

    protected $casts = [
        'fecha' => 'date',
        'monto' => 'decimal:2',
    ];

    public function empleado(): BelongsTo
    {
        return $this->belongsTo(NominaEmpleado::class, 'empleado_id');
    }

    public function creador(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function periodo(): BelongsTo
    {
        return $this->belongsTo(NominaPeriodo::class, 'periodo_id');
    }

    public function etiquetaDecision(): string
    {
        if ($this->decision === self::DECISION_DESCONTAR) {
            return match ($this->destino) {
                self::DESTINO_NOMINA => 'Descontar nómina',
                self::DESTINO_COMISION => 'Descontar comisión',
                default => 'Descontar',
            };
        }

        return match ($this->decision) {
            self::DECISION_NO_DESCONTAR => 'No descontar',
            self::DECISION_PENDIENTE => 'Por decidir',
            default => '—',
        };
    }

    public function esResta(): bool
    {
        return (float) $this->monto < 0;
    }

    /** Entrada o baja de la cuenta de faltante (lenguaje para historial). */
    public function etiquetaMovimiento(): string
    {
        return $this->esResta() ? 'Bajó de la cuenta' : 'Entró a la cuenta';
    }

    /**
     * Una sola frase que une decisión + estado, para no leer columnas sueltas.
     */
    public function etiquetaSituacion(): string
    {
        if ($this->estado === 'CANCELADO') {
            return 'Cancelado · no cuenta';
        }

        if ($this->esResta()) {
            return 'Ajuste · bajó el saldo';
        }

        if ($this->estado === 'APLICADO') {
            return match ($this->decision) {
                self::DECISION_NO_DESCONTAR => 'Cerrado sin descontar',
                self::DECISION_DESCONTAR => match ($this->destino) {
                    self::DESTINO_NOMINA => 'Ya descontado de nómina',
                    self::DESTINO_COMISION => 'Ya descontado de comisión',
                    default => 'Ya descontado',
                },
                default => 'Ya aplicado',
            };
        }

        return match ($this->decision) {
            self::DECISION_DESCONTAR => match ($this->destino) {
                self::DESTINO_NOMINA => 'Marcado · descontar de nómina',
                self::DESTINO_COMISION => 'Marcado · descontar de comisión',
                default => 'Marcado · a descontar',
            },
            self::DECISION_NO_DESCONTAR => 'Marcado · no descontar',
            default => 'En cuenta · por decidir',
        };
    }

    /** Clase CSS del badge de situación en el historial. */
    public function situacionClase(): string
    {
        if ($this->estado === 'CANCELADO') {
            return 'fc-sit--cancelado';
        }
        if ($this->esResta()) {
            return 'fc-sit--ajuste';
        }
        if ($this->estado === 'APLICADO') {
            return $this->decision === self::DECISION_NO_DESCONTAR
                ? 'fc-sit--sin-descuento'
                : 'fc-sit--aplicado';
        }
        if ($this->decision === self::DECISION_DESCONTAR) {
            return 'fc-sit--marcado';
        }
        if ($this->decision === self::DECISION_NO_DESCONTAR) {
            return 'fc-sit--sin-descuento';
        }

        return 'fc-sit--cuenta';
    }

    /**
     * Nota legible: quita el prefijo genérico “Faltante de caja” / “Ajuste (resta):”.
     */
    public function notaHistorial(): string
    {
        $motivo = trim((string) $this->motivo);
        if ($motivo === '') {
            return '';
        }

        $limpio = preg_replace('/^faltante\s+de\s+caja\s*[:|·\-–]?\s*/iu', '', $motivo) ?? $motivo;
        $limpio = preg_replace('/^ajuste\s*\(\s*resta\s*\)\s*:\s*/iu', '', trim($limpio)) ?? $limpio;
        $limpio = trim($limpio, " \t\n\r\0\x0B|:·\-–");

        return $limpio;
    }

    public function tieneDestino(): bool
    {
        return in_array($this->destino, [self::DESTINO_NOMINA, self::DESTINO_COMISION], true);
    }

    public function puedeDecidir(): bool
    {
        return $this->tipo === 'FALTANTE'
            && $this->estado === 'PENDIENTE'
            && in_array($this->decision, [self::DECISION_PENDIENTE, self::DECISION_DESCONTAR, self::DECISION_NO_DESCONTAR, null], true);
    }
}
