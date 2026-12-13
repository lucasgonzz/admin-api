<?php

namespace App\Services\Diagnostico;

use App\Models\Admin;
use App\Models\AdminSetting;

/**
 * Interruptores y permisos de la conversación de WhatsApp del diagnóstico web (misión diagnostico-whatsapp-auto, 13/12/2026).
 *
 * Todo estático y sin estado: lee el interruptor vivo de `admin_settings` y los valores de fábrica de `config/cuestionario.php`.
 */
class DiagnosticoWhatsappSettings
{
    /** Clave en `admin_settings` del interruptor del primer contacto automático: '0' lo apaga, '1' lo prende. */
    const KEY_PRIMER_CONTACTO_ACTIVO = 'diagnostico_primer_contacto_activo';

    /**
     * Si el primer contacto automático está prendido. Un '0' guardado lo apaga; sin valor (o cualquier otro) manda la config de fábrica.
     *
     * @return bool
     */
    public static function primer_contacto_activo(): bool
    {
        $guardado = AdminSetting::get(self::KEY_PRIMER_CONTACTO_ACTIVO, null);

        if ($guardado !== null && trim((string) $guardado) === '0') {
            return false;
        }

        return (bool) config('cuestionario.primer_contacto.activo', true);
    }

    /**
     * Ids de los admins humanos que pueden ver la conversación de WhatsApp de los diagnósticos.
     *
     * @return array<int, int>
     */
    public static function admins_de_la_conversacion(): array
    {
        $ids = [];
        foreach ((array) config('cuestionario.conversacion_admin_ids', [1]) as $id) {
            $ids[] = (int) $id;
        }

        return $ids;
    }

    /**
     * Si un admin puede ver y operar la conversación: es un admin humano (ni agente ni «Sólo Leads») y está en la lista de la config.
     *
     * @param Admin|null $admin Quien pide (null si no hay sesión).
     *
     * @return bool
     */
    public static function puede_ver_la_conversacion($admin): bool
    {
        if (! $admin instanceof Admin) {
            return false;
        }

        if ((bool) $admin->es_agente || (bool) $admin->solo_leads) {
            return false;
        }

        return in_array((int) $admin->id, self::admins_de_la_conversacion(), true);
    }
}
