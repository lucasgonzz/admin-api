<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;

/**
 * Un pago recibido por la mensualidad de un cliente, imputado a un mes (misión modulo-cobranzas,
 * 18/9/2026).
 *
 * El estado del mes (`MensualidadPeriodo.estado`) se recalcula desde la suma de estos pagos cada
 * vez que se agrega o se borra uno. Un pago con `monto` nulo es un pago importado de la planilla
 * como "PAGADO" sin monto: existe para dejar constancia, pero NO suma.
 *
 * @property int         $client_id   Cliente que pagó.
 * @property string      $periodo     Mes al que se imputa, 'YYYY-MM'.
 * @property string|null $monto       Cuánto entró (nulo = sin monto, no suma).
 * @property string|null $fecha_pago  Cuándo entró.
 * @property string|null $medio       Transferencia | Mercado Pago | Efectivo | Otro.
 * @property string|null $observacion Nota libre.
 * @property int|null    $admin_id    Quién lo registró (nulo si fue el importador).
 * @property bool        $importado   Si la escribió el importador de la planilla.
 *
 * Misión pagos-mensualidades-martin (14/12/2026): un pago también puede venir del agente (Martín) con su
 * comprobante, y queda `pendiente` de revisión humana. Columnas (migración aditiva, ver el plan):
 * @property string      $origen                       `admin` (default) | `agente`.
 * @property int|null    $support_ticket_id            Ticket de soporte del que salió (sólo `agente`).
 * @property string|null $agente_operation_id          Idempotencia: la operación del agente que lo registró.
 * @property string      $revision_estado              `no_requiere` (default) | `pendiente` | `verificado` | `observado`.
 * @property int|null    $revisado_por_admin_id        Persona que revisó.
 * @property string|null $revisado_at                  Cuándo.
 * @property string|null $revision_nota                Nota de la revisión (obligatoria al observar).
 * @property string|null $comprobante_path             Ruta en el disco PRIVADO `local`; el nombre es propio de ESTE pago.
 * @property string|null $comprobante_mime             Tipo detectado por contenido.
 * @property string|null $comprobante_sha256           Huella calculada en el servidor.
 * @property int|null    $comprobante_bytes            Tamaño.
 * @property int|null    $importe_comprobante_centavos Lo que el agente dijo que decía el comprobante.
 * @property int|null    $importe_esperado_centavos    Lo que el servidor esperaba al registrar.
 * @property string|null $referencia_operacion         Número de operación de la transferencia.
 * @property array|null  $cartel_resultado             Qué pasó con el vencimiento y el aviso al cliente (JSON).
 */
class MensualidadPago extends Model
{
    const ORIGEN_ADMIN  = 'admin';
    const ORIGEN_AGENTE = 'agente';

    const REVISION_NO_REQUIERE = 'no_requiere';
    const REVISION_PENDIENTE   = 'pendiente';
    const REVISION_VERIFICADO  = 'verificado';
    const REVISION_OBSERVADO   = 'observado';

    /** Las columnas que sólo se escriben por `CobranzasMensualidadService::registrar_pago_en_base($extras)`. */
    const COLUMNAS_EXTRA = [
        'origen', 'support_ticket_id', 'agente_operation_id', 'revision_estado',
        'comprobante_path', 'comprobante_mime', 'comprobante_sha256', 'comprobante_bytes',
        'importe_comprobante_centavos', 'importe_esperado_centavos', 'referencia_operacion', 'cartel_resultado',
    ];

    /**
     * @var string
     */
    protected $table = 'mensualidad_pagos';

    /**
     * @var array<int, string>
     */
    protected $guarded = [];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'client_id'  => 'integer',
        'admin_id'   => 'integer',
        'monto'      => 'decimal:2',
        'fecha_pago' => 'date',
        'importado'  => 'boolean',
        'support_ticket_id'            => 'integer',
        'revisado_por_admin_id'        => 'integer',
        'revisado_at'                  => 'datetime',
        'comprobante_bytes'            => 'integer',
        'importe_comprobante_centavos' => 'integer',
        'importe_esperado_centavos'    => 'integer',
        'cartel_resultado'             => 'array',
    ];

    /**
     * Nunca se serializa la ruta del archivo: el comprobante sólo sale por la descarga autenticada.
     *
     * @var array<int, string>
     */
    protected $hidden = ['comprobante_path'];

    /** @var bool|null Memoria de `columnas_del_agente_listas()` (una consulta al esquema por proceso). */
    protected static $columnas_listas;

    /**
     * ¿Ya corrió la migración de las columnas del agente (origen, revisión, comprobante)? Mientras no, el código que las
     * lee las saltea, para que un despliegue con el código nuevo y la migración todavía sin correr no rompa el flujo
     * humano de siempre.
     *
     * @return bool
     */
    public static function columnas_del_agente_listas(): bool
    {
        if (static::$columnas_listas === null) {
            static::$columnas_listas = Schema::hasColumn('mensualidad_pagos', 'revision_estado');
        }

        return static::$columnas_listas;
    }

    /**
     * Scope requerido por convención del workspace (Controller::fullModel()).
     *
     * @param \Illuminate\Database\Eloquent\Builder $query
     * @return void
     */
    public function scopeWithAll($query)
    {
        $query->with('client', 'admin');
    }

    /**
     * Cliente que pagó.
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     */
    public function client()
    {
        return $this->belongsTo(Client::class);
    }

    /**
     * Admin que registró el pago (nulo si lo escribió el importador).
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     */
    public function admin()
    {
        return $this->belongsTo(Admin::class, 'admin_id');
    }
}
