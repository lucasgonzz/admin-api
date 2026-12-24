<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Un envío de varias burbujas por WhatsApp Web (misión diagnostico-whatsapp-auto, 13/12/2026).
 *
 * Lo crea el primer contacto automático del diagnóstico web (`origen = primer_contacto`) o Lucas desde el panel con la ventana de 24 h
 * cerrada (`origen = admin`), o se crea al reservar una videollamada (`origen = confirmacion_reunion`). El worker de lucas-pc los reclama y escribe.
 * La lógica vive en `App\Services\Diagnostico\*` y
 * `App\Services\WhatsappWeb\*`: esto es sólo el modelo con las constantes del ciclo de vida.
 */
class WhatsappWebEnvio extends Model
{
    /** Origen: el guion automático a quien completa el diagnóstico web. */
    const ORIGEN_PRIMER_CONTACTO = 'primer_contacto';

    /** Origen: la confirmación automática al reservar una videollamada desde el diagnóstico. */
    const ORIGEN_CONFIRMACION_REUNION = 'confirmacion_reunion';

    /** Origen: lo que Lucas manda desde el panel de conversación. */
    const ORIGEN_ADMIN = 'admin';

    /** Esperando su hora. */
    const ESTADO_PROGRAMADO = 'programado';

    /** Lo tiene el worker (lease vigente). */
    const ESTADO_RECLAMADO = 'reclamado';

    /** Salieron todas las burbujas y el worker las verificó. */
    const ESTADO_ENVIADO = 'enviado';

    /** El número no tiene WhatsApp. */
    const ESTADO_NO_TIENE_WHATSAPP = 'no_tiene_whatsapp';

    /** No salió nada y se agotaron los intentos. */
    const ESTADO_FALLO = 'fallo';

    /** No se sabe si salió (el worker no lo vuelve a reclamar solo: sólo si Lucas ordena reenviarlo, ver `forzado_at`). */
    const ESTADO_INCIERTO = 'incierto';

    /** Pasó su vencimiento sin que el worker lo tomara. */
    const ESTADO_VENCIDO = 'vencido';

    /** Lo canceló un admin. */
    const ESTADO_CANCELADO = 'cancelado';

    /** No se programó porque Lucas ya le había escrito. */
    const ESTADO_OMITIDO_YA_CONTACTADO = 'omitido_ya_contactado';

    /** No se programó porque el lead ya había escrito primero. */
    const ESTADO_OMITIDO_YA_ESCRIBIO = 'omitido_ya_escribio';

    /** No se programó porque ya había un primer contacto reciente a ese teléfono. */
    const ESTADO_OMITIDO_DUPLICADO = 'omitido_duplicado';

    /** @var string */
    protected $table = 'whatsapp_web_envios';

    /** @var array<int, string> Todo es escritura del servidor. */
    protected $guarded = [];

    /** @var array<string, string> */
    protected $casts = [
        'burbujas'          => 'array',
        'programado_para'   => 'datetime',
        'vence_at'          => 'datetime',
        'reclamado_at'      => 'datetime',
        'lease_vence_at'    => 'datetime',
        'enviado_at'        => 'datetime',
        'cancelado_at'      => 'datetime',
        'forzado_at'        => 'datetime',
        'intentos'          => 'integer',
        'burbujas_enviadas' => 'integer',
    ];

    /**
     * Los estados en los que el envío ya no se mueve: todos salvo `programado` y `reclamado`.
     *
     * @return array<int, string>
     */
    public static function estados_finales(): array
    {
        return [
            self::ESTADO_ENVIADO,
            self::ESTADO_NO_TIENE_WHATSAPP,
            self::ESTADO_FALLO,
            self::ESTADO_INCIERTO,
            self::ESTADO_VENCIDO,
            self::ESTADO_CANCELADO,
            self::ESTADO_OMITIDO_YA_CONTACTADO,
            self::ESTADO_OMITIDO_YA_ESCRIBIO,
            self::ESTADO_OMITIDO_DUPLICADO,
        ];
    }

    /**
     * Los estados desde los que Lucas puede ordenar mandar a mano un envío: los que no salieron y el `incierto`, que no sabemos si salió (con
     * confirmación en el panel). Quedan afuera los que ya salieron (`enviado`) o están en camino (`programado`, `reclamado`).
     *
     * @return array<int, string>
     */
    public static function estados_reenviables(): array
    {
        return [
            self::ESTADO_NO_TIENE_WHATSAPP,
            self::ESTADO_FALLO,
            self::ESTADO_VENCIDO,
            self::ESTADO_CANCELADO,
            self::ESTADO_OMITIDO_YA_CONTACTADO,
            self::ESTADO_OMITIDO_YA_ESCRIBIO,
            self::ESTADO_OMITIDO_DUPLICADO,
            self::ESTADO_INCIERTO,
        ];
    }

    /**
     * Si a este envío se le ofrece «Enviar estos mensajes». La confirmación de la videollamada queda afuera: su texto lleva fecha y puede estar
     * vencido.
     *
     * @return bool
     */
    public function es_reenviable(): bool
    {
        return $this->origen !== self::ORIGEN_CONFIRMACION_REUNION && in_array($this->estado, self::estados_reenviables(), true);
    }

    /**
     * Requerido por la convención del proyecto para todo modelo nuevo: este modelo no expone relaciones para precargar.
     *
     * @param \Illuminate\Database\Eloquent\Builder $query
     *
     * @return void
     */
    public function scopeWithAll($query)
    {
    }
}
