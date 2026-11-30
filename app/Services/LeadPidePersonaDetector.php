<?php

namespace App\Services;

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
