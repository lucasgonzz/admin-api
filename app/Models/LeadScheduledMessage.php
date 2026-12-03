<?php

namespace App\Models;

use App\Helpers\AppTime;
use App\Models\Concerns\UsesVirtualTime;
use Illuminate\Database\Eloquent\Model;

/**
 * Un mensaje de WhatsApp que un operador dejó PROGRAMADO para un lead y todavía no salió.
 *
 * Vive en su propia tabla y no como un estado más de `lead_messages` a propósito: ver el docblock
 * de la migración `2026_09_10_120000_create_lead_scheduled_messages_table` para el porqué completo
 * (en dos palabras: el historial que ve el agente de IA filtra por exclusión, así que un programado
 * ahí adentro se le leería como algo que ya se dijo).
 *
 * Cuando sale, se crea un `LeadMessage` normal y esta fila pasa a `enviado` apuntándolo con
 * `sent_lead_message_id`. Los frenos —cuáles se pueden programar y cuáles salen efectivamente—
 * viven todos en {@see \App\Services\LeadScheduledMessageService}, no acá.
 */
class LeadScheduledMessage extends Model
{
    /* Mismo trait que LeadMessage: el reloj virtual de local/tests tiene que valer para las dos
       tablas de la conversación, o un mensaje programado con tiempo virtual nacería con
       created_at real y la comparación contra scheduled_send_at daría cualquier cosa. */
    use UsesVirtualTime;

    /** Todavía no salió y nadie lo está mandando ahora mismo. */
    public const STATUS_PENDIENTE = 'pendiente';

    /**
     * Reclamado por una corrida del despacho, con el envío en vuelo o recién terminado.
     *
     * 🔴 Existe para que un mensaje NO se mande dos veces, y es la única defensa contra el caso que
     * el lock no puede cubrir: el proceso muere entre "Meta confirmó" y el `save()` final. Como
     * `scopeVencidos()` mira solo `pendiente`, una fila acá adentro no la vuelve a levantar nadie —
     * y si quedó colgada, la corrida siguiente la pasa a `error` diciendo que no se pudo confirmar
     * si salió, que es la verdad y es lo que el operador necesita para decidir a mano.
     *
     * Medido el 10/9/2026 antes de existir este estado: con un fallo determinista después del
     * envío, cinco corridas del comando fueron cinco WhatsApps al mismo lead, con la fila siempre
     * en `pendiente`.
     */
    public const STATUS_ENVIANDO = 'enviando';

    /** Salió por WhatsApp y quedó su LeadMessage en el hilo. */
    public const STATUS_ENVIADO = 'enviado';

    /** No va a salir: lo canceló una persona o lo canceló un freno del despacho. */
    public const STATUS_CANCELADO = 'cancelado';

    /** Se intentó mandarlo y no se pudo. Queda visible en la conversación con el motivo. */
    public const STATUS_ERROR = 'error';

    /**
     * Estados que siguen vivos para el operador: los que la conversación muestra.
     *
     * `error` cuenta como vivo aunque ya no vaya a salir solo — es justamente lo que el operador
     * tiene que ver para corregirlo. `enviando` dura segundos pero también viaja: es lo que explica
     * por qué en ese momento la burbuja no ofrece editar ni cancelar. Los `enviado` ya son un
     * LeadMessage normal y los `cancelado` no le sirven a nadie: ninguno de los dos va al SPA.
     *
     * @var array<int, string>
     */
    public const STATUSES_VISIBLES = [self::STATUS_PENDIENTE, self::STATUS_ENVIANDO, self::STATUS_ERROR];

    /** Texto escrito a mano por el operador. Solo se puede DENTRO de la ventana de 24 hs de Meta. */
    public const MODE_TEXTO_LIBRE = 'texto_libre';

    /** Plantilla Meta aprobada. Es la única salida cuando la ventana está (o va a estar) cerrada. */
    public const MODE_PLANTILLA = 'plantilla';

    /** Los dos modos posibles, para validar de un solo lugar. */
    public const MODES = [self::MODE_TEXTO_LIBRE, self::MODE_PLANTILLA];

    /** Lo canceló una persona desde el panel. */
    public const CANCELED_MANUAL = 'manual';

    /** El lead escribió después de programarlo y el programado tenía el check prendido. */
    public const CANCELED_LEAD_RESPONDIO = 'lead_respondio';

    /** El lead quedó marcado como que ya no recibe mensajes entre programar y enviar. */
    public const CANCELED_LEAD_NO_RECIBE = 'lead_no_recibe';

    /** El lead pasó a ser cliente entre programar y enviar. */
    public const CANCELED_LEAD_PROMOVIDO = 'lead_promovido';

    /** Al lead le sacaron el teléfono entre programar y enviar: no hay a dónde mandar. */
    public const CANCELED_SIN_TELEFONO = 'sin_telefono';

    /** El lead se cerró (ganado o perdido) entre programar y enviar. */
    public const CANCELED_LEAD_CERRADO = 'lead_cerrado';

    /**
     * El lead cambió de estado entre programar y enviar un paso del embudo (E3, misión embudo-whatsapp-precios): el paso
     * era de otro estado y ya no corresponde.
     */
    public const CANCELED_CAMBIO_DE_ESTADO = 'cambio_de_estado';

    /** El número del lead es el de un cliente (Soporte lo atiende): no recibe seguimientos de venta (simulación del embudo, U7). */
    public const CANCELED_ES_CLIENTE = 'es_cliente';

    /** Lo último que escribió el lead es la respuesta automática de un comercio: un seguimiento no se le manda a un contestador (U7). */
    public const CANCELED_AUTORRESPUESTA = 'autorrespuesta';

    /** El lead salió del embudo de ventas (`leads.fuera_del_embudo_motivo`, p. ej. un cliente con un reclamo de soporte) (U7). */
    public const CANCELED_FUERA_DEL_EMBUDO = 'fuera_del_embudo';

    /**
     * Un paso del embudo venció con una conversación pendiente (una pregunta sin contestar o una sugerencia de Martín sin
     * enviar), se lo pospuso y ya no entra en la ventana de 24 h o en la franja.
     */
    public const CANCELED_CONVERSACION_PENDIENTE = 'conversacion_pendiente';

    /** Un paso del embudo venció con el interruptor del flujo de entrada apagado. */
    public const CANCELED_FLUJO_APAGADO = 'flujo_apagado';

    /** Un paso del embudo ya no se pudo reprogramar al volver a anclarlo (quedó fuera de la ventana de 24 h). */
    public const CANCELED_REANCLADO = 'reanclado';

    /**
     * El lead tiene un compromiso de contacto vigente (misión leads-referidos-compromisos, E2): el próximo contacto ya está
     * acordado para una fecha, así que el seguimiento genérico del embudo queda suspendido.
     */
    public const CANCELED_COMPROMISO_VIGENTE = 'compromiso_vigente';

    /** Ronda 7: el lead está escalado a una persona con un motivo; los seguimientos de venta no salen mientras siga así. */
    public const CANCELED_ESCALADO = 'escalado';

    /**
     * Misión embudo-prueba-y-reunion-lucas: el paso `nuevo_30m` (la página a los 30 minutos) no salió porque, después de programarlo, ya le llegó al
     * lead un mensaje nuestro con comerciocity.com: no hace falta mandarle la página dos veces.
     */
    public const CANCELED_YA_TIENE_LA_PAGINA = 'ya_tiene_la_pagina';

    /** Un paso `link_*` programado antes del modo «prueba y reunión»: con el modo prendido Martín no pasa el link y el paso no se envía. */
    public const CANCELED_SIN_LINK_EN_EL_MODO = 'sin_link_en_el_modo';

    /**
     * Estados de un lead a los que NO se les programa ni se les manda un mensaje comercial.
     *
     * 🔴 Es la MISMA lista para las dos puertas —programar y despachar— a propósito. Hasta el
     * 10/9/2026 `cerrado_perdido` frenaba solo en el botón de la SPA y no en el backend, así que un
     * mensaje programado con el lead vivo salía igual después de que alguien lo marcara como
     * perdido. Un freno que vive en una sola punta no es un freno.
     *
     * @var array<int, string>
     */
    public const STATUSES_DE_LEAD_QUE_FRENAN = ['cerrado_ganado', 'cerrado_perdido'];

    protected $guarded = [];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'scheduled_send_at'        => 'datetime',
        'dispatch_started_at'      => 'datetime',
        'template_variables'       => 'array',
        'cancel_if_lead_replies'   => 'boolean',
        'lead_id'                  => 'integer',
        'baseline_lead_message_id' => 'integer',
        'sent_lead_message_id'     => 'integer',
        'created_by_admin_id'      => 'integer',
    ];

    /**
     * Lead al que se le va a mandar.
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     */
    public function lead()
    {
        return $this->belongsTo(Lead::class, 'lead_id');
    }

    /**
     * Los que todavía esperan su turno.
     *
     * @param \Illuminate\Database\Eloquent\Builder $query
     *
     * @return \Illuminate\Database\Eloquent\Builder
     */
    public function scopePendientes($query)
    {
        return $query->where('status', self::STATUS_PENDIENTE);
    }

    /**
     * Los pendientes cuya hora ya se cumplió: exactamente lo que el comando de cada minuto despacha.
     *
     * El "ahora" sale de AppTime y no de Carbon::now() por lo mismo que el trait de arriba: en
     * local con tiempo virtual, el reloj del sistema es el de AppTime y no el de la máquina.
     *
     * @param \Illuminate\Database\Eloquent\Builder $query
     *
     * @return \Illuminate\Database\Eloquent\Builder
     */
    public function scopeVencidos($query)
    {
        return $query->pendientes()->where('scheduled_send_at', '<=', AppTime::now());
    }

    /**
     * Los que quedaron reclamados por una corrida que nunca terminó de reportar.
     *
     * Es el equivalente de `deployments:vencer-colgados` y `leads:vencer-demo-setups-colgados` para
     * esta tabla: un estado intermedio sin nadie que lo destrabe es una fuga, no un estado. El
     * umbral lo pasa el servicio, derivado del peor caso real del envío.
     *
     * @param \Illuminate\Database\Eloquent\Builder $query
     * @param int                                   $segundos Antigüedad a partir de la cual se da por colgado.
     *
     * @return \Illuminate\Database\Eloquent\Builder
     */
    public function scopeColgados($query, int $segundos)
    {
        return $query->where('status', self::STATUS_ENVIANDO)
            ->whereNotNull('dispatch_started_at')
            ->where('dispatch_started_at', '<=', AppTime::now()->copy()->subSeconds($segundos));
    }
}
