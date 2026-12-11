<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Un evento auditable de una implementación de sistema (misión `cancelar-implementacion-auditable`): una
 * cancelación o una reapertura, con su motivo, su autor y su origen. Bitácora de sólo agregar.
 *
 * @property int         $id
 * @property int         $implementation_id Implementación padre.
 * @property string      $kind              cancelled | reopened.
 * @property string|null $from_status       Estado del que sale.
 * @property string|null $to_status         Estado al que llega.
 * @property string      $reason            Motivo (hasta 500 caracteres).
 * @property string      $author            Quién lo hizo.
 * @property string      $origin            claude | lucas | martin | panel.
 */
class ImplementationEvent extends Model
{
    /** La implementación se canceló. */
    const KIND_CANCELADA = 'cancelled';

    /** La implementación cancelada se reabrió. */
    const KIND_REABIERTA = 'reopened';

    /**
     * @var array<int, string>
     */
    protected $fillable = ['implementation_id', 'kind', 'from_status', 'to_status', 'reason', 'author', 'origin'];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'implementation_id' => 'integer',
    ];

    /**
     * Sin relaciones que precargar (existe por convención del repo).
     *
     * @param \Illuminate\Database\Eloquent\Builder $query
     *
     * @return void
     */
    public function scopeWithAll($query)
    {
    }

    /**
     * La implementación a la que pertenece el evento.
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     */
    public function implementation()
    {
        return $this->belongsTo(Implementation::class);
    }
}
