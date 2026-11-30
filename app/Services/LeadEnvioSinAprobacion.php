<?php

namespace App\Services;

use App\Models\AdminSetting;

/**
 * Interruptor «ningún mensaje a un lead espera la aprobación de Lucas» (misión simulacion-embudo-perfiles, U2).
 *
 * Pedido literal de Lucas (29/11/2026): «Ningún mensaje a un lead debe requerir mi confirmación». Hasta hoy el 37 % de lo
 * que Martín escribía quedaba retenido con `requiere_verificacion` (escudo del lead, guardas de integridad, compromisos,
 * seguimientos, link de la prueba). Con el interruptor prendido —el default— nada de eso retiene: el mensaje sale solo y sin
 * demora. Con el interruptor en '0' todo vuelve a como era antes (camino de vuelta desde Cuenta).
 *
 * Es el ÚNICO punto de lectura: todos los puntos de retención llaman a {@see LeadEnvioSinAprobacion::activo()}.
 */
class LeadEnvioSinAprobacion
{
    /** Clave en `admin_settings`. Default '1' (prendido). */
    public const KEY = 'lead_mensajes_sin_aprobacion';

    /** Valor por defecto cuando la clave nunca se guardó: prendido. */
    private const DEFAULT = '1';

    /**
     * ¿Está prendido el envío sin aprobación?
     *
     * @return bool true si ningún mensaje a un lead debe esperar la aprobación de una persona.
     */
    public static function activo(): bool
    {
        return (string) AdminSetting::get(self::KEY, self::DEFAULT) === '1';
    }

    /**
     * Guarda el interruptor.
     *
     * @param bool $activo Nuevo valor.
     *
     * @return void
     */
    public static function guardar(bool $activo): void
    {
        AdminSetting::set(self::KEY, $activo ? '1' : '0');
    }
}
