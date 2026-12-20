<?php

namespace App\Services\Cuestionario;

use Illuminate\Support\Facades\Log;

/**
 * La bitácora del diagnóstico de la landing (misión diagnostico-sin-perdidas, 20/12/2026; PLAN §2.B5): `storage/logs/diagnostico.log`.
 *
 * Antes un envío rechazado quedaba, con suerte, en un log de nivel `info` que un `LOG_LEVEL` alto del servidor apagaba: nadie podía ver por qué una persona
 * no llegó a enviar. Ahora cada cosa que se ignora, se rechaza o falla en `POST api/landing/diagnostico`, y cada evento que reporta el navegador, deja una
 * línea acá. El canal `diagnostico` (ver `config/logging.php`) tiene el nivel `debug` fijo y no lo apaga ninguna configuración.
 *
 * 🔴 SIN DATOS PERSONALES: nunca se escribe el nombre, el negocio, el correo, las respuestas ni el teléfono entero. Las claves de esos datos que alguien
 * pase por error en el contexto se descartan, y el teléfono se reduce a sus últimos cuatro dígitos.
 *
 * La bitácora no puede tirar un envío: si el log mismo falla (disco lleno, permisos), se traga el error.
 */
class CuestionarioBitacora
{
    /** Niveles de log que acepta {@see anotar()}. */
    const NIVELES = ['debug', 'info', 'notice', 'warning', 'error'];

    /** Claves del contexto que son datos personales y que {@see anotar()} nunca escribe. */
    const CLAVES_PERSONALES = ['nombre', 'negocio', 'email', 'correo', 'whatsapp', 'respuestas', 'valor', 'valores'];

    /**
     * Anota una línea en la bitácora del diagnóstico.
     *
     * Suma sola la IP, el user agent (hasta 200 caracteres) y el id del envío (el encabezado `X-Diagnostico-Envio`, o el que se pase en el contexto) del
     * pedido que se está atendiendo.
     *
     * @param string               $motivo   Qué pasó, en minúsculas y con guiones bajos (`claves_ignoradas`, `email_descartado`, `limite_ip`…): es el mensaje de la línea.
     * @param array<string, mixed> $contexto Detalle sin datos personales; con la clave `telefono` se anotan sólo sus últimos cuatro dígitos (`telefono_final`).
     * @param string               $nivel    `debug`, `info`, `notice`, `warning` (por defecto) o `error`.
     *
     * @return void
     */
    public static function anotar(string $motivo, array $contexto = [], string $nivel = 'warning'): void
    {
        try {
            if (! in_array($nivel, self::NIVELES, true)) {
                $nivel = 'warning';
            }

            /* El teléfono, enmascarado, antes de limpiar las claves personales. */
            if (isset($contexto['telefono']) && is_scalar($contexto['telefono'])) {
                $contexto['telefono_final'] = self::enmascarar_telefono((string) $contexto['telefono']);
            }
            foreach (array_merge(self::CLAVES_PERSONALES, ['telefono']) as $clave) {
                unset($contexto[$clave]);
            }

            /* Lo del pedido en curso (en un comando o una cola no hay pedido y esto queda vacío). */
            $pedido    = app()->bound('request') ? app('request') : null;
            $encabezado = $pedido !== null ? (string) $pedido->header('X-Diagnostico-Envio', '') : '';

            $base = [
                'ip'         => $pedido !== null ? (string) $pedido->ip() : '',
                'envio_id'   => isset($contexto['envio_id']) ? (string) $contexto['envio_id'] : $encabezado,
                'user_agent' => $pedido !== null ? mb_substr((string) $pedido->userAgent(), 0, 200) : '',
            ];
            unset($contexto['envio_id']);

            Log::channel('diagnostico')->{$nivel}($motivo, array_merge($base, $contexto));
        } catch (\Throwable $e) {
            /* La bitácora nunca tira un envío. */
        }
    }

    /**
     * Los últimos cuatro dígitos de un teléfono, para reconocerlo en una conversación sin guardarlo entero.
     *
     * @param string $telefono Teléfono en cualquier formato.
     *
     * @return string Hasta cuatro dígitos ('' si no había ninguno).
     */
    public static function enmascarar_telefono(string $telefono): string
    {
        return substr((string) preg_replace('/[^0-9]+/', '', $telefono), -4);
    }
}
