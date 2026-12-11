<?php

namespace App\Services;

use App\Models\Lead;
use App\Models\LeadMessage;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Genera un mensaje de seguimiento sugerido para el closer basado en el call_summary del lead.
 *
 * El mensaje resultante se guarda como LeadMessage (sender=sistema, status=sugerido, is_followup=true)
 * y aparece en la conversación del lead con el estilo wa-bubble--followup (amarillo).
 * El closer puede editarlo y enviarlo desde el panel de conversación.
 */
class CloserFollowupService
{
    /**
     * Genera un mensaje de seguimiento sugerido para el closer basado en call_summary.
     *
     * Crea un LeadMessage con sender=sistema, status=sugerido, is_followup=true y
     * system_message_kind=closer_followup_suggestion. Marca el lead con
     * tiene_sugerencia_pendiente=true y emite un evento de conversación actualizada
     * para refrescar el panel en tiempo real.
     *
     * @param Lead  $lead    Lead para el cual generar el seguimiento.
     * @param array $summary Resumen estructurado de la llamada (extraído por CallSummaryService).
     *
     * @return void
     */
    public function generate_followup_from_summary(Lead $lead, array $summary): void
    {
        /* Datos del resumen usados para construir el prompt. */
        $escenario    = $summary['escenario_cierre'] ?? null;
        $proximo_paso = (string) ($summary['proximo_paso'] ?? '');
        $resumen      = (string) ($summary['resumen_general'] ?? '');
        $nombre       = (string) ($lead->contact_name ?? '');

        /* Escenario D: lead descartado, no tiene sentido generar seguimiento. */
        if ($escenario === 'D') {
            Log::channel('daily')->info('[CLOSER_FOLLOWUP] Escenario D: no se genera seguimiento.', [
                'lead_id' => $lead->id,
            ]);
            return;
        }

        /* Construir el prompt y llamar a DeepSeek (Flash). */
        $prompt  = $this->build_prompt($nombre, $escenario, $proximo_paso, $resumen);
        $mensaje = $this->call_claude($prompt);

        if (!$mensaje) {
            Log::channel('daily')->warning('[CLOSER_FOLLOWUP] DeepSeek no devolvió mensaje de seguimiento.', [
                'lead_id' => $lead->id,
            ]);
            return;
        }

        /* 29/11/2026 (Lucas: ningún mensaje a un lead espera su confirmación): con el interruptor `mensajes_sin_aprobacion` prendido el
           seguimiento sale solo. Se crea igual que los demás seguimientos retenidos (`is_followup` + `requiere_verificacion`) para que el
           programador de envíos lo trate como tal: sólo dentro de la franja de las 9 a las 21 y con los frenos de baja, cliente y lead
           que escribió después. Con el interruptor apagado queda sugerido para el closer, como antes. */
        $sale_solo = LeadEnvioSinAprobacion::activo();

        /* Persistir el mensaje sugerido en la conversación del lead. */
        $seguimiento = LeadMessage::create([
            'lead_id'             => $lead->id,
            'sender'              => 'sistema',
            'content'             => $mensaje,
            'status'              => 'sugerido',
            'is_followup'         => true,
            'system_message_kind' => 'closer_followup_suggestion',
            'requiere_verificacion' => $sale_solo,
            'sent_at'             => null,
        ]);

        /* Marcar el lead para que el badge de sugerencia pendiente aparezca en el panel. */
        $lead->tiene_sugerencia_pendiente = true;
        $lead->save();

        /* Programar el envío por el camino común de los seguimientos (franja horaria y frenos incluidos). */
        if ($sale_solo) {
            (new LeadAiSuggestionAutoSendScheduler())->schedule_for_suggested_message($seguimiento);
        }

        /* Emitir evento para refrescar la conversación en tiempo real. */
        LeadBroadcastService::emit_conversation_updated((int) $lead->id, 0);

        Log::channel('daily')->info('[CLOSER_FOLLOWUP] Mensaje de seguimiento generado.', [
            'lead_id'   => $lead->id,
            'escenario' => $escenario,
        ]);
    }

    /**
     * Construye el prompt para Claude con el contexto del resumen de la llamada.
     *
     * @param string      $nombre       Nombre del lead.
     * @param string|null $escenario    Código de escenario de cierre (A, B, C o null).
     * @param string      $proximo_paso Próximo paso acordado en la llamada.
     * @param string      $resumen      Resumen general de la llamada.
     *
     * @return string Prompt listo para enviar a Claude.
     */
    private function build_prompt(string $nombre, ?string $escenario, string $proximo_paso, string $resumen): string
    {
        /* Descripción legible del escenario para contextualizar a Claude. */
        $escenario_descs = [
            'A' => 'El lead cerró o acordó términos. Necesita un mensaje de confirmación y próximos pasos.',
            'B' => 'El lead quiere hablar con Lucas (el dueño) antes de decidir.',
            'C' => 'El lead está interesado pero no decidió. Quedó en pensar/consultar.',
        ];
        $escenario_desc = isset($escenario_descs[$escenario]) ? $escenario_descs[$escenario] : 'Resultado no determinado de la llamada.';

        return <<<PROMPT
Sos el asistente del closer de ComercioCity (Tommy). Tu tarea es escribir UN mensaje de WhatsApp
de seguimiento que Tommy le va a enviar al lead después de la llamada de venta.

Información de la llamada:
- Nombre del lead: {$nombre}
- Resultado: {$escenario_desc}
- Próximo paso acordado: {$proximo_paso}
- Resumen de la llamada: {$resumen}

Reglas para el mensaje:
- Escribilo como lo escribiría Tommy: directo, cálido, sin ser pesado
- Mencioná el próximo paso concreto que quedó acordado (si hay)
- Si el escenario es C (seguimiento): generar certeza y seguridad sobre la decisión, no presionar
- Si el escenario es B: coordinar la reunión con Lucas de forma natural
- Si el escenario es A: confirmar la decisión y explicar cómo siguen los pasos de implementación
- Máximo 3-4 líneas. Un solo mensaje, no múltiples separados por ---
- No usar emojis salvo uno al final si queda natural
- Devolvé SOLO el texto del mensaje, sin comillas, sin explicaciones

PROMPT;
    }

    /**
     * Llama a DeepSeek Flash con el prompt dado y devuelve el texto generado.
     *
     * El cliente (`DeepSeekClient`) aplica la misma configuración TLS que el resto del proyecto (sin verificación
     * en WAMP/Windows si la variable de TLS está en false) y manda la clave como Bearer.
     *
     * @param string $prompt Prompt a enviar al modelo.
     *
     * @return string|null Texto generado o null si la llamada falla.
     */
    private function call_claude(string $prompt): ?string
    {
        /* Validar que la clave de DeepSeek esté configurada (no hay otro proveedor al que caer). */
        if (! DeepSeekClient::disponible()) {
            Log::channel('daily')->error('[CLOSER_FOLLOWUP] DEEPSEEK_API_KEY no está configurada.');
            return null;
        }

        try {
            $response = DeepSeekClient::enviar(DeepSeekClient::FLASH, [
                'max_tokens' => 300,
                'messages'   => [
                    ['role' => 'user', 'content' => $prompt],
                ],
            ], 30, 'seguimiento_del_closer');

            if ($response->failed()) {
                Log::channel('daily')->warning('[CLOSER_FOLLOWUP] Error en la API de DeepSeek.', [
                    'status' => $response->status(),
                    'body'   => substr($response->body(), 0, 500),
                ]);
                return null;
            }

            /* Concatenar los bloques de texto de la respuesta (sin el razonamiento). */
            $text = DeepSeekClient::texto_de($response->json());

            return trim($text) ?: null;
        } catch (\Throwable $e) {
            Log::channel('daily')->error('[CLOSER_FOLLOWUP] Excepción al llamar a DeepSeek.', [
                'error' => $e->getMessage(),
            ]);
            return null;
        }
    }
}
