<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Un fallo de entrega informado por Meta por webhook (misión entrega-real-compromisos, 1/12/2026). Una fila por mensaje
 * (canal + id): sirve para detectar varios fallos seguidos con el mismo código y avisar una sola vez. La lógica vive en
 * {@see \App\Services\WhatsappFallosDeEntregaService}.
 *
 * @property int                 $id
 * @property string              $canal         `lead` o `soporte`.
 * @property int                 $mensaje_id    Id del mensaje en `lead_messages` o `support_messages`.
 * @property int|null            $codigo        Código de Meta.
 * @property string|null         $motivo        Motivo legible, sin href ni datos personales.
 * @property \Carbon\Carbon      $ocurrido_at
 */
class WhatsappFalloDeEntrega extends Model
{
    /** Canal: mensaje del hilo de un lead. */
    const CANAL_LEAD = 'lead';

    /** Canal: mensaje del hilo de soporte. */
    const CANAL_SOPORTE = 'soporte';

    /**
     * @var string
     */
    protected $table = 'whatsapp_fallos_de_entrega';

    /**
     * @var array<int, string>
     */
    protected $guarded = [];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'mensaje_id'  => 'integer',
        'codigo'      => 'integer',
        'ocurrido_at' => 'datetime',
    ];

    /**
     * Scope requerido por convención del workspace; este modelo no expone relaciones.
     *
     * @param \Illuminate\Database\Eloquent\Builder $query
     *
     * @return void
     */
    public function scopeWithAll($query)
    {
    }
}
