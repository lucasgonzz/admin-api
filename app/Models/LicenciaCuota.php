<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Una cuota de la licencia (el pago único del contrato) de un cliente (misión modulo-cobranzas,
 * 18/9/2026). Es la celda de la hoja LICENCIAS del Excel: mes, monto, moneda y color.
 *
 * `monto_pagado` acumula lo que entró y el estado se recalcula desde ahí en
 * `LicenciaCuotaService::registrar_pago()`. Las cuotas importadas de la planilla tienen el estado
 * que decía el color de la celda y `monto_pagado` nulo, porque la planilla no dice cuánto entró
 * (salvo en la nota).
 *
 * @property int         $client_id    Cliente.
 * @property int|null    $venta_id     Venta a la que pertenece (misión ventas-y-comisiones, 28/10/2026);
 *                                     null = cuota suelta, anterior a las ventas o cargada por la ruta vieja.
 * @property int         $numero       Número de cuota (1, 2, 3...).
 * @property string      $periodo      Mes, 'YYYY-MM'.
 * @property string|null $vencimiento  Fecha puntual de vencimiento, si el contrato la tiene.
 * @property string      $monto        Monto de la cuota.
 * @property string      $moneda       'USD' | 'ARS'.
 * @property string      $estado       pendiente | parcial | pagada.
 * @property string|null $monto_pagado Lo que entró hasta ahora (nulo = no se sabe o nada).
 * @property string|null $fecha_pago   Cuándo entró el último pago.
 * @property string|null $observacion  Nota libre.
 * @property bool        $importado    Si la escribió el importador de la planilla.
 */
class LicenciaCuota extends Model
{
    /** No entró nada. */
    const ESTADO_PENDIENTE = 'pendiente';

    /** Entró una parte. */
    const ESTADO_PARCIAL = 'parcial';

    /** Cubierta (por monto o porque Lucas la dio por completa). */
    const ESTADO_PAGADA = 'pagada';

    /**
     * @var array<int, string>
     */
    const ESTADOS = [
        self::ESTADO_PENDIENTE,
        self::ESTADO_PARCIAL,
        self::ESTADO_PAGADA,
    ];

    /**
     * Monedas admitidas. La planilla mezcla las dos, incluso dentro de un mismo cliente.
     *
     * @var array<int, string>
     */
    const MONEDAS = ['USD', 'ARS'];

    /**
     * @var string
     */
    protected $table = 'licencia_cuotas';

    /**
     * @var array<int, string>
     */
    protected $guarded = [];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'client_id'    => 'integer',
        'venta_id'     => 'integer',
        'numero'       => 'integer',
        'vencimiento'  => 'date',
        'monto'        => 'decimal:2',
        'monto_pagado' => 'decimal:2',
        'fecha_pago'   => 'date',
        'importado'    => 'boolean',
    ];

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
     * Cliente dueño de la cuota.
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     */
    public function client()
    {
        return $this->belongsTo(Client::class);
    }

    /**
     * Venta a la que pertenece la cuota (misión ventas-y-comisiones, 28/10/2026). Puede no tener:
     * las cuotas anteriores a las ventas quedan sueltas hasta que corre `ventas:migrar-licencias`.
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     */
    public function venta()
    {
        return $this->belongsTo(Venta::class, 'venta_id');
    }

    /**
     * Los intentos de Factura C de la cuota (misión arca-cuotas-ventas, 9/12/2026), de todos los
     * estados y ambientes. Para "la factura de la cuota" usar `factura_vigente()`.
     *
     * @return \Illuminate\Database\Eloquent\Relations\HasMany
     */
    public function facturas()
    {
        return $this->hasMany(LicenciaCuotaInvoice::class, 'licencia_cuota_id');
    }

    /**
     * La factura que cuenta para la cuota en un ambiente: la última autorizada o sin confirmar
     * (enviando, incierta, reenviable). Las rechazadas y las de otro ambiente no cuentan: un CAE de
     * homologación no tiene validez fiscal en producción.
     *
     * Usa la relación ya cargada si está (la lista de cuotas la precarga para no hacer una consulta
     * por cuota). Sin la tabla todavía migrada devuelve null.
     *
     * @param bool $afip_produccion Ambiente activo.
     *
     * @return LicenciaCuotaInvoice|null
     */
    public function factura_vigente(bool $afip_produccion): ?LicenciaCuotaInvoice
    {
        if (! $this->relationLoaded('facturas') && ! LicenciaCuotaInvoice::tabla_disponible()) {
            return null;
        }

        return $this->facturas
            ->filter(function (LicenciaCuotaInvoice $factura) use ($afip_produccion) {
                return (bool) $factura->afip_produccion === $afip_produccion
                    && in_array($factura->estado, LicenciaCuotaInvoice::ESTADOS_VIGENTES, true);
            })
            ->sortByDesc('id')
            ->first();
    }

    /**
     * Cuánto se considera cobrado de esta cuota.
     *
     * Una cuota `pagada` sin `monto_pagado` (las importadas, o las que Lucas cerró sin cargar el
     * monto) se considera cobrada por su monto entero: si no, el resumen diría que de una licencia
     * pagada no entró nada.
     *
     * @return float
     */
    public function monto_cobrado(): float
    {
        if ($this->estado === self::ESTADO_PAGADA) {
            return $this->monto_pagado !== null ? (float) $this->monto_pagado : (float) $this->monto;
        }

        return (float) ($this->monto_pagado ?? 0);
    }

    /**
     * Base de la Factura C de la cuota, en la moneda de la cuota (misión arca-cuotas-ventas,
     * 9/12/2026). La cuota es la unidad de facturación:
     *  - pendiente o parcial → el total de la cuota (no lo cobrado);
     *  - pagada → lo que efectivamente se cobró, si consta un importe positivo; si no (importadas
     *    de la planilla, cerradas a mano sin monto) → el nominal.
     *
     * @return float
     */
    public function importe_facturable(): float
    {
        if ($this->estado === self::ESTADO_PAGADA && $this->monto_pagado !== null && (float) $this->monto_pagado > 0) {
            return round((float) $this->monto_pagado, 2);
        }

        return round((float) $this->monto, 2);
    }

    /**
     * Cuánto falta cobrar de esta cuota (nunca negativo).
     *
     * @return float
     */
    public function monto_pendiente(): float
    {
        if ($this->estado === self::ESTADO_PAGADA) {
            return 0.0;
        }

        return max(0.0, (float) $this->monto - (float) ($this->monto_pagado ?? 0));
    }
}
