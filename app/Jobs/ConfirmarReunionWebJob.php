<?php

namespace App\Jobs;

use App\Helpers\AppTime;
use App\Models\FollowupTemplate;
use App\Models\Lead;
use App\Models\LeadMessage;
use App\Models\WhatsappConfig;
use App\Services\LeadBroadcastService;
use App\Services\LeadConversationErrorLogger;
use App\Services\ReunionConLucasService;
use App\Services\WhatsappSendService;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\Log;

/**
 * La confirmación por WhatsApp de la videollamada con Lucas que reservó un lead calificado desde el diagnóstico de la landing (misión
 * formulario-calificacion-leads, 9/12/2026, decisión D9 del plan).
 *
 * Corre DESPUÉS de responder (`dispatch(...)->afterResponse()`), igual que {@see ConfirmarReservaLandingJob}: es una salida a la red (Kapso) con
 * timeouts largos y la persona no tiene por qué esperarla. Por eso NO implementa `ShouldQueue`: la reserva no puede depender de que el worker esté vivo.
 *
 * Sale la plantilla `config('cuestionario.plantilla_confirmacion')` (UTILITY, `es_AR`) con tres variables: `{{1}}` el primer nombre, `{{2}}` el turno en
 * texto y `{{3}}` el link de Meet (agendada) o la frase de que Lucas le escribe para confirmar el horario (a coordinar). SÓLO si su fila de
 * `followup_templates` está activa y aprobada por Meta (el mismo gate que la confirmación de la demo): si no, no se intenta y queda un evento en el
 * hilo que lo dice, para que Lucas sepa que el lead no recibió el mensaje (no es una falla: la pantalla y el Meet no dependen de Meta). El aviso a
 * Lucas ya lo da la tarea de la reunión; el mail con el Meet lo manda Google con la invitación, no se agrega uno propio.
 *
 * Nunca tira: cada falla queda en el hilo y en el log, la reserva ya está hecha.
 */
class ConfirmarReunionWebJob
{
    use Dispatchable;

    /** `system_message_kind` del WhatsApp de confirmación. */
    const KIND_CONFIRMACION = 'reunion_lucas_web';

    /** @var int */
    public $lead_id;

    /** @var string `agendada` (con evento) o `a_coordinar` (sin horario confirmado). */
    public $estado;

    /** @var string El turno en texto («jueves 3/12 a las 10:00»). */
    public $texto_turno;

    /** @var string|null Link de Meet, si el evento lo tiene. */
    public $meet_url;

    /**
     * @param int         $lead_id
     * @param string      $estado      `agendada` o `a_coordinar`.
     * @param string      $texto_turno
     * @param string|null $meet_url
     */
    public function __construct(int $lead_id, string $estado, string $texto_turno, ?string $meet_url)
    {
        $this->lead_id     = $lead_id;
        $this->estado      = $estado;
        $this->texto_turno = $texto_turno;
        $this->meet_url    = $meet_url;
    }

    /**
     * Manda la confirmación (si la plantilla está aprobada) y deja constancia en el hilo.
     *
     * @return void
     */
    public function handle(): void
    {
        $lead = Lead::query()->find($this->lead_id);
        if ($lead === null) {
            return;
        }

        try {
            $nombre_plantilla = (string) config('cuestionario.plantilla_confirmacion');
            $estado           = FollowupTemplate::estado_para_enviar($nombre_plantilla);

            if ($estado['motivo'] !== null) {
                LeadMessage::create([
                    'lead_id'               => $lead->id,
                    'sender'                => 'sistema',
                    'content'               => 'No salió el WhatsApp de confirmación de la videollamada: la plantilla ' . $nombre_plantilla
                        . ' todavía no está aprobada (' . $estado['motivo'] . '). Tiene la reserva en pantalla y, si hay calendario, la invitación por correo.',
                    'status'                => 'enviado',
                    'is_followup'           => false,
                    'is_status_event'       => true,
                    'requiere_verificacion' => false,
                ]);
                LeadBroadcastService::emit_conversation_updated((int) $lead->id);

                return;
            }

            /** @var FollowupTemplate $fila */
            $fila   = $estado['fila'];
            $nombre = trim((string) $lead->contact_first_name);
            if ($nombre === '') {
                $nombre = trim((string) $lead->contact_name);
            }
            $variables = [$nombre, $this->texto_turno, $this->tercera_variable()];

            $sender = app(WhatsappSendService::class);
            $sender->paraProposito(WhatsappConfig::PROPOSITO_PRINCIPAL);
            $whatsapp_message_id = $sender->send_template(
                (string) $lead->phone,
                (string) $fila->template_name,
                $variables,
                trim((string) $fila->language_code) !== '' ? (string) $fila->language_code : 'es_AR',
                'Confirmación de videollamada con Lucas reservada desde la web - Lead #' . (int) $lead->id
            );

            $contenido = (string) $fila->body_template;
            foreach ($variables as $i => $valor) {
                $contenido = (string) preg_replace('/\{\{\s*' . ($i + 1) . '\s*\}\}/', str_replace(['\\', '$'], ['\\\\', '\\$'], (string) $valor), $contenido);
            }
            if (trim($contenido) === '') {
                $contenido = 'Confirmación de la videollamada con Lucas: ' . $this->texto_turno . '. ' . $this->tercera_variable();
            }

            LeadMessage::create([
                'lead_id'               => $lead->id,
                'sender'                => 'sistema',
                'kind'                  => 'text',
                'content'               => $contenido,
                'status'                => 'enviado',
                'whatsapp_message_id'   => $whatsapp_message_id,
                'whatsapp_send_error'   => $whatsapp_message_id === null
                    ? ($sender->last_send_error ? $sender->last_send_error : 'No se pudo enviar la plantilla.')
                    : null,
                'sent_at'               => $whatsapp_message_id !== null ? AppTime::now() : null,
                'is_followup'           => false,
                'followup_template_id'  => (int) $fila->id,
                'requiere_verificacion' => false,
                'system_message_kind'   => self::KIND_CONFIRMACION,
            ]);
            LeadBroadcastService::emit_conversation_updated((int) $lead->id);
        } catch (\Throwable $e) {
            Log::error('ConfirmarReunionWeb: error con el WhatsApp de confirmación al lead.', ['lead_id' => $lead->id, 'error' => $e->getMessage()]);
            /* Que quede en el hilo, no sólo en el log: sin esto, nadie que mire la conversación sabe que el lead no recibió la confirmación. */
            (new LeadConversationErrorLogger())->log((int) $lead->id, 'No salió el WhatsApp de confirmación de la videollamada reservada desde la web', $e->getMessage());
        }
    }

    /**
     * La tercera variable de la plantilla: cómo entra a la videollamada, o qué pasa si todavía no hay horario confirmado.
     *
     * @return string
     */
    private function tercera_variable(): string
    {
        if ($this->estado === 'agendada') {
            return $this->meet_url !== null && trim($this->meet_url) !== ''
                ? 'Entrás desde este link: ' . trim($this->meet_url)
                : ReunionConLucasService::FRASE_LINK_PENDIENTE;
        }

        return 'Lucas te escribe por acá para confirmarte el horario.';
    }
}
