<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;

/**
 * Factura C emitida contra ARCA (WSFE) por una cuota de una venta (misión arca-cuotas-ventas,
 * 9/12/2026). Tabla propia `licencia_cuota_invoices`, separada de `mensualidad_invoices`: los
 * consumidores de la mensualidad asumen "una factura = un mes" y una factura de cuota los
 * confundiría.
 *
 * Cada fila es un INTENTO. Se guarda ANTES de hablar con ARCA, con el número ya reservado, para que
 * un timeout no deje un comprobante autorizado sin rastro. Estados:
 *
 *  - `enviando`:   se está pidiendo el CAE (si quedó así es que el proceso murió en el medio: se
 *                  trata como incierta).
 *  - `incierta`:   ARCA no contestó; puede haber autorizado. Se resuelve con "Verificar con ARCA".
 *  - `reenviable`: ARCA confirmó que el número reservado NO existe: se puede reenviar el MISMO
 *                  comprobante (mismo número, fecha, documento e importe).
 *  - `autorizada`: con CAE. Es la factura de la cuota.
 *  - `rechazada`:  ARCA la rechazó (o se descartó con evidencia): la cuota vuelve a ser facturable.
 *
 * Una sola vigente (autorizada o sin confirmar) por cuota y ambiente.
 *
 * @property int         $client_id                 Cliente facturado.
 * @property int         $licencia_cuota_id         Cuota facturada.
 * @property int|null    $venta_id                  Venta de la cuota (snapshot).
 * @property int         $cbte_tipo                 11 = Factura C.
 * @property string      $cbte_letra                'C'.
 * @property int|null    $cbte_numero               Número reservado / autorizado.
 * @property int|null    $punto_venta               Punto de venta usado.
 * @property string|null $cuit_negocio              CUIT del emisor (ComercioCity).
 * @property string|null $cuit_cliente              CUIT del receptor (null a Consumidor Final).
 * @property int|null    $doc_tipo                  80 = CUIT, 99 = Consumidor Final.
 * @property string|null $doc_nro                   Documento del receptor enviado a ARCA.
 * @property string      $importe_total             Total en pesos enviado a ARCA.
 * @property string      $imp_neto                  = importe_total (Factura C).
 * @property string      $imp_iva                   0 (Factura C).
 * @property int|null    $condicion_iva_receptor_id Condición IVA enviada.
 * @property string|null $descripcion               Texto del ítem del PDF (editable al emitir).
 * @property string      $moneda_cuota              Moneda de la cuota al emitir ('USD' | 'ARS').
 * @property string      $monto_cuota               Base de la cuota usada para el cálculo (snapshot).
 * @property string|null $cotizacion                Cotización manual USD→ARS (null en ARS).
 * @property string|null $fecha_comprobante         `CbteFch` realmente enviado (Y-m-d).
 * @property string|null $cae                       CAE si fue autorizada.
 * @property string|null $cae_expired_at            Vencimiento del CAE.
 * @property string      $estado                    Ver arriba.
 * @property string|null $error_message             Mensaje legible y saneado.
 * @property string|null $request                   Request SOAP crudo (no se expone).
 * @property string|null $response                  Response SOAP crudo (no se expone).
 * @property bool        $afip_produccion           Ambiente de la emisión.
 */
class LicenciaCuotaInvoice extends Model
{
    /** Se está pidiendo el CAE. */
    const ESTADO_ENVIANDO = 'enviando';

    /** ARCA no contestó: no se sabe si autorizó. */
    const ESTADO_INCIERTA = 'incierta';

    /** ARCA confirmó que el número reservado no existe: se reenvía el mismo comprobante. */
    const ESTADO_REENVIABLE = 'reenviable';

    /** Con CAE. */
    const ESTADO_AUTORIZADA = 'autorizada';

    /** Rechazada o descartada: no cuenta. */
    const ESTADO_RECHAZADA = 'rechazada';

    /**
     * Estados que todavía no están confirmados ni descartados: traban la cuota y la serie
     * (cuit, punto de venta, tipo y ambiente) hasta verificarlos.
     *
     * @var array<int, string>
     */
    const ESTADOS_SIN_CONFIRMAR = [
        self::ESTADO_ENVIANDO,
        self::ESTADO_INCIERTA,
        self::ESTADO_REENVIABLE,
    ];

    /**
     * Estados que hacen que una cuota "tenga factura": no se borra ni cambia de monto o moneda.
     *
     * @var array<int, string>
     */
    const ESTADOS_VIGENTES = [
        self::ESTADO_AUTORIZADA,
        self::ESTADO_ENVIANDO,
        self::ESTADO_INCIERTA,
        self::ESTADO_REENVIABLE,
    ];

    /**
     * @var string
     */
    protected $table = 'licencia_cuota_invoices';

    /**
     * @var array<int, string>
     */
    protected $guarded = [];

    /**
     * El SOAP crudo no sale nunca en un JSON (puede traer el token y el sign de WSAA).
     *
     * @var array<int, string>
     */
    protected $hidden = ['request', 'response'];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'client_id'                 => 'integer',
        'licencia_cuota_id'         => 'integer',
        'venta_id'                  => 'integer',
        'cbte_tipo'                 => 'integer',
        'cbte_numero'               => 'integer',
        'punto_venta'               => 'integer',
        'doc_tipo'                  => 'integer',
        'importe_total'             => 'decimal:2',
        'imp_neto'                  => 'decimal:2',
        'imp_iva'                   => 'decimal:2',
        'condicion_iva_receptor_id' => 'integer',
        'monto_cuota'               => 'decimal:2',
        'cotizacion'                => 'decimal:4',
        'fecha_comprobante'         => 'date',
        'cae_expired_at'            => 'date',
        'afip_produccion'           => 'boolean',
    ];

    /**
     * Memo de `tabla_disponible()` por proceso.
     *
     * @var bool|null
     */
    protected static $tabla_existe;

    /**
     * Scope requerido por convención del workspace (Controller::fullModel()).
     *
     * @param \Illuminate\Database\Eloquent\Builder $query
     * @return void
     */
    public function scopeWithAll($query)
    {
        $query->with('client');
    }

    /**
     * Cliente facturado.
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     */
    public function client()
    {
        return $this->belongsTo(Client::class);
    }

    /**
     * Cuota facturada.
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     */
    public function cuota()
    {
        return $this->belongsTo(LicenciaCuota::class, 'licencia_cuota_id');
    }

    /**
     * ¿Ya existe la tabla? Los consumidores (JSON de cuotas, frenos de edición y baja) se
     * despliegan junto con la migración, pero no deben romperse si el código llega antes que ella:
     * sin tabla no hay facturas, y todo se comporta como hasta ahora.
     *
     * @return bool
     */
    public static function tabla_disponible(): bool
    {
        if (static::$tabla_existe === null) {
            static::$tabla_existe = Schema::hasTable('licencia_cuota_invoices');
        }

        return static::$tabla_existe;
    }

    /**
     * Mensaje para los frenos de edición/baja: qué comprobante tiene la cuota.
     *
     * @return string
     */
    public function nombre_del_comprobante(): string
    {
        return 'Factura C ' . str_pad((string) $this->punto_venta, 4, '0', STR_PAD_LEFT)
            . '-' . str_pad((string) $this->cbte_numero, 8, '0', STR_PAD_LEFT);
    }
}
