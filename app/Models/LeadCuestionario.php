<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Una vez que alguien completó el cuestionario de comerciocity.com/diagnostico (misión formulario-calificacion-leads, 9/12/2026).
 *
 * Guarda las seis respuestas (con los slugs del contrato con la landing), lo que calculó el servidor (`resultado` y `motivo`), el contacto,
 * la atribución del anuncio y, si el calificado reservó, la videollamada con Lucas. `lead_id` es nulo en un descalificado sin lead previo.
 * La lógica está en `App\Services\Cuestionario\*`; esto es sólo el modelo.
 */
class LeadCuestionario extends Model
{
    /** El lead cumple los tres criterios: pasa al pipeline de Lucas y reserva la videollamada. */
    const RESULTADO_CALIFICADO = 'calificado';

    /** El lead no cumple todos los criterios pero tampoco queda descartado: se le ofrece la prueba gratuita. */
    const RESULTADO_TIBIO = 'tibio';

    /** El lead busca algo más barato o trabaja solo: sólo se guarda el registro para medir. */
    const RESULTADO_DESCALIFICADO = 'descalificado';

    /** Estado de la reunión con calendario: el evento con Meet existe. */
    const REUNION_AGENDADA = 'agendada';

    /** Estado de la reunión sin calendario: Lucas coordina el horario. */
    const REUNION_A_COORDINAR = 'a_coordinar';

    /** @var string */
    protected $table = 'lead_cuestionarios';

    /** @var array<int, string> Todo es escritura del servidor: la lista de claves la fija el controlador, no el fillable. */
    protected $guarded = [];

    /** @var array<string, string> */
    protected $casts = [
        'respuestas'           => 'array',
        'atribucion'           => 'array',
        'ensayo'               => 'boolean',
        'reunion_inicio'       => 'datetime',
        'reunion_reservada_at' => 'datetime',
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

    /**
     * El lead vinculado (nulo en un descalificado sin lead previo).
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     */
    public function lead()
    {
        return $this->belongsTo(Lead::class, 'lead_id');
    }
}
