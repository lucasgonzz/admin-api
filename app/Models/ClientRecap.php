<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * El recap anual de un cliente publicado por link (misión cruzada recap-anual-link).
 *
 * Una fila por cliente y año. El HTML está en el disco local privado (`file_path`) y se sirve por
 * `GET /recap/{token}`; el modelo sólo guarda datos. Toda la lógica vive en {@see \App\Services\ClientRecapService}.
 *
 * @property int         $id
 * @property int         $client_id       Cliente del admin.
 * @property int         $year            Año del recap.
 * @property string      $display_name    Nombre del negocio (vista previa).
 * @property string|null $token           Código del link; null = dado de baja.
 * @property string|null $file_path       Ruta del HTML en el disco local; null = dado de baja.
 * @property int         $file_bytes      Peso del HTML.
 * @property int         $views_count     Veces que se empezó.
 * @property int         $state_version   Versión del estado que se le empuja al sistema del cliente.
 * @property int         $synced_version  Última versión que el sistema del cliente confirmó.
 */
class ClientRecap extends Model
{
    /** @var string */
    protected $table = 'client_recaps';

    /** @var array */
    protected $guarded = [];

    /** @var array */
    protected $casts = [
        'client_id'       => 'integer',
        'year'            => 'integer',
        'file_bytes'      => 'integer',
        'views_count'     => 'integer',
        'state_version'   => 'integer',
        'synced_version'  => 'integer',
        'published_at'    => 'datetime',
        'first_viewed_at' => 'datetime',
        'last_viewed_at'  => 'datetime',
        'synced_at'       => 'datetime',
    ];

    /**
     * El código y la ruta del archivo no salen nunca en un JSON del modelo.
     *
     * @var array
     */
    protected $hidden = ['token', 'file_path'];

    /**
     * Exigido por la convención del repo: sin relaciones que cargar.
     *
     * @param \Illuminate\Database\Eloquent\Builder $query
     *
     * @return void
     */
    public function scopeWithAll($query)
    {
    }

    /**
     * Arma el link público de un código: `{origen}/recap/{código}`.
     *
     * El origen es `RECAP_PUBLIC_URL` y, sin ella, `APP_URL` (no `AdminApiPublicUrl::base()`, que agrega `/public` para el
     * hosting compartido: acá el link sale por el dominio de la API sin ese tramo).
     *
     * @param string $token Código del link.
     *
     * @return string
     */
    public static function public_url_for($token)
    {
        return self::public_origin() . '/recap/' . $token;
    }

    /**
     * Origen (esquema + dominio, sin barra final) con el que se arman los links del recap.
     *
     * @return string
     */
    public static function public_origin()
    {
        $configurado = (string) config('services.recap.public_url');

        return rtrim($configurado !== '' ? $configurado : (string) config('app.url'), '/');
    }

    /**
     * Si el recap está publicado (tiene código).
     *
     * @return bool
     */
    public function is_published()
    {
        return $this->token !== null && $this->token !== '';
    }
}
