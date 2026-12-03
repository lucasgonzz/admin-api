<?php

namespace App\Services;

use App\Jobs\GenerateLeadAiSuggestionJob;
use App\Models\Lead;
use App\Models\LeadMessage;
use App\Services\LeadConversationAiState;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Programa la sugerencia de Claude tras mensajes entrantes del lead, con demora configurable y reinicio (debounce).
 *
 * Cada nuevo inbound incrementa un token en caché; solo el job cuyo token coincide ejecuta la llamada a Claude.
 * Si llegan más mensajes antes de que termine la espera o la API, el token queda obsoleto y el resultado se descarta.
 */
class LeadAiSuggestionScheduler
{
    /** Prefijo de clave de caché por lead. */
    private const CACHE_KEY_PREFIX = 'lead_ai_suggestion_schedule_token:';

    /** Prefijo de la marca «hay una generación agendada» por lead: guarda el token y el último mensaje al agendar. */
    private const CACHE_KEY_GENERACION_PREFIX = 'lead_ai_suggestion_generacion_agendada:';

    /** Segundos extra sobre la demora que dura esa marca (cubre cola lenta y la generación en curso). */
    private const GENERACION_MARGEN_SEGUNDOS = 900;

    /** TTL de la clave de token (cubre demoras largas y cola lenta). */
    private const CACHE_TTL_SECONDS = 7200;

    /**
     * Reinicia la espera y programa un job diferido para pedir sugerencia a Claude.
     *
     * No hace nada en el primer mensaje entrante del lead (onboarding sin IA), salvo que el lead haya
     * reservado su demo desde la landing (ver {@see responde_el_primer_mensaje()}).
     *
     * @param int $lead_id ID del lead que recibió el inbound.
     *
     * @return void
     */
    public function schedule_after_lead_inbound(int $lead_id): void
    {
        $lead_inbound_count = LeadMessage::query()
            ->where('lead_id', $lead_id)
            ->where('sender', 'lead')
            ->count();

        if ($lead_inbound_count <= 1 && ! self::responde_el_primer_mensaje($lead_id)) {
            return;
        }

        $lead = Lead::query()->with('messages')->find($lead_id);
        if ($lead === null) {
            return;
        }

        // El setter puede desactivar Claude por lead; no programar sugerencia automática.
        if (! $lead->claude_auto_reply) {
            Log::channel('daily')->debug('LeadAiSuggestionScheduler: omitido (claude_auto_reply desactivado).', [
                'lead_id' => $lead_id,
            ]);

            return;
        }

        /* Modo «prueba y reunión»: el primer mensaje con pregunta quedó "respondido" por las 4 burbujas automáticas, pero la IA todavía tiene que
           contestarlo (ver LeadPruebaYReunionService::la_ia_debe_contestar_el_primer_mensaje). Con el modo apagado no cambia nada. */
        if (! LeadConversationAiState::has_unanswered_lead_messages($lead) && ! LeadPruebaYReunionService::la_ia_debe_contestar_el_primer_mensaje($lead)) {
            Log::channel('daily')->debug('LeadAiSuggestionScheduler: omitido (sin mensajes del lead sin responder).', [
                'lead_id' => $lead_id,
            ]);

            return;
        }

        // Nuevo inbound del lead: descartar sugerencias pendientes obsoletas y reprogramar Claude.
        // (Mismo criterio que SupportAiSuggestionScheduler: el lead siguió escribiendo.)
        $delay_seconds = LeadWhatsappOnboardingSettings::get_ai_suggestion_delay_seconds();

        /*
         * El barrido puede saltear sugerencias que están saliendo por WhatsApp justo ahora. Cuando
         * eso pasa, el GenerateLeadAiSuggestionJob que se despacha unas líneas más abajo se va a
         * omitir (ve la sugerencia todavía en 'sugerido'), y el mensaje que el lead acaba de
         * escribir quedaría sin respuesta.
         *
         * 🔴 Acá NO se resuelve. El re-disparo lo hace LeadSuggestionSendService cuando el envío
         * termina, consumiendo la marca de inbound diferido que el barrido dejó por cada id
         * salteado. Es a propósito: desde acá lo único que se podría hacer es adivinar un plazo
         * ("reintentá en 60s"), y un plazo que casi siempre alcanza es la misma familia de error que
         * esta misión arregla — con 6 partes y reintentos el envío pasa los 130 segundos. El único
         * que sabe cuándo terminó el envío es el que lo estaba haciendo.
         *
         * El retorno queda en el log para que, si esto vuelve a aparecer, se vea de una que hubo un
         * envío en curso en ese momento.
         */
        $hubo_envios_en_curso = $this->clear_stale_pending_suggestions($lead_id);

        $schedule_token = $this->bump_schedule_token($lead_id);

        $this->dispatch_generate_job($lead_id, $schedule_token, $delay_seconds);
        $this->marcar_generacion_agendada($lead_id, $schedule_token, $delay_seconds);

        Log::channel('daily')->debug('LeadAiSuggestionScheduler: sugerencia IA reprogramada.', [
            'lead_id'                => $lead_id,
            'delay_seconds'          => $delay_seconds,
            'schedule_token'         => $schedule_token,
            'inbound_count'          => $lead_inbound_count,
            'hubo_envios_en_curso'   => $hubo_envios_en_curso,
        ]);
    }

    /**
     * ¿Hay una generación de la IA agendada o en curso, con el token vigente, para este lead? (DECISIONES-E2 punto 16.)
     *
     * Es la generación que el debounce ya tiene en marcha: si se toma el camino literal mientras tanto, se renovaría el token y
     * esa generación se descartaría sin que nadie conteste lo que el lead preguntó. Deja de haber una cuando el token cambió
     * o cuando ya salió su producto: un mensaje del sistema posterior al agendado que no sea un automático del flujo.
     *
     * @param int $lead_id
     *
     * @return bool
     */
    public function hay_generacion_agendada(int $lead_id): bool
    {
        $marca = Cache::get(self::CACHE_KEY_GENERACION_PREFIX . $lead_id);
        if (! is_array($marca) || ! isset($marca['token'], $marca['ultimo_mensaje_id'])) {
            return false;
        }

        if (! $this->is_schedule_token_current($lead_id, (int) $marca['token'])) {
            return false;
        }

        $termino = LeadMessage::query()
            ->where('lead_id', $lead_id)
            ->where('sender', 'sistema')
            ->where('is_status_event', false)
            ->where('id', '>', (int) $marca['ultimo_mensaje_id'])
            ->where(function ($query) {
                $query->whereNull('system_message_kind')
                    ->orWhereNotIn('system_message_kind', LeadFlujoEntradaService::kinds_automaticos());
            })
            ->exists();

        return ! $termino;
    }

    /**
     * Deja la marca de que hay una generación agendada para el lead.
     *
     * @param int $lead_id
     * @param int $schedule_token
     * @param int $delay_seconds
     *
     * @return void
     */
    private function marcar_generacion_agendada(int $lead_id, int $schedule_token, int $delay_seconds): void
    {
        Cache::put(self::CACHE_KEY_GENERACION_PREFIX . $lead_id, [
            'token'             => $schedule_token,
            'ultimo_mensaje_id' => (int) LeadMessage::query()->where('lead_id', $lead_id)->max('id'),
        ], $delay_seconds + self::GENERACION_MARGEN_SEGUNDOS);
    }

    /**
     * Prepara el terreno para que un inbound lo conteste el camino LITERAL del flujo de entrada (en vez de la IA), con las mismas
     * defensas que {@see schedule_after_lead_inbound()} (misión embudo-whatsapp-precios, E2, DECISIONES-E2 punto 13):
     *  - descarta las sugerencias viejas sin enviar (nunca los seguimientos ni las que se están enviando en este momento);
     *  - renueva el token del debounce, para que una generación de la IA que ya arrancó se descarte al terminar y el lead no
     *    reciba dos veces lo mismo.
     *
     * Si una sugerencia se está enviando ahora mismo NO se toma el literal: devuelve false y el llamador sigue el camino normal
     * (`schedule_after_lead_inbound`), que anota el inbound durante el envío.
     *
     * @param int $lead_id
     *
     * @return bool true si puede salir el literal; false si hay un envío en curso.
     */
    public function preparar_para_el_literal(int $lead_id): bool
    {
        if ($this->clear_stale_pending_suggestions($lead_id)) {
            return false;
        }

        $this->bump_schedule_token($lead_id);

        return true;
    }

    /**
     * ¿El agente contesta el PRIMER mensaje de este lead? Solo si reservó su demo desde la landing
     * (misión demo-autogestionada-landing, 22/10/2026, D11 del plan) o, con el flujo de entrada nuevo prendido,
     * si ese primer mensaje es una PREGUNTA y se le deben puntos (misión embudo-whatsapp-precios, E2, §2.2.2): a ese
     * lead no le sale ningún literal, así que le contesta la IA ya en su primer mensaje.
     *
     * 🔴 POR QUÉ el gate «la IA espera al segundo mensaje» no aplica a este lead. El gate existe porque al
     * primer mensaje de un lead nuevo lo contesta el onboarding (bienvenida + presentación), y el agente
     * entra recién cuando el lead responde. El lead que reservó desde la web ya está en `demo_agendada`
     * cuando escribe por primera vez: el onboarding no corre (`should_run_onboarding()` exige `nuevo`), y
     * con el gate su primer mensaje —casi siempre una duda sobre la demo que acaba de reservar— quedaba
     * sin respuesta automática hasta que escribiera otra vez. Lo usan este scheduler y
     * `GenerateLeadAiSuggestionJob`, que repite el gate antes de llamar al modelo.
     *
     * @param int $lead_id
     *
     * @return bool
     */
    public static function responde_el_primer_mensaje(int $lead_id): bool
    {
        if (Lead::query()->whereKey($lead_id)->whereNotNull('demo_reservada_desde_landing_at')->exists()) {
            return true;
        }

        /* 🔴 Un lead que llegó por otro medio (referido, WhatsApp personal, llamada) tampoco pasa por el onboarding: el
           evento de su alta ya es historial en el hilo. Sin esto su primer mensaje quedaba SIN RESPUESTA (misión
           leads-referidos-compromisos, PLAN §1.2). */
        $lead = Lead::query()->find($lead_id);
        if ($lead !== null && LeadOrigenService::es_externo($lead)) {
            return true;
        }

        return LeadFlujoEntradaService::ia_contesta_el_primer_mensaje($lead_id);
    }

    /**
     * Invalida el job automático de sugerencia IA pendiente (p. ej. pedido manual del setter).
     *
     * No encola un reemplazo: el setter o el siguiente inbound volverán a programar si corresponde.
     *
     * @param int $lead_id
     *
     * @return void
     */
    public function cancel_scheduled_suggestion(int $lead_id): void
    {
        $this->bump_schedule_token($lead_id);

        Log::channel('daily')->debug('LeadAiSuggestionScheduler: sugerencia automática cancelada.', [
            'lead_id' => $lead_id,
        ]);
    }

    /**
     * Indica si el token del job sigue siendo el último programado para ese lead.
     *
     * @param int $lead_id
     * @param int $schedule_token Token capturado al encolar el job.
     *
     * @return bool
     */
    public function is_schedule_token_current(int $lead_id, int $schedule_token): bool
    {
        $current = Cache::get($this->cache_key($lead_id));

        return (int) $current === $schedule_token;
    }

    /**
     * Descarta una sugerencia obsoleta y sincroniza flags del lead.
     *
     * @param LeadMessage $message Mensaje `sugerido` creado por un job ya invalidado.
     *
     * @return void
     */
    public function discard_obsolete_suggestion(LeadMessage $message): void
    {
        $lead_id = (int) $message->lead_id;
        $message_id = (int) $message->id;

        (new LeadAiSuggestionAutoSendScheduler())->cancel_for_message($message_id);

        $message->delete();

        $lead = Lead::query()->find($lead_id);
        if ($lead !== null) {
            $lead->sync_suggestion_flags();
        }

        LeadBroadcastService::emit_conversation_updated($lead_id, $message_id);

        Log::channel('daily')->info('LeadAiSuggestionScheduler: sugerencia obsoleta descartada (mensajes nuevos del lead).', [
            'lead_id'    => $lead_id,
            'message_id' => $message_id,
        ]);
    }

    /**
     * Elimina sugerencias IA pendientes de aprobación cuando el lead sigue escribiendo, salteando
     * las que en este instante se están enviando por WhatsApp en otro request.
     *
     * Cancela también jobs de envío automático asociados y notifica a la conversación abierta.
     *
     * @param int $lead_id
     *
     * @return bool True si se salteó al menos una sugerencia por estar en pleno envío. El llamador
     *              lo usa sólo para el log: la reprogramación de la sugerencia siguiente la dispara
     *              el propio servicio de envío al terminar, con la marca de inbound diferido que se
     *              anota acá.
     */
    private function clear_stale_pending_suggestions(int $lead_id): bool
    {
        $pending_ids = LeadMessage::query()
            ->where('lead_id', $lead_id)
            ->where('status', 'sugerido')
            ->where('is_followup', false)
            ->pluck('id');

        if ($pending_ids->isEmpty()) {
            return false;
        }

        $en_curso      = new LeadSuggestionEnvioEnCurso();
        $ids_a_borrar  = [];
        $ids_salteados = [];

        foreach ($pending_ids as $pending_id) {
            /*
             * 🔴 Esta sugerencia se está enviando por WhatsApp EN ESTE MOMENTO, en otro request.
             * Borrarla acá es exactamente lo que produjo el incidente: el lead recibía el mensaje
             * —su contestador automático contestaba, que es lo que dispara este mismo barrido— y el
             * hilo le mostraba al setter un bloque rojo "No se pudo enviar la sugerencia por
             * WhatsApp" que era falso. LeadMessage no usa SoftDeletes: el DELETE es real y no hay
             * vuelta atrás.
             *
             * NO se resuelve con una transacción ni con un lock de fila: al que hay que esperar no
             * es un UPDATE de la base, es un POST a Kapso con pausas de 1200ms entre partes y
             * backoff de hasta 3500ms por reintento. Tener una transacción abierta durante segundos
             * contra la API de WhatsApp es peor enfermedad que la que cura.
             */
            if ($en_curso->esta_en_curso((int) $pending_id)) {
                $ids_salteados[] = (int) $pending_id;

                /*
                 * Y hay que dejar anotado que el inbound llegó: como esta sugerencia sobrevive, el
                 * GenerateLeadAiSuggestionJob que se despacha abajo la va a ver todavía en
                 * 'sugerido' y se va a omitir (has_pending_non_followup_suggestion), dejando al lead
                 * sin respuesta. LeadSuggestionSendService consume esta marca al terminar el envío y
                 * vuelve a llamar a schedule_after_lead_inbound(), ya con el mensaje en 'enviado'.
                 */
                $en_curso->anotar_inbound_durante_el_envio((int) $pending_id);

                continue;
            }

            $ids_a_borrar[] = (int) $pending_id;
        }

        if (! empty($ids_salteados)) {
            Log::channel('daily')->info('LeadAiSuggestionScheduler: sugerencias NO descartadas porque se están enviando en este momento.', [
                'lead_id'     => $lead_id,
                'message_ids' => $ids_salteados,
            ]);
        }

        /* Si todo lo pendiente estaba en vuelo no queda nada que borrar: no se toca la base ni se
           emite el broadcast, que sólo tendría sentido si algo hubiera cambiado en el hilo. */
        if (! empty($ids_a_borrar)) {
            Log::channel('daily')->info('LeadAiSuggestionScheduler: sugerencias pendientes descartadas (nuevo mensaje del lead).', [
                'lead_id'      => $lead_id,
                'message_ids'  => $ids_a_borrar,
            ]);

            $auto_send_scheduler = new LeadAiSuggestionAutoSendScheduler();
            foreach ($ids_a_borrar as $pending_id) {
                $auto_send_scheduler->cancel_for_message($pending_id);
            }

            LeadMessage::query()->whereIn('id', $ids_a_borrar)->delete();

            $lead = Lead::query()->find($lead_id);
            if ($lead !== null) {
                $lead->sync_suggestion_flags();
            }

            LeadBroadcastService::emit_conversation_updated($lead_id);
        }

        return ! empty($ids_salteados);
    }

    /**
     * Encola el job de sugerencia IA con demora en cola o ejecución inmediata tras el webhook.
     *
     * Con demora 0 usa conexión sync + afterResponse para no depender de `queue:work`
     * (QUEUE_CONNECTION=database).
     *
     * @param int $lead_id
     * @param int $schedule_token
     * @param int $delay_seconds
     *
     * @return void
     */
    private function dispatch_generate_job(int $lead_id, int $schedule_token, int $delay_seconds): void
    {
        $pending_dispatch = GenerateLeadAiSuggestionJob::dispatch($lead_id, $schedule_token);

        if ($delay_seconds > 0) {
            $pending_dispatch->delay(now()->addSeconds($delay_seconds));

            return;
        }

        $pending_dispatch->onConnection('sync')->afterResponse();
    }

    /**
     * Incrementa el token de programación del lead y lo persiste en caché.
     *
     * @param int $lead_id
     *
     * @return int Token nuevo asignado al job.
     */
    private function bump_schedule_token(int $lead_id): int
    {
        $cache_key = $this->cache_key($lead_id);
        $current = (int) Cache::get($cache_key, 0);
        $next = $current + 1;

        Cache::put($cache_key, $next, self::CACHE_TTL_SECONDS);

        return $next;
    }

    /**
     * Arma la clave de caché para el token de debounce del lead.
     *
     * @param int $lead_id
     *
     * @return string
     */
    private function cache_key(int $lead_id): string
    {
        return self::CACHE_KEY_PREFIX.$lead_id;
    }
}
