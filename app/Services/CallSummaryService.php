<?php

namespace App\Services;

use App\Models\Lead;
use App\Models\LeadCall;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Guarda la transcripción de la llamada del closer.
 *
 * El armado del resumen con DeepSeek quedó sin usar en producción (misión videollamada-grabar-video); ver
 * {@see extract_summary_from_transcript()}.
 */
class CallSummaryService
{
    /** @var WhatsappSendService Servicio de envío WhatsApp para notificar al equipo. */
    private $whatsapp_send_service;

    /**
     * System prompt para la extracción del resumen estructurado de la llamada.
     *
     * Instruye al modelo a devolver únicamente un JSON válido con la estructura definida.
     */
    private const SYSTEM_PROMPT = <<<'PROMPT'
Sos un asistente de ventas que analiza transcripciones de llamadas de cierre comercial.

Tu tarea es extraer un resumen estructurado de la transcripción que se te proporciona. La llamada es entre un closer comercial (Tommy) y un potencial cliente (lead) sobre un sistema de gestión comercial llamado ComercioCity.

Respondé ÚNICAMENTE con un objeto JSON válido, sin texto adicional, sin explicaciones, sin bloques de código markdown. Solo el JSON puro.

Estructura exacta a devolver:
{
  "fecha_llamada": "YYYY-MM-DD o null",
  "duracion_minutos": número entero o null,
  "resumen_general": "Texto libre con lo más relevante de la llamada.",
  "lo_que_planteo_el_lead": "Qué dijo el lead, sus dudas y preguntas.",
  "puntos_de_dolor": ["punto 1", "punto 2"],
  "sugerencias_del_closer": ["sugerencia 1", "sugerencia 2"],
  "precio_acordado": {
    "licencia_usd": número o null,
    "mensualidad_usd": número o null,
    "nota": "Texto libre, ej: se mencionó bono acción rápida"
  },
  "modificaciones_requeridas": ["modificación 1"],
  "modulos_de_interes": ["stock", "facturacion", "ecommerce"],
  "personas_adicionales": [
    {
      "nombre": "string o null",
      "telefono": "string o null (solo dígitos, sin espacios ni guiones)",
      "rol": "string corto — ej: socio, esposa, contador, socio comercial"
    }
  ],
  "escenario_cierre": "A",
  "proximo_paso": "Descripción del próximo paso acordado."
}

No incluyas la transcripción completa en tu respuesta: eso se agrega aparte, fuera de tu JSON.

Para personas_adicionales: detectá si durante la llamada el lead mencionó o presentó a otras personas
que participan en la decisión de compra o en el negocio (socios, cónyuge, contador, socio comercial, etc.).
Solo incluir personas que el lead mencionó con nombre o número de teléfono, o que participaron activamente
en la llamada. Si no hay ninguna, devolvé [].
No incluir al closer (Tommy) ni al lead principal.
Para personas_adicionales: devolvé [] si no hay información.

Valores válidos de escenario_cierre:
- "A": cerró en llamada (compró o acordó términos definitivos)
- "B": requiere reunión con Lucas (el lead quiere hablar con el dueño/director)
- "C": seguimiento con Claude (interesado pero no decidió aún)
- "D": no quiere avanzar (descartado)
- null: si no queda claro el resultado

Para fecha_llamada: usá EXACTAMENTE la fecha que figura en el mensaje del usuario bajo "Fecha de la llamada". La transcripción no trae fecha: nunca la inventes ni la deduzcas. Si el mensaje dice que la fecha no está disponible, devolvé null.
Para duracion_minutos: estimá la duración en base al contenido si no está disponible explícitamente.
Para precio_acordado: si no se mencionaron precios, devolvé null en licencia_usd y mensualidad_usd.
Para arrays vacíos: devolvé [] si no hay información para ese campo.
PROMPT;

    /** Línea que separa las grabaciones de distintos bots de una misma llamada. */
    const SEPARADOR_DE_GRABACIONES = '--- Otra grabación de la misma llamada ---';

    /**
     * Guarda la transcripción de la llamada del closer, la marca `completada` y pasa el lead a `closer_activo`.
     *
     * Desde la misión videollamada-grabar-video NO se arma resumen (pedido de Lucas: sólo se almacena la transcripción): no se llama al modelo, no se
     * crean socios sugeridos, no se genera seguimiento del closer ni se avisa al equipo. Un resumen viejo queda como está.
     *
     * Si la llamada ya tenía texto de otro bot, el nuevo se agrega debajo de un separador; si el texto ya está contenido (webhook repetido, o el
     * conciliador después del webhook) no cambia nada, tampoco el estado del lead. Se compone bajo candado de la fila.
     *
     * @param LeadCall $call            Llamada (LeadCall) a la que pertenece la transcripción.
     * @param string   $transcript_text Transcripción formateada en texto plano ("Speaker: texto\n...").
     *
     * @return void
     */
    public function process_transcript_for_call(LeadCall $call, string $transcript_text): void
    {
        $transcript_text = trim($transcript_text);
        if ($transcript_text === '') {
            return;
        }

        /* La transcripción puede llegar días tarde (conciliador, rescate): un lead ganado, perdido o en pausa no se revive. */
        $lead   = $call->lead()->first();
        $quieto = $lead !== null && in_array((string) $lead->status, LeadAiSuggestionAutoSendScheduler::ESTADOS_SIN_SEGUIMIENTOS, true);

        $guardada = DB::transaction(function () use ($call, $transcript_text, $quieto) {
            $fila = LeadCall::query()->lockForUpdate()->find($call->id);
            if ($fila === null) {
                return false;
            }
            $anterior = trim((string) $fila->transcript);
            if ($anterior !== '' && strpos($anterior, $transcript_text) !== false) {
                return false;
            }
            $fila->fill([
                'transcript' => $anterior === '' ? $transcript_text : $anterior . "\n\n" . self::SEPARADOR_DE_GRABACIONES . "\n\n" . $transcript_text,
                'estado'     => 'completada',
            ]);
            /* Sin eventos para un lead quieto: el embudo movería su tarjeta al ver la llamada `completada`. */
            $quieto ? $fila->saveQuietly() : $fila->save();

            return true;
        });
        if (!$guardada) {
            return;
        }

        $call->refresh();

        Log::channel('daily')->info('[CALL_SUMMARY] Transcripción guardada en la llamada.', [
            'lead_id'          => $call->lead_id,
            'call_id'          => $call->id,
            'transcript_chars' => strlen($transcript_text),
        ]);

        /* Transición de estado del lead a closer_activo (solo si no lo estaba ya), después de guardar la llamada. */
        if ($lead !== null && ! $quieto && (string) $lead->status !== 'closer_activo') {
            $lead->update(['status' => 'closer_activo']);
        }
    }

    /**
     * Llama a DeepSeek Pro con la transcripción y extrae el JSON estructurado del resumen.
     *
     * Sin llamadores en producción desde la misión videollamada-grabar-video (ya no se arma resumen). Se conserva porque tres suites la prueban por
     * reflexión y permite volver atrás.
     *
     * 🔴 Pro (`deepseek-v4-pro`, con razonamiento): es un análisis de texto largo, sin imágenes, donde un error
     * (un precio mal leído, un escenario de cierre equivocado) cuesta caro. El bloque de razonamiento que devuelve
     * Pro NO es la respuesta: `DeepSeekClient::texto_de()` lo descarta antes de buscar el JSON.
     *
     * Devuelve null si falta la clave, si la API falla o si la respuesta no es JSON válido.
     *
     * `fecha_llamada` NO se le confía al modelo (la transcripción no la trae y la inventó): la fecha real de la
     * llamada viaja como dato explícito en el mensaje del usuario y el valor final sale siempre de `LeadCall`
     * (`started_at`, o `scheduled_at` si no hay inicio), o null si no hay ninguna.
     *
     * @param Lead          $lead            Lead al que pertenece la transcripción.
     * @param string        $transcript_text Transcripción en texto plano.
     * @param LeadCall|null $call            Llamada de la que sale la fecha real (opcional).
     *
     * @return array|null Array PHP con el resumen estructurado, o null si falla.
     */
    protected function extract_summary_from_transcript(Lead $lead, string $transcript_text, ?LeadCall $call = null): ?array
    {
        /* Fecha real de la llamada (YYYY-MM-DD, hora de la app) o null si la llamada no tiene ninguna. */
        $fecha_real = $this->fecha_real_de_la_llamada($call);

        /* Validar que la clave de DeepSeek esté configurada (no hay otro proveedor al que caer). */
        if (! DeepSeekClient::disponible()) {
            Log::channel('daily')->error('[CALL_SUMMARY] DEEPSEEK_API_KEY no está configurada.', [
                'lead_id' => $lead->id,
            ]);
            return null;
        }

        try {
            $response = DeepSeekClient::enviar(DeepSeekClient::PRO, [
                /*
                 * max_tokens para el JSON estructurado (sin la transcripción, que ya no se le
                 * pide al modelo que reproduzca: se agrega después en PHP desde $transcript_text).
                 * Pro sube este techo para cubrir también el razonamiento (ver DeepSeekClient::cuerpo()).
                 */
                'max_tokens' => 3000,
                'system'     => self::SYSTEM_PROMPT,
                'messages'   => [
                    ['role' => 'user', 'content' => $this->contenido_para_el_modelo($fecha_real, $transcript_text)],
                ],
            ], 90, 'resumen_de_llamada');

            if ($response->failed()) {
                Log::channel('daily')->warning('[CALL_SUMMARY] Error llamando a DeepSeek.', [
                    'lead_id' => $lead->id,
                    'status'  => $response->status(),
                    'body'    => substr($response->body(), 0, 500),
                ]);
                return null;
            }

            /* Concatenar los bloques de texto de la respuesta (sin el razonamiento). */
            $raw = trim(DeepSeekClient::texto_de($response->json()));

            /* Limpiar posibles backticks de markdown que el modelo podría incluir. */
            $raw = preg_replace('/```(?:json)?\s*([\s\S]*?)\s*```/i', '$1', $raw);

            /*
             * Extraer el primer objeto JSON válido entre el primer { y el último }.
             * Cubre casos donde el modelo agregue texto antes o después del JSON.
             */
            $start = strpos($raw, '{');
            $end   = strrpos($raw, '}');
            if ($start === false || $end === false || $end <= $start) {
                Log::channel('daily')->warning('[CALL_SUMMARY] No se encontró un bloque JSON en la respuesta de DeepSeek.', [
                    'lead_id' => $lead->id,
                    'raw'     => substr($raw, 0, 500),
                ]);
                return null;
            }
            $raw = substr($raw, $start, $end - $start + 1);

            $decoded = json_decode($raw, true);
            if (!is_array($decoded)) {
                Log::channel('daily')->warning('[CALL_SUMMARY] JSON inválido de DeepSeek.', [
                    'lead_id' => $lead->id,
                    'raw'     => substr($raw, 0, 500),
                ]);
                return null;
            }

            /*
             * Agregar la transcripción completa al resumen desde PHP (no se le pide al modelo
             * que la reproduzca: ahorra tokens y evita que el JSON se corte a mitad de camino
             * cuando la transcripción es larga).
             */
            $decoded['transcripcion_completa'] = $transcript_text;

            /* La fecha del modelo se descarta: manda la real de la llamada (o null). El contrato conserva la clave. */
            $decoded['fecha_llamada'] = $fecha_real;

            return $decoded;
        } catch (\Throwable $e) {
            Log::channel('daily')->error('[CALL_SUMMARY] Excepción al llamar a DeepSeek.', [
                'lead_id' => $lead->id,
                'error'   => $e->getMessage(),
            ]);
            return null;
        }
    }

    /**
     * Fecha real de la llamada en formato YYYY-MM-DD: la de inicio y, si no hay, la agendada.
     *
     * @param LeadCall|null $call Llamada (puede faltar).
     *
     * @return string|null Fecha, o null si no hay ninguna.
     */
    private function fecha_real_de_la_llamada(?LeadCall $call): ?string
    {
        if ($call === null) {
            return null;
        }

        $fecha = $call->started_at ?: $call->scheduled_at;

        return $fecha ? $fecha->format('Y-m-d') : null;
    }

    /**
     * Arma el contenido del usuario: la fecha real como dato explícito y después la transcripción.
     *
     * @param string|null $fecha_real      Fecha real de la llamada, o null.
     * @param string      $transcript_text Transcripción en texto plano.
     *
     * @return string Contenido del mensaje del usuario.
     */
    private function contenido_para_el_modelo(?string $fecha_real, string $transcript_text): string
    {
        $encabezado = $fecha_real !== null
            ? "Fecha de la llamada: {$fecha_real}"
            : 'Fecha de la llamada: no disponible (devolvé null en fecha_llamada, no la inventes)';

        return $encabezado . "\n\nTranscripción:\n" . $transcript_text;
    }
}
