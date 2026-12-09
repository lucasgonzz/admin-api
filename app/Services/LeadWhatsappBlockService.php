<?php

namespace App\Services;

use App\Helpers\WhatsappNormalizer;
use App\Models\Lead;
use Illuminate\Support\Facades\DB;

/**
 * Bloqueo de números de WhatsApp desde la ficha de un lead (misión `bloquear-numero-lead`).
 *
 * La identidad del bloqueo es el NÚMERO COMPLETO en E.164 con `+` (tabla `lead_whatsapp_blocks`, clave primaria
 * = teléfono canónico), nunca un sufijo y nunca el id de la ficha: sobrevive a que la ficha se borre y lo
 * comparten las fichas duplicadas.
 *
 * 🔴 Canonicalización propia y no `WhatsappNormalizer::normalize()` a secas: ese método asume Argentina y a
 * `+34612345678` (11 dígitos) le pega `+549` encima, y con eso un español se confundiría con un argentino. Acá
 * sólo se delega en él lo que ya es argentino (empieza con `54`, o es un local de 10 dígitos / un móvil `9…` de
 * 11); todo lo demás conserva su país tal cual. Tampoco se usa `phones_match()`, que cae a comparar sufijos.
 *
 * Ambigüedad conocida (se reporta, no se resuelve): un teléfono guardado SIN `+` y sin código de país es
 * indistinguible entre un local argentino de 10 dígitos y un número internacional de 10 dígitos (p. ej. de
 * Estados Unidos); se interpreta argentino, igual que el resto del admin.
 */
class LeadWhatsappBlockService
{
    /**
     * Resultado de set_blocked(): hecho.
     */
    public const RESULT_OK = 'ok';

    /**
     * Resultado de set_blocked(): el teléfono de la pantalla no es el que tiene la ficha ahora.
     */
    public const RESULT_STALE = 'stale';

    /**
     * Resultado de set_blocked(): la ficha o el pedido no tienen un teléfono utilizable.
     */
    public const RESULT_NO_PHONE = 'no_phone';

    /**
     * Resultado de set_blocked(): la ficha no existe.
     */
    public const RESULT_NOT_FOUND = 'not_found';

    /**
     * Teléfono canónico de un teléfono GUARDADO en una ficha (formatos locales, con o sin `+`).
     *
     * @param string|null $phone Teléfono tal como está guardado.
     *
     * @return string|null E.164 con `+`, o null si no hay un número utilizable.
     */
    public function canonical_from_stored(?string $phone): ?string
    {
        $phone  = trim((string) $phone);
        if (! preg_match('/^\+?[0-9().\s-]+$/D', $phone)) {
            return null;
        }

        $digits = preg_replace('/\D+/', '', $phone) ?? '';
        if ($digits === '') {
            return null;
        }

        // El normalizador histórico del webhook anteponía 549 a los remitentes extranjeros de 11 dígitos.
        // El resultado de 14 dígitos no puede ser un móvil argentino y conserva el número original.
        if (preg_match('/^549([1-8][0-9]{10})$/D', $digits, $parts)) {
            return $this->canonical_from_digits($parts[1]);
        }

        // Un + o 00 explícito identifica a un número internacional.
        if (strpos($phone, '+') === 0 || strpos($digits, '00') === 0) {
            return $this->canonical_from_digits(ltrim($digits, '0'));
        }

        // Sin `+`: el 0 de marcado local (011…) se descarta.
        $digits = ltrim($digits, '0');

        // Formato móvil argentino anterior: área de 2 a 4 dígitos + 15 + abonado.
        // Los diez dígitos de área y abonado se conservan completos.
        if (strlen($digits) === 12 && preg_match('/^(11|[23][0-9]{2,3})15([0-9]+)$/D', $digits, $parts)) {
            return '+549' . $parts[1] . $parts[2];
        }

        if (strpos($digits, '54') === 0 && strlen($digits) >= 12) {
            return $this->canonical_from_digits($digits);
        }

        // Local argentino: área + número (10 dígitos) o móvil con el 9 y sin el país (11 dígitos que empiezan con 9).
        if (strlen($digits) === 10) {
            return '+549' . $digits;
        }
        if (strlen($digits) === 11 && $digits[0] === '9') {
            return '+54' . $digits;
        }

        // Once dígitos que no son móvil argentino, o más: ya trae su país.
        if (strlen($digits) >= 11) {
            return $this->canonical_from_digits($digits);
        }

        // Demasiado corto para ser un teléfono completo.
        return null;
    }

    /**
     * Teléfono canónico del REMITENTE tal como llegó en el webhook (`from_crudo`: dígitos internacionales).
     *
     * @param string|null $from_raw Remitente sin normalizar.
     *
     * @return string|null E.164 con `+`, o null si no hay dígitos.
     */
    public function canonical_from_sender(?string $from_raw): ?string
    {
        $digits = ltrim(preg_replace('/\D+/', '', (string) $from_raw) ?? '', '0');

        return $this->canonical_from_digits($digits);
    }

    /**
     * Pasa dígitos que ya incluyen el país a E.164: el 54 argentino se ordena con el normalizador y el resto
     * conserva su país tal cual.
     *
     * @param string $digits Dígitos con código de país.
     *
     * @return string|null E.164 con `+`, o null si no hay dígitos.
     */
    private function canonical_from_digits(string $digits): ?string
    {
        if (! preg_match('/^[1-9][0-9]{7,14}$/D', $digits)) {
            return null;
        }

        if (strpos($digits, '54') === 0) {
            return strlen($digits) === 12 || strlen($digits) === 13 ? WhatsappNormalizer::normalize($digits) : null;
        }

        return '+' . $digits;
    }

    /**
     * Indica si un teléfono canónico está bloqueado.
     *
     * @param string $canonical Teléfono E.164 con `+`.
     *
     * @return bool
     */
    public function is_blocked(string $canonical): bool
    {
        return DB::table('lead_whatsapp_blocks')->where('phone', $canonical)->exists();
    }

    /**
     * Indica si el remitente de un mensaje entrante está bloqueado.
     *
     * @param string|null $from_raw Remitente sin normalizar (`from_crudo`).
     *
     * @return bool
     */
    public function is_sender_blocked(?string $from_raw): bool
    {
        $canonical = $this->canonical_from_sender($from_raw);

        return $canonical !== null && $this->is_blocked($canonical);
    }

    /**
     * Estado del bloqueo para la ficha.
     *
     * @param Lead $lead Ficha abierta.
     *
     * @return array Claves `phone` (string|null) y `blocked` (bool).
     */
    public function state(Lead $lead): array
    {
        $canonical = $this->canonical_from_stored($lead->phone);

        return [
            'phone'   => $canonical,
            'blocked' => $canonical !== null && $this->is_blocked($canonical),
        ];
    }

    /**
     * Bloquea o desbloquea el número de la ficha, idempotente.
     *
     * Dentro de una transacción con el lead bloqueado (`lockForUpdate`) se compara el teléfono ACTUAL de la
     * ficha con el que vio el usuario, para no operar sobre un teléfono que cambió desde que se abrió el chat.
     *
     * @param int    $lead_id Id de la ficha.
     * @param string $phone   Teléfono que la pantalla tenía cargado.
     * @param bool   $blocked Estado pedido.
     *
     * @return array Claves `result` (una de las RESULT_*) y `state` (array phone/blocked, o null si no se operó).
     */
    public function set_blocked(int $lead_id, string $phone, bool $blocked): array
    {
        return DB::transaction(function () use ($lead_id, $phone, $blocked) {
            $lead = Lead::query()->lockForUpdate()->find($lead_id);
            if ($lead === null) {
                return ['result' => self::RESULT_NOT_FOUND, 'state' => null];
            }

            $current   = $this->canonical_from_stored($lead->phone);
            $requested = $this->canonical_from_stored($phone);

            if ($current === null || $requested === null) {
                return ['result' => self::RESULT_NO_PHONE, 'state' => null];
            }
            if ($current !== $requested) {
                return ['result' => self::RESULT_STALE, 'state' => null];
            }

            if ($blocked) {
                DB::table('lead_whatsapp_blocks')->insertOrIgnore([
                    'phone'      => $current,
                    'created_at' => now(),
                ]);
            } else {
                DB::table('lead_whatsapp_blocks')->where('phone', $current)->delete();
            }

            return ['result' => self::RESULT_OK, 'state' => ['phone' => $current, 'blocked' => $blocked]];
        });
    }
}
