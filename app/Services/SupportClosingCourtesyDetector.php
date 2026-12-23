<?php

namespace App\Services;

/**
 * Reconoce los mensajes que sólo cierran una conversación («gracias», «dale», un pulgar) y que por
 * eso no necesitan respuesta.
 *
 * Es determinístico y con lista CERRADA a propósito: si este detector calla un aviso, el usuario
 * puede quedar sin respuesta. Ante cualquier palabra que no esté en la lista, se avisa. No usa al
 * agente, porque el agente es justamente una de las cosas cuya falla se quiere cubrir.
 */
class SupportClosingCourtesyDetector
{
    /** Largo máximo de un mensaje de cortesía. */
    const MAX_LENGTH = 80;

    /** Frases de agradecimiento: solas son cortesía aunque se haya preguntado algo. */
    const THANKS = ['muchas gracias', 'mil gracias', 'te agradezco', 'gracias'];

    /** Acuses de recibo (con o sin agradecimiento): cortesía sólo si la respuesta anterior no preguntó nada. */
    const ACKNOWLEDGEMENTS = ['ok', 'oka', 'okey', 'dale', 'listo', 'perfecto', 'buenisimo', 'genial', 'barbaro', 'excelente', 'joya'];

    /** Vocativos y despedidas que pueden acompañar, pero solos no son cortesía. */
    const FILLERS = ['hasta luego', 'un abrazo', 'saludos', 'chau', 'martin', 'lucas', 'genio', 'crack', 'capo', 'amigo'];

    /** Emojis que equivalen a un acuse. */
    const EMOJIS = ['👍', '👌', '🙏', '🙌', '👏', '💪', '😊', '🤝', '❤', '✅'];

    /**
     * Indica si el texto es sólo una cortesía de cierre.
     *
     * @param string      $text           Texto del usuario (el tipo de mensaje y los adjuntos los filtra el llamador).
     * @param string|null $previous_reply Texto de la respuesta anterior al contacto; null si no hubo ninguna.
     *
     * @return bool
     */
    public function is_courtesy(string $text, ?string $previous_reply): bool
    {
        /* Sin respuesta previa no hay nada que cerrar, y una pregunta nunca es cortesía. */
        if ($previous_reply === null || $this->has_question_mark($text)) {
            return false;
        }
        if (mb_strlen(trim($text)) > self::MAX_LENGTH) {
            return false;
        }

        /* Minúsculas, sin tildes, sin selector de variación ni tonos de piel, puntuación como espacio. */
        $normalized = strtr(mb_strtolower($text), ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u']);
        $normalized = preg_replace('/[\x{FE0F}\x{1F3FB}-\x{1F3FF}]/u', '', $normalized);
        $normalized = preg_replace('/[.,;:!¡\-()\s]+/u', ' ', (string) $normalized);
        $normalized = ' ' . trim((string) $normalized) . ' ';

        /* Se van quitando las piezas conocidas: lo que sobre es texto que hay que leer. */
        $emoji_count = 0;
        $normalized = str_replace(self::EMOJIS, ' ', $normalized, $emoji_count);
        $thanks_count = $this->remove_phrases($normalized, self::THANKS);
        $acknowledgement_count = $this->remove_phrases($normalized, self::ACKNOWLEDGEMENTS);
        $this->remove_phrases($normalized, self::FILLERS);

        if (trim($normalized) !== '') {
            return false;
        }
        if ($acknowledgement_count === 0 && $emoji_count === 0) {
            /* Un «gracias» sin acuse no acepta nada: cierra aunque se haya preguntado. */
            return $thanks_count > 0;
        }

        /* «Dale» o «Dale, gracias» a «¿lo actualizo hoy?» son un pedido, no un cierre. */
        return ! $this->has_question_mark($previous_reply);
    }

    /**
     * @param string $text
     *
     * @return bool
     */
    private function has_question_mark(string $text): bool
    {
        return strpos($text, '?') !== false || strpos($text, '¿') !== false;
    }

    /**
     * Quita del texto las frases dadas, sólo como palabras completas.
     *
     * @param string             $text    Texto normalizado (se modifica).
     * @param array<int, string> $phrases Frases, las más largas primero cuando se contienen.
     *
     * @return int Cantidad de frases quitadas.
     */
    private function remove_phrases(string &$text, array $phrases): int
    {
        $total = 0;
        foreach ($phrases as $phrase) {
            $count = 0;
            $text = preg_replace('/(?<![^ ])' . preg_quote($phrase, '/') . '(?![^ ])/u', ' ', $text, -1, $count);
            $total += $count;
        }

        return $total;
    }
}
