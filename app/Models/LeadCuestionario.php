<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Una vez que alguien completó el cuestionario de comerciocity.com/diagnostico (misión formulario-calificacion-leads, 9/12/2026).
 *
 * Guarda las seis respuestas (con los slugs del contrato con la landing), lo que calculó el servidor (`resultado` y `motivo`), el contacto,
 * la atribución del anuncio y, si el calificado reservó, la videollamada con Lucas. `lead_id` es nulo en un descalificado sin lead previo.
 * La lógica está en `App\Services\Cuestionario\*`; esto es sólo el modelo.
 *
 * Borrado lógico (misión diagnosticos-conversacion-sugerencia, 17/12/2026): eliminar un diagnóstico llena `eliminado_at` y el global scope de SoftDeletes lo
 * oculta de todas las consultas Eloquent; `withTrashed()` y `restore()` lo recuperan. Ojo: un `DB::table('lead_cuestionarios')` NO pasa por el scope y tiene que
 * filtrar `whereNull('eliminado_at')` a mano.
 */
class LeadCuestionario extends Model
{
    use SoftDeletes;

    /** Columna del borrado lógico (por defecto SoftDeletes usa `deleted_at`). */
    const DELETED_AT = 'eliminado_at';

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

    /** Marca manual: Lucas lo considera un lead bueno (le avisa a Meta con el evento `LeadBueno`). */
    const MARCA_BUENO = 'bueno';

    /** Marca manual: Lucas lo descarta («No sirve»); sale del seguimiento y no se informa a Meta. */
    const MARCA_NO_SIRVE = 'no_sirve';

    /** Las dos marcas válidas (sin marca = «Nuevo», columna nula). */
    const MARCAS = [self::MARCA_BUENO, self::MARCA_NO_SIRVE];

    /** @var string */
    protected $table = 'lead_cuestionarios';

    /** @var array<int, string> Todo es escritura del servidor: la lista de claves la fija el controlador, no el fillable. */
    protected $guarded = [];

    /** @var array<string, string> */
    protected $casts = [
        'respuestas'           => 'array',
        'atribucion'           => 'array',
        'ensayo'               => 'boolean',
        'eliminado_at'         => 'datetime',
        'reunion_inicio'       => 'datetime',
        'reunion_reservada_at' => 'datetime',
        'marca_at'             => 'datetime',
        'reunion_realizada_at' => 'datetime',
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

    /**
     * Las grabaciones de la videollamada del diagnóstico (misión diagnostico-embudo-propio, U4), la más nueva primero.
     *
     * @return \Illuminate\Database\Eloquent\Relations\HasMany
     */
    public function grabaciones()
    {
        return $this->hasMany(DiagnosticoGrabacion::class, 'lead_cuestionario_id')->orderBy('id', 'desc');
    }
}
