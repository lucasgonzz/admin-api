<?php

namespace App\Services;

use App\Models\AdminSetting;
use App\Models\Lead;

/**
 * Textos y demora de los mensajes automáticos de onboarding WhatsApp para leads nuevos.
 *
 * Persistencia en `admin_settings`; valores por defecto equivalentes al comportamiento histórico.
 */
class LeadWhatsappOnboardingSettings
{
    /** Clave: mensaje automático inmediato cuando hay nombre de contacto. */
    public const KEY_AUTO_WITH_NAME = 'lead_whatsapp_auto_message_with_name';

    /** Clave: mensaje automático inmediato sin nombre de contacto. */
    public const KEY_AUTO_WITHOUT_NAME = 'lead_whatsapp_auto_message_without_name';

    /** Clave: mensaje de bienvenida/presentación diferido con nombre. */
    public const KEY_WELCOME_WITH_NAME = 'lead_whatsapp_welcome_message_with_name';

    /** Clave: mensaje de bienvenida/presentación diferido sin nombre. */
    public const KEY_WELCOME_WITHOUT_NAME = 'lead_whatsapp_welcome_message_without_name';

    /** Clave: segundos de espera antes del mensaje de bienvenida. */
    public const KEY_WELCOME_DELAY_SECONDS = 'lead_whatsapp_welcome_delay_seconds';

    /**
     * Clave: mensaje automático inmediato para el lead que llega con la FRASE DE UN BOTÓN (la
     * landing, la landing vieja o Instagram; misión flujo-lead-landing-closer, 17/10/2026).
     *
     * Ese lead no escribió nada propio: tocó un botón que decía "quiero hacer la demo". El auto
     * genérico ("un asesor se pondrá en contacto a la brevedad") le suena a cola de espera; acá se
     * le anuncia que Martín se suma enseguida, y la presentación sale a los pocos segundos (ver
     * KEY_WELCOME_DELAY_SECONDS_LANDING). No lleva `{nombre}`: el lead de la landing casi nunca
     * llega con nombre de perfil y el saludo con nombre se pide después, como siempre.
     */
    public const KEY_AUTO_LANDING = 'lead_whatsapp_auto_message_landing';

    /**
     * Clave: segundos entre el auto landing y la presentación de Martín para el lead de un botón.
     * Default 10 (contra los 60 del lead genérico): el que tocó un botón está esperando que alguien
     * le hable ya, no en un minuto. Mismo rango 0-3600 que la demora genérica.
     */
    public const KEY_WELCOME_DELAY_SECONDS_LANDING = 'lead_whatsapp_welcome_delay_seconds_landing';

    /** Clave: segundos de inactividad del lead antes de pedir sugerencia a Claude (debounce). */
    public const KEY_AI_SUGGESTION_DELAY_SECONDS = 'lead_whatsapp_ai_suggestion_delay_seconds';

    /**
     * Clave: MINUTOS hasta enviar automáticamente una sugerencia con requiere_verificacion=true.
     * Es la ÚNICA demora de auto-envío que existe en el sistema: aplica a todo mensaje que
     * requiere verificación, ya sea por el flag `requiere_verificacion_mensajes` del lead, por
     * estar en el tramo de coordinación de agenda, o por `requiere_verificacion` devuelto por
     * Claude. Sin verificación, el envío es inmediato (no hay demora que configurar).
     *
     * Decisión de Lucas (13/7/2026): esta es la ÚNICA demora de esta clase que se mide en
     * minutos (antes en segundos, ver migración 2026_07_13_110000). El resto sigue en segundos.
     */
    public const KEY_VERIFICACION_AGENDAMIENTO_AUTO_SEND_DELAY_MINUTES = 'lead_whatsapp_verificacion_agendamiento_auto_send_delay_minutes';

    /**
     * Clave: interruptor global de Cuenta que gobierna toda la retención automática de mensajes
     * por el tramo de agenda (decisión de Lucas, 1/9/2026).
     *
     * En `true` (default, comportamiento histórico intacto):
     * - `Lead::booted()` sigue auto-encendiendo `requiere_verificacion_mensajes` (latch) al entrar
     *   a la ventana `solicita_disponibilidad` → `closer_activo`.
     * - `LeadAiService::requires_agendamiento_verification_gate()` sigue difiriendo el paquete
     *   entero (mensaje + acciones: agendar_demo, cancelar_demo, confirmar_ingreso,
     *   marcar_no_ingreso) mientras el lead esté en el tramo, sin importar a qué apunte el mensaje.
     * - `LeadFollowupService` sigue reteniendo el seguimiento por plantilla en vez de enviarlo.
     *
     * En `false`: nada de lo anterior se dispara por el solo hecho del tramo. Un lead que entra a
     * `solicita_disponibilidad` no se marca solo, y las acciones de agenda —incluidas las que
     * escriben el calendario real del closer— se aplican en el acto, sin espera de aprobación.
     *
     * Lo que este interruptor NUNCA apaga: el flag por-lead `requiere_verificacion_mensajes`
     * prendido a mano (botón del escudo en la conversación), el `requiere_verificacion` explícito
     * que devuelva Claude en su propia respuesta, ni las guardas de error del sistema.
     */
    public const KEY_AUTO_ACTIVAR_VERIFICACION_AL_SOLICITAR_DISPONIBILIDAD = 'lead_whatsapp_auto_activar_verificacion_al_solicitar_disponibilidad';

    /** Placeholder documentado en plantillas editables desde admin-spa. */
    public const PLACEHOLDER_NOMBRE = '{nombre}';

    /**
     * Mensaje automático por defecto (con nombre): respuesta inmediata al primer inbound.
     */
    private const DEFAULT_AUTO_WITH_NAME = '¡Hola {nombre}! 👋 Ya te atendemos, dame un momento.';

    /**
     * Mensaje automático por defecto (sin nombre).
     */
    private const DEFAULT_AUTO_WITHOUT_NAME = '¡Hola! 👋 Un asesor comercial se pondrá en contacto a la brevedad.';

    /**
     * Mensaje de bienvenida por defecto (con nombre): presentación de ComercioCity.
     */
    private const DEFAULT_WELCOME_WITH_NAME = "¡Hola {nombre}! 👋 Soy Martín, del equipo de ComercioCity.\n"
        . "Gracias por escribirnos. ComercioCity es una plataforma de gestión para distribuidoras y comercios — incluye ERP, ecommerce integrado, facturación ARCA, implementación completa y soporte humano real.\n"
        . 'Para ver si te podemos ayudar, necesito entender un poco tu negocio. ¿A qué se dedica tu empresa y cuántas personas trabajan con vos?';

    /**
     * Mensaje de bienvenida por defecto (sin nombre).
     */
    private const DEFAULT_WELCOME_WITHOUT_NAME = "¡Hola! 👋 Soy Martín, del equipo de ComercioCity.\n"
        . "Gracias por escribirnos. ComercioCity es una plataforma de gestión para distribuidoras y comercios — incluye ERP, ecommerce integrado, facturación ARCA, implementación completa y soporte humano real.\n"
        . 'Para ver si te podemos ayudar, necesito entender un poco tu negocio. ¿A qué se dedica tu empresa y cuántas personas trabajan con vos?';

    /** Demora por defecto antes del mensaje de bienvenida (segundos). */
    private const DEFAULT_WELCOME_DELAY_SECONDS = 60;

    /**
     * Mensaje automático por defecto para el lead que llega con la frase de un botón (17/10/2026,
     * texto dictado por Lucas). Sin `{nombre}` a propósito: ver KEY_AUTO_LANDING.
     */
    private const DEFAULT_AUTO_LANDING = '¡Hola! 👋 Enseguida Martín se suma a la conversación.';

    /** Demora por defecto entre el auto landing y la presentación (segundos). Ver KEY_WELCOME_DELAY_SECONDS_LANDING. */
    private const DEFAULT_WELCOME_DELAY_SECONDS_LANDING = 10;

    /** Demora por defecto antes de pedir sugerencia IA tras mensajes del lead (segundos). */
    private const DEFAULT_AI_SUGGESTION_DELAY_SECONDS = 60;

    /**
     * Demora por defecto antes de enviar automáticamente una sugerencia que requiere verificación
     * en el tramo de coordinación de agenda, si nadie la revisó a tiempo (minutos). 30 minutos.
     */
    private const DEFAULT_VERIFICACION_AGENDAMIENTO_AUTO_SEND_DELAY_MINUTES = 30;

    /**
     * Default del interruptor global (1/9/2026): `'1'` preserva el comportamiento histórico para
     * toda instalación que nunca abrió la pantalla de Cuenta a tocar esto.
     */
    private const DEFAULT_AUTO_ACTIVAR_VERIFICACION_AL_SOLICITAR_DISPONIBILIDAD = '1';

    /** Mínimo y máximo permitidos para demora del mensaje de bienvenida (segundos). 0 = envío inmediato. */
    public const DELAY_MIN_SECONDS = 0;

    public const DELAY_MAX_SECONDS = 3600;

    /** Mínimo y máximo para debounce antes de pedir sugerencia IA (0 = consulta inmediata). */
    public const AI_SUGGESTION_DELAY_MIN_SECONDS = 0;

    public const AI_SUGGESTION_DELAY_MAX_SECONDS = 3600;

    /** Mínimo para auto-envío en tramo de agendamiento, en minutos (0 = inmediato). Sin tope superior. */
    public const VERIFICACION_AGENDAMIENTO_AUTO_SEND_DELAY_MIN_MINUTES = 0;

    /**
     * Devuelve la configuración completa para el panel (GET settings).
     *
     * @return array<string, mixed>
     */
    public static function to_array(): array
    {
        return [
            'auto_message_with_name'    => self::get_auto_message_with_name(),
            'auto_message_without_name' => self::get_auto_message_without_name(),
            'welcome_message_with_name' => self::get_welcome_message_with_name(),
            'welcome_message_without_name' => self::get_welcome_message_without_name(),
            'welcome_delay_seconds'        => self::get_welcome_delay_seconds(),
            /* Onboarding del lead que llega con la frase de un botón (17/10/2026). Se exponen para que
             * el panel pueda editarlos; el SPA de hoy los ignora y el PUT los acepta como opcionales. */
            'auto_message_landing'         => self::get_auto_message_landing(),
            'welcome_delay_seconds_landing' => self::get_welcome_delay_seconds_landing(),
            'ai_suggestion_delay_seconds'         => self::get_ai_suggestion_delay_seconds(),
            'verificacion_agendamiento_auto_send_delay_minutes' => self::get_verificacion_agendamiento_auto_send_delay_minutes(),
            'auto_activar_verificacion_al_solicitar_disponibilidad' => self::get_auto_activar_verificacion_al_solicitar_disponibilidad(),
            'placeholder_nombre'                  => self::PLACEHOLDER_NOMBRE,
            /* Ningún mensaje a un lead espera aprobación (misión simulacion-embudo-perfiles, U2): prendido por defecto. El SPA viejo lo ignora. */
            'mensajes_sin_aprobacion'             => LeadEnvioSinAprobacion::activo(),
            /* Flujo de entrada nuevo (misión embudo-whatsapp-precios, E2): el interruptor (apagado por defecto) y los
             * textos precargados de los anuncios (uno por línea; no cuentan como pregunta). El SPA de hoy los ignora. */
            'flujo_entrada_activo'                => LeadFlujoEntradaService::activo(),
            'flujo_textos_precargados'            => (string) AdminSetting::get(LeadFlujoEntradaService::KEY_TEXTOS_PRECARGADOS, ''),
            /* Charla antes de la demo (misión leads-charla-antes-de-la-demo): el interruptor, PRENDIDO por defecto. El SPA de hoy lo ignora. */
            'charla_antes_de_la_demo_activa'      => LeadFlujoEntradaService::charla_activa(),
            /* Modo «prueba y reunión» (misión embudo-prueba-y-reunion-lucas): el interruptor, APAGADO por defecto. El SPA de hoy lo ignora. */
            'prueba_y_reunion_activa'             => LeadPruebaYReunionService::activo(),
            /* Motor de compromisos y leads de otros medios (misión leads-referidos-compromisos, E2): los tres interruptores nacen
             * APAGADOS y los dos nombres de plantilla de Meta. El SPA de hoy los ignora. */
            'compromisos_activo'                  => LeadCompromisoService::activo(),
            'compromisos_deteccion_ia'            => (string) AdminSetting::get(LeadCompromisoService::SETTING_DETECCION_IA, '0') === '1',
            'compromisos_envio_automatico'        => LeadCompromisoService::envio_automatico_activo(),
            'compromiso_plantilla'                => LeadCompromisoService::nombre_de_la_plantilla(),
            'referido_plantilla'                  => trim((string) AdminSetting::get(LeadAltaExternaService::SETTING_PLANTILLA, '')),
        ];
    }

    /**
     * Persiste la configuración validada desde admin-spa.
     *
     * @param array<string, mixed> $data Campos del formulario.
     *
     * @return void
     */
    public static function persist_from_request(array $data): void
    {
        AdminSetting::set(self::KEY_AUTO_WITH_NAME, trim((string) $data['auto_message_with_name']));
        AdminSetting::set(self::KEY_AUTO_WITHOUT_NAME, trim((string) $data['auto_message_without_name']));
        AdminSetting::set(self::KEY_WELCOME_WITH_NAME, trim((string) $data['welcome_message_with_name']));
        AdminSetting::set(self::KEY_WELCOME_WITHOUT_NAME, trim((string) $data['welcome_message_without_name']));
        AdminSetting::set(self::KEY_WELCOME_DELAY_SECONDS, (string) (int) $data['welcome_delay_seconds']);
        /* Las dos claves del lead de un botón son OPCIONALES en el PUT (17/10/2026): el controller y el
         * SPA de hoy no las mandan, y un `$data['...']` a secas tiraría "Undefined index" en cada
         * guardado de la pantalla de Cuenta. Se escriben solo si vinieron. */
        if (array_key_exists('auto_message_landing', $data) && trim((string) $data['auto_message_landing']) !== '') {
            AdminSetting::set(self::KEY_AUTO_LANDING, trim((string) $data['auto_message_landing']));
        }
        if (array_key_exists('welcome_delay_seconds_landing', $data) && $data['welcome_delay_seconds_landing'] !== null && $data['welcome_delay_seconds_landing'] !== '') {
            AdminSetting::set(
                self::KEY_WELCOME_DELAY_SECONDS_LANDING,
                (string) self::clamp_welcome_delay((int) $data['welcome_delay_seconds_landing'])
            );
        }
        /* Las dos claves del flujo de entrada nuevo (E2 de embudo-whatsapp-precios) son OPCIONALES en el PUT: un SPA que no
         * las manda no puede apagar el flujo ni borrar los textos precargados. Se escriben sólo si vinieron. */
        if (array_key_exists('flujo_entrada_activo', $data) && $data['flujo_entrada_activo'] !== null) {
            /* Al PRENDERLO (apagado → prendido) se sella el encendido: sólo los leads creados desde ahora entran al flujo.
               Guardar con el flujo ya prendido no renueva el sello; apagar no lo borra. */
            $estaba_prendido = LeadFlujoEntradaService::activo();
            AdminSetting::set(LeadFlujoEntradaService::KEY_ACTIVO, $data['flujo_entrada_activo'] ? '1' : '0');
            if ($data['flujo_entrada_activo'] && ! $estaba_prendido) {
                LeadFlujoEntradaService::sellar_encendido();
            }
        }
        /* El interruptor «mensajes a leads sin aprobación» es OPCIONAL en el PUT: un SPA viejo que no lo manda no lo cambia. */
        if (array_key_exists('mensajes_sin_aprobacion', $data) && $data['mensajes_sin_aprobacion'] !== null) {
            LeadEnvioSinAprobacion::guardar((bool) $data['mensajes_sin_aprobacion']);
        }
        /* El interruptor de la charla antes de la demo es OPCIONAL en el PUT, por la misma razón: un SPA que no lo manda no puede prenderla
         * ni apagarla. Se escribe sólo si vino. */
        if (array_key_exists('charla_antes_de_la_demo_activa', $data) && $data['charla_antes_de_la_demo_activa'] !== null) {
            AdminSetting::set(LeadFlujoEntradaService::KEY_CHARLA, $data['charla_antes_de_la_demo_activa'] ? '1' : '0');
        }
        /* El interruptor del modo «prueba y reunión» también es OPCIONAL en el PUT (un SPA que no lo manda no lo cambia). Se escribe sólo si vino. */
        if (array_key_exists('prueba_y_reunion_activa', $data) && $data['prueba_y_reunion_activa'] !== null) {
            AdminSetting::set(LeadPruebaYReunionService::KEY_ACTIVO, $data['prueba_y_reunion_activa'] ? '1' : '0');
        }
        /* La textarea vacía llega como null (el middleware convierte '' en null): con la clave presente es «borrar los textos». */
        if (array_key_exists('flujo_textos_precargados', $data)) {
            AdminSetting::set(LeadFlujoEntradaService::KEY_TEXTOS_PRECARGADOS, trim((string) $data['flujo_textos_precargados']));
        }
        /* Los cinco campos del motor de compromisos y de los leads de otros medios (misión leads-referidos-compromisos, E2) son
         * OPCIONALES en el PUT, por la misma razón que el flujo de entrada: el SPA que ya está en producción no los manda, y un
         * PUT sin ellos no puede apagar el motor ni borrar los nombres de plantilla. Se escriben sólo si vinieron. */
        $interruptores_del_motor = [
            'compromisos_activo'           => LeadCompromisoService::SETTING_ACTIVO,
            'compromisos_deteccion_ia'     => LeadCompromisoService::SETTING_DETECCION_IA,
            'compromisos_envio_automatico' => LeadCompromisoService::SETTING_ENVIO_AUTOMATICO,
        ];
        foreach ($interruptores_del_motor as $campo => $clave) {
            if (array_key_exists($campo, $data) && $data[$campo] !== null) {
                AdminSetting::set($clave, $data[$campo] ? '1' : '0');
            }
        }
        /* Un nombre vacío llega como null (el middleware convierte '' en null): con la clave presente es «volver al default». */
        if (array_key_exists('compromiso_plantilla', $data)) {
            AdminSetting::set(LeadCompromisoService::SETTING_PLANTILLA, trim((string) $data['compromiso_plantilla']));
        }
        if (array_key_exists('referido_plantilla', $data)) {
            AdminSetting::set(LeadAltaExternaService::SETTING_PLANTILLA, trim((string) $data['referido_plantilla']));
        }
        AdminSetting::set(self::KEY_AI_SUGGESTION_DELAY_SECONDS, (string) (int) $data['ai_suggestion_delay_seconds']);
        AdminSetting::set(
            self::KEY_VERIFICACION_AGENDAMIENTO_AUTO_SEND_DELAY_MINUTES,
            (string) (int) $data['verificacion_agendamiento_auto_send_delay_minutes']
        );
        AdminSetting::set(
            self::KEY_AUTO_ACTIVAR_VERIFICACION_AL_SOLICITAR_DISPONIBILIDAD,
            $data['auto_activar_verificacion_al_solicitar_disponibilidad'] ? '1' : '0'
        );
    }

    /**
     * Siembra valores por defecto si aún no existen en BD.
     *
     * @return void
     */
    public static function seed_defaults_if_missing(): void
    {
        if (AdminSetting::get(self::KEY_AUTO_WITH_NAME) === null) {
            AdminSetting::set(self::KEY_AUTO_WITH_NAME, self::DEFAULT_AUTO_WITH_NAME);
        }
        if (AdminSetting::get(self::KEY_AUTO_WITHOUT_NAME) === null) {
            AdminSetting::set(self::KEY_AUTO_WITHOUT_NAME, self::DEFAULT_AUTO_WITHOUT_NAME);
        }
        if (AdminSetting::get(self::KEY_WELCOME_WITH_NAME) === null) {
            AdminSetting::set(self::KEY_WELCOME_WITH_NAME, self::DEFAULT_WELCOME_WITH_NAME);
        }
        if (AdminSetting::get(self::KEY_WELCOME_WITHOUT_NAME) === null) {
            AdminSetting::set(self::KEY_WELCOME_WITHOUT_NAME, self::DEFAULT_WELCOME_WITHOUT_NAME);
        }
        if (AdminSetting::get(self::KEY_WELCOME_DELAY_SECONDS) === null) {
            AdminSetting::set(self::KEY_WELCOME_DELAY_SECONDS, (string) self::DEFAULT_WELCOME_DELAY_SECONDS);
        }
        if (AdminSetting::get(self::KEY_AUTO_LANDING) === null) {
            AdminSetting::set(self::KEY_AUTO_LANDING, self::DEFAULT_AUTO_LANDING);
        }
        if (AdminSetting::get(self::KEY_WELCOME_DELAY_SECONDS_LANDING) === null) {
            AdminSetting::set(self::KEY_WELCOME_DELAY_SECONDS_LANDING, (string) self::DEFAULT_WELCOME_DELAY_SECONDS_LANDING);
        }
        if (AdminSetting::get(self::KEY_AI_SUGGESTION_DELAY_SECONDS) === null) {
            AdminSetting::set(self::KEY_AI_SUGGESTION_DELAY_SECONDS, (string) self::DEFAULT_AI_SUGGESTION_DELAY_SECONDS);
        }
        if (AdminSetting::get(self::KEY_VERIFICACION_AGENDAMIENTO_AUTO_SEND_DELAY_MINUTES) === null) {
            AdminSetting::set(
                self::KEY_VERIFICACION_AGENDAMIENTO_AUTO_SEND_DELAY_MINUTES,
                (string) self::DEFAULT_VERIFICACION_AGENDAMIENTO_AUTO_SEND_DELAY_MINUTES
            );
        }
        if (AdminSetting::get(self::KEY_AUTO_ACTIVAR_VERIFICACION_AL_SOLICITAR_DISPONIBILIDAD) === null) {
            AdminSetting::set(
                self::KEY_AUTO_ACTIVAR_VERIFICACION_AL_SOLICITAR_DISPONIBILIDAD,
                self::DEFAULT_AUTO_ACTIVAR_VERIFICACION_AL_SOLICITAR_DISPONIBILIDAD
            );
        }
        /* El flujo de entrada nuevo nace APAGADO (E2 de embudo-whatsapp-precios): lo prende Lucas desde Cuenta, después de
           aplicar el conocimiento nuevo. Sólo se siembra la clave si falta, para que el GET la muestre. */
        if (AdminSetting::get(LeadFlujoEntradaService::KEY_ACTIVO) === null) {
            AdminSetting::set(LeadFlujoEntradaService::KEY_ACTIVO, '0');
        }
        /* La charla antes de la demo nace PRENDIDA (decisión de producto, 27/11/2026): sólo se siembra la clave si falta, para que el GET la
           muestre. Sin fila ya regía el '1' por defecto. */
        if (AdminSetting::get(LeadFlujoEntradaService::KEY_CHARLA) === null) {
            AdminSetting::set(LeadFlujoEntradaService::KEY_CHARLA, '1');
        }
    }

    /**
     * @return string
     */
    public static function get_auto_message_with_name(): string
    {
        return (string) AdminSetting::get(self::KEY_AUTO_WITH_NAME, self::DEFAULT_AUTO_WITH_NAME);
    }

    /**
     * @return string
     */
    public static function get_auto_message_without_name(): string
    {
        return (string) AdminSetting::get(self::KEY_AUTO_WITHOUT_NAME, self::DEFAULT_AUTO_WITHOUT_NAME);
    }

    /**
     * @return string
     */
    public static function get_welcome_message_with_name(): string
    {
        return (string) AdminSetting::get(self::KEY_WELCOME_WITH_NAME, self::DEFAULT_WELCOME_WITH_NAME);
    }

    /**
     * @return string
     */
    public static function get_welcome_message_without_name(): string
    {
        return (string) AdminSetting::get(self::KEY_WELCOME_WITHOUT_NAME, self::DEFAULT_WELCOME_WITHOUT_NAME);
    }

    /**
     * Segundos de espera antes de enviar el mensaje de bienvenida.
     *
     * @return int
     */
    public static function get_welcome_delay_seconds(): int
    {
        $raw = AdminSetting::get(self::KEY_WELCOME_DELAY_SECONDS, (string) self::DEFAULT_WELCOME_DELAY_SECONDS);
        $seconds = (int) $raw;

        return self::clamp_welcome_delay($seconds);
    }

    /**
     * Mensaje automático inmediato para el lead cuyo PRIMER mensaje es la frase de un botón
     * (misión flujo-lead-landing-closer, 17/10/2026). Sin placeholder de nombre.
     *
     * @return string
     */
    public static function get_auto_message_landing(): string
    {
        $texto = trim((string) AdminSetting::get(self::KEY_AUTO_LANDING, self::DEFAULT_AUTO_LANDING));

        /* Una fila vacía (borrada a mano) no puede dejar al lead sin auto: cae al default. */
        return $texto !== '' ? $texto : self::DEFAULT_AUTO_LANDING;
    }

    /**
     * Segundos entre el auto landing y la presentación de Martín para el lead de un botón.
     * Mismo rango que la demora genérica (0 = sync).
     *
     * @return int
     */
    public static function get_welcome_delay_seconds_landing(): int
    {
        $raw = AdminSetting::get(self::KEY_WELCOME_DELAY_SECONDS_LANDING, (string) self::DEFAULT_WELCOME_DELAY_SECONDS_LANDING);

        return self::clamp_welcome_delay((int) $raw);
    }

    /**
     * Acota la demora del mensaje de bienvenida al rango permitido.
     *
     * @param int $value
     *
     * @return int
     */
    public static function clamp_welcome_delay(int $value): int
    {
        if ($value < self::DELAY_MIN_SECONDS) {
            return self::DELAY_MIN_SECONDS;
        }

        if ($value > self::DELAY_MAX_SECONDS) {
            return self::DELAY_MAX_SECONDS;
        }

        return $value;
    }

    /**
     * Segundos de espera tras el último mensaje del lead antes de pedir sugerencia a Claude.
     *
     * Cada nuevo inbound reinicia el contador (debounce).
     *
     * @return int
     */
    public static function get_ai_suggestion_delay_seconds(): int
    {
        $raw = AdminSetting::get(self::KEY_AI_SUGGESTION_DELAY_SECONDS, (string) self::DEFAULT_AI_SUGGESTION_DELAY_SECONDS);
        $seconds = (int) $raw;

        return self::clamp_ai_suggestion_delay($seconds);
    }

    /**
     * Acota la demora antes de pedir sugerencia IA al rango permitido.
     *
     * @param int $value
     *
     * @return int
     */
    public static function clamp_ai_suggestion_delay(int $value): int
    {
        if ($value < self::AI_SUGGESTION_DELAY_MIN_SECONDS) {
            return self::AI_SUGGESTION_DELAY_MIN_SECONDS;
        }

        if ($value > self::AI_SUGGESTION_DELAY_MAX_SECONDS) {
            return self::AI_SUGGESTION_DELAY_MAX_SECONDS;
        }

        return $value;
    }

    /**
     * Minutos hasta auto-envío de una sugerencia con requiere_verificacion=true. Es la única
     * demora de auto-envío del sistema; ver constante KEY_VERIFICACION_AGENDAMIENTO_AUTO_SEND_DELAY_MINUTES.
     *
     * @return int
     */
    public static function get_verificacion_agendamiento_auto_send_delay_minutes(): int
    {
        $raw = AdminSetting::get(
            self::KEY_VERIFICACION_AGENDAMIENTO_AUTO_SEND_DELAY_MINUTES,
            (string) self::DEFAULT_VERIFICACION_AGENDAMIENTO_AUTO_SEND_DELAY_MINUTES
        );
        $minutes = (int) $raw;

        return self::clamp_verificacion_agendamiento_auto_send_delay_minutes($minutes);
    }

    /**
     * Acota la demora de auto-envío en agendamiento (minutos): solo mínimo 0, sin tope superior.
     *
     * @param int $value
     *
     * @return int
     */
    public static function clamp_verificacion_agendamiento_auto_send_delay_minutes(int $value): int
    {
        if ($value < self::VERIFICACION_AGENDAMIENTO_AUTO_SEND_DELAY_MIN_MINUTES) {
            return self::VERIFICACION_AGENDAMIENTO_AUTO_SEND_DELAY_MIN_MINUTES;
        }

        return $value;
    }

    /**
     * Interruptor global de Cuenta: ¿sigue vigente la retención automática de mensajes por el
     * solo hecho de que el lead esté en el tramo de agenda (solicita_disponibilidad..closer_activo)?
     *
     * Gobierna: el latch de `Lead::booted()`, el gate de agendamiento de `LeadAiService`
     * (`requires_agendamiento_verification_gate()` y sus dos puntos de retención hermanos) y la
     * retención de seguimientos por plantilla de `LeadFollowupService`. Default `true`.
     *
     * NO gobierna: el toggle manual por-lead `requiere_verificacion_mensajes` (botón del escudo en
     * la conversación, siempre gana), el `requiere_verificacion` explícito que devuelva Claude, ni
     * las guardas de error del sistema (respuesta sin respaldo documental, agenda fuera de
     * secuencia, slot descartado, etc.).
     *
     * @return bool
     */
    public static function get_auto_activar_verificacion_al_solicitar_disponibilidad(): bool
    {
        return AdminSetting::get(
            self::KEY_AUTO_ACTIVAR_VERIFICACION_AL_SOLICITAR_DISPONIBILIDAD,
            self::DEFAULT_AUTO_ACTIVAR_VERIFICACION_AL_SOLICITAR_DISPONIBILIDAD
        ) === '1';
    }

    /**
     * Arma el cuerpo del mensaje automático inmediato según plantilla y nombre del contacto.
     *
     * @param string|null $display_name Nombre del lead o perfil WhatsApp.
     *
     * @return string
     */
    public static function build_auto_message_body(?string $display_name): string
    {
        $name = self::normalize_contact_name($display_name);
        if ($name !== null) {
            return self::apply_nombre_placeholder(self::get_auto_message_with_name(), $name);
        }

        return self::get_auto_message_without_name();
    }

    /**
     * Arma el cuerpo del mensaje de bienvenida diferido según plantilla y nombre.
     *
     * @param string|null $display_name
     *
     * @return string
     */
    public static function build_welcome_message_body(?string $display_name): string
    {
        $name = self::normalize_contact_name($display_name);
        if ($name !== null) {
            return self::apply_nombre_placeholder(self::get_welcome_message_with_name(), $name);
        }

        return self::get_welcome_message_without_name();
    }

    /**
     * Reemplaza `{nombre}` en la plantilla por el PRIMER nombre del contacto.
     *
     * Recibe el nombre completo (el del perfil de WhatsApp, que es lo que se guarda en
     * `contact_name` y NO cambia) y mete en el saludo sólo la primera palabra: "Juan Pérez" →
     * "¡Hola Juan!". Decisión de Lucas (8/9 y 11/9/2026): al lead se lo trata por su primer
     * nombre, nunca por nombre y apellido. Se resuelve ACÁ, y no en cada llamador, porque este es
     * el único punto por el que pasan las tres inyecciones del onboarding —el mensaje automático
     * inmediato, la presentación de Martín y su variante A/B
     * (`LeadWhatsappOnboardingService::resolve_welcome_message_body()`)— y una regla repartida en
     * tres lugares termina difiriendo en alguno.
     *
     * Si la primera palabra quedara vacía (no debería: los llamadores ya normalizan) cae al nombre
     * tal como vino, para no dejar un "¡Hola !" en el mensaje.
     *
     * @param string $template Plantilla con el placeholder `{nombre}`.
     * @param string $name     Nombre completo, ya normalizado (no vacío).
     *
     * @return string
     */
    public static function apply_nombre_placeholder(string $template, string $name): string
    {
        $primer_nombre = (string) Lead::primer_nombre_de($name);
        if ($primer_nombre === '') {
            $primer_nombre = $name;
        }

        return str_replace(self::PLACEHOLDER_NOMBRE, $primer_nombre, $template);
    }

    /**
     * Fragmento histórico del mensaje automático (compatibilidad con registros antiguos).
     *
     * @return string
     */
    public static function legacy_auto_sent_marker(): string
    {
        return 'Ya te atendemos, dame un momento.';
    }

    /**
     * Fragmento histórico del mensaje de bienvenida (compatibilidad con registros antiguos).
     *
     * @return string
     */
    public static function legacy_welcome_sent_marker(): string
    {
        return 'Soy Martín, del equipo de ComercioCity.';
    }

    /**
     * @param mixed $raw
     *
     * @return string|null
     */
    private static function normalize_contact_name($raw): ?string
    {
        if ($raw === null) {
            return null;
        }

        $trimmed = trim((string) $raw);

        return $trimmed === '' ? null : $trimmed;
    }
}
