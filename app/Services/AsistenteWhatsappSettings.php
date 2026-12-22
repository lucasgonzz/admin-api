<?php

namespace App\Services;

use App\Models\AdminSetting;

/**
 * Los interruptores globales del canal del asistente por WhatsApp.
 *
 * Son seis y cada uno tapa un agujero distinto:
 *
 *   1. **Los tickets de soporte, desconectados.** Lucas lo dictó el 16/9/2026: *"actualmente los
 *      clientes se comunican a otro número por soporte, así que simplemente dejá desconectada la
 *      parte de tickets de soporte; en el futuro, cuando consiga otro número, se pondrá en
 *      marcha"*. 🔴 Es un INTERRUPTOR y no un borrado: `SupportTicket`, `SupportMessage`,
 *      `SupportAiSuggestionService`, la bandeja del admin-spa y el espejo hacia el ERP del cliente
 *      quedan enteros y funcionando. El día que aparezca el otro número, esto se vuelve a prender
 *      escribiendo una fila.
 *   2. **Qué se le contesta a quien escribe igual**, con los tickets apagados. Vacío por defecto,
 *      o sea silencio: contestar algo automático a un cliente que escribió por soporte es peor que
 *      no contestar, porque lo deja pensando que alguien lo leyó.
 *   3. **Con qué plantilla salen los informes de la mañana.** A las 8:30 la ventana de 24 hs de
 *      Meta está cerrada para casi todos los dueños, así que sin plantilla aprobada esa parte no
 *      sale. No hay default posible: una plantilla inventada la rechaza Meta.
 *   4. **Con qué plantilla se avisa que le actualizamos el sistema.** Mismo problema que el punto
 *      3 y por el mismo motivo: un upgrade se cierra a cualquier hora y la ventana de 24 hs casi
 *      nunca está abierta. 🔴 Mientras esa fila no exista, el WhatsApp del aviso NO SE MANDA y
 *      queda pendiente — **el mail sale igual**. Un `send_template` con una plantilla que no está
 *      creada en Meta lo rechaza Meta, así que inventarle un default sería garantizar el rechazo.
 *
 *   5. **Qué se le contesta a quien escribe al número del ASISTENTE sin ser dueño** (misión
 *      whatsapp-dos-numeros, 13/10/2026). Ese número no abre tickets, no crea leads y no entra a
 *      implementación: el único camino que le queda a un remitente ajeno es este texto, y por eso
 *      es el único de los seis con un default que NO es el silencio (ver
 *      `texto_para_remitente_ajeno()`).
 *   6. **Con qué plantilla salen los recordatorios de la Agenda** (misión recordatorios-whatsapp,
 *      16/10/2026): «recordame el viernes a las 10 que…». Mismo problema que los puntos 3 y 4, y
 *      peor: el recordatorio sale justamente cuando el dueño NO está hablando con el asistente, así
 *      que la ventana de 24 hs está cerrada casi siempre. 🔴 Mientras esta fila no exista (y su fila
 *      activa en `client_templates`), fuera de ventana el recordatorio NO SALE, y además el admin se
 *      lo anuncia así al `empresa-api` (`plantilla=0`) para que el asistente no le prometa al dueño
 *      un aviso que no va a llegar.
 *
 * Ninguna de las seis tiene migración ni seeder, por el mismo motivo que `SupportAiSettings`: la
 * fila se materializa cuando alguien la escribe, y hasta entonces manda el default de acá.
 * Sembrarlas sería un segundo lugar donde vive el default, y los dos se desincronizan sin aviso.
 */
class AsistenteWhatsappSettings
{
    /** Clave: los mensajes de clientes por WhatsApp abren ticket de soporte. */
    public const KEY_TICKETS_ENABLED = 'support_whatsapp_tickets_enabled';

    /** Clave: texto que se le manda a quien escribe con los tickets desconectados. */
    public const KEY_DESCONECTADO_TEXTO = 'support_whatsapp_desconectado_texto';

    /**
     * Clave: texto que recibe quien le escribe al número del ASISTENTE sin ser dueño de un
     * sistema con el canal prendido (misión whatsapp-dos-numeros, 13/10/2026).
     */
    public const KEY_ASISTENTE_TEXTO_AJENO = 'asistente_whatsapp_texto_remitente_ajeno';

    /**
     * Texto por defecto para ese remitente ajeno.
     *
     * 🔴 **Acá el default NO es el silencio**, al revés que el del canal de soporte
     * desconectado, y la diferencia es el escenario: ahí quien escribe es un cliente nuestro que
     * espera que lo lea una persona, y un robot genérico es peor que nada. Al número del asistente,
     * en cambio, escribe alguien que cayó en el lugar equivocado —un empleado del dueño, un lead,
     * un número desconocido— y el mensaje útil es decirle a dónde tiene que escribir. Sin esto,
     * cualquiera de ellos queda esperando una respuesta que no existe: en el número del asistente
     * no se abre ticket, no se crea lead y no entra nadie a implementación.
     */
    private const DEFAULT_ASISTENTE_TEXTO_AJENO = 'Este número es el asistente de ComercioCity y atiende solo a los '
        . 'dueños que lo tienen activado. Para consultas escribinos al +54 9 3444 54-4199';

    /**
     * Clave: texto con el que se le avisa a un dueño, cuando escribe al número de leads y clientes, cuál
     * es el número de su asistente (misión asistente-segundo-numero, 15/10/2026).
     */
    public const KEY_ASISTENTE_TEXTO_AVISO_NUMERO = 'asistente_whatsapp_texto_aviso_numero';

    /**
     * Texto por defecto del aviso del número. Lleva dos marcas que `texto_aviso_del_numero()` reemplaza:
     * `{numero}` (el número como se lee, p. ej. «+1 201-586-6682») y `{link}` (el enlace `wa.me`, que abre
     * el chat directo con un toque). Sin saludo: el dueño acaba de escribir y está en medio de una
     * conversación, no recibiendo un mensaje frío.
     */
    private const DEFAULT_ASISTENTE_TEXTO_AVISO_NUMERO = 'Tu asistente ahora tiene su propio número de WhatsApp: '
        . '{numero}. Escribile ahí y te contesta con la información de tu negocio: {link}'
        . "

Este número queda para hablar con el equipo de ComercioCity.";

    /** Clave: nombre de la plantilla de Meta con la que salen los informes de la mañana. */
    public const KEY_INFORME_TEMPLATE_NAME = 'asistente_informe_template_name';

    /** Clave: idioma con el que esa plantilla quedó aprobada en Meta. */
    public const KEY_INFORME_TEMPLATE_LANGUAGE = 'asistente_informe_template_language';

    /** Idioma por defecto de la plantilla, el mismo que usan las de cliente. */
    private const DEFAULT_INFORME_TEMPLATE_LANGUAGE = 'es_AR';

    /** Clave: nombre de la plantilla de Meta con la que se avisa que actualizamos el sistema. */
    public const KEY_ACTUALIZACION_TEMPLATE_NAME = 'asistente_actualizacion_template_name';

    /** Clave: idioma con el que esa plantilla quedó aprobada en Meta. */
    public const KEY_ACTUALIZACION_TEMPLATE_LANGUAGE = 'asistente_actualizacion_template_language';

    /** Idioma por defecto de la plantilla del aviso de actualización. */
    private const DEFAULT_ACTUALIZACION_TEMPLATE_LANGUAGE = 'es_AR';

    /**
     * Plantilla aprobada para avisar fuera de la ventana de 24 hs que se actualizó la TIENDA. Mientras la fila no
     * exista no se manda el WhatsApp (el mail sale igual): no se cae a la del sistema, que dice "sistema".
     */
    public const KEY_ACTUALIZACION_TIENDA_TEMPLATE_NAME = 'asistente_actualizacion_tienda_template_name';

    /** Idioma de la plantilla anterior (default `es_AR`). */
    public const KEY_ACTUALIZACION_TIENDA_TEMPLATE_LANGUAGE = 'asistente_actualizacion_tienda_template_language';

    /** Plantillas aprobadas con dos variables: nombre del negocio y detalle de los pedidos instalados. */
    public const KEY_ACTUALIZACION_PEDIDO_SISTEMA_TEMPLATE_NAME = 'asistente_actualizacion_pedido_sistema_template_name';
    public const KEY_ACTUALIZACION_PEDIDO_TIENDA_TEMPLATE_NAME = 'asistente_actualizacion_pedido_tienda_template_name';

    /** Idioma con el que quedaron aprobadas las plantillas de aviso personalizado. */
    public const KEY_ACTUALIZACION_PEDIDO_SISTEMA_TEMPLATE_LANGUAGE = 'asistente_actualizacion_pedido_sistema_template_language';
    public const KEY_ACTUALIZACION_PEDIDO_TIENDA_TEMPLATE_LANGUAGE = 'asistente_actualizacion_pedido_tienda_template_language';

    /** Clave: nombre de la plantilla de Meta con la que salen los recordatorios de la Agenda. */
    public const KEY_RECORDATORIO_TEMPLATE_NAME = 'asistente_recordatorio_template_name';

    /** Clave: idioma con el que esa plantilla quedó aprobada en Meta. */
    public const KEY_RECORDATORIO_TEMPLATE_LANGUAGE = 'asistente_recordatorio_template_language';

    /** Idioma por defecto de la plantilla de los recordatorios. */
    private const DEFAULT_RECORDATORIO_TEMPLATE_LANGUAGE = 'es_AR';

    /** Clave: nombre de la plantilla de Meta propia de las tareas programadas del asistente. */
    public const KEY_TAREA_TEMPLATE_NAME = 'asistente_tarea_template_name';

    /** Clave: idioma con el que esa plantilla quedó aprobada en Meta. */
    public const KEY_TAREA_TEMPLATE_LANGUAGE = 'asistente_tarea_template_language';

    /** Idioma por defecto de la plantilla de las tareas del asistente. */
    private const DEFAULT_TAREA_TEMPLATE_LANGUAGE = 'es_AR';

    /** Clave: nombre de la plantilla de Meta propia del aviso de pedido nuevo de la tienda. */
    public const KEY_PEDIDO_TEMPLATE_NAME = 'asistente_pedido_template_name';

    /** Clave: idioma con el que esa plantilla quedó aprobada en Meta. */
    public const KEY_PEDIDO_TEMPLATE_LANGUAGE = 'asistente_pedido_template_language';

    /** Idioma por defecto de la plantilla de pedidos. */
    private const DEFAULT_PEDIDO_TEMPLATE_LANGUAGE = 'es_AR';

    /**
     * Indica si un mensaje de cliente por WhatsApp todavía abre un ticket de soporte.
     *
     * 🔴 El default es APAGADO, al revés del reflejo habitual de "la fila que falta no cambia
     * nada". Es la decisión de esta misión: el canal de soporte por este número se desconecta, y
     * si dependiera de que alguien se acuerde de escribir la fila, no se desconectaría nunca.
     * Prenderlo es explícito: la fila tiene que decir que sí.
     *
     * Se listan los valores que PRENDEN y todo lo demás deja el canal apagado, que es el lado
     * seguro: con esto prendido por error, un dueño que le habla a su asistente abre además un
     * ticket que nadie va a contestar.
     *
     * @return bool
     */
    public static function tickets_habilitados(): bool
    {
        $raw = AdminSetting::get(self::KEY_TICKETS_ENABLED, null);

        $normalizado = $raw === null ? '' : strtolower(trim((string) $raw));

        return in_array($normalizado, ['1', 'true', 'on', 'si', 'sí', 'yes'], true);
    }

    /**
     * Texto que se le manda a quien escribe por soporte con el canal desconectado.
     *
     * Vacío (el default) significa NO CONTESTAR NADA. Es a propósito: el mensaje queda registrado
     * en el log del webhook, pero del otro lado no aparece ningún robot diciendo algo genérico.
     *
     * @return string Cadena vacía si nadie cargó un texto.
     */
    public static function texto_de_soporte_desconectado(): string
    {
        return trim((string) AdminSetting::get(self::KEY_DESCONECTADO_TEXTO, ''));
    }

    /**
     * Texto que se le contesta a quien le escribe al número del asistente sin corresponderle.
     *
     * La fila vacía cae al default igual que la fila ausente: un texto en blanco en esta clave es
     * una escritura a medias, no la decisión de no contestar nada. Quien quiera el silencio para
     * este caso tiene que decirlo en el código, no dejando una fila vacía.
     *
     * @return string
     */
    public static function texto_para_remitente_ajeno(): string
    {
        $texto = trim((string) AdminSetting::get(self::KEY_ASISTENTE_TEXTO_AJENO, ''));

        return $texto !== '' ? $texto : self::DEFAULT_ASISTENTE_TEXTO_AJENO;
    }

    /**
     * Texto del aviso que recibe un dueño cuando le escribe al asistente por el número equivocado.
     *
     * @param string $numero Número del asistente como se lee (el `display_phone` de su fila).
     * @param string $link   Enlace `https://wa.me/<dígitos>` que abre el chat con ese número.
     *
     * @return string
     */
    public static function texto_aviso_del_numero(string $numero, string $link): string
    {
        $texto = trim((string) AdminSetting::get(self::KEY_ASISTENTE_TEXTO_AVISO_NUMERO, ''));
        if ($texto === '') {
            $texto = self::DEFAULT_ASISTENTE_TEXTO_AVISO_NUMERO;
        }

        return str_replace(['{numero}', '{link}'], [$numero, $link], $texto);
    }

    /**
     * Nombre de la plantilla de Meta con la que salen los informes de la mañana.
     *
     * @return string Cadena vacía si no hay ninguna configurada.
     */
    public static function plantilla_de_informes(): string
    {
        return trim((string) AdminSetting::get(self::KEY_INFORME_TEMPLATE_NAME, ''));
    }

    /**
     * Idioma con el que esa plantilla quedó aprobada en Meta.
     *
     * @return string
     */
    public static function idioma_de_la_plantilla_de_informes(): string
    {
        $idioma = trim((string) AdminSetting::get(self::KEY_INFORME_TEMPLATE_LANGUAGE, ''));

        return $idioma !== '' ? $idioma : self::DEFAULT_INFORME_TEMPLATE_LANGUAGE;
    }

    /**
     * Nombre de la plantilla de Meta con la que se avisa que le actualizamos el sistema al dueño.
     *
     * 🔴 Cadena vacía significa NO MANDAR NADA, no "mandá algo genérico". La plantilla
     * (`cc_sistema_actualizado`) se crea a mano en Meta y hasta que exista, el WhatsApp del aviso
     * queda pendiente: el mail, que es el que lleva el contenido, sale igual.
     *
     * @return string Cadena vacía si no hay ninguna configurada.
     */
    public static function plantilla_de_actualizaciones(): string
    {
        return trim((string) AdminSetting::get(self::KEY_ACTUALIZACION_TEMPLATE_NAME, ''));
    }

    /**
     * Idioma con el que esa plantilla quedó aprobada en Meta.
     *
     * @return string
     */
    public static function idioma_de_la_plantilla_de_actualizaciones(): string
    {
        $idioma = trim((string) AdminSetting::get(self::KEY_ACTUALIZACION_TEMPLATE_LANGUAGE, ''));

        return $idioma !== '' ? $idioma : self::DEFAULT_ACTUALIZACION_TEMPLATE_LANGUAGE;
    }

    /**
     * Nombre de la plantilla del aviso de tienda; vacío = no hay.
     *
     * @return string
     */
    public static function plantilla_de_actualizaciones_de_tienda(): string
    {
        return trim((string) AdminSetting::get(self::KEY_ACTUALIZACION_TIENDA_TEMPLATE_NAME, ''));
    }

    /**
     * Idioma de la plantilla del aviso de tienda.
     *
     * @return string
     */
    public static function idioma_de_la_plantilla_de_actualizaciones_de_tienda(): string
    {
        $idioma = trim((string) AdminSetting::get(self::KEY_ACTUALIZACION_TIENDA_TEMPLATE_LANGUAGE, ''));

        return $idioma !== '' ? $idioma : self::DEFAULT_ACTUALIZACION_TEMPLATE_LANGUAGE;
    }

    /**
     * Configuración para contar el detalle de lo pedido en la misma plantilla que anuncia el mail.
     * La clave de nombre se devuelve para que el aviso pendiente identifique qué hay que configurar.
     *
     * @param bool $tienda Indica el destino actualizado.
     * @return array{key: string, name: string, language: string}
     */
    public static function plantilla_de_pedido_actualizado(bool $tienda): array
    {
        $name_key = $tienda ? self::KEY_ACTUALIZACION_PEDIDO_TIENDA_TEMPLATE_NAME : self::KEY_ACTUALIZACION_PEDIDO_SISTEMA_TEMPLATE_NAME;
        $language_key = $tienda ? self::KEY_ACTUALIZACION_PEDIDO_TIENDA_TEMPLATE_LANGUAGE : self::KEY_ACTUALIZACION_PEDIDO_SISTEMA_TEMPLATE_LANGUAGE;
        $language = trim((string) AdminSetting::get($language_key, ''));

        return [
            'key' => $name_key,
            'name' => trim((string) AdminSetting::get($name_key, '')),
            'language' => $language !== '' ? $language : self::DEFAULT_ACTUALIZACION_TEMPLATE_LANGUAGE,
        ];
    }

    /**
     * Nombre de la plantilla de Meta con la que salen los recordatorios de la Agenda fuera de ventana.
     *
     * 🔴 Cadena vacía significa NO MANDAR NADA fuera de ventana, no "mandá algo genérico". La
     * plantilla (`cc_recordatorio_asistente`, UTILITY, una sola variable) se crea en Meta y se carga
     * acá a mano cuando queda aprobada; hasta entonces el recordatorio sale solo con la ventana
     * abierta.
     *
     * @return string Cadena vacía si no hay ninguna configurada.
     */
    public static function plantilla_de_recordatorios(): string
    {
        return trim((string) AdminSetting::get(self::KEY_RECORDATORIO_TEMPLATE_NAME, ''));
    }

    /**
     * Idioma con el que esa plantilla quedó aprobada en Meta.
     *
     * @return string
     */
    public static function idioma_de_la_plantilla_de_recordatorios(): string
    {
        $idioma = trim((string) AdminSetting::get(self::KEY_RECORDATORIO_TEMPLATE_LANGUAGE, ''));

        return $idioma !== '' ? $idioma : self::DEFAULT_RECORDATORIO_TEMPLATE_LANGUAGE;
    }

    /**
     * Nombre de la plantilla de Meta propia de las tareas programadas del asistente, para la ventana cerrada.
     *
     * 🔴 Es OPCIONAL y no tiene valor por defecto: cadena vacía significa «no hay plantilla de tareas» y
     * las tareas salen por la plantilla de recordatorios, exactamente como antes de existir esta clave.
     *
     * @return string Cadena vacía si no hay ninguna configurada.
     */
    public static function plantilla_de_tareas(): string
    {
        return trim((string) AdminSetting::get(self::KEY_TAREA_TEMPLATE_NAME, ''));
    }

    /**
     * Idioma con el que la plantilla de tareas quedó aprobada en Meta.
     *
     * @return string `es_AR` si no hay uno cargado.
     */
    public static function idioma_de_la_plantilla_de_tareas(): string
    {
        $idioma = trim((string) AdminSetting::get(self::KEY_TAREA_TEMPLATE_LANGUAGE, ''));

        return $idioma !== '' ? $idioma : self::DEFAULT_TAREA_TEMPLATE_LANGUAGE;
    }

    /**
     * Nombre de la plantilla de Meta propia del aviso de pedido nuevo, para la ventana cerrada.
     *
     * 🔴 Cadena vacía significa «no hay plantilla de pedidos» y el aviso sale por la de tareas. La
     * escribe `asistente:plantilla-de-pedidos --activar` cuando Meta la aprueba; dejarla vacía a mano
     * es el apagado.
     *
     * @return string Cadena vacía si no hay ninguna configurada.
     */
    public static function plantilla_de_pedidos(): string
    {
        return trim((string) AdminSetting::get(self::KEY_PEDIDO_TEMPLATE_NAME, ''));
    }

    /**
     * Idioma con el que la plantilla de pedidos quedó aprobada en Meta.
     *
     * @return string `es_AR` si no hay uno cargado.
     */
    public static function idioma_de_la_plantilla_de_pedidos(): string
    {
        $idioma = trim((string) AdminSetting::get(self::KEY_PEDIDO_TEMPLATE_LANGUAGE, ''));

        return $idioma !== '' ? $idioma : self::DEFAULT_PEDIDO_TEMPLATE_LANGUAGE;
    }
}
