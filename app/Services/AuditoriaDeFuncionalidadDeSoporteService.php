<?php

namespace App\Services;

use App\Exceptions\MailRechazadoPorElServidorException;
use App\Jobs\EnviarAuditoriaDeFuncionalidadDeSoporteJob;
use App\Mail\ComercioCityMail;
use App\Mail\ComercioCityMailPayload;
use App\Mail\Helpers\RechazosDeCorreoHelper;
use App\Models\SupportCodexMission;
use App\Models\SupportCodexOperation;
use App\Models\SupportFeatureDispatchAudit;
use App\Models\SupportMessage;
use App\Models\SupportTicket;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/** Envía el encargo y la conversación que llevó a despachar una mejora de soporte. */
class AuditoriaDeFuncionalidadDeSoporteService
{
    private const DESTINATARIO = 'lucasgonzalez5500@gmail.com';
    private const MAILER = 'support_monitor';

    /**
     * Comprueba el tramo del pedido contra la escalación real. El llamador bloquea el ticket y
     * guarda el inicio en la misma transacción. La cola database comparte esa transacción.
     */
    public function registrar(SupportCodexMission $mission, SupportCodexOperation $operation): SupportFeatureDispatchAudit
    {
        $auditoria = SupportFeatureDispatchAudit::firstOrCreate(['support_codex_mission_id' => $mission->id], [
            'first_message_id' => $mission->origin_message_id,
            'last_message_id' => $operation->message_id,
            'status' => 'pending',
        ]);

        if ($auditoria->wasRecentlyCreated) {
            Bus::dispatch(new EnviarAuditoriaDeFuncionalidadDeSoporteJob((int) $auditoria->id));
        }

        return $auditoria;
    }

    /**
     * Reclama antes de SMTP. Un rechazo acreditado y una entrega incierta quedan distinguidos.
     * Si el proceso se corta en SMTP, el próximo turno del job registra la incertidumbre.
     */
    public function enviar(int $audit_id, bool $reintento = false): void
    {
        $auditoria = SupportFeatureDispatchAudit::findOrFail($audit_id);
        if ($auditoria->status === 'sending' && $reintento) {
            SupportFeatureDispatchAudit::whereKey($audit_id)->where('status', 'sending')->update(['status' => 'uncertain']);
            Log::warning('Correo de auditoría de Martín sin confirmación después de un corte.', ['audit_id' => $audit_id]);
            return;
        }
        if ($auditoria->status !== 'pending') {
            return;
        }

        // Primero se prepara el mail; si falla una lectura, la cola puede reintentar sin riesgo.
        $mail = $this->armar_correo($auditoria);
        if (SupportFeatureDispatchAudit::whereKey($audit_id)->where('status', 'pending')->update(['status' => 'sending']) !== 1) {
            return;
        }

        try {
            Mail::mailer(self::MAILER)->to(self::DESTINATARIO)->send($mail);
            RechazosDeCorreoHelper::fallar_si_hubo_rechazos(self::MAILER);
        } catch (MailRechazadoPorElServidorException $exception) {
            $auditoria->update(['status' => 'rejected']);
            Log::warning('El servidor rechazó el correo de auditoría de Martín.', ['audit_id' => $audit_id]);
            return;
        } catch (\Throwable $exception) {
            $auditoria->update(['status' => 'uncertain']);
            Log::warning('Correo de auditoría de Martín sin confirmación.', ['audit_id' => $audit_id]);
            return;
        }

        $auditoria->update(['status' => 'sent', 'sent_at' => now()]);
    }

    /** Lee únicamente los mensajes reales del ticket que precedieron al despacho. */
    private function armar_correo(SupportFeatureDispatchAudit $auditoria): ComercioCityMail
    {
        $mission = SupportCodexMission::findOrFail($auditoria->support_codex_mission_id);
        $ticket = SupportTicket::with('client')->findOrFail($mission->support_ticket_id);
        $consulta = SupportMessage::where('support_ticket_id', $ticket->id)->whereBetween(
            'id',
            [$auditoria->first_message_id, $auditoria->last_message_id]
        );
        SupportMessage::apply_mensaje_real_conditions($consulta, 'support_messages');
        $conversacion = $consulta->whereIn('sender_type', ['user', 'admin'])
            ->where(function ($query) {
                $query->whereNull('remote_delivery_status')->orWhere('remote_delivery_status', '!=', 'not_received');
            })->orderBy('id')->get()->filter(function (SupportMessage $mensaje) use ($ticket) {
                return $ticket->mensaje_confiable_para_codex($mensaje);
            })->map(function (SupportMessage $mensaje) {
                $texto = trim((string) $mensaje->body);
                if ($texto === '') {
                    $texto = $mensaje->kind === 'audio' ? '[Audio sin transcripción disponible]' : '[Mensaje sin texto]';
                }
                $autor = $mensaje->sender_type === 'user' ? 'Cliente' : 'Soporte';
                $fecha = $mensaje->created_at->format('d/m/Y H:i');

                return '[' . $fecha . '] ' . $autor . ' — ' . $this->ocultar_credenciales($texto);
            })->all();

        $nombre = $ticket->client === null ? 'Cliente sin ficha vinculada' : $ticket->client->resolve_display_name();
        $brief = preg_split('/\R/u', $this->ocultar_credenciales((string) $mission->mission));
        $parrafos = array_merge(
            [$nombre . ' · Ticket #' . $ticket->id, 'Encargo enviado a construcción'],
            $brief,
            ['Conversación desde el planteo hasta el despacho'],
            $conversacion
        );

        return new ComercioCityMail(new ComercioCityMailPayload([
            'subject' => 'Martín mandó a construir una funcionalidad · Ticket #' . $ticket->id,
            'title' => 'Funcionalidad enviada a construcción',
            'paragraphs' => $parrafos,
            'cta' => ['text' => 'Abrir ticket', 'url' => rtrim((string) config('services.admin_spa.url'), '/') . '/soporte/ticket/' . $ticket->id],
        ]));
    }

    /** Conserva el texto del encargo y omite credenciales que pudieran aparecer en el hilo. */
    private function ocultar_credenciales(string $texto): string
    {
        $texto = preg_replace('/\b(?:contrase[ñn]a|clave)\s+(?:interna|de acceso)\s*[:=]\s*[^\s]+/iu', '[credencial oculta]', $texto);
        $texto = preg_replace('/\b(?:password|secret|api[_ -]?key|(?:access[_ -]?)?token)\s*[:=]\s*[^\s]+|\bBearer\s+[^\s]+/iu', '[credencial oculta]', $texto);
        $texto = preg_replace('~https?://[^\s<>"\']+~iu', '[enlace disponible en el ticket]', $texto);

        return SupportImplementationContextService::ocultar_claves($texto);
    }
}
