<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Una corrección o un reintento hecho por el carril AUDITABLE (misión entrega-real-compromisos, 1/12/2026): deja constancia
 * de qué se tocó, cómo estaba, cómo quedó, por qué y quién lo pidió. La lógica vive en
 * {@see \App\Services\LeadCompromisoCorreccionService}; el modelo sólo guarda los datos.
 *
 * @property int                 $id
 * @property string              $objeto       `lead_compromiso`, `prueba_envio` o `support_message`.
 * @property int                 $objeto_id
 * @property string              $accion       `corregir` o `reintentar`.
 * @property string|null         $antes        JSON del estado anterior.
 * @property string|null         $despues      JSON del estado posterior.
 * @property string              $motivo
 * @property string              $solicitante
 * @property string              $clave        sha1 de idempotencia.
 * @property string|null         $ip
 */
class CorreccionAuditada extends Model
{
    /** Objeto: un compromiso de contacto con un lead. */
    const OBJETO_LEAD_COMPROMISO = 'lead_compromiso';

    /** Objeto: una fila de hito de la prueba gratuita (`prueba_whatsapp_envios`). */
    const OBJETO_PRUEBA_ENVIO = 'prueba_envio';

    /** Objeto: un mensaje saliente del hilo de soporte (`support_messages`) cuya entrega real no coincide con lo que quedó guardado. */
    const OBJETO_SUPPORT_MESSAGE = 'support_message';

    /** Acción: se corrigió el estado. */
    const ACCION_CORREGIR = 'corregir';

    /** Acción: se reintentó el envío. */
    const ACCION_REINTENTAR = 'reintentar';

    /**
     * @var string
     */
    protected $table = 'correcciones_auditadas';

    /**
     * @var array<int, string>
     */
    protected $guarded = [];

    /**
     * Fechas serializadas como hora local `Y-m-d H:i:s` (nunca ISO con `Z`).
     *
     * @param \DateTimeInterface $date
     *
     * @return string
     */
    protected function serializeDate(\DateTimeInterface $date)
    {
        return $date->format('Y-m-d H:i:s');
    }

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
