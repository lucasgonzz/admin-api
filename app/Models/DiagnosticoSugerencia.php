<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Una sugerencia de respuesta de la IA para quien contestó el primer contacto del diagnóstico web (misión diagnostico-whatsapp-auto, 13/12/2026).
 *
 * La genera `App\Services\Diagnostico\DiagnosticoSugerenciaService` y Lucas la edita y la manda (o la descarta) desde la conversación del
 * diagnóstico: nunca sale sola. Esto es sólo el modelo con las constantes de su ciclo de vida.
 */
class DiagnosticoSugerencia extends Model
{
    /** La IA todavía la está armando (candado de 120 s contra pedidos dobles). */
    const ESTADO_GENERANDO = 'generando';

    /** Lista para que Lucas la edite y la mande. */
    const ESTADO_LISTA = 'lista';

    /** Lucas la mandó (con las ediciones que hizo). */
    const ESTADO_ENVIADA = 'enviada';

    /** Lucas la descartó. */
    const ESTADO_DESCARTADA = 'descartada';

    /** Otra más nueva ocupó su lugar. */
    const ESTADO_REEMPLAZADA = 'reemplazada';

    /** La IA falló (red, HTTP o JSON inválido). */
    const ESTADO_FALLIDA = 'fallida';

    /** Origen: la armó el comando de cada minuto al llegar la respuesta del lead. */
    const ORIGEN_AUTOMATICA = 'automatica';

    /** Origen: Lucas tocó «Sugerir respuesta». */
    const ORIGEN_MANUAL = 'manual';

    /**
     * Origen: la dejó la tarea diaria de seguimiento de Claude Code (`POST claude/diagnosticos/{id}/sugerencia`, misión diagnostico-martin-seguimiento,
     * 13/12/2026). El comando de cada minuto no la pisa mientras el lead no escriba de nuevo.
     */
    const ORIGEN_SEGUIMIENTO = 'seguimiento';

    /** @var string */
    protected $table = 'diagnostico_sugerencias';

    /** @var array<int, string> Todo es escritura del servidor. */
    protected $guarded = [];

    /** @var array<string, string> */
    protected $casts = [
        'burbujas'          => 'array',
        'advertencias'      => 'array',
        'burbujas_enviadas' => 'array',
        'decidida_at'       => 'datetime',
        'push_enviado_at'   => 'datetime',
    ];

    /**
     * Requerido por la convención del proyecto para todo modelo nuevo: este modelo no expone relaciones para precargar.
     *
     * @param \Illuminate\Database\Eloquent\Builder $query
     *
     * @return void
     */
    public function scopeWithAll($query)
    {
    }
}
