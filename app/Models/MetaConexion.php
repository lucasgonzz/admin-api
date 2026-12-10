<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Conexión de Meta (Facebook/Instagram) de un cliente, mientras el admin guarda el token hasta que el ERP lo canjea.
 *
 * 🔴 `access_token_temporal` va cifrado (cast `encrypted`) y oculto: nunca sale en un JSON ni en un log.
 *
 * @property int         $id
 * @property int         $client_id
 * @property string      $host
 * @property string|null $meta_user_id
 * @property string|null $meta_user_id_alterno
 * @property string|null $meta_user_name
 * @property string|null $tipo_token
 * @property \Carbon\Carbon|null $token_expira_at
 * @property array|null  $scopes
 * @property string|null $access_token_temporal
 * @property string|null $ticket_hash
 * @property \Carbon\Carbon|null $ticket_expira_at
 * @property \Carbon\Carbon|null $canjeada_at
 * @property string      $estado   pendiente_canje | activa | reemplazada | desautorizada | borrada
 */
class MetaConexion extends Model
{
    /** @var string */
    protected $table = 'meta_conexiones';

    /** @var array<int, string> */
    protected $guarded = [];

    /** @var array<int, string> */
    protected $hidden = ['access_token_temporal', 'ticket_hash'];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'scopes'                => 'array',
        'access_token_temporal' => 'encrypted',
        'token_expira_at'       => 'datetime',
        'ticket_expira_at'      => 'datetime',
        'canjeada_at'           => 'datetime',
    ];

    /**
     * Scope estándar del proyecto (sin relaciones que cargar por ahora).
     *
     * @param  \Illuminate\Database\Eloquent\Builder  $query
     * @return void
     */
    public function scopeWithAll($query)
    {
    }

    /**
     * Cliente dueño de la conexión.
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     */
    public function client()
    {
        return $this->belongsTo(Client::class);
    }
}
