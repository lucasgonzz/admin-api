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

    /**
     * Patrones sobre el texto normalizado (minúsculas, sin tildes ni signos).
     *
     * @var array<int, string>
     */
    private const PATRONES = [
        /* «no me escriban más», «no me escribas más», «no me escriba mas», pero NO «no me escribas más tarde de las 18» ni «no me
           escriban más temprano / después de…»: con una continuación temporal el lead pide un horario, no la baja. */
        '/\bno\s+me\s+escrib(an|as|a|ais|is)\s+mas\b(?!\s+(tarde|temprano|despues|luego|antes|de\s|a\s+(la|las)\b|por\s+la\b|en\s+(la|el)\b|durante|fuera|hasta|cuando))/',
        /* «dejen de escribirme», «deja de mandarme mensajes», «dejenme de escribir»: siempre dirigido a nosotros (con «me»). Nunca el
           infinitivo suelto: «quiero dejar de escribir todo a mano» habla de su cuaderno, no de nosotros. */
        '/\b(dejen|deja|dejame|dejenme|dejar)\s+de\s+(escribirme|mandarme|molestarme|enviarme)\b/',
        '/\b(dejame|dejenme)\s+de\s+(escribir|molestar|mandar)\b/',
        /* «no quiero recibir más mensajes / más nada / más publicidad», «no quiero que me manden más mensajes». */
        '/\bno\s+quiero\s+(recibir|que\s+me\s+manden|que\s+me\s+envien)\s+mas\s+(mensajes|mensaje|whatsapp|wasap|wasaps|msj|nada|publicidad|propaganda|promociones|info|informacion|textos)\b/',
        /* «no quiero que me escriban más» (con la misma salvedad temporal que arriba). */
        '/\bno\s+quiero\s+que\s+me\s+escriban\s+mas\b(?!\s+(tarde|temprano|despues|luego|antes|de\s|a\s+(la|las)\b|por\s+la\b|en\s+(la|el)\b|durante|fuera|hasta|cuando))/',
        /* «no me manden / envíen / molesten más» + mensajes o nada o el final de la frase. «No me llamen más» NO es una baja de WhatsApp
           (pide que no los llamemos, y el lead puede querer que le escribamos). */
        '/\bno\s+me\s+(manden|envien|molesten)\s+mas(\s+(mensajes|mensaje|whatsapp|wasap|wasaps|msj|nada|publicidad|propaganda|promociones|info|informacion|por\s+favor|gracias|ya)\b|\s*$)/',
        /* «borrame / borrenme de la lista», «sacame de la lista». */
        '/\b(borrame|borrenme|sacame|saquenme|eliminame|eliminenme)\s+de\s+(la|su|sus|esa|esta)\s+(lista|base|listas|contactos)\b/',
        /* «dame de baja», «denme de baja», «quiero darme de baja» (sin otra cosa de la que darse de baja: «darme de baja de AFIP» no). */
        '/\b(dame|denme)\s+de\s+baja\b/',
        '/\bdarme\s+de\s+baja\s*$/',
        '/\bdarme\s+de\s+baja\s+de\s+(la|esta|su|sus|esa)\s+(lista|base|listas|contactos|mensajes)\b/',
    ];


    /**
     * ¿El texto pide que no le escribamos más?
     *
     * @param string $texto Mensaje del lead.
     *
     * @return bool
     */
    public static function pide_baja(string $texto): bool
    {
        $normalizado = LeadPidePersonaDetector::normalizar($texto);
        if ($normalizado === '') {
            return false;
        }

        foreach (self::PATRONES as $patron) {
            if (preg_match($patron, $normalizado) === 1) {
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
