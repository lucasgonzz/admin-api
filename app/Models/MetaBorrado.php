<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Pedido de borrado de datos o desautorización de Meta y su orden al ERP del cliente.
 *
 * @property int         $id
 * @property string      $codigo
 * @property string      $motivo            borrado_de_datos | desautorizacion
 * @property string      $meta_user_id
 * @property int|null    $meta_conexion_id
 * @property string      $estado            recibido | hecho | sin_conexion | fallido
 * @property int         $intentos
 * @property string|null $ultimo_error
 */
class MetaBorrado extends Model
{
    /** @var string */
    protected $table = 'meta_borrados';

    /** @var array<int, string> */
    protected $guarded = [];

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
     * Conexión sobre la que se ordenó el borrado.
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     */
    public function conexion()
    {
        return $this->belongsTo(MetaConexion::class, 'meta_conexion_id');
    }
}
