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
 * página; (2) cualificarlo; (3) avisarle al calificado que lo contactamos.
 *
 * RONDA 2 (mismo día, «calificados para Lucas»): Martín ya NO manda el link de la prueba ni propone ni agenda reuniones. Califica con tres criterios
 * (al menos 1 empleado, 1 problema claro, quiere resolverlo en 1 a 6 semanas; {@see LeadCalificadoService}); al calificado le avisa que lo vamos a
 * contactar lo antes posible para pasarle el acceso a la prueba (o a la demo) y su tarjeta entra sola a «Calificados» del pipeline de leads, donde
 * Lucas lo trabaja a mano (videollamada, prueba, demo). `ReunionConLucasService` queda apagado pero intacto.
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
     *  - lead sin prueba en `nuevo`, `contactado`, `calificado` o `en_pausa`: «PRUEBA Y REUNIÓN» (cualificar con los tres criterios);
     *  - ese mismo lead, si ya fue calificado (`ficha_vendedor.calificado_at`): la variante corta «no repitas el aviso»;
     *  - lead en `link_enviado` (recibió el link antes de la ronda 2): su variante «no se lo reenvíes»;
     *  - lead que ya tiene su prueba: el texto de «ya creó su prueba» (sin la reunión: la coordina Lucas);
     *  - cualquier otro estado: '' (rige lo de siempre).
     *
     * @param Lead $lead
     *
     * @return string '' si no corresponde.
     */
    public static function bloque_para_el_agente(Lead $lead): string
    {
        $estado = (string) $lead->status;

        /* Lead que ya tiene su prueba (borde: el webhook lo suele mandar a Soporte, pero si escribe por esta línea): su texto de siempre. */
        if (LeadOfertaDePruebaService::tiene_prueba($lead)) {
            return LeadOfertaDePruebaService::bloque_para_el_agente($lead);
        }

        $ficha = is_array($lead->ficha_vendedor) ? $lead->ficha_vendedor : [];
        if ($estado === 'link_enviado') {
            return self::bloque_con_el_link_enviado();
        }

        if (! in_array($estado, self::ESTADOS_DEL_BLOQUE, true)) {
            return '';
        }

        if (! empty($ficha['calificado_at'])) {
            return self::bloque_ya_calificado();
        }

        return self::bloque_principal();
    }

    /**
     * Los tres criterios de un lead calificado y cómo devolverlo en el paquete (lo comparten los tres bloques que califican).
     *
     * @return string
     */
    private static function texto_de_los_tres_criterios(): string
    {
        return "  - Un lead es CALIFICADO si cumple las TRES cosas: (1) su negocio tiene al menos 1 empleado (además del dueño; si dice «somos 2», vale),\n"
            . "    (2) tiene al menos 1 problema concreto que la plataforma resuelve (stock, facturación/ARCA, venta por internet, cuentas corrientes, precios,\n"
            . "    caja…) y (3) quiere resolverlo en el corto plazo: de 1 a 6 semanas.\n"
            . "  - Cuando cumple las tres, devolvé estado_sugerido \"calificado\", guardar_calificacion con los empleados y este objeto (plazo_semanas es un\n"
            . "    ENTERO: 0 si es «ya» o «esta semana»; «en un mes» = 4):\n"
            . "      \"calificado\": {\"problema\": \"<con sus palabras>\", \"plazo\": \"<con sus palabras>\", \"plazo_semanas\": 2, \"pidio_demo\": false}\n"
            . "    NO escribas vos el aviso de que lo contactamos: el sistema lo agrega solo al final de tu mensaje.\n";
    }

    /**
     * El bloque principal «PRUEBA Y REUNIÓN» de un lead que todavía no fue calificado (sin prueba): cómo cualificarlo con los tres criterios.
     *
     * @return string
     */
    private static function bloque_principal(): string
    {
        $dias = PruebaSettings::dias_default();

        return "\n\nPRUEBA Y REUNIÓN (esto PISA lo que digan los bloques de arriba y los recursos sobre la propuesta de arranque, calificar, la demo, las\n"
            . "llamadas, el link de la prueba y las reuniones):\n"
            . "  - Tu trabajo con este lead es CALIFICARLO. A quien cumple los tres criterios lo contacta " . ReunionConLucasService::nombre() . ", el dueño de\n"
            . "    ComercioCity, para pasarle el acceso a una prueba gratuita de " . $dias . " días (o a la demo) y evaluar su caso. No hay llamadas de nadie más del equipo.\n"
            . "  - Los cuatro mensajes de bienvenida (quién sos, qué es ComercioCity, para quién es y que migramos su información) salen solos: no los repitas\n"
            . "    ni te vuelvas a presentar. Si todavía no salieron, el sistema los agrega solo.\n"
            . "  - Nuestro público son distribuidoras y mayoristas, ferreterías (corralones, materiales de construcción, sanitarios, pinturerías, buloneras) y\n"
            . "    supermercados (autoservicios y almacenes grandes), pero el rubro NO es un requisito: decide el criterio de las tres cosas.\n"
            . self::texto_de_los_tres_criterios()
            . "  - Averigualo con naturalidad, UNA pregunta por mensaje (cuántas personas trabajan, qué es lo que más le cuesta hoy, para cuándo lo quiere resolver),\n"
            . "    y guardá lo que cuente con guardar_calificacion. Respondé primero lo que preguntó y cómo lo resuelve ComercioCity en una frase (citá el recurso\n"
            . "    \"posicionamiento\" en fuentes_kb si afirmás una función).\n"
            . "  - Si pide la demo antes de probar y cumple los tres criterios, devolvé el mismo objeto con \"pidio_demo\": true (el sistema le avisa que lo\n"
            . "    contactamos para pasarle el acceso a la demo).\n"
            . "  - Si pide probar, la demo o hablar con alguien y le falta algún dato de los tres, preguntalo con naturalidad antes de cerrar.\n"
            . "  - Si NO cumple (trabaja solo, no tiene un problema claro o lo quiere para más adelante): atendelo con amabilidad, contestá lo que pregunte, dejale\n"
            . "    comerciocity.com y decile que cuando esté por arrancar te escriba. NO le prometas que lo vamos a contactar.\n"
            . "  - NO pases ningún link de prueba ni de demo, y NO ofrezcas ni agendes reuniones ni videollamadas: las coordina " . ReunionConLucasService::nombre() . " con los\n"
            . "    leads calificados.\n"
            . "  - Si PREGUNTA precios: contestá con PRECIOS VIGENTES (citá \"" . PreciosVigentesSettings::FUENTE_PARA_EL_GATE . "\" en fuentes_kb) siguiendo su guía.\n"
            . "  - NO le ofrezcas ayuda con la carga («te doy una mano para subirlo», «pasame tu Excel») ni le pidas la contraseña. Cargar SUS datos es la\n"
            . "    implementación, que hacemos nosotros.\n"
            . "  - NO devuelvas estado_sugerido \"acepto_probar\", \"implementacion_pedida\", \"solicita_disponibilidad\", \"demo_agendada\" ni \"link_enviado\", ni agendar_demo:\n"
            . "    en este modo no existen.\n";
    }

    /**
     * El bloque de un lead que YA fue calificado (la ficha tiene `calificado_at`): ya se le avisó que lo contactamos.
     *
     * @return string
     */
    private static function bloque_ya_calificado(): string
    {
        return "\n\nPRUEBA Y REUNIÓN (este lead YA está calificado y YA le avisaste que lo contactamos; esto PISA lo que digan los bloques de arriba y los\n"
            . "recursos sobre la propuesta de arranque, calificar, la demo, las llamadas, el link de la prueba y las reuniones):\n"
            . "  - No repitas el aviso de que lo vamos a contactar ni vuelvas a calificarlo. Contestá sus dudas con naturalidad.\n"
            . "  - Si ahora pide la demo, devolvé estado_sugerido \"calificado\" con el objeto calificado y \"pidio_demo\": true (el sistema le avisa que lo\n"
            . "    contactamos para pasarle el acceso a la demo).\n"
            . "  - NO pases ningún link de prueba ni de demo, y NO ofrezcas ni agendes reuniones ni videollamadas: las coordina " . ReunionConLucasService::nombre() . ".\n"
            . "  - Si PREGUNTA precios: contestá con PRECIOS VIGENTES (citá \"" . PreciosVigentesSettings::FUENTE_PARA_EL_GATE . "\" en fuentes_kb) siguiendo su guía.\n"
            . "  - NO le ofrezcas ayuda con la carga ni le pidas la contraseña.\n"
            . "  - NO devuelvas estado_sugerido \"acepto_probar\", \"implementacion_pedida\", \"solicita_disponibilidad\", \"demo_agendada\" ni \"link_enviado\", ni agendar_demo.\n";
    }

    /**
     * El bloque de un lead en `link_enviado`: recibió el link de la prueba antes de la ronda 2. No se le reenvía; se lo sigue calificando.
     *
     * @return string
     */
    private static function bloque_con_el_link_enviado(): string
    {
        return "\n\nPRUEBA Y REUNIÓN (este lead ya recibió un link de prueba antes; esto PISA lo que digan los bloques de arriba y los recursos sobre la propuesta de\n"
            . "arranque, calificar, la demo, las llamadas, el link de la prueba y las reuniones):\n"
            . "  - Ya recibió un link de prueba antes: si la crea, perfecto; no se lo reenvíes ni le pases otro. Contestá sus dudas.\n"
            . self::texto_de_los_tres_criterios()
            . "  - NO ofrezcas ni agendes reuniones ni videollamadas: las coordina " . ReunionConLucasService::nombre() . ".\n"
            . "  - Si PREGUNTA precios: contestá con PRECIOS VIGENTES (citá \"" . PreciosVigentesSettings::FUENTE_PARA_EL_GATE . "\" en fuentes_kb) siguiendo su guía.\n"
            . "  - NO le ofrezcas ayuda con la carga ni le pidas la contraseña.\n"
            . "  - NO devuelvas estado_sugerido \"acepto_probar\", \"implementacion_pedida\", \"solicita_disponibilidad\" ni \"demo_agendada\", ni agendar_demo.\n";
    }

    // ------------------------------------------------------------------------------------------
    // Guardas sobre el paquete del agente
    // ------------------------------------------------------------------------------------------

    /**
     * Las guardas del modo sobre el paquete del agente. Se llama desde `LeadFlujoEntradaService::completar_paquete()` con el modo prendido y el
     * lead en el flujo.
     *
     *  - `acepto_probar`, `implementacion_pedida`, `solicita_disponibilidad`, `demo_agendada` y `link_enviado`: no existen en este modo; el estado vuelve
     *    al actual con una nota (sin tarea para nadie). Un lead que YA está en `acepto_probar` (de la charla, esperando a Juan) o en `link_enviado` (recibió
     *    el link antes) no se toca.
     *  - `agendar_demo`, `cancelar_demo` y `solicita_disponibilidad: true` se descartan (no hay segunda llamada de horarios).
     *  - `reunion_lucas` se descarta SIEMPRE (ronda 2): la reunión la agenda Lucas a mano, Martín no crea eventos ni tareas.
     *  - el link de la prueba se saca del mensaje (ronda 2): Martín no lo pasa.
     *  - al final corre {@see LeadCalificadoService::aplicar()}: valida los tres criterios y, si se cumplen, deja la tarjeta, la ficha y el aviso.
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

        /* Ronda 2: Martín no manda el link, así que `link_enviado` tampoco existe (salvo para el lead que ya estaba ahí). */
        if ($sugerido === 'link_enviado' && $actual !== 'link_enviado') {
            $parsed['estado_sugerido'] = $actual;
            $parsed = self::sumar_nota($parsed, 'Prueba y reunión: link_enviado no aplica (Martín no pasa el link de la prueba); el lead sigue en "' . $actual . '".');
        }

        /* Cualquier forma de pedir o agendar la demo se descarta: no hay demo ni segunda llamada de horarios. */
        $pidio_la_demo = ! empty($parsed['solicita_disponibilidad']) || ! empty($parsed['agendar_demo']) || ! empty($parsed['cancelar_demo']);
        if ($pidio_la_demo) {
            unset($parsed['agendar_demo'], $parsed['cancelar_demo']);
            $parsed['solicita_disponibilidad'] = false;
            $parsed = self::sumar_nota($parsed, 'Prueba y reunión: se descartó el pedido de demo (en este modo no hay demo).');
        }

        /* Ronda 2: la reunión la agenda Lucas a mano. Se descarta sin crear tarea ni evento de Google (`ReunionConLucasService` queda apagado). */
        if (isset($parsed['reunion_lucas'])) {
            unset($parsed['reunion_lucas']);
            $parsed = self::sumar_nota($parsed, 'Prueba y reunión: la reunión la coordina Lucas, no Martín (se descartó reunion_lucas).');
        }

        /* Ronda 2: Martín no pasa el link de la prueba. Se saca del mensaje cualquier oración o burbuja que lo traiga. */
        $parsed = self::sin_el_link_de_la_prueba($parsed);

        /* La calificación: los tres criterios, la tarjeta en Calificados, la ficha y el aviso al lead. */
        return LeadCalificadoService::aplicar($lead, $parsed, $derivado);
    }

    /**
     * Saca del mensaje toda oración que lleve el link de la prueba (el textual o su base sin parámetros) y las burbujas que queden vacías. Si
     * no queda nada, el mensaje pasa a ser una invitación a contar más (nunca un `mensaje_sugerido` vacío).
     *
     * @param array<string, mixed> $parsed Paquete del agente.
     *
     * @return array<string, mixed>
     */
    private static function sin_el_link_de_la_prueba(array $parsed): array
    {
        $mensaje = isset($parsed['mensaje_sugerido']) ? (string) $parsed['mensaje_sugerido'] : '';
        if (trim($mensaje) === '') {
            return $parsed;
        }

        $link = LeadOfertaDePruebaService::link();
        $base = (string) strtok($link, '?');
        if ($link === '' || (strpos($mensaje, $link) === false && ($base === '' || strpos($mensaje, $base) === false))) {
            return $parsed;
        }

        $limpio = LeadCalificadoService::sacar_oraciones($mensaje, function (string $oracion) use ($link, $base): bool {
            return strpos($oracion, $link) !== false || ($base !== '' && strpos($oracion, $base) !== false);
        });

        $parsed['mensaje_sugerido'] = $limpio !== '' ? $limpio : 'Contame un poco más de tu negocio.';

        return self::sumar_nota($parsed, 'Prueba y reunión: se sacó el link de la prueba del mensaje (Martín no lo pasa).');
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
