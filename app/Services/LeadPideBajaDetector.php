<?php

namespace App\Services;

use App\Helpers\AppTime;
use App\Models\Lead;
use App\Models\LeadMessage;
use Illuminate\Support\Facades\Log;

/**
 * Detector del pedido de baja: el lead pide que no le escribamos más (misión simulacion-embudo-perfiles, U3 y U7).
 *
 * Caso Brian (simulación del 28/11): «no me escriban más» seguía recibiendo seguimientos. El modelo devuelve la clave `pide_baja`;
 * este detector es la red de seguridad determinista sobre el último mensaje del lead. Lista corta y literal (riesgo R5 del plan):
 * «escribime más tarde» NO es una baja.
 *
 * Además concentra el resto del «ruido» del embudo de U7 (misma unidad, mismo punto de enganche en `LeadAiService`): la baja
 * confirmada y marcada, la autorrespuesta de un comercio que no se contesta y el cliente con un reclamo de soporte que sale del
 * embudo de ventas.
 */
class LeadPideBajaDetector
{
    /** Lo que se le contesta a quien pide la baja (Lucas, 29/11/2026). Debe coincidir con el conocimiento de Martín. */
    const FRASE_BAJA = 'Listo, no te escribimos más. Si algún día lo necesitás, escribinos por acá.';

    /** Motivo con el que queda marcado `no_recibe_mensajes_motivo` el lead que pidió la baja. */
    const MOTIVO_BAJA = 'pidio_baja';

    /** Motivo de `leads.fuera_del_embudo_motivo` del cliente que escribió a ventas por un tema de soporte. */
    const FUERA_DEL_EMBUDO_CLIENTE_SOPORTE = 'cliente_soporte';

    /** Motivo de la escalada del cliente con un reclamo de soporte (lo ve Lucas en rojo y en la tarea). */
    const MOTIVO_CLIENTE_CON_RECLAMO = 'Cliente con un reclamo de soporte escribió a ventas';

    /** Texto del evento de estado que deja una autorrespuesta que no se contesta. */
    const EVENTO_AUTORRESPUESTA = 'Autorrespuesta automática: no se contesta';

    /** Tope de palabras de un mensaje que el detector decide solo: más largo lo decide el modelo con `pide_baja`. */
    private const PALABRAS_MAXIMAS = 8;

    /**
     * Patrones ANCLADOS sobre el texto normalizado (minúsculas, sin tildes ni signos): el mensaje entero es un pedido de baja dirigido a
     * nosotros, sin sujeto tercero («mis clientes dejen de…»), sin tiempo, día, canal ni formato («los sábados», «hoy», «por audio») y sin
     * pregunta. Admiten un encabezado («por favor», «hola», «quiero que», «les pido que») y un cierre («gracias», «por favor», «ya»).
     *
     * @var array<int, string>
     */
    private const PATRONES = [
        /* «no me escriban más», «no me escribas más», «no me molesten más», «no me manden más mensajes». */
        '/^no me (escriban|escribas|escriba|escribis|molesten|manden|envien) mas( mensajes| mensaje| nada| whatsapp)?$/',
        /* «dejen de escribirme», «deja de mandarme mensajes», «dejenme de escribir». */
        '/^(dejen|deja|dejame|dejenme) de (escribirme|mandarme|molestarme|enviarme|escribir|molestar)( mensajes)?$/',
        /* «dame de baja», «denme de baja», «quiero darme de baja», «dame de baja de la lista». */
        '/^(dame|denme|darme) de baja( de la lista| de la base)?$/',
        /* «sacame / borrame de la lista». */
        '/^(borrame|borrenme|sacame|saquenme|eliminame|eliminenme) de (la|su|esa|esta) (lista|base|contactos)$/',
    ];

    /** Encabezados y cierres permitidos alrededor del pedido (sobre texto normalizado). */
    private const ENCABEZADO = '/^((por favor|hola|buenas|mira|che|quiero que|les pido que|te pido que|pido que|necesito que|quiero|necesito) )+/';
    private const CIERRE = '/( (por favor|gracias|muchas gracias|ya|ahora|de una vez))+$/';

    /**
     * ¿El texto es, entero, un pedido corto de que no le escribamos más? Es deliberadamente estrecho (riesgo R5 del plan): un falso positivo
     * le manda «no te escribimos más» a un lead interesado y lo marca no_recibe. Todo lo que no sea un pedido corto y completo (terceros,
     * días, canales, formatos, preguntas, mensajes largos) lo decide el modelo con su clave `pide_baja`.
     *
     * @param string $texto Mensaje del lead.
     *
     * @return bool
     */
    public static function pide_baja(string $texto): bool
    {
        if (strpos($texto, '?') !== false || strpos($texto, '¿') !== false) {
            return false;
        }

        $normalizado = LeadPidePersonaDetector::normalizar($texto);
        if ($normalizado === '' || count(explode(' ', $normalizado)) > self::PALABRAS_MAXIMAS + 4) {
            return false;
        }

        /* Sin encabezado ni cierre, lo que queda tiene que ser corto y ser el pedido entero. */
        $nucleo = trim((string) preg_replace(self::CIERRE, '', (string) preg_replace(self::ENCABEZADO, '', $normalizado)));
        if ($nucleo === '' || count(explode(' ', $nucleo)) > self::PALABRAS_MAXIMAS) {
            return false;
        }

        foreach (self::PATRONES as $patron) {
            if (preg_match($patron, $nucleo) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * Aplica el pedido de baja al paquete del agente: si el lead pidió que no le escribamos más (clave `pide_baja` del modelo o frase
     * detectada en su último mensaje), el mensaje pasa a ser SÓLO {@see self::FRASE_BAJA}, el estado no se mueve, se descartan las
     * acciones de agenda y el lead queda marcado `no_recibe_mensajes_at` con motivo `pidio_baja` (frena todos los programados).
     *
     * La marca se pone al generar: la confirmación sale igual (el envío del agente no mira esa marca, que sólo frena seguimientos y
     * mensajes programados). Un lead que ya está dado de baja no se vuelve a confirmar: el paquete queda como vino.
     *
     * @param Lead                 $lead   Lead del turno.
     * @param array<string, mixed> $parsed Paquete del agente.
     *
     * @return array<string, mixed> El paquete, con la confirmación de la baja si correspondía.
     */
    public static function aplicar_baja_al_paquete(Lead $lead, array $parsed): array
    {
        if ($lead->no_recibe_mensajes_at !== null) {
            return $parsed;
        }

        $pide = ! empty($parsed['pide_baja']);
        if (! $pide) {
            $ultimo = self::ultimo_entrante_del_lead($lead);
            $pide   = $ultimo !== null && self::pide_baja((string) $ultimo->content);
        }
        if (! $pide) {
            return $parsed;
        }

        $ahora = AppTime::now();
        Lead::query()->whereKey((int) $lead->id)->update(['no_recibe_mensajes_at' => $ahora, 'no_recibe_mensajes_motivo' => self::MOTIVO_BAJA]);
        $lead->no_recibe_mensajes_at     = $ahora;
        $lead->no_recibe_mensajes_motivo = self::MOTIVO_BAJA;

        /* Sólo la confirmación: nada de preguntas de venta, ni cambio de estado, ni agenda, ni ficha para Juan. */
        $parsed['mensaje_sugerido']        = self::FRASE_BAJA;
        $parsed['estado_sugerido']         = (string) $lead->status;
        $parsed['agendar_demo']            = null;
        $parsed['solicita_disponibilidad'] = false;
        unset($parsed['cita_del_si'], $parsed['ficha_para_juan'], $parsed['motivo_interes']);

        Log::channel('daily')->info('LeadPideBajaDetector: el lead pidió la baja; se confirma y queda marcado como «no recibe mensajes».', ['lead_id' => (int) $lead->id]);

        return $parsed;
    }

    /**
     * Aplica al paquete el caso del cliente que escribió a ventas con un reclamo de soporte (clave `es_cliente_con_reclamo`): el lead
     * sale del embudo de ventas (`fuera_del_embudo_motivo = cliente_soporte`, frena los seguimientos) y se escala a una persona con su
     * motivo (queda en rojo y primero, con su tarea). El agente sigue contestando: le dice que Soporte lo atiende.
     *
     * Sólo cuenta la clave del modelo, no el solo teléfono de cliente: el número de un admin o de un cliente que pregunta por otra
     * cosa no tiene por qué salir del embudo (el bloque del turno y el freno de los seguimientos ya cubren el teléfono).
     *
     * @param Lead                 $lead   Lead del turno.
     * @param array<string, mixed> $parsed Paquete del agente.
     *
     * @return array<string, mixed> El paquete, con la escalada si correspondía.
     */
    public static function aplicar_cliente_al_paquete(Lead $lead, array $parsed): array
    {
        if (empty($parsed['es_cliente_con_reclamo']) || trim((string) $lead->fuera_del_embudo_motivo) !== '') {
            return $parsed;
        }

        Lead::query()->whereKey((int) $lead->id)->update(['fuera_del_embudo_motivo' => self::FUERA_DEL_EMBUDO_CLIENTE_SOPORTE]);
        $lead->fuera_del_embudo_motivo = self::FUERA_DEL_EMBUDO_CLIENTE_SOPORTE;

        if (empty($parsed['requiere_intervencion_humana'])) {
            $parsed['requiere_intervencion_humana'] = true;
            $parsed['motivo_intervencion']          = self::MOTIVO_CLIENTE_CON_RECLAMO;
        } elseif (trim((string) ($parsed['motivo_intervencion'] ?? '')) === '') {
            $parsed['motivo_intervencion'] = self::MOTIVO_CLIENTE_CON_RECLAMO;
        }

        return $parsed;
    }

    /**
     * Deja asentada una autorrespuesta de un comercio (clave `es_autorrespuesta` del modelo): marca el último entrante, lo da por atendido
     * (así ninguna generación futura lo toma como «sin responder») y deja un evento de estado en el hilo. NO se crea ninguna respuesta.
     *
     * @param Lead $lead Lead del turno.
     *
     * @return LeadMessage El evento de estado que quedó en el hilo (no es un saliente).
     */
    public static function registrar_autorrespuesta(Lead $lead): LeadMessage
    {
        $ultimo = self::ultimo_entrante_del_lead($lead);
        if ($ultimo !== null) {
            LeadMessage::query()->whereKey((int) $ultimo->id)->update(['es_autorrespuesta' => true]);
            if ((int) $ultimo->id > (int) ($lead->atendido_hasta_message_id ?? 0)) {
                Lead::query()->whereKey((int) $lead->id)->update(['atendido_hasta_message_id' => (int) $ultimo->id]);
            }
        }

        Log::channel('daily')->info('LeadPideBajaDetector: autorrespuesta de un comercio; no se contesta.', ['lead_id' => (int) $lead->id]);

        return LeadMessage::create([
            'lead_id'               => (int) $lead->id,
            'sender'                => 'sistema',
            'content'               => self::EVENTO_AUTORRESPUESTA,
            'status'                => 'enviado',
            'is_followup'           => false,
            'is_status_event'       => true,
            'requiere_verificacion' => false,
        ]);
    }

    /**
     * ¿Lo último que escribió el lead es una autorrespuesta? Es el freno de los seguimientos: a un contestador no se le manda nada.
     *
     * @param Lead $lead Lead a mirar.
     *
     * @return bool
     */
    public static function el_ultimo_entrante_es_autorrespuesta(Lead $lead): bool
    {
        $ultimo = self::ultimo_entrante_del_lead($lead);

        return $ultimo !== null && (bool) $ultimo->es_autorrespuesta;
    }

    /**
     * El bloque que lee el agente cuando el lead es un cliente (su número es el de un cliente activo, de su equipo o de un admin, o
     * ya salió del embudo por un reclamo de soporte): no se le vende y se lo manda a Soporte.
     *
     * @param Lead $lead Lead del turno.
     *
     * @return string Vacío si el lead es un lead más.
     */
    public static function bloque_de_cliente_para_el_agente(Lead $lead): string
    {
        $es_cliente = trim((string) $lead->fuera_del_embudo_motivo) === self::FUERA_DEL_EMBUDO_CLIENTE_SOPORTE
            || (new ClientPhoneDirectory())->es_lead_de_un_cliente($lead);
        if (! $es_cliente) {
            return '';
        }

        return "\nES CLIENTE: no le vendas ni le hagas preguntas de venta. Decile que ya le pediste a una persona del equipo que revise su caso y que Soporte lo atiende en el chat del sistema (Agentes → Soporte) o por el WhatsApp de Soporte. Si lo que escribe es un reclamo de soporte, devolvé `es_cliente_con_reclamo: true`.\n";
    }

    /**
     * El último mensaje del lead (no evento de estado): su texto o la transcripción de su audio.
     *
     * @param Lead $lead Lead a mirar.
     *
     * @return LeadMessage|null
     */
    private static function ultimo_entrante_del_lead(Lead $lead)
    {
        return LeadMessage::query()
            ->where('lead_id', (int) $lead->id)
            ->where('sender', 'lead')
            ->where(function ($consulta) {
                $consulta->whereNull('is_status_event')->orWhere('is_status_event', false);
            })
            ->orderByDesc('id')
            ->first();
    }
}
