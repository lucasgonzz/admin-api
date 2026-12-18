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

    /** Clave en `admin_settings` del interruptor del embudo propio del diagnóstico (misión diagnostico-embudo-propio, U2): '0' lo apaga, '1' lo prende. */
    const KEY_EMBUDO_PROPIO_ACTIVO = 'diagnostico_embudo_propio_activo';

    /**
     * Si el embudo propio del diagnóstico está prendido: el lead que crea el diagnóstico se marca `diagnostico_web`, no recibe la tarjeta de «Calificados» y
     * el módulo Leads no lo lista ni lo cuenta. Un '0' guardado lo apaga; sin valor (o cualquier otro) manda la config de fábrica. Apagado el diagnóstico
     * hace exactamente lo de antes de la misión (tarjeta incluida): es la vuelta atrás.
     *
     * @return bool
     */
    public static function embudo_propio_activo(): bool
    {
        $guardado = AdminSetting::get(self::KEY_EMBUDO_PROPIO_ACTIVO, null);

        if ($guardado !== null && trim((string) $guardado) === '0') {
            return false;
        }

        return (bool) config('cuestionario.embudo_propio.activo', true);
    }

    /**
     * Si los audios de los chats de un diagnóstico se transcriben con OpenAI aunque el interruptor general de audios salientes
     * (`WHATSAPP_OUTBOUND_AUDIO_TRANSCRIPTION`) esté apagado (misión diagnostico-embudo-propio, U6). Hace falta el valor de fábrica
     * `config('cuestionario.transcribir_audios')` y una clave de OpenAI cargada. No decide por sí sola: el teléfono además tiene que ser de un diagnóstico
     * (ver {@see \App\Services\Diagnostico\DiagnosticoAudiosService}); los audios de los demás chats personales no se mandan a OpenAI por esta vía.
     *
     * @return bool
     */
    public static function transcribir_audios_del_diagnostico(): bool
    {
        return (bool) config('cuestionario.transcribir_audios', true)
            && trim((string) config('services.openai_transcription.api_key')) !== '';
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
