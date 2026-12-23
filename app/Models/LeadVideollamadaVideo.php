<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * El video de una grabación de Recall de una videollamada (del closer o del diagnóstico web). Lo maneja
 * {@see \App\Services\VideoDeVideollamadaService}; el modelo sólo guarda datos y las constantes del ciclo de vida.
 */
class LeadVideollamadaVideo extends Model
{
    /** El bot todavía no terminó (o Recall no generó el video). */
    const ESTADO_ESPERANDO = 'esperando';

    /** El video está listo en Recall y espera su descarga. */
    const ESTADO_PENDIENTE = 'pendiente';

    /** Un job lo está bajando. */
    const ESTADO_DESCARGANDO = 'descargando';

    /** El archivo está en nuestro disco. */
    const ESTADO_LISTO = 'listo';

    /** La descarga falló o Recall ya borró el video. */
    const ESTADO_ERROR = 'error';

    /** El bot no grabó video. */
    const ESTADO_SIN_VIDEO = 'sin_video';

    /** El bot no existe en Recall: no se muestra. */
    const ESTADO_CANCELADO = 'cancelado';

    /** Origen: llamada del closer. */
    const ORIGEN_LLAMADA = 'llamada';

    /** Origen: videollamada de un diagnóstico web. */
    const ORIGEN_DIAGNOSTICO = 'diagnostico';

    /** Falta guardar la transcripción de la llamada. */
    const TRANSCRIPCION_PENDIENTE = 'pendiente';

    /** La transcripción ya quedó en la llamada. */
    const TRANSCRIPCION_GUARDADA = 'guardada';

    /** Recall no tiene transcripción. */
    const TRANSCRIPCION_SIN_TEXTO = 'sin_texto';

    /** La guarda otro circuito (diagnóstico). */
    const TRANSCRIPCION_NO_APLICA = 'no_aplica';

    /** Cola de `database` de los dos jobs (tiene su propio worker en el scheduler). */
    const COLA = 'videollamadas-video';

    /** @var string */
    protected $table = 'lead_videollamada_videos';

    /** @var array<int, string> Todo es escritura del servidor. */
    protected $guarded = [];

    /** @var array<string, string> */
    protected $casts = [
        'lead_id'                  => 'integer',
        'lead_call_id'             => 'integer',
        'diagnostico_grabacion_id' => 'integer',
        'bytes'                    => 'integer',
        'duracion_segundos'        => 'integer',
        'intentos'                 => 'integer',
        'intento'                  => 'integer',
        'esperar_desde'            => 'datetime',
        'grabado_at'               => 'datetime',
        'vence_at'                 => 'datetime',
        'proximo_intento_at'       => 'datetime',
        'encolado_at'              => 'datetime',
        'tomada_at'                => 'datetime',
        'listo_at'                 => 'datetime',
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
}
