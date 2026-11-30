<?php

namespace App\Services\Conversations;

/**
 * Cursor opaco de «Todo junto» (misión wa-conversaciones-lead): ubica un mensaje dentro del orden total de las conversaciones
 * de un sujeto y dice qué le toca traer a cada canal para la página anterior.
 *
 * Orden total: `(momento ASC, rango ASC, id ASC)` con rango `lead = 1`, `soporte = 2`, `personal = 3`. Es exacto: dos mensajes
 * del mismo segundo (de canales distintos o del mismo) nunca empatan, así que ni se duplican ni se saltean al paginar. Importa en
 * PHP 7.4, donde `usort` NO es estable: el comparador usa siempre la terna completa.
 *
 * Clase pura: no toca la base ni Laravel.
 */
class ConversationCursor
{
    /** Rango del canal del agente de leads. */
    const RANGO_LEAD = 1;

    /** Rango del canal de soporte. */
    const RANGO_SOPORTE = 2;

    /** Rango del canal del WhatsApp personal. */
    const RANGO_PERSONAL = 3;

    /** Desempate: el canal trae TODOS sus mensajes del segundo del cursor (su rango es menor). */
    const DESEMPATE_TODOS = 'todos';

    /** Desempate: el canal trae sólo los de id menor al del cursor (mismo rango). */
    const DESEMPATE_ID_MENOR = 'id_menor';

    /** Desempate: el canal no trae ninguno de ese segundo (su rango es mayor). */
    const DESEMPATE_NINGUNO = 'ninguno';

    /**
     * Rango de un canal en el orden total.
     *
     * @param string $canal lead|soporte|personal.
     *
     * @return int 1, 2 o 3; 0 si el canal no existe (por ejemplo `todo`).
     */
    public static function rank_of_channel(string $canal): int
    {
        switch ($canal) {
            case 'lead':
                return self::RANGO_LEAD;
            case 'soporte':
                return self::RANGO_SOPORTE;
            case 'personal':
                return self::RANGO_PERSONAL;
        }

        return 0;
    }

    /**
     * Codifica la posición de un mensaje como cursor opaco: base64url (sin relleno) de `Y-m-d H:i:s|rango|id`.
     *
     * @param string $momento Momento del mensaje, `Y-m-d H:i:s` en la zona de la app.
     * @param int    $rango   Rango del canal del mensaje.
     * @param int    $id      Id del mensaje en su tabla.
     *
     * @return string
     */
    public static function encode(string $momento, int $rango, int $id): string
    {
        return rtrim(strtr(base64_encode($momento . '|' . $rango . '|' . $id), '+/', '-_'), '=');
    }

    /**
     * Decodifica un cursor. Rechaza todo lo que no tenga exactamente la forma que arma `encode()`.
     *
     * @param string $cursor Cursor recibido en `antes_de`.
     *
     * @return array{momento: string, rango: int, id: int}|null Null si está mal formado.
     */
    public static function decode(string $cursor): ?array
    {
        if ($cursor === '' || preg_match('/^[A-Za-z0-9_-]+$/', $cursor) !== 1) {
            return null;
        }

        $crudo = base64_decode(strtr($cursor, '-_', '+/'), true);
        if ($crudo === false || $crudo === '') {
            return null;
        }

        $partes = explode('|', $crudo);
        if (count($partes) !== 3) {
            return null;
        }

        list($momento, $rango, $id) = $partes;

        // Fecha real con el formato exacto (rechaza meses 13, días 45 y cualquier relleno).
        $fecha = \DateTime::createFromFormat('!Y-m-d H:i:s', $momento);
        if ($fecha === false || $fecha->format('Y-m-d H:i:s') !== $momento) {
            return null;
        }

        // Rango 1..3 e id entero positivo, sin signos ni ceros a la izquierda.
        if (preg_match('/^[1-3]$/', $rango) !== 1 || preg_match('/^[1-9][0-9]{0,18}$/', $id) !== 1) {
            return null;
        }

        return ['momento' => $momento, 'rango' => (int) $rango, 'id' => (int) $id];
    }

    /**
     * Comparador del orden total `(momento, rango, id)`, apto para `usort`.
     *
     * @param array{momento: string, rango: int, id: int} $a Un mensaje (o cursor).
     * @param array{momento: string, rango: int, id: int} $b Otro.
     *
     * @return int Negativo si `$a` va antes, positivo si va después, 0 sólo si son el mismo mensaje.
     */
    public static function compare(array $a, array $b): int
    {
        // El momento es `Y-m-d H:i:s`: la comparación de texto es la cronológica.
        $por_momento = strcmp((string) $a['momento'], (string) $b['momento']);
        if ($por_momento !== 0) {
            return $por_momento < 0 ? -1 : 1;
        }

        if ((int) $a['rango'] !== (int) $b['rango']) {
            return (int) $a['rango'] < (int) $b['rango'] ? -1 : 1;
        }

        if ((int) $a['id'] !== (int) $b['id']) {
            return (int) $a['id'] < (int) $b['id'] ? -1 : 1;
        }

        return 0;
    }

    /**
     * Qué trae un canal de los mensajes cuyo momento es EXACTAMENTE el del cursor: los de menor rango van antes en el orden total
     * (se traen todos), los del mismo rango se desempatan por id y los de mayor rango van después (no se trae ninguno).
     *
     * @param int                                         $rango_del_canal Rango del canal que consulta.
     * @param array{momento: string, rango: int, id: int} $cursor          Cursor decodificado.
     *
     * @return string Una de las constantes `DESEMPATE_*`.
     */
    public static function tie_breaker(int $rango_del_canal, array $cursor): string
    {
        if ($rango_del_canal < (int) $cursor['rango']) {
            return self::DESEMPATE_TODOS;
        }

        if ($rango_del_canal === (int) $cursor['rango']) {
            return self::DESEMPATE_ID_MENOR;
        }

        return self::DESEMPATE_NINGUNO;
    }
}
