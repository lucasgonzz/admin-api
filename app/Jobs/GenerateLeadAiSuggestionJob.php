<?php

namespace App\Jobs;

use App\Events\LeadAiSuggestionFinished;
use App\Events\LeadAiSuggestionGenerating;
use App\Models\Lead;
use App\Models\LeadMessage;
use App\Services\LeadAiService;
use App\Services\LeadAiSuggestionScheduler;
use App\Services\LeadConversationAiState;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Genera sugerencia de Claude tras la demora configurada, solo si no hubo nuevos mensajes del lead (debounce).
 */
class GenerateLeadAiSuggestionJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * @var int ID del lead.
     */
    private $lead_id;

    /**
     * @var int Token de programación; debe coincidir con caché al ejecutar.
     */
    private $schedule_token;

    /**
     * @param int $lead_id
     * @param int $schedule_token
     */
    public function __construct(int $lead_id, int $schedule_token)
    {
        $this->lead_id = $lead_id;
        $this->schedule_token = $schedule_token;
    }

    /**
     * Llama a Claude si el token sigue vigente; descarta el resultado si hubo mensajes nuevos durante la API.
     *
     * @param LeadAiService              $lead_ai_service
     * @param LeadAiSuggestionScheduler  $scheduler
     *
     * @return void
     */
    public function handle(LeadAiService $lead_ai_service, LeadAiSuggestionScheduler $scheduler): void
    {
        if (! $scheduler->is_schedule_token_current($this->lead_id, $this->schedule_token)) {
            Log::channel('daily')->debug('GenerateLeadAiSuggestionJob: omitido (token de debounce obsoleto).', [
                'lead_id'         => $this->lead_id,
                'schedule_token'  => $this->schedule_token,
            ]);

            return;
        }

        $lead = Lead::query()->with('messages')->find($this->lead_id);
        if ($lead === null) {
            Log::channel('daily')->warning('GenerateLeadAiSuggestionJob: lead no encontrado.', [
                'lead_id' => $this->lead_id,
            ]);

            return;
        }

        $lead_inbound_count = LeadMessage::query()
            ->where('lead_id', $lead->id)
            ->where('sender', 'lead')
            ->count();

        /* El mismo gate del scheduler, con la misma excepción: el lead que reservó su demo desde la
           landing recibe respuesta desde su primer mensaje (D11, 22/10/2026). */
        if ($lead_inbound_count <= 1 && ! LeadAiSuggestionScheduler::responde_el_primer_mensaje((int) $lead->id)) {
            return;
        }

        /* Mismo criterio que el scheduler: en el modo «prueba y reunión» el primer mensaje con pregunta sigue pendiente de la IA aunque las 4
           burbujas automáticas ya salieron. Con el modo apagado no cambia nada. */
        if (! LeadConversationAiState::has_unanswered_lead_messages($lead) && ! \App\Services\LeadPruebaYReunionService::la_ia_debe_contestar_el_primer_mensaje($lead)) {
            Log::channel('daily')->debug('GenerateLeadAiSuggestionJob: omitido (sin mensajes del lead sin responder).', [
                'lead_id' => $this->lead_id,
            ]);

            return;
        }

        if (LeadConversationAiState::has_pending_non_followup_suggestion($lead)) {
            Log::channel('daily')->debug('GenerateLeadAiSuggestionJob: omitido (sugerencia pendiente de revisión).', [
                'lead_id' => $this->lead_id,
            ]);

            return;
        }

        // Vía ::dispatch(): la emisión pasa por App\Support\BroadcastGuard, así una caída de
        // Pusher no voltea el job antes de que llegue a generar nada.
        LeadAiSuggestionGenerating::dispatch($this->lead_id);

        try {
            $suggestion_message = $lead_ai_service->generate_suggestion($lead, false);

            if (! $scheduler->is_schedule_token_current($this->lead_id, $this->schedule_token)) {
                $scheduler->discard_obsolete_suggestion($suggestion_message);
            }
        } catch (\Throwable $exception) {
            Log::channel('daily')->error('GenerateLeadAiSuggestionJob: error al generar sugerencia IA.', [
                'lead_id' => $this->lead_id,
                'error'   => $exception->getMessage(),
            ]);

            try {
                $lead_identifier = "Lead #{$this->lead_id}";
                $notify_service = new \App\Services\SystemErrorWhatsappService(
                    new \App\Services\WhatsappSendService()
                );
                $notify_service->notify_send_error(
                    "Generación automática de sugerencia IA ({$lead_identifier})",
                    $exception->getMessage()
                );
            } catch (\Throwable $notify_exception) {
                Log::channel('daily')->error('GenerateLeadAiSuggestionJob: error al notificar admins por WhatsApp.', [
                    'lead_id'   => $this->lead_id,
                    'exception' => $notify_exception->getMessage(),
                ]);
            }

            // Deja asentado el error en el hilo de la conversación (prompt 299), para que el operador
            // vea que la sugerencia automática de Claude falló, aunque nadie haya disparado la acción.
            (new \App\Services\LeadConversationErrorLogger())->log(
                (int) $lead->id,
                'No se pudo generar la sugerencia automática de Claude',
                $exception->getMessage()
            );
        } finally {
            /* 🔴 Vía ::dispatch(): esto corre en un `finally`, y una excepción ahí reemplaza
               lo que el método venía a devolver. Un aviso no puede hacer fallar un job que ya
               dejó la sugerencia guardada — el guard lo aísla. */
            LeadAiSuggestionFinished::dispatch($this->lead_id);
        }
    }
}
