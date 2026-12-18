<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Una conversión de un lead que se le manda (o se le mandó) a Meta por la Conversions API (misión
 * origen-del-lead-y-conversiones-meta, 13/10/2026), por uno de dos canales:
 *
 *   - `whatsapp`: los leads de anuncio Click-to-WhatsApp, por la CAPI for Business Messaging, al
 *     conjunto de datos de la WABA (`LeadSubmitted`, `QualifiedLead`, `Purchase`).
 *   - `web`: los leads que vinieron de la web (segunda tanda, 13/10/2026), al conjunto de datos del
 *     píxel (`Lead`, `Schedule`, `Purchase`, eventos estándar).
 *
 * Una fila por (lead, canal, evento). El esquema y el porqué de cada columna están en las
 * migraciones `2026_10_13_120100_create_lead_eventos_meta_table` y
 * `2026_10_13_130000_add_canal_to_lead_eventos_meta_table`; la lógica, en `MetaConversionesService`.
 */
class LeadEventoMeta extends Model
{
    /** Canal de los leads de anuncio Click-to-WhatsApp (CAPI for Business Messaging). */
    const CANAL_WHATSAPP = 'whatsapp';

    /** Canal de los leads que vinieron de la web (conjunto de datos del píxel). */
    const CANAL_WEB = 'web';

    /** Los dos canales. */
    const CANALES = [
        self::CANAL_WHATSAPP,
        self::CANAL_WEB,
    ];

    /** El lead llegó a calificado o a cualquier etapa posterior. */
    const EVENTO_LEAD_SUBMITTED = 'LeadSubmitted';

    /** El lead agendó la demo o llegó a cualquier etapa posterior (Meta no tiene «demo agendada»). */
    const EVENTO_QUALIFIED_LEAD = 'QualifiedLead';

    /** El lead se promovió a cliente. */
    const EVENTO_PURCHASE = 'Purchase';

    /** Los tres del canal `whatsapp`, en el orden en que se alcanzan y se mandan. */
    const EVENTOS = [
        self::EVENTO_LEAD_SUBMITTED,
        self::EVENTO_QUALIFIED_LEAD,
        self::EVENTO_PURCHASE,
    ];

    /** Canal `web`: el lead llegó a calificado o a cualquier etapa posterior (evento estándar `Lead`). */
    const EVENTO_WEB_LEAD = 'Lead';

    /** Canal `web`: el lead agendó la demo o llegó a cualquier etapa posterior (evento estándar `Schedule`). */
    const EVENTO_WEB_SCHEDULE = 'Schedule';

    /** Los tres del canal `web`, en el mismo orden. `Purchase` se llama igual en los dos canales. */
    const EVENTOS_WEB = [
        self::EVENTO_WEB_LEAD,
        self::EVENTO_WEB_SCHEDULE,
        self::EVENTO_PURCHASE,
    ];

    /**
     * Canal `web`: el negocio empezó su prueba gratuita desde la landing (evento estándar `StartTrial`;
     * programa «Prueba gratuita de 7 días», misión `prueba-alta-instancia`, 3/11/2026).
     *
     * 🔴 Va APARTE de `EVENTOS_WEB`, a propósito: ese array se lee por posición (0 = Lead, 1 = Schedule,
     * 2 = Purchase) en `MetaConversionesService::eventos_alcanzados()`, y meterlo adentro correría las
     * posiciones. Lo agrega el mismo método, solo para los leads en prueba.
     */
    const EVENTO_WEB_START_TRIAL = 'StartTrial';

    /**
     * Canal `web`: el visitante envió el diagnóstico de comerciocity.com/diagnostico (evento estándar `SubmitApplication`; misión
     * diagnostico-ajustes, 11/12/2026). Es la copia de servidor del evento que la página ya dispara con el píxel, con el mismo `event_id`
     * (`diag-<uuid>`) para que Meta los deduplique.
     *
     * 🔴 Va APARTE de `EVENTOS_WEB`, como `StartTrial`: ese array se lee por posición y este evento no es una etapa del embudo. Tampoco
     * decide el canal del lead ({@see \App\Services\MetaConversionesService::canal_del_lead()} lo ignora).
     */
    const EVENTO_WEB_SUBMIT_APPLICATION = 'SubmitApplication';

    /**
     * Canal `web`: Lucas marcó el diagnóstico como «Bueno» (evento personalizado `LeadBueno`; misión diagnostico-embudo-propio, 18/12/2026). Le avisa a
     * Meta que ese lead fue de calidad, para que traiga más gente como él.
     *
     * 🔴 Va APARTE de `EVENTOS_WEB`, como `StartTrial` y `SubmitApplication`: no es una etapa del embudo y ese array se lee por posición. Tampoco decide
     * el canal del lead ({@see \App\Services\MetaConversionesService::canal_del_lead()} lo ignora).
     */
    const EVENTO_WEB_LEAD_BUENO = 'LeadBueno';

    /**
     * Cuántos días después del diagnóstico se le puede avisar a Meta que el lead fue bueno: la atribución al anuncio es de 7 días desde el clic, pasado
     * ese plazo la señal no le enseña nada a la campaña.
     */
    const DIAS_PARA_LEAD_BUENO = 7;

    /** Motivo del `omitido` de un `LeadBueno` marcado cuando el diagnóstico ya tenía más de {@see DIAS_PARA_LEAD_BUENO} días. */
    const MOTIVO_LEAD_BUENO_FUERA_DE_VENTANA = 'El diagnóstico tiene más de 7 días: Meta ya no puede atribuir el lead bueno al anuncio, no se manda.';

    /** Prefijo del `event_id` de la solicitud del diagnóstico: `diag-` más el uuid del cuestionario (lo arma la landing igual). */
    const PREFIJO_EVENT_ID_DIAGNOSTICO = 'diag-';

    const ESTADO_PENDIENTE = 'pendiente';
    const ESTADO_ENVIANDO = 'enviando';
    const ESTADO_ENVIADO = 'enviado';
    const ESTADO_ERROR = 'error';
    const ESTADO_SIN_CONFIGURAR = 'sin_configurar';

    /**
     * Un evento que no se manda nunca: el reclamo del envío no acepta este estado, y el conciliador
     * no lo toca. Dos motivos, escritos en `ultimo_error`:
     *
     *   - etapa que el lead alcanzó ANTES de que existiera la medición (la registra el backfill del
     *     origen al cargarle el `ctwa_clid` a un lead viejo, o al dejarlo como `landing`);
     *   - el lead cambió de canal antes de que el evento saliera (el canal es pegajoso: un lead no
     *     se reporta en dos canales; ver `MetaConversionesService::canal_del_lead()`).
     */
    const ESTADO_OMITIDO = 'omitido';

    /** Los seis estados válidos. */
    const ESTADOS = [
        self::ESTADO_PENDIENTE,
        self::ESTADO_ENVIANDO,
        self::ESTADO_ENVIADO,
        self::ESTADO_ERROR,
        self::ESTADO_SIN_CONFIGURAR,
        self::ESTADO_OMITIDO,
    ];

    /** El porqué que queda escrito en `ultimo_error` de una fila `omitido`. */
    const MOTIVO_OMITIDO = 'Alcanzado antes de que existiera la medición; no se manda.';

    /** Comienzo del motivo de una fila `omitido` porque el lead cambió de canal (o se quedó sin). */
    const MOTIVO_CANAL_CAMBIADO = 'El lead cambió de canal';

    /**
     * Motivo del `omitido` de un evento de un ENSAYO de la prueba gratuita (misión ensayos-sin-eventos-meta,
     * 13/11/2026): el cliente está marcado `clients.es_ensayo` o el correo del lead está en `prueba_ensayo_correos`.
     * Un ensayo no es una conversión: mandarlo le enseña a la campaña (que optimiza por `StartTrial`) un negocio
     * que no existe. Ver `MetaConversionesService::es_de_ensayo()`.
     */
    const MOTIVO_ENSAYO = 'Ensayo de la prueba gratuita (cliente es_ensayo o correo de prueba_ensayo_correos): no se manda a Meta.';

    /**
     * Motivo del `omitido` de una compra vieja que informa `leads:meta-capi-compras` (misión
     * purchase-capi-al-promover, 22/10/2026): Meta rechaza un `event_time` de más de 7 días (los 62
     * días de su doc son para ventas en local físico, `physical_store`, y una venta por WhatsApp no
     * lo es), y no se manda con una fecha inventada.
     */
    const MOTIVO_FUERA_DE_VENTANA = 'Promovido hace más de 7 días (o en una fecha que no se conoce): Meta no acepta un event_time tan viejo y no se manda con otra fecha. Va por la audiencia de clientes.';

    /** Tope de intentos de envío (el primero más dos reintentos del conciliador). */
    const MAX_INTENTOS = 3;

    /** Un `enviando` más viejo que esto es un proceso que murió sin soltar la fila. */
    const MINUTOS_PARA_DAR_POR_COLGADO = 10;

    /**
     * El conciliador vuelve a encolar un `pendiente` o un `error` solo si su `updated_at` tiene más
     * que esto: un `pendiente` más viejo es un job que se perdió, y con un `error` más nuevo,
     * reencolar en cada corrida quemaría los tres intentos en ráfaga si Meta está caído.
     */
    const MINUTOS_ANTES_DE_REENCOLAR = 15;

    /**
     * Ventana de reenvío del conciliador. Meta no acepta eventos con `event_time` de más de siete
     * días; se usan seis para que un evento que sale tarde por la cola no caiga afuera de lo que
     * Meta acepta. Más viejo, no se reenvía.
     */
    const DIAS_DE_VIGENCIA = 6;

    /**
     * @var string
     */
    protected $table = 'lead_eventos_meta';

    /**
     * @var array<int, string>
     */
    protected $guarded = [];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'lead_id'    => 'integer',
        'intentos'   => 'integer',
        'event_time' => 'datetime',
        'enviado_at' => 'datetime',
        'respuesta'  => 'array',
        /* Contexto del navegador de un evento que pasó en el sitio (reserva desde la landing, 22/10/2026):
           IP, user agent, fbp, fbc y URL. Null en todos los demás. */
        'contexto_web' => 'array',
    ];

    /**
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     */
    public function lead()
    {
        return $this->belongsTo(Lead::class);
    }
}
