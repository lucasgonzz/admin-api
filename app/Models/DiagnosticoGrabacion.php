<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Grabación de la videollamada de un diagnóstico web (misión diagnostico-embudo-propio, U4): el bot de Recall que entra a la reunión, la transcripción y
 * el resumen. La maneja `App\Services\Diagnostico\DiagnosticoGrabacionService`; esto es sólo el modelo con las constantes de su ciclo de vida.
 */
class DiagnosticoGrabacion extends Model
{
    /** El bot se dio de alta en Recall y todavía no entró a la videollamada. */
    const ESTADO_PROGRAMADO = 'programado';

    /** El bot está en la videollamada (en la sala de espera o grabando). */
    const ESTADO_EN_LA_LLAMADA = 'en_la_llamada';

    /** La videollamada terminó y se está bajando la transcripción y armando el resumen. */
    const ESTADO_PROCESANDO = 'procesando';

    /** Transcripción y resumen guardados. */
    const ESTADO_LISTA = 'lista';

    /** El bot no entró, se cayó o Recall no devolvió transcripción. */
    const ESTADO_ERROR = 'error';

    /** Lucas sacó al bot (o lo reemplazó por otro): no se procesa ni bloquea una grabación nueva. */
    const ESTADO_CANCELADO = 'cancelado';

    /** Estados en los que la grabación sigue en curso (no admite otra del mismo diagnóstico y el conciliador la mira). */
    const ESTADOS_EN_CURSO = [self::ESTADO_PROGRAMADO, self::ESTADO_EN_LA_LLAMADA, self::ESTADO_PROCESANDO];

    /** Estados desde los que se puede cancelar al bot (todavía no terminó la llamada). */
    const ESTADOS_CANCELABLES = [self::ESTADO_PROGRAMADO, self::ESTADO_EN_LA_LLAMADA];

    /** @var string */
    protected $table = 'diagnostico_grabaciones';

    /** @var array<int, string> Todo es escritura del servidor. */
    protected $guarded = [];

    /** @var array<string, string> */
    protected $casts = [
        'resumen'      => 'array',
        'join_at'      => 'datetime',
        'encolado_at'  => 'datetime',
        'tomada_at'    => 'datetime',
        'terminada_at' => 'datetime',
    ];

    /**
     * Requerido por la convención del proyecto para todo modelo nuevo: no expone relaciones para precargar.
     *
     * @param \Illuminate\Database\Eloquent\Builder $query
     *
     * @return void
     */
    public function scopeWithAll($query)
    {
    }

    /**
     * El diagnóstico al que pertenece la videollamada.
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     */
    public function cuestionario()
    {
        return $this->belongsTo(LeadCuestionario::class, 'lead_cuestionario_id');
    }
}
