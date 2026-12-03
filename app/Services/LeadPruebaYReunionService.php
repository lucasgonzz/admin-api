<?php

namespace App\Services;

use App\Models\AdminSetting;
use App\Models\Lead;
use App\Services\Prueba\PruebaSettings;

/**
 * El modo «prueba y reunión» (PyR) del embudo de leads (misión embudo-prueba-y-reunion-lucas, PLAN §2).
 *
 * Lucas (3/12/2026) volvió a las bases: apuntar a los clientes ideales (distribuidoras, ferreterías y supermercados), sacar las llamadas de Juan
 * y que el agente de leads (Martín) haga tres cosas: (1) recibir al lead con cuatro mensajes cortos y, si no contesta en 30 minutos, mostrarle la
 * página; (2) cualificarlo y ofrecerle la prueba gratis de 7 días; (3) si le gusta, coordinar una reunión con Lucas, el dueño.
 *
 * Este servicio concentra lo propio del modo para no engordar `LeadFlujoEntradaService` ni `LeadAiService`:
 *  - el interruptor ({@see activo()}), apagado por defecto: con el modo apagado el comportamiento es EXACTAMENTE el de antes;
 *  - los cuatro mensajes de la bienvenida ({@see PUNTOS}) con sus textos por defecto y sus claves de `admin_settings`;
 *  - el bloque que lee Martín ({@see bloque_para_el_agente()}) y las guardas sobre su paquete ({@see aplicar_las_guardas()}).
 *
 * El modo REEMPLAZA a la «charla antes de la demo»: `LeadFlujoEntradaService::charla_activa()` da false mientras éste esté prendido, así todas las
 * guardas y bloques de la charla se apagan solos. Es todo estático y sin estado, como {@see LeadFlujoEntradaService}.
 */
class LeadPruebaYReunionService
{
    /** Clave del interruptor del modo: '1' prende; '0' (default) deja todo como antes. */
    public const KEY_ACTIVO = 'lead_whatsapp_prueba_y_reunion_activa';

    /** Clave con la fecha (ISO 8601) en que se prendió el modo por primera vez: sólo los leads creados desde entonces reciben la bienvenida nueva. */
    public const KEY_ACTIVADO_EN = 'lead_prueba_y_reunion_activado_en';

    /** `system_message_kind` de la segunda burbuja (qué es ComercioCity). */
    public const KIND_QUE_ES = 'whatsapp_pyr_que_es';

    /** `system_message_kind` de la tercera burbuja (para qué rubros). */
    public const KIND_RUBROS = 'whatsapp_pyr_rubros';

    /** `system_message_kind` de la cuarta burbuja (la migración). */
    public const KIND_MIGRACION = 'whatsapp_pyr_migracion';

    /**
     * Los cuatro puntos de la bienvenida, en el orden en que salen (todos del paso 1). Misma forma que `LeadFlujoEntradaService::PUNTOS`.
     * `pyr_1` usa el kind de la bienvenida de siempre (`whatsapp_welcome`): así no se tocan `has_welcome_been_sent` ni el `contactado`
     * determinístico del webhook.
     */
    public const PUNTOS = [
        'pyr_1' => ['paso' => 1, 'clave' => 'pyr_llegada_1', 'kind' => LeadWhatsappOnboardingService::KIND_WELCOME],
        'pyr_2' => ['paso' => 1, 'clave' => 'pyr_llegada_2', 'kind' => self::KIND_QUE_ES],
        'pyr_3' => ['paso' => 1, 'clave' => 'pyr_llegada_3', 'kind' => self::KIND_RUBROS],
        'pyr_4' => ['paso' => 1, 'clave' => 'pyr_llegada_4', 'kind' => self::KIND_MIGRACION],
    ];

    /** Clave opcional que pisa el texto de la bienvenida 1 (saludo). */
    public const KEY_LLEGADA_1 = 'lead_whatsapp_pyr_llegada_1';

    /** Clave opcional que pisa el texto de la bienvenida 2 (qué es ComercioCity). */
    public const KEY_LLEGADA_2 = 'lead_whatsapp_pyr_llegada_2';

    /** Clave opcional que pisa el texto de la bienvenida 3 (para quién). */
    public const KEY_LLEGADA_3 = 'lead_whatsapp_pyr_llegada_3';

    /** Clave opcional que pisa el texto de la bienvenida 4 (la migración). */
    public const KEY_LLEGADA_4 = 'lead_whatsapp_pyr_llegada_4';

    /** Texto por defecto de la bienvenida 1 (Lucas, 3/12/2026, ortografía corregida). */
    public const DEFAULT_LLEGADA_1 = 'Hola, ¿cómo estás? Habla Martín.';

    /** Texto por defecto de la bienvenida 2. */
    public const DEFAULT_LLEGADA_2 = 'ComercioCity es una plataforma para ordenar y automatizar tu negocio, con sistema de gestión, tienda online y automatizaciones con IA (agentes).';

    /** Texto por defecto de la bienvenida 3. */
    public const DEFAULT_LLEGADA_3 = 'Trabajamos con distribuidoras, ferreterías y supermercados.';

    /** Texto por defecto de la bienvenida 4. */
    public const DEFAULT_LLEGADA_4 = 'Nos encargamos de ofrecerte una solución a tu medida y de migrar toda tu información para entregarte el sistema andando desde el día 1.';

    /** Texto por defecto del quinto mensaje (a los 30 minutos sin respuesta): la página. Clave: `lead_embudo_paso_pyr_nuevo_30m`. */
    public const DEFAULT_PAGINA = 'Te comparto nuestra página comerciocity.com, donde vas a poder ver casos de éxito de nuestros clientes y más acerca de nuestro servicio.';

    /** Estados del lead que reciben el bloque principal «PRUEBA Y REUNIÓN» (todavía sin prueba). */
    public const ESTADOS_DEL_BLOQUE = ['nuevo', 'contactado', 'calificado', 'en_pausa'];

    // ------------------------------------------------------------------------------------------
    // Interruptor
    // ------------------------------------------------------------------------------------------

    /**
     * ¿El modo «prueba y reunión» está prendido? Default no.
     *
     * @return bool
     */
    public static function activo(): bool
    {
        return (string) AdminSetting::get(self::KEY_ACTIVO, '0') === '1';
    }

    /**
     * Desde cuándo rige la bienvenida nueva: el sello `lead_prueba_y_reunion_activado_en` (lo escribe el comando de despliegue la primera vez
     * que prende el modo).
     *
     * @return \Carbon\Carbon|null null si el sello falta o no se entiende (en ese caso no hay corte por fecha).
     */
    public static function activado_en(): ?\Carbon\Carbon
    {
        $sello = trim((string) AdminSetting::get(self::KEY_ACTIVADO_EN, ''));
        if ($sello === '') {
            return null;
        }

        try {
            return \Carbon\Carbon::parse($sello);
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * ¿Le corresponde a este lead la bienvenida de cuatro mensajes (los puntos `pyr_*`)? Sí si el modo está prendido, el lead NO es externo
     * (referido, WhatsApp personal, llamada, otro) y fue creado en o después de {@see activado_en()}. Los que ya estaban en curso al prender el
     * modo siguen con lo que tenían.
     *
     * @param Lead $lead
     *
     * @return bool
     */
    public static function aplica_a_lead(Lead $lead): bool
    {
        if (! self::activo() || LeadOrigenService::es_externo($lead)) {
            return false;
        }

        $desde = self::activado_en();

        return $desde === null || ($lead->created_at !== null && \Carbon\Carbon::parse($lead->created_at)->greaterThanOrEqualTo($desde));
    }

    // ------------------------------------------------------------------------------------------
    // Bienvenida de cuatro mensajes
    // ------------------------------------------------------------------------------------------

    /**
     * El texto literal de un punto de la bienvenida: el pisado en `admin_settings` o el de por defecto.
     *
     * @param string $punto Clave de {@see PUNTOS}.
     *
     * @return string '' si el punto no existe.
     */
    public static function texto_del_punto(string $punto): string
    {
        $por_punto = [
            'pyr_1' => [self::KEY_LLEGADA_1, self::DEFAULT_LLEGADA_1],
            'pyr_2' => [self::KEY_LLEGADA_2, self::DEFAULT_LLEGADA_2],
            'pyr_3' => [self::KEY_LLEGADA_3, self::DEFAULT_LLEGADA_3],
            'pyr_4' => [self::KEY_LLEGADA_4, self::DEFAULT_LLEGADA_4],
        ];

        if (! isset($por_punto[$punto])) {
            return '';
        }

        $guardado = trim((string) AdminSetting::get($por_punto[$punto][0], ''));

        return $guardado !== '' ? $guardado : $por_punto[$punto][1];
    }

    /**
     * El texto por defecto del quinto mensaje (la página) o el pisado en `admin_settings` (`lead_embudo_paso_pyr_nuevo_30m`).
     *
     * @param string $clave_del_paso Clave de `admin_settings` del paso.
     * @param string $por_defecto    Texto por defecto.
     *
     * @return string
     */
    public static function texto_guardado_o_por_defecto(string $clave_del_paso, string $por_defecto): string
    {
        $guardado = trim((string) AdminSetting::get($clave_del_paso, ''));

        return $guardado !== '' ? $guardado : $por_defecto;
    }

    /**
     * ¿El texto cubre el punto de la bienvenida (el ancla)? Anclas flojas a propósito (como las del flujo de hoy): evitan repetir un mensaje que la IA
     * ya dijo.
     *
     *  - `pyr_1`: nombra a Martín;
     *  - `pyr_2`: nombra ComercioCity y dice «plataforma»;
     *  - `pyr_3`: nombra «distribuidoras»;
     *  - `pyr_4`: habla de «migrar».
     *
     * @param string $punto Clave de {@see PUNTOS}.
     * @param string $texto Texto a revisar.
     *
     * @return bool
     */
    public static function cumple_el_ancla(string $punto, string $texto): bool
    {
        $normalizado = LeadOrigenService::normalizar($texto);

        switch ($punto) {
            case 'pyr_1':
                return strpos($normalizado, 'martin') !== false;
            case 'pyr_2':
                return strpos($normalizado, 'comerciocity') !== false && strpos($normalizado, 'plataforma') !== false;
            case 'pyr_3':
                return strpos($normalizado, 'distribuidoras') !== false;
            case 'pyr_4':
                return strpos($normalizado, 'migrar') !== false;
            default:
                return false;
        }
    }

    /**
     * ¿La IA todavía tiene que contestar el primer mensaje (con pregunta) de este lead, aunque las cuatro burbujas automáticas ya salieron?
     *
     * Las burbujas son mensajes del sistema con id de WhatsApp y por eso `has_unanswered_lead_messages()` ya no ve el primer mensaje como
     * pendiente. Este chequeo lo cubre SÓLO con el modo prendido y SÓLO si: el lead tiene un único mensaje, ese mensaje pregunta, ya salieron los
     * cuatro (`ia_contesta_el_primer_mensaje`) y todavía no hay una respuesta del agente (un mensaje del sistema, enviado o sugerido, que no sea de
     * los kinds automáticos). Así no se duplica la respuesta si la IA ya contestó.
     *
     * @param Lead $lead
     *
     * @return bool
     */
    public static function la_ia_debe_contestar_el_primer_mensaje(Lead $lead): bool
    {
        if (! self::activo()) {
            return false;
        }

        $mensajes_del_lead = \App\Models\LeadMessage::query()->where('lead_id', (int) $lead->id)->where('sender', 'lead')->where('is_status_event', false)->count();
        if ($mensajes_del_lead !== 1 || ! LeadFlujoEntradaService::ia_contesta_el_primer_mensaje((int) $lead->id)) {
            return false;
        }

        $ya_contesto = \App\Models\LeadMessage::query()
            ->where('lead_id', (int) $lead->id)
            ->where('sender', 'sistema')
            ->where('is_status_event', false)
            ->whereIn('status', ['enviado', 'sugerido'])
            ->where(function ($query) {
                $query->whereNull('system_message_kind')->orWhereNotIn('system_message_kind', LeadFlujoEntradaService::kinds_automaticos());
            })
            ->exists();

        return ! $ya_contesto;
    }

    // ------------------------------------------------------------------------------------------
    // Bloque para el agente
    // ------------------------------------------------------------------------------------------

    /**
     * El bloque que Martín lee en cada turno de un lead del flujo cuando el modo está prendido. Reemplaza al de la charla y al de las dos formas y el
     * link:
     *  - lead sin prueba en `nuevo`, `contactado`, `calificado` o `en_pausa`: «PRUEBA Y REUNIÓN» (cualificar → prueba → reunión);
     *  - lead en `link_enviado`: su variante (ayudarlo a crear la prueba con el mismo link y, si le gustó, la reunión);
     *  - lead que ya tiene su prueba: el texto de «ya creó su prueba» más la sección de la reunión;
     *  - cualquier otro estado: '' (rige lo de siempre).
     *
     * @param Lead $lead
     *
     * @return string '' si no corresponde.
     */
    public static function bloque_para_el_agente(Lead $lead): string
    {
        $estado = (string) $lead->status;

        /* Lead que ya tiene su prueba (borde: el webhook lo suele mandar a Soporte, pero si escribe por esta línea): su texto de siempre y la reunión. */
        if (LeadOfertaDePruebaService::tiene_prueba($lead)) {
            return LeadOfertaDePruebaService::bloque_para_el_agente($lead) . ReunionConLucasService::bloque_para_el_agente(true);
        }

        if ($estado === 'link_enviado') {
            return self::bloque_con_el_link_enviado();
        }

        if (! in_array($estado, self::ESTADOS_DEL_BLOQUE, true)) {
            return '';
        }

        return self::bloque_principal($estado);
    }

    /**
     * El bloque principal «PRUEBA Y REUNIÓN» de un lead que todavía no tiene prueba.
     *
     * @param string $estado Estado del lead.
     *
     * @return string
     */
    private static function bloque_principal(string $estado): string
    {
        $hay_lugar = LeadFlujoEntradaService::hay_lugar_en_el_pool();
        $link      = LeadOfertaDePruebaService::link();
        $dias      = PruebaSettings::dias_default();

        $txt = "\n\nPRUEBA Y REUNIÓN (esto PISA lo que digan los bloques de arriba y los recursos sobre la propuesta de arranque, calificar, la demo y las\n"
            . "llamadas):\n"
            . "  - El camino de este lead es: cualificarlo → prueba gratis de " . $dias . " días → si le gusta la plataforma, una reunión con "
            . ReunionConLucasService::nombre() . ", el dueño de ComercioCity. No hay demo ni llamadas de nadie del equipo: no prometas ninguna llamada ni\n"
            . "    ofrezcas una demo.\n"
            . "  - Los cuatro mensajes de bienvenida (quién sos, qué es ComercioCity, para quién es y que migramos su información) salen solos: no los repitas\n"
            . "    ni te vuelvas a presentar. Si todavía no salieron, el sistema los agrega solo.\n"
            . "  - Nuestros clientes ideales son: distribuidoras y mayoristas; ferreterías (corralones, materiales de construcción, sanitarios, pinturerías,\n"
            . "    buloneras) y supermercados (autoservicios y almacenes grandes). Un lead es CUALIFICADO si su negocio es de esos rubros.\n"
            . "  - Cualificá con UNA pregunta por mensaje: el rubro (si todavía no lo dijo), algo de su negocio (cuántos negocios o personas, qué vende) y un\n"
            . "    dolor (qué es lo que más le cuesta hoy: stock, precios, caja, ventas, compras…). Guardalo con guardar_calificacion. Respondé primero lo que\n"
            . "    preguntó y cómo lo resuelve ComercioCity en una frase (citá el recurso \"posicionamiento\" en fuentes_kb si afirmás una función).\n";

        if ($hay_lugar) {
            $txt .= "  - Si es CUALIFICADO: ofrecele la prueba gratis de " . $dias . " días con su propio negocio, sin tarjeta, y pasale el link de la prueba textual, en un\n"
                . "    mensaje corto, con estado_sugerido: \"link_enviado\". Link (copiar textual, sin cambiarle nada): " . $link . "\n"
                . "  - Nunca preguntes si quiere el link («¿te paso el link?»): si corresponde, mandalo directamente.\n"
                . "  - Si NO es de esos rubros: atendelo con amabilidad, contestá lo que pregunte y dejale comerciocity.com. No lo empujes a la prueba ni le ofrezcas la\n"
                . "    reunión; si él pide probar, dale el link igual.\n"
                . "  - Si pide «cómo arranco», «quiero probar» o dice que le interesa: mandale el link de la prueba textual (estado_sugerido \"link_enviado\"), no\n"
                . "    comerciocity.com.\n";
        } else {
            $txt .= "  - Hoy NO hay lugar para crear pruebas nuevas: si quiere probar, NO le pases ningún link. Decile que una persona del equipo te escribe para darte\n"
                . "    el acceso, y devolvé requiere_intervencion_humana: true con el motivo. Si NO es de esos rubros: atendelo con amabilidad, contestá lo que\n"
                . "    pregunte y dejale comerciocity.com.\n";
        }

        $txt .= "  - Si pide hablar con alguien o que se lo muestren antes de probar: recomendale la prueba, que es la mejor forma de verlo con su propio negocio.\n"
            . "    Si es CUALIFICADO e insiste en hablar, proponele la reunión (sección de abajo).\n"
            . "  - Si PREGUNTA precios: contestá con PRECIOS VIGENTES (citá \"" . PreciosVigentesSettings::FUENTE_PARA_EL_GATE . "\" en fuentes_kb) siguiendo su guía.\n"
            . "  - NO le ofrezcas ayuda con la carga («te doy una mano para subirlo», «pasame tu Excel») ni le pidas la contraseña. Cargar SUS datos es la\n"
            . "    implementación, que hacemos nosotros: se explica en la reunión.\n"
            . "  - NO devuelvas estado_sugerido \"acepto_probar\", \"implementacion_pedida\", \"solicita_disponibilidad\" ni \"demo_agendada\", ni agendar_demo:\n"
            . "    en este modo no existen.\n";

        /* Los leads recién llegados todavía no probaron nada: sólo la salida corta hacia la reunión (sin consultar el calendario). */
        $txt .= ReunionConLucasService::bloque_para_el_agente($estado !== 'nuevo');

        return $txt;
    }

    /**
     * El bloque de un lead en `link_enviado`: ya tiene el link; se lo ayuda a crear la prueba con el mismo link y, si le gustó o quiere avanzar, la
     * reunión.
     *
     * @return string
     */
    private static function bloque_con_el_link_enviado(): string
    {
        $link = LeadOfertaDePruebaService::link();

        $txt = "\n\nPRUEBA Y REUNIÓN (este lead YA recibió el link de la prueba; esto PISA lo que digan los bloques de arriba y los recursos sobre la propuesta de\n"
            . "arranque, calificar, la demo y las llamadas):\n"
            . "  - Tu objetivo es que cree su prueba gratis. Si tiene dudas o no pudo crearla, ayudalo y pasale de nuevo el mismo link, copiado textual:\n"
            . "    " . $link . "\n"
            . "  - No hay demo ni llamadas de nadie del equipo: no prometas ninguna llamada ni ofrezcas una demo.\n"
            . "  - Si le gustó la plataforma, quiere avanzar o pregunta cómo sigue o cómo es la implementación: proponele la reunión (sección de abajo).\n"
            . "  - Si PREGUNTA precios: contestá con PRECIOS VIGENTES (citá \"" . PreciosVigentesSettings::FUENTE_PARA_EL_GATE . "\" en fuentes_kb) siguiendo su guía.\n"
            . "  - NO le ofrezcas ayuda con la carga ni le pidas la contraseña. La prueba se crea sólo desde el link: no la crees por WhatsApp.\n"
            . "  - NO devuelvas estado_sugerido \"acepto_probar\", \"implementacion_pedida\", \"solicita_disponibilidad\" ni \"demo_agendada\", ni agendar_demo.\n";

        return $txt . ReunionConLucasService::bloque_para_el_agente(true);
    }

    // ------------------------------------------------------------------------------------------
    // Guardas sobre el paquete del agente
    // ------------------------------------------------------------------------------------------

    /**
     * Las guardas del modo sobre el paquete del agente. Se llama desde `LeadFlujoEntradaService::completar_paquete()` con el modo prendido y el
     * lead en el flujo.
     *
     *  - `acepto_probar`, `implementacion_pedida`, `solicita_disponibilidad` y `demo_agendada`: no existen en este modo; el estado vuelve al actual con
     *    una nota (sin tarea para nadie). Un lead que YA está en `acepto_probar` (de la charla, esperando a Juan) no se toca.
     *  - `agendar_demo`, `cancelar_demo` y `solicita_disponibilidad: true` se descartan (no hay segunda llamada de horarios).
     *  - `reunion_lucas` se aplica ({@see ReunionConLucasService::aplicar()}) si el paquete no está derivado a una persona; si lo está, se descarta.
     *
     * @param Lead                 $lead
     * @param array<string, mixed> $parsed       Paquete del agente.
     * @param bool                 $derivado     true si el gate frenó el paquete o pide intervención humana.
     *
     * @return array<string, mixed> El paquete con las guardas aplicadas.
     */
    public static function aplicar_las_guardas(Lead $lead, array $parsed, bool $derivado): array
    {
        $actual   = (string) $lead->status;
        $sugerido = trim((string) ($parsed['estado_sugerido'] ?? ''));

        /* Un lead de la charla que ya espera a Juan queda como está (D5): no se le cambia el estado ni se le toca la tarea. */
        $estados_que_no_existen = ['acepto_probar', 'implementacion_pedida', 'solicita_disponibilidad', 'demo_agendada'];
        if ($actual !== 'acepto_probar' && $sugerido !== $actual && in_array($sugerido, $estados_que_no_existen, true)) {
            $parsed['estado_sugerido'] = $actual;
            $parsed = self::sumar_nota($parsed, 'Prueba y reunión: ' . $sugerido . ' no aplica (en este modo no hay demo ni llamadas de Juan); el lead sigue en "' . $actual . '".');
        }

        /* Cualquier forma de pedir o agendar la demo se descarta: no hay demo ni segunda llamada de horarios. */
        $pidio_la_demo = ! empty($parsed['solicita_disponibilidad']) || ! empty($parsed['agendar_demo']) || ! empty($parsed['cancelar_demo']);
        if ($pidio_la_demo) {
            unset($parsed['agendar_demo'], $parsed['cancelar_demo']);
            $parsed['solicita_disponibilidad'] = false;
            $parsed = self::sumar_nota($parsed, 'Prueba y reunión: se descartó el pedido de demo (en este modo no hay demo).');
        }

        /* La reunión con Lucas: sólo con un paquete que sale; uno derivado a una persona no crea evento ni tarea. */
        if (isset($parsed['reunion_lucas'])) {
            $parsed = $derivado
                ? array_diff_key($parsed, ['reunion_lucas' => true])
                : ReunionConLucasService::aplicar($lead, $parsed);
        }

        return $parsed;
    }

    /**
     * Suma una nota al `razonamiento` del paquete sin pisar lo que ya dice.
     *
     * @param array<string, mixed> $parsed Paquete del agente.
     * @param string               $nota   Nota a sumar.
     *
     * @return array<string, mixed>
     */
    private static function sumar_nota(array $parsed, string $nota): array
    {
        $parsed['razonamiento'] = trim((string) ($parsed['razonamiento'] ?? '')) === ''
            ? $nota
            : trim((string) $parsed['razonamiento']) . ' ' . $nota;

        return $parsed;
    }
}
