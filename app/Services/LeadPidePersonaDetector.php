<?php

namespace App\Services;

use App\Models\Lead;
use App\Models\LeadMessage;

/**
 * Detector del pedido explícito de hablar con una persona (misión simulacion-embudo-perfiles, U3).
 *
 * Lucas (29/11/2026): «Si quiere hablar con persona se me debe escalar el lead y aparecerme en rojo y primero, y el agente le
 * debe decir que ahora pide a un humano que revise el chat». El modelo devuelve la clave `pide_persona`; este detector es la
 * red de seguridad determinista sobre el último mensaje del lead, para que el pedido no dependa de que el modelo se acuerde.
 *
 * Es deliberadamente de frases cortas y literales (riesgo de falsos positivos R5 del plan): sólo cuenta cuando el lead pide
 * hablar con alguien («hablar con una persona», «pasame con alguien», «que me atienda una persona»). NO cuenta «¿sos un bot?»
 * (pregunta si es una IA, no pide una persona), ni «llamame» ni «que me llamen» (piden una llamada, que es otra cosa).
 */
class LeadPidePersonaDetector
{
    /**
     * Patrones (sobre el texto ya normalizado: minúsculas, sin tildes ni signos) que expresan el pedido de una persona.
     *
     * @var array<int, string>
     */
    private const PATRONES = [
        /* «quiero/necesito/prefiero/puedo hablar con una persona / un humano / alguien / un asesor / un vendedor». */
        '/\bhabl(ar|o|arle|emos)\s+con\s+(una\s+|un\s+)?(persona|humano|alguien|asesor|asesora|vendedor|vendedora|representante|operador|operadora|agente humano|ser humano)\b/',
        /* «pasame con una persona / alguien», «comunicame con una persona». */
        '/\b(pasame|pasenme|pasarme|comunicame|comuniquenme|derivame|derivenme|conectame|conectenme)\s+con\s+(una\s+|un\s+)?(persona|humano|alguien|asesor|asesora|vendedor|vendedora|representante|operador|operadora)\b/',
        /* «que me atienda una persona / un humano / alguien de verdad». */
        '/\bque\s+me\s+(atienda|conteste|responda|escriba|hable)\s+(una\s+|un\s+)?(persona|humano|alguien|ser humano)\b/',
        /* «quiero una persona», «necesito una persona de verdad», «quiero un humano». */
        '/\b(quiero|necesito|prefiero|exijo)\s+(una\s+persona|un\s+humano|un\s+ser\s+humano|alguien\s+de\s+verdad|una\s+persona\s+real)\b/',
        /* «alguien de verdad», «una persona de verdad», «una persona real». */
        '/\b(persona|humano|alguien)\s+(de\s+verdad|real)\b/',
    ];

    /**
     * ¿El texto pide hablar con una persona?
     *
     * @param string $texto Mensaje del lead.
     *
     * @return bool
     */
    public static function pide_persona(string $texto): bool
    {
        $normalizado = self::normalizar($texto);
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
     * Aplica el pedido de una persona al paquete del agente: si el lead la pidió (clave `pide_persona` del modelo o frase detectada en
     * su último mensaje), escala al lead (`requiere_intervencion_humana`, motivo «Pidió hablar con una persona») y cierra el mensaje con
     * {@see LeadAiService::FRASE_PERSONA}, como último segmento. El agente NO se calla: el resto de la charla sigue.
     *
     * No repite: un lead ya escalado por este mismo motivo no vuelve a crear tarea ni a recibir la frase.
     *
     * @param Lead                 $lead   Lead del turno.
     * @param array<string, mixed> $parsed Paquete del agente.
     *
     * @return array<string, mixed> El paquete, con la escalada y la frase si correspondía.
     */
    public static function aplicar_al_paquete(Lead $lead, array $parsed): array
    {
        /* Ya escalado por este motivo: no se repite la tarea ni la frase. */
        if ((bool) $lead->requiere_intervencion_humana && trim((string) $lead->intervencion_motivo) === LeadAiService::MOTIVO_PIDE_PERSONA) {
            return $parsed;
        }

        $pide = ! empty($parsed['pide_persona']);
        if (! $pide) {
            /* Último mensaje del lead (no evento de estado): su texto o la transcripción de su audio. */
            $ultimo = LeadMessage::query()
                ->where('lead_id', (int) $lead->id)
                ->where('sender', 'lead')
                ->where(function ($consulta) {
                    $consulta->whereNull('is_status_event')->orWhere('is_status_event', false);
                })
                ->orderByDesc('id')
                ->first();
            $pide = $ultimo !== null && self::pide_persona((string) $ultimo->content);
        }

        if (! $pide) {
            return $parsed;
        }

        if (empty($parsed['requiere_intervencion_humana'])) {
            $parsed['requiere_intervencion_humana'] = true;
            $parsed['motivo_intervencion']          = LeadAiService::MOTIVO_PIDE_PERSONA;
        } elseif (trim((string) ($parsed['motivo_intervencion'] ?? '')) === '') {
            $parsed['motivo_intervencion'] = LeadAiService::MOTIVO_PIDE_PERSONA;
        }

        $mensaje = trim((string) ($parsed['mensaje_sugerido'] ?? ''));
        if (strpos($mensaje, LeadAiService::FRASE_PERSONA) === false) {
            $parsed['mensaje_sugerido'] = $mensaje === '' ? LeadAiService::FRASE_PERSONA : $mensaje . "\n---\n" . LeadAiService::FRASE_PERSONA;
        }

        return $parsed;
    }

    /**
     * Minúsculas, sin tildes ni signos, con los espacios colapsados.
     *
     * @param string $texto Texto crudo.
     *
     * @return string
     */
    public static function normalizar(string $texto): string
    {
        $texto = mb_strtolower($texto, 'UTF-8');
        $texto = strtr($texto, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n']);
        $texto = preg_replace('/[^a-z0-9\s]+/u', ' ', $texto);
        $texto = preg_replace('/\s+/u', ' ', (string) $texto);

        return trim((string) $texto);
    }
}
