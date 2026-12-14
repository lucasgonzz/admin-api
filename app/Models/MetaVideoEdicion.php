<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Un video crudo que el dueño de un comercio subió desde su ERP para que Lucas lo edite (misión
 * `meta-campanas-agente`, etapa E4). La lógica del ciclo vive en `MetaVideoEdicionService`.
 *
 * @property int                 $id
 * @property int                 $client_id
 * @property string              $uuid
 * @property string              $nombre_archivo
 * @property string              $mime
 * @property int                 $bytes
 * @property int                 $parte_bytes
 * @property int                 $partes_totales
 * @property array|null          $partes_recibidas          Mapa indice => sha256 de las partes del crudo.
 * @property string|null         $sha256
 * @property string              $estado                    subiendo | en_cola | editando | editado | rechazado | abandonado.
 * @property string|null         $etapa
 * @property string|null         $guion
 * @property string|null         $notas
 * @property string|null         $crudo_path
 * @property string|null         $editado_path
 * @property int|null            $editado_bytes
 * @property int|null            $editado_duracion_segundos
 * @property string|null         $editado_sha256
 * @property string|null         $editado_mime              Mime del editado (null = el del crudo).
 * @property int                 $editado_partes_totales
 * @property array|null          $editado_partes_recibidas  Mapa indice => sha256 de las partes del editado.
 * @property string|null         $worker_id
 * @property string|null         $lease_hash
 * @property \Carbon\Carbon|null $lease_expires_at
 * @property string|null         $nota
 * @property \Carbon\Carbon|null $resuelto_at
 * @property int                 $aviso_intentos
 * @property \Carbon\Carbon|null $aviso_proximo_at
 * @property \Carbon\Carbon|null $avisado_at
 * @property \Carbon\Carbon|null $crudo_borrado_at
 */
class MetaVideoEdicion extends Model
{
    const ESTADO_SUBIENDO  = 'subiendo';
    const ESTADO_EN_COLA   = 'en_cola';
    const ESTADO_EDITANDO  = 'editando';
    const ESTADO_EDITADO   = 'editado';
    const ESTADO_RECHAZADO = 'rechazado';
    /** Subida del ERP que quedó colgada más de `dias_subida_abandonada` días: la limpieza borra sus partes. */
    const ESTADO_ABANDONADO = 'abandonado';

    /** @var string */
    protected $table = 'meta_video_ediciones';

    /** @var array */
    protected $guarded = [];

    /** @var array */
    protected $casts = [
        'client_id'                 => 'integer',
        'bytes'                     => 'integer',
        'parte_bytes'               => 'integer',
        'partes_totales'            => 'integer',
        'partes_recibidas'          => 'array',
        'editado_bytes'             => 'integer',
        'editado_duracion_segundos' => 'integer',
        'editado_partes_totales'    => 'integer',
        'editado_partes_recibidas'  => 'array',
        'aviso_intentos'            => 'integer',
        'lease_expires_at'          => 'datetime',
        'resuelto_at'               => 'datetime',
        'aviso_proximo_at'          => 'datetime',
        'avisado_at'                => 'datetime',
        'crudo_borrado_at'          => 'datetime',
    ];

    /**
     * Sin relaciones que cargar por defecto (el scope existe por convención del repo).
     *
     * @param \Illuminate\Database\Eloquent\Builder $query
     *
     * @return void
     */
    public function scopeWithAll($query)
    {
    }

    /**
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     */
    public function client()
    {
        return $this->belongsTo(Client::class);
    }

    /**
     * Carpeta (dentro del disco `local`) donde viven las partes, el crudo y el editado de este video.
     * Sólo usa ids y el uuid: nunca el nombre del archivo que mandó el cliente.
     *
     * @return string
     */
    public function carpeta()
    {
        return 'meta-videos/' . (int) $this->client_id . '/' . $this->uuid;
    }

    /**
     * Si el token de reserva que mandó el worker es el de este video (sin mirar si venció).
     *
     * @param string|null $token Token en claro.
     *
     * @return bool
     */
    public function lease_coincide($token)
    {
        if (! is_string($token) || $token === '' || $this->lease_hash === null || $this->lease_hash === '') {
            return false;
        }

        return hash_equals((string) $this->lease_hash, hash('sha256', $token));
    }

    /**
     * Si la reserva sigue vigente.
     *
     * @return bool
     */
    public function lease_vigente()
    {
        return $this->lease_expires_at !== null && $this->lease_expires_at->isFuture();
    }

    /**
     * Los índices (enteros, ordenados) de las partes del crudo ya recibidas.
     *
     * @return int[]
     */
    public function indices_recibidos()
    {
        return self::indices_de(is_array($this->partes_recibidas) ? $this->partes_recibidas : []);
    }

    /**
     * Los índices (enteros, ordenados) de las partes del editado ya recibidas.
     *
     * @return int[]
     */
    public function indices_editado_recibidos()
    {
        return self::indices_de(is_array($this->editado_partes_recibidas) ? $this->editado_partes_recibidas : []);
    }

    /**
     * Las claves de un mapa indice => sha256 como enteros ordenados.
     *
     * @param array<int|string, string> $mapa
     *
     * @return int[]
     */
    protected static function indices_de(array $mapa)
    {
        $indices = array_map('intval', array_keys($mapa));
        sort($indices);

        return $indices;
    }
}
