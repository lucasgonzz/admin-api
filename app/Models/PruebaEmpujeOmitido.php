<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Un empujón de la prueba gratuita que NO salió, con el motivo (misión `seguimiento-implementacion-contextual`, 1/12/2026).
 *
 * Una fila por cliente, día y motivo: correr `prueba:empujar` varias veces el mismo día deja una sola. Las escribe
 * {@see \App\Services\Prueba\GuardaDeContextoDelEmpujeService} y las lee el resumen de la prueba (`omisiones`).
 *
 * @property int                       $id
 * @property int                       $client_id
 * @property int|null                  $lead_id
 * @property string                    $dia        Fecha de Argentina (Y-m-d).
 * @property string|null               $paso       El hito que se iba a mandar (null en las guardas previas).
 * @property string|null               $plantilla
 * @property string                    $motivo
 * @property string|null               $submotivo
 * @property string|null               $detalle
 * @property array<string, mixed>|null $fuentes
 */
class PruebaEmpujeOmitido extends Model
{
    /** Motivos que registra la guarda. */
    const MOTIVO_ACUERDO_VIGENTE          = 'acuerdo_vigente';
    const MOTIVO_SEGUIMIENTO_CONTEXTUAL   = 'seguimiento_contextual';
    const MOTIVO_CONTACTO_RECIENTE        = 'contacto_reciente';
    const MOTIVO_CONTACTO_HUMANO_RECIENTE = 'contacto_humano_reciente';
    const MOTIVO_ACOMPANAMIENTO_ACTIVO    = 'acompanamiento_activo';
    const MOTIVO_TOPE_DE_REPETICION       = 'tope_de_repeticion';
    const MOTIVO_HITO_SUPERADO            = 'hito_superado';

    /**
     * @var string
     */
    protected $table = 'prueba_empujes_omitidos';

    /**
     * Todo es asignable: sólo lo escribe el servicio de la guarda, nunca un pedido HTTP.
     *
     * @var array<int, string>
     */
    protected $guarded = [];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'client_id' => 'integer',
        'lead_id'   => 'integer',
        'fuentes'   => 'array',
    ];

    /**
     * Scope vacío por convención del repo para modelos nuevos.
     *
     * @param \Illuminate\Database\Eloquent\Builder $query Consulta.
     *
     * @return void
     */
    public function scopeWithAll($query)
    {
    }
}
