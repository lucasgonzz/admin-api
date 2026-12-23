<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Aviso de una tanda de mensajes de soporte sin respuesta.
 *
 * {@see \App\Services\SupportUnansweredAlertService}
 */
class SupportUnansweredAlert extends Model
{
    /** @var array<int, string> */
    protected $guarded = [];

    /** @var array<string, string> */
    protected $casts = [
        'waiting_since'        => 'datetime',
        'next_attempt_at'      => 'datetime',
        'processing_until'     => 'datetime',
        'notified_at'          => 'datetime',
        'whatsapp_message_ids' => 'array',
        'whatsapp_failed_at'   => 'datetime',
        'pushed_at'            => 'datetime',
        'emailed_at'           => 'datetime',
    ];

    /**
     * Scope estándar para fullModel: el aviso no necesita relaciones.
     *
     * @param \Illuminate\Database\Eloquent\Builder $query
     *
     * @return void
     */
    public function scopeWithAll($query)
    {
    }
}
