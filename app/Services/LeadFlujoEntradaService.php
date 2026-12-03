<?php

namespace App\Services;

use App\Models\AdminSetting;
use App\Models\Lead;
use App\Models\LeadCompromiso;
use App\Models\LeadMessage;
use App\Models\LeadPipelineStatus;
use App\Services\Prueba\PruebaPoolService;
use App\Services\Prueba\PruebaSettings;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Flujo de entrada nuevo de Martín (misión embudo-whatsapp-precios, etapa E2, 21/11/2026).
 *
 * Qué resuelve: a todo lead nuevo de WhatsApp (del anuncio o de la web) se le manda, en orden, una presentación
 * corta, la pregunta por su rubro, la propuesta de arranque (prueba gratis con datos de ejemplo y, para tener sus datos
 * cargados, la implementación que hacemos nosotros con un pago único; el nombre «dos formas» quedó por compatibilidad), la página y, sólo al lead de la web, el link de la prueba. Si el lead PREGUNTA algo,
 * Martín contesta eso primero y el sistema completa, sin repetir, lo que todavía falta del flujo.
 *
 * 🔴 Interruptor apagado por defecto ({@see KEY_ACTIVO}): con él apagado ninguna función de acá cambia el
 * comportamiento de hoy (los «puntos debidos» son `[]`, el bloque del agente es '', la transición al link no corre).
 * Se vuelve atrás apagándolo: no hay datos que migrar.
 *
 * LA CHARLA ANTES DE LA DEMO (misión leads-charla-antes-de-la-demo, 27/11/2026): es una VARIANTE del flujo, con su propio
 * interruptor ({@see KEY_CHARLA}, PRENDIDO por defecto). Con ella prendida el lead no recibe solo la propuesta de arranque ni
 * el link de la prueba: la llegada pregunta el rubro, el agente charla (negocios, rubro, empleados, un dolor) y recién ahí ofrece
 * ver la plataforma; el «sí» pasa al lead a `acepto_probar` y lo llama Juan ({@see aplicar_acepto_probar()}). La prueba la ofrece
 * Lucas a mano. Con la charla apagada todo queda como antes de esa misión.
 *
 * Los PUNTOS ({@see PUNTOS}) son lo obligatorio del flujo. El registro de cuáles ya se entregaron NO se guarda en
 * ninguna columna: sale del hilo ({@see puntos_entregados()}), así que no se desincroniza si un setter edita,
 * rechaza o descarta una sugerencia.
 *
 * Todo es estático y sin estado, igual que {@see LeadOfertaDePruebaService}, para que lo usen el webhook, los jobs,
 * el agente y los tests sin armar objetos.
 */
class LeadFlujoEntradaService
{
    /** Clave del interruptor del flujo: '1' prende, '0' (default) deja todo como hoy. */
    public const KEY_ACTIVO = 'lead_whatsapp_flujo_entrada_activo';

    /**
     * Clave del sello de encendido: fecha y hora (ISO 8601) en que el interruptor pasó de apagado a prendido. Sólo están «en el
     * flujo» los leads creados desde ese momento: prender el flujo no le cambia la conversación a quien ya estaba hablando con
     * Martín (DECISIONES-E2 punto 10). Apagar no lo borra; volver a prender lo renueva.
     */
    public const KEY_ACTIVADO_EN = 'lead_whatsapp_flujo_entrada_activado_en';

    /** Clave opcional que pisa el texto del mensaje 1 de la llegada (presentación). */
    public const KEY_LLEGADA_1 = 'lead_whatsapp_flujo_llegada_1';

    /** Clave opcional que pisa el texto del mensaje 2 de la llegada (rubro y cantidad de productos). */
    public const KEY_LLEGADA_2 = 'lead_whatsapp_flujo_llegada_2';

    /**
     * Clave del interruptor de la «charla antes de la demo»: '1' (default, sin fila = prendida) o '0'. Es una variante del flujo de
     * entrada ({@see en_charla()}): con el flujo apagado no corre. Volver al comportamiento de antes = poner '0'.
     */
    public const KEY_CHARLA = 'lead_whatsapp_charla_antes_de_la_demo_activa';

    /** Clave opcional que pisa el texto del mensaje 2 de la llegada EN MODO CHARLA (la pregunta del rubro). */
    public const KEY_CHARLA_LLEGADA_2 = 'lead_whatsapp_charla_llegada_2';

    /** Clave opcional que pisa el aviso «te va a llamar Juan» que se agrega al mensaje del sí si la IA no nombró a Juan. */
    public const KEY_CHARLA_AVISO_JUAN = 'lead_whatsapp_charla_aviso_juan';

    /** Clave opcional que pisa el texto de las dos formas de arrancar. */
    public const KEY_RESPUESTA_1 = 'lead_whatsapp_flujo_respuesta_1';

    /** Clave opcional que pisa el texto de la página. */
    public const KEY_RESPUESTA_2 = 'lead_whatsapp_flujo_respuesta_2';

    /** Clave que dice qué implementación se nombra en `{precio_implementacion}` (default `gestion`). */
    public const KEY_CLAVE_IMPLEMENTACION = 'lead_whatsapp_flujo_clave_implementacion';

    /** Clave con los textos precargados de los anuncios (uno por línea): no cuentan como pregunta. */
    public const KEY_TEXTOS_PRECARGADOS = 'lead_whatsapp_flujo_textos_precargados';

    /** `system_message_kind` del segundo mensaje de la llegada (rubro y cantidad de productos). */
    public const KIND_ENTRADA_2 = 'whatsapp_entrada_2';

    /** `system_message_kind` de las dos formas de arrancar. */
    public const KIND_DOS_FORMAS = 'whatsapp_dos_formas';

    /** `system_message_kind` de la página. */
    public const KIND_PAGINA = 'whatsapp_pagina';

    /**
     * `system_message_kind` del mensaje que sale de un paso de seguimiento del embudo (E3). Es automático del sistema: cuenta
     * para `puntos_entregados` (por ancla, como cualquier mensaje del sistema) pero NO como respuesta a una pregunta del lead
     * ({@see kinds_automaticos()}).
     */
    public const KIND_EMBUDO_PASO = 'whatsapp_embudo_paso';

    /** Clave de implementación que se nombra por defecto en las dos formas. */
    public const CLAVE_IMPLEMENTACION_DEFAULT = 'gestion';

    /** Estados en los que el lead puede deber puntos del flujo. */
    public const ESTADOS_CON_PUNTOS = ['nuevo', 'contactado', 'calificado'];

    /** Estados en los que el agente recibe el bloque del flujo (los de arriba más el del link ya enviado). */
    public const ESTADOS_CON_EL_BLOQUE = ['nuevo', 'contactado', 'calificado', 'acepto_probar', 'link_enviado'];

    /**
     * Estados en los que, con la charla prendida, el lead está «en la charla»: todavía no se le ofreció la prueba (los tres de
     * siempre) o ya dijo que sí y espera a Juan (`acepto_probar`). Ahí rigen el bloque de la charla y sus guardas.
     */
    public const ESTADOS_DE_LA_CHARLA = ['nuevo', 'contactado', 'calificado', 'en_pausa', 'acepto_probar'];

    /** Estados desde los que el «sí» de la charla (`acepto_probar`) se puede aplicar: los que todavía no pasaron a Juan ni a la prueba. */
    public const ESTADOS_QUE_PUEDEN_ACEPTAR_PROBAR = ['nuevo', 'contactado', 'calificado', 'en_pausa'];

    /** Cuántos mensajes tiene que haber escrito el lead para que un «sí» valga: el primero es el texto precargado del anuncio o del botón. */
    public const MENSAJES_MINIMOS_PARA_ACEPTAR = 2;

    /** Estados desde los que enviar el link de la prueba mueve al lead a `link_enviado`. */
    public const ESTADOS_QUE_PASAN_A_LINK_ENVIADO = ['nuevo', 'contactado', 'calificado', 'acepto_probar'];

    /**
     * Estados en los que el lead del flujo todavía NO pidió la demo: ahí el camino es la prueba y el agente no recibe
     * el guion de la demo (su página `/experiencia/`, la calificación mínima, la nota de la demo directa).
     * Pedir la demo con sus palabras lo mueve a `solicita_disponibilidad` y ahí vuelve todo (misión
     * embudo-prueba-martin-precios, ensayo 707).
     */
    public const ESTADOS_SIN_DEMO = ['nuevo', 'contactado', 'calificado', 'acepto_probar', 'link_enviado', 'implementacion_pedida'];

    /**
     * Patrones (regex PCRE sobre el texto NORMALIZADO de una oración, {@see LeadOrigenService::normalizar()}) de las preguntas
     * de CALIFICACIÓN que el flujo de entrada tiene prohibidas («no pidas el nombre, ni cuántos trabajan, ni qué sistema
     * usa»): si trabaja solo o con alguien, cuántos son, si tiene empleados, qué sistema usa hoy y cómo se llama.
     *
     * 🔴 Son deliberadamente estrechos: sacar una pregunta legítima es peor que dejar pasar una de calificación. «solo o» sólo
     * cuenta como «solo o hay…», «solo o con alguien / empleados / gente» o «solo o tenés empleados / gente» (nunca «solo o con
     * nuestra ayuda»: es la pregunta de las dos formas de arrancar); «alguien más» sólo junto a trabaja / atiende / te ayuda /
     * con vos; el nombre sólo como «cómo te llamás», «cuál es tu nombre» o «pasame tu nombre» (no «sale con tu nombre»); y
     * «cuántos» sólo con trabajan / empleados / personas / vendedores (nunca «cuántos productos»).
     * Se aplican únicamente a oraciones-pregunta (con «¿…?»), ver {@see tipo_de_oracion_de_pregunta()}.
     */
    public const PATRONES_DE_PREGUNTA_DE_CALIFICACION = [
        '/\bsolo o (hay|con alguien|con (empleados|gente|un empleado)|(tenes|tienes) (empleados|gente))\b/',
        '/\b(sos|trabajas) solo\b/',
        '/\balguien mas (con vos|trabaja|trabajan|atiende|atienden|te ayuda|te ayudan)\b/',
        '/\b(trabaja|trabajan|atiende|atienden|te ayuda|te ayudan) alguien mas\b/',
        '/\bcuant[oa]s (trabajan|empleados|personas|vendedores)\b/',
        '/\bcuantos son (en|ustedes|vos|el equipo)\b/',
        '/\b(tenes|tienes|tiene|tienen) (empleados|vendedores|personal|gente)\b/',
        '/\bque (sistema|programa) (usas|usan|utilizas|utilizan|tenes|tienen|manejas|manejan)\b/',
        '/\b(usas|usan|utilizas|tenes|tienen) (algun|un) (sistema|programa)\b/',
        '/\bcomo te llamas\b/',
        '/\bcual es tu nombre\b/',
        '/\b(pasas|decis|das|dejas|compartis) (me )?tu nombre\b/',
    ];

    /**
     * Patrones de una oración-pregunta que OFRECE el link de la prueba («¿te paso el link?»), sobre el texto en minúsculas CON
     * tildes (no normalizado) de la oración, que además tiene que nombrar «link» o «enlace».
     *
     * Van con tildes a propósito: el pasado («el link que te pasé / mandé / envié») sin tildes es idéntico al subjuntivo de la
     * oferta («querés que te pase / mande / envíe») y no se puede sacar una pregunta por el link que YA se mandó. Con tildes, el
     * pasado no matchea: «paso / mando / envío / comparto» (presente) o «que te pase / mande / envíe / comparta» (subjuntivo).
     */
    public const PATRONES_DE_OFERTA_DEL_LINK = [
        '/(?<![\p{L}])te (lo |la )?(paso|mando|envío|envio|comparto)(?![\p{L}])/u',
        '/(?<![\p{L}])que te (lo |la )?(pase|mande|envíe|envie|comparta)(?![\p{L}])/u',
        '/(?<![\p{L}])quer[eé]s (el|este|ese|un) (link|enlace)(?![\p{L}])/u',
    ];

    /**
     * Patrón (sobre el texto NORMALIZADO de la oración) de que el link ofrecido lleva a OTRO destino que la prueba: «el link de /
     * del …» (la página, el video, la factura) o un destino nombrado (página, video, pago, demo, tienda, formulario, Excel,
     * Mercado Pago, cotización, implementación, testimonios, presupuesto). «¿Te paso el link para que arranques?» no lleva destino.
     * Una oración que nombra la prueba (prueba / probar / probalo) es siempre oferta de la prueba aunque diga «el link de la prueba».
     */
    public const PATRON_DE_LINK_CON_OTRO_DESTINO = '/\b(link|enlace) (de|del)\b|\b(pagina|web|video|pago|pagar|pagas|demo|tienda|formulario|excel|mercado pago|cotizacion|implementacion|testimonios|presupuesto|factura)\b/';

    /** Patrón (sobre texto normalizado) de que la oración nombra la prueba gratis. */
    public const PATRON_DE_NOMBRA_LA_PRUEBA = '/\b(prueba|probar|probarlo|probala|probalo|probas)\b/';

    /** Estados sugeridos por la IA con los que corre el reemplazo de la oferta por el link (camino de la prueba); '' = sin estado. */
    public const ESTADOS_SUGERIDOS_DEL_CAMINO_DE_LA_PRUEBA = ['', 'nuevo', 'contactado', 'calificado', 'link_enviado'];

    /**
     * Los puntos obligatorios, en el orden en que salen. `paso` es 1 (llegada) o 2 (respuesta del lead); `clave` es
     * la del texto literal; `kind` es el `system_message_kind` con el que sale por el camino literal.
     *
     * 🔴 `presentacion` usa el kind de la bienvenida de siempre (`whatsapp_welcome`): así no se tocan
     * `has_welcome_been_sent`, el `contactado` determinístico del webhook ni la idempotencia del onboarding.
     * `link_prueba` usa el kind del link de la oferta de hoy (`whatsapp_prueba_link`).
     */
    public const PUNTOS = [
        'presentacion'   => ['paso' => 1, 'clave' => 'llegada_1', 'kind' => LeadWhatsappOnboardingService::KIND_WELCOME],
        'prueba_y_rubro' => ['paso' => 1, 'clave' => 'llegada_2', 'kind' => self::KIND_ENTRADA_2],
        'dos_formas'     => ['paso' => 2, 'clave' => 'respuesta_1', 'kind' => self::KIND_DOS_FORMAS],
        'pagina'         => ['paso' => 2, 'clave' => 'respuesta_2', 'kind' => self::KIND_PAGINA],
        'link_prueba'    => ['paso' => 2, 'clave' => 'link_prueba', 'kind' => LeadWhatsappOnboardingService::KIND_PRUEBA_LINK],
    ];

    /**
     * Expresiones que, escritas, hacen que un texto cuente como pregunta aunque no lleve «?». Ya normalizadas
     * (minúsculas, sin tildes); se buscan como palabras completas. `sale` queda afuera a propósito: «sale mucho»
     * daría falsos positivos.
     */
    public const EXPRESIONES_DE_PREGUNTA = [
        'como', 'cuanto', 'cual', 'donde', 'cuando', 'por que', 'que es', 'que son', 'que incluye', 'que hace',
        'que tiene', 'en que consiste', 'precio', 'costo', 'cuesta', 'vale', 'sirve', 'funciona', 'se puede',
    ];

    /** Prefijo de la marca de caché «ya hay un literal del paso 2 en camino para este lead». */
    private const CACHE_LITERAL_ENCOLADO = 'lead_flujo_entrada_literal_encolado:';

    /** Cuánto dura esa marca (segundos): lo que tarda el job (3 s) con holgura para una cola lenta. */
    private const CACHE_LITERAL_ENCOLADO_SEGUNDOS = 180;

    /** Texto por defecto del mensaje 1 de la llegada (§9 del informe de Lucas). */
    public const DEFAULT_LLEGADA_1 = '¡Hola! Soy Martín, de ComercioCity, una plataforma de gestión con sistema, tienda online y agentes de IA para comercios.';

    /** Texto por defecto del mensaje 2 de la llegada; `{dias_prueba}` sale de `PruebaSettings::dias_default()`. */
    public const DEFAULT_LLEGADA_2 = 'Lo podés probar gratis {dias_prueba} días con tu propio negocio. Comentame, ¿qué rubro trabajás y más o menos cuántos productos manejás?';

    /** Texto por defecto del mensaje 2 de la llegada EN MODO CHARLA: una sola pregunta, sin «gratis» ni «probar». */
    public const DEFAULT_CHARLA_LLEGADA_2 = 'Contame un poco de tu negocio, ¿de qué rubro es?';

    /** Aviso por defecto que se agrega al mensaje del «sí» si la IA no nombró a Juan. */
    public const DEFAULT_CHARLA_AVISO_JUAN = 'Juan, del equipo, se va a comunicar con vos para prepararte la demo de la plataforma.';

    /** El aviso que había hasta el 29/11/2026: el seeder `EmbudoAvisoDeJuanSeeder` reemplaza a los guardados que sean exactamente éste. */
    public const AVISO_DE_JUAN_VIEJO = 'Genial. Te va a llamar Juan, del equipo, para mostrarte la plataforma.';

    /** Muletillas que no son un sí cuando van dentro de un mensaje largo sobre otra cosa (normalizadas). */
    private const MULETILLAS = ['si', 'si si', 'sisi', 'claro', 'que bueno', 'ah mira', 'ah mira que bueno', 'ok', 'bueno'];

    /** Más de estas palabras el mensaje deja de ser una respuesta corta: una muletilla adentro no vale como sí. */
    private const PALABRAS_DE_UN_MENSAJE_CORTO = 6;

    /** La pregunta que reemplaza a la promesa «Juan te llama» cuando el sí no valió (el aviso del sí es el texto nuevo de Lucas). */
    public const CONFIRMACION_DE_JUAN_PARA_LA_DEMO = '¿Querés que Juan se comunique con vos para prepararte la demo?';

    /** Lo que se le dice al lead cuando su pedido de cancelar o reagendar la demo no se pudo hacer solo (ronda 6): ni «ya cancelé» ni «te preparo la demo». */
    public const PEDIDO_DE_AGENDA_A_JUAN = 'Le paso tu pedido a Juan para que lo vea con vos.';

    /** Ídem para el pedido de la implementación. */
    public const CONFIRMACION_DE_JUAN_PARA_LA_IMPLEMENTACION = '¿Querés que Juan se comunique con vos para contarte cómo es la implementación?';

    /**
     * Texto por defecto de la propuesta de arranque (el nombre `DEFAULT_RESPUESTA_1` y el kind `dos_formas` se conservan por
     * compatibilidad con datos y jobs). Política del 02/12/2026: la implementación SÓLO se contrata y la hacemos nosotros;
     * se mantiene la prueba gratis con datos de ejemplo. `{dias_prueba}` y `{precio_implementacion}` salen de PRECIOS VIGENTES.
     */
    public const DEFAULT_RESPUESTA_1 = "Podés arrancar así:\n"
        . "\n"
        . "1️⃣ Probá gratis {dias_prueba} días: creás tu prueba en 2 minutos y la recorrés con datos de ejemplo, sin tarjeta.\n"
        . "\n"
        . '2️⃣ Si querés tus datos cargados, la implementación la hacemos nosotros: nos pasás tu Excel, las listas, páginas web o los PDF de tus proveedores y te cargamos productos, precios, fotos y descripciones. También contás con desarrollos a medida de por vida. Es un pago único de {precio_implementacion}; podés arrancar con la mitad para probar completamente la plataforma con toda tu información ya cargada.';

    /** Texto por defecto de la página (no el link de la prueba: la página). */
    public const DEFAULT_RESPUESTA_2 = 'También te dejamos nuestra página para que veas más acerca del servicio y testimonios de nuestros clientes: comerciocity.com';

    // ------------------------------------------------------------------------------------------
    // Interruptor y textos
    // ------------------------------------------------------------------------------------------

    /**
     * ¿El flujo nuevo está prendido? Default no.
     *
     * @return bool
     */
    public static function activo(): bool
    {
        return (string) AdminSetting::get(self::KEY_ACTIVO, '0') === '1';
    }

    /**
     * Sella el encendido del flujo (ahora). Lo llama el guardado de Cuenta cuando el interruptor pasa de apagado a prendido.
     *
     * @return void
     */
    public static function sellar_encendido(): void
    {
        AdminSetting::set(self::KEY_ACTIVADO_EN, Carbon::now()->toIso8601String());
    }

    /**
     * Desde cuándo está prendido el flujo: el sello guardado; si el interruptor se prendió sin pasar por el guardado de Cuenta
     * (a mano en la base, un seeder), la fecha de última escritura de la clave del interruptor. Sin interruptor prendido, o sin
     * ninguna de las dos, null: nadie está en el flujo.
     *
     * @return Carbon|null
     */
    public static function activado_en(): ?Carbon
    {
        if (! self::activo()) {
            return null;
        }

        $sello = trim((string) AdminSetting::get(self::KEY_ACTIVADO_EN, ''));
        if ($sello === '') {
            $sello = (string) AdminSetting::query()->where('key', self::KEY_ACTIVO)->value('updated_at');
        }

        if ($sello === '') {
            return null;
        }

        try {
            return Carbon::parse($sello);
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * ¿El lead está en el flujo nuevo? Sí si el interruptor está prendido, el lead se creó desde el encendido
     * ({@see activado_en()}) y no tiene demo asignada (la demo sigue su flujo de siempre).
     *
     * @param Lead $lead
     *
     * @return bool
     */
    public static function en_el_flujo(Lead $lead): bool
    {
        if ($lead->demo_id) {
            return false;
        }

        $desde = self::activado_en();

        return $desde !== null && $lead->created_at !== null && Carbon::parse($lead->created_at)->greaterThanOrEqualTo($desde);
    }

    /**
     * ¿La «charla antes de la demo» está prendida? Default SÍ: sin fila en `admin_settings` rige la charla (decisión de producto de
     * Lucas, 27/11/2026). Sólo un '0' explícito la apaga. No mira el flujo de entrada: para eso está {@see en_charla()}.
     *
     * @return bool
     */
    public static function charla_activa(): bool
    {
        /* Misión embudo-prueba-y-reunion-lucas: el modo «prueba y reunión» REEMPLAZA a la charla. Con él prendido la charla no está activa
           aunque su clave siga en '1': así todas sus guardas, bloques y textos se apagan solos, sin tocarlos uno por uno. */
        if (LeadPruebaYReunionService::activo()) {
            return false;
        }

        return (string) AdminSetting::get(self::KEY_CHARLA, '1') === '1';
    }

    /**
     * ¿El lead está en modo charla? Sí si está en el flujo de entrada ({@see en_el_flujo()}) y la charla está prendida
     * ({@see charla_activa()}). La charla es una variante del flujo: con el flujo apagado no corre.
     *
     * @param Lead $lead
     *
     * @return bool
     */
    public static function en_charla(Lead $lead): bool
    {
        return self::charla_activa() && self::en_el_flujo($lead);
    }

    /**
     * ¿Rigen para este lead el bloque y las guardas de la charla? Sí si está en modo charla ({@see en_charla()}) y en un estado de la
     * charla ({@see ESTADOS_DE_LA_CHARLA}). Un lead en `link_enviado` (Lucas ya le mandó el link a mano) o más adelante sigue con lo de hoy.
     *
     * @param Lead $lead
     *
     * @return bool
     */
    private static function esta_en_la_charla(Lead $lead): bool
    {
        return self::en_charla($lead) && in_array((string) $lead->status, self::ESTADOS_DE_LA_CHARLA, true);
    }

    /**
     * ¿Hay que ocultarle al agente el guion de la demo a este lead? Sí si está en el flujo de entrada
     * ({@see en_el_flujo()}: interruptor prendido, creado desde el encendido, sin demo asignada) y en un estado
     * donde todavía no pidió la demo ({@see ESTADOS_SIN_DEMO}).
     *
     * Por qué existe: el bloque DEMO DIRECTA le dicta al agente pasar la página del lead y calificarlo, y el flujo de
     * entrada manda al lead a la prueba; con los dos bloques en el prompt, el de la demo (más concreto) le ganaba al
     * del flujo (ensayo 707, 27/11/2026). No tocar este criterio sin revisar `LeadAiService::generate_suggestion()`
     * y `leads:check-pagina-sin-demo`, que lo comparten.
     *
     * @param Lead $lead
     *
     * @return bool
     */
    public static function oculta_la_demo(Lead $lead): bool
    {
        return self::en_el_flujo($lead) && in_array((string) $lead->status, self::ESTADOS_SIN_DEMO, true);
    }

    /**
     * El bloque corto que reemplaza a la demo directa para el lead que {@see oculta_la_demo()}: dice qué hacer si
     * pide la demo con sus palabras, sin ningún link de su página ni calificación.
     *
     * El lead que pide la demo pasa por `solicita_disponibilidad` (con el mail primero) y recién en el turno
     * siguiente el sistema le da el bloque completo de la demo. Excepción: el lead en `implementacion_pedida` NO puede
     * pasar a `solicita_disponibilidad` (la guarda de «no retroceder de tramo» de `LeadAiService` compara `sort_order`
     * y ese estado va después), así que el sistema nunca le da el bloque de la demo: a ese lead no se le promete nada
     * automático, la demo se la muestra Juan en la llamada de la implementación.
     *
     * @param string $estado_del_lead Estado actual del lead ('' si no se conoce).
     *
     * @return string Bloque listo para concatenar al contexto de usuario.
     */
    public static function bloque_de_la_demo_a_pedido(string $estado_del_lead = ''): string
    {
        /* Con la charla prendida, pedir la demo ES el «sí»: lo llama Juan, no se agenda nada por acá. Sólo para los estados de la
           charla; `link_enviado` e `implementacion_pedida` siguen con lo de hoy. Esta función sólo se llama con el lead ya en el flujo. */
        if (self::charla_activa() && in_array($estado_del_lead, self::ESTADOS_DE_LA_CHARLA, true)) {
            return self::bloque_de_la_demo_en_la_charla($estado_del_lead);
        }

        $encabezado = "\n\nDEMO SÓLO A PEDIDO (el camino de este lead es la prueba gratis; no hay demo asignada ni se la ofrezcas):\n"
            . "  - NO le pases la página de su demo ni ningún link de demo, y no lo califiques con preguntas de la demo.\n";

        /* Lead que ya pidió la implementación: la demo no se agenda por acá, se la muestra Juan en la llamada. */
        if ($estado_del_lead === 'implementacion_pedida') {
            return $encabezado
                . "  - Este lead ya pidió la implementación: si pide una DEMO con sus palabras, decile que Juan se la muestra\n"
                . "    en la llamada de la implementación. NO la agendes, NO pidas mail ni horario para una demo, NO prometas una demo automática ni un bloque de\n"
                . "    demo en el turno siguiente, y NO devuelvas estado_sugerido \"solicita_disponibilidad\".\n";
        }

        return $encabezado
            . "  - Si el lead pide una DEMO con sus palabras (un mensaje suyo, no el texto de un botón): confirmale que sí. Si todavía no\n"
            . "    tenemos su mail, pedíselo con una sola pregunta; si ya lo tenemos, preguntale si la hace ahora o cuándo.\n"
            . "    Devolvé estado_sugerido: \"solicita_disponibilidad\", SIN agendar_demo y SIN links en este turno: en el turno\n"
            . "    siguiente el sistema te da el bloque de la demo.\n";
    }

    /**
     * La variante charla del bloque corto de la demo: pedir la demo con sus palabras es el «sí» de la charla (lo llama Juan), nunca
     * una demo agendada por el sistema.
     *
     * @param string $estado_del_lead Estado actual del lead (uno de {@see ESTADOS_DE_LA_CHARLA}).
     *
     * @return string Bloque listo para concatenar al contexto de usuario.
     */
    private static function bloque_de_la_demo_en_la_charla(string $estado_del_lead): string
    {
        $encabezado = "\n\nDEMO A PEDIDO EN LA CHARLA (no hay demo asignada ni se agenda por acá: la muestra Juan en una llamada):\n"
            . "  - NO le pases la página de su demo ni ningún link de demo, y NO devuelvas agendar_demo ni solicita_disponibilidad.\n";

        /* Ya aceptó: no se vuelve a ofrecer nada, sólo se contesta. */
        if ($estado_del_lead === 'acepto_probar') {
            return $encabezado
                . "  - Este lead YA aceptó ver la plataforma: si vuelve a pedir la demo, decile que Juan, del equipo, se va a comunicar con él para\n"
                . "    prepararle la demo de la plataforma. NO pidas mail ni hora y NO cambies de estado.\n";
        }

        return $encabezado
            . "  - Si el lead pide una DEMO con sus palabras (un mensaje suyo, no el texto de un botón): es el sí de la charla. Decile\n"
            . "    \"" . self::DEFAULT_CHARLA_AVISO_JUAN . "\" SIN pedirle mail ni hora, y devolvé estado_sugerido: \"acepto_probar\" JUNTO CON\n"
            . "    cita_del_si (sus palabras textuales, copiadas de su mensaje). Sin cita el sistema no lo pasa a Juan.\n";
    }

    /**
     * Los puntos obligatorios que rigen AHORA: los de hoy ({@see PUNTOS}) o, con el modo «prueba y reunión» prendido, los cuatro mensajes de su
     * bienvenida ({@see LeadPruebaYReunionService::PUNTOS}), todos del paso 1 (el paso 2 no sale solo en ese modo).
     *
     * Los cuatro nuevos valen SÓLO para un lead creado en o después de que se prendió el modo y que no sea externo
     * ({@see LeadPruebaYReunionService::aplica_a_lead()}): quien ya estaba en curso sigue con sus puntos de hoy y un lead que llegó por otro
     * medio (referido, WhatsApp personal…) nunca recibe un `pyr_*`.
     *
     * @param Lead|null $lead Lead al que se le piden los puntos (null = los del modo, si está prendido).
     *
     * @return array<string, array{paso: int, clave: string, kind: string}>
     */
    public static function puntos(?Lead $lead = null): array
    {
        if (! LeadPruebaYReunionService::activo()) {
            return self::PUNTOS;
        }

        return $lead === null || LeadPruebaYReunionService::aplica_a_lead($lead) ? LeadPruebaYReunionService::PUNTOS : self::PUNTOS;
    }

    /**
     * El texto literal de un punto, ya con el precio, los días y el link.
     *
     * @param string $punto Clave de {@see PUNTOS}.
     *
     * @return string '' si el punto no existe.
     */
    public static function texto_del_punto(string $punto): string
    {
        /* Bienvenida del modo «prueba y reunión»: sus textos son propios (el punto se reconoce por su clave, no por el lead). */
        if (isset(LeadPruebaYReunionService::PUNTOS[$punto])) {
            return LeadPruebaYReunionService::texto_del_punto($punto);
        }

        if (! isset(self::PUNTOS[$punto])) {
            return '';
        }

        switch (self::PUNTOS[$punto]['clave']) {
            case 'llegada_1':
                return self::texto_guardado_o_por_defecto(self::KEY_LLEGADA_1, self::DEFAULT_LLEGADA_1);
            case 'llegada_2':
                /* En modo charla la llegada pregunta el rubro sin vender la prueba; se IGNORA `KEY_LLEGADA_2` (en producción puede
                   tener el texto viejo, con «gratis»). */
                if (self::charla_activa()) {
                    return self::texto_guardado_o_por_defecto(self::KEY_CHARLA_LLEGADA_2, self::DEFAULT_CHARLA_LLEGADA_2);
                }

                return self::texto_guardado_o_por_defecto(self::KEY_LLEGADA_2, self::DEFAULT_LLEGADA_2);
            case 'respuesta_1':
                return self::texto_guardado_o_por_defecto(self::KEY_RESPUESTA_1, self::DEFAULT_RESPUESTA_1);
            case 'respuesta_2':
                return self::texto_guardado_o_por_defecto(self::KEY_RESPUESTA_2, self::DEFAULT_RESPUESTA_2);
            default:
                /* El link de la prueba: el mismo segundo mensaje de la oferta de hoy, que lleva el link textual. */
                $mensajes = LeadOfertaDePruebaService::mensajes();

                return $mensajes[1];
        }
    }

    /**
     * El `system_message_kind` con el que sale un punto por el camino literal.
     *
     * @param string $punto Clave de {@see PUNTOS}.
     *
     * @return string|null null si el punto no existe.
     */
    public static function kind_del_punto(string $punto): ?string
    {
        if (isset(LeadPruebaYReunionService::PUNTOS[$punto])) {
            return LeadPruebaYReunionService::PUNTOS[$punto]['kind'];
        }

        return isset(self::PUNTOS[$punto]) ? self::PUNTOS[$punto]['kind'] : null;
    }

    /**
     * El precio de la implementación que se nombra en las dos formas, formateado ($628.400 con los defaults).
     *
     * @return string
     */
    public static function precio_de_implementacion(): string
    {
        $clave = trim((string) AdminSetting::get(self::KEY_CLAVE_IMPLEMENTACION, ''));
        if ($clave === '') {
            $clave = self::CLAVE_IMPLEMENTACION_DEFAULT;
        }

        $item = PreciosVigentesSettings::implementacion($clave);
        if ($item === null) {
            $item = PreciosVigentesSettings::implementacion(self::CLAVE_IMPLEMENTACION_DEFAULT);
        }

        return $item === null ? '' : PreciosVigentesSettings::formato_pesos((float) $item['precio']);
    }

    // ------------------------------------------------------------------------------------------
    // ¿Preguntó algo?
    // ------------------------------------------------------------------------------------------

    /**
     * Los textos precargados que NO cuentan como pregunta, ya normalizados: la frase de la web y los que Lucas
     * cargó en {@see KEY_TEXTOS_PRECARGADOS} (uno por línea; los de los anuncios, que a veces llevan «?»).
     *
     * @return array<int, string>
     */
    public static function textos_precargados(): array
    {
        $normalizados = [LeadOrigenService::normalizar(LeadOrigenService::FRASE_LANDING_PRUEBA)];

        $guardado = (string) AdminSetting::get(self::KEY_TEXTOS_PRECARGADOS, '');
        foreach (preg_split('/\R/u', $guardado) ?: [] as $linea) {
            $linea = LeadOrigenService::normalizar($linea);
            if ($linea !== '') {
                $normalizados[] = $linea;
            }
        }

        return $normalizados;
    }

    /**
     * ¿Lo que escribió el lead es una pregunta?
     *
     * Devuelve false si el texto es uno de los precargados ({@see textos_precargados()}) o ES la frase de un
     * botón (con a lo sumo un saludo adelante y nada atrás: «Hola, quiero probar ComercioCity, ¿cuánto sale?» ya es
     * una pregunta propia). Si no, true cuando lleva «?» o «¿», o una de las
     * {@see EXPRESIONES_DE_PREGUNTA} como palabra completa.
     *
     * @param string $texto Lo que escribió el lead.
     *
     * @return bool
     */
    public static function tiene_pregunta(string $texto): bool
    {
        $normalizado = LeadOrigenService::normalizar($texto);
        if ($normalizado === '') {
            return false;
        }

        /* La frase del botón de la web (con o sin un saludo delante) y los precargados de los anuncios. */
        if (LeadWhatsappOnboardingService::primer_mensaje_es_frase_de_boton($texto)) {
            return false;
        }
        if (in_array($normalizado, self::textos_precargados(), true)) {
            return false;
        }

        if (strpos($texto, '?') !== false || strpos($texto, '¿') !== false) {
            return true;
        }

        $envuelto = ' ' . $normalizado . ' ';
        foreach (self::EXPRESIONES_DE_PREGUNTA as $expresion) {
            if (strpos($envuelto, ' ' . $expresion . ' ') !== false) {
                return true;
            }
        }

        return false;
    }

    // ------------------------------------------------------------------------------------------
    // Puntos entregados y debidos (salen del hilo)
    // ------------------------------------------------------------------------------------------

    /**
     * ¿El texto cumple el ancla de un punto?
     *
     * Las anclas se buscan sobre el texto normalizado (minúsculas, sin tildes):
     *  - `presentacion`: contiene `comerciocity`;
     *  - `prueba_y_rubro`: contiene `gratis` y `rubro` (con la charla prendida, sólo `rubro`: la llegada ya no vende la prueba);
     *  - `dos_formas`: contiene el precio de implementación formateado y `gratis`;
     *  - `pagina`: contiene `comerciocity.com` que NO sea el comienzo de una ruta (la página, no el link de la
     *    prueba);
     *  - `link_prueba`: contiene el link de la prueba.
     *
     * 🔴 Un ancla se puede cumplir sin cubrir el punto (nombrar ComercioCity sin presentarse). Se acepta: endurecerlas
     * haría que se repitan textos, que es lo que Lucas no quiere (PLAN §2.2.2).
     *
     * @param string $punto Clave de {@see PUNTOS}.
     * @param string $texto Texto a revisar.
     *
     * @return bool
     */
    public static function cumple_el_ancla(string $punto, string $texto): bool
    {
        /* Los cuatro puntos de la bienvenida del modo «prueba y reunión» tienen sus propias anclas. */
        if (isset(LeadPruebaYReunionService::PUNTOS[$punto])) {
            return LeadPruebaYReunionService::cumple_el_ancla($punto, $texto);
        }

        $normalizado = LeadOrigenService::normalizar($texto);
        $envuelto    = ' ' . $normalizado . ' ';

        switch ($punto) {
            case 'presentacion':
                return strpos($normalizado, 'comerciocity') !== false;
            case 'prueba_y_rubro':
                if (self::charla_activa()) {
                    return strpos($normalizado, 'rubro') !== false;
                }

                return strpos($envuelto, ' gratis ') !== false && strpos($normalizado, 'rubro') !== false;
            case 'dos_formas':
                $precio = LeadOrigenService::normalizar(self::precio_de_implementacion());

                return $precio !== '' && strpos($normalizado, $precio) !== false && strpos($envuelto, ' gratis ') !== false;
            case 'pagina':
                return preg_match('/comerciocity\.com(?!\/)/i', $texto) === 1;
            case 'link_prueba':
                return strpos($texto, LeadOfertaDePruebaService::link()) !== false;
            default:
                return false;
        }
    }

    /**
     * Qué puntos ya se le entregaron al lead y en qué mensaje: el id del ÚLTIMO mensaje del hilo que cubre cada
     * punto. Cuenta un mensaje del sistema o del agente que fue EFECTIVAMENTE enviado (`status = enviado`, no
     * evento de estado) y que tiene el kind del punto o cuyo texto cumple el ancla. Una sugerencia pendiente,
     * rechazada o descartada no cuenta.
     *
     * @param Lead $lead
     *
     * @return array<string, int> Punto => id del último mensaje que lo cubre.
     */
    public static function mensajes_de_puntos_entregados(Lead $lead): array
    {
        $entregados = [];

        $mensajes = LeadMessage::query()
            ->where('lead_id', (int) $lead->id)
            ->where('sender', 'sistema')
            ->where('status', 'enviado')
            ->where('is_status_event', false)
            ->orderBy('id')
            ->get();

        foreach ($mensajes as $mensaje) {
            /* Lo que salió es el texto editado por el setter, si lo hubo. */
            $texto = trim((string) ($mensaje->edited_content !== null && trim((string) $mensaje->edited_content) !== ''
                ? $mensaje->edited_content
                : $mensaje->content));

            foreach (self::puntos($lead) as $punto => $datos_del_punto) {
                $por_kind = (string) $mensaje->system_message_kind === $datos_del_punto['kind'];
                if ($por_kind || ($texto !== '' && self::cumple_el_ancla($punto, $texto))) {
                    $entregados[$punto] = (int) $mensaje->id;
                }
            }
        }

        return $entregados;
    }

    /**
     * Los puntos que ya se le entregaron al lead (ver {@see mensajes_de_puntos_entregados()}).
     *
     * @param Lead $lead
     *
     * @return array<int, string>
     */
    public static function puntos_entregados(Lead $lead): array
    {
        return array_keys(self::mensajes_de_puntos_entregados($lead));
    }

    /**
     * Los puntos que se le deben al lead ahora, en el orden de {@see PUNTOS}.
     *
     * Devuelve `[]` si el interruptor está apagado, si el lead tiene su prueba o si no está en `nuevo`,
     * `contactado` o `calificado`. Si no: los del paso 1 que no se entregaron; y los del paso 2 que no se
     * entregaron, SÓLO si los del paso 1 ya están todos entregados y el lead escribió algo después del último
     * envío del paso 1 (o sea, ya contestó).
     *
     * @param Lead $lead
     *
     * @return array<int, string>
     */
    public static function puntos_debidos(Lead $lead): array
    {
        if (! self::en_el_flujo($lead)) {
            return [];
        }

        if (! in_array((string) $lead->status, self::ESTADOS_CON_PUNTOS, true) || LeadOfertaDePruebaService::tiene_prueba($lead)) {
            return [];
        }

        /* Modo «prueba y reunión»: a un lead que llegó por otro medio (referido, WhatsApp personal, llamada, otro) no se le manda ni se le agrega
           ningún texto automático de bienvenida o de prueba (con el modo prendido la charla está apagada y el punto viejo de «probalo gratis»
           ofrecería la prueba antes de cualificar). Martín se presenta solo, como dice el recurso `referidos`. */
        if (LeadPruebaYReunionService::activo() && LeadOrigenService::es_externo($lead)) {
            return [];
        }

        $entregados = self::mensajes_de_puntos_entregados($lead);

        $debidos = [];
        $ultimo_del_paso_1 = 0;
        foreach (self::puntos($lead) as $punto => $datos) {
            if ($datos['paso'] !== 1) {
                continue;
            }
            /* A quien llegó por otro medio (referido, WhatsApp personal) no se le vuelve a presentar ComercioCity: ya
               sabe qué es y el recurso `referidos` lo prohíbe. El resto del flujo sigue igual. */
            if (($punto === 'presentacion' || $punto === 'pyr_1') && LeadOrigenService::es_externo($lead)) {
                continue;
            }
            if (isset($entregados[$punto])) {
                $ultimo_del_paso_1 = max($ultimo_del_paso_1, $entregados[$punto]);
            } else {
                $debidos[] = $punto;
            }
        }

        /* Mientras falte algo del paso 1, el paso 2 no se debe. */
        if (! empty($debidos)) {
            return $debidos;
        }

        /* Modo «prueba y reunión»: no tiene paso 2 literal; después de los cuatro mensajes contesta el agente. */
        if (LeadPruebaYReunionService::activo()) {
            return [];
        }

        /* Charla antes de la demo: el paso 2 (las dos formas, la página y el link de la prueba) NO sale solo, para ningún lead
           (anuncio, web o «quiero probar»; D2 del plan). Sin puntos del paso 2 debidos, el webhook agenda la IA y no encola el job
           de las dos formas: contesta el agente, que charla. */
        if (self::charla_activa()) {
            return [];
        }

        /* El paso 2 se debe cuando el lead contestó: hay un mensaje suyo posterior al último envío del paso 1. */
        $contesto = LeadMessage::query()
            ->where('lead_id', (int) $lead->id)
            ->where('sender', 'lead')
            ->where('id', '>', $ultimo_del_paso_1)
            ->exists();
        if (! $contesto) {
            return [];
        }

        /* Quién merece el link de la prueba: el lead de la web o el que, desde su primer mensaje, dice que quiere probar. */
        $quiere_probar = self::es_lead_de_la_web($lead) || self::quiere_probar_desde_el_primer_mensaje($lead);
        foreach (self::puntos($lead) as $punto => $datos) {
            if ($datos['paso'] !== 2 || isset($entregados[$punto])) {
                continue;
            }
            /* El link sólo se le debe al lead de la web o al que dijo «quiero probar» en su primer mensaje (los textos
               precargados de los anuncios), con el link prendido y lugar en el pool de pruebas. */
            if ($punto === 'link_prueba' && ! ($quiere_probar && LeadOfertaDePruebaService::activa() && self::hay_lugar_en_el_pool())) {
                continue;
            }
            $debidos[] = $punto;
        }

        return $debidos;
    }

    /**
     * ¿El lead llegó con la frase de un botón de la web? Se mira su PRIMER mensaje (P2 de Lucas, 21/11/2026).
     *
     * @param Lead $lead
     *
     * @return bool
     */
    public static function es_lead_de_la_web(Lead $lead): bool
    {
        $primero = self::primer_mensaje_del_lead($lead);

        return $primero !== null && LeadOrigenService::origen_por_frase($primero) === LeadOrigenService::ORIGEN_LANDING;
    }

    /**
     * ¿El primer mensaje del lead dice que quiere probar? Es el caso del lead del anuncio, cuyo texto precargado
     * («Hola, vi el video de los presupuestos y quiero probar ComercioCity») no contiene la frase contigua de la web
     * y por eso no cuenta como lead de la web ({@see es_lead_de_la_web()}), aunque pida exactamente lo mismo.
     *
     * Sí si el primer mensaje, normalizado, contiene «quiero probar» como palabras enteras. No se lee del origen (atribución de Meta) a propósito: acá
     * se mide la intención del lead.
     *
     * @param Lead $lead
     *
     * @return bool false si todavía no escribió.
     */
    public static function quiere_probar_desde_el_primer_mensaje(Lead $lead): bool
    {
        $primero = self::primer_mensaje_del_lead($lead);
        if ($primero === null) {
            return false;
        }

        /* Sólo la intención explícita. Ser igual a un texto precargado NO alcanza: esa perilla guarda lo que «no cuenta
           como pregunta» (p. ej. «Hola, vi el video» o «Quiero más información»), que no pide probar nada. */
        return LeadOrigenService::contiene_frase($primero, 'quiero probar');
    }

    /**
     * El texto del primer mensaje que escribió el lead.
     *
     * @param Lead $lead
     *
     * @return string|null null si todavía no escribió.
     */
    public static function primer_mensaje_del_lead(Lead $lead): ?string
    {
        $mensaje = LeadMessage::query()
            ->where('lead_id', (int) $lead->id)
            ->where('sender', 'lead')
            ->orderBy('id')
            ->first();

        return $mensaje === null ? null : (string) $mensaje->content;
    }

    /**
     * ¿El pool de pruebas tiene lugar? Mismo criterio que {@see LeadOfertaDePruebaService::aplica_al_primer_mensaje()}:
     * lugar bajo el tope de activas y alguna instancia libre o armándose.
     *
     * @return bool false también si no se pudo medir.
     */
    public static function hay_lugar_en_el_pool(): bool
    {
        try {
            return PruebaPoolService::hay_capacidad() && PruebaPoolService::libres_o_creando() >= 1;
        } catch (\Throwable $e) {
            Log::channel('daily')->error('LeadFlujoEntrada: no se pudo medir la capacidad del pool de pruebas.', [
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    // ------------------------------------------------------------------------------------------
    // Qué sale en cada inbound
    // ------------------------------------------------------------------------------------------

    /**
     * ¿Este inbound lo contesta el camino literal del paso 2 (el job de las dos formas)?
     *
     * Sí cuando el flujo está prendido, se le deben puntos del paso 2 y lo que escribió no es una pregunta. Con
     * pregunta, o con puntos del paso 1 todavía debidos, sigue el camino de siempre (la IA, que recibe el bloque
     * de puntos obligatorios).
     *
     * @param Lead   $lead
     * @param string $texto Lo que escribió el lead en este inbound.
     *
     * @return bool
     */
    public static function corresponde_el_literal_del_paso_2(Lead $lead, string $texto): bool
    {
        /* Ya hay un literal en camino (el job tarda 3 s): este inbound es el SIGUIENTE y lo sigue la IA, que recibe los
           puntos que falten. Sin la marca, dos mensajes seguidos encolarían dos veces lo mismo. */
        if (self::literal_encolado($lead)) {
            return false;
        }

        $debidos = self::puntos_debidos($lead);

        /* Literal o IA, nunca los dos: si la IA ya dejó una sugerencia sin enviar (retenida, pendiente de aprobación o
           programada) que cubre TODO lo que se debe, mandar el literal haría que el lead lo reciba dos veces cuando se
           apruebe. Sigue el camino normal: el scheduler la descarta y la IA regenera completando lo que falte
           (DECISIONES-E2 punto 11). Si cubre sólo una parte, sale el literal y el webhook descarta
           la vieja con las defensas del scheduler (`preparar_para_el_literal`). */
        if (! empty($debidos) && self::las_sugerencias_sin_enviar_cubren($lead, $debidos)) {
            return false;
        }

        if (empty($debidos) || self::tiene_pregunta($texto)) {
            return false;
        }

        /* No se toma el literal si hay una pregunta anterior todavía sin contestar (tomarlo cancelaría la generación que la iba
           a contestar) ni si hay un pase a una persona pendiente (se perdería). Sigue el camino normal, que agenda la IA
           (DECISIONES-E2 punto 14). */
        if (self::hay_pregunta_sin_contestar($lead) || self::hay_sugerencia_que_pide_intervencion($lead)) {
            return false;
        }

        /* Tampoco mientras la IA tenga una generación agendada o en curso con el token vigente: tomar el literal renovaría el
           token y la descartaría, y lo que el lead dijo antes quedaría sin respuesta (DECISIONES-E2 punto 16). */
        if ((new LeadAiSuggestionScheduler())->hay_generacion_agendada((int) $lead->id)) {
            return false;
        }

        $puntos_vigentes = self::puntos($lead);
        foreach ($debidos as $punto) {
            if (! isset($puntos_vigentes[$punto]) || $puntos_vigentes[$punto]['paso'] !== 2) {
                return false;
            }
        }

        return true;
    }

    /**
     * ¿Hay una pregunta del lead que todavía no tuvo ninguna respuesta generada? Mira los mensajes del lead posteriores al último
     * saliente enviado: si alguno es una pregunta y después de ella no hay ningún mensaje del sistema (ni enviado, ni sugerido ni
     * rechazado; los seguimientos no cuentan), la IA todavía tiene que contestarla (su generación está agendada o en curso).
     *
     * @param Lead $lead
     *
     * @return bool
     */
    public static function hay_pregunta_sin_contestar(Lead $lead): bool
    {
        $ultimo_saliente = (int) LeadMessage::query()
            ->where('lead_id', (int) $lead->id)
            ->where('sender', 'sistema')
            ->where('status', 'enviado')
            ->where('is_status_event', false)
            ->where(function ($query) {
                $query->whereNull('system_message_kind')->orWhereNotIn('system_message_kind', self::kinds_automaticos());
            })
            ->max('id');

        $ultima_pregunta = 0;
        $mensajes = LeadMessage::query()
            ->where('lead_id', (int) $lead->id)
            ->where('sender', 'lead')
            ->where('id', '>', $ultimo_saliente)
            ->get();

        foreach ($mensajes as $mensaje) {
            if (self::tiene_pregunta((string) $mensaje->content)) {
                $ultima_pregunta = max($ultima_pregunta, (int) $mensaje->id);
            }
        }

        if ($ultima_pregunta === 0) {
            return false;
        }

        return ! LeadMessage::query()
            ->where('lead_id', (int) $lead->id)
            ->where('sender', 'sistema')
            ->where('is_status_event', false)
            ->where('is_followup', false)
            ->where(function ($query) {
                $query->whereNull('system_message_kind')->orWhereNotIn('system_message_kind', self::kinds_automaticos());
            })
            ->where('id', '>', $ultima_pregunta)
            ->exists();
    }

    /**
     * ¿Hay una sugerencia sin enviar que pide intervención humana (el mensaje de espera del gate, por ejemplo)?
     *
     * @param Lead $lead
     *
     * @return bool
     */
    public static function hay_sugerencia_que_pide_intervencion(Lead $lead): bool
    {
        foreach (self::sugerencias_sin_enviar($lead) as $mensaje) {
            $acciones = $mensaje->pending_actions;
            if (is_array($acciones) && ! empty($acciones['requiere_intervencion_humana'])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Los `system_message_kind` de los mensajes automáticos del flujo (los literales de {@see PUNTOS}, que incluyen la
     * bienvenida, y el auto de siempre). No son una respuesta a lo que el lead preguntó.
     *
     * @return array<int, string>
     */
    public static function kinds_automaticos(): array
    {
        /* Los de hoy y los de la bienvenida del modo «prueba y reunión»: son automáticos aunque el modo se apague después. */
        $kinds = array_merge(array_column(self::PUNTOS, 'kind'), array_column(LeadPruebaYReunionService::PUNTOS, 'kind'));
        $kinds[] = LeadWhatsappOnboardingService::KIND_AUTO;
        $kinds[] = self::KIND_EMBUDO_PASO;

        return array_values(array_unique($kinds));
    }

    /**
     * Las sugerencias de la IA todavía sin enviar del lead (estado `sugerido`: pendientes de aprobación, retenidas o
     * programadas).
     *
     * @param Lead $lead
     *
     * @return \Illuminate\Support\Collection
     */
    private static function sugerencias_sin_enviar(Lead $lead)
    {
        return LeadMessage::query()
            ->where('lead_id', (int) $lead->id)
            ->where('sender', 'sistema')
            ->where('status', 'sugerido')
            ->where('is_followup', false)
            ->where('is_status_event', false)
            ->get();
    }

    /**
     * ¿El lead tiene alguna sugerencia de la IA sin enviar (pendiente de aprobación, retenida o programada)? Lo usa el
     * despacho de los pasos del embudo (E3): con una sugerencia en camino, el paso espera.
     *
     * @param Lead $lead
     *
     * @return bool
     */
    public static function hay_sugerencia_sin_enviar(Lead $lead): bool
    {
        return self::sugerencias_sin_enviar($lead)->isNotEmpty();
    }

    /**
     * ¿Las sugerencias sin enviar del lead cubren, juntas, TODOS los puntos dados (por ancla)?
     *
     * @param Lead                $lead
     * @param array<int, string>  $puntos Puntos debidos.
     *
     * @return bool false si no hay ninguna sugerencia sin enviar.
     */
    public static function las_sugerencias_sin_enviar_cubren(Lead $lead, array $puntos): bool
    {
        $pendientes = self::sugerencias_sin_enviar($lead);
        if ($pendientes->isEmpty() || empty($puntos)) {
            return false;
        }

        $texto = $pendientes->map(function ($mensaje) {
            return (string) $mensaje->content;
        })->implode("\n");

        foreach ($puntos as $punto) {
            if (! self::cumple_el_ancla($punto, $texto)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Deja marcado que hay un literal del paso 2 en camino para el lead. Lo llama el webhook al encolar el job.
     *
     * @param Lead $lead
     *
     * @return void
     */
    public static function marcar_literal_encolado(Lead $lead): void
    {
        Cache::put(self::CACHE_LITERAL_ENCOLADO . (int) $lead->id, 1, self::CACHE_LITERAL_ENCOLADO_SEGUNDOS);
    }

    /**
     * ¿Hay un literal del paso 2 en camino para el lead?
     *
     * @param Lead $lead
     *
     * @return bool
     */
    public static function literal_encolado(Lead $lead): bool
    {
        return Cache::has(self::CACHE_LITERAL_ENCOLADO . (int) $lead->id);
    }

    /**
     * Saca la marca de «literal en camino». Lo llama el job de las dos formas al terminar.
     *
     * @param Lead $lead
     *
     * @return void
     */
    public static function limpiar_literal_encolado(Lead $lead): void
    {
        Cache::forget(self::CACHE_LITERAL_ENCOLADO . (int) $lead->id);
    }

    /**
     * ¿Al lead se le contesta con IA ya en su PRIMER mensaje? Sí si el flujo está prendido, el lead sigue en
     * `nuevo`, su primer mensaje es una pregunta y se le deben puntos (el gate «la IA espera al segundo mensaje»
     * existe porque al primero lo contesta el onboarding, y a este no le sale ningún literal).
     *
     * @param int $lead_id
     *
     * @return bool
     */
    public static function ia_contesta_el_primer_mensaje(int $lead_id): bool
    {
        $lead = Lead::query()->find($lead_id);
        if ($lead === null || ! self::en_el_flujo($lead) || (string) $lead->status !== 'nuevo') {
            return false;
        }

        $primero = self::primer_mensaje_del_lead($lead);
        if ($primero === null || ! self::tiene_pregunta($primero)) {
            return false;
        }

        /* Modo «prueba y reunión»: el primer mensaje con pregunta recibe primero los cuatro mensajes y recién después contesta la IA; así que la IA
           responde ese primer mensaje cuando YA no se debe ninguno. */
        if (LeadPruebaYReunionService::aplica_a_lead($lead)) {
            return empty(self::puntos_debidos($lead));
        }

        return ! empty(self::puntos_debidos($lead));
    }

    // ------------------------------------------------------------------------------------------
    // Bloque para el agente
    // ------------------------------------------------------------------------------------------

    /**
     * El bloque que el agente de leads lee en cada turno con un lead dentro del flujo. Va AL FINAL del contexto,
     * en el mismo lugar que el de la oferta de la web, y lo REEMPLAZA.
     *
     * @param Lead $lead
     *
     * Con la charla prendida ({@see en_charla()}): `nuevo`, `contactado` y `calificado` reciben el bloque de la CHARLA (en lugar del
     * de las dos formas y el link) y `acepto_probar` el de ESPERANDO A JUAN; `link_enviado` sigue con el de hoy.
     *
     * @return string '' si el flujo está apagado, el lead pidió o tiene demo, tiene su prueba o está en otro
     *                estado (ahí valen el bloque «YA CREO SU PRUEBA» o el flujo de la demo de hoy).
     */
    public static function bloque_para_el_agente(Lead $lead): string
    {
        if (! self::en_el_flujo($lead)) {
            return '';
        }

        /* Modo «prueba y reunión»: su bloque reemplaza al de la charla y al de las dos formas y el link. Un lead que ya está en `acepto_probar` (de la
           charla, esperando a Juan) conserva el suyo: no se toca (D5). */
        if (LeadPruebaYReunionService::activo()) {
            if ((string) $lead->status === 'acepto_probar' && ! LeadOfertaDePruebaService::tiene_prueba($lead)) {
                return self::bloque_esperando_a_juan();
            }

            return LeadPruebaYReunionService::bloque_para_el_agente($lead);
        }

        if (! in_array((string) $lead->status, self::ESTADOS_CON_EL_BLOQUE, true) || LeadOfertaDePruebaService::tiene_prueba($lead)) {
            return '';
        }

        $hay_lugar     = self::hay_lugar_en_el_pool();
        $entregados    = self::puntos_entregados($lead);
        $debidos       = self::puntos_debidos($lead);
        $precio        = self::precio_de_implementacion();
        $link          = LeadOfertaDePruebaService::link();

        $txt = '';

        /* Lo que se le debe en ESTE turno: va primero y con el texto literal de referencia de cada punto. */
        if (! empty($debidos)) {
            $txt .= "\n\nPUNTOS OBLIGATORIOS DE ESTE TURNO (el flujo de entrada de ComercioCity; lo que sigue es obligatorio):\n"
                . "  1. Respondé PRIMERO lo que el lead preguntó, con información correcta.\n"
                . "  2. Después cubrí cada punto pendiente de abajo partiendo de su texto de referencia, adaptado para que NO repita lo que\n"
                . "     ya dijiste en tu respuesta ni lo que está en el hilo. Si tu respuesta ya cubre un punto (por ejemplo, explicaste qué es\n"
                . "     ComercioCity), no lo repitas.\n"
                . "  3. Separá los mensajes con una línea que diga solamente ---\n"
                . "  4. Las cifras salen de PRECIOS VIGENTES y se citan en fuentes_kb (\"" . PreciosVigentesSettings::FUENTE_PARA_EL_GATE . "\").\n"
                . "  Puntos pendientes:\n";

            foreach ($debidos as $punto) {
                $txt .= '  - ' . $punto . ': ' . self::frase_del_ancla($punto) . "\n"
                    . '    Texto de referencia: «' . str_replace("\n", "\n      ", self::texto_del_punto($punto)) . "»\n";
            }
        }

        /* Charla antes de la demo: el bloque de la charla reemplaza al de las dos formas y el link (el encabezado de puntos
           obligatorios de arriba, si se debe la llegada, se conserva). */
        if (self::esta_en_la_charla($lead)) {
            return $txt . ((string) $lead->status === 'acepto_probar'
                ? self::bloque_esperando_a_juan()
                : self::bloque_de_la_charla());
        }

        /* `acepto_probar` sin la charla prendida (la apagaron después del sí): el lead igual espera a Juan; el bloque de hoy le
           mandaría el link. */
        if ((string) $lead->status === 'acepto_probar') {
            return $txt . self::bloque_esperando_a_juan();
        }

        $txt .= "\n\nFLUJO DE ENTRADA (esto PISA lo que digan los bloques de arriba y los recursos sobre calificar, pasar su página u ofrecer\n"
            . "y agendar la demo):\n";

        /* Qué formas de arrancar ya recibió, con el precio vigente. */
        if (in_array('dos_formas', $entregados, true)) {
            $txt .= "  - Ya se le dio la propuesta de arranque: prueba gratis con datos de ejemplo; y, para tener sus datos cargados, la implementación que hacemos nosotros con un pago único de "
                . $precio . ". No se la repitas entera: contestá lo que pregunte.\n";
        } else {
            $txt .= "  - Todavía no se le dio la propuesta de arranque (prueba gratis con datos de ejemplo; y, para tener sus datos cargados, la\n"
                . '    implementación que hacemos nosotros con un pago único de ' . $precio . "): la manda el flujo cuando conteste.\n";
        }

        $txt .= "  - Tu objetivo es que elija cómo arrancar.\n";

        if ($hay_lugar) {
            $txt .= "  - Si dice que quiere probar o empezar: mandale el link de la prueba textual, en un mensaje corto,\n"
                . "    con estado_sugerido: \"link_enviado\". Link (copiar textual, sin cambiarle nada): " . $link . "\n";
            /* Guarda de texto: la IA ofrecía el link en vez de mandarlo («¿te paso el link?», ensayo del lead 711). La guarda
               determinista de completar_paquete lo corrige igual, pero el agente tiene que saberlo. */
            $txt .= "  - Nunca preguntes si quiere el link («¿te paso el link?»): si corresponde, mandalo directamente.\n";
        } else {
            $txt .= "  - Hoy NO hay lugar para crear pruebas nuevas: si quiere probar, NO le pases ningún link.\n"
                . "    Decile: Juan te escribe para darte el acceso. Y devolvé requiere_intervencion_humana: true con el motivo.\n";
        }

        /* «Cómo arranco» (ensayo del 26/11/2026): Martín le mandó comerciocity.com a un lead que preguntó cómo arrancar,
           en vez del link de la prueba. Es un punto aparte del de arriba (que habla de «probar») para que las frases
           concretas del lead queden nombradas. Sin lugar en el pool sigue la regla vigente: ningún link. */
        if ($hay_lugar) {
            $txt .= "  - Si dice «cómo arranco», «cómo empiezo», «me interesa», «quiero empezar» o «cómo hago» (o algo parecido): mandale el link de\n"
                . "    la prueba textual, en un mensaje corto, con estado_sugerido: \"link_enviado\". NO le mandes comerciocity.com como respuesta a\n"
                . "    eso: la página no es el camino para arrancar. Link (copiar textual, sin cambiarle nada): " . $link . "\n";
        } else {
            $txt .= "  - Si dice «cómo arranco», «cómo empiezo», «me interesa», «quiero empezar» o «cómo hago» (o algo parecido): hoy NO hay lugar,\n"
                . "    NO le pases ningún link. Decile: Juan te escribe para darte el acceso. Y devolvé requiere_intervencion_humana: true con el\n"
                . "    motivo (es lo único que le avisa a Juan). NO le mandes comerciocity.com como respuesta a eso.\n";
        }

        /* La carga (ensayo del 26/11/2026): Martín le ofreció «te doy una mano para subirlo» a quien pidió la carga gratis. Nunca una
           ayuda informal por WhatsApp. Política del 02/12/2026: la carga de sus datos es la IMPLEMENTACIÓN, que sólo se contrata (pago
           único) y la hacemos nosotros; la prueba gratis se recorre con datos de ejemplo. (El comportamiento del Excel que llega por este
           chat —tarea `lead_excel`— lo decide Lucas aparte; acá no se promete como beneficio gratuito.) La prohibición va con o sin lugar. */
        $txt .= "  - NO le ofrezcas ayuda con la carga: nada de «te doy una mano para subirlo», «te lo subo» ni «te lo cargo».\n"
            . "  - La PRUEBA gratis se recorre con datos de ejemplo. Cargar SUS datos (su lista, clientes, saldos, fotos o la configuración a su\n"
            . "    gusto) es la implementación: la hacemos nosotros, con un pago único, y la coordina Juan, no vos. NO le pidas listas, Excel ni PDF\n"
            . "    por WhatsApp. Si igual te manda su Excel por este chat, agradecele y decile que se lo pasás al equipo (no le prometas que se\n"
            . "    lo importamos gratis ni le pidas que lo suba por otro lado).\n";

        if ($hay_lugar) {
            $txt .= "  - Si pide que se lo carguen GRATIS (o si le podés cargar vos los productos): la carga de sus datos no es gratis, es la\n"
                . "    implementación: la hacemos nosotros con un pago único de " . $precio . " (puede arrancar con la mitad) y la coordina Juan.\n"
                . "    Contale que mientras tanto puede probar gratis con datos de ejemplo. Link de la prueba (copiar textual, sin cambiarle nada): " . $link . "\n";
        } else {
            /* Sin lugar no hay prueba ni video a donde mandarlo: la prohibición de ayudar con la carga sigue y, como se le
               promete que Juan escribe, se pide la intervención humana (la regla vigente de arriba para «probar»). */
            $txt .= "  - Si pide que se lo carguen GRATIS (o si le podés cargar vos los productos): hoy NO hay lugar, NO le pases ningún link ni\n"
                . "    le ofrezcas ayuda con la carga. Decile: Juan te escribe para darte el acceso; la carga de sus datos es la implementación,\n"
                . "    que hacemos nosotros con un pago único de " . $precio . ". Y devolvé requiere_intervencion_humana: true con el motivo.\n";
        }

        $txt .= "  - Si quiere que se lo carguen nosotros o pide la implementación: decile que lo llama Juan, del equipo, hoy, para contarle cómo es\n"
            . "    la implementación (la llamada no tiene costo; la implementación es un pago único de PRECIOS VIGENTES), sin pedirle hora, y\n"
            . "    devolvé estado_sugerido: \"implementacion_pedida\" JUNTO CON cita_del_si (sus palabras textuales, copiadas de su mensaje).\n"
            . "  - No le pidas hora. No le pidas datos para calificarlo más allá de lo que ya pide el flujo.\n"
            . "  - No pidas el nombre, ni cuántos trabajan, ni qué sistema usa: con el rubro alcanza.\n"
            . "  - Si pregunta precios: contestá con PRECIOS VIGENTES (citá \"" . PreciosVigentesSettings::FUENTE_PARA_EL_GATE . "\" en fuentes_kb)"
            . ($hay_lugar
                ? " y cerrá con el link de la prueba textual (estado_sugerido link_enviado).\n"
                : ".\n")
            . "  - NO le ofrezcas la demo ni una llamada, NO devuelvas agendar_demo y NO le pidas disponibilidad.\n"
            . "    SALVO que el lead pida EXPLICITAMENTE una DEMO con sus palabras (un mensaje suyo, no el texto de un botón): ahí seguí el\n"
            . "    flujo de la demo de arriba.\n"
            . "  - La prueba se crea sólo desde el link: no la crees por WhatsApp ni le pidas la contraseña.\n";

        return $txt;
    }

    /**
     * El bloque de la CHARLA ANTES DE LA DEMO: lo que el agente lee en cada turno de un lead `nuevo`, `contactado` o `calificado` con
     * la charla prendida. Reemplaza al de las dos formas y el link: no lleva el link de la prueba ni lo manda.
     *
     * 🔴 Las frases-ancla de este texto las buscan los tests (CharlaAntesDeLaDemoTest::test_bloque_de_la_charla): no se reescriben sin
     * correrlos.
     *
     * @return string
     */
    private static function bloque_de_la_charla(): string
    {
        return "\n\nCHARLA ANTES DE LA DEMO (esto PISA lo que digan los bloques de arriba y los recursos sobre la propuesta de arranque, el\n"
            . "link de la prueba, calificar y agendar la demo):\n"
            . "  - Tu objetivo NO es que arranque solo: es charlar con él, entender su negocio y, si le interesa, que acepte ver la plataforma\n"
            . "    en una demo con Juan, del equipo.\n"
            . "  - Contale brevemente cómo es ComercioCity, conectado con su rubro (una o dos frases). Si afirmás una función, citá el recurso\n"
            . "    \"posicionamiento\" en fuentes_kb.\n"
            . "  - Preguntá UNA sola cosa por mensaje, sin juntar preguntas: el tipo de negocio o rubro (si todavía no lo dijo), cuántos negocios\n"
            . "    o sucursales tiene y cuántas personas trabajan con él. Guardalo con guardar_calificacion (rubro, empleados).\n"
            . "  - Indagá AL MENOS UN dolor: preguntale qué es lo que más le cuesta hoy en el negocio (stock, precios, caja, ventas, compras…).\n"
            . "    Respondé en una frase cómo lo resuelve ComercioCity y seguí la charla; con un dolor identificado alcanza.\n"
            . "  - Recién con al menos un dolor identificado, preguntale si le gustaría ver la plataforma, con una demo de ComercioCity.\n"
            . "    Antes no se la ofrezcas.\n"
            . "  - Si dice que sí (o pide la demo, probar, el link o cómo arrancar, en un mensaje suyo posterior a tu pregunta): decile \"" . self::DEFAULT_CHARLA_AVISO_JUAN . "\"\n"
            . "    sin pedirle hora, y devolvé estado_sugerido: \"acepto_probar\" JUNTO CON cita_del_si (sus palabras textuales, copiadas de su\n"
            . "    mensaje). Sin su respuesta a tu pregunta, o con una muletilla («ah mirá qué bueno, sí sí») dentro de un mensaje largo, NO es un sí.\n"
            . "    Sumá motivo_interes (demo, llamada o implementacion) y ficha_para_juan {dolor, horario_pedido, cotizado, prometido} con lo que sepas.\n"
            . "  - El primer mensaje del lead (el texto precargado del anuncio o del botón de la web, aunque diga «quiero probar») NO es un\n"
            . "    sí: arrancá la charla.\n"
            . "  - NO le mandes el link de la prueba ni le expliques la propuesta de arranque; NO le ofrezcas la implementación ni precios por\n"
            . "    tu cuenta. La prueba la ofrece Lucas a mano después de la llamada de Juan.\n"
            . "  - Si PREGUNTA precios: contestá con PRECIOS VIGENTES (citá \"" . PreciosVigentesSettings::FUENTE_PARA_EL_GATE . "\" en fuentes_kb), sin\n"
            . "    ningún link, y retomá la charla.\n"
            . "  - Si pide que se lo carguemos nosotros (un sí explícito, no una pregunta de precio): decile que lo llama Juan, del equipo, hoy, sin\n"
            . "    pedirle hora, y devolvé estado_sugerido: \"implementacion_pedida\" con cita_del_si (sus palabras textuales).\n"
            . "  - NO le ofrezcas ayuda con la carga («te doy una mano para subirlo», «pasame tu Excel») ni le pidas la contraseña.\n"
            . "  - NO devuelvas agendar_demo ni solicita_disponibilidad: no se agenda ninguna demo por acá.\n";
    }

    /**
     * El bloque ESPERANDO A JUAN: el lead ya aceptó ver la plataforma en la charla (`acepto_probar`) y lo llama Juan.
     *
     * @return string
     */
    private static function bloque_esperando_a_juan(): string
    {
        return "\n\nESPERANDO A JUAN (este lead YA aceptó ver la plataforma; esto PISA lo que digan los bloques de arriba y los recursos):\n"
            . "  - Juan, del equipo, se va a comunicar con él para prepararle la demo de la plataforma. NO vuelvas a ofrecerle la demo.\n"
            . "  - Contestá sus dudas con información correcta y en pocas palabras; no le hagas más preguntas de calificación.\n"
            . "  - NO le mandes el link de la prueba ni le expliques la propuesta de arranque: la prueba la ofrece Lucas a mano después de\n"
            . "    la llamada.\n"
            . "  - NO cambies su estado, salvo que pida que se lo carguemos nosotros (un sí explícito): ahí decile que lo llama Juan y devolvé\n"
            . "    estado_sugerido: \"implementacion_pedida\" con cita_del_si (sus palabras textuales).\n"
            . "  - NO devuelvas agendar_demo ni solicita_disponibilidad.\n";
    }

    /**
     * La frase que tiene que aparecer en el mensaje para que el punto cuente como cubierto (el ancla, en castellano).
     *
     * @param string $punto Clave de {@see PUNTOS}.
     *
     * @return string
     */
    private static function frase_del_ancla(string $punto): string
    {
        switch ($punto) {
            case 'presentacion':
                return 'tiene que aparecer el nombre ComercioCity (presentarte como Martín, de ComercioCity).';
            case 'prueba_y_rubro':
                if (self::charla_activa()) {
                    return 'tiene que preguntar por su rubro (sin hablar de probar ni de gratis).';
                }

                return 'tiene que decir que lo puede probar gratis y preguntar por su rubro.';
            case 'dos_formas':
                return 'tiene que nombrar la prueba gratis y el pago único de ' . self::precio_de_implementacion() . '.';
            case 'pagina':
                return 'tiene que pasar la página comerciocity.com (sin ninguna ruta detrás).';
            default:
                return 'tiene que llevar el link de la prueba, textual: ' . LeadOfertaDePruebaService::link();
        }
    }

    // ------------------------------------------------------------------------------------------
    // Chequeo determinista sobre el paquete del agente
    // ------------------------------------------------------------------------------------------

    /**
     * Separa la pregunta final de un segmento que termina en «?» de lo que la precede.
     *
     * La pregunta final es la ORACIÓN que contiene el último «¿»: empieza después del último límite de oración
     * anterior a ese «¿» (un `.`, `!`, `…` o `?` seguido de espacio o salto, o un salto de línea) o al principio del
     * segmento si no hay ninguno. Así un giro antes del signo («Contame, ¿a qué se dedica tu negocio?») viaja con su
     * pregunta. `respuesta` es todo lo anterior a esa oración (sin espacios finales); si queda vacía, el segmento
     * entero es la pregunta. Sin «¿» en el segmento no se separa nada.
     *
     * @param string $segmento Último segmento de la IA, ya recortado y terminado en «?».
     *
     * @return array{respuesta: string, pregunta: string} `respuesta` queda '' cuando no hay nada antes de la oración
     *                                                    (y `pregunta` es entonces el segmento completo).
     */
    private static function separar_la_pregunta_final(string $segmento): array
    {
        $sin_separar = ['respuesta' => '', 'pregunta' => $segmento];

        /* Posición (en caracteres) del último «¿»: la pregunta final es la oración que lo contiene. */
        $signo = mb_strrpos($segmento, '¿');
        if ($signo === false) {
            return $sin_separar;
        }

        /* Lo anterior al «¿»; el último límite de oración que contiene marca dónde empieza la oración de la pregunta. */
        $antes  = mb_substr($segmento, 0, $signo);
        $inicio = 0;
        if (preg_match_all('/[.!…?](?=\s)|\R/u', $antes, $limites, PREG_OFFSET_CAPTURE) > 0) {
            $ultimo = end($limites[0]);
            /* El offset es en bytes: se pasa a caracteres y se avanza hasta después del límite. */
            $inicio = mb_strlen(substr($antes, 0, $ultimo[1])) + mb_strlen($ultimo[0]);
        }

        $respuesta = rtrim(mb_substr($segmento, 0, $inicio));
        if ($respuesta === '') {
            return $sin_separar;
        }

        return ['respuesta' => $respuesta, 'pregunta' => trim(mb_substr($segmento, $inicio))];
    }

    /**
     * ¿La oración-pregunta es por los empleados del negocio (el primer criterio del lead calificado, ronda 2)? Son los primeros siete patrones de
     * {@see PATRONES_DE_PREGUNTA_DE_CALIFICACION}; el sistema que usa y el nombre no cuentan.
     *
     * @param string $oracion
     *
     * @return bool
     */
    private static function es_pregunta_de_empleados(string $oracion): bool
    {
        $normalizada = ' ' . LeadOrigenService::normalizar($oracion) . ' ';
        foreach (array_slice(self::PATRONES_DE_PREGUNTA_DE_CALIFICACION, 0, 7) as $patron) {
            if (preg_match($patron, $normalizada) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * Clasifica una ORACIÓN que contiene una pregunta («¿…?») según lo que pide.
     *
     * Sólo mira oraciones con «¿» y un «?» posterior: una frase sin signos de pregunta nunca se toca (conservador: dejar pasar
     * una pregunta es mejor que sacar una legítima). La parte de la oración anterior al «¿» (el giro «De paso, hace un rato me
     * quedó la duda: ¿…?») viaja con ella porque la oración es la unidad.
     *
     * @param string $oracion Una oración (sin los espacios que la separan de la siguiente).
     *
     * @return string|null `calificacion` si pide solo/acompañado, cuántos son, empleados, sistema que usa o el nombre
     *                     ({@see PATRONES_DE_PREGUNTA_DE_CALIFICACION}); `oferta_link` si ofrece el link de la prueba
     *                     ({@see PATRONES_DE_OFERTA_DEL_LINK}); null en cualquier otro caso.
     */
    private static function tipo_de_oracion_de_pregunta(string $oracion): ?string
    {
        /* Sin «¿…?» no es una pregunta con la forma que se detecta. */
        $inicio = mb_strpos($oracion, '¿');
        if ($inicio === false || mb_strpos($oracion, '?', $inicio) === false) {
            return null;
        }

        /* Calificación: sobre el texto normalizado (sin tildes ni signos), como el resto de los chequeos del flujo. */
        $normalizada = ' ' . LeadOrigenService::normalizar($oracion) . ' ';
        foreach (self::PATRONES_DE_PREGUNTA_DE_CALIFICACION as $patron) {
            if (preg_match($patron, $normalizada) === 1) {
                return 'calificacion';
            }
        }

        /* Oferta del link: la oración nombra el link y lo ofrece. Va sobre minúsculas CON tildes para no confundir la oferta
           («que te pase») con una pregunta por el link ya mandado («que te pasé»). */
        $minusculas = mb_strtolower($oracion, 'UTF-8');
        if (preg_match('/(?<![\p{L}])(link|enlace)(?![\p{L}])/u', $minusculas) === 1) {
            /* Es la oferta de la PRUEBA si la nombra o si el link no lleva destino; con otro destino (la página, el video, pagar…)
               es otra oferta y no se toca. */
            $es_de_la_prueba = preg_match(self::PATRON_DE_NOMBRA_LA_PRUEBA, $normalizada) === 1
                || preg_match(self::PATRON_DE_LINK_CON_OTRO_DESTINO, $normalizada) !== 1;
            if ($es_de_la_prueba) {
                foreach (self::PATRONES_DE_OFERTA_DEL_LINK as $patron) {
                    if (preg_match($patron, $minusculas) === 1) {
                        return 'oferta_link';
                    }
                }
            }
        }

        return null;
    }

    /**
     * Aplica las guardas deterministas de preguntas sobre el mensaje del agente, ORACIÓN por oración:
     *  - Saca toda oración-pregunta de calificación ({@see PATRONES_DE_PREGUNTA_DE_CALIFICACION}).
     *  - Si `$reemplazar_link`, reemplaza la oración que ofrece el link por el texto del link, como segmento propio (`---`) en
     *    el mismo lugar; las demás ofertas del mismo mensaje se sacan (el link sale una sola vez).
     * Un segmento que queda vacío se elimina (sin `---` sueltos ni dobles). Si no hay nada que cambiar el mensaje vuelve
     * idéntico (sin retocar espacios).
     *
     * Los límites de oración son los de {@see separar_la_pregunta_final()}: `.`, `!`, `…` o `?` seguidos de espacio o salto, o
     * un salto de línea.
     *
     * @param string $mensaje          Mensaje sugerido (puede llevar segmentos separados por `---`).
     * @param bool   $reemplazar_link  true si corresponde mandar el link en vez de ofrecerlo.
     *
     * @return array{mensaje: string, cambio: bool, califico: bool, reemplazo_el_link: bool} `mensaje` puede quedar '' si todo era
     *                                    calificación; quien llama decide qué hacer con eso.
     */
    private static function limpiar_las_preguntas_del_mensaje(string $mensaje, bool $reemplazar_link, bool $modo_calificados = false): array
    {
        /* Los segmentos de salida, ya limpios. */
        $salida = [];
        /* Si se sacó alguna pregunta de calificación y si se puso el link en lugar de una oferta. */
        $califico          = false;
        $reemplazo_el_link = false;
        /* Con `$modo_calificados` (ronda 2): si se sacó una oferta del link sin reemplazarla. */
        $saco_la_oferta    = false;

        $segmentos = preg_split('/\R---\R/u', $mensaje) ?: [$mensaje];
        foreach ($segmentos as $segmento) {
            /* Oraciones y separadores alternados: [oración, separador, oración, separador, …, última oración]. */
            $partes = preg_split('/((?<=[.!…?])\s+|\R+)/u', trim($segmento), -1, PREG_SPLIT_DELIM_CAPTURE) ?: [trim($segmento)];

            /* Texto del segmento que se va armando con lo que se conserva. */
            $acumulado = '';
            /* Largo de `$acumulado` antes de la última oración conservada, si ésta termina en «:» y es la inmediata anterior. */
            $inicio_del_arranque = null;
            for ($i = 0; $i < count($partes); $i += 2) {
                $oracion   = $partes[$i];
                $separador = $partes[$i + 1] ?? '';
                $tipo      = self::tipo_de_oracion_de_pregunta($oracion);

                /* Ronda 2 (modo «prueba y reunión»): la pregunta por los empleados es el primer criterio del lead calificado y NO se saca; la oferta del
                   link se saca SIN reemplazarla por el link (Martín no lo pasa). */
                if ($modo_calificados && $tipo === 'calificacion' && self::es_pregunta_de_empleados($oracion)) {
                    $tipo = null;
                }
                if ($modo_calificados && $tipo === 'oferta_link') {
                    $saco_la_oferta = true;
                    continue;
                }

                if ($tipo === 'calificacion') {
                    $califico = true;
                    /* «Contame:» que queda huérfano al sacar la pregunta que presentaba, se saca también. */
                    if ($inicio_del_arranque !== null) {
                        $acumulado = substr($acumulado, 0, $inicio_del_arranque);
                    }
                    $inicio_del_arranque = null;

                    continue;
                }
                $inicio_del_arranque = null;

                if ($tipo === 'oferta_link' && $reemplazar_link) {
                    /* Lo anterior queda como segmento, el link va como segmento propio y lo que sigue abre otro. */
                    if (trim($acumulado) !== '') {
                        $salida[] = trim($acumulado);
                    }
                    $acumulado = '';
                    if (! $reemplazo_el_link) {
                        $salida[] = self::texto_del_punto('link_prueba');
                    }
                    $reemplazo_el_link = true;

                    continue;
                }

                if (substr(rtrim($oracion), -1) === ':') {
                    $inicio_del_arranque = strlen($acumulado);
                }
                $acumulado .= $oracion . $separador;
            }

            if (trim($acumulado) !== '') {
                $salida[] = trim($acumulado);
            }
        }

        $cambio = $califico || $reemplazo_el_link || $saco_la_oferta;

        return [
            'mensaje'           => $cambio ? implode("\n---\n", $salida) : $mensaje,
            'cambio'            => $cambio,
            'califico'          => $califico,
            'reemplazo_el_link' => $reemplazo_el_link,
            'saco_la_oferta'    => $saco_la_oferta,
        ];
    }

    /**
     * Suma una nota al `razonamiento` del paquete sin pisar lo que ya dice.
     *
     * @param array<string, mixed> $parsed Paquete del agente.
     * @param string               $nota   Nota a sumar.
     *
     * @return array<string, mixed> El paquete con la nota.
     */
    private static function sumar_nota_al_razonamiento(array $parsed, string $nota): array
    {
        $parsed['razonamiento'] = trim((string) ($parsed['razonamiento'] ?? '')) === ''
            ? $nota
            : trim((string) $parsed['razonamiento']) . ' ' . $nota;

        return $parsed;
    }

    /**
     * Completa el paquete del agente con lo que todavía se le debe al lead del flujo de entrada.
     *
     * Se llama DESPUÉS del gate de respaldo documental, y no lo destraba nunca: si el gate frenó
     * (`$gate_rechazo`), si el paquete pide intervención humana o si no hay mensaje, devuelve el paquete intacto
     * (los puntos siguen debidos y decide la persona). Si no, por cada punto debido cuya ancla no aparece en
     * `mensaje_sugerido` agrega `"\n---\n"` y el texto literal, en el orden de {@see PUNTOS}, y deja asentado en
     * `razonamiento` «Flujo de entrada: se agregaron <puntos>».
     *
     * CHARLA ({@see esta_en_la_charla()}): corren primero las guardas de la charla ({@see aplicar_las_guardas_de_la_charla()}: el pedido
     * de demo es el sí, la validación del sí, el aviso de Juan y el link retenido) y NO corren las dos guardas por oración de abajo:
     * Lucas pidió justamente preguntar empleados y negocios, y el link no se manda ni se ofrece.
     *
     * ANTES de calcular la pregunta final y los puntos debidos, y sólo para el lead al que el flujo le oculta la demo
     * ({@see oculta_la_demo()}) y no está en la charla, corren dos guardas por ORACIÓN-pregunta (misión martin-link-directo, ensayo del lead 711): se
     * saca toda pregunta de calificación y, con lugar en el pool, la oferta del link («¿te paso el link?») se reemplaza por el
     * link. Así el resto del método trabaja sobre el mensaje ya limpio. Si la limpieza deja el mensaje vacío, queda lo que se
     * debe; si no se debe nada, el paquete sale intacto (nunca un `mensaje_sugerido` vacío).
     *
     * @param Lead                 $lead
     * @param array<string, mixed> $parsed       Paquete del agente.
     * @param bool                 $gate_rechazo true si el gate de respaldo frenó el paquete.
     *
     * @return array<string, mixed> El paquete, completado o intacto.
     */
    public static function completar_paquete(Lead $lead, array $parsed, bool $gate_rechazo): array
    {
        /* Un estado del embudo no retrocede (DECISIONES-E2 punto 9): vale también si el gate frenó el paquete. */
        if (isset($parsed['estado_sugerido'])) {
            $parsed['estado_sugerido'] = self::estado_sin_retroceso($lead, (string) $parsed['estado_sugerido']);
        }

        /* Ronda 8: nunca se le sugiere a un lead vender sin facturar ni elegir qué facturar (el prompt lo dice y el modelo a veces no lo
           respeta, Omar #2556). Va primero: vale para todo mensaje, esté o no en la charla. */
        $parsed = self::sin_facturacion_optativa($parsed, self::el_lead_habla_de_facturar($lead));

        /* Modo «prueba y reunión»: sin demo, sin «acepto probar» y sin Juan; y la reunión con Lucas. Va antes que las guardas de la charla (que con este
           modo prendido no corren: `charla_activa()` da false). */
        if (LeadPruebaYReunionService::activo() && self::en_el_flujo($lead)) {
            $derivado = $gate_rechazo || ! empty($parsed['requiere_intervencion_humana']);
            $parsed   = LeadPruebaYReunionService::aplicar_las_guardas($lead, $parsed, $derivado);
        }

        /* Charla antes de la demo: las guardas deterministas del sí y del link. Corren aunque el gate haya frenado el paquete o pida
           intervención humana (salvo el aviso de Juan, que no le agrega texto a un paquete derivado). */
        $en_la_charla = self::esta_en_la_charla($lead);

        /* El sí no existe fuera de la charla (interruptor apagado o lead fuera del flujo): sin esto el camino genérico aplicaría el
           `acepto_probar` al enviar sin validar los 2 mensajes. El estado vuelve al actual, salvo que el lead ya esté en `acepto_probar`. */
        if (! $en_la_charla && trim((string) ($parsed['estado_sugerido'] ?? '')) === 'acepto_probar' && (string) $lead->status !== 'acepto_probar') {
            $parsed['estado_sugerido'] = (string) $lead->status;
            $parsed = self::sumar_nota_al_razonamiento($parsed, 'Charla: acepto_probar no aplica (el lead no está en la charla).');
        }

        if ($en_la_charla) {
            $derivado = $gate_rechazo || ! empty($parsed['requiere_intervencion_humana']);
            $parsed   = self::aplicar_las_guardas_de_la_charla($lead, $parsed, ! $derivado);
        }

        /* Fuera de la charla (interruptor apagado o lead del flujo del link) el sí también tiene que ser explícito (U4). */
        if (! $en_la_charla) {
            $parsed = self::exigir_el_si_explicito($lead, $parsed);
        }

        /* Ronda 5: no se le promete a nadie que Juan lo contacta si nada lo respalda. Corre también con el paquete derivado a una persona. */
        $parsed = self::sin_promesa_sin_respaldo($lead, $parsed);

        /* Ronda 9 (Omar #2614): a un lead escalado a una persona que no pasa a Juan en este turno no se le nombra a Juan. */
        $parsed = self::sin_juan_para_un_escalado($lead, $parsed);

        if ($gate_rechazo || ! empty($parsed['requiere_intervencion_humana'])) {
            return $parsed;
        }

        $mensaje = isset($parsed['mensaje_sugerido']) ? trim((string) $parsed['mensaje_sugerido']) : '';
        if ($mensaje === '') {
            return $parsed;
        }

        /* Ronda 9 (Hugo #2620): si Martín promete escribirle en un momento concreto, queda un compromiso `escribir` que lo cumple. */
        app(LeadCompromisoService::class)->crear_desde_la_promesa_de_escribir($lead, $mensaje);

        /* Ronda 8 (Seba #2548): el lead mandó una planilla y todavía no tiene su prueba: el mensaje tiene que llevar el link (el mismo
           que usa el flujo, no uno escrito acá). */
        if (strpos($mensaje, LeadOfertaDePruebaService::link()) === false
            && ! LeadPruebaYReunionService::activo() /* ronda 2: con el modo prendido Martín no pasa el link */
            && ! LeadOfertaDePruebaService::tiene_prueba($lead)
            && self::es_lead_de_venta($lead)
            && ! self::ya_se_le_paso_el_link($lead)
            && LeadExcelRecibidoService::lead_mando_una_planilla($lead)) {
            $parsed['mensaje_sugerido'] = $mensaje . "\n---\nMientras tanto podés crear tu prueba gratis desde acá: " . LeadOfertaDePruebaService::link();
            $mensaje = trim((string) $parsed['mensaje_sugerido']);
        }

        /* Guardas de preguntas (CA1/CA3): el paquete de partida se guarda para devolverlo intacto si la limpieza deja todo vacío
           y no hay nada que agregar. */
        $parsed_sin_limpiar = $parsed;
        $se_limpio          = false;
        if (! $en_la_charla && self::oculta_la_demo($lead)) {
            /* El link se manda en vez de ofrecerlo sólo si corresponde: la IA no sugiere un estado de otro camino (implementación
               pedida, demo: ahí no se pisa), oferta activa, sin prueba, lugar en el pool y el mensaje todavía no lo trae. Sin lugar el bloque ya le dice otra cosa a la IA y no se toca. */
            $estado_de_la_ia = trim((string) ($parsed['estado_sugerido'] ?? ''));
            $reemplazar_link = in_array($estado_de_la_ia, self::ESTADOS_SUGERIDOS_DEL_CAMINO_DE_LA_PRUEBA, true)
                && LeadOfertaDePruebaService::activa()
                && ! LeadOfertaDePruebaService::tiene_prueba($lead)
                && self::hay_lugar_en_el_pool()
                && ! LeadPruebaYReunionService::activo() /* ronda 2: con el modo prendido la oferta del link no se convierte en link */
                && ! self::cumple_el_ancla('link_prueba', $mensaje);

            $limpieza = self::limpiar_las_preguntas_del_mensaje($mensaje, $reemplazar_link, LeadPruebaYReunionService::activo());
            if ($limpieza['cambio']) {
                $se_limpio = true;
                $mensaje   = trim($limpieza['mensaje']);
                if ($limpieza['califico']) {
                    $parsed = self::sumar_nota_al_razonamiento($parsed, 'Flujo de entrada: se sacó una pregunta de calificación.');
                }
                if (! empty($limpieza['saco_la_oferta'])) {
                    $parsed = self::sumar_nota_al_razonamiento($parsed, 'Flujo de entrada: se sacó la oferta del link (Martín no pasa el link de la prueba).');
                }
                if ($limpieza['reemplazo_el_link']) {
                    $parsed = self::sumar_nota_al_razonamiento($parsed, 'Flujo de entrada: se reemplazó la oferta del link por el link.');
                    $parsed['estado_sugerido'] = self::estado_sin_retroceso($lead, 'link_enviado');
                }
                /* El mensaje vacío no se escribe: de acá en más `$mensaje` vale '' y el paquete de salida lo arma lo debido. */
                if ($mensaje !== '') {
                    $parsed['mensaje_sugerido'] = $mensaje;
                }
            }
        }

        /* Si el último mensaje (segmento separado por `---`) de la IA termina en pregunta, esa pregunta tiene que seguir
           siendo lo último que lee el lead: los puntos que agrega el flujo van ANTES de ella y no detrás («pregunta →
           dos formas → página», ensayo 707). Sin pregunta final, los puntos van al final como siempre. */
        $segmentos      = preg_split('/\R---\R/u', $mensaje) ?: [$mensaje];
        $pregunta_final = trim((string) end($segmentos));
        $texto_base     = $mensaje;
        if (substr($pregunta_final, -1) === '?') {
            array_pop($segmentos);

            /* Si la pregunta viene pegada al final de una respuesta del mismo segmento («…todo en un solo lugar. ¿A qué se
               dedica tu negocio?»), se separa: la respuesta se queda donde estaba y sólo la pregunta pasa detrás de los
               puntos. Si no se puede aislar con seguridad, el segmento entero sigue siendo «la pregunta» (orden de antes). */
            $partes_de_la_pregunta = self::separar_la_pregunta_final($pregunta_final);
            if ($partes_de_la_pregunta['respuesta'] !== '') {
                $segmentos[]    = $partes_de_la_pregunta['respuesta'];
                $pregunta_final = $partes_de_la_pregunta['pregunta'];
            }
            $texto_base = trim(implode("\n---\n", array_map('trim', $segmentos)));
        } else {
            $pregunta_final = '';
        }

        /* Los textos de los puntos que faltan, cada uno con su separador por delante. */
        $agregados = [];
        $nuevos    = '';
        foreach (self::puntos_debidos($lead) as $punto) {
            if (self::cumple_el_ancla($punto, $mensaje)) {
                continue;
            }
            $nuevos     .= "\n---\n" . self::texto_del_punto($punto);
            $agregados[] = $punto;
        }

        if (empty($agregados)) {
            /* Sin nada que agregar: si la limpieza vació el mensaje no se limpia (nunca un mensaje vacío). */
            return $mensaje === '' && $se_limpio ? $parsed_sin_limpiar : $parsed;
        }

        /* Sin texto antes de la pregunta (la IA sólo preguntó) se saca el primer separador para no empezar con `---`. */
        $mensaje = $texto_base . $nuevos;
        if ($texto_base === '') {
            $mensaje = ltrim($nuevos, "\n-");
        }
        if ($pregunta_final !== '') {
            $mensaje .= "\n---\n" . $pregunta_final;
        }

        $parsed['mensaje_sugerido'] = $mensaje;

        return self::sumar_nota_al_razonamiento($parsed, 'Flujo de entrada: se agregaron ' . implode(', ', $agregados));
    }

    // ------------------------------------------------------------------------------------------
    // Guardas de la charla antes de la demo
    // ------------------------------------------------------------------------------------------

    /**
     * El aviso «te va a llamar Juan» que se agrega al mensaje del sí si la IA no nombró a Juan: el guardado en
     * {@see KEY_CHARLA_AVISO_JUAN} o {@see DEFAULT_CHARLA_AVISO_JUAN}.
     *
     * @return string
     */
    public static function texto_aviso_juan(): string
    {
        return self::texto_guardado_o_por_defecto(self::KEY_CHARLA_AVISO_JUAN, self::DEFAULT_CHARLA_AVISO_JUAN);
    }

    /**
     * ¿Vale el «sí» de la charla para este lead? Sí si está en modo charla, en `nuevo`, `contactado` o `calificado` (todavía no pasó a
     * Juan ni a la prueba), no tiene su prueba y escribió al menos {@see MENSAJES_MINIMOS_PARA_ACEPTAR} mensajes: el primero es el
     * texto precargado del anuncio o del botón («Hola, quiero probar ComercioCity»), que NO es un sí (D7 del plan).
     *
     * @param Lead $lead
     *
     * @return bool
     */
    public static function puede_aceptar_probar(Lead $lead): bool
    {
        return self::motivo_de_que_no_puede_aceptar_probar($lead) === null;
    }

    /**
     * Por qué el «sí» NO vale para el lead, en una frase corta para el razonamiento del paquete.
     *
     * @param Lead $lead
     *
     * @return string|null null si el sí vale.
     */
    private static function motivo_de_que_no_puede_aceptar_probar(Lead $lead): ?string
    {
        if (! self::en_charla($lead)) {
            return 'el lead no está en la charla';
        }
        if (! in_array((string) $lead->status, self::ESTADOS_QUE_PUEDEN_ACEPTAR_PROBAR, true)) {
            return 'el lead está en "' . (string) $lead->status . '"';
        }
        if (LeadOfertaDePruebaService::tiene_prueba($lead)) {
            return 'el lead ya tiene su prueba';
        }

        /* Cuántos mensajes escribió el lead: con uno solo, es el texto precargado. */
        $mensajes_del_lead = LeadMessage::query()
            ->where('lead_id', (int) $lead->id)
            ->where('sender', 'lead')
            ->where('is_status_event', false)
            ->count();
        if ($mensajes_del_lead < self::MENSAJES_MINIMOS_PARA_ACEPTAR) {
            return 'el lead escribió sólo ' . $mensajes_del_lead . ' mensaje (el primero es el texto precargado, no un sí)';
        }

        return null;
    }

    /**
     * Las guardas deterministas de la charla sobre el paquete del agente (PLAN §2.5, puntos 2 a 5; el 1 —estado sin retroceso— ya
     * corrió). Sólo se llama con el lead en la charla ({@see esta_en_la_charla()}).
     *
     *  2. Demo = sí: un `estado_sugerido` `solicita_disponibilidad` (el lead pidió la demo) se toma como el sí: pasa a
     *     `acepto_probar` y se borran `agendar_demo` y `solicita_disponibilidad` para que no haya segunda llamada de horarios.
     *  3. Validación del sí: `acepto_probar` sólo vale si {@see puede_aceptar_probar()}; si no, el estado vuelve al actual y se anota por qué.
     *  4. Aviso de Juan: al entrar a `acepto_probar` y sin «Juan» en el mensaje, se agrega {@see texto_aviso_juan()} como último segmento.
     *  5. Link prohibido: un mensaje con el link de la prueba queda retenido (`requiere_verificacion`) para que lo decida Lucas; el texto
     *     no se reescribe.
     *
     * @param Lead                 $lead
     * @param array<string, mixed> $parsed         Paquete del agente.
     * @param bool                 $puede_agregar  false = paquete derivado a una persona: no se le agrega el aviso de Juan.
     *
     * @return array<string, mixed> El paquete con las guardas aplicadas.
     */
    private static function aplicar_las_guardas_de_la_charla(Lead $lead, array $parsed, bool $puede_agregar): array
    {
        $actual = (string) $lead->status;

        /* Estado que sugiere el agente, ya sin retroceso ('' si no sugirió ninguno). */
        $sugerido = trim((string) ($parsed['estado_sugerido'] ?? ''));

        /* 2. Pedir o agendar la demo, de la forma que sea, es el sí de la charla: no se agenda nada. Las formas: el estado
           `solicita_disponibilidad` o `demo_agendada`, el booleano `solicita_disponibilidad`, `agendar_demo` y `cancelar_demo`. Cualquiera
           de ellas dispararía en `LeadAiService` la segunda llamada de horarios, que no pasa por acá, o agendaría sola con la demo directa;
           por eso se borran todas y el paquete queda como un sí. El lead del flujo no tiene demo asignada, así que `cancelar_demo` no tiene
           nada que cancelar. */
        $pidio_la_demo = in_array($sugerido, ['solicita_disponibilidad', 'demo_agendada'], true)
            || ! empty($parsed['solicita_disponibilidad'])
            || ! empty($parsed['agendar_demo'])
            || ! empty($parsed['cancelar_demo']);
        if ($pidio_la_demo && in_array($actual, self::ESTADOS_DE_LA_CHARLA, true)) {
            $sugerido                   = 'acepto_probar';
            $parsed['estado_sugerido']  = 'acepto_probar';
            unset($parsed['agendar_demo'], $parsed['cancelar_demo']);
            $parsed['solicita_disponibilidad'] = false;
            $parsed = self::sumar_nota_al_razonamiento($parsed, 'Charla: el pedido de demo se toma como sí; lo llama Juan.');
        }

        /* 3. El sí sólo vale con la charla hecha: si no vale, el estado vuelve al actual. Un lead que ya está en `acepto_probar` queda ahí. */
        if ($sugerido === 'acepto_probar' && $actual !== 'acepto_probar') {
            $motivo = self::motivo_de_que_no_puede_aceptar_probar($lead);
            if ($motivo !== null) {
                $parsed['estado_sugerido'] = $actual;
                $sugerido                  = $actual;
                $parsed = self::sumar_nota_al_razonamiento($parsed, 'Charla: acepto_probar no aplica (' . $motivo . ').');
                $parsed = self::sin_promesa_de_juan($parsed, 'acepto_probar');
            }
        }

        /* 3b. Un sí EXPLÍCITO (29/11/2026): a `acepto_probar` o `implementacion_pedida` sólo se pasa con la cita literal del lead. */
        $parsed   = self::exigir_el_si_explicito($lead, $parsed);
        $sugerido = trim((string) ($parsed['estado_sugerido'] ?? ''));

        /* Mensaje del paquete, para las dos guardas que siguen. */
        $mensaje = isset($parsed['mensaje_sugerido']) ? trim((string) $parsed['mensaje_sugerido']) : '';

        /* 4. Aviso de Juan: sólo al ENTRAR a `acepto_probar` (un lead que ya estaba no lo recibe de nuevo en cada turno). */
        if ($puede_agregar && $sugerido === 'acepto_probar' && $actual !== 'acepto_probar') {
            /* Ronda 5: el aviso fijo sale UNA vez y reemplaza lo que el modelo ya haya prometido de Juan (ver con_el_aviso_de_juan()). */
            $parsed  = self::con_el_aviso_de_juan($parsed);
            $mensaje = trim((string) $parsed['mensaje_sugerido']);
        }

        /* 5. El link de la prueba no se manda solo en la charla: la prueba la ofrece Lucas a mano. El paquete queda retenido.
           🔴 29/11/2026 (Lucas: ningún mensaje a un lead espera su confirmación; pedir el link ya es un sí): con el envío sin aprobación
           prendido el mensaje con el link sale como cualquier otro. Con el interruptor apagado queda retenido como antes. */
        if (! LeadEnvioSinAprobacion::activo() && $mensaje !== '' && strpos($mensaje, LeadOfertaDePruebaService::link()) !== false) {
            $parsed['requiere_verificacion'] = true;
            $parsed = self::sumar_nota_al_razonamiento($parsed, 'Charla: el mensaje lleva el link de la prueba; lo decide Lucas.');
        }

        return $parsed;
    }

    /**
     * Si el paquete sugiere pasar a `acepto_probar` o `implementacion_pedida` y el lead NO dio un sí explícito, el estado vuelve al actual.
     *
     * Misión simulacion-embudo-perfiles (U4): casos Rubén, Graciela y Valeria de la simulación del 28/11.
     *
     * @param Lead                 $lead
     * @param array<string, mixed> $parsed Paquete del agente.
     *
     * @return array<string, mixed> El paquete, con el estado devuelto al actual y una nota si el sí no valía.
     */
    private static function exigir_el_si_explicito(Lead $lead, array $parsed): array
    {
        $sugerido = trim((string) ($parsed['estado_sugerido'] ?? ''));
        if (! in_array($sugerido, ['acepto_probar', 'implementacion_pedida'], true) || $sugerido === (string) $lead->status) {
            return $parsed;
        }

        $motivo = self::validar_si_explicito($lead, $parsed);
        if ($motivo === null) {
            return $parsed;
        }

        $parsed['estado_sugerido'] = (string) $lead->status;
        $parsed = self::sin_promesa_de_juan($parsed, $sugerido);

        return self::sumar_nota_al_razonamiento($parsed, 'Charla: ' . $sugerido . ' no aplica (' . $motivo . ').');
    }

    /**
     * Si el sí se rechazó, el mensaje que sale no puede prometer que Juan lo llama o lo contacta (el lead no pasó a Juan: nadie lo va a
     * llamar). Cada oración afirmativa que nombra a Juan con un verbo de contacto se reemplaza por una pregunta de confirmación (una
     * sola, en el lugar de la primera promesa); las oraciones que ya son preguntas se respetan y, si ya hay una pregunta sobre Juan, no
     * se agrega otra.
     *
     * @param array<string, mixed> $parsed   Paquete del agente (con el estado ya devuelto al actual).
     * @param string               $sugerido Estado que se rechazó: `acepto_probar` o `implementacion_pedida`.
     *
     * @return array<string, mixed> El paquete con el mensaje sin la promesa.
     */
    private static function sin_promesa_de_juan(array $parsed, string $sugerido): array
    {
        $mensaje = isset($parsed['mensaje_sugerido']) ? (string) $parsed['mensaje_sugerido'] : '';
        if ($mensaje === '' || stripos($mensaje, 'juan') === false) {
            return $parsed;
        }

        $pregunta = $sugerido === 'implementacion_pedida'
            ? self::CONFIRMACION_DE_JUAN_PARA_LA_IMPLEMENTACION
            : self::CONFIRMACION_DE_JUAN_PARA_LA_DEMO;

        $es_promesa = function (string $oracion): bool {
            return self::es_promesa_de_contacto($oracion);
        };

        $ya_pregunta = false;
        $hubo_promesa = false;
        $segmentos = [];
        foreach (preg_split('/\n---\n/u', $mensaje) as $segmento) {
            $oraciones = preg_split('/(?<=[.!?])\s+/u', trim($segmento));
            $nuevas    = [];
            $quitada   = false;
            foreach ($oraciones as $oracion) {
                if ($es_promesa($oracion)) {
                    $hubo_promesa = true;
                    $quitada      = true;
                    if (! $ya_pregunta) {
                        $nuevas[]    = $pregunta;
                        $ya_pregunta = true;
                    }
                    continue;
                }
                /* Ronda 7: el fragmento en minúscula que seguía a la promesa quitada se va; si no seguía a nada, se capitaliza. */
                if ($oracion !== '' && preg_match('/^\p{Ll}/u', $oracion) === 1) {
                    if ($quitada) {
                        continue;
                    }
                    $oracion = mb_strtoupper(mb_substr($oracion, 0, 1)) . mb_substr($oracion, 1);
                } else {
                    $quitada = false;
                }
                if (stripos($oracion, 'juan') !== false && strpos($oracion, '?') !== false) {
                    $ya_pregunta = true;
                }
                $nuevas[] = $oracion;
            }
            $texto = trim(implode(' ', $nuevas));
            if ($texto !== '') {
                $segmentos[] = $texto;
            }
        }

        if (! $hubo_promesa) {
            return $parsed;
        }

        $parsed['mensaje_sugerido'] = implode("\n---\n", $segmentos);

        return self::sumar_nota_al_razonamiento($parsed, 'Charla: se sacó la promesa de que Juan lo llama (el sí no valió); se le pregunta.');
    }

    /**
     * Las oraciones de un segmento sin las que cumplen `$quitar`, recompuestas (ronda 7, «Perfecto, Vale. así lo ves con calma…»).
     *
     * Una oración que empieza en minúscula justo después de una que se quitó era la continuación de lo quitado: es un fragmento y se va
     * (con las que le sigan en minúscula). Una que empieza en minúscula sin haber quitado nada antes, se capitaliza.
     *
     * @param string   $segmento Segmento (una burbuja) del mensaje.
     * @param callable $quitar   Recibe la oración y devuelve true si hay que sacarla.
     *
     * @return array<int, string> Las oraciones que quedan.
     */
    private static function oraciones_sin(string $segmento, callable $quitar): array
    {
        $quedan  = [];
        $quitada = false;
        foreach (preg_split('/(?<=[.!?])\s+/u', $segmento) as $oracion) {
            if ($oracion === '') {
                continue;
            }
            if ($quitar($oracion)) {
                $quitada = true;
                continue;
            }
            if (preg_match('/^\p{Ll}/u', $oracion) === 1) {
                if ($quitada) {
                    continue;
                }
                $oracion = mb_strtoupper(mb_substr($oracion, 0, 1)) . mb_substr($oracion, 1);
            } else {
                $quitada = false;
            }
            $quedan[] = $oracion;
        }

        return $quedan;
    }

    /** Lo que se le dice a un lead en lugar de sugerirle que venda sin facturar o que elija qué facturar. */
    public const FRASE_DE_FACTURACION = 'El sistema emite la factura electrónica (ARCA) de lo que vendés; cómo organizar tu facturación lo ves con tu contador.';

    /**
     * Quita las oraciones que nombran a Juan cuando el lead está escalado con motivo y el paquete no lo pasa a Juan (ronda 9).
     * Recompone como las demás guardas (sin fragmentos en minúscula) y nunca deja el mensaje vacío.
     *
     * @param Lead                 $lead
     * @param array<string, mixed> $parsed Paquete del agente.
     *
     * @return array<string, mixed>
     */
    private static function sin_juan_para_un_escalado(Lead $lead, array $parsed): array
    {
        $mensaje = isset($parsed['mensaje_sugerido']) ? (string) $parsed['mensaje_sugerido'] : '';
        if ($mensaje === '' || stripos($mensaje, 'juan') === false || ! LeadEmbudoSeguimientosService::esta_escalado_con_motivo($lead)) {
            return $parsed;
        }
        if (in_array(trim((string) ($parsed['estado_sugerido'] ?? '')), ['acepto_probar', 'implementacion_pedida', 'solicita_disponibilidad', 'demo_agendada'], true)) {
            return $parsed;
        }

        /* ¿El lead se llama Juan? Entonces «Juan» suelto es él: sólo se quitan las frases de contacto explícitas sobre el del equipo. */
        $nombre_del_lead = LeadPidePersonaDetector::normalizar((string) $lead->contact_name);
        $lead_es_juan    = preg_match('/\bjuan(?:a)?\b/u', $nombre_del_lead) === 1;

        /* Una oración nombra al Juan del equipo si tiene `juan` (no «San Juan», no el nombre del lead) y un verbo de contacto. */
        $nombra_a_juan = function (string $oracion) use ($lead_es_juan): bool {
            if (preg_match('/(?<!san\s)\bjuan\b/iu', $oracion) !== 1) {
                return false;
            }
            if ($lead_es_juan) {
                return preg_match('/\bjuan\b,?\s+del\s+equipo|\bjuan\s+te\s+(?:llama|escribe|contacta)/iu', $oracion) === 1;
            }

            return preg_match('/\b(?:llam|escrib|contact|comunic|revis|prepar|arma)\w*|\bve\b|\bmira\w*/iu', $oracion) === 1;
        };

        $segmentos = [];
        $quito     = false;
        foreach (preg_split('/\n---\n/u', $mensaje) as $segmento) {
            $nuevas  = [];
            $quitada = false;
            foreach (preg_split('/(?<=[.!?])\s+/u', trim($segmento)) as $oracion) {
                if ($oracion === '') {
                    continue;
                }
                if ($nombra_a_juan($oracion)) {
                    $quitada = true;
                    $quito   = true;
                    continue;
                }
                /* Un pronombre sin referente («Él te escribe hoy») o un fragmento en minúscula («y te cuenta los precios») tras lo quitado
                   se va con ello (misma recomposición que oraciones_sin()). */
                if ($quitada && (preg_match('/^(?:él|ella|ellos)\b/iu', $oracion) === 1 || preg_match('/^\p{Ll}/u', $oracion) === 1)) {
                    continue;
                }
                $quitada   = false;
                $nuevas[]  = $oracion;
            }
            $texto = trim(implode(' ', $nuevas));
            if ($texto !== '') {
                $segmentos[] = $texto;
            }
        }
        if (! $quito) {
            return $parsed;
        }
        if ($segmentos === []) {
            $segmentos[] = LeadAiService::FRASE_PERSONA;
        }

        $parsed['mensaje_sugerido'] = implode("\n---\n", $segmentos);

        return self::sumar_nota_al_razonamiento($parsed, 'Escalado: se sacó lo que nombraba a Juan (el lead espera a una persona del equipo).');
    }

    /**
     * ¿Es un lead de ventas? No lo es si salió del embudo (cliente con un reclamo de soporte), si su número es de un cliente o si está
     * escalado a una persona con motivo.
     *
     * @param Lead $lead
     *
     * @return bool
     */
    private static function es_lead_de_venta(Lead $lead): bool
    {
        return trim((string) $lead->fuera_del_embudo_motivo) === ''
            && ! LeadEmbudoSeguimientosService::esta_escalado_con_motivo($lead)
            && ! (new ClientPhoneDirectory())->es_lead_de_un_cliente($lead);
    }

    /**
     * ¿Ya hay un mensaje del agente (enviado o sugerido) con el link de la prueba? El link por planilla sale una sola vez por lead.
     *
     * @param Lead $lead
     *
     * @return bool
     */
    private static function ya_se_le_paso_el_link(Lead $lead): bool
    {
        return LeadMessage::query()
            ->where('lead_id', (int) $lead->id)->where('sender', 'sistema')->where('is_status_event', false)
            ->whereIn('status', ['enviado', 'sugerido'])
            ->where('content', 'like', '%' . LeadOfertaDePruebaService::link() . '%')
            ->exists();
    }

    /**
     * ¿Lo último que escribió el lead habla de facturar?
     *
     * @param Lead $lead
     *
     * @return bool
     */
    private static function el_lead_habla_de_facturar(Lead $lead): bool
    {
        $ultimo = LeadMessage::query()->where('lead_id', (int) $lead->id)->where('sender', 'lead')->where('is_status_event', false)->orderByDesc('id')->value('content');

        return strpos(LeadPidePersonaDetector::normalizar((string) $ultimo), 'factur') !== false;
    }

    /**
     * Reemplaza por {@see FRASE_DE_FACTURACION} las oraciones que sugieren vender sin facturar o elegir qué facturar (Omar #2556, Diego
     * #2604, Omar #2614).
     *
     * Trabaja por LÍNEA y, dentro de cada línea, por oración: conserva los saltos de línea, las viñetas y la puntuación del resto. Una
     * oración se reemplaza sólo si junta «factur» con una marca de elección u omisión («no tenés que facturar», «factura lo que vos
     * decidas», «sólo si querés», «elegís qué ventas facturar», «sin facturar», «control interno», «la cargás como remito», «lo manejás
     * vos» hablando de facturar), salvo «ninguna venta sin facturar» y parecidos. La frase fija sale UNA vez, en el lugar de la primera
     * oración reemplazada; las demás se quitan. Una pregunta con la marca también se reemplaza (la frase no lleva signo de pregunta). Nunca
     * queda el mensaje vacío: la frase siempre está.
     *
     * @param array<string, mixed> $parsed            Paquete del agente.
     * @param bool                 $habla_de_facturar true si lo último que escribió el lead habla de facturar (para «eso lo manejás vos»).
     *
     * @return array<string, mixed> El paquete, con el texto corregido si hacía falta.
     */
    public static function sin_facturacion_optativa(array $parsed, bool $habla_de_facturar = false): array
    {
        $mensaje = isset($parsed['mensaje_sugerido']) ? (string) $parsed['mensaje_sugerido'] : '';
        if ($mensaje === '') {
            return $parsed;
        }

        $es_eleccion = function (string $oracion) use ($habla_de_facturar): bool {
            $limpio = LeadPidePersonaDetector::normalizar($oracion);
            $factura = strpos($limpio, 'factur') !== false;

            /* Lo que no es sugerir no facturar: «ninguna venta sin facturar», «nada queda sin facturar». */
            if (preg_match('/\bninguna\s+venta\s+sin\s+factur|\bnada\s+(?:queda\s+)?sin\s+factur|\bni\s+una\s+(?:venta\s+)?sin\s+factur/u', $limpio) === 1) {
                return false;
            }
            /* Ronda 10: «remito … en vez de» sólo cuenta si la MISMA oración habla de facturar (un remito en el reparto no es no facturar). */
            if (preg_match('/\bremito\b.{0,40}\b(?:en\s+vez\s+de|en\s+lugar\s+de)\b/u', $limpio) === 1 && $factura) {
                return true;
            }
            if (preg_match('/\bcargas\s+como\s+remito\b/u', $limpio) === 1) {
                return true;
            }
            if (preg_match('/\blo\s+manejas\s+vos\b/u', $limpio) === 1) {
                return $factura || $habla_de_facturar;
            }
            if (! $factura) {
                return false;
            }

            return preg_match('/\bno\s+(?:tenes\s+que|hace\s+falta|es\s+obligatorio)\b.{0,40}\bfactur|\bfactur\w*\b.{0,60}\b(?:lo\s+que|las\s+que|los\s+que)\s+(?:vos\s+)?(?:decid|eleg|quer)|\bsolo\s+si\s+quer|\beleg\w*\s+que\b.{0,30}\bfactur|\bsin\s+factur(?:a|ar)\b|\bcontrol\s+interno\b|\bno\s+quer\w+\s+factur|\bpodes\s+no\s+factur|\bque\s+factur\w+\s+y\s+que\s+no\b|\bno\s+le\s+pones\s+punto\s+de\s+venta/u', $limpio) === 1;
        };

        $hubo   = false;
        $puesta = false;
        $lineas = [];
        foreach (preg_split('/\R/u', $mensaje) as $linea) {
            if (trim($linea) === '') {
                $lineas[] = $linea;
                continue;
            }

            /* La viñeta o el número del renglón se conservan aparte. */
            $prefijo = '';
            if (preg_match('/^(\s*(?:[-*•]|\d+[.)])\s+)(.*)$/u', $linea, $partes) === 1) {
                $prefijo = $partes[1];
                $linea   = $partes[2];
            }

            $nuevas = [];
            foreach (preg_split('/(?<=[.!?])\s+/u', trim($linea)) as $oracion) {
                if ($oracion !== '' && $es_eleccion($oracion)) {
                    $hubo = true;
                    if (! $puesta) {
                        $nuevas[] = self::FRASE_DE_FACTURACION;
                        $puesta   = true;
                    }
                    continue;
                }
                $nuevas[] = $oracion;
            }

            /* Un renglón que quedó sin nada se quita; el resto conserva su viñeta. */
            if ($nuevas !== []) {
                $lineas[] = $prefijo . implode(' ', $nuevas);
            }
        }

        if (! $hubo) {
            return $parsed;
        }

        $parsed['mensaje_sugerido'] = implode("\n", $lineas);

        return self::sumar_nota_al_razonamiento($parsed, 'Facturación: se reemplazó una oración que sugería vender sin facturar.');
    }

    /**
     * ¿La oración promete que Juan va a contactar al lead o a mostrarle algo? Nombra a Juan junto a un verbo de contacto o de muestra y
     * NO es una pregunta.
     *
     * @param string $oracion
     *
     * @return bool
     */
    private static function es_promesa_de_contacto(string $oracion): bool
    {
        if (strpos($oracion, '?') !== false || strpos($oracion, '¿') !== false) {
            return false;
        }

        return preg_match('/\bjuan\b/iu', $oracion) === 1
            && preg_match('/(llam|comunic|contact|escrib|muestr|prepar|coordin|va\s+a\s+ver|se\s+pone|te\s+va\s+a)/iu', $oracion) === 1;
    }

    /**
     * ¿La oración le pasa al lead la tarea de coordinar con Juan («cuando te escriba, contale que…», «arreglen el horario entre los
     * dos»)? Juan se comunica solo: el lead no tiene que organizar nada.
     *
     * @param string $oracion
     *
     * @return bool
     */
    private static function pasa_la_coordinacion_al_lead(string $oracion): bool
    {
        $limpio = LeadPidePersonaDetector::normalizar($oracion);

        return preg_match('/\bcuando\s+te\s+(?:escriba|llame|contacte|hable|comunique)\b|\bcontale\s+(?:que|a\s+juan)\b|\bentre\s+los\s+dos\b|\b(?:arregl|coordin|acord|defin|combin)\w*\s+(?:el\s+|la\s+)?(?:horario|hora|dia|momento)\b/u', $limpio) === 1;
    }

    /**
     * El mensaje con el aviso fijo de Juan UNA sola vez, como último segmento (ronda 5, #2346, #2347, #2321).
     *
     * Si el modelo ya prometió que Juan se comunica (con las palabras que sean, incluso con el aviso mismo) esa oración se saca: el aviso
     * fijo la reemplaza, no se suma. Y se sacan las oraciones que le pasan la coordinación al lead.
     *
     * @param array<string, mixed> $parsed Paquete del agente.
     *
     * @return array<string, mixed> El paquete con el aviso una sola vez al final.
     */
    private static function con_el_aviso_de_juan(array $parsed): array
    {
        $mensaje = isset($parsed['mensaje_sugerido']) ? (string) $parsed['mensaje_sugerido'] : '';

        $segmentos = [];
        foreach (preg_split('/\n---\n/u', $mensaje) as $segmento) {
            $nuevas = self::oraciones_sin(trim($segmento), function (string $oracion): bool {
                return stripos($oracion, 'prepararte la demo') !== false || self::es_promesa_de_contacto($oracion) || self::pasa_la_coordinacion_al_lead($oracion);
            });
            $texto = trim(implode(' ', $nuevas));
            if ($texto !== '') {
                $segmentos[] = $texto;
            }
        }
        $segmentos[] = self::texto_aviso_juan();

        $parsed['mensaje_sugerido'] = implode("\n---\n", $segmentos);

        return $parsed;
    }

    /**
     * Si el mensaje promete que Juan va a contactar al lead y nada lo respalda, la promesa se reemplaza por la pregunta de confirmación
     * (ronda 5, Omar #2350: «te lo va a ver Juan con vos cuando te llame» sin que haya aceptado la demo).
     *
     * Respaldo es: que el paquete pase al lead a `acepto_probar` o `implementacion_pedida` en este turno, que el lead ya esté más
     * adelante (Juan o el closer ya lo tienen), que tenga una tarea de Juan abierta o un compromiso de llamarlo vigente. Una alerta de
     * escalada no es un respaldo: no es una tarea de Juan.
     *
     * @param Lead                 $lead   Lead del turno.
     * @param array<string, mixed> $parsed Paquete del agente.
     *
     * @return array<string, mixed> El paquete, sin la promesa si no tenía respaldo.
     */
    private static function sin_promesa_sin_respaldo(Lead $lead, array $parsed): array
    {
        $mensaje = isset($parsed['mensaje_sugerido']) ? (string) $parsed['mensaje_sugerido'] : '';
        if ($mensaje === '' || stripos($mensaje, 'juan') === false) {
            return $parsed;
        }

        /* Los estados a los que el lead llega pidiendo que Juan lo atienda: el pedido de la demo (`solicita_disponibilidad`,
           `demo_agendada`) respalda la promesa igual que el sí. */
        if (in_array(trim((string) ($parsed['estado_sugerido'] ?? '')), ['acepto_probar', 'implementacion_pedida', 'solicita_disponibilidad', 'demo_agendada'], true)) {
            return $parsed;
        }

        /* Sólo el lead que todavía no pasó a Juan: del resto (acepto_probar en adelante) Juan o el closer ya se ocupan. */
        if (! in_array((string) $lead->status, array_merge(self::ESTADOS_QUE_PUEDEN_ACEPTAR_PROBAR, ['en_pausa']), true)) {
            return $parsed;
        }

        if (LeadTareaVendedorService::tiene_tarea_abierta_de_juan($lead)
            || LeadCompromiso::query()->where('lead_id', (int) $lead->id)->where('status', LeadCompromiso::STATUS_VIGENTE)->where('accion', LeadCompromiso::ACCION_LLAMAR)->exists()) {
            return $parsed;
        }

        return self::sin_promesa_de_juan($parsed, 'acepto_probar');
    }

    /**
     * Saca del mensaje toda oración que confirma un turno de demo concreto (hora, día, reserva, «te llega el mail») y deja en su lugar,
     * una sola vez, el aviso de que Juan se comunica con el lead para prepararle la demo ({@see texto_aviso_juan()}).
     *
     * Se usa cuando la acción de agenda se descartó (la política condicional no la permitió): el texto no puede prometer un horario que
     * no se reservó. Es la misma idea que {@see sin_promesa_de_juan()}: reemplazar la promesa, no dejarla.
     *
     * Con `$cancelacion` (se descartó un `cancelar_demo`, ronda 6) el texto no puede decir que se canceló ni que Juan prepara la demo: toda
     * oración que lo afirme se reemplaza, una vez, por {@see PEDIDO_DE_AGENDA_A_JUAN}, que además se agrega si el texto no la tenía.
     *
     * @param array<string, mixed> $parsed       Paquete del agente.
     * @param bool                 $cancelacion  true si lo descartado fue una cancelación o reagendado.
     *
     * @return array<string, mixed> El paquete con el texto sin la confirmación del turno (intacto si no confirmaba ninguno).
     */
    public static function sin_confirmar_un_turno(array $parsed, bool $cancelacion = false): array
    {
        $mensaje = isset($parsed['mensaje_sugerido']) ? (string) $parsed['mensaje_sugerido'] : '';
        if (trim($mensaje) === '' && ! $cancelacion) {
            return $parsed;
        }

        /* Una oración confirma un turno si trae una hora, habla de reservar/agendar/turno, o junta un día de la semana con la demo. */
        $confirma_un_turno = function (string $oracion) use ($cancelacion): bool {
            if (strpos($oracion, '?') !== false) {
                return false;
            }
            if ($cancelacion && preg_match('/cancel|anul|liber|reagend|reprogram|prepararte\s+la\s+demo/iu', $oracion) === 1) {
                return true;
            }
            if (preg_match('/\b\d{1,2}\s*(?::|\.)\s*\d{2}\b|\ba\s+las\s+\d|\b\d{1,2}\s*(?:hs|h)\b|reserv|agend|\bturno\b|te\s+llega(?:r[aá])?\s+(?:el\s+)?(?:mail|correo)/iu', $oracion) === 1) {
                return true;
            }

            return preg_match('/\b(?:lunes|martes|mi[eé]rcoles|jueves|viernes|s[aá]bado|domingo|ma[nñ]ana|hoy)\b/iu', $oracion) === 1
                && preg_match('/\b(?:demo|confirm\w*|qued\w*|llam\w*)\b/iu', $oracion) === 1;
        };

        $aviso      = $cancelacion ? self::PEDIDO_DE_AGENDA_A_JUAN : self::texto_aviso_juan();
        $hubo_turno = false;
        /* Si el texto ya avisa que Juan se comunica, las oraciones del turno se quitan sin sumar otro aviso (al cancelar, el aviso de
           «preparar la demo» es justo lo que sobra). */
        $ya_avisa  = ! $cancelacion && stripos($mensaje, 'prepararte la demo') !== false;
        $segmentos = [];
        foreach (preg_split('/\n---\n/u', $mensaje) as $segmento) {
            $nuevas = self::oraciones_sin(trim($segmento), function (string $oracion) use ($confirma_un_turno, &$hubo_turno): bool {
                if ($confirma_un_turno($oracion)) {
                    $hubo_turno = true;

                    return true;
                }

                return false;
            });
            /* El aviso va en el segmento donde estaba la confirmación (la primera vez). */
            if ($hubo_turno && ! $ya_avisa) {
                $nuevas[] = $aviso;
                $ya_avisa = true;
            }
            $texto = trim(implode(' ', $nuevas));
            if ($texto !== '') {
                $segmentos[] = $texto;
            }
        }

        if (! $hubo_turno && ! $cancelacion) {
            return $parsed;
        }
        /* Al cancelar, el lead siempre tiene que leer que el pedido pasa a Juan, aunque el texto no confirmara nada. */
        if ($cancelacion && ! $ya_avisa) {
            $segmentos[] = $aviso;
        }

        $parsed['mensaje_sugerido'] = implode("\n---\n", $segmentos);

        return self::sumar_nota_al_razonamiento($parsed, 'Agenda: la política no permite reservar solo; se descartó la acción y el texto no confirma un horario (Juan se comunica).');
    }

    /**
     * ¿El lead dijo que sí de verdad? Devuelve el motivo de que NO, o null si el sí vale.
     *
     * Reglas (la validación es del servidor, no del modelo):
     *  1. Tiene que haber al menos un mensaje del lead POSTERIOR al último mensaje de Martín (si no contestó la oferta, no hay sí).
     *  2. El paquete trae `cita_del_si` y esa cita figura, palabra por palabra (sin tildes, signos ni mayúsculas), en uno de esos mensajes.
     *  3. Una muletilla («sí sí», «ah mirá qué bueno», «ok») dentro de un mensaje de más de {@see PALABRAS_DE_UN_MENSAJE_CORTO} palabras
     *     no es un sí.
     *
     * @param Lead                 $lead
     * @param array<string, mixed> $parsed Paquete del agente (clave `cita_del_si`).
     *
     * @return string|null Motivo, o null si el sí vale.
     */
    public static function validar_si_explicito(Lead $lead, array $parsed): ?string
    {
        /* Último mensaje de Martín que el lead pudo ver o que está en el hilo: del sistema, no evento, enviado o sugerido. */
        $id_ultimo_de_martin = (int) LeadMessage::query()
            ->where('lead_id', (int) $lead->id)
            ->where('sender', 'sistema')
            ->where('is_status_event', false)
            ->whereIn('status', ['enviado', 'sugerido'])
            ->max('id');

        $del_lead = LeadMessage::query()
            ->where('lead_id', (int) $lead->id)
            ->where('sender', 'lead')
            ->where('is_status_event', false)
            ->where('id', '>', $id_ultimo_de_martin)
            ->orderBy('id')
            ->get();

        if ($del_lead->isEmpty()) {
            return 'el lead no contestó la oferta';
        }

        $cita_cruda = isset($parsed['cita_del_si']) && is_string($parsed['cita_del_si']) ? $parsed['cita_del_si'] : '';
        $cita       = LeadPidePersonaDetector::normalizar($cita_cruda);

        /* Red de seguridad: el modelo no mandó la cita. Si hubo una oferta y el último mensaje del lead es un sí claro, ese mensaje ES la
           cita (el lead dijo que sí aunque el modelo se olvidó de citarlo). */
        if ($cita === '' && $id_ultimo_de_martin > 0) {
            $cita = self::cita_de_respaldo((string) $del_lead->last()->content);
        }
        if ($cita === '') {
            return 'sin un sí explícito (falta la cita del lead)';
        }

        foreach ($del_lead as $mensaje) {
            $texto = LeadPidePersonaDetector::normalizar((string) $mensaje->content);
            if (strpos(' ' . $texto . ' ', ' ' . $cita . ' ') === false) {
                continue;
            }

            /* Muletilla en un mensaje largo: no es un sí. */
            $palabras = $texto === '' ? 0 : count(explode(' ', $texto));
            if (in_array($cita, self::MULETILLAS, true) && $palabras > self::PALABRAS_DE_UN_MENSAJE_CORTO) {
                return 'muletilla, no es un sí';
            }

            return null;
        }

        return 'sin un sí explícito (la cita no está en lo que dijo el lead)';
    }

    /**
     * Las únicas palabras que puede tener un mensaje del lead para valer como cita de un sí cuando el modelo no la mandó (normalizadas:
     * minúsculas, sin tildes, sin puntuación ni emojis). Lista blanca CERRADA: cualquier otra palabra («gracias», «pero», «mañana»,
     * «aviso», «mirá»…) descarta el mensaje entero.
     */
    private const PALABRAS_PERMITIDAS_DEL_SI = [
        'si', 'dale', 'de', 'una', 'ok', 'okey', 'oka', 'bueno', 'buenisimo', 'perfecto', 'genial', 'claro', 'obvio', 'joya', 'listo', 'me',
        'interesa', 'quiero', 'verla', 'ver', 'la', 'demo', 'que', 'llamen', 'llame', 'contacten', 'contacte', 'sirve', 'cuando', 'quieras',
        'por', 'favor', 'porfa', 'va', 'vamos', 'sisi',
    ];

    /** Las palabras de la lista blanca que afirman por sí solas: el mensaje tiene que traer al menos una. */
    private const PALABRAS_NUCLEO_DEL_SI = ['si', 'dale', 'ok', 'okey', 'oka', 'bueno', 'perfecto', 'genial', 'claro', 'obvio', 'joya', 'listo', 'interesa', 'quiero', 'sirve', 'vamos', 'sisi'];

    /**
     * El último mensaje del lead como cita cuando el modelo no la mandó. Regla (ronda 4, decidida por el Coordinador): el mensaje ENTERO,
     * normalizado, tiene que estar compuesto exclusivamente por palabras de {@see PALABRAS_PERMITIDAS_DEL_SI} y traer al menos una de
     * {@see PALABRAS_NUCLEO_DEL_SI}. Así «ah mirá qué bueno, sí sí», «sí, pero el mes que viene», «ok gracias» o «dale, en enero» no
     * pasan a Juan; sin cita sale la pregunta de confirmación, que es el camino seguro. («Posterior a la oferta» lo asegura quien llama.)
     *
     * @param string $contenido Último mensaje del lead posterior a la oferta.
     *
     * @return string La cita normalizada, o '' si ese mensaje no es un sí claro.
     */
    private static function cita_de_respaldo(string $contenido): string
    {
        $texto = LeadPidePersonaDetector::normalizar($contenido);
        if ($texto === '') {
            return '';
        }

        $palabras    = explode(' ', $texto);
        $hay_nucleo  = false;
        foreach ($palabras as $palabra) {
            if (! in_array($palabra, self::PALABRAS_PERMITIDAS_DEL_SI, true)) {
                return '';
            }
            if (in_array($palabra, self::PALABRAS_NUCLEO_DEL_SI, true)) {
                $hay_nucleo = true;
            }
        }

        /* «de una» afirma como frase (ni «de» ni «una» son núcleos sueltos): es un sí de los más comunes. */
        if (! $hay_nucleo && strpos(' ' . $texto . ' ', ' de una ') !== false) {
            $hay_nucleo = true;
        }

        return $hay_nucleo ? $texto : '';
    }

    // ------------------------------------------------------------------------------------------
    // Transiciones de estado del embudo
    // ------------------------------------------------------------------------------------------

    /**
     * Estados de ANTES, por estado del embudo, sobre los que un `estado_sugerido` no se aplica: `link_enviado` e
     * `implementacion_pedida` no retroceden. Avanzar (demo, prueba, cierre) sí se aplica.
     */
    public const ESTADOS_QUE_NO_RETROCEDEN = [
        /* `acepto_probar` (charla): ya pasó a Juan; sólo avanza (link enviado, implementación, demo, cierre). */
        'acepto_probar'         => ['nuevo', 'contactado', 'calificado'],
        'link_enviado'          => ['nuevo', 'contactado', 'calificado', 'acepto_probar'],
        'implementacion_pedida' => ['nuevo', 'contactado', 'calificado', 'acepto_probar', 'link_enviado'],
    ];

    /**
     * El estado que corresponde aplicar: el sugerido, salvo que baje a un lead de `link_enviado` o `implementacion_pedida` a un
     * estado de antes (el bloque de la demo directa le hace pedir `calificado` al agente en el turno siguiente al link). En ese
     * caso, el estado actual: ni se aplica ni queda el chip de cambio en el mensaje.
     *
     * @param Lead   $lead
     * @param string $estado_sugerido Slug que sugirió el agente.
     *
     * @return string
     */
    public static function estado_sin_retroceso(Lead $lead, string $estado_sugerido): string
    {
        $actual = (string) $lead->status;

        if (isset(self::ESTADOS_QUE_NO_RETROCEDEN[$actual])
            && in_array(trim($estado_sugerido), self::ESTADOS_QUE_NO_RETROCEDEN[$actual], true)) {
            return $actual;
        }

        return $estado_sugerido;
    }

    /**
     * Si el texto que se envió lleva el link de la prueba, pasa al lead de `nuevo`, `contactado` o `calificado` a
     * `link_enviado` y deja el evento de estado en el hilo. Sólo con el flujo prendido (el lead que no está en el
     * flujo no cambia de estado por esto). Cubre al agente y al setter que edita la sugerencia: lo que cuenta es
     * lo que salió.
     *
     * @param Lead   $lead
     * @param string $texto Texto efectivamente enviado.
     *
     * @return bool true si el lead cambió de estado.
     */
    public static function marcar_link_enviado(Lead $lead, string $texto): bool
    {
        if (! self::en_el_flujo($lead) || strpos($texto, LeadOfertaDePruebaService::link()) === false) {
            return false;
        }

        $anterior = (string) $lead->status;
        if (! in_array($anterior, self::ESTADOS_QUE_PASAN_A_LINK_ENVIADO, true)) {
            return false;
        }

        $nuevo = LeadPipelineStatus::ensure_exists('link_enviado');

        $lead->status = $nuevo->slug;
        $lead->save();

        LeadMessage::create([
            'lead_id'               => $lead->id,
            'sender'                => 'sistema',
            'content'               => 'Estado cambiado de "' . LeadPipelineStatus::label_for($anterior)
                . '" a "' . LeadPipelineStatus::label_for($nuevo->slug) . '": se le envió el link de la prueba.',
            'status'                => 'enviado',
            'is_followup'           => false,
            'is_status_event'       => true,
            'requiere_verificacion' => false,
        ]);

        LeadBroadcastService::emit_conversation_updated((int) $lead->id);

        /* E3: el lead entra en `link_enviado`: se cancelan los pasos de los estados anteriores y se programan los del link
           (2 h, 22 h y, con plantilla, día 3), anclados en el momento en que salió. Sale por el camino que sea (la IA, el
           setter o el literal del paso 2). */
        LeadEmbudoSeguimientosService::programar_para_estado($lead, Carbon::now());

        return true;
    }

    /**
     * El agente sugirió `acepto_probar` (el lead dijo que sí a ver la plataforma en la charla): el lead pasa a ese estado YA (aunque el
     * mensaje quede pendiente de aprobación), entra solo a «Interesados» del tablero de Juan (lo hace `Lead::saved`), se crea la tarea
     * del embudo para el vendedor y se cancelan los pasos de seguimiento de los estados anteriores (`acepto_probar` no tiene pasos: lo
     * lleva Juan). Mismo patrón que {@see aplicar_implementacion_pedida()}.
     *
     * Sólo si el sí vale ({@see puede_aceptar_probar()}): el servidor lo valida aunque el paquete ya lo haya filtrado. Idempotente: un
     * lead que ya está en `acepto_probar` no se toca y no se repite nada.
     *
     * @param Lead   $lead
     * @param string $estado_sugerido Slug que sugirió el agente.
     *
     * @return bool true si el lead quedó en `acepto_probar` por esta llamada.
     */
    public static function aplicar_acepto_probar(Lead $lead, string $estado_sugerido): bool
    {
        if ($estado_sugerido !== 'acepto_probar' || (string) $lead->status === 'acepto_probar') {
            return false;
        }
        if (! self::puede_aceptar_probar($lead)) {
            return false;
        }

        LeadPipelineStatus::ensure_exists('acepto_probar');
        $lead->status = 'acepto_probar';
        $lead->save();

        LeadTareaVendedorService::crear($lead, LeadTareaVendedorService::MOTIVO_ACEPTO_PROBAR);

        /* El estado nuevo no tiene pasos: esto cancela los pendientes de `nuevo` / `contactado`. */
        LeadEmbudoSeguimientosService::programar_para_estado($lead);

        return true;
    }

    /**
     * El agente sugirió `implementacion_pedida`: el lead pasa a ese estado YA (aunque el mensaje quede pendiente de
     * aprobación) y se crea la tarea del embudo para el vendedor. Mismo patrón que `solicita_disponibilidad`.
     *
     * No pisa a un lead que ya está en la demo o más adelante (el flujo de la demo no se toca): sólo mueve desde
     * `nuevo`, `contactado`, `calificado` y `link_enviado`.
     *
     * @param Lead   $lead
     * @param string $estado_sugerido Slug que sugirió el agente.
     *
     * @return bool true si el lead quedó en `implementacion_pedida` por esta llamada.
     */
    public static function aplicar_implementacion_pedida(Lead $lead, string $estado_sugerido): bool
    {
        if ($estado_sugerido !== 'implementacion_pedida') {
            return false;
        }

        $anterior = (string) $lead->status;
        if ($anterior === 'implementacion_pedida') {
            return false;
        }
        if (! in_array($anterior, self::ESTADOS_CON_EL_BLOQUE, true)) {
            return false;
        }

        LeadPipelineStatus::ensure_exists('implementacion_pedida');
        $lead->status = 'implementacion_pedida';
        $lead->save();

        LeadTareaVendedorService::crear($lead, 'implementacion_pedida');

        return true;
    }

    // ------------------------------------------------------------------------------------------
    // Apoyo
    // ------------------------------------------------------------------------------------------

    /**
     * El texto guardado en `admin_settings` si hay uno, si no el por defecto, con los placeholders resueltos.
     *
     * @param string $clave Clave de `admin_settings`.
     * @param string $por_defecto Texto por defecto.
     *
     * @return string
     */
    private static function texto_guardado_o_por_defecto(string $clave, string $por_defecto): string
    {
        $guardado = trim((string) AdminSetting::get($clave, ''));
        $plantilla = $guardado !== '' ? $guardado : $por_defecto;

        return trim(strtr($plantilla, [
            '{dias_prueba}'          => (string) PruebaSettings::dias_default(),
            '{precio_implementacion}' => self::precio_de_implementacion(),
            '{link_prueba}'          => LeadOfertaDePruebaService::link(),
        ]));
    }
}
