<?php

namespace App\Services;

/**
 * Detector del pedido de baja: el lead pide que no le escribamos más (misión simulacion-embudo-perfiles, U3 y U7).
 *
 * Caso Brian (simulación del 28/11): «no me escriban más» seguía recibiendo seguimientos. El modelo devuelve la clave `pide_baja`;
 * este detector es la red de seguridad determinista sobre el último mensaje del lead. Lista corta y literal (riesgo R5 del plan):
 * «escribime más tarde» NO es una baja.
 */
class LeadPideBajaDetector
{
    /**
     * Patrones sobre el texto normalizado (minúsculas, sin tildes ni signos).
     *
     * @var array<int, string>
     */
    private const PATRONES = [
        /* «no me escriban más», «no me escribas más», «no me escriban mas», «no me escriba más». */
        '/\bno\s+me\s+escrib(an|as|a|ais|is)\s+mas\b/',
        /* «dejen de escribirme», «deja de escribirme», «dejenme de escribir». */
        '/\b(dejen|deja|dejame|dejenme|dejar)\s+de\s+(escribirme|escribir|mandarme|molestarme|molestar|enviarme)\b/',
        /* «no quiero recibir más mensajes / más nada». */
        '/\bno\s+quiero\s+(recibir|que\s+me\s+manden|que\s+me\s+envien|que\s+me\s+escriban)\s+mas\b/',
        /* «no me manden / envíen / molesten más». */
        '/\bno\s+me\s+(manden|envien|molesten|llamen)\s+mas\b/',
        /* «borrame / borrenme de la lista», «sacame de la lista», «quiero darme de baja». */
        '/\b(borrame|borrenme|sacame|saquenme|eliminame|eliminenme)\s+de\s+(la|su|sus|esa)\s+(lista|base|listas|contactos)\b/',
        '/\bdarme\s+de\s+baja\b/',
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
}
