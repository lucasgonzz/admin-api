<?php

namespace App\Services;

use App\Exceptions\AprobacionEnCursoException;
use App\Exceptions\HorarioYaNoDisponibleException;
use App\Exceptions\MailRechazadoPorElServidorException;
use App\Exceptions\SinDemoLibreException;
use App\Events\LeadSuggestionCreated;
use App\Mail\Helpers\RechazosDeCorreoHelper;
use App\Services\CloserGoogleCalendarBusyService;
use App\Services\CloserGoogleCalendarEventService;
use App\Services\GoogleCalendarOAuthService;
use App\Services\LeadBroadcastService;
use App\Services\LeadDemoSettings;
use App\Services\LeadWhatsappOnboardingSettings;
use App\Http\Controllers\DemoExperienciaController;
use App\Models\AiSystemPrompt;
use App\Models\DemoEventoRecibido;
use App\Models\Lead;
use App\Models\LeadMessage;
use App\Models\LeadPartner;
use App\Models\LeadPipelineStatus;
use App\Helpers\AppTime;
use Carbon\Carbon;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Integración con Anthropic (Claude) para sugerir respuestas de WhatsApp al setter.
 *
 * El flujo principal es:
 *   1. Primera llamada a Claude → puede devolver solicita_disponibilidad: true
 *   2. Si es así, consultar slots libres y hacer una segunda llamada con esa info
 *   3. Crear el LeadMessage con la respuesta final (primera o segunda llamada)
 */
class LeadAiService
{
    /** Recursos válidos que Claude puede solicitar via tool. */
    private const PROTOCOLO_RECURSOS = [
        'calificacion', 'posicionamiento', 'precios',
        'demo_agenda', 'demo_ciclo', 'post_demo',
        'reglas', 'referidos',
    ];

    /**
     * Fuente que el agente cita en `fuentes_kb` para respaldar un precio: el bloque «PRECIOS VIGENTES» que el
     * sistema le inyecta en cada turno (E1 de embudo-whatsapp-precios). No es un recurso del protocolo ni se
     * lee con una tool: cuenta como leída desde el arranque de cada llamada porque ya está en su contexto.
     */
    public const FUENTE_PRECIOS_VIGENTES = PreciosVigentesSettings::FUENTE_PARA_EL_GATE;

    /** Máximo de iteraciones del agentic loop de tools. */
    private const MAX_TOOL_ITERATIONS = 10;

    /**
     * Tope de tokens de la respuesta del agente cuando trabaja con tools (primera y segunda llamada).
     *
     * Con 1000 una respuesta larga llegaba cortada (`stop_reason: max_tokens`) después de que el agente
     * leyera varios archivos del manual: lead #111, 22/10/2026. El razonamiento de DeepSeek sigue apagado
     * (ver LeadAiProveedor), así que este tope es solo del paquete JSON. Las llamadas directas
     * (max_tokens 400, un mensaje corto) tienen su propio tope y no usan esta constante.
     */
    private const MAX_TOKENS_RESPUESTA = 3000;
    private const TIMEOUT_HTTP_SEGUNDOS = 90;

    /**
     * Cuántas fuentes citadas se le sirven de una en el segundo intento del gate de respaldo.
     *
     * No es un límite de tamaño: es un detector de respuesta rara. Una respuesta normal cita una o
     * dos fuentes; una que cita cinco no está "recordando mal", está barriendo el índice, y ahí el
     * escalado del primer intento es la respuesta correcta. Ver generar_paquete_verificado().
     */
    private const MAX_FUENTES_A_SERVIR = 4;

    /**
     * Texto que reemplaza al mensaje del agente cuando no pudo respaldarlo con el protocolo.
     *
     * Sigue el criterio que la REGLA 17 del protocolo ya fija para cuando falta un dato: neutro,
     * sin prometer nada concreto y sin dar por sabido nada del sistema. Lo escribe el sistema, no
     * el agente, porque se usa justamente cuando lo que escribió el agente no se puede confiar.
     */
    /** Frase con la que cierra el mensaje cuando el lead pidió hablar con una persona (Lucas, 29/11/2026). Debe coincidir con el conocimiento de Martín. */
    const FRASE_PERSONA = 'Ahora le pido a una persona del equipo que revise el chat.';

    /** Motivo de la escalada por pedido de una persona (lo ve Lucas en rojo en la bandeja y en la tarea). */
    const MOTIVO_PIDE_PERSONA = 'Pidió hablar con una persona';

    const MENSAJE_DE_ESPERA_SIN_RESPALDO = 'Dame un momento que lo verifico bien y te contesto.';

    /**
     * Cómo empieza, en el resumen de "acciones ejecutadas" de un mensaje, la línea que dice que se manda el mail
     * de acceso a la demo (`LeadMessage::build_actions_summary()`: "Enviar mail de acceso a la demo a <casilla>").
     *
     * 🔴 Es un acople por texto entre dos archivos, y está acá —y no en `LeadMessage`— porque esta misión no
     * toca ese modelo. Lo usa `corregir_el_resumen_del_mail_que_no_salio()` para encontrar esa línea y
     * reemplazarla cuando el mail NO salió. Un test (`EnviosDeLaIaRechazadosTest`) fija que `LeadMessage` siga
     * armando la línea con este mismo comienzo: si alguien cambia el texto allá y no acá, ese test se pone rojo
     * en vez de que la burbuja vuelva a decir en silencio que se mandó un mail que el servidor rechazó.
     */
    const PREFIJO_RESUMEN_MAIL_DE_ACCESO = 'Enviar mail de acceso a la demo a ';

    /**
     * Instrucción que fuerza la intención del turno cuando el operador aprieta el botón
     * "Ofrecer/agendar demo" del panel (fuera de la conversación normal). Pide la ACCIÓN
     * nada más — el CÓMO (dos pasos solicita_disponibilidad → agendar_demo, nunca inventar
     * horarios, oferta primaria de la dinámica nueva, etc.) ya está en build_system_prompt() y
     * no se duplica acá para no arriesgar que un texto quede desactualizado respecto del otro.
     */
    const INTENCION_OFRECER_AGENDAR_DEMO = 'INSTRUCCIÓN DIRECTA DEL OPERADOR (prioridad para este turno): '
        . 'el operador humano pidió avanzar la demo de este lead ahora mismo. Tu tarea en este mensaje es '
        . 'exclusivamente esa: si el lead todavía no aceptó un horario, ofrecele la demo siguiendo el '
        . 'protocolo ya definido; si en la conversación ya aceptó o propuso un horario concreto, confirmalo '
        . 'y agendalo de verdad. No reabras otros temas en este mensaje.';

    /**
     * Bloque de instrucciones para la IA sobre un WhatsApp Flow (formulario nativo de Meta,
     * externo a ComercioCity). Es la contraparte del texto que hasta el grupo 186 (prompt 02,
     * 22/7/2026) se guardaba tal cual en `lead_messages.content` (ver prompt 252, 3/7/2026) y
     * el setter veía en el chat como si fuera un mensaje del lead. Ahora en base solo se guarda
     * una nota corta (kind = 'flow', ver WhatsappWebhookController::format_whatsapp_flow_note()),
     * y este texto se reconstruye acá, en build_user_content(), componiéndolo con esa nota
     * corta — así el agente recibe exactamente la misma información y prohibición que antes.
     */
    private const FLOW_NOTE_INSTRUCCION = 'Formulario de WhatsApp Flow de origen externo, no iniciado ni controlado por ComercioCity. '
        . 'NO tomar ninguna acción automática a partir de este mensaje (no guardar_nombre, no guardar_email, no agendar_demo, etc.). '
        . 'Si el lead confirma estos datos por texto en un mensaje normal, se procesan como cualquier otro dato que dé por WhatsApp.';

    /**
     * Restricción explícita para la primera llamada: el agente no puede inventar rangos horarios
     * sin haber recibido el JSON de disponibilidad en una segunda llamada previa.
     * Complementa el protocolo de WhatsApp y evita alucinaciones tipo "tengo de 18 a 20 hs".
     */
    private const PROHIBICION_RANGO_HORARIO_SIN_JSON = <<<'TXT'
⚠️ PROHIBIDO — Nunca anunciar un rango de horario propio sin JSON de disponibilidad:
Cuando el lead pregunta por disponibilidad en términos generales ("la semana que viene por la tarde", "¿podés mañana?", "¿tenés algo el finde?") sin mencionar un día puntual, la única acción válida es devolver solicita_disponibilidad: true con dia_solicitado (vocabulario cerrado: 'manana', 'pasado_manana', un día de semana, un día de semana con sufijo _proximo, o '+N' días — nunca una fecha calculada por vos). NO responder con frases como "tengo disponibilidad de X a Y hs" ni ninguna variante que afirme conocer el horario disponible. Esa información solo puede venir del JSON que el sistema devuelve en la segunda llamada. Si el agente no tiene ese JSON en el contexto actual, no tiene información de disponibilidad.
TXT;

    /**
     * Contraparte de PROHIBICION_RANGO_HORARIO_SIN_JSON para la demo directa (misión
     * demo-agendado-directo, 10/9/2026): en esa dinámica no hay grilla ni segunda llamada, y la
     * regla de arriba le ordenaría al modelo pedir una disponibilidad que el servidor ya no
     * consulta. Se inyecta en su lugar cuando el lead tiene la demo directa activa.
     */
    private const NOTA_DEMO_DIRECTA = <<<'TXT'
⚠️ DINÁMICA DE DEMO DIRECTA (vigente para este lead): la demo NO se elige de una grilla de horarios. No existe JSON de disponibilidad ni segunda llamada del sistema. Nunca devuelvas solicita_disponibilidad: true, nunca dia_solicitado, nunca demo_id/demo_date/demo_start_time. La demo se hace AHORA o para el momento concreto que el lead diga: cuando acepta, si todavía no tenemos su mail, lo PRIMERO es pedírselo (sin links y sin agendar_demo todavía); con el mail en mano se devuelve guardar_email + agendar_demo: {"ahora": true} si es para ahora, o agendar_demo: {"dia": "...", "hora": "HH:MM"} si nombró un momento (y en ese mensaje escribís esa misma hora). Cómo ofrecerla, qué decir y qué links pasar está en el recurso demo_agenda y en el bloque DEMO DIRECTA del contexto de este turno; ese bloque manda sobre cualquier regla de horarios de otro recurso.
TXT;

    /**
     * Nombre del asesor comercial que toma la videollamada post-demo (D4 del plan, decisión de
     * Lucas, 16/10/2026: «Tomás con TH»). Va en una constante y no en `Admin.name` ni en una setting
     * a propósito: el nombre aparece en lo que el agente le dice al lead y en los recursos `.md`, y
     * los dos tienen que decir lo mismo; si un día cambia, se cambia acá y en los recursos.
     */
    public const NOMBRE_DEL_CLOSER = 'Juan';

    /**
     * Minutos mínimos entre "ahora" y el inicio de una demo pedida para un momento concreto
     * (`agendar_demo: {dia, hora}`, misión flujo-lead-landing-closer, 17/10/2026). Es lo que tarda el
     * setup (demo_setup_minutos_antes, 15 por default) más nada: "hoy a las 18" dicho a las 17:50 no
     * se puede preparar, y se le dice al lead.
     */
    public const MINIMO_MINUTOS_PARA_TURNO_PEDIDO = 15;

    /**
     * Estados del pipeline que, entre solicitar disponibilidad y terminar la demo, requieren
     * supervisión humana del mensaje ANTES de enviarse (regla de negocio, 1/7/2026, ver
     * apply_parsed_response()). Desde el 2/7/2026 también se usa en
     * requires_agendamiento_verification_gate() para decidir, sin correr ninguna acción,
     * si hay que diferir el paquete completo (mensaje + acciones) hasta la aprobación humana.
     * closer_activo en adelante ya es 100% manual (Thomás, el closer), no se incluye acá.
     *
     * Esta lista sigue siendo el tramo de agenda, sin cambios. Lo que cambió el 1/9/2026 es que el
     * EFECTO de retención que se deriva de ella (en apply_parsed_response,
     * requires_agendamiento_verification_gate y generate_suggestion_with_availability) ahora
     * depende del interruptor global de Cuenta (ver retencion_por_tramo_de_agenda_activa()). Los
     * demás usos de esta const en el archivo —elección de canal de notificación, guardia de
     * reagendado, armado de contexto para Claude— NO dependen del interruptor: siguen leyendo la
     * lista tal cual, porque no son decisiones de retención.
     *
     * @var string[]
     */
    public const ESTADOS_REQUIEREN_SUPERVISION_AGENDAMIENTO = [
        'solicita_disponibilidad',
        'demo_agendada',
        'demo_pendiente_de_ingreso',
        'demo_en_curso',
        'demo_pendiente_de_terminar',
    ];

    /**
     * Cantidad de días CORRIDOS (no hábiles) que cubre el JSON de disponibilidad que se le
     * envía a Claude, contados desde mañana. Se eligió una ventana amplia (7 días) para que
     * la fecha que pida el lead esté prácticamente siempre dentro del JSON: antes, con una
     * ventana de 3 días hábiles, un pedido para "el jueves" podía caer fuera del rango y
     * Claude terminaba confirmando un horario que el sistema nunca le ofreció (lead #12,
     * 13/7/2026). El costo en tokens de 7 días de slots es marginal frente al resto del prompt.
     */
    const DIAS_DISPONIBILIDAD = 7;

    /**
     * Ventana en la que un horario que YA ARRANCÓ todavía se puede reagendar solo al próximo slot.
     *
     * Decisión del 25/8/2026: un lead que contesta "dale" a las 23:40 sobre un horario de las 17:05
     * no está aceptando un turno, está contestando tarde. Agendarle a las 23:45 y mandarle el link
     * quema una instancia para alguien que probablemente no entre. Pasada esta ventana va el
     * correctivo, que ahora sí le dice el motivo real y lo deja decidir a él.
     *
     * 🔴 NO convertir esto en una setting: el grupo 330 prohíbe explícitamente agregar settings o
     * banderas de instancia a este flujo (una bandera con estado se filtra a la próxima llamada del
     * mismo request y convierte esto en un bug intermitente imposible de reproducir).
     */
    const REAGENDADO_VENTANA_MINUTOS = 60;

    /**
     * Último minuto del día, en minutos desde medianoche (23:59). Es el techo duro de una ventana
     * extendida: no existe fecha de fin, así que la ventana no puede cruzar la medianoche.
     */
    const FIN_DEL_DIA_MINUTOS = 1439;

    /**
     * Convierte minutos del día (0-1439) al formato legible HH:MM.
     * Pensado para los logs de diagnóstico de disponibilidad, donde mostrar
     * minutos crudos (por ejemplo 720) es ilegible frente a "12:00".
     *
     * Es público y estático porque también lo reutiliza CloserGoogleCalendarBusyService
     * para formatear los eventos de Google Calendar con el mismo criterio.
     *
     * @param int $minutes Minutos transcurridos desde la medianoche (0 = 00:00).
     * @return string Hora en formato HH:MM en 24hs (ejemplo: 720 → "12:00").
     */
    public static function format_minutes_to_hhmm(int $minutes): string
    {
        /* Parte entera de horas y resto de minutos; sprintf rellena con ceros a la izquierda. */
        $hours = intdiv($minutes, 60);
        $mins  = $minutes % 60;
        return sprintf('%02d:%02d', $hours, $mins);
    }

    /**
     * Normaliza un string de hora ("12:00", "12:00:00", "9:00") al formato HH:MM.
     * Se usa para los logs de demos agendadas, donde demo_start_time/demo_end_time
     * vienen como texto desde la base de datos.
     *
     * @param string|null $time Hora en texto, o null si no está cargada.
     * @return string Hora en formato HH:MM, o "s/h" si no se pudo interpretar.
     */
    private static function time_string_to_hhmm(?string $time): string
    {
        if ($time === null || $time === '') {
            return 's/h';
        }
        /* Extraer HH:MM del texto y reusar el formateador para uniformar el padding. */
        if (preg_match('/(\d{1,2}):(\d{2})/', $time, $m)) {
            return self::format_minutes_to_hhmm((int) $m[1] * 60 + (int) $m[2]);
        }
        return $time;
    }

    /**
     * Arma el texto legible de los rangos ocupados de una fecha para el log.
     * Si no hay rangos, devuelve "libre"; si hay, los lista en formato HH:MM.
     *
     * @param array<int, array{0: int, 1: int}> $ranges Rangos [inicio_min, fin_min].
     * @return string Ejemplo: "ocupado 13:10 a 13:40, ocupado 14:00 a 15:00" o "libre".
     */
    private static function format_busy_ranges_for_date(array $ranges): string
    {
        if (empty($ranges)) {
            return 'libre';
        }
        /* Un fragmento "ocupado HH:MM a HH:MM" por cada rango, separados por coma. */
        $partes = [];
        foreach ($ranges as $rango) {
            $partes[] = 'ocupado ' . self::format_minutes_to_hhmm($rango[0]) . ' a ' . self::format_minutes_to_hhmm($rango[1]);
        }
        return implode(', ', $partes);
    }

    /**
     * Frena el paquete del agente cuando afirma algo del sistema que no puede respaldar.
     *
     * RED DE SEGURIDAD — respaldo documental (27/8/2026, decisión de Lucas). El agente declara de
     * qué tipo es su respuesta y qué recursos del protocolo la respaldan; el gate lo cruza contra
     * los que de verdad se le sirvieron en esa llamada. Si afirma sin respaldo verificable, el
     * paquete no sale: se deriva a intervención humana, como cualquier otro caso en que no se
     * confía en la respuesta.
     *
     * Mismo tratamiento que el hueco #2 (guardar_email sin agendar_demo): se marca intervención
     * humana Y se fuerza la verificación del mensaje de este turno. Marcar solo lo primero apaga
     * las respuestas FUTURAS pero deja salir la de ahora, que es justamente la que no queremos
     * que llegue al lead.
     *
     * @param Lead                 $lead            Lead en curso.
     * @param array<string, mixed> $parsed          Paquete que devolvió el agente.
     * @param string               $system          System prompt de esa llamada, para saber si el
     *                                              contrato de fuentes ya está sincronizado.
     * @param array<int, string>   $recursos_leidos Recursos servidos con éxito en esa llamada.
     * @param bool                 $rechazo         Queda en true si el gate frenó el paquete.
     * @param string               $motivo_gate     Motivo crudo que redactó el gate, sin la
     *                                              consulta del lead pegada atrás. Lo necesita el
     *                                              segundo intento para decirle al agente qué
     *                                              falló; ver generar_paquete_verificado().
     *
     * @return array<string, mixed> El paquete, frenado o intacto.
     */
    private function aplicar_gate_de_respaldo(Lead $lead, array $parsed, string $system, array $recursos_leidos, bool &$rechazo = false, string &$motivo_gate = ''): array
    {
        $gate = app(KnowledgeGroundingGate::class);

        $veredicto = $gate->evaluar(
            $gate->esta_activo($system),
            isset($parsed['tipo_respuesta']) ? $parsed['tipo_respuesta'] : null,
            isset($parsed['fuentes_kb']) ? $parsed['fuentes_kb'] : null,
            $recursos_leidos
        );

        if ($veredicto['permitido']) {
            return $parsed;
        }

        $motivo_gate = $veredicto['motivo'];

        Log::channel('daily')->warning('LeadAiService: respuesta sin respaldo documental, deriva a intervención humana.', [
            'lead_id'         => $lead->id,
            'motivo'          => $veredicto['motivo'],
            'tipo_respuesta'  => isset($parsed['tipo_respuesta']) ? $parsed['tipo_respuesta'] : null,
            'fuentes_kb'      => isset($parsed['fuentes_kb']) ? $parsed['fuentes_kb'] : null,
            'recursos_leidos' => $recursos_leidos,
        ]);

        $parsed['requiere_intervencion_humana'] = true;
        $parsed['motivo_intervencion']          = $this->motivo_con_la_consulta($lead, $veredicto['motivo']);
        $parsed['requiere_verificacion']        = true;

        /* 🔴 Y se le PISA el texto. Dejar el mensaje que había redactado sería dejar en la
         * pantalla, listo para aprobar de un click, exactamente la afirmación sin respaldo que
         * este bloque acaba de frenar — y la verificación humana se aprueba de apuro. Va el
         * mensaje neutro que la REGLA 17 del protocolo ya define para cuando falta un dato: no
         * promete nada concreto y le da tiempo a la persona a contestar bien. */
        $parsed['mensaje_sugerido'] = self::MENSAJE_DE_ESPERA_SIN_RESPALDO;

        /* Neutralizar el agendamiento que venía en el mismo paquete: si no confiamos en la
         * respuesta, tampoco confiamos en la acción que trae adentro. Mismo criterio que el
         * hueco #2 con guardar_email. */
        $parsed['agendar_demo'] = null;

        $rechazo = true;

        return $parsed;
    }

    /**
     * Le pega al motivo del gate la consulta que el lead no pudo ver respondida.
     *
     * Cumple dos funciones: es lo que hace falta leer para completar el protocolo, y es lo que
     * distingue un escalado de otro. Los motivos que redacta el gate son genéricos por
     * naturaleza, y `crear_tarea_de_intervencion_humana()` más el aviso comparan el motivo para
     * no repetirse: sin la consulta adentro, tres preguntas distintas sin respuesta producirían
     * el mismo texto.
     *
     * @param Lead   $lead   Lead en curso.
     * @param string $motivo Motivo que redactó el gate.
     *
     * @return string
     */
    private function motivo_con_la_consulta(Lead $lead, string $motivo): string
    {
        $ultimo = LeadMessage::where('lead_id', $lead->id)
            ->where('sender', 'lead')
            ->orderBy('id', 'desc')
            ->first();

        $consulta = $ultimo !== null ? trim((string) $ultimo->content) : '';

        if ($consulta === '') {
            return $motivo;
        }

        /* Acotado: viaja como variable de plantilla de Meta y como cuerpo de un push. */
        return $motivo . ' Preguntó: "' . mb_strimwidth($consulta, 0, 180, '…') . '".';
    }

    /**
     * Genera un paquete del agente, le pasa el gate de respaldo y —si el gate lo frenó por citas
     * sin respaldo— le sirve el material citado y lo hace responder una segunda y última vez.
     *
     * EL PROBLEMA QUE RESUELVE (medido en el log de producción del 1/9 al 10/9/2026). El gate
     * frenó 16 respuestas en 10 días y **12 de ellas tenían `recursos_leidos: []`**: el agente no
     * pidió ningún recurso y citó `posicionamiento` de memoria. No era un límite de tokens (los
     * JSON llegaban completos) ni el repositorio caído (el mismo recurso se había servido bien
     * horas antes en la misma conversación). Era una contradicción entre dos contratos: el gate
     * exige respaldo leído en ESTA llamada, y el prompt le daba permiso al agente de no releer lo
     * que ya había pedido "en esta conversación" —una conversación que, del lado de la API, no
     * existe: cada llamada arranca con $messages en el mensaje inicial y nada más—. Resultado: una
     * respuesta correcta, frenada, reemplazada por "Dame un momento que lo verifico bien", y un
     * lead esperando a que una persona apruebe a mano lo que el agente ya había contestado bien.
     *
     * CÓMO LO RESUELVE. Antes de escalar, el sistema hace lo que el agente no hizo: **le sirve él
     * mismo el contenido de los recursos que citó** y le pide la respuesta de nuevo, con ese texto
     * delante y con el motivo del rechazo escrito. Si la segunda queda respaldada, sigue su curso
     * normal; si no, escala igual que siempre.
     *
     * 🔴 La invariante del gate no se toca: la lista de leídas **la sigue armando el código**. Un
     * recurso precargado cuenta como leído porque lo sirvió el ejecutor —exactamente igual que si
     * el modelo lo hubiera pedido con la tool—, y el segundo intento se evalúa con el mismo
     * criterio que el primero. Lo que cambia no es qué se acepta: es cuántas oportunidades tiene
     * el agente de conseguir el respaldo antes de que se moleste a una persona.
     *
     * 🔴 Un solo reintento, y solo cuando TODO lo citado se puede servir. Si el agente citó un
     * archivo que no existe, o más fuentes de las que se sirven de una, no se reintenta: eso ya no
     * es "no releyó", es una cita inventada, y ahí escalar es la respuesta correcta.
     *
     * 🔴 Y el reintento no puede ser una puerta. El gate solo exige respaldo cuando el agente
     * declara `afirmacion_del_sistema`; a este lo estamos llamando después de decirle que su
     * mensaje no salió, así que reetiquetar la misma afirmación como `conversacional` le
     * alcanzaría para pasar sin haber conseguido nada. Por eso el reintento se dispara SOLO si el
     * primer intento afirmaba, y del segundo se aceptan solo dos desenlaces: que vuelva a afirmar
     * —y el gate le vuelva a exigir respaldo— o que pida intervención humana de verdad. Cualquier
     * otra cosa deja en pie el escalado del primero.
     *
     * @param Lead                             $lead            Lead en curso.
     * @param array<int, array<string, mixed>> $system_payload  Bloque system con cache_control.
     * @param string                           $system          Texto del system, para el gate.
     * @param string                           $user_content    Contenido del mensaje user.
     * @param int                              $max_tokens      Límite de tokens de la respuesta.
     * @param PendingRequest                   $http            Cliente HTTP configurado.
     * @param string                           $model           Modelo de Claude a usar.
     * @param RespaldoDeepSeek                 $respaldo_deepseek Cupo del turno, también en la corrección documental.
     * @param string                           $etiqueta_log    Prefijo del log de diagnóstico.
     * @param array<int, string>               $recursos_leidos Queda con lo que se le sirvió en la
     *                                                          llamada que produjo el paquete que
     *                                                          se devuelve (la segunda, si hubo).
     * @param bool                             $gate_rechazo    Queda en true si el paquete que se
     *                                                          devuelve viene frenado por el gate.
     *
     * @return array<string, mixed> Paquete del agente, ya pasado por el gate.
     */
    private function generar_paquete_verificado(
        Lead $lead,
        array $system_payload,
        string $system,
        string $user_content,
        int $max_tokens,
        PendingRequest $http,
        string $model,
        RespaldoDeepSeek $respaldo_deepseek,
        string $etiqueta_log,
        array &$recursos_leidos,
        bool &$gate_rechazo = false
    ): array {
        $text = $this->run_with_tools($system_payload, $user_content, $max_tokens, $http, $model, $respaldo_deepseek, $lead, $recursos_leidos);

        /* Log de diagnóstico: respuesta cruda de Claude. */
        Log::debug($etiqueta_log . ' - respuesta Claude', [
            'lead_id'  => $lead->id,
            'response' => $text,
        ]);

        /* Reintento por JSON inválido o vacío (simulación del embudo, 29/11/2026: un lead quedó sin respuesta porque el modelo devolvió
         * basura y nadie volvió a pedir). UN solo reintento con el mismo pedido; si vuelve a fallar, la excepción sube como siempre
         * (el job la deja asentada en el hilo). */
        /* Ronda 5 (Rubén #2358): «inválido» también es un paquete que se leyó pero no trae mensaje o estado (el modelo respondió en
         * markdown y sólo se pudo leer un sub-objeto): mismo reintento único, no una excepción más abajo sin reintento. */
        try {
            $parsed = $this->parse_json_response($text);
            $this->exigir_un_paquete_completo($parsed);
        } catch (\RuntimeException $e) {
            Log::warning($etiqueta_log . ' - JSON inválido, se reintenta una vez', ['lead_id' => $lead->id, 'error' => $e->getMessage()]);
            $text   = $this->run_with_tools($system_payload, $user_content, $max_tokens, $http, $model, $respaldo_deepseek, $lead, $recursos_leidos);
            $parsed = $this->parse_json_response($text);

            /* Ronda 6: si tras el reintento se leyó algo pero sigue sin mensaje o estado, no se tira una excepción (el lead quedaría
             * sin respuesta ni marca roja): sale el mensaje de espera y se escala, por el camino de siempre del mensaje inutilizable. */
            try {
                $this->exigir_un_paquete_completo($parsed);
            } catch (\RuntimeException $incompleto) {
                Log::warning($etiqueta_log . ' - paquete incompleto tras el reintento; sale el mensaje de espera y se escala', ['lead_id' => $lead->id]);
                $gate_rechazo = true;

                return [
                    'mensaje_sugerido' => '',
                    'estado_sugerido'  => (string) $lead->status,
                    'razonamiento'     => 'La IA no devolvió un paquete completo (sin mensaje o estado) ni en el reintento.',
                    'tipo_respuesta'   => 'conversacional',
                    'fuentes_kb'       => [],
                ];
            }
        }

        $gate_rechazo = false;
        $motivo_gate  = '';

        $paquete = $this->aplicar_gate_de_respaldo($lead, $parsed, $system, $recursos_leidos, $gate_rechazo, $motivo_gate);

        if (! $gate_rechazo) {
            return $paquete;
        }

        /* 🔴 El reintento existe para UNA falla: el agente sabía la respuesta y no releyó. Eso
         * solo se puede diagnosticar si él mismo declaró que estaba afirmando algo del sistema.
         * Si el gate frenó porque el `tipo_respuesta` faltaba o era inventado, lo que falló fue
         * el formato, no la lectura: servirle recursos no arregla eso, y darle otra vuelta con
         * el JSON servido delante sería regalarle la oportunidad de volver con un tipo que el
         * gate no verifica. Ahí el escalado del primer intento es la respuesta correcta. */
        $tipo_primero = isset($parsed['tipo_respuesta']) && is_string($parsed['tipo_respuesta'])
            ? trim($parsed['tipo_respuesta'])
            : '';

        if ($tipo_primero !== KnowledgeGroundingGate::TIPO_AFIRMACION) {
            Log::channel('daily')->info('LeadAiService: el gate frenó por el tipo de respuesta, no por la lectura; no se reintenta.', [
                'lead_id'      => $lead->id,
                'tipo_primero' => $tipo_primero,
                'motivo'       => $motivo_gate,
            ]);

            return $paquete;
        }

        /* El gate frenó. Antes de escalar, servirle lo que citó y darle una segunda vuelta. */
        $servidos = [];
        $respaldo = $this->bloque_de_respaldo_servido($parsed, $lead, $servidos);

        if ($respaldo === '') {
            /* No hay nada que servir (no citó nada, citó demasiadas fuentes, o alguna no existe):
             * el escalado del primer intento queda en pie, que es lo que corresponde. */
            return $paquete;
        }

        Log::channel('daily')->info('LeadAiService: segundo intento con el respaldo servido por el sistema.', [
            'lead_id'          => $lead->id,
            'motivo_primero'   => $motivo_gate,
            'fuentes_servidas' => $servidos,
        ]);

        /* Arranca con lo que el sistema le sirvió; si además pide una tool, se suma sola. El bloque de
         * precios vigentes sigue en su contexto aunque no lo haya citado, así que también cuenta. */
        $leidos_reintento = array_values(array_unique(array_merge($servidos, [self::FUENTE_PRECIOS_VIGENTES])));

        try {
            $text_reintento = $this->run_with_tools(
                $system_payload,
                $user_content . "\n\n" . $this->bloque_de_correccion($motivo_gate, $servidos) . $respaldo,
                $max_tokens,
                $http,
                $model,
                $respaldo_deepseek,
                $lead,
                $leidos_reintento
            );

            Log::debug($etiqueta_log . ' [SEGUNDO INTENTO] - respuesta Claude', [
                'lead_id'  => $lead->id,
                'response' => $text_reintento,
            ]);

            $parsed_reintento = $this->parse_json_response($text_reintento);
        } catch (\Throwable $e) {
            /* 🔴 El reintento nunca puede dejar al lead peor que el primer intento: si la segunda
             * llamada falla (HTTP, timeout, JSON inválido), se conserva el paquete frenado del
             * primero, que ya trae la intervención humana marcada y el mensaje neutro puesto. */
            Log::channel('daily')->error('LeadAiService: el segundo intento con respaldo servido falló; queda el escalado del primero.', [
                'lead_id' => $lead->id,
                'error'   => $e->getMessage(),
            ]);

            return $paquete;
        }

        /* 🔴 EL CIERRE QUE HACE QUE EL REINTENTO NO SEA UNA PUERTA. El gate solo exige respaldo
         * cuando el agente declara `afirmacion_del_sistema`: `aclaracion` y `conversacional`
         * pasan sin que se les mire una sola fuente. Y a este agente acabamos de decirle, en
         * mayúsculas, que su mensaje no salió y que tiene una última chance. Sin esta guarda le
         * queda un camino trivial para pasar sin conseguir el respaldo: mandar el MISMO mensaje
         * reetiquetado como `conversacional`. No hace falta suponerle mala fe —alcanza con que
         * ceda a la presión de "esto no salió, arreglalo"—, y el resultado sería peor que antes
         * del cambio: una afirmación sin respaldo saliendo por una puerta que el escalado del
         * primer intento ya tenía cerrada.
         *
         * Así que el segundo intento se juega en el mismo tablero que el primero: o vuelve a
         * afirmar y consigue el respaldo, o pide escalar. Bajar el tipo a uno que no se verifica
         * no cuenta como haberlo conseguido, y el escalado del primero queda en pie. Las dos
         * salidas legítimas que el bloque de corrección le ofrece siguen abiertas: contestar solo
         * lo que sí puede respaldar, o devolver requiere_intervencion_humana. */
        $tipo_reintento = isset($parsed_reintento['tipo_respuesta']) && is_string($parsed_reintento['tipo_respuesta'])
            ? trim($parsed_reintento['tipo_respuesta'])
            : '';

        /* Lista BLANCA, no negra: del segundo intento se aceptan exactamente dos desenlaces.
         *
         *   - `afirmacion_del_sistema`: vuelve a afirmar y el gate le vuelve a exigir respaldo.
         *     Es el camino para el que existe el reintento.
         *   - un paquete que pide intervención humana de verdad: el agente reconoce que no puede
         *     respaldarlo. Es la otra salida que el bloque de corrección le ofrece explícitamente.
         *
         * Todo lo demás —`conversacional`, `aclaracion`, o un `escalado` que en el mismo paquete
         * trae requiere_intervencion_humana en false— se descarta y queda el escalado del primer
         * intento. Es lista blanca justamente por ese último caso: el gate deja pasar
         * `escalado` sin mirar una sola fuente (KnowledgeGroundingGate::evaluar()), así que una
         * lista negra de tipos lo dejaría entrar con la afirmación intacta adentro. */
        $reintento_escala = ! empty($parsed_reintento['requiere_intervencion_humana']);

        if ($tipo_reintento !== KnowledgeGroundingGate::TIPO_AFIRMACION && ! $reintento_escala) {
            Log::channel('daily')->warning('LeadAiService: el segundo intento no volvió a afirmar ni pidió escalar; queda el escalado del primero.', [
                'lead_id'        => $lead->id,
                'tipo_primero'   => $tipo_primero,
                'tipo_reintento' => $tipo_reintento,
                'motivo_primero' => $motivo_gate,
            ]);

            return $paquete;
        }

        $rechazo_reintento = false;

        $paquete_reintento = $this->aplicar_gate_de_respaldo($lead, $parsed_reintento, $system, $leidos_reintento, $rechazo_reintento);

        Log::channel('daily')->info(
            $rechazo_reintento
                ? 'LeadAiService: el segundo intento tampoco quedó respaldado; deriva a intervención humana.'
                : 'LeadAiService: el segundo intento quedó respaldado; el mensaje sigue su curso normal.',
            [
                'lead_id'          => $lead->id,
                'fuentes_servidas' => $servidos,
            ]
        );

        $recursos_leidos = $leidos_reintento;
        $gate_rechazo    = $rechazo_reintento;

        return $paquete_reintento;
    }

    /**
     * Arma el bloque con el contenido completo de las fuentes que el agente citó, para servírselo
     * en el segundo intento.
     *
     * Devuelve cadena vacía —o sea, "no hay reintento posible"— en cuanto algo no cierra: no citó
     * nada, citó más fuentes de las que se sirven juntas, o alguna no se puede resolver. Es
     * deliberado: el reintento existe para el agente que sabía la respuesta y no releyó, no para
     * el que citó un archivo que no existe.
     *
     * @param array<string, mixed> $parsed   Paquete tal como lo devolvió el agente.
     * @param Lead                 $lead     Lead en curso, para resolver la variante del recurso.
     * @param array<int, string>   $servidos Se llena con las fuentes servidas de verdad.
     *
     * @return string Bloque listo para concatenar al user content, o '' si no se puede reintentar.
     */
    private function bloque_de_respaldo_servido(array $parsed, Lead $lead, array &$servidos): string
    {
        $citadas = isset($parsed['fuentes_kb']) ? $parsed['fuentes_kb'] : null;

        /* Un string suelto donde se esperaba un array: misma tolerancia que el gate. */
        if (is_string($citadas)) {
            $citadas = [$citadas];
        }

        if (! is_array($citadas) || empty($citadas)) {
            return '';
        }

        /* Normalizar y deduplicar ANTES de contar. El tope busca detectar al que barre el índice,
         * y citar cinco veces la misma fuente —`precios`, `/precios`, `Precios`— es una sola
         * fuente escrita con desprolijidad, no un barrido. El gate deduplica igual
         * (KnowledgeGroundingGate::normalizar_lista()), así que contar el crudo le haría perder
         * el reintento a alguien que en realidad citó bien. */
        $normalizadas = [];

        foreach ($citadas as $fuente) {
            if (! is_string($fuente)) {
                return '';
            }

            $nombre = ltrim(trim($fuente), '/');

            if ($nombre === '') {
                return '';
            }

            /* Se compara en minúsculas —igual que el gate— pero se conserva el nombre tal cual
             * vino: las rutas del manual en GitHub son sensibles a mayúsculas. */
            $normalizadas[mb_strtolower($nombre)] = $nombre;
        }

        if (count($normalizadas) > self::MAX_FUENTES_A_SERVIR) {
            Log::channel('daily')->warning('LeadAiService: el agente citó demasiadas fuentes como para servírselas; no se reintenta.', [
                'lead_id' => $lead->id,
                'citadas' => array_values($normalizadas),
            ]);

            return '';
        }

        $bloques = [];

        /* 🔴 Se acumula en un local y $servidos se asigna recién en el return. Si se llenara el
         * out-param dentro del loop, cualquiera de las salidas tempranas devolvería '' —"no se
         * pudo servir nada"— dejando atrás una lista que afirma lo contrario. Hoy el único
         * llamador la descarta en ese caso, pero un parámetro por referencia que miente es
         * exactamente lo que alguien loguea o reusa dentro de seis meses. */
        $anotados = [];

        foreach ($normalizadas as $nombre) {
            $contenido = $this->servir_fuente_citada($nombre, $lead);

            if (trim($contenido) === '') {
                Log::channel('daily')->warning('LeadAiService: una fuente citada no se pudo servir; no se reintenta y queda el escalado.', [
                    'lead_id' => $lead->id,
                    'fuente'  => $nombre,
                ]);

                return '';
            }

            $anotados[] = $nombre;
            $bloques[]  = '===== ' . $nombre . " =====\n" . $contenido;
        }

        $servidos = $anotados;

        return "\n\nCONTENIDO COMPLETO DE LO QUE CITASTE (servido por el sistema en ESTA llamada):\n\n"
            . implode("\n\n", $bloques);
    }

    /**
     * Resuelve el contenido de una fuente citada, sea un recurso del protocolo o un archivo del
     * manual del sistema. Es el mismo material que sirven las tools, por los mismos servicios.
     *
     * @param string $nombre Nombre del recurso o ruta del archivo, ya normalizado.
     * @param Lead   $lead   Lead en curso, para la variante de la dinámica de demo (grupo 293).
     *
     * @return string Contenido, o '' si no se pudo servir.
     */
    private function servir_fuente_citada(string $nombre, Lead $lead): string
    {
        $en_minusculas = mb_strtolower($nombre);

        /* Los precios vigentes salen de la fuente del admin, no del protocolo ni del manual. */
        if ($en_minusculas === self::FUENTE_PRECIOS_VIGENTES) {
            return PreciosVigentesSettings::bloque_para_el_agente();
        }

        if (in_array($en_minusculas, self::PROTOCOLO_RECURSOS, true)) {
            return app(WhatsappProtocolService::class)->getRecurso($en_minusculas, $lead->demo_experiencia_efectiva());
        }

        if (strpos($en_minusculas, 'manual_sistema/') === 0) {
            try {
                /* Con el nombre sin bajar a minúsculas: las rutas de GitHub son sensibles a
                 * mayúsculas y la guarda de prefijo vive en ManualRepositoryService. */
                return app(ManualRepositoryService::class)->get_file($nombre);
            } catch (\Throwable $e) {
                Log::channel('daily')->warning('LeadAiService: no se pudo servir un archivo del manual para el segundo intento.', [
                    'path'  => $nombre,
                    'error' => $e->getMessage(),
                ]);

                return '';
            }
        }

        /* Un nombre que no es ni recurso del protocolo ni ruta del manual: se lo inventó. */
        return '';
    }

    /**
     * Texto que encabeza el segundo intento: qué falló, por qué su memoria no cuenta como
     * respaldo, y con qué reglas tiene que volver a responder.
     *
     * @param string             $motivo   Motivo que redactó el gate en el primer intento.
     * @param array<int, string> $servidos Fuentes que el sistema le sirvió en esta llamada.
     *
     * @return string
     */
    private function bloque_de_correccion(string $motivo, array $servidos): string
    {
        return "CORRECCIÓN DEL SISTEMA — TU RESPUESTA ANTERIOR NO SALIÓ\n\n"
            /* El motivo incrusta los nombres de fuente que escribió el propio modelo
             * (KnowledgeGroundingGate: implode de $sin_respaldo), así que se acota igual que se
             * acota lo que escribe el lead en motivo_con_la_consulta(). */
            . 'Motivo: ' . mb_strimwidth($motivo, 0, 400, '…') . "\n\n"
            . "Cada llamada tuya arranca sin memoria de las anteriores: lo que pediste con una tool "
            . "en un turno anterior de esta conversación NO cuenta como respaldo acá, por más que "
            . "recuerdes lo que decía. Para no hacerte perder otra vuelta, abajo tenés el texto "
            . "completo de lo que citaste, servido por el sistema en esta misma llamada. Cuentan "
            . "como leídos: " . implode(', ', $servidos) . ".\n\n"
            . "Volvé a responderle al lead con estas reglas:\n"
            . "- Afirmá únicamente lo que esté escrito textualmente en los recursos de abajo o en "
            . "los que pidas ahora con las tools. Combinar dos frases para deducir una tercera es inventar.\n"
            . "- En fuentes_kb va SOLO lo que tengas delante en esta llamada: los recursos de abajo, "
            . "más los que pidas ahora.\n"
            . "- Si lo que querías afirmar no está en ninguno, no lo afirmes: contestá lo que sí "
            . "podés respaldar, o devolvé requiere_intervencion_humana: true diciendo qué falta.\n"
            . "- Si tu mensaje sigue afirmando algo sobre ComercioCity, tipo_respuesta sigue "
            . "siendo afirmacion_del_sistema. Cambiarlo a conversacional o aclaracion para que "
            . "el mensaje pase es exactamente lo que este control impide, y el sistema lo "
            . "detecta: el mensaje no sale igual.\n"
            . "- Devolvé el JSON completo de siempre, con todos sus campos.";
    }

    /**
     * Genera un mensaje sugerido por IA y actualiza el estado sugerido del lead.
     *
     * Si Claude devuelve `solicita_disponibilidad: true`, se realiza una segunda
     * llamada con los horarios disponibles antes de crear el LeadMessage.
     *
     * @param Lead $lead         Lead con relación `messages` cargada.
     * @param bool $is_followup  true si lo disparó el scheduler de inactividad.
     *
     * @throws \RuntimeException Si falta API key, falla HTTP o el JSON es inválido.
     *
     * @return LeadMessage Mensaje creado con status `sugerido` (pendiente de envío por el setter).
     */
    public function generate_suggestion(Lead $lead, bool $is_followup, ?string $intencion_forzada = null): LeadMessage
    {
        /* Validar que la API key esté configurada antes de cualquier llamada. La clave es la del
         * proveedor que corre (DeepSeek si hay clave suya cargada, Claude si no): con DeepSeek nunca
         * llega vacía, así que este mensaje solo sale cuando el que falta es Claude. */
        $api_key = LeadAiProveedor::api_key();
        if ($api_key === '') {
            throw new \RuntimeException('ANTHROPIC_API_KEY no está configurada.');
        }

        /* Qué proveedor y modelo atienden a este lead. Sin esta línea, "¿estuvo contestando DeepSeek
         * o Claude?" solo se sabe mirando la factura: el modo de falla conocido de esta familia es
         * quedarse en Claude en silencio por una clave que no llegó al .env. */
        Log::info('LeadAiService: proveedor de IA del agente de leads.', [
            'lead_id'   => $lead->id,
            'proveedor' => LeadAiProveedor::nombre(),
            'modelo'    => LeadAiProveedor::modelo(),
        ]);

        /* Demo directa (misión demo-agendado-directo): se resuelve una sola vez acá y viaja por
         * parámetro al system prompt, al contexto y al post-procesado del paquete. */
        $demo_directa = $this->contrato_demo_directa_activo($lead);

        /* Misión embudo-prueba-martin-precios (ensayo 707): el lead del flujo de entrada que todavía no pidió la demo no
         * recibe la nota de la demo directa en el system prompt (con la demo oculta va la prohibición de rango horario,
         * que es inocua). `$demo_directa` sigue igual para el post-procesado: si el modelo devolviera `agendar_demo`
         * igual, la normalización de siempre lo maneja. */
        $ocultar_demo = LeadFlujoEntradaService::oculta_la_demo($lead);

        /* Pasar el estado para inyectar la sección FAQ solo cuando corresponde */
        $system       = $this->build_system_prompt($demo_directa && ! $ocultar_demo);
        $user_content = $this->build_user_content($lead, $is_followup, '', $intencion_forzada, $demo_directa);
        $model        = LeadAiProveedor::modelo();
        $http         = $this->build_http_client();
        $respaldo_deepseek = new RespaldoDeepSeek('agente_de_leads');

        /* Primera llamada a Claude para obtener sugerencia base (con soporte de tool use). */
        $system_payload = [
            [
                'type'          => 'text',
                'text'          => $system,
                'cache_control' => ['type' => 'ephemeral'],
            ],
        ];

        /* Recursos del protocolo que el agente consultó con éxito en esta llamada. Lo llena el
         * ejecutor de tools; es la evidencia contra la que el gate verifica sus citas. Arranca con los
         * precios vigentes: ese bloque se inyecta en el contexto de TODA llamada (build_user_content). */
        $recursos_leidos = [self::FUENTE_PRECIOS_VIGENTES];

        /* Respaldo documental: si el agente afirmó algo del sistema que no puede citar, el sistema
         * le sirve lo que citó y lo hace responder una segunda vez; si tampoco queda respaldado, el
         * paquete no sale y se deriva a una persona. Ver generar_paquete_verificado(). */
        $gate_rechazo = false;

        $parsed = $this->generar_paquete_verificado(
            $lead,
            $system_payload,
            $system,
            $user_content,
            self::MAX_TOKENS_RESPUESTA,
            $http,
            $model,
            $respaldo_deepseek,
            'LeadAiService [PRIMERA LLAMADA]',
            $recursos_leidos,
            $gate_rechazo
        );

        /* Flujo de entrada nuevo (E2 de embudo-whatsapp-precios, PLAN §2.2.2): DESPUÉS del gate de respaldo, el chequeo
         * determinista agrega, sin repetir, lo obligatorio que el agente no cubrió. Si el gate frenó el paquete o pide
         * intervención humana, queda intacto: esto nunca lo destraba. Con el flujo apagado no hace nada. */
        $parsed = LeadFlujoEntradaService::completar_paquete($lead, $parsed, $gate_rechazo);

        /*
         * Determinar si hay que hacer la segunda llamada con slots disponibles.
         *
         * Se fuerza en dos casos:
         *   1. Claude lo pidió explícitamente (solicita_disponibilidad: true).
         *   2. Claude sugiere demo_agendada: siempre hay que verificar que el slot
         *      propuesto esté libre antes de confirmar, sin importar si Claude
         *      devolvió solicita_disponibilidad: false o no lo incluyó.
         */
        $solicita_disponibilidad = ! empty($parsed['solicita_disponibilidad']);
        $estado_sugerido         = trim((string) ($parsed['estado_sugerido'] ?? ''));

        /* true cuando Claude pide reagendar: la segunda llamada debe traer los nuevos slots disponibles. */
        $cancelar_demo_flag = ! empty($parsed['cancelar_demo']);

        /* true cuando cualquiera de las tres condiciones aplica */
        $needs_availability_check = $solicita_disponibilidad || $estado_sugerido === 'demo_agendada' || $cancelar_demo_flag;

        /*
         * DEMO DIRECTA (misión demo-agendado-directo, 10/9/2026): no hay grilla, así que no hay
         * segunda llamada con disponibilidad, pida lo que pida el modelo. `solicita_disponibilidad`
         * se apaga y queda logueado (si aparece seguido, el `.md` está pidiendo algo que esta
         * dinámica ya no tiene). `agendar_demo` se normaliza a la única forma válida acá,
         * {ahora: true} más la previsión de instancia, y la instancia real se elige al aplicar.
         */
        if ($demo_directa) {
            $respuesta_directa_original = $parsed;
            $parsed = $this->normalizar_correo_de_agenda($lead, $parsed);
            if ($solicita_disponibilidad) {
                Log::channel('disponibilidad')->info('[DISPONIBILIDAD] Demo directa: el modelo pidió disponibilidad y se ignora (no hay grilla en esta dinámica).', [
                    'lead_id' => $lead->id,
                ]);
                $parsed['solicita_disponibilidad'] = false;
            }
            $needs_availability_check = false;

            /* Sin grilla no hay horarios ofrecidos que revalidar al aprobar: si el modelo declara
             * alguno ("a partir de las 13:10"), LeadSuggestionSendService lo rechazaría contra la
             * grilla —justo el 422 que esta dinámica viene a sacar. */
            $parsed['horarios_ofrecidos'] = [];

            $agendar_crudo          = isset($parsed['agendar_demo']) ? $parsed['agendar_demo'] : null;
            $parsed['agendar_demo'] = $this->normalizar_agendar_demo_directa($agendar_crudo, $lead, (string) ($parsed['mensaje_sugerido'] ?? ''));

            // Una espera dentro de su turno no es una nueva aceptación ni otro agendamiento.
            $pedido_temporal = app(AgendaDemoTemporalService::class)->pedido($lead);
            if ($lead->demo_id !== null && ($pedido_temporal['tipo'] ?? '') === 'conservar'
                && empty($parsed['cancelar_demo'])) {
                $parsed['agendar_demo'] = null;
                $parsed['estado_sugerido'] = $estado_sugerido = (string) $lead->status;
            }

            $mensaje_directa = isset($parsed['mensaje_sugerido']) ? trim((string) $parsed['mensaje_sugerido']) : '';
            $notas_directa   = [];
            if (! empty($parsed['agendar_demo']['conflicto_temporal'])) {
                $notas_directa[] = 'La acción se asigna para ahora pero el lead pidió otro momento: corregí la acción y el texto antes de aprobar.';
            }

            if ($parsed['agendar_demo'] !== null && array_key_exists('inicio_ilegible', $parsed['agendar_demo'])) {
                /* `{dia, hora}` que el servidor no pudo convertir en un instante ("a la tarde", un
                 * día fuera del vocabulario): no hay nada que asignar. Se saca la acción y se retiene
                 * el texto, que probablemente confirma algo (17/10/2026). */
                $parsed['agendar_demo'] = null;
                $notas_directa[]        = 'El agente devolvió agendar_demo con un día u hora que el sistema no pudo leer ('
                    . (string) ($agendar_crudo['dia'] ?? '') . ' / ' . (string) ($agendar_crudo['hora'] ?? '') . '): no se asigna ninguna demo. Revisá el texto.';
                if ($estado_sugerido === 'demo_agendada') {
                    $parsed['estado_sugerido'] = (string) $lead->status;
                }
            }

            if ($parsed['agendar_demo'] !== null && ! empty($parsed['agendar_demo']['dia'])) {
                /* DEMO PARA UN MOMENTO CONCRETO (misión flujo-lead-landing-closer, 17/10/2026): el
                 * texto TIENE que nombrar la hora pedida (`HH:MM`, `H:MM` o `HH hs`); si no la nombra,
                 * el lead no se entera para cuándo quedó y el paquete se retiene (la guarda de la
                 * hora, al revés que en el camino "ahora"). El inicio que no cumple el mínimo, el
                 * horario del día o no entra en el día también se retiene: el servidor lo va a
                 * rechazar al aplicar y conviene que una persona lo vea antes. */
                $inicio_pedido = Carbon::parse($parsed['agendar_demo']['inicio_resuelto'], DemoDirectaService::TZ);
                if (! $this->texto_nombra_la_hora($mensaje_directa, $inicio_pedido)) {
                    $notas_directa[] = 'El agente agendó la demo para el ' . $inicio_pedido->format('d/m') . ' a las ' . $inicio_pedido->format('H:i')
                        . ' pero el texto no nombra esa hora: revisalo antes de aprobar.';
                }
                if ($this->texto_confirma_otro_dia($mensaje_directa, $inicio_pedido)) {
                    $parsed['agendar_demo']['conflicto_temporal'] = true;
                    $notas_directa[] = 'El texto confirma otro día que la acción de agenda: pedí una sugerencia coherente antes de aprobar.';
                }
                $motivo_invalido = $this->validar_inicio_de_demo_pedida($inicio_pedido, AppTime::now(DemoDirectaService::TZ));
                if ($motivo_invalido !== null) {
                    $notas_directa[] = 'El momento pedido (' . $inicio_pedido->format('d/m H:i') . ') no se puede asignar: '
                        . $this->describir_motivo_de_turno_invalido($motivo_invalido) . '. Revisá el texto antes de aprobar.';
                }
            } elseif ($parsed['agendar_demo'] !== null) {
                /* El modelo mandó la forma vieja (con fecha/hora de grilla) o nombra una hora en el
                 * texto: el servidor va a asignar AHORA + 10 con ventana de horas, así que un texto
                 * que confirme "el jueves a las 15" le mentiría al lead. Se retiene para que lo vea
                 * una persona. */
                $trajo_horario = is_array($agendar_crudo)
                    && (! empty($agendar_crudo['demo_date']) || ! empty($agendar_crudo['demo_start_time']));
                /* La frase de la reserva ("hasta las HH:MM" con el fin real) la dicta el propio
                 * prompt: se saca antes de buscar horarios (15/10/2026, ver el método). */
                if ($trajo_horario || $this->mensaje_menciona_una_hora($this->sin_la_frase_de_la_reserva($mensaje_directa, $lead))) {
                    $notas_directa[] = 'El agente escribió un horario concreto, pero la demo directa se asigna para ahora: revisá el texto antes de aprobar.';
                }
            }

            if ($parsed['agendar_demo'] !== null) {
                /* Los dos links tienen que estar en el texto del "sí": es lo que Lucas pidió por
                 * WhatsApp. No se agregan a mano (el texto es del modelo), se retiene y se avisa.
                 *
                 * Son la PÁGINA y la TIENDA. El link de ingreso directo con token (17/10/2026) NO se
                 * exige acá a propósito: es solo para el lead que ya tiene la demo y dice que no puede
                 * entrar, nunca va en el mensaje del sí. */
                $url_pagina_directa = (string) $lead->demo_experiencia_url;
                if ($url_pagina_directa !== '' && strpos($mensaje_directa, $url_pagina_directa) === false) {
                    $notas_directa[] = 'El mensaje del "sí" no trae el link de la página de acceso del lead.';
                }
                $url_tienda_directa = (string) ($parsed['agendar_demo']['url_tienda_prevista'] ?? '');
                if ($url_tienda_directa !== '' && strpos($mensaje_directa, $url_tienda_directa) === false) {
                    $notas_directa[] = 'El mensaje del "sí" no trae el link de la tienda demo.';
                }
            } elseif ($estado_sugerido === 'demo_agendada') {
                /* `demo_agendada` sin agendar_demo: el modelo confirma una demo que nadie asignó (el
                 * lead 30 del 4/8/2026). Con grilla lo frenaba la segunda llamada; acá no hay. */
                $solo_metadatos = ['mensaje_sugerido', 'estado_sugerido', 'razonamiento', 'tipo_respuesta', 'fuentes_kb', 'requiere_verificacion', 'requiere_verificacion_pedida_por_claude', 'nota_para_setter'];
                $acciones_originales = array_filter(array_diff_key($respuesta_directa_original, array_flip($solo_metadatos)));
                $estado_redundante = ($pedido_temporal['tipo'] ?? '') === 'conservar' && ! empty($pedido_temporal['reserva_vigente'])
                    && ($respuesta_directa_original['estado_sugerido'] ?? null) === $lead->status && $lead->status === 'demo_agendada'
                    && empty($acciones_originales);
                $parsed['estado_sugerido'] = (string) $lead->status;
                if (! $estado_redundante) {
                    $notas_directa[] = 'El agente sugirió demo_agendada sin devolver agendar_demo: no se asigna ninguna demo. Si el lead aceptó, pedí una sugerencia nueva.';
                }
            }

            if (! empty($notas_directa)) {
                $parsed['requiere_verificacion'] = true;
                $parsed['razonamiento']          = trim((string) ($parsed['razonamiento'] ?? '')) . ' ⚠️ ' . implode(' ', $notas_directa);
                Log::warning('LeadAiService: demo directa retenida para verificación.', [
                    'lead_id' => $lead->id,
                    'motivos' => $notas_directa,
                ]);
            }
        }

        /* El gate ya decidió que esta respuesta no se puede confiar: no se gasta una segunda
         * llamada para agendar sobre una base que no se sostiene, y —lo importante— el paquete
         * sigue siendo el que este método armó, con la intervención humana marcada. */
        if ($gate_rechazo) {
            $needs_availability_check = false;
        }

        /*
         * PHP resuelve la fecha (prompt 350, lead #12, 13/7/2026). Claude devuelve
         * `dia_solicitado` (vocabulario cerrado, ej. 'jueves', 'manana', '+5') y NUNCA un
         * Y-m-d: resolve_dia_solicitado() lo traduce a fecha concreta con Carbon, sin que
         * el modelo tenga que hacer aritmética de calendario (la causa raíz del bug: Claude
         * calculó "jueves" como dos fechas distintas, ambas incorrectas, en el mismo turno).
         */
        $fecha_solicitada = (string) $this->resolve_dia_solicitado(
            isset($parsed['dia_solicitado']) ? $parsed['dia_solicitado'] : null
        );

        /* Diagnóstico: si Claude devolvió el campo viejo y prohibido `fecha_solicitada` sin
         * `dia_solicitado`, se ignora a propósito (no se usa como fecha) y queda logueado para
         * poder auditar si el prompt operativo sigue sin actualizarse en algún lado. */
        if ($fecha_solicitada === '' && ! empty($parsed['fecha_solicitada'])) {
            Log::channel('disponibilidad')->warning(
                '[DISPONIBILIDAD] Claude devolvió fecha_solicitada (campo prohibido) y no devolvió dia_solicitado. Se ignora la fecha y se usa la ventana por defecto.',
                [
                    'lead_id'          => $lead->id,
                    'fecha_solicitada' => $parsed['fecha_solicitada'],
                ]
            );
        }

        /*
         * FIX (bug real, 2/7/2026 — lead 232 "Pablo") — ELIMINADO (prompt 350, 13/7/2026,
         * lead #12): este fallback tomaba agendar_demo.demo_date (una fecha que puede venir
         * directamente de una alucinación de Claude) y la usaba para definir qué días
         * consultar en la segunda llamada. Eso es exactamente lo que pasó con el lead #12: el
         * servidor terminaba validando la fecha inventada contra una ventana de disponibilidad
         * construida a partir de esa misma fecha inventada. Con la ventana fija de 7 días
         * corridos (prompt 349) el motivo original del fallback — una demo ya acordada que
         * caía fuera de la ventana de 3 días — desaparece: la fecha real de cualquier demo ya
         * acordada está casi siempre dentro de la ventana por defecto.
         */

        /*
         * RED DE SEGURIDAD (hueco #2, 6/7/2026): el protocolo solo registra/pide el email en el
         * tramo final del agendamiento, atado a un slot ya confirmado (agendar_demo presente en el
         * mismo paquete). Si Claude devuelve guardar_email SIN agendar_demo, está coordinando la
         * agenda fuera de la secuencia estructurada (casos leads #3 y #5: pidió el mail antes de
         * confirmar horario, o inventó un horario sin pasar por solicita_disponibilidad). En ese
         * caso no se confía en la respuesta: se frena el mensaje y se deriva a intervención humana
         * para que el closer lo maneje al 100%. Excepción: reagendado (cancelar_demo presente),
         * donde el email ya puede existir y el flujo es distinto.
         */
        $guardar_email_raw = isset($parsed['guardar_email']) ? trim((string) $parsed['guardar_email']) : '';
        $tiene_agendar     = ! empty($parsed['agendar_demo']);
        /* En la demo directa el email se pide DESPUÉS de agendar, en el mismo mensaje que lleva el
         * link, y llega en el turno siguiente: un `guardar_email` suelto es el camino normal, no
         * una agenda fuera de secuencia. Lo que dispara es la carta de acceso por mail (ver
         * apply_parsed_response()), no ningún Mail 1 con credenciales. */
        if ($guardar_email_raw !== '' && ! $tiene_agendar && ! $cancelar_demo_flag && ! $demo_directa) {
            Log::channel('daily')->warning('LeadAiService: guardar_email sin agendar_demo — agenda fuera de secuencia, derivando a intervención humana.', [
                'lead_id'         => $lead->id,
                'estado_sugerido' => $estado_sugerido,
                'lead_status'     => (string) $lead->status,
            ]);
            $parsed['requiere_intervencion_humana'] = true;
            $parsed['motivo_intervencion'] = 'El agente intentó registrar el email sin un horario de demo confirmado (agenda fuera de secuencia). Revisar y coordinar el agendamiento manualmente.';
            /*
             * Frenar EXPLÍCITAMENTE el mensaje de este turno. El bloque existente de
             * requiere_intervencion_humana en apply_parsed_response() crea la AdminTask, notifica
             * y apaga claude_auto_reply (respuestas FUTURAS), pero NO setea requiere_verificacion
             * sobre el mensaje actual. Sin este flag, el mensaje problemático de este mismo turno se
             * auto-enviaría igual. Por eso lo forzamos acá.
             */
            $parsed['requiere_verificacion'] = true;
            /* Neutralizar la acción fuera de secuencia para que no se ejecute al diferir/enviar. */
            $parsed['guardar_email'] = null;
            /* No disparar la segunda llamada de disponibilidad para este paquete: va a intervención. */
            $needs_availability_check = false;
        }

        if ($needs_availability_check) {
            try {
                /* Pasar la fecha solicitada (o null si no viene) para ampliar el rango del JSON. */
                return $this->generate_suggestion_with_availability(
                    $lead,
                    $is_followup,
                    $fecha_solicitada !== '' ? $fecha_solicitada : null,
                    true,
                    $intencion_forzada,
                    $respaldo_deepseek
                );
            } catch (\Throwable $e) {
                Log::error('Error en segunda llamada a Claude (disponibilidad)', [
                    'lead_id' => $lead->id,
                    'error'   => $e->getMessage(),
                ]);

                /* Fallback: conservar el mensaje de primera llamada si existe (o vacío si no hay).
                 * La nota interna va a razonamiento, NO a mensaje_sugerido, para que el auto-send
                 * no la despache al lead. Se fuerza requiere_verificacion: true para que el setter
                 * deba aprobar manualmente antes de enviar. */
                $fallback_base = trim((string) ($parsed['mensaje_sugerido'] ?? ''));
                $parsed['mensaje_sugerido'] = $fallback_base;
                $parsed['razonamiento'] = 'No se pudo obtener disponibilidad del calendario. El setter debe confirmar el horario manualmente antes de enviar este mensaje.';
                $parsed['requiere_verificacion'] = true;
            }
        }

        return $this->create_message_and_update_lead($lead, $parsed, $is_followup, null, $respaldo_deepseek);
    }

    /**
     * Realiza una segunda llamada a Claude incluyendo los slots de demo disponibles.
     *
     * Se invoca cuando:
     *   - La primera llamada devuelve `solicita_disponibilidad: true`, o bien
     *   - La primera llamada devuelve `estado_sugerido: demo_agendada` (se fuerza
     *     la verificación para evitar confirmar horarios ocupados).
     *
     * Obtiene los horarios libres, detecta si el lead propuso un horario concreto,
     * construye el contexto y repite la llamada a la API para que Claude confirme
     * o rechace ese horario y sugiera alternativas si es necesario.
     *
     * Cuando $specific_date tiene valor (Claude devolvió dia_solicitado en la primera llamada
     * y PHP lo resolvió a Y-m-d con resolve_dia_solicitado()), se amplía el JSON de
     * disponibilidad para cubrir el rango hasta esa fecha.
     *
     * @param Lead        $lead                            Lead con relación `messages` cargada.
     * @param bool        $is_followup                     true si lo disparó el scheduler de inactividad.
     * @param string|null $specific_date                   Fecha objetivo en formato Y-m-d, o null para los 3 días por defecto.
     * @param bool        $came_from_availability_request  true cuando esta llamada nació de solicita_disponibilidad
     *                                                      en la primera llamada (ver FIX hueco #1, 6/7/2026, más abajo).
     * @param string|null $intencion_forzada                Instrucción de intención del operador (botón "Ofrecer/agendar
     *                                                      demo"), propagada desde generate_suggestion() para que no se
     *                                                      pierda en la segunda llamada. Ver build_user_content().
     *
     * @throws \RuntimeException Si falla la llamada HTTP o el JSON es inválido.
     *
     * @return LeadMessage Mensaje creado con los horarios sugeridos por Claude.
     */
    protected function generate_suggestion_with_availability(
        Lead $lead,
        bool $is_followup,
        ?string $specific_date = null,
        bool $came_from_availability_request = false,
        ?string $intencion_forzada = null,
        ?RespaldoDeepSeek $respaldo_deepseek = null
    ): LeadMessage {
        $respaldo_deepseek = $respaldo_deepseek ?? new RespaldoDeepSeek('agente_de_leads');
        /* Dinámica de este lead (grupo 306): decide, y SOLO acá, si la demo usa su franja propia
         * o sigue gobernada por el closer. No leer la setting global en ningún punto de este flujo —
         * la dinámica se resuelve por la columna del lead, igual que en el grupo 293. */
        $usa_experiencia_nueva = $lead->usa_experiencia_demo_nueva();

        /* JSON estructurado por demo para que Claude interprete disponibilidad sin regex.
         * Se pasa $specific_date para ampliar el rango cuando el lead pidió una fecha lejana.
         * El snapshot de Google Calendar se captura en la misma consulta de disponibilidad. */
        $calendar_snapshot    = null;
        /* Config con la que se calculó la grilla de ESTA request (misión 46): de acá sale el número
         * de minutos que el bloque de instrucciones le dice al agente, más abajo. */
        $slot_config          = null;
        /* Hasta dónde se puede extender cada slot (misión 47), calculado por el servidor sobre los
         * mismos rangos bloqueados que la grilla. El agente lo COPIA, nunca lo calcula. */
        $ventanas_extendidas  = null;
        $availability_data    = $this->build_availability_json(self::DIAS_DISPONIBILIDAD, $calendar_snapshot, $specific_date, $lead->id, $usa_experiencia_nueva, null, $slot_config, $ventanas_extendidas);

        /* Minutos que el lead tiene para completar el formulario y mirar el video de introducción.
         *
         * Sale del mismo valor con el que se calculó la grilla de esta request (incluido el
         * override). Si acá se releyera la setting, la frase que el agente le dice al lead y los
         * horarios que el sistema le ofrece podrían discrepar — y la regla dura 2 del protocolo
         * obliga a que mande el JSON, así que el agente quedaría prometiendo una cosa y confirmando
         * otra. Misión 46. */
        $minimo_minutos_desde_ahora = isset($slot_config['demo_minimo_minutos_desde_ahora'])
            ? (int) $slot_config['demo_minimo_minutos_desde_ahora']
            : null;

        /*
         * Ampliar snapshot con demos agendadas, slots enviados a Claude y config del closer
         * para debug completo de disponibilidad (prompt 123).
         */
        $demos_agendadas = Lead::query()
            ->whereNotNull('demo_date')
            ->whereNotNull('demo_start_time')
            ->whereNotNull('demo_id')
            ->where('demo_date', '>=', AppTime::now()->toDateString())
            ->get(['id', 'contact_name', 'demo_id', 'demo_date', 'demo_start_time', 'demo_end_time'])
            ->map(fn ($lead_row) => [
                'lead_id'         => $lead_row->id,
                'contact_name'    => $lead_row->contact_name ?? '(sin nombre)',
                'demo_id'         => $lead_row->demo_id,
                'demo_date'       => ($lead_row->demo_date ? $lead_row->demo_date->format('Y-m-d') : null),
                'demo_start_time' => $lead_row->demo_start_time,
                'demo_end_time'   => $lead_row->demo_end_time,
            ])
            ->values()
            ->all();

        /* Config del closer activa al momento de la consulta de disponibilidad. */
        $closer_config = [
            'horario_lv'                       => LeadDemoSettings::get_closer_horario_lunes_viernes(),
            'horario_sab'                      => LeadDemoSettings::get_closer_horario_sabado(),
            'horario_dom'                      => LeadDemoSettings::get_closer_horario_domingo(),
            'duracion_demo_min'                => LeadDemoSettings::get_duracion_minutos(),
            'setup_minutos_antes'              => LeadDemoSettings::get_setup_minutos_antes(),
            'gracia_post_min'                  => LeadDemoSettings::get_gracia_minutos_post(),
            'duracion_llamada_closer_min'      => LeadDemoSettings::get_duracion_llamada_closer_minutos(),
            'frecuencia_slots_min'             => LeadDemoSettings::get_frecuencia_slots_minutos(),
            'llamada_debe_terminar_en_horario' => LeadDemoSettings::get_llamada_debe_terminar_en_horario(),
        ];

        /* Inyectar datos adicionales en el snapshot (Google Calendar ya viene de build_availability_json). */
        if ($calendar_snapshot === null) {
            $calendar_snapshot = [];
        }
        $calendar_snapshot['demos_agendadas']  = $demos_agendadas;
        $calendar_snapshot['slots_disponibles'] = $availability_data['demos'] ?? [];
        $calendar_snapshot['closer_config']    = $closer_config;

        /* ¿Está vivo el contrato de APERTURA FLEXIBLE? (ver contrato_oferta_flexible_activo()).
         *
         * 🔴 Se resuelve UNA sola vez por generación y queda en esta variable local, que después se
         * lee en los tres lugares que dependen de ella (el bloque OFERTA PRIMARIA, las INSTRUCCIONES
         * PARA AGENDAR y la guarda de horarios_ofrecidos). Nunca como propiedad de instancia: el
         * service se resuelve del contenedor y una propiedad sobrevive entre leads dentro del mismo
         * worker. */
        $contrato_flexible_activo = $usa_experiencia_nueva && $this->contrato_oferta_flexible_activo($lead);

        /* Bloque OFERTA PRIMARIA (grupo 306, prompt 03): el sistema ya resolvió el primer momento
         * disponible real — el agente solo lo redacta, no elige entre una lista. Va PRIMERO de todo
         * (antes que CALENDARIO y el JSON): lo primero que lee el modelo pesa más que lo último.
         * Nunca se deja vacío si no hay disponibilidad — un bloque vacío es exactamente el escenario
         * donde el modelo se pone a inventar (§3.22). Solo aplica a la dinámica nueva. */
        $availability_context = '';
        if ($usa_experiencia_nueva) {
            $oferta_primaria = $this->resolve_oferta_primaria($availability_data, $usa_experiencia_nueva);

            if ($oferta_primaria['hay_disponibilidad']) {
                if ($contrato_flexible_activo) {
                    /* APERTURA FLEXIBLE: el sistema sigue resolviendo el primer momento real —el
                     * agente no elige nada— pero ese momento pasa a ser MATERIAL DE RESPALDO para el
                     * turno siguiente. La apertura no nombra hora: le ofrece hacerla ya mismo o
                     * cuando le quede cómodo. Motivo: un horario puntual en el primer mensaje le pide
                     * al lead que se comprometa antes de saber qué es la demo, y encima suele
                     * encontrarlo en el teléfono, cuando la demo se hace desde una computadora. */
                    $availability_context .= "OFERTA PRIMARIA (resuelta por el sistema — MATERIAL DE RESPALDO, no la nombres en este mensaje):"
                        . "\n- El primer momento disponible real es {$oferta_primaria['texto_referencia']} (demo_id {$oferta_primaria['demo_id']}). Guardalo: es lo que vas a ofrecer SI el lead te pide ver opciones o te dice que ahora no puede."
                        . "\n- La apertura de este mensaje es FLEXIBLE: ofrecele hacerla YA MISMO o cuando le quede cómodo, sin nombrar ninguna hora. Tiene que sonar a \"si querés te la dejo lista ahora mismo, o para el horario que te quede cómodo — vos decime\"."
                        . "\n- PROHIBIDO nombrar una hora puntual en esta apertura: ni \"12:30\", ni \"a las 12\", ni \"en cinco minutos\", ni \"al mediodía\". La hora aparece recién en el turno siguiente, y sólo si el lead la pide."
                        /* El argumento de la computadora NO se repite acá: vive una sola vez, en las
                         * INSTRUCCIONES PARA AGENDAR de más abajo, y ahí está redactado para la
                         * apertura flexible. Estaba duplicado con dos conclusiones distintas —una
                         * decía "que él te diga a qué hora" y la otra "esa es la hora que se
                         * agenda"— y el modelo obedecía a la que le quedaba más cerca. */
                        . "\n- Cuando ofrezcas esta apertura, devolvé \"oferta_flexible\": true y \"horarios_ofrecidos\": [].";
                } else {
                    $availability_context .= "OFERTA PRIMARIA (resuelta por el sistema — es LA que tenés que ofrecer, con la hora exacta):"
                        . "\n- Ofrecé ESTE momento: {$oferta_primaria['texto_referencia']} (demo_id {$oferta_primaria['demo_id']})"
                        . "\n- El mensaje TIENE que decir esa hora. No la reemplaces por una franja (\"a la tarde\", \"más tarde\", \"mañana\") ni por una pregunta abierta (\"¿a qué hora te queda cómodo?\").";
                }

                if (! empty($oferta_primaria['oferta_manana']['hay_disponibilidad'])) {
                    $availability_context .= "\n\nGUARDADO PARA EL TURNO SIGUIENTE (NO mencionar en este mensaje):"
                        . "\n- Recién si el lead contesta que en ese horario no puede: {$oferta_primaria['oferta_manana']['texto_referencia']} (demo_id {$oferta_primaria['oferta_manana']['demo_id']})";
                }
            } else {
                $availability_context .= 'OFERTA PRIMARIA: no hay disponibilidad en la ventana consultada. '
                    . 'Pedile al lead qué día le queda cómodo y usá esa fecha para volver a consultar — nunca inventes un horario.';
            }

            $availability_context .= "\n\n";
        }

        /* Bloque CALENDARIO (prompt 350, lead #12, 13/7/2026): tabla de fechas resuelta por PHP,
         * antes del JSON. Es barato de generar y le saca a Claude toda excusa para calcular una
         * fecha por su cuenta — el bug de origen fue Claude razonando "hoy es lunes 13/07/2026,
         * jueves es 15/07/2026" (mal) y después "17/07/2026" (mal otra vez, en el mismo turno). */
        $availability_context .= "CALENDARIO (resuelto por el sistema — NO calcular fechas, leer de acá):\n";
        $availability_context .= $this->build_tabla_fechas();

        $availability_context .= "\n\nDISPONIBILIDAD DE DEMOS (JSON):\n"
            .json_encode($availability_data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);

        /* Disponibilidad ya agrupada en rangos legibles por fecha, para que el agente la OFREZCA
         * como bloques por turno ("de 8 a 9 de la mañana, y de 13 a 16:30 de la tarde") en vez de
         * enumerar todos los slots. El agrupamiento en bloques contiguos lo hace el backend de forma
         * determinista (no el modelo): la disponibilidad puede tener huecos, así que un rango a secas
         * ofrecería horarios inexistentes. El JSON de arriba se sigue usando SOLO para validar el
         * horario que elige el lead y para el demo_id. */
        $disponibilidad_legible = $this->format_availability_readable($availability_data);
        if (! empty($disponibilidad_legible)) {
            /* El encabezado imperativo ("usar ESTO para ofrecer horarios") es correcto para la
             * dinámica actual, que ofrece rangos por turno, y es la causa verificada del mensaje
             * del lead 30 (4/8/2026) en la dinámica nueva, donde la oferta es un único horario.
             * Unificar los dos textos vuelve a romper uno de los dos flujos. */
            $availability_context .= $usa_experiencia_nueva
                ? "\n\nRANGOS DEL DÍA (material de consulta — NO uses esto para la oferta inicial; solo si el lead pide expresamente ver qué opciones hay):"
                : "\n\nDISPONIBILIDAD EN RANGOS LEGIBLES (usar ESTO para ofrecer horarios, NO enumerar los slots del JSON):";
            foreach ($disponibilidad_legible as $date_label => $texto) {
                if ($texto !== '') {
                    $availability_context .= "\n- {$date_label}: {$texto}";
                }
            }
        }

        /* Bloque VENTANA EXTENDIDA (misión 47). Mismo patrón que OFERTA PRIMARIA: el sistema
         * resuelve y el agente redacta. Si el agente calculara el "hasta" y se equivocara, el
         * mensaje ya salió — y encima le habríamos prometido al lead una instancia que no
         * podemos reservar. Solo la dinámica nueva, y solo los slots que admiten ventana. */
        if ($usa_experiencia_nueva && ! empty($ventanas_extendidas)) {
            $lineas_ventana = [];
            foreach ($ventanas_extendidas as $demo_id_ventana => $por_fecha) {
                foreach ($por_fecha as $date_label => $por_slot) {
                    foreach ($por_slot as $slot_inicio => $hasta) {
                        $lineas_ventana[] = "\n- {$date_label}, empezando {$slot_inicio} (demo_id {$demo_id_ventana}): se puede extender hasta {$hasta}";
                    }
                }
            }

            if (! empty($lineas_ventana)) {
                $availability_context .= "\n\nVENTANA EXTENDIDA (resuelta por el sistema — el \"hasta\" de esta lista es el TOPE de cada horario: nunca lo calculás ni lo estirás):";
                $availability_context .= implode('', $lineas_ventana);
                $availability_context .= "\n- Un horario de inicio que no figure en esta lista NO admite ventana extendida: para ese horario solo se puede agendar la demo normal.";
            }
        }

        /*
         * Detectar si el último mensaje del lead contiene un horario concreto propuesto.
         * Se usa solo como pista adicional; Claude debe cruzar con el JSON de arriba.
         */
        $lead_proposed_time = '';

        /* Último mensaje enviado por el lead (sender = 'lead'). */
        $last_lead_message = $lead->messages
            ->filter(fn($m) => (string) $m->sender === 'lead')
            ->last();

        if ($last_lead_message) {
            $last_content = trim(LeadAtribucionService::contenido_para_agente($last_lead_message));

            /*
             * Detectar horario propuesto por el lead. Se usa solo como pista para Claude;
             * el modelo razona sobre el texto completo. La regex es intencionalmente estricta
             * para no capturar falsos positivos como "5 de julio" o "dentro de 5 días":
             * solo captura patrones con indicador horario explícito (HH:MM, 14hs, 9h, 5pm, 8am).
             */
            if (preg_match('/\b(\d{1,2})(?::(\d{2}))\s*(?:hs?|h)?\b/i', $last_content, $m)
                || preg_match('/\b(\d{1,2})\s*(?:hs|h|am|pm|a\.?m\.?|p\.?m\.?)\b/i', $last_content, $m)) {
                $lead_proposed_time = $m[0];
            }
        }

        /* Instrucciones para agendar demo usando el JSON de disponibilidad.
         * Dinámica nueva (grupo 306, prompt 03): el agente ya no elige entre una lista, solo
         * redacta la oferta primaria que ya resolvió el sistema — bloque PROPIO, sin tocar el de
         * abajo (los leads de la dinámica actual lo siguen usando tal cual, byte a byte). */
        if ($usa_experiencia_nueva) {
            $availability_context .= "\n\nINSTRUCCIONES PARA AGENDAR:";
            if ($oferta_primaria['hay_disponibilidad']) {
                if ($contrato_flexible_activo) {
                    /* La contracara de la apertura flexible del bloque de arriba. Las tres líneas de
                     * la rama de abajo son incompatibles con ella (ordenan nombrar la hora y
                     * prohíben la pregunta abierta), así que se reemplazan enteras — no se apilan. */
                    $availability_context .= "\n- Ofrecé la apertura FLEXIBLE del bloque de arriba: ahora mismo o cuando le quede cómodo. Un solo mensaje, sin lista y sin hora.";
                    $availability_context .= "\n- Recién si el lead pide ver opciones, o te dice que ahora no puede: ofrecele UN horario concreto, el de la OFERTA PRIMARIA, copiado del JSON. Ahí sí nombrás la hora y la declarás en horarios_ofrecidos.";
                    /* Las dos prohibiciones de la rama con hora valen para TODO el tramo, no sólo
                     * para ella: la apertura flexible cambió QUÉ se ofrece, no que haya que ofrecer
                     * algo. Se reponen acá reescritas, porque las de abajo se contradicen con la
                     * apertura ("siempre una hora concreta") y apilarlas sería darle al modelo dos
                     * órdenes opuestas en el mismo bloque. */
                    $availability_context .= "\n- PROHIBIDO ofrecer franjas del día. \"A la tarde\", \"a la mañana\", \"más tarde\" no son ni la apertura flexible ni una hora concreta: son la forma vieja de agendar. La apertura ofrece \"ahora mismo\"; cuando haya que nombrar una hora, es una hora exacta copiada del JSON.";
                    $availability_context .= "\n- PROHIBIDO devolver SOLO una pregunta abierta (\"¿a qué hora te queda cómodo?\", \"¿qué día te sirve?\") sin ofrecer nada. La apertura flexible SÍ ofrece algo concreto: ofrece hacerla ya mismo. La pregunta va DESPUÉS de esa oferta y en el mismo mensaje, nunca sola.";
                } else {
                    $availability_context .= "\n- Ofrecé LA OFERTA PRIMARIA nombrando la hora: el mensaje tiene que sonar a \"si querés te la dejo lista para {$oferta_primaria['texto_referencia']} — ¿te sirve?\". Si el lead te dice que a esa hora no puede, recién ahí ofrecés el momento siguiente, otra vez uno solo y con hora.";
                    $availability_context .= "\n- PROHIBIDO ofrecer franjas del día. \"A la tarde\", \"a la mañana\", \"más tarde\", \"cuando quieras\" no son ofertas: son la forma vieja de agendar. Siempre una hora concreta copiada del JSON.";
                    $availability_context .= "\n- PROHIBIDO devolver la pregunta abierta sin haber ofrecido nada (\"¿a qué hora te queda cómodo?\", \"¿qué día te sirve?\") cuando el bloque OFERTA PRIMARIA trae un momento disponible. Esa pregunta solo vale si el bloque dice que NO hay disponibilidad.";
                }
            } else {
                $availability_context .= "\n- Ofrecé LA OFERTA PRIMARIA de arriba, no una lista de horarios. El mensaje tiene que sonar a \"si querés, hoy mismo te la preparo para que la pruebes — ¿en qué horario te queda cómodo?\".";
            }
            $availability_context .= "\n- PROHIBIDO enumerar rangos de horarios, salvo que el lead pida explícitamente qué opciones hay.";
            $availability_context .= "\n- Si el lead propone un horario concreto, verificalo en el JSON granular de disponibilidad de abajo.";
            $availability_context .= "\n- Si el horario que pidió no está disponible, ofrecé el horario más cercano que sí lo esté — de nuevo, uno solo, no una lista.";
            /* 🔴 El argumento de la computadora, en UNA sola versión por dinámica. Con el contrato
             * flexible prendido, la conclusión de la versión de siempre ("tiene que avisar a qué
             * hora") empuja a pedir una hora en la apertura, que es justo lo contrario de lo que el
             * bloque OFERTA PRIMARIA acaba de ordenar. El hecho es el mismo; cambia adónde lleva. */
            if ($contrato_flexible_activo) {
                $availability_context .= "\n- La demo se hace desde una COMPUTADORA. Si el lead está en el teléfono, puede ver la página y el video ahí, pero la recorrida se hace en la compu: por eso la apertura NO le pide una hora. Cuando él te diga cuándo va a poder sentarse frente a la compu, ESA es la hora que se agenda.";
            } else {
                $availability_context .= "\n- La demo se hace desde una COMPUTADORA. Si el lead está en el teléfono, puede ver la página y el video ahí, pero tiene que avisar a qué hora va a poder sentarse frente a la compu — esa es la hora que se agenda.";
            }
            /* El número NO se escribe a mano: viene del mismo valor que armó la grilla (ver el
             * comentario largo de $minimo_minutos_desde_ahora, más arriba). Hasta la misión 46 acá
             * decía "Mínimo 15 minutos" literal y encima le PROHIBÍA al agente decir "ahora mismo",
             * contradiciendo a agentes/lead/recursos/v2/demo_agenda.md, que le manda decir
             * exactamente eso. Dos fuentes para el mismo invariante, y ganaba la equivocada.
             * Si el valor no llegó (sólo posible por un bug del armado), se omite la línea entera:
             * mejor sin instrucción que con un número inventado. */
            if ($minimo_minutos_desde_ahora !== null) {
                $availability_context .= "\n- Mínimo {$minimo_minutos_desde_ahora} minutos desde ahora: son los que el lead tarda en completar el formulario y "
                    . "mirar el video de introducción, mientras la demo se prepara sola por debajo. Eso NO es una espera "
                    . "antes de entrar: el lead entra a la página en el momento en que le pasás el link. Podés decirle "
                    . "que la puede hacer ahora mismo.";
            }
            $availability_context .= "\n- Si el slot está disponible: confirmalo al lead y devolvé agendar_demo con demo_id, demo_date (formato Y-m-d), demo_start_time (formato HH:MM). NO incluyas demo_end_time; el servidor lo calcula.";
            $availability_context .= "\n- El demo_id debe corresponder a una demo que tenga ese slot disponible en el JSON.";
            /* Ventana extendida (misión 47, franja negociable desde la tarea 62): NO es la oferta
             * por defecto. Aparece solo cuando el lead dice que no se puede comprometer a un
             * horario. El "hasta" del bloque VENTANA EXTENDIDA es el TOPE; si el lead nombra un
             * "hasta" propio más corto ("de 12 a 18"), esa franja se pide con `ventana_hasta` y
             * el SERVIDOR la valida y la escribe — el modelo sigue sin escribir demo_end_time. */
            $availability_context .= "\n- VENTANA EXTENDIDA: no la ofrezcas de entrada. El comportamiento normal sigue siendo un horario de inicio con una hora de duración.";
            $availability_context .= "\n- Solo si el lead te dice que no puede comprometerse a un horario puntual: preguntale A PARTIR DE QUÉ HORA ya estaría disponible y HASTA QUÉ HORA quiere poder probarla. El tope para ese horario es el \"hasta\" que figure en el bloque VENTANA EXTENDIDA: no lo calculás, no lo redondeás y no lo estirás.";
            $availability_context .= "\n- Si el lead nombra su propio \"hasta\" (\"la voy a probar hasta más o menos las seis\"), usá ESA hora como fin de la ventana, siempre que no pase el tope del bloque. Si pide más que el tope, ofrecele hasta el tope y decíselo con naturalidad.";
            $availability_context .= "\n- Cuando ofrezcas la ventana extendida, dejá claro el compromiso sin sonar a reproche: le reservamos la instancia todo ese tiempo para él, y a cambio necesitamos que se tome alrededor de una hora de verdad para recorrerla. La ventana es HASTA CUÁNDO PUEDE ENTRAR, no cuánto dura la demo.";
            $availability_context .= "\n- Para confirmar una ventana extendida devolvé agendar_demo con ventana_extendida: true, además de demo_id, demo_date y demo_start_time. Si el lead nombró su propio \"hasta\", agregá ventana_hasta: \"HH:MM\" con esa hora (copiada de lo que dijo el lead, nunca mayor que el tope del bloque); si no lo nombró, NO mandes ventana_hasta y el servidor reserva hasta el tope. La hora de fin la valida y la escribe siempre el servidor: vos NUNCA mandás demo_end_time, ni en la ventana extendida ni en una demo normal.";
            $availability_context .= "\n- PROHIBIDO calcular una fecha por tu cuenta. No hagas aritmética de calendario nunca. Para saber qué fecha es 'el jueves', 'mañana' o 'el viernes que viene', leé la tabla CALENDARIO de arriba o la clave del JSON de disponibilidad (las claves ya vienen con el nombre del día: \"jueves 2026-07-16\").";
            $availability_context .= "\n- demo_date se COPIA LITERALMENTE de la parte Y-m-d de una clave del JSON de disponibilidad. No se escribe de memoria, no se deduce, no se calcula.";
            $availability_context .= "\n- demo_start_time se COPIA LITERALMENTE de un horario que figure en la lista de slots de ESA demo en ESA fecha. Si el horario que pidió el lead no está en esa lista, NO está disponible — punto. No importa cuán claro haya sido el lead ni cuánto lo haya pedido: no se confirma.";
            $availability_context .= "\n- Si la fecha o el horario que querés confirmar no están en el JSON, NO confirmes nada: informale al lead con naturalidad y ofrecé el más cercano que sí figure — uno solo, no una lista.";
            $availability_context .= "\n- El servidor verifica cada agendar_demo contra los slots que te mandó. Un horario que no salga exactamente de esa lista se descarta y el mensaje no sale — no hay forma de forzarlo.";
            $availability_context .= "\n- DECLARÁ en el campo \"horarios_ofrecidos\" del JSON cada horario o rango que tu mensaje MENCIONA (no lo que está disponible en general, solo lo que el texto ofrece). Un ítem por horario: {\"fecha\": \"Y-m-d\", \"desde\": \"HH:MM\", \"hasta\": \"HH:MM\"} (la oferta primaria es un solo ítem con desde igual a hasta). Si tu mensaje no ofrece ningún horario, mandá un array vacío []. Esta declaración NO es opcional cuando el mensaje ofrece horarios: es la única forma que tiene el sistema de saber qué prometiste sin leer prosa, y lo revalida justo antes de enviar.";
            if ($contrato_flexible_activo) {
                /* El contrato del campo nuevo y su control viajan en la misma mitad del despliegue:
                 * el código. Si esta línea existe, la guarda que la verifica también. */
                $availability_context .= "\n- \"oferta_flexible\": true va SOLO cuando tu mensaje ofrece la demo sin nombrar ninguna hora. Si tu texto nombra una hora, ese campo NO va y la hora se declara en horarios_ofrecidos. El servidor compara las dos cosas: si declarás flexible y el texto igual nombra una hora, el mensaje se frena para revisión humana.";
            }
        } else {
            $availability_context .= "\n\nINSTRUCCIONES PARA AGENDAR:";
            $availability_context .= "\n- Analizá el historial de la conversación para determinar qué fecha y hora quiere el lead (puede decir \"hoy\", \"mañana\", \"el jueves\", \"a las 16\", etc.).";
            $availability_context .= "\n- Verificá que ese slot esté disponible en el JSON de arriba para la demo correspondiente.";
            $availability_context .= "\n- Si el slot está disponible: confirmalo al lead y devolvé agendar_demo con demo_id, demo_date (formato Y-m-d), demo_start_time (formato HH:MM). NO incluyas demo_end_time; el servidor lo calcula.";
            $availability_context .= "\n- Si el slot NO está disponible: informale al lead con naturalidad y ofrecé las alternativas más cercanas disponibles.";
            $availability_context .= "\n- El demo_id debe corresponder a una demo que tenga ese slot disponible en el JSON.";
            $availability_context .= "\n- Nunca confirmes un horario que no aparezca en el JSON de disponibilidad.";
            $availability_context .= "\n- Para OFRECER horarios al lead, usá SIEMPRE el texto de 'DISPONIBILIDAD EN RANGOS LEGIBLES' (bloques por turno) — nunca enumeres todos los slots del JSON uno por uno, queda un mensaje larguísimo y robótico. El JSON granular es solo para validar el horario que el lead elige y para el demo_id.";
            $availability_context .= "\n- PROHIBIDO calcular una fecha por tu cuenta. No hagas aritmética de calendario nunca. Para saber qué fecha es 'el jueves', 'mañana' o 'el viernes que viene', leé la tabla CALENDARIO de arriba o la clave del JSON de disponibilidad (las claves ya vienen con el nombre del día: \"jueves 2026-07-16\").";
            $availability_context .= "\n- demo_date se COPIA LITERALMENTE de la parte Y-m-d de una clave del JSON de disponibilidad. No se escribe de memoria, no se deduce, no se calcula.";
            $availability_context .= "\n- demo_start_time se COPIA LITERALMENTE de un horario que figure en la lista de slots de ESA demo en ESA fecha. Si el horario que pidió el lead no está en esa lista, NO está disponible — punto. No importa cuán claro haya sido el lead ni cuánto lo haya pedido: no se confirma.";
            $availability_context .= "\n- Si la fecha o el horario que querés confirmar no están en el JSON, NO confirmes nada: informale al lead con naturalidad y ofrecé las alternativas reales más cercanas que sí figuren.";
            $availability_context .= "\n- El servidor verifica cada agendar_demo contra los slots que te mandó. Un horario que no salga exactamente de esta lista se descarta y el mensaje no sale — no hay forma de forzarlo.";
        }

        if ($lead_proposed_time !== '') {
            $availability_context .= "\n- El lead propuso el horario: \"{$lead_proposed_time}\". Verificá si ese horario aparece en el JSON de disponibilidad.";
        }

        /*
         * Instrucción crítica para la segunda llamada: Claude ya tiene los slots en el JSON.
         * Se reemplaza la prohibición absoluta de solicita_disponibilidad por una regla
         * matizada: solo puede devolverla si el lead pidió una fecha que NO está en el JSON
         * (demasiado lejana), junto con dia_solicitado (vocabulario cerrado) para que el
         * sistema la resuelva y la consulte. Para cualquier fecha que SÍ aparece en el JSON
         * (con o sin slots), debe responder
         * directamente sin volver a pedir disponibilidad.
         */
        $availability_context .= "\n\n⚠️ ATENCIÓN - SEGUNDA LLAMADA: El sistema YA te trajo los horarios disponibles en el JSON de arriba.";
        $availability_context .= "\n- Si la fecha que pidió el lead SÍ aparece en el JSON (con o sin slots): usá esa info. Si tiene slots, ofrecelos. Si aparece SIN slots, significa que no hay disponibilidad ese día: informá al lead y ofrecé alternativas cercanas del JSON. NO vuelvas a pedir disponibilidad para una fecha que ya está en el JSON.";
        $availability_context .= "\n- Si el lead pidió un día que NO aparece en el JSON (más lejano que la ventana que te mandamos): devolvé solicita_disponibilidad: true junto con dia_solicitado. NUNCA una fecha: dia_solicitado acepta solo estos valores — 'manana', 'pasado_manana', un día de semana ('lunes'..'domingo', que el sistema resuelve como la próxima ocurrencia a partir de mañana), un día de semana con sufijo _proximo ('jueves_proximo' = el jueves de la semana siguiente), o '+N' (N días desde hoy, ej. '+10'). El sistema calcula la fecha; vos no.";
        $availability_context .= "\n- Si el lead pidió un día sin especificar hora (ej: 'el sábado') y ese día está en el JSON con slots: ofrecele directamente los horarios disponibles de ese día.";
        /* FIX (correctivo grupo 308/prompt 03, fix A): en la dinámica nueva el email no se pide
         * para hacer la demo -- el acceso es el link de la página inmersiva (ver el bloque que
         * arma build_demo_experiencia_context() en build_user_content()). Pedirlo acá, sin
         * condicionar por dinámica, contradecía de frente a ese bloque. La rama $usa_experiencia_nueva
         * ya existe en este mismo método (línea ~348, grupo 306) y gobierna el resto del bloque
         * INSTRUCCIONES PARA AGENDAR de acá abajo: se reutiliza la misma variable, no se introduce
         * una segunda forma de decidir la dinámica. */
        $availability_context .= $usa_experiencia_nueva
            ? "\n- Si el lead pidió un horario concreto disponible: confirmalo aclarando si es mañana o tarde."
            : "\n- Si el lead pidió un horario concreto disponible: confirmalo aclarando si es mañana o tarde, y pedile el email (Paso 3 del protocolo).";

        /*
         * Regla de inferencia AM/PM: las demos son en horario diurno/laboral. Claude debe
         * usar sentido común para interpretar horas ambiguas y siempre aclarar el turno
         * al confirmar para que el lead pueda corregir si eligió el otro.
         */
        $availability_context .= "\n\nINTERPRETACIÓN DE HORARIOS (AM/PM):";
        $availability_context .= "\n- Las demos son siempre en horario diurno/laboral. Si el lead dice una hora ambigua ('a las 5', 'a las 9'), inferí con sentido común: nadie agenda una demo de madrugada.";
        $availability_context .= "\n- 'A las 5', 'a las 6', 'a las 7' sin aclaración → casi siempre es PM (17, 18, 19hs). 'A las 9', 'a las 10', 'a las 11' → casi siempre AM (mañana).";
        $availability_context .= "\n- Si el lead aclara explícitamente ('a las 5 de la tarde', 'a las 9 de la mañana'), respetá eso.";
        $availability_context .= "\n- SIEMPRE que confirmes un horario, aclarás si es de la mañana o de la tarde (ej: 'el sábado a las 10 de la mañana'), para que el lead pueda corregirte si quería el otro turno.";
        $availability_context .= "\n- Si una hora ambigua podría caer fuera del rango en una interpretación pero dentro en la otra (ej: 'a las 8' → 8am está en rango, 20hs no), elegí la interpretación que caiga dentro del horario disponible y confirmala aclarando el turno, para que el lead corrija si hace falta.";

        /* Pasar el estado para inyectar la sección FAQ solo cuando corresponde */
        $system       = $this->build_system_prompt();
        $user_content = $this->build_user_content($lead, $is_followup, $availability_context, $intencion_forzada);
        $model        = LeadAiProveedor::modelo();
        $http         = $this->build_http_client();

        /* Segunda llamada a Claude con disponibilidad como contexto adicional (con soporte de tool use). */
        $system_payload = [
            [
                'type'          => 'text',
                'text'          => $system,
                'cache_control' => ['type' => 'ephemeral'],
            ],
        ];

        /* Recursos consultados con éxito en ESTA llamada. Arranca vacío a propósito: lo que el
         * agente haya leído en la primera no está en su contexto ahora, así que tampoco puede
         * usarlo como respaldo acá. Salvo los precios vigentes, que esta llamada también lleva en su contexto. */
        $recursos_leidos = [self::FUENTE_PRECIOS_VIGENTES];

        /* Mismo gate que en la primera llamada, con el mismo segundo intento cuando frena.
         * Este tramo fuerza revisión humana por estado
         * (ESTADOS_REQUIEREN_SUPERVISION_AGENDAMIENTO) cuando el interruptor global de Cuenta está
         * prendido (condicional desde el 1/9/2026, ver retencion_por_tramo_de_agenda_activa()),
         * pero eso protege el AGENDAMIENTO, no lo que el mensaje afirma: un lead que acepta un
         * horario y de paso pregunta algo del sistema se lleva las dos cosas en la misma
         * respuesta, y sin esto la segunda mitad saldría sin respaldo documental — con o sin esa
         * otra protección. Coordinar la agenda es `conversacional` y no exige fuentes, así que el
         * camino normal no se toca. */
        $parsed = $this->generar_paquete_verificado(
            $lead,
            $system_payload,
            $system,
            $user_content,
            self::MAX_TOKENS_RESPUESTA,
            $http,
            $model,
            $respaldo_deepseek,
            'LeadAiService [SEGUNDA LLAMADA - con disponibilidad]',
            $recursos_leidos
        );

        /*
         * GUARD DURO (lead #12, 13/7/2026): el payload de Claude no es autoritativo sobre el
         * calendario. Antes de dejar que un agendar_demo siga viaje (y sobre todo antes de que el
         * mensaje que confirma ese horario quede escrito y con countdown de auto-envío), se verifica
         * que la fecha y la hora existan LITERALMENTE en los slots que el servidor le mandó a Claude
         * en esta misma llamada. No se re-consulta el calendario: se compara contra $availability_data,
         * que es exactamente lo que el modelo tuvo delante. Cualquier otra cosa es una alucinación.
         */
        $parsed = $this->descartar_agendamiento_fuera_de_slots(
            $lead, $parsed, $availability_data, is_array($ventanas_extendidas) ? $ventanas_extendidas : [], $respaldo_deepseek
        );

        /*
         * COHERENCIA DE FECHA BLOQUEANTE (hueco #4, 6/7/2026 — ahora bloqueante desde el prompt
         * 350, lead #12, 13/7/2026): antes este check solo logueaba. El slot puede ser válido (pasó
         * el guard de arriba) y aun así el TEXTO del mensaje nombrarle al lead un día de semana
         * distinto al que quedó reservado — exactamente el caso del lead #12, cuyo mensaje decía
         * "jueves 17" cuando el 17 de julio de 2026 era viernes. En ese caso el agendamiento se
         * conserva (el slot es real), pero el mensaje se deriva a revisión humana antes de salir. */
        $parsed = $this->verificar_coherencia_dia_mensaje($lead, $parsed);

        /*
         * FIX (hueco #1, 6/7/2026): esta respuesta es la SEGUNDA llamada de la cadena de
         * agendamiento (came_from_availability_request = true). Desde la óptica de Claude la
         * disponibilidad "ya se resolvió", así que devuelve solicita_disponibilidad: false y
         * estado calificado. Pero el mensaje resultante es justamente el que ofrece los horarios
         * al lead, así que el ESTADO se eleva a solicita_disponibilidad siempre (pertenece al
         * tramo de agenda pase lo que pase). La VERIFICACIÓN que acompañaba esa elevación era
         * incondicional hasta el 1/9/2026; desde esa fecha depende del interruptor global de
         * Cuenta (ver el bloque de abajo). Se fuerza el estado acá, salvo que Claude ya haya
         * escalado el estado por su cuenta (ej. demo_agendada tras confirmar el slot, o pidió
         * otra vez disponibilidad porque la fecha cae fuera del JSON). No pisar esos casos: solo
         * elevar cuando el estado sugerido quedó por debajo del tramo (típicamente 'calificado' o
         * vacío).
         */
        if ($came_from_availability_request) {
            $estado_segunda = isset($parsed['estado_sugerido']) ? trim((string) $parsed['estado_sugerido']) : '';
            $ya_pidio_disp  = ! empty($parsed['solicita_disponibilidad']);
            $ya_en_tramo    = false;
            if ($estado_segunda !== '') {
                $ps_segunda  = LeadPipelineStatus::ensure_exists($estado_segunda);
                $ya_en_tramo = in_array($ps_segunda->slug, self::ESTADOS_REQUIEREN_SUPERVISION_AGENDAMIENTO, true);
            }
            if (! $ya_en_tramo && ! $ya_pidio_disp) {
                /* La ELEVACIÓN DE ESTADO no se gatea: el mensaje que ofrece horarios pertenece al
                 * tramo de agenda pase lo que pase. Lo que sí depende del interruptor global
                 * (1/9/2026) es la RETENCIÓN: sin él, create_message_and_update_lead() no difiere
                 * este paquete por este motivo (aunque puede seguir reteniéndolo por otro). */
                $parsed['estado_sugerido'] = 'solicita_disponibilidad';
                /* 22/10/2026: solo si el lead TODAVÍA está fuera del tramo. Retener el mensaje que mete al
                 * lead en el tramo va con el momento en que el latch de Lead::booted() prende el escudo.
                 * Con el lead ya adentro y el escudo apagado a mano, esto no puede volver a retener nada. */
                if ($this->retencion_por_tramo_de_agenda_activa()
                    && ! in_array((string) $lead->status, Lead::ESTADOS_VENTANA_VERIFICACION_MENSAJES, true)
                ) {
                    $parsed['requiere_verificacion'] = true;
                }
                Log::channel('daily')->debug('LeadAiService: mensaje de disponibilidad elevado a solicita_disponibilidad (herencia de tramo).', [
                    'lead_id'         => $lead->id,
                    'estado_original' => $estado_segunda,
                ]);
            }
        }

        /*
         * GUARD (grupo 328, prompt 02): un mensaje que no declara horarios es invisible para la
         * revalidación del grupo 306 (no hay nada que revalidar), así que es exactamente el
         * mensaje mal formado que ningún control mira. Caso de origen: lead 30, 4/8/2026, "puede
         * ser hoy a la tarde o mañana" -- horarios_ofrecidos quedó vacío y el mensaje salió solo.
         * Sin la condición de hay_disponibilidad, esto marcaría también los mensajes legítimos
         * que preguntan qué día le sirve al lead porque no hay slots.
         */
        /* 🔴 La excepción de la APERTURA FLEXIBLE, y por qué NO afloja la guarda.
         *
         * Una oferta flexible, por definición, no declara horarios: el mensaje no nombra ninguna
         * hora. Sin esta excepción, la apertura flexible caería siempre acá y todos esos mensajes
         * quedarían trabados — el escenario exacto que el orden de despliegue prohíbe.
         *
         * Pero declararse flexible NO es un salvoconducto: es una AFIRMACIÓN que el servidor
         * verifica, y la credencial se otorga sólo si pasa las CINCO verificaciones de abajo:
         *
         *   1. La marca es un true de verdad y no un `"false"` de string (declara_oferta_flexible()).
         *   2. El texto se puede leer (si no, no hay con qué verificar nada).
         *   3. Es la APERTURA: el lead todavía no está en el tramo de agenda.
         *   4. El texto no afirma que el trabajo ya arrancó (afirma_trabajo_en_curso()).
         *   5. El texto no nombra ninguna hora (mensaje_menciona_una_hora()).
         *
         * Si falla cualquiera, el mensaje se frena lo mismo que antes de esta misión — con otra nota,
         * porque "el modelo pelea con el guion" no es lo mismo que "el modelo se olvidó de declarar",
         * y el setter necesita distinguirlos. Y con el contrato apagado el campo se ignora entero. */
        $declaro_flexible = $contrato_flexible_activo
            && $this->declara_oferta_flexible(isset($parsed['oferta_flexible']) ? $parsed['oferta_flexible'] : null);

        /* 🔴 FAIL-SAFE, y su dirección es TODO el punto. `mensaje_sugerido` lo escribe el modelo y
         * llega crudo (misma clase de error ya registrada en LeadMessage::horarios_ofrecidos_cubren()).
         * Hasta la revisión de esta rama, un texto no escalar o vacío caía a '' y ''-no-nombra-hora
         * daba `flexible_creible = true`: o sea que el mensaje MENOS legible del sistema era el que
         * se salteaba la guarda. Al revés: si el texto no se puede leer, no se puede verificar la
         * afirmación del modelo, y una afirmación que no se puede verificar no vale. Sin texto no
         * hay credencial. */
        $texto_es_legible = isset($parsed['mensaje_sugerido'])
            && is_scalar($parsed['mensaje_sugerido'])
            && trim((string) $parsed['mensaje_sugerido']) !== '';
        $texto_sugerido   = $texto_es_legible ? (string) $parsed['mensaje_sugerido'] : '';

        /* 🔴 LA CREDENCIAL VALE SÓLO EN LA APERTURA, y esto es lo que impide que el bug del lead 30
         * vuelva por la ventana. Sin esta condición alcanzaba con que el modelo mandara
         * `oferta_flexible: true` en CUALQUIER mensaje del tramo, y el escenario real es feo: el
         * lead contesta "dale, ahora mismo", el modelo responde "genial, ahora mismo te la preparo y
         * te paso el link" con la marca flexible y SIN `agendar_demo`, el mensaje sale solo, no se
         * agenda nada, no hay link, y el lead se queda esperando. Es textualmente el caso del 4/8/2026.
         *
         * El criterio es mecánico y tiene dos mitades, las dos obligatorias:
         *
         *   1. El lead TODAVÍA NO está en el tramo de agenda. Una apertura es, por definición, lo
         *      primero que se le dice sobre la demo: viene de `calificado` y este mensaje lo eleva a
         *      `solicita_disponibilidad` (la elevación la hace create_pending_agendamiento_message(),
         *      o sea DESPUÉS de este punto, así que acá $lead->status todavía es el estado previo).
         *      Si el lead ya estaba en el tramo, esto no es una apertura: es una respuesta a algo que
         *      él contestó, y ahí una oferta sin hora y sin agendar_demo es justamente el mensaje que
         *      la guarda existe para atrapar.
         *   2. El texto no AFIRMA que el trabajo ya arrancó ni que el turno ya está tomado
         *      (afirma_trabajo_en_curso(): gerundios y formas ya-hechas, nunca presente simple).
         *
         * Ante la duda, frena: un freno de más cuesta una revisión humana; uno de menos cuesta un
         * lead esperando un link que no llega. */
        $es_la_apertura = ! in_array((string) $lead->status, self::ESTADOS_REQUIEREN_SUPERVISION_AGENDAMIENTO, true);

        $flexible_creible = $declaro_flexible
            && $texto_es_legible
            && $es_la_apertura
            && ! $this->afirma_trabajo_en_curso($texto_sugerido)
            && ! $this->mensaje_menciona_una_hora($texto_sugerido);

        if ($usa_experiencia_nueva
            && ! empty($oferta_primaria['hay_disponibilidad'])
            && empty($parsed['agendar_demo'])
            && empty($parsed['horarios_ofrecidos'])
            && ! $flexible_creible
        ) {
            $parsed['requiere_verificacion'] = true;

            if ($declaro_flexible) {
                /* La nota dice CUÁL de las cuatro verificaciones falló: son problemas distintos y el
                 * setter necesita saber si el modelo peleó con el guion, si contestó fuera de lugar
                 * o si el paquete llegó roto. */
                if (! $texto_es_legible) {
                    $motivo_flexible = 'el mensaje sugerido llegó vacío o ilegible, así que no hay '
                        . 'texto contra el cual verificar esa afirmación';
                } elseif (! $es_la_apertura) {
                    $motivo_flexible = 'el lead ya estaba en el tramo de agenda: una oferta flexible '
                        . 'sólo vale como APERTURA, y acá correspondía agendar o nombrar un horario';
                } elseif ($this->afirma_trabajo_en_curso($texto_sugerido)) {
                    $motivo_flexible = 'el texto afirma que la instancia ya se está preparando o que '
                        . 'el turno ya está tomado, pero el paquete no trae ningún agendar_demo';
                } else {
                    $motivo_flexible = 'el texto nombra una hora, y esa hora no está declarada en '
                        . 'horarios_ofrecidos';
                }

                $parsed['nota_para_setter'] = 'El mensaje se declaró como oferta flexible (sin horario) pero '
                    . $motivo_flexible . '. Revisá antes de enviar.';

                Log::channel('disponibilidad')->warning(
                    '[DISPONIBILIDAD] Oferta flexible declarada pero no verificable: marcado para revisión.',
                    [
                        'lead_id'          => $lead->id,
                        'motivo'           => $motivo_flexible,
                        'lead_status'      => (string) $lead->status,
                        'texto_referencia' => $oferta_primaria['texto_referencia'],
                        'mensaje_sugerido' => $texto_sugerido,
                    ]
                );
            } else {
                $parsed['nota_para_setter']       = 'El mensaje no ofrece un horario concreto pese a que el sistema '
                    . 'resolvió una oferta primaria disponible (' . $oferta_primaria['texto_referencia'] . '). '
                    . 'Revisá antes de enviar.';

                Log::channel('disponibilidad')->warning(
                    '[DISPONIBILIDAD] Mensaje sin horarios_ofrecidos con oferta primaria disponible: marcado para revisión.',
                    [
                        'lead_id'           => $lead->id,
                        'texto_referencia'  => $oferta_primaria['texto_referencia'],
                        'mensaje_sugerido'  => isset($parsed['mensaje_sugerido']) ? $parsed['mensaje_sugerido'] : '',
                    ]
                );
            }
        } elseif ($flexible_creible
            && ! empty($oferta_primaria['hay_disponibilidad'])
            && empty($parsed['agendar_demo'])
            && empty($parsed['horarios_ofrecidos'])
        ) {
            /* 🔴 El `[]` lo escribe PHP, no el modelo. Río abajo, el permiso para saltar el margen
             * de la cadena flexible (ver LeadMessage::ultima_oferta_fue_flexible()) exige, entre
             * otras cosas, `horarios_ofrecidos === []` en el mensaje enviado, y el cast `array`
             * distingue `[]` de `null`. Si dependiera de que el modelo mandara el campo, el permiso
             * existiría o no según el humor de la generación.
             *
             * ⚠️ Pero el `[]` NO es la marca de "esto fue una oferta flexible", y ese error ya se
             * cometió una vez en esta misma rama: el prompt le pide SIEMPRE al modelo mandar `[]`
             * cuando no ofrece horarios, así que el `[]` también lo escriben mensajes que nunca
             * fueron flexibles. Por eso el permiso verifica además el TEXTO del mensaje enviado. */
            $parsed['horarios_ofrecidos'] = [];
        }

        return $this->create_message_and_update_lead($lead, $parsed, $is_followup, $calendar_snapshot, $respaldo_deepseek);
    }

    /**
     * Regenera la sugerencia que reemplaza a un mensaje rechazado por horario ofrecido caducado
     * (grupo 330, prompt 02, lead 30 el 4/8/2026). El mensaje que reemplaza a una oferta caducada
     * es OTRO mensaje de oferta: si se regenera por la primera llamada (generate_suggestion(), sin
     * JSON de disponibilidad ni oferta primaria), el modelo queda sin horario y contesta un ack sin
     * agendar nada ni pasar el link ("Dale, Brisa... ahora mismo te lo preparo" -- frase que además
     * el guion prohíbe explícitamente). La regeneración tiene que entrar por el mismo camino que
     * produjo el mensaje original.
     *
     * Envuelve generate_suggestion_with_availability() (protected, no se le cambia la visibilidad
     * ni se duplica su lógica) con came_from_availability_request = true, igual que si el modelo
     * hubiera pedido disponibilidad. Sin fecha específica: la ventana por defecto ya incluye hoy.
     *
     * Fail-safe obligatorio: si la generación con disponibilidad tira excepción, cae a
     * generate_suggestion() (el camino viejo) y lo deja logueado en el canal `disponibilidad` --
     * misma degradación segura que ya usa el resto del flujo. Nunca deja al lead sin ninguna
     * sugerencia.
     *
     * Se llama SOLO desde LeadSuggestionSendService::send_suggestion(), en el bloque de
     * revalidación de horarios caducados (grupo 306, prompt 04) -- esta regeneración no dispara
     * otra revalidación dentro del MISMO request: el bloque de caducidad corre en send_suggestion()
     * (al aprobar/enviar un mensaje), no acá (al generarlo). La sugerencia nueva vuelve a declarar
     * horarios_ofrecidos y va a pasar por SU PROPIA revalidación recién cuando alguien la apruebe a
     * su vez -- son dos aprobaciones distintas, no una recursión.
     *
     * @param Lead $lead        Lead fresco (el llamador pasa $lead->fresh()).
     * @param bool $is_followup true si el mensaje original que caducó era un seguimiento.
     *
     * @return LeadMessage
     */
    public function regenerar_sugerencia_por_horario_caducado(Lead $lead, bool $is_followup): LeadMessage
    {
        try {
            return $this->generate_suggestion_with_availability($lead, $is_followup, null, true);
        } catch (\Throwable $e) {
            Log::channel('disponibilidad')->warning('[DISPONIBILIDAD] Fallo al regenerar sugerencia con disponibilidad fresca tras horario caducado; se genera por el camino viejo.', [
                'lead_id' => $lead->id,
                'error'   => $e->getMessage(),
            ]);

            return $this->generate_suggestion($lead, $is_followup);
        }
    }

    /**
     * Traduce el `dia_solicitado` que devuelve Claude (vocabulario cerrado, sin fechas) a una
     * fecha Y-m-d concreta, calculada por PHP con Carbon en timezone Argentina.
     *
     * Claude NO calcula fechas. Nunca. En testing (lead #12, 13/7/2026) calculó dos veces mal el
     * día de la semana en el mismo turno ("jueves" → 15/07 y después 17/07, cuando era el 16/07),
     * y sobre esa fecha inventada terminó confirmándole un horario al lead. La aritmética de
     * calendario es determinista y no tiene por qué pasar por un modelo de lenguaje.
     *
     * Vocabulario aceptado (case-insensitive, tolerante a acentos y guiones bajos):
     *   - 'manana' / 'mañana'                 → mañana
     *   - 'pasado_manana' / 'pasado mañana'   → hoy + 2
     *   - 'lunes' .. 'domingo'                → próxima ocurrencia de ese día de semana, contando desde MAÑANA
     *                                           (si hoy es lunes, 'lunes' = el lunes que viene, nunca hoy)
     *   - 'lunes_proximo' .. 'domingo_proximo'→ la ocurrencia SIGUIENTE a la anterior (una semana más)
     *   - '+N' (N entero, 1..60)              → hoy + N días
     *
     * Cualquier otro valor (incluido un Y-m-d, que Claude tiene prohibido emitir) devuelve null:
     * sin fecha específica, la ventana por defecto de 7 días de build_availability_json() ya cubre
     * el caso, y Claude puede volver a pedir disponibilidad en el turno siguiente.
     *
     * Desde el 17/10/2026 (misión flujo-lead-landing-closer) acepta también `'hoy'`, pero SOLO si el
     * llamador lo habilita con `$permitir_hoy`: lo usa `agendar_demo: {dia, hora}` de la demo directa,
     * donde "hoy a las 18" es un pedido legítimo. Para `dia_solicitado` de la grilla (el llamador
     * histórico) `'hoy'` sigue devolviendo null: la regla de esa dinámica es que jamás se agenda para
     * el día en curso, y no se cambia desde acá.
     *
     * @param string|null $dia          Valor crudo de `dia_solicitado` en el JSON de Claude.
     * @param bool        $permitir_hoy true para que `'hoy'` resuelva a la fecha de hoy.
     *
     * @return string|null Fecha Y-m-d, o null si no se pudo resolver.
     */
    protected function resolve_dia_solicitado(?string $dia, bool $permitir_hoy = false): ?string
    {
        if ($dia === null) {
            return null;
        }

        $raw = trim((string) $dia);
        if ($raw === '') {
            return null;
        }

        /* Normalizar: minúsculas, sin acentos, espacios → guion bajo. */
        $norm = mb_strtolower($raw, 'UTF-8');
        $norm = strtr($norm, [
            'á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ñ' => 'n', 'ü' => 'u',
        ]);
        $norm = preg_replace('/[\s\-]+/', '_', $norm);
        $norm = trim((string) $norm, '_');

        $now      = AppTime::now()->startOfDay();
        $tomorrow = $now->copy()->addDay();

        if ($norm === 'hoy') {
            return $permitir_hoy ? $now->format('Y-m-d') : null;
        }

        if ($norm === 'manana') {
            return $tomorrow->format('Y-m-d');
        }

        if ($norm === 'pasado_manana') {
            return $now->copy()->addDays(2)->format('Y-m-d');
        }

        /* '+N' o 'N' días desde hoy. */
        if (preg_match('/^\+?(\d{1,2})$/', $norm, $m_dias)) {
            $n = (int) $m_dias[1];
            if ($n >= 1 && $n <= 60) {
                return $now->copy()->addDays($n)->format('Y-m-d');
            }

            return null;
        }

        /* Días de semana (convención Carbon: 0=domingo .. 6=sábado). */
        $dias_semana = [
            'domingo'   => 0,
            'lunes'     => 1,
            'martes'    => 2,
            'miercoles' => 3,
            'jueves'    => 4,
            'viernes'   => 5,
            'sabado'    => 6,
        ];

        $es_proximo = false;
        $clave      = $norm;
        if (preg_match('/^(.+)_proximo$/', $norm, $m_prox)) {
            $es_proximo = true;
            $clave      = $m_prox[1];
        }

        if (! isset($dias_semana[$clave])) {
            return null;
        }

        /* Próxima ocurrencia de ese día de semana contando desde MAÑANA (nunca hoy: la regla de
         * negocio es que jamás se agenda para el día en curso). */
        $target = $tomorrow->copy();
        $limite = 0;
        while ($target->dayOfWeek !== $dias_semana[$clave] && $limite < 7) {
            $target->addDay();
            $limite++;
        }

        if ($es_proximo) {
            $target->addWeek();
        }

        return $target->format('Y-m-d');
    }

    /**
     * Descarta un `agendar_demo` cuya fecha u hora no figure EXACTAMENTE entre los slots que el
     * servidor le envió a Claude en esta llamada.
     *
     * Distingue dos fallas, ambas observadas en el lead #12 (13/7/2026):
     *   a) FECHA fuera de la ventana enviada  → Claude inventó un día que ni siquiera vio.
     *   b) HORA no disponible en esa fecha    → Claude ofreció un horario que el sistema descartó
     *                                            (por Google Calendar, otra demo, o el horario del closer).
     *
     * En ambos casos el paquete de agendamiento se descarta entero (agendar_demo + guardar_email,
     * que por protocolo viajan juntos), el estado baja a `solicita_disponibilidad` y el mensaje se
     * reemplaza por una respuesta correctiva con las alternativas reales. Si la llamada correctiva
     * falla, el paquete queda sin mensaje y se deriva a intervención humana: preferimos que Martín
     * escriba a mano antes que mandarle al lead una confirmación de un horario que no existe.
     *
     * @param Lead                 $lead
     * @param array<string, mixed> $parsed            Paquete JSON parseado de Claude.
     * @param array<string, mixed> $availability_data Salida de build_availability_json() de ESTA llamada.
     *
     * @return array<string, mixed> Paquete corregido.
     */
    protected function descartar_agendamiento_fuera_de_slots(
        Lead $lead,
        array $parsed,
        array $availability_data,
        array $ventanas_extendidas = [],
        ?RespaldoDeepSeek $respaldo_deepseek = null
    ): array {
        $respaldo_deepseek = $respaldo_deepseek ?? new RespaldoDeepSeek('agente_de_leads');
        if (empty($parsed['agendar_demo']) || ! is_array($parsed['agendar_demo'])) {
            return $parsed;
        }

        $agendar    = $parsed['agendar_demo'];
        $demo_id    = isset($agendar['demo_id'])         ? (int) $agendar['demo_id']                 : 0;
        $demo_date  = isset($agendar['demo_date'])       ? trim((string) $agendar['demo_date'])      : '';
        $demo_start = isset($agendar['demo_start_time']) ? trim((string) $agendar['demo_start_time']) : '';

        /* Normalizar hora a HH:MM (mismo criterio que apply_parsed_response()). */
        if ($demo_start !== '' && preg_match('/(\d{1,2}):(\d{2})/', $demo_start, $m_hora)) {
            $demo_start = str_pad($m_hora[1], 2, '0', STR_PAD_LEFT) . ':' . $m_hora[2];
        }

        $demos_json = isset($availability_data['demos']) && is_array($availability_data['demos'])
            ? $availability_data['demos']
            : [];

        /* Fechas (Y-m-d) efectivamente enviadas a Claude, y slots de la demo elegida en esa fecha.
         * Las claves del JSON vienen como "jueves 2026-07-16": se extrae el Y-m-d del final. */
        $fechas_enviadas = [];
        $slots_de_esa_demo_y_fecha = [];

        foreach ($demos_json as $demo_id_json => $slots_por_fecha) {
            if (! is_array($slots_por_fecha)) {
                continue;
            }
            foreach ($slots_por_fecha as $date_label => $slots) {
                if (! preg_match('/(\d{4}-\d{2}-\d{2})$/', (string) $date_label, $m_fecha)) {
                    continue;
                }
                $fecha = $m_fecha[1];
                $fechas_enviadas[$fecha] = true;

                if ((int) $demo_id_json === $demo_id && $fecha === $demo_date && is_array($slots)) {
                    $slots_de_esa_demo_y_fecha = array_map('strval', $slots);
                }
            }
        }

        $fecha_en_ventana = ($demo_date !== '' && isset($fechas_enviadas[$demo_date]));
        $hora_disponible  = ($demo_start !== '' && in_array($demo_start, $slots_de_esa_demo_y_fecha, true));

        /* ¿La instancia que pidió el modelo existe en la grilla que le mandamos? Se calcula acá
         * porque es el único lugar que tiene la grilla entera, y lo consume el clasificador del
         * motivo real: con un demo_id inventado, $slots_de_esa_demo_y_fecha queda vacío POR ESO, y
         * sin este dato el clasificador afirmaría "no quedan horarios disponibles en esa fecha" —
         * falso, hay slots de sobra en las otras instancias. */
        $demo_id_invalido = true;
        if ($demo_id > 0) {
            foreach (array_keys($demos_json) as $demo_id_clave) {
                if ((int) $demo_id_clave === $demo_id) {
                    $demo_id_invalido = false;
                    break;
                }
            }
        }

        /* El margen mínimo de anticipación decide qué se puede OFRECER, no si lo ya ofrecido sigue
         * en pie. La oferta primaria es SIEMPRE el primer slot que sobrevive al margen, así que
         * nace pegada al borde: al turno siguiente, cuando el lead acepta, el reloj ya la sacó de
         * la grilla y este guard la lee como "no disponible". Pasó con la lead Brisa el 25/8/2026:
         * 17:05 ofrecido 16:57, aceptado 16:58, y el sistema le contestó "uh, justo se ocupó" con
         * el horario libre.
         *
         * Este rescate sólo aplica si ESE (fecha, hora) figura en un mensaje que YA se le envió a
         * ESTE lead (lead_messages.horarios_ofrecidos); un horario que el lead pide por su cuenta y
         * no da el margen se sigue rechazando.
         *
         * 🔴 No "simplificar" esto pasándole margen 0 a la grilla de arriba: esa grilla es la que
         * el agente usa para OFRECER, y con margen 0 empieza a ofrecer turnos a un minuto vista que
         * la instancia no llega a preparar (el setup son 15 minutos antes). */
        if ($demo_id > 0 && $fecha_en_ventana && ! $hora_disponible) {
            $ventanas_sin_margen = null;
            if ($this->rescate_del_margen_seguro($lead, $demo_id, $demo_date, $demo_start, $ventanas_sin_margen)) {
                $hora_disponible = true;
                /* La ventana extendida del slot rescatado tiene que salir de la MISMA grilla
                 * margen-0: en la grilla con margen ese slot no existe, así que su entrada en
                 * $ventanas_extendidas tampoco. */
                $ventanas_extendidas = is_array($ventanas_sin_margen) ? $ventanas_sin_margen : [];

                Log::channel('disponibilidad')->info(
                    '[DISPONIBILIDAD] Horario ya ofrecido rescatado del margen de anticipación (generación).',
                    [
                        'lead_id'    => $lead->id,
                        'demo_id'    => $demo_id,
                        'demo_date'  => $demo_date,
                        'demo_start' => $demo_start,
                    ]
                );
            }
        }

        /* Ventana extendida (misión 47): el mismo criterio que para el horario. Si el agente la
         * pidió sobre un inicio que el bloque VENTANA EXTENDIDA no ofrecía, es una ventana que el
         * sistema nunca le mostró — y el mensaje que la acompaña ya le prometió al lead una hora
         * de fin. Se descarta el paquete entero, igual que un horario inventado. */
        /* El `usa_experiencia_demo_nueva()` va acá y no solo en el bloque que persiste, para que los
         * DOS traten la misma entrada igual: sin él, un `ventana_extendida: true` alucinado en un
         * lead de la dinámica actual hacía que este guard descartara el paquete entero mientras el
         * otro bloque lo agendaba como demo normal. Uno rechazaba y el otro aceptaba lo mismo. */
        $pidio_ventana     = ! empty($agendar['ventana_extendida']) && $lead->usa_experiencia_demo_nueva();
        $ventana_ofrecida  = true;
        /* `ventana_hasta` (tarea 62): la franja que el agente negoció con el lead ("de 12 a 18").
         * Solo se evalúa junto con `ventana_extendida: true`, y con el MISMO criterio que el
         * horario: si el "hasta" pedido no es una hora legible, no es posterior al inicio o se
         * pasa del tope que el sistema ofreció para ese slot, es una franja que nunca se mostró
         * — y el mensaje ya se la prometió al lead. Se descarta el paquete entero, igual que un
         * horario inventado, y la llamada correctiva reofrece. */
        $ventana_hasta_valida = true;
        if ($pidio_ventana) {
            $hasta_maximo     = $this->buscar_ventana_ofrecida($ventanas_extendidas, $demo_id, $demo_date, $demo_start);
            $ventana_ofrecida = $hasta_maximo !== null;

            /* isset y no array_key_exists: un `ventana_hasta: null` explícito se trata como
             * ausente (cae al tope automático), no como franja inválida. */
            if ($ventana_ofrecida && isset($agendar['ventana_hasta'])) {
                $ventana_hasta_valida = $this->normalizar_ventana_hasta($agendar['ventana_hasta'], $demo_start, $hasta_maximo) !== null;
            }
        }

        /* 🔴 Reagendado automático al próximo slot (misión reagendado-al-proximo-slot, 25/8/2026).
         *
         * Cuando el horario que el lead ACEPTA ya arrancó, el rescate del margen de acá arriba no
         * puede salvarlo: la grilla margen-0 sigue descartando lo que empezó
         * (compute_day_slots_for_demo(): `$is_today && $slot_start < $now_minutes`). Hasta el
         * 25/8/2026 acá se le devolvía la pelota al lead ("¿cuál te sirve?"), que es la peor
         * respuesta posible para alguien que acaba de decir que sí. Ahora se le corre el turno al
         * próximo slot del día y se le CONFIRMA, con el motivo real y el link.
         *
         * 🔴 Va acá, en GENERACIÓN, y NO en la aprobación: reagendar es cambiar la acción Y el texto
         * a la vez, y eso sólo se puede hacer mientras el mensaje es un borrador que nadie firmó.
         * Después de la aprobación, pisar el texto lo manda al lead con el nombre de un admin que
         * nunca lo leyó (clase registrada el 25/8/2026).
         *
         * Va DESPUÉS de evaluar la ventana extendida porque necesita saber si el paquete la pidió
         * (un paquete con ventana extendida no se reagenda: la franja ya se le prometió al lead con
         * un inicio concreto), y ANTES del `if` de éxito de abajo para que ese `if` vea el paquete
         * ya corregido y lo devuelva por el camino de éxito, sin tocar el bloque de descarte. */
        if (! $hora_disponible) {
            /* 🔴 Fail-safe, mismo criterio que el envoltorio rescate_del_margen_seguro() de acá
             * arriba: el reagendado hace una consulta a base (la del permiso, la MISMA que
             * oferta_vigente_sin_margen()) más dos llamadas HTTP al modelo. Si cualquiera de esas
             * tira, la excepción se propagaría hasta el llamador y tumbaría la generación entera —
             * y con ella el correctivo, que es la respuesta que el lead sí tiene que recibir. Un
             * deadlock de MySQL no puede dejar al lead sin ninguna sugerencia. Se degrada a "no se
             * reagenda" y queda constancia en el log. */
            $reagendado = null;

            try {
                $reagendado = $this->reagendar_al_proximo_slot(
                    $lead,
                    $parsed,
                    $availability_data,
                    $demo_id,
                    $demo_date,
                    $demo_start,
                    $fecha_en_ventana,
                    $pidio_ventana,
                    $respaldo_deepseek
                );
            } catch (\Throwable $e) {
                Log::channel('disponibilidad')->warning(
                    '[DISPONIBILIDAD] Falló el reagendado al próximo slot; se sigue por el camino correctivo de siempre.',
                    [
                        'lead_id'    => $lead->id,
                        'demo_id'    => $demo_id,
                        'demo_date'  => $demo_date,
                        'demo_start' => $demo_start,
                        'error'      => $e->getMessage(),
                    ]
                );

                $reagendado = null;
            }

            if ($reagendado !== null) {
                $parsed          = $reagendado;
                $hora_disponible = true;
            }
        }

        if ($demo_id > 0 && $fecha_en_ventana && $hora_disponible && $ventana_ofrecida && $ventana_hasta_valida) {
            /* Todo en orden: la fecha y la hora salen de los slots que le mandamos nosotros. */
            return $parsed;
        }

        $motivo = ! $fecha_en_ventana
            ? 'fecha fuera de la ventana enviada a Claude'
            : (! $hora_disponible
                ? 'horario no disponible en esa fecha'
                : (! $ventana_ofrecida
                    ? 'ventana extendida sobre un horario que no la admite'
                    : (! $ventana_hasta_valida ? 'ventana_hasta fuera de la franja ofrecida (otro día o pasado el tope)' : 'demo_id inválido')));

        Log::channel('disponibilidad')->error(
            '[DISPONIBILIDAD] agendar_demo DESCARTADO: ' . $motivo . '. Claude confirmó un slot que el sistema nunca le ofreció.',
            [
                'lead_id'                   => $lead->id,
                'demo_id'                   => $demo_id,
                'demo_date'                 => $demo_date,
                'demo_start_time'           => $demo_start,
                'fechas_enviadas'           => array_keys($fechas_enviadas),
                'slots_de_esa_demo_y_fecha' => $slots_de_esa_demo_y_fecha,
                'mensaje_sugerido_original' => isset($parsed['mensaje_sugerido']) ? $parsed['mensaje_sugerido'] : '',
                'razonamiento_original'     => isset($parsed['razonamiento']) ? $parsed['razonamiento'] : '',
            ]
        );

        /* El paquete de agendamiento se cae entero. guardar_email va atado a agendar_demo por
         * protocolo (regla 4 del recurso demo_agenda): si no hay slot, no hay email que guardar. */
        $parsed['agendar_demo']  = null;
        $parsed['guardar_email'] = null;

        /* Mensaje correctivo con las alternativas reales (misma llamada aislada que ya se usa
         * cuando el slot se ocupa entre la sugerencia y la aprobación).
         *
         * El motivo real viaja SIEMPRE: sin él el modelo lo inventa (ver el comentario en
         * call_corrective_availability_response()).
         *
         * La franja extendida se declara como causa SÓLO si la hora estaba bien ($hora_disponible):
         * misma precedencia que el $motivo de acá arriba. Si lo que falló fue la hora, la causa que
         * el lead tiene que escuchar es la de la hora, aunque de paso la franja tampoco entrara. */
        $mensaje_correctivo = $this->call_corrective_availability_response(
            $lead,
            $demo_start,
            $demo_date,
            $slots_de_esa_demo_y_fecha,
            $this->motivo_real_del_horario_descartado(
                $lead,
                $demo_date,
                $demo_start,
                $slots_de_esa_demo_y_fecha,
                $fecha_en_ventana,
                ($hora_disponible && (! $ventana_ofrecida || ! $ventana_hasta_valida)),
                $demo_id_invalido
            ),
            $respaldo_deepseek
        );

        if ($mensaje_correctivo !== '') {
            $parsed['mensaje_sugerido'] = $mensaje_correctivo;
        } else {
            $parsed['mensaje_sugerido']             = '';
            $parsed['requiere_intervencion_humana'] = true;
        }

        $parsed['estado_sugerido']       = 'solicita_disponibilidad';
        $parsed['requiere_verificacion'] = true;
        $parsed['nota_para_setter']      = 'El sistema descartó un agendamiento que la IA confirmó sin respaldo ('
            . $motivo . ': ' . ($demo_date !== '' ? $demo_date : 'sin fecha') . ' ' . ($demo_start !== '' ? $demo_start : 'sin hora')
            . '). Revisá el horario con el lead antes de enviar.';

        return $parsed;
    }

    /**
     * Reagenda el paquete al próximo slot del día cuando el horario que el lead aceptó YA ARRANCÓ.
     *
     * Devuelve el paquete corregido si el reagendado prosperó, o null si no se reagenda (y entonces
     * el llamador sigue por el camino de descarte de siempre, que ahora dice el motivo real).
     *
     * 🔴 El orden es PRIMERO EL TEXTO Y DESPUÉS LA MUTACIÓN, y no es un detalle de estilo: si la
     * llamada al modelo falla, se sale sin haber tocado nada y no queda estado a medias que
     * revertir. Tampoco se inventa un texto fijo de PHP en la voz del agente.
     *
     * Las seis condiciones van de barata a cara, igual que en oferta_vigente_sin_margen(): la
     * consulta a base (la del permiso) va última.
     *
     * 🔴 Y después de las seis hay tres filtros más, que no son condiciones de entrada sino el
     * blindaje de lo que el mensaje promete: (a) el slot elegido tiene que estar por encima de
     * `ahora + margen` con el reloj leído en ese momento —la grilla se armó antes de una llamada al
     * modelo con timeout de 90s, así que su primer slot puede estar ya a dos minutos vista—, (b) se
     * vuelve a chequear lo mismo DESPUÉS de que el modelo redactó, porque ahí pasó otra llamada de
     * hasta 90s, y (c) el texto tiene que nombrar el horario nuevo. Cualquiera de los tres que
     * falle: no se reagenda y el paquete queda intacto.
     *
     * @param Lead                 $lead
     * @param array<string, mixed> $parsed            Paquete del modelo, ya con agendar_demo array.
     * @param array<string, mixed> $availability_data Grilla de ESTA request (la que vio el modelo).
     * @param int                  $demo_id           Instancia que pidió el modelo.
     * @param string               $demo_date         Fecha pedida, en Y-m-d.
     * @param string               $demo_start        Horario pedido y ya normalizado, en HH:MM.
     * @param bool                 $fecha_en_ventana  Si la fecha estaba en la ventana consultada.
     * @param bool                 $pidio_ventana     Si el paquete pidió ventana extendida.
     *
     * @return array<string, mixed>|null Paquete corregido, o null si no se reagenda.
     */
    protected function reagendar_al_proximo_slot(
        Lead $lead,
        array $parsed,
        array $availability_data,
        int $demo_id,
        string $demo_date,
        string $demo_start,
        bool $fecha_en_ventana,
        bool $pidio_ventana,
        ?RespaldoDeepSeek $respaldo_deepseek = null
    ): ?array {
        /* 1. Dinámica nueva y nada más. En la actual el margen es 30 hardcodeado y el protocolo es
         *    otro (ofrece listas, no un momento): reagendar ahí cambiaría un flujo que no pidió
         *    nadie. Mismo gate que el rescate del margen. */
        if (! $lead->usa_experiencia_demo_nueva()) {
            return null;
        }

        /* 2. El descarte tiene que ser POR LA HORA: si falló la fecha o el demo_id, correr el turno
         *    no arregla nada y taparía un error distinto. */
        if ($demo_id <= 0 || ! $fecha_en_ventana || $demo_date === '' || $demo_start === '') {
            return null;
        }

        /* 🔴 El reloj se lee UNA sola vez para todo el cálculo. Dos AppTime::now() separados pueden
         * caer a los dos lados del borde de un minuto (y la hora sale corrida hasta 59 minutos si
         * uno agarra la hora y el otro los minutos), y además en local cada llamada es una consulta
         * a admin_settings. Más abajo hay una SEGUNDA lectura deliberada, después de la llamada al
         * modelo: esa no es un descuido, es el punto 2 del blindaje de los cinco minutos. */
        $ahora = AppTime::now();

        /* 3. El reagendado es siempre DENTRO DE HOY. Correrle el turno a otro día es cambiarle el
         *    día al lead, no correrle el horario. */
        if ($demo_date !== $ahora->format('Y-m-d')) {
            return null;
        }

        /* 4. Ya arrancó, y hace poco. Si todavía no arrancó, el caso es del RESCATE DEL MARGEN de
         *    acá arriba y no se toca. Y pasada la ventana, un "dale" a las 23:40 sobre un horario
         *    de las 17:05 no es aceptar un turno: es contestar tarde (ver
         *    REAGENDADO_VENTANA_MINUTOS). */
        $slot_min = $this->hhmm_a_minutos($demo_start);
        if ($slot_min === null) {
            return null;
        }
        $now_min = (int) $ahora->format('H') * 60 + (int) $ahora->format('i');
        if ($now_min <= $slot_min || ($now_min - $slot_min) > self::REAGENDADO_VENTANA_MINUTOS) {
            return null;
        }

        /* 5. Ventana extendida: NO se reagenda. La franja es un trato negociado con el lead ("te la
         *    dejo de 20 a 23:59") y moverle el inicio cambia el trato que el mensaje ya describía;
         *    el protocolo v2 prohíbe recortarla en silencio. Además es incompatible por
         *    construcción: la ventana extendida es del lead que NO se compromete a un horario
         *    concreto, o sea exactamente el que no cae en este caso. */
        if ($pidio_ventana) {
            return null;
        }

        /* 6. 🔴 El lead NO puede estar re-confirmando la demo que ya tiene agendada, y esto no es
         *    defensa en profundidad: sin este corte el reagendado SE REALIMENTA y le mueve el turno
         *    a alguien que está entrando a la demo. La secuencia, entera:
         *      1) 17:10 — se reagenda de 17:05 a 17:15, y el paquete se lleva
         *         horarios_ofrecidos = [{desde: 17:15, hasta: 17:15}] (obligatorio, ver más abajo).
         *      2) 17:12 — el admin aprueba: el mensaje pasa a `enviado` CONSERVANDO ese
         *         horarios_ofrecidos, y el lead queda con demo_start_time = 17:15.
         *      3) 17:20 — el lead escribe "listo, ahí entro". El modelo re-emite agendar_demo con
         *         17:15, que es lo que el lead ya tiene: no está aceptando nada nuevo.
         *      4) 17:15 ya arrancó, así que no está en la grilla y el rescate del margen tampoco
         *         lo salva.
         *      5) La condición del permiso da TRUE —horario_figura_como_ofrecido() encuentra el
         *         17:15 que dejó el propio mensaje del paso 2—: o sea que el reagendado se fabricó
         *         a sí mismo el permiso para el próximo reagendado.
         *      6) → se le corre el turno OTRA VEZ, a 17:35, con un texto que le dice "la de las
         *         17:15 ya arrancó" a un lead que está entrando a esa demo.
         *    Antes de esta misión el mismo turno producía el correctivo: molesto, pero no
         *    destructivo (agendar_demo se nulea y la reserva no se toca). Reagendar acá REESCRIBE
         *    una reserva ya confirmada. Se corta por los dos lados:
         *
         *    (a) El lead ya tiene exactamente esa demo agendada. Se comparan los valores
         *        NORMALIZADOS con los helpers que ya usa el resto del archivo: demo_date viene
         *        casteado a date (Carbon) y demo_start_time puede llegar como "17:15:00", así que
         *        un === sobre el string crudo dejaría pasar el caso justo. */
        $demo_date_lead = $lead->demo_date instanceof \DateTimeInterface
            ? $lead->demo_date->format('Y-m-d')
            : (is_scalar($lead->demo_date) ? $this->normalizar_ymd_tolerante((string) $lead->demo_date) : '');
        $demo_start_lead = is_scalar($lead->demo_start_time)
            ? $this->normalizar_hhmm_tolerante((string) $lead->demo_start_time)
            : '';

        if ($demo_date_lead !== '' && $demo_start_lead !== ''
            && $demo_date_lead === $this->normalizar_ymd_tolerante($demo_date)
            && $demo_start_lead === $this->normalizar_hhmm_tolerante($demo_start)) {
            return null;
        }

        /*    (b) El lead está en un estado donde la demo ya arrancó o se la está esperando entrar.
         *        Son los tres estados posteriores a `demo_agendada` del pipeline
         *        (ESTADOS_REQUIEREN_SUPERVISION_AGENDAMIENTO): demo_pendiente_de_ingreso lo pone
         *        CheckDemoIngresoTimeout cuando pasó la hora y no confirmó, demo_en_curso es la
         *        demo andando (el ingreso real, o la inferencia conversacional/manual — ver
         *        confirmar_ingreso), y demo_pendiente_de_terminar es el tramo final. En ninguno de
         *        los tres "correrle el turno" es una ayuda. */
        if (in_array((string) $lead->status, [
            'demo_pendiente_de_ingreso',
            'demo_en_curso',
            'demo_pendiente_de_terminar',
        ], true)) {
            return null;
        }

        /* 7. El permiso de siempre, y último porque es el único que toca la base: sólo se reagenda
         *    un horario que le ofrecimos NOSOTROS en un mensaje realmente enviado. Un horario
         *    pasado que el lead inventó se sigue descartando como hasta hoy. */
        if (! LeadMessage::horario_figura_como_ofrecido((int) $lead->id, $demo_date, $demo_start)) {
            return null;
        }

        /* 🔴 Los cinco minutos de antelación que pidió Lucas ("tiene que agendarle SIEMPRE con cinco
         * minutos de antelación") no los garantiza la grilla: $availability_data se armó ANTES de la
         * llamada al modelo que trajo este paquete (timeout de 90s), así que su primer slot puede
         * estar hoy a dos minutos vista — o directamente haber arrancado. Por eso el slot se filtra
         * contra el reloj LEÍDO RECIÉN, exigiendo el mismo margen que aplica
         * compute_day_slots_for_demo(): la setting, que es la que decide qué se puede ofrecer. */
        $margen_minutos = (int) LeadDemoSettings::get_demo_minimo_minutos_desde_ahora();

        $slot_nuevo = $this->proximo_slot_del_dia($availability_data, $demo_date, $slot_min, $demo_id, $now_min + $margen_minutos);
        if ($slot_nuevo === null) {
            /* No queda nada hoy con la antelación mínima: cae al correctivo, que dice el motivo real. */
            return null;
        }

        /* 🔴 Primero el texto. Si el modelo no lo redacta, no se reagenda y el paquete queda
         * intacto: no hay mutación que revertir. */
        $texto = $this->call_reagendado_al_proximo_slot_response($lead, $demo_start, $slot_nuevo['hora'], $demo_date, $respaldo_deepseek);
        if ($texto === '') {
            return null;
        }

        /* 🔴 Segunda lectura del reloj, y es deliberada: entre la grilla y esta línea pasaron DOS
         * llamadas al modelo con timeout de 90s cada una (la que trajo el paquete y la que acaba de
         * redactar el texto). El mensaje que estamos por escribir le promete al lead un horario
         * concreto —"ya te la dejé lista para las 17:15"—, así que se vuelve a exigir el margen
         * completo justo antes de mutar el paquete. Si ya no da, NO se reagenda: paquete intacto y
         * cae al correctivo. Es barato y cierra la ventana de los 90 segundos.
         *
         * El cambio de fecha se contempla por el caso de la medianoche: si la segunda lectura ya es
         * de otro día, comparar minutos del día daría un "sí" absurdo. */
        $ahora_post     = AppTime::now();
        $now_min_post   = (int) $ahora_post->format('H') * 60 + (int) $ahora_post->format('i');
        $slot_nuevo_min = $this->hhmm_a_minutos((string) $slot_nuevo['hora']);

        if ($slot_nuevo_min === null
            || $ahora_post->format('Y-m-d') !== $demo_date
            || $slot_nuevo_min < $now_min_post + $margen_minutos) {
            Log::channel('disponibilidad')->warning(
                '[DISPONIBILIDAD] El slot del reagendado dejó de cumplir la antelación mínima mientras el modelo redactaba: no se reagenda.',
                [
                    'lead_id'          => $lead->id,
                    'demo_date'        => $demo_date,
                    'slot_que_arranco' => $demo_start,
                    'slot_nuevo'       => $slot_nuevo['hora'],
                    'margen_minutos'   => $margen_minutos,
                    'now_min_grilla'   => $now_min,
                    'now_min_post'     => $now_min_post,
                    'fecha_post'       => $ahora_post->format('Y-m-d'),
                ]
            );

            return null;
        }

        /* 🔴 Post-validación del TEXTO contra el slot nuevo, misma clase que
         * verificar_coherencia_dia_mensaje() hace con el día de la semana: acá el paquete se muta
         * para agendar las 17:15, así que un texto que no nombra las 17:15 no confirma nada — o
         * sigue confirmando el viejo, que es exactamente la falsificación que esta misión cierra.
         * Si el texto no lo menciona, no se reagenda y el paquete queda intacto.
         *
         * El patrón es tolerante como los de verificar_coherencia_dia_mensaje(): acepta "17:15" y
         * "17.15", con o sin espacios, y el cero inicial opcional para las horas de un dígito. */
        if (! $this->mensaje_menciona_horario($texto, (string) $slot_nuevo['hora'])) {
            Log::channel('disponibilidad')->warning(
                '[DISPONIBILIDAD] El texto del reagendado no menciona el horario nuevo: se descarta y no se reagenda.',
                [
                    'lead_id'          => $lead->id,
                    'demo_date'        => $demo_date,
                    'slot_que_arranco' => $demo_start,
                    'slot_nuevo'       => $slot_nuevo['hora'],
                    'texto'            => $texto,
                ]
            );

            return null;
        }

        $parsed['agendar_demo']['demo_start_time'] = $slot_nuevo['hora'];
        $parsed['agendar_demo']['demo_id']         = $slot_nuevo['demo_id'];
        /* demo_date NO se toca: el reagendado es siempre dentro de hoy. */

        /* 🔴 `reagendado_desde`: el permiso que viaja hasta la aprobación. El permiso para saltar
         * el margen es "este horario se lo ofrecimos nosotros" y vive en
         * `lead_messages.horarios_ofrecidos` de un mensaje ENVIADO. El slot nuevo no está en
         * ninguno: lo eligió PHP hace un minuto y el mensaje todavía es `sugerido`. Por eso lo que
         * viaja no es un permiso, es el horario VIEJO: en la aprobación se consulta
         * `horario_figura_como_ofrecido()` con ÉL, o sea el mismo criterio de siempre y contra la
         * misma base.
         *
         * ⚠️ Qué garantiza exactamente eso, ni más ni menos: como `agendar_demo` lo escribe el
         * MODELO, la clave se puede inventar, y por eso la aprobación la SANEA antes de usarla
         * (marca_reagendado_coherente()). Con ese saneamiento puesto, un modelo que la invente no
         * puede inventar un slot inexistente —la grilla margen-0 sigue exigiendo que el horario
         * nuevo no haya arrancado y esté libre— NI una exención del margen fuera de la ventana del
         * reagendado: la marca sólo se honra si el horario que declara es anterior al pedido, ya
         * arrancó, y arrancó hace menos de REAGENDADO_VENTANA_MINUTOS. Sin ese saneamiento la clave
         * SÍ es una llave que el modelo se firma solo, y esto era falso.
         *
         * Sin esta marca, el reagendado se frena solo en los 5 minutos previos al slot nuevo — que
         * es justo cuando el admin aprueba. */
        $parsed['agendar_demo']['reagendado_desde'] = $demo_start;

        /* El texto nuevo pisa al del modelo, que decía "te confirmo las 17:05". Dejarlo sería la
         * misma falsificación que cerró la misión anterior, en versión nueva. */
        $parsed['mensaje_sugerido'] = $texto;

        /* 🔴 Esto NO es cosmético y no se puede sacar. LeadSuggestionSendService::send_suggestion()
         * revalida `horarios_ofrecidos` con margen 0 ANTES de aplicar las acciones: si acá quedara
         * el horario viejo (el que arrancó), ese bloque lo marcaría caducado y TUMBARÍA el mensaje
         * reagendado antes de enviarlo, regenerando otra sugerencia. Reescribirlo hace además que
         * esa revalidación proteja el horario que el texto realmente promete: si el slot nuevo se
         * pasa mientras espera aprobación, lo agarra ahí y el lead recibe una oferta fresca. */
        $parsed['horarios_ofrecidos'] = [
            [
                'fecha' => $demo_date,
                'desde' => $slot_nuevo['hora'],
                'hasta' => $slot_nuevo['hora'],
            ],
        ];

        /* El razonamiento se ANEXA, no se pisa: el del modelo explica por qué aceptó, y sin esta
         * línea el `ai_reasoning` del panel seguiría diciendo "confirmo las 17:05" arriba de un
         * texto que dice 17:15. */
        /* `is_scalar` antes del cast, misma clase ya registrada en
         * LeadMessage::horarios_ofrecidos_cubren(): `razonamiento` lo escribe el modelo y llega
         * crudo, así que un array acá sería "Array to string conversion" → ErrorException. */
        $razonamiento_original = isset($parsed['razonamiento']) && is_scalar($parsed['razonamiento'])
            ? trim((string) $parsed['razonamiento'])
            : '';
        $linea_sistema         = '[sistema] El horario ofrecido (' . $demo_start . ') ya había arrancado cuando el lead aceptó: '
            . 'se reagendó automáticamente al próximo slot disponible (' . $slot_nuevo['hora'] . ') y el mensaje se reescribió para confirmarlo.';
        $parsed['razonamiento'] = $razonamiento_original !== ''
            ? $razonamiento_original . "\n" . $linea_sistema
            : $linea_sistema;

        /* El admin tiene que poder ver por qué el texto no es el que pidió el modelo. */
        $parsed['nota_para_setter'] = 'El sistema reagendó solo: el horario que el lead aceptó ('
            . $demo_start . ' del ' . $demo_date . ') ya había arrancado, así que se le corrió el turno a las '
            . $slot_nuevo['hora'] . ' y el mensaje se reescribió para confirmárselo con el motivo real. Revisá el texto antes de enviar.';

        /* estado_sugerido y guardar_email NO se tocan: el paquete no se cae, sigue siendo una demo
         * agendada y la regla 4 del protocolo (email atado a agendar_demo) se cumple sola. */

        Log::channel('disponibilidad')->info(
            '[DISPONIBILIDAD] Horario ya arrancado: se reagendó automáticamente al próximo slot del día (generación).',
            [
                'lead_id'          => $lead->id,
                'demo_date'        => $demo_date,
                'slot_que_arranco' => $demo_start,
                'slot_nuevo'       => $slot_nuevo['hora'],
                'demo_id_anterior' => $demo_id,
                'demo_id_nuevo'    => $slot_nuevo['demo_id'],
                'minutos_tarde'    => $now_min - $slot_min,
            ]
        );

        return $parsed;
    }

    /**
     * Elige el próximo slot de HOY, estrictamente posterior al horario que arrancó.
     *
     * 🔴 Sale de $availability_data —la MISMA grilla que el modelo tuvo delante en esta request— y
     * se elige con primer_slot_disponible(), que es el método que ya resuelve la oferta primaria.
     * NO recalcular una grilla fresca acá: serían dos verdades sobre "cuál es el primer slot" en el
     * mismo request (la clase registrada "el mismo invariante decidido con dos criterios
     * distintos"), y además cuesta ~365 queries / ~475 ms por demo en el camino caliente, para
     * obtener lo mismo. El desfasaje de los segundos que tardó la llamada al modelo lo cubre la
     * revalidación de la aprobación.
     *
     * `exclude_lead_id` no hay que tocarlo: la grilla de origen ya se armó con $lead->id, así que
     * el propio lead no se bloquea a sí mismo y los demás sí.
     *
     * 🔴 Lo que la grilla NO garantiza, y por eso existe $piso_minutos: se armó antes de la llamada
     * al modelo (timeout 90s), así que su primer slot de hoy puede estar ya a dos minutos vista o
     * directamente haber arrancado. "Estar en la grilla" no alcanza para prometerle un horario al
     * lead: el piso lo pone el llamador con el reloj leído recién.
     *
     * @param array<string, mixed> $availability_data Grilla de esta request.
     * @param string               $demo_date         Fecha, en Y-m-d (hoy).
     * @param int                  $slot_min          Horario que arrancó, en minutos del día.
     * @param int                  $demo_id_original  Instancia que traía el lead.
     * @param int                  $piso_minutos      Mínimo aceptable en minutos del día (ahora +
     *                                                margen). Un slot por debajo no se elige.
     *
     * @return array{fecha: string, dia_label: string, hora: string, demo_id: int}|null
     */
    private function proximo_slot_del_dia(array $availability_data, string $demo_date, int $slot_min, int $demo_id_original, int $piso_minutos): ?array
    {
        $demos_json = isset($availability_data['demos']) && is_array($availability_data['demos'])
            ? $availability_data['demos']
            : [];

        /* Recorte: sólo la fecha $demo_date y sólo los slots ESTRICTAMENTE POSTERIORES al horario
         * que arrancó. Después ese recorte se le entrega al mismo primer_slot_disponible() que
         * resuelve la oferta primaria, sin lógica nueva de disponibilidad. */
        $recorte_todas    = [];
        $recorte_original = [];

        foreach ($demos_json as $demo_id_json => $slots_por_fecha) {
            if (! is_array($slots_por_fecha)) {
                continue;
            }

            foreach ($slots_por_fecha as $date_label => $slots) {
                if (! is_array($slots) || ! preg_match('/(\d{4}-\d{2}-\d{2})$/', (string) $date_label, $m_fecha) || $m_fecha[1] !== $demo_date) {
                    continue;
                }

                $posteriores = [];
                foreach ($slots as $slot) {
                    $min = $this->hhmm_a_minutos((string) $slot);
                    /* Dos condiciones, y las dos hacen falta: posterior al horario que arrancó (si
                     * no, no es un corrimiento) y por encima del piso de antelación mínima (si no,
                     * le prometemos al lead un horario que la aprobación va a rechazar, o que ya
                     * arrancó). */
                    if ($min !== null && $min > $slot_min && $min >= $piso_minutos) {
                        $posteriores[] = (string) $slot;
                    }
                }

                if (empty($posteriores)) {
                    continue;
                }

                $recorte_todas[$demo_id_json][$date_label] = $posteriores;
                if ((int) $demo_id_json === $demo_id_original) {
                    $recorte_original[$demo_id_json][$date_label] = $posteriores;
                }
            }
        }

        $mejor_todas = $this->primer_slot_disponible($recorte_todas, null);
        if ($mejor_todas === null) {
            return null;
        }

        /* El demo_id PUEDE cambiar y no pasa nada: el link de la experiencia sale del `uuid` del
         * LEAD (Lead::getDemoExperienciaUrlAttribute()), no de la instancia, y el lead nunca ve el
         * demo_id — es una instancia física del pool, y el protocolo v2 dice explícito que "la
         * instancia dejó de ser un recurso escaso". Se toma el más temprano, porque el objetivo es
         * el corrimiento MÍNIMO: quedarse pegado a la instancia original cuando otra tiene un slot
         * diez minutos antes le cuesta esos diez minutos al lead sin comprar nada. Y sólo ante
         * EMPATE de horario se queda en la original, para no mover la instancia porque sí (ruido en
         * los logs y en el panel). */
        $mejor_original = $this->primer_slot_disponible($recorte_original, null);
        if ($mejor_original !== null && $mejor_original['hora'] === $mejor_todas['hora']) {
            return $mejor_original;
        }

        return $mejor_todas;
    }

    /**
     * ¿El texto que devolvió el modelo menciona este horario?
     *
     * Post-validación del mismo tipo que verificar_coherencia_dia_mensaje() hace con el día de la
     * semana: el paquete se muta para agendar un horario concreto, así que un texto que no lo nombra
     * no lo confirma, y aceptar "cualquier cosa que no esté vacía" deja pasar justo el mensaje que
     * sigue confirmando el horario viejo.
     *
     * Tolerancias, con el mismo criterio que los patrones de días (que aceptan "miercoles" sin
     * tilde): separador `:` o `.`, espacios alrededor, y cero inicial opcional en las horas de un
     * dígito ("9:15" es lo que escribe el modelo aunque el slot sea "09:15"). Los lookarounds evitan
     * que "17:15" matchee dentro de "117:150".
     *
     * @param string $texto Mensaje redactado por el modelo.
     * @param string $hora  Horario en HH:MM.
     *
     * @return bool
     */
    private function mensaje_menciona_horario(string $texto, string $hora): bool
    {
        if (! preg_match('/^\s*(\d{1,2}):(\d{2})\s*$/', $hora, $m)) {
            return false;
        }

        $hh   = (int) $m[1];
        $h_re = $hh < 10 ? '0?' . $hh : (string) $hh;

        return (bool) preg_match('/(?<!\d)' . $h_re . '\s*[:.]\s*' . $m[2] . '(?!\d)/', $texto);
    }

    /**
     * ¿La marca `reagendado_desde` que trae el paquete es coherente con un reagendado REAL del
     * sistema, o la inventó el modelo?
     *
     * 🔴 Por qué existe este método. `agendar_demo` lo escribe el MODELO y viaja crudo hasta la
     * aprobación (`pending_actions`). `reagendado_desde` cambia CON QUÉ HORARIO se consulta el
     * permiso del rescate del margen, así que una clave inventada es una exención del margen que el
     * modelo se firma solo: ofrecimos 17:30, el lead escribe 17:00, el modelo devuelve
     * `{demo_start_time: 17:20, reagendado_desde: 17:30}` y el paquete sale por el camino de éxito
     * sin que el bloque del reagendado se ejecute nunca (17:20 estaba en la grilla). Al aprobar
     * 17:16, el permiso de 17:30 —que sí figura como ofrecido— rescataría un turno a 4 minutos
     * vista, que es exactamente lo que la misión del margen mandó rechazar.
     *
     * Las tres condiciones son LAS MISMAS que aplica el camino de generación cuando decide
     * reagendar (ver reagendar_al_proximo_slot(), condición 4): el horario del permiso es
     * estrictamente anterior al que se está agendando, ya arrancó, y arrancó hace menos de
     * REAGENDADO_VENTANA_MINUTOS. Si no se cumplen las tres, la marca se ignora y el permiso se
     * consulta con el horario pedido, o sea el comportamiento de siempre: no hay regresión posible
     * sobre el rescate del margen, sólo se le saca al modelo la llave que no le corresponde.
     *
     * El gate "la fecha es hoy" no se repite acá porque ya lo aplica oferta_vigente_sin_margen()
     * antes de mirar el permiso: para cualquier otra fecha el rescate devuelve false igual, y la
     * comparación en minutos del día no llega a decidir nada.
     *
     * @param Lead   $lead              Lead que está agendando (para el log).
     * @param string $demo_date         Fecha pedida, en Y-m-d.
     * @param string $demo_start        Horario que se está agendando, en HH:MM.
     * @param string $reagendado_desde  Horario que la marca declara como origen, en HH:MM.
     *
     * @return bool true si la marca se honra.
     */
    private function marca_reagendado_coherente(Lead $lead, string $demo_date, string $demo_start, string $reagendado_desde): bool
    {
        $motivo = '';

        $permiso_min = $this->hhmm_a_minutos($reagendado_desde);
        $pedido_min  = $this->hhmm_a_minutos($demo_start);
        /* Un solo AppTime::now() para todo el cálculo: dos lecturas separadas pueden caer a los dos
         * lados del borde de un minuto, y en local cada llamada es una consulta a admin_settings. */
        $ahora   = AppTime::now();
        $now_min = (int) $ahora->format('H') * 60 + (int) $ahora->format('i');

        if ($permiso_min === null || $pedido_min === null) {
            $motivo = 'alguno de los dos horarios no es un HH:MM válido';
        } elseif ($permiso_min >= $pedido_min) {
            $motivo = 'el horario de la marca no es anterior al que se está agendando';
        } elseif ($permiso_min >= $now_min) {
            $motivo = 'el horario de la marca todavía no arrancó';
        } elseif (($now_min - $permiso_min) > self::REAGENDADO_VENTANA_MINUTOS) {
            $motivo = 'el horario de la marca arrancó hace más de ' . self::REAGENDADO_VENTANA_MINUTOS . ' minutos';
        }

        if ($motivo === '') {
            return true;
        }

        /* Warning y no info a propósito: una marca incoherente no es un caso borde del flujo, es la
         * señal de que el modelo está inventando la clave. Queremos poder verlo en el log en vez de
         * deducirlo de que el rescate no disparó. */
        Log::channel('disponibilidad')->warning(
            '[DISPONIBILIDAD] Se ignoró una marca `reagendado_desde` incoherente: el permiso se consulta con el horario pedido.',
            [
                'lead_id'           => $lead->id,
                'demo_date'         => $demo_date,
                'demo_start'        => $demo_start,
                'reagendado_desde'  => $reagendado_desde,
                'motivo'            => $motivo,
            ]
        );

        return false;
    }

    /**
     * Busca el "hasta" que el sistema ofreció para un (demo, fecha, horario de inicio), o null si
     * ese horario no admitía ventana extendida (misión 47).
     *
     * Las claves de fecha del mapa vienen con el nombre del día pegado adelante ("jueves
     * 2026-08-20"), igual que en el JSON de disponibilidad, así que se compara por el sufijo Y-m-d
     * — mismo criterio que ya usa el resto del archivo.
     *
     * @param array<int, array<string, array<string, string>>> $ventanas_extendidas
     * @param int    $demo_id
     * @param string $demo_date  Y-m-d.
     * @param string $demo_start HH:MM.
     *
     * @return string|null
     */
    protected function buscar_ventana_ofrecida(array $ventanas_extendidas, int $demo_id, string $demo_date, string $demo_start)
    {
        if ($demo_id <= 0 || $demo_date === '' || $demo_start === '') {
            return null;
        }

        $por_fecha = isset($ventanas_extendidas[$demo_id]) ? $ventanas_extendidas[$demo_id] : [];
        if (! is_array($por_fecha)) {
            return null;
        }

        foreach ($por_fecha as $date_label => $por_slot) {
            $label = (string) $date_label;
            $coincide = ($label === $demo_date)
                || (strlen($demo_date) <= strlen($label) && substr($label, -strlen($demo_date)) === $demo_date);

            if (! $coincide || ! is_array($por_slot)) {
                continue;
            }

            if (isset($por_slot[$demo_start])) {
                return (string) $por_slot[$demo_start];
            }
        }

        return null;
    }

    /**
     * Normaliza y valida el `ventana_hasta` que negoció el agente (tarea 62): la hora hasta la
     * que el lead pidió tener reservada la ventana extendida ("de 12 a 18" → "18:00").
     *
     * 🔴 El modelo sigue sin escribir `demo_end_time`: este valor es un PEDIDO que el servidor
     * valida contra el tope que él mismo resolvió con calcular_fin_ventana_extendida() — que ya
     * trae los clamps de la misión 47 (máximo de horas de la setting, corte a las 23:59 y franja
     * libre en la grilla). Un "hasta" menor que ese tope siempre deja franja libre por inclusión,
     * así que validar `inicio < hasta <= tope` es validar los tres clamps a la vez.
     *
     * Devuelve null (inválido) cuando:
     * - no parsea como hora del día (un valor con fecha o "02:00 del día siguiente" no existe acá:
     *   la demo nunca cruza de día, decisión de Lucas 13/8/2026),
     * - no es estrictamente posterior al inicio (cruzar la medianoche cae en este caso), o
     * - se pasa del tope ofrecido para ese slot.
     *
     * @param mixed  $crudo       Lo que mandó el modelo en `ventana_hasta`.
     * @param string $slot_inicio Inicio del slot en HH:MM.
     * @param string $tope        Tope resuelto por el servidor para ese slot (HH:MM).
     *
     * @return string|null "HH:MM" normalizado, o null si el pedido no entra en lo ofrecido.
     */
    protected function normalizar_ventana_hasta($crudo, string $slot_inicio, string $tope)
    {
        /* Estricto a propósito, sin la regex tolerante del resto del archivo: acá un "resto" que
         * acompañe a la hora (una fecha adelante, un "del día siguiente" atrás) cambia el
         * significado, no es ruido de formato. */
        if (! is_string($crudo) && ! is_numeric($crudo)) {
            return null;
        }
        if (! preg_match('/^\s*([01]?\d|2[0-3]):([0-5]\d)\s*$/', (string) $crudo, $m)) {
            return null;
        }

        $hasta_min = (int) $m[1] * 60 + (int) $m[2];

        if (! preg_match('/^(\d{1,2}):(\d{2})$/', $slot_inicio, $mi)
            || ! preg_match('/^(\d{1,2}):(\d{2})$/', $tope, $mt)) {
            return null;
        }
        $inicio_min = (int) $mi[1] * 60 + (int) $mi[2];
        $tope_min   = (int) $mt[1] * 60 + (int) $mt[2];

        if ($hasta_min <= $inicio_min || $hasta_min > $tope_min) {
            return null;
        }

        return sprintf('%02d:%02d', intdiv($hasta_min, 60), $hasta_min % 60);
    }

    /**
     * Verifica que el día de semana mencionado en el texto del mensaje coincida con el
     * `demo_date` que efectivamente quedó confirmado (el que ya pasó el guard de
     * descartar_agendamiento_fuera_de_slots(), o sea: un slot real).
     *
     * Antes (hueco #4, 6/7/2026) este check solo logueaba. Pasa a ser bloqueante desde el
     * prompt 350 (lead #12, 13/7/2026): el slot puede ser válido y el TEXTO igual nombrarle
     * al lead un día de semana distinto ("jueves 17" cuando el 17 de julio de 2026 era
     * viernes). En ese caso no se descarta el agendamiento (el slot es real, no hay nada que
     * corregir del lado del calendario), pero el mensaje no puede salir solo: se deriva a
     * revisión humana antes de enviarse.
     *
     * @param Lead                 $lead
     * @param array<string, mixed> $parsed Paquete ya procesado por descartar_agendamiento_fuera_de_slots().
     *
     * @return array<string, mixed> Paquete, con banderas de verificación si hay discrepancia.
     */
    protected function verificar_coherencia_dia_mensaje(Lead $lead, array $parsed): array
    {
        /* Si el agendamiento no sobrevivió al guard anterior, no hay nada que verificar acá. */
        if (empty($parsed['agendar_demo']) || ! is_array($parsed['agendar_demo'])) {
            return $parsed;
        }

        $demo_date = isset($parsed['agendar_demo']['demo_date'])
            ? trim((string) $parsed['agendar_demo']['demo_date'])
            : '';

        if ($demo_date === '' || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $demo_date)) {
            return $parsed;
        }

        $mensaje = isset($parsed['mensaje_sugerido']) ? (string) $parsed['mensaje_sugerido'] : '';
        if (trim($mensaje) === '') {
            return $parsed;
        }

        /* Nombre del día (en español) que corresponde a demo_date, calculado por PHP con Carbon. */
        $dias_nombre  = ['domingo', 'lunes', 'martes', 'miércoles', 'jueves', 'viernes', 'sábado'];
        $fecha_carbon = Carbon::createFromFormat('Y-m-d', $demo_date);
        $dia_correcto = $dias_nombre[$fecha_carbon->dayOfWeek];

        /* Patrones case-insensitive, tolerantes a la falta de tilde en "miércoles"/"sábado". */
        $patrones = [
            'domingo'   => '/domingo/i',
            'lunes'     => '/lunes/i',
            'martes'    => '/martes/i',
            'miércoles' => '/mi[eé]rcoles/i',
            'jueves'    => '/jueves/i',
            'viernes'   => '/viernes/i',
            'sábado'    => '/s[aá]bado/i',
        ];

        /* Buscar todos los días de semana mencionados en el mensaje (puede haber cero, uno o varios). */
        $dias_mencionados = [];
        foreach ($patrones as $nombre => $patron) {
            if (preg_match($patron, $mensaje)) {
                $dias_mencionados[] = $nombre;
            }
        }

        if (count($dias_mencionados) === 0) {
            /* No menciona ningún día de semana: no hay ambigüedad que verificar. */
            return $parsed;
        }

        if (count($dias_mencionados) === 1 && $dias_mencionados[0] === $dia_correcto) {
            /* Menciona exactamente un día y coincide con la fecha confirmada: OK. */
            return $parsed;
        }

        /* Discrepancia (o más de un día mencionado): el slot es válido, pero el texto puede
         * confundir al lead sobre qué día quedó reservado. Se conserva el agendamiento y se
         * deriva el mensaje a revisión humana antes de enviarlo. */
        Log::channel('disponibilidad')->error(
            '[DISPONIBILIDAD] Discrepancia entre el día mencionado en el mensaje y demo_date confirmado.',
            [
                'lead_id'          => $lead->id,
                'demo_date'        => $demo_date,
                'dia_correcto'     => $dia_correcto,
                'dias_mencionados' => $dias_mencionados,
                'mensaje_sugerido' => $mensaje,
            ]
        );

        $parsed['requiere_verificacion']        = true;
        $parsed['requiere_intervencion_humana'] = true;
        $parsed['nota_para_setter']             = 'El mensaje menciona un día de semana que no coincide con la fecha confirmada ('
            . $dia_correcto . ' ' . $demo_date . '). Revisá el texto antes de enviarlo.';

        return $parsed;
    }

    /**
     * Arma la tabla de fechas resueltas por PHP (hoy + próximos 10 días corridos), con el
     * nombre del día en español, para inyectarla al principio del contexto de disponibilidad.
     *
     * Es barato de generar y le saca a Claude toda excusa para calcular una fecha por su
     * cuenta (ver PROHIBIDO calcular fechas en generate_suggestion_with_availability()).
     *
     * @return string Tabla en texto plano, una línea por día.
     */
    protected function build_tabla_fechas(): string
    {
        /* Nombres de día en español, mismo orden que usa Carbon (0=domingo..6=sábado). */
        $dias_nombre = ['domingo', 'lunes', 'martes', 'miércoles', 'jueves', 'viernes', 'sábado'];
        $hoy         = AppTime::now()->startOfDay();

        $lineas   = [];
        $lineas[] = 'hoy: ' . $dias_nombre[$hoy->dayOfWeek] . ' ' . $hoy->format('Y-m-d')
            . ' (NO agendable — nunca se agenda para el día en curso)';

        /* Próximos 10 días corridos a partir de mañana. */
        for ($i = 1; $i <= 10; $i++) {
            $dia        = $hoy->copy()->addDays($i);
            $lineas[]   = $dias_nombre[$dia->dayOfWeek] . ' ' . $dia->format('Y-m-d');
        }

        return implode("\n", $lineas);
    }

    /**
     * Construye el JSON de disponibilidad por demo para que Claude interprete slots sin regex.
     *
     * Incluye la fecha/hora actual en Argentina, la duración configurada de cada demo
     * y un mapa demo_id → fecha (Y-m-d) → horarios libres (HH:MM).
     *
     * Cuando $specific_date tiene valor, delega a prepare_slot_availability_context() el
     * cálculo del rango desde mañana hasta esa fecha, para que Claude tenga contexto completo
     * de días intermedios al buscar una fecha lejana.
     *
     * @param int         $days_ahead        Cantidad de días CORRIDOS (no hábiles) a incluir desde mañana
     *                                       (default: self::DIAS_DISPONIBILIDAD = 7). $specific_date puede
     *                                       ampliar este rango, nunca recortarlo.
     * @param array|null  $calendar_snapshot Referencia opcional para recibir el snapshot de Google Calendar.
     * @param string|null $specific_date     Fecha objetivo en formato Y-m-d, o null para comportamiento por defecto.
     * @param bool        $usa_experiencia_nueva Si true, la demo usa su franja propia y el closer no
     *                                       la gobierna (grupo 306). Default false para no romper
     *                                       ningún caller existente.
     * @param int|null    $margen_hoy_override Reemplaza el margen mínimo de anticipación SOLO para
     *                                       esta llamada (grupo 330, prompt 01). null = usa la
     *                                       setting configurada, igual que siempre.
     * @param array|null  $slot_config       Referencia opcional para recibir la config con la que se
     *                                       calculó ESTA grilla (misión 46). Se expone por referencia
     *                                       y no dentro del array de retorno a propósito: ese array
     *                                       se serializa entero al prompt del agente, así que una
     *                                       clave nueva ahí le cambiaría el JSON que lee el modelo.
     *                                       Mismo patrón que $calendar_snapshot.
     * @param array|null  $ventanas_extendidas Referencia opcional para recibir, por demo y por
     *                                       fecha, hasta qué hora se puede extender cada slot de
     *                                       inicio (misión 47). Estructura:
     *                                       [demo_id][date_label][slot_inicio] => "HH:MM".
     *                                       Solo se llena para la dinámica nueva. Fuera del array
     *                                       de retorno por el mismo motivo que $slot_config: ese
     *                                       array se serializa entero al prompt del agente.
     *
     * @return array<string, mixed> Estructura: hoy, duration_demo_minutos, demos.
     */
    public function build_availability_json(int $days_ahead = self::DIAS_DISPONIBILIDAD, &$calendar_snapshot = null, ?string $specific_date = null, ?int $exclude_lead_id = null, bool $usa_experiencia_nueva = false, ?int $margen_hoy_override = null, &$slot_config = null, &$ventanas_extendidas = null): array
    {
        /* Contexto compartido: días hábiles, rangos bloqueados y parámetros de demo.
         * Se pasa $specific_date para que, si el lead pidió una fecha lejana, se amplíe el rango.
         * $margen_hoy_override (grupo 330, prompt 01): null = comportamiento actual (usa la
         * setting). Un valor explícito reemplaza el margen SOLO para esta llamada, sin tocar
         * la setting ni ninguna otra llamada del mismo request -- ver revalidar_horarios_ofrecidos(). */
        $context = $this->prepare_slot_availability_context($days_ahead, $specific_date, $exclude_lead_id, $usa_experiencia_nueva, $margen_hoy_override);

        /* Exponer snapshot de calendario al llamador (segunda llamada con disponibilidad). */
        $calendar_snapshot = $context['google_calendar_snapshot'] ?? null;

        /* Config efectiva de ESTA grilla (misión 46). Se expone acá arriba, apenas se resuelve el
         * contexto, para que el llamador la tenga aunque más abajo cambie algo del armado. */
        $slot_config = $context['slot_config'] ?? [];

        /*
         * Garantizar snapshot mínimo de diagnóstico cuando se consultó disponibilidad
         * pero no hubo datos de Google Calendar (p. ej. sin closers conectados).
         */
        if (empty($calendar_snapshot)) {
            $calendar_snapshot = [
                'consultado_en' => AppTime::now()->toIso8601String(),
                'closers'       => [],
                'nota'          => 'sin_datos',
            ];
        }

        /* Etiqueta legible de hoy en timezone Argentina. */
        $day_names_full = ['domingo', 'lunes', 'martes', 'miércoles', 'jueves', 'viernes', 'sábado'];
        $hoy_label      = ucfirst($day_names_full[$context['now']->dayOfWeek])
            .' '.$context['now']->format('d/m/Y').', '.$context['now']->format('H:i').'hs (hora Argentina)';

        /* Slots disponibles por demo y por fecha.
         * Cada llamada aplica las dos capas de bloqueo: por demo y por closer.
         * La clave incluye el nombre del día de semana para que Claude pueda asociar
         * "el domingo", "el sábado", etc. con la fecha correcta sin ambigüedad. */
        $day_names_key = ['domingo', 'lunes', 'martes', 'miércoles', 'jueves', 'viernes', 'sábado'];
        $demos_json = [];
        foreach ($context['demos'] as $demo) {
            $demo_id = (int) $demo->id;
            $demos_json[$demo_id] = [];

            foreach ($context['dates_map'] as $date_key => $day) {
                /* Clave legible: "domingo 2026-06-28", "lunes 2026-06-29", etc. */
                $dia_nombre  = $day_names_key[$day->dayOfWeek];
                $date_label  = $dia_nombre . ' ' . $date_key;

                /* Rangos bloqueados por este entorno técnico específico. */
                $blocked_ranges = $context['blocked_by_demo'][$demo_id][$date_key] ?? [];
                /* Rangos de closer ocupado para esta fecha (transversal a todas las demos). */
                $closer_busy_for_date = $context['closer_busy'][$date_key] ?? [];
                $demos_json[$demo_id][$date_label] = $this->compute_day_slots_for_demo(
                    $day,
                    $blocked_ranges,
                    $context['now'],
                    $context['today_key'],
                    $context['now_minutes'],
                    $context['duracion'],
                    $closer_busy_for_date,
                    $context['gracia_post'],
                    $context['slot_config'] ?? [],
                    $usa_experiencia_nueva
                );

                /* Hasta dónde se puede extender cada uno de esos slots (misión 47). Se calcula acá
                 * y no afuera porque los rangos bloqueados de esta instancia en esta fecha viven
                 * en este scope; exponerlos enteros al llamador sería darle a otro la
                 * responsabilidad de volver a interpretarlos. Solo la dinámica nueva. */
                if ($usa_experiencia_nueva) {
                    foreach ($demos_json[$demo_id][$date_label] as $slot) {
                        $hasta = $this->calcular_fin_ventana_extendida(
                            (string) $slot,
                            $blocked_ranges,
                            $context['duracion'],
                            $context['gracia_post'],
                            $context['setup_antes'],
                            LeadDemoSettings::get_ventana_extendida_max_horas()
                        );

                        if ($hasta !== null) {
                            $ventanas[$demo_id][$date_label][(string) $slot] = $hasta;
                        }
                    }
                }
            }
        }

        /* Se asigna al final y de una sola vez: si el llamador pasó una referencia, recibe el mapa
         * completo o un array vacío, nunca uno a medio llenar. */
        $ventanas_extendidas = isset($ventanas) ? $ventanas : [];

        return [
            'hoy'                   => $hoy_label,
            'duration_demo_minutos' => $context['duracion'],
            'demos'                 => $demos_json,
        ];
    }

    /**
     * Hasta qué hora se puede extender la ventana de un slot de inicio, o null si ese slot no
     * admite ventana extendida (misión 47).
     *
     * 🔴 ES LA ÚNICA FUENTE del "hasta". La usan los tres lugares que necesitan la respuesta: el
     * bloque VENTANA EXTENDIDA que se le manda al agente, el guard que descarta un agendamiento
     * que el sistema nunca ofreció, y la revalidación bajo lock antes de persistir. Si cada uno
     * calculara lo suyo, el agente podría prometerle al lead una hora que la validación después
     * rechaza — y el mensaje ya salió.
     *
     * Es todo o nada: si la ventana completa no entra, ese slot no admite extendida. NO se recorta
     * en silencio para que entre, porque el lead ya recibió un mensaje que dice hasta qué hora la
     * tiene, y darle menos sin decírselo es peor que reofrecer.
     *
     * @param string                 $slot_inicio    Slot de inicio en HH:MM.
     * @param array<int, array{0:int,1:int}> $blocked_ranges Rangos ocupados de ESA instancia en ESA
     *                                                fecha, en minutos desde medianoche.
     * @param int                    $duracion       Duración de una demo completa, en minutos.
     * @param int                    $gracia_post    Gracia posterior, en minutos.
     * @param int                    $setup_antes    Minutos previos que la instancia queda tomada.
     * @param int                    $max_horas      Tope de la ventana, en horas.
     *
     * @return string|null "HH:MM" hasta donde llega la ventana, o null si no admite.
     */
    protected function calcular_fin_ventana_extendida(string $slot_inicio, array $blocked_ranges, int $duracion, int $gracia_post, int $setup_antes, int $max_horas)
    {
        if (! preg_match('/^(\d{1,2}):(\d{2})$/', $slot_inicio, $m)) {
            return null;
        }

        $inicio_min = (int) $m[1] * 60 + (int) $m[2];

        /* El corte en 23:59 no es una decisión estética: la demo se ubica en el tiempo con
         * demo_date (una fecha) + demo_start_time/demo_end_time (dos strings HH:MM). Una ventana
         * que cruce la medianoche necesitaría una fecha de fin, y todo el cálculo de bloqueo, el
         * vencimiento del token y los comandos del ciclo dan por sentado que empieza y termina el
         * mismo día. Decisión de Lucas, 13/8/2026. Misión 47. */
        $fin_min = min($inicio_min + $max_horas * 60, self::FIN_DEL_DIA_MINUTOS);

        /* Si desde este inicio no entra ni una demo completa con su gracia, no hay ventana que
         * ofrecer: sería reservarle la instancia para algo que no llega a pasar. */
        if (($fin_min - $inicio_min) < ($duracion + $gracia_post)) {
            return null;
        }

        /* La instancia queda tomada desde setup_antes previo al inicio y hasta la gracia posterior
         * al fin. Si ese bloque pisa cualquier rango ya ocupado, este slot no admite extendida. */
        $bloque_inicio = $inicio_min - $setup_antes;
        $bloque_fin    = $fin_min + $gracia_post;

        foreach ($blocked_ranges as $rango) {
            $bstart = isset($rango[0]) ? (int) $rango[0] : 0;
            $bend   = isset($rango[1]) ? (int) $rango[1] : 0;
            if ($bloque_inicio < $bend && $bloque_fin > $bstart) {
                return null;
            }
        }

        return sprintf('%02d:%02d', intdiv($fin_min, 60), $fin_min % 60);
    }

    /**
     * Marcador que tiene que aparecer en el recurso `demo_agenda` de la dinámica nueva para que la
     * APERTURA FLEXIBLE se active.
     *
     * Mismo mecanismo, y por el mismo motivo, que KnowledgeGroundingGate::MARCADOR_CONTRATO: las dos
     * mitades de este cambio llegan a producción a destiempo. Los `.md` del repo de conocimiento
     * sincronizan solos cada ~10 minutos; el código de `admin-api` sube recién cuando corre el
     * deploy. Con el código nuevo arriba y el `.md` viejo todavía vivo, el modelo no tiene forma de
     * saber que le pedimos una apertura sin hora ni el campo `oferta_flexible`: sin este marcador,
     * el prompt le ordenaría abrir flexible mientras el `.md` le manda nombrar la hora, y la guarda
     * de `horarios_ofrecidos` trabaría todos esos mensajes.
     *
     * Al buscar la cadena en el `.md` que explica el contrato, el código nuevo queda INERTE hasta
     * que ese documento está de verdad vivo, y se enciende solo cuando llega. El rollback es
     * simétrico y no necesita deploy: se revierte el commit del `.md`, el marcador desaparece y todo
     * vuelve al comportamiento anterior en la siguiente sincronización.
     */
    const MARCADOR_OFERTA_FLEXIBLE = 'oferta_flexible';

    /**
     * Marcador que tiene que aparecer en el recurso `demo_agenda` de la dinámica nueva para que la
     * DEMO DIRECTA (misión demo-agendado-directo, 10/9/2026) se active: sin grilla, sin horarios,
     * sin segunda llamada de disponibilidad; el agente ofrece "te la puedo tener lista en diez
     * minutos" y cuando el lead acepta devuelve `agendar_demo: {ahora: true}`.
     *
     * Mismo mecanismo y mismo motivo que MARCADOR_OFERTA_FLEXIBLE (ver arriba): el `.md` y el
     * código llegan a producción a destiempo. Con este código arriba y el `.md` viejo, el modelo
     * seguiría pidiendo `solicita_disponibilidad` y el servidor —si ya ignorara la segunda llamada—
     * lo dejaría sin horarios que ofrecer; con el `.md` nuevo y el código viejo, el `agendar_demo`
     * sin `demo_id` se descartaría en silencio y el lead recibiría el link sin ninguna demo
     * asignada (exactamente el lead 30 del 4/8/2026). Buscando el marcador, las dos mitades
     * conmutan juntas en la sincronización siguiente al push del `.md`, y el rollback es sacar la
     * cadena, sin deploy.
     *
     * Reemplaza en la práctica a la apertura flexible, que nunca se encendió en producción (el
     * `.md` con `oferta_flexible` quedó como borrador en el informe del 2/9/2026).
     */
    const MARCADOR_DEMO_DIRECTA = 'demo_directa';

    /**
     * ¿El `.md` que gobierna la agenda de la dinámica nueva ya trae el contrato de apertura flexible?
     *
     * 🔴 El resultado se resuelve UNA VEZ por generación y viaja por parámetro o en una variable
     * local. NUNCA como propiedad de instancia: el service se resuelve del contenedor y una
     * propiedad con estado sobrevive entre leads dentro del mismo worker, que es exactamente la
     * clase de bug intermitente que este archivo ya documenta en oferta_vigente_sin_margen() y en
     * REAGENDADO_VENTANA_MINUTOS.
     *
     * Fail-safe: cualquier problema al leer el recurso (base caída, tabla sin sincronizar) devuelve
     * false y deja constancia. Un problema de infraestructura no puede cambiarle el guion al agente.
     *
     * @param Lead $lead Lead para el que se está generando la sugerencia.
     *
     * @return bool true si el contrato de apertura flexible está vivo para ESTE lead.
     */
    protected function contrato_oferta_flexible_activo(Lead $lead): bool
    {
        /* La apertura flexible es de la dinámica nueva y de ninguna otra. */
        if (! $lead->usa_experiencia_demo_nueva()) {
            return false;
        }

        try {
            $contenido = app(WhatsappProtocolService::class)->getRecurso('demo_agenda', $lead->demo_experiencia_efectiva());

            return strpos($contenido, self::MARCADOR_OFERTA_FLEXIBLE) !== false;
        } catch (\Throwable $e) {
            Log::channel('disponibilidad')->warning(
                '[DISPONIBILIDAD] No se pudo leer el recurso demo_agenda para decidir la apertura flexible; se sigue con la oferta con hora.',
                [
                    'lead_id' => $lead->id,
                    'error'   => $e->getMessage(),
                ]
            );

            return false;
        }
    }

    /**
     * ¿La demo directa está viva para este lead? Dinámica nueva + el marcador en su `demo_agenda`.
     *
     * Misma disciplina que contrato_oferta_flexible_activo(): se resuelve UNA vez por generación y
     * viaja por parámetro, nunca como propiedad de instancia; y ante cualquier problema leyendo el
     * recurso devuelve false, que es el comportamiento anterior (la grilla de siempre).
     *
     * @param Lead $lead
     *
     * @return bool
     */
    protected function contrato_demo_directa_activo(Lead $lead): bool
    {
        if (! $lead->usa_experiencia_demo_nueva()) {
            return false;
        }

        try {
            $contenido = app(WhatsappProtocolService::class)->getRecurso('demo_agenda', $lead->demo_experiencia_efectiva());

            return strpos($contenido, self::MARCADOR_DEMO_DIRECTA) !== false;
        } catch (\Throwable $e) {
            Log::channel('disponibilidad')->warning(
                '[DISPONIBILIDAD] No se pudo leer el recurso demo_agenda para decidir la demo directa; se sigue con la grilla.',
                [
                    'lead_id' => $lead->id,
                    'error'   => $e->getMessage(),
                ]
            );

            return false;
        }
    }

    /**
     * Normaliza lo que el modelo devolvió en `agendar_demo` cuando la demo directa está activa.
     *
     * Dos formas válidas desde el 17/10/2026 (misión flujo-lead-landing-closer):
     *
     *  - `{ahora: true}` (más las dos claves de previsión que escribe el servidor): la demo arranca en
     *    diez minutos, como siempre.
     *  - `{dia: "hoy|manana|lunes…|+N", hora: "HH:MM"}`: la demo para el momento concreto que nombró el
     *    lead. El servidor resuelve el instante acá (`inicio_resuelto`, Y-m-d H:i en la zona de la
     *    demo) con {@see resolver_inicio_de_demo_pedida()}, y la previsión de instancia es para ESA
     *    ventana, no para ahora. Si el día o la hora no se pueden leer, devuelve el paquete con
     *    `inicio_ilegible` para que generate_suggestion() lo saque y retenga el texto.
     *
     * Cualquier otro valor truthy (un `true` a secas, el objeto viejo con demo_id/fecha/hora de la
     * grilla) se sigue leyendo como "ahora", porque el modelo puede venir de un `.md` a medio
     * sincronizar y en la demo directa no hay otra cosa que eso pueda significar; la hora que hubiera
     * inventado se ignora y el camino "ahora" la retiene si el texto la nombra. Un valor vacío o null
     * queda como null.
     *
     * @param mixed $crudo Lo que vino en $parsed['agendar_demo'].
     * @param Lead  $lead
     *
     * @return array<string, mixed>|null
     */
    protected function normalizar_agendar_demo_directa($crudo, Lead $lead, ?string $texto = null): ?array
    {
        if (empty($crudo)) {
            return null;
        }

        $directa = app(DemoDirectaService::class);

        $dia  = is_array($crudo) && isset($crudo['dia']) ? trim((string) $crudo['dia']) : '';
        $hora = is_array($crudo) && isset($crudo['hora']) ? trim((string) $crudo['hora']) : '';
        if (($dia !== '' || $hora !== '') && $this->resolver_inicio_de_demo_pedida($dia, $hora) === null) {
            return ['dia' => $dia, 'hora' => $hora, 'inicio_ilegible' => true];
        }
        $pedido = app(AgendaDemoTemporalService::class)->pedido($lead);
        $inicio_anclado = null;
        $conflicto_temporal = false;
        if (($pedido['tipo'] ?? '') === 'ahora') {
            // «Ahora» es intención inmediata, nunca el minuto absoluto que el modelo recordó.
            $dia = $hora = '';
        } elseif (($pedido['tipo'] ?? '') === 'momento') {
            $inicio_anclado = Carbon::parse($pedido['inicio'], DemoDirectaService::TZ);
            if ($texto !== null && ! empty($crudo['ahora']) && ! $this->texto_nombra_la_hora($texto, $inicio_anclado)) {
                // No corregir sólo la BD mientras el texto confirma otra hora. Se retiene el
                // paquete anterior y se impide aplicarlo hasta que se corrija la contradicción.
                $inicio_anclado = null;
                $conflicto_temporal = true;
            } else {
                $dias = AppTime::now(DemoDirectaService::TZ)->startOfDay()->diffInDays($inicio_anclado->copy()->startOfDay(), false);
                $dia = $dias === 0 ? 'hoy' : ($dias === 1 ? 'manana' : '+' . $dias);
                $hora = $inicio_anclado->format('H:i');
            }
        } elseif (($pedido['tipo'] ?? '') === 'ambiguo') {
            return ['dia' => $dia, 'hora' => $hora, 'inicio_ilegible' => true, 'evidencia_temporal' => $pedido];
        }
        if ($dia !== '' || $hora !== '') {
            $inicio = $inicio_anclado ?: $this->resolver_inicio_de_demo_pedida($dia, $hora);
            if ($inicio === null) {
                return ['dia' => $dia, 'hora' => $hora, 'inicio_ilegible' => true];
            }

            $ventana = $directa->ventana_para($inicio);
            $libre   = $ventana['cabe'] ? $directa->instancia_libre($lead, $ventana['inicio'], $ventana['fin']) : null;

            return [
                'dia'                 => $dia,
                'hora'                => $inicio->format('H:i'),
                'inicio_resuelto'     => $inicio->format('Y-m-d H:i'),
                'demo_id_previsto'    => $libre !== null ? (int) $libre['demo']->id : null,
                'url_tienda_prevista' => DemoDirectaService::url_tienda($libre !== null ? $libre['demo'] : null),
                'evidencia_temporal'   => $pedido,
            ];
        }

        $prevista = $directa->elegir_prevista($lead);

        return [
            'ahora'               => true,
            'demo_id_previsto'    => $prevista['demo'] !== null ? (int) $prevista['demo']->id : null,
            'url_tienda_prevista' => DemoDirectaService::url_tienda($prevista['demo']),
            'evidencia_temporal'   => $pedido,
            'conflicto_temporal'   => $conflicto_temporal,
        ];
    }

    /** Contrasta la fecha que acompaña a la hora confirmada, no otros «hoy» del mensaje. */
    private function texto_confirma_otro_dia(string $texto, Carbon $inicio): bool
    {
        $hoy = AppTime::now(DemoDirectaService::TZ)->startOfDay();
        $dias = ['domingo' => 0, 'lunes' => 1, 'martes' => 2, 'miercoles' => 3, 'jueves' => 4, 'viernes' => 5, 'sabado' => 6];
        preg_match_all('/\b(hoy|ma[ñn]ana|lunes|martes|mi[eé]rcoles|jueves|viernes|s[aá]bado|domingo)\b\s*(?:,?\s*a\s+las?\s+)?(\d{1,2})(?::(\d{2}))?\b/u', mb_strtolower($texto, 'UTF-8'), $menciones, PREG_SET_ORDER);
        foreach ($menciones as $mencion) {
            $hora = sprintf('%02d:%02d', (int) $mencion[2], isset($mencion[3]) ? (int) $mencion[3] : 0);
            if ($hora !== $inicio->format('H:i')) {
                continue;
            }
            $nombre = strtr($mencion[1], ['ñ' => 'n', 'é' => 'e', 'á' => 'a']);
            if ($nombre === 'hoy' && ! $inicio->isSameDay($hoy)) {
                return true;
            }
            if ($nombre === 'manana' && ! $inicio->isSameDay($hoy->copy()->addDay())) {
                return true;
            }
            if (isset($dias[$nombre]) && $inicio->dayOfWeek !== $dias[$nombre]) {
                return true;
            }
        }

        return false;
    }

    /** El correo650 nombrado sin acción se recupera sólo desde evidencia inequívoca del lead. */
    private function normalizar_correo_de_agenda(Lead $lead, array $parsed, bool $recuperar = true): array
    {
        unset($parsed['conflicto_correo']);
        if ($recuperar) {
            unset($parsed['correo_corregido_manualmente']);
        }
        $evidencia = app(AgendaDemoTemporalService::class)->correo_reciente($lead);
        $correos = $evidencia['correos'];
        $accion = trim((string) ($parsed['guardar_email'] ?? ''));
        $texto = (string) ($parsed['mensaje_sugerido'] ?? '');
        $conflicto = '';
        if (count($correos) > 1 && (empty($parsed['correo_corregido_manualmente']) || ! in_array($accion, $correos, true))) {
            $conflicto = 'El lead mencionó varias casillas: hay que confirmar cuál usar.';
        } elseif (count($correos) === 1) {
            $correo = $correos[0];
            if ($accion !== '' && strcasecmp($accion, $correo) !== 0) {
                $conflicto = 'La acción guardar_email no coincide con el correo explícito del lead.';
            } elseif ($recuperar && $accion === '' && trim((string) $lead->email) === '' && stripos($texto, $correo) !== false) {
                $parsed['guardar_email'] = $correo;
                $parsed['evidencia_correo'] = $evidencia;
            }
        }
        if ($accion !== '' && $correos === [] && strcasecmp($accion, trim((string) $lead->email)) !== 0
            && empty($parsed['correo_corregido_manualmente'])) {
            $conflicto = 'La acción guardar_email trae una casilla que no está respaldada por un mensaje del lead.';
        }
        $destinatario = trim((string) ($parsed['guardar_email'] ?? ''));
        $destinatario = $destinatario !== '' ? $destinatario : trim((string) $lead->email);
        preg_match_all('/[A-Z0-9.!#$%&\x27*+\/=?^_`{|}~-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i', $texto, $correos_del_texto);
        foreach ($correos_del_texto[0] as $correo_del_texto) {
            if ($destinatario !== '' && filter_var($correo_del_texto, FILTER_VALIDATE_EMAIL)
                && strcasecmp($correo_del_texto, $destinatario) !== 0) {
                $conflicto = 'La casilla que nombra la respuesta no coincide con el destinatario de la acción.';
            }
        }
        // No basta que una IA invente una casilla y asegure haber enviado el correo.
        if ($accion === '' && empty($parsed['guardar_email']) && trim((string) $lead->email) === ''
            && preg_match('/(?:te (?:mand[eé]|envi[eé])|te (?:llega|mando|env[ií]o)).{0,50}(?:mail|correo)/iu', $texto)) {
            $conflicto = $conflicto ?: 'La respuesta promete un correo sin una casilla guardada ni una acción válida.';
        }
        if ($conflicto !== '') {
            $parsed['requiere_verificacion'] = true;
            $parsed['conflicto_correo'] = $conflicto;
            $parsed['razonamiento'] = trim((string) ($parsed['razonamiento'] ?? '')) . ' ⚠️ ' . $conflicto;
        }

        return $parsed;
    }

    /**
     * Convierte el `{dia, hora}` de `agendar_demo` en el instante de inicio de la demo pedida.
     *
     * El día va por {@see resolve_dia_solicitado()} con `hoy` habilitado (el vocabulario cerrado de
     * siempre: el modelo no hace aritmética de calendario, la hace Carbon). La hora acepta `HH:MM`,
     * `H:MM`, `HH:MM:SS` o `HH hs`/`HHhs`/`HH` (= en punto); "a la tarde" no es una hora y devuelve
     * null: el bloque le pide al agente que pregunte la hora en ese caso.
     *
     * @param string $dia
     * @param string $hora
     *
     * @return Carbon|null En la zona de la demo, con segundos en cero.
     */
    protected function resolver_inicio_de_demo_pedida(string $dia, string $hora): ?Carbon
    {
        $fecha = $this->resolve_dia_solicitado($dia, true);
        if ($fecha === null) {
            return null;
        }

        $hora_normalizada = mb_strtolower(trim($hora), 'UTF-8');
        if (! preg_match('/^(\d{1,2})(?::(\d{2}))?(?::\d{2})?\s*(?:hs?\.?|horas?)?$/u', $hora_normalizada, $m)) {
            return null;
        }
        $hh = (int) $m[1];
        $mm = isset($m[2]) && $m[2] !== '' ? (int) $m[2] : 0;
        if ($hh > 23 || $mm > 59) {
            return null;
        }

        try {
            return Carbon::parse($fecha . ' ' . sprintf('%02d:%02d', $hh, $mm), DemoDirectaService::TZ)->second(0);
        } catch (\Exception $e) {
            return null;
        }
    }

    /**
     * ¿Se puede asignar una demo que arranque en `$inicio`? Null si sí; si no, el motivo:
     *
     *  - `muy_pronto`: faltan menos de MINIMO_MINUTOS_PARA_TURNO_PEDIDO (el setup no llega).
     *  - `fuera_de_horario`: el inicio, o el inicio más la duración, cae fuera de la franja de la demo
     *    de ese día (`demo_horario_lunes_viernes` / `_sabado` / `_domingo`; una franja vacía = ese
     *    día no hay demo).
     *  - `no_cabe`: entre el inicio y las 23:59 no entra ni una demo de la duración configurada
     *    (mismo `cabe` de DemoDirectaService).
     *
     * Se evalúa dos veces a propósito: al generar (para retener el paquete y que lo vea una persona)
     * y al aplicar (el que manda: entre una y otra pueden pasar minutos).
     *
     * @param Carbon $inicio
     * @param Carbon $ahora
     *
     * @return string|null
     */
    public function validar_inicio_de_demo_pedida(Carbon $inicio, Carbon $ahora): ?string
    {
        if ($inicio->lt($ahora->copy()->addMinutes(self::minimo_minutos_para_turno_pedido()))) {
            return 'muy_pronto';
        }

        $franja = $this->horario_de_la_demo_del_dia($inicio);
        if ($franja === null) {
            return 'fuera_de_horario';
        }
        $fin_de_la_demo = $inicio->copy()->addMinutes(LeadDemoSettings::get_duracion_minutos());
        if ($inicio->lt($franja['desde']) || $fin_de_la_demo->gt($franja['hasta'])) {
            return 'fuera_de_horario';
        }

        if (! app(DemoDirectaService::class)->ventana_para($inicio)['cabe']) {
            return 'no_cabe';
        }

        return null;
    }

    /**
     * Minutos mínimos entre "ahora" y el inicio de una demo pedida para un momento concreto: el piso de
     * MINIMO_MINUTOS_PARA_TURNO_PEDIDO o lo que tarde el setup según la setting, lo que sea mayor. Con el
     * setup configurado en 20 minutos, "hoy a las 18" dicho a las 17:45 tampoco llega.
     *
     * @return int
     */
    public static function minimo_minutos_para_turno_pedido(): int
    {
        return max(self::MINIMO_MINUTOS_PARA_TURNO_PEDIDO, LeadDemoSettings::get_setup_minutos_antes());
    }

    /**
     * Inicio del turno asignado al lead como instante en la zona de la demo, o null si no tiene turno
     * legible (sin fecha, sin hora o con una hora que no parsea).
     *
     * @param Lead $lead
     *
     * @return Carbon|null
     */
    protected function inicio_del_turno_de(Lead $lead): ?Carbon
    {
        if ($lead->demo_date === null || trim((string) $lead->demo_start_time) === '') {
            return null;
        }

        try {
            return Carbon::parse(
                $lead->demo_date->format('Y-m-d') . ' ' . self::time_string_to_hhmm($lead->demo_start_time),
                DemoDirectaService::TZ
            );
        } catch (\Exception $e) {
            return null;
        }
    }

    /**
     * La franja de la demo del día de `$dia` (`demo_horario_*` de LeadDemoSettings), como dos Carbon
     * del mismo día, o null si ese día la franja está vacía (no hay demo).
     *
     * @param Carbon $dia
     *
     * @return array{desde: Carbon, hasta: Carbon}|null
     */
    protected function horario_de_la_demo_del_dia(Carbon $dia): ?array
    {
        if ($dia->dayOfWeek === Carbon::SUNDAY) {
            $franja = LeadDemoSettings::get_demo_horario_domingo();
        } elseif ($dia->dayOfWeek === Carbon::SATURDAY) {
            $franja = LeadDemoSettings::get_demo_horario_sabado();
        } else {
            $franja = LeadDemoSettings::get_demo_horario_lunes_viernes();
        }

        $partes = explode('-', trim((string) $franja));
        if (count($partes) !== 2 || ! preg_match('/^\d{1,2}:\d{2}$/', trim($partes[0])) || ! preg_match('/^\d{1,2}:\d{2}$/', trim($partes[1]))) {
            return null;
        }

        try {
            $fecha = $dia->copy()->setTimezone(DemoDirectaService::TZ)->format('Y-m-d');

            return [
                'desde' => Carbon::parse($fecha . ' ' . trim($partes[0]), DemoDirectaService::TZ),
                'hasta' => Carbon::parse($fecha . ' ' . trim($partes[1]), DemoDirectaService::TZ),
            ];
        } catch (\Exception $e) {
            return null;
        }
    }

    /**
     * Texto para el admin (y para el log) de cada motivo de {@see validar_inicio_de_demo_pedida()}.
     *
     * @param string $motivo
     *
     * @return string
     */
    protected function describir_motivo_de_turno_invalido(string $motivo): string
    {
        switch ($motivo) {
            case 'muy_pronto':
                return 'faltan menos de ' . self::minimo_minutos_para_turno_pedido() . ' minutos y el setup no llega';
            case 'fuera_de_horario':
                return 'cae fuera del horario de la demo de ese día';
            case 'no_cabe':
                return 'ya no entra una demo entera ese día';
            default:
                return $motivo;
        }
    }

    /**
     * ¿El texto nombra la hora de `$inicio`? Acepta `HH:MM`, `H:MM` y, si los minutos son cero, también
     * `HH hs` / `HHhs` / `HH h` / `HH horas`. Es la guarda de la hora del camino `{dia, hora}` (misión
     * flujo-lead-landing-closer, 17/10/2026): al revés que en el camino "ahora", acá el texto TIENE
     * que decirla, porque es lo único que le dice al lead para cuándo quedó.
     *
     * @param string $texto
     * @param Carbon $inicio
     *
     * @return bool
     */
    protected function texto_nombra_la_hora(string $texto, Carbon $inicio): bool
    {
        $hh = (int) $inicio->format('G');
        $mm = (int) $inicio->format('i');

        $texto_plano = mb_strtolower($texto, 'UTF-8');

        /* HH:MM o H:MM, con o sin cero adelante. */
        if (preg_match('/(?<!\d)0?' . $hh . ':' . sprintf('%02d', $mm) . '(?!\d)/u', $texto_plano)) {
            return true;
        }

        if ($mm === 0 && preg_match('/(?<!\d)0?' . $hh . '\s*(?:hs?\b|horas?\b)/u', $texto_plano)) {
            return true;
        }

        return false;
    }

    /**
     * Aplica `guardar_calificacion: {rubro, empleados, sistema_actual}` sobre el lead, en memoria
     * (misión flujo-lead-landing-closer, 17/10/2026). Las tres claves son opcionales.
     *
     *  - `rubro` → `business_type` (la columna que el panel y `claude/leads` ya usan como rubro;
     *    no hay una columna `rubro` aparte, ver la migración 2026_10_17_100000), recortado a 80.
     *  - `empleados` → `cantidad_empleados`: entero >= 0. Acepta "3", 3 y "3 personas" (se toma el
     *    primer número); "varios" no es un número y se ignora.
     *  - `sistema_actual` → texto <= 120 ("Excel", "cuaderno", "ninguno", el nombre del sistema).
     *
     * Un valor vacío NUNCA pisa un dato ya cargado: el modelo devuelve todas las claves aunque el
     * lead no haya dicho nada nuevo. Un valor con contenido sí lo pisa, en el flujo automático
     * también (a diferencia del nombre y el email, que tienen guard anti-alucinación): "somos 4 en
     * realidad" es una corrección frecuente y el dato no tiene efecto fuera del embudo.
     *
     * @param Lead                 $lead
     * @param array<string, mixed> $parsed
     * @param bool                 $for_approval Solo para el log.
     *
     * @return void
     */
    protected function aplicar_guardar_calificacion(Lead $lead, array $parsed, bool $for_approval): void
    {
        $calificacion = isset($parsed['guardar_calificacion']) && is_array($parsed['guardar_calificacion'])
            ? $parsed['guardar_calificacion']
            : null;
        if ($calificacion === null) {
            return;
        }

        $cambios = [];

        $rubro = isset($calificacion['rubro']) && is_scalar($calificacion['rubro']) ? trim((string) $calificacion['rubro']) : '';
        if ($rubro !== '') {
            $rubro = mb_substr($rubro, 0, 80, 'UTF-8');
            if ($rubro !== (string) $lead->business_type) {
                $lead->business_type = $rubro;
                $cambios['rubro']    = $rubro;
            }
        }

        $empleados = self::leer_cantidad_de_empleados(isset($calificacion['empleados']) ? $calificacion['empleados'] : null);
        /* `null` (sin dato) y `0` (trabaja solo) son distintos: un cast a int los confundiría y "solo yo"
         * nunca quedaría escrito sobre una columna vacía. */
        if ($empleados !== null && ($lead->cantidad_empleados === null || $empleados !== (int) $lead->cantidad_empleados)) {
            $lead->cantidad_empleados = $empleados;
            $cambios['empleados']     = $empleados;
        }

        $sistema = isset($calificacion['sistema_actual']) && is_scalar($calificacion['sistema_actual'])
            ? trim((string) $calificacion['sistema_actual'])
            : '';
        if ($sistema !== '') {
            $sistema = mb_substr($sistema, 0, 120, 'UTF-8');
            if ($sistema !== (string) $lead->sistema_actual) {
                $lead->sistema_actual      = $sistema;
                $cambios['sistema_actual'] = $sistema;
            }
        }

        if (! empty($cambios)) {
            Log::info('LeadAiService: calificación mínima del lead guardada vía acción estructurada.', [
                'lead_id'      => $lead->id,
                'cambios'      => $cambios,
                'for_approval' => $for_approval,
            ]);
        }
    }

    /**
     * Lee la cantidad de empleados que vino en `guardar_calificacion.empleados`: un entero >= 0, o null
     * si no es legible (vacío, "varios", negativo). "3 personas" → 3.
     *
     * @param mixed $crudo
     *
     * @return int|null
     */
    private static function leer_cantidad_de_empleados($crudo): ?int
    {
        if ($crudo === null || $crudo === '' || $crudo === false) {
            return null;
        }
        if (is_int($crudo) || is_float($crudo)) {
            return $crudo >= 0 ? (int) $crudo : null;
        }
        if (! is_string($crudo)) {
            return null;
        }

        /* "Solo yo", "trabajo solo", "ninguno", "nadie": es un dato (cero), no la falta de uno. Sin esto el
         * bloque seguía diciendo `empleados=(sin dato)` y el agente volvía a preguntar lo que el lead ya
         * contestó (17/10/2026). */
        $texto = trim((string) preg_replace('/\s+/', ' ', mb_strtolower(Str::ascii($crudo), 'UTF-8')));
        if (preg_match('/^(ninguno|ninguna|nadie|solo|sola|yo solo|yo sola|solo yo|sola yo|trabajo solo|trabajo sola|estoy solo|estoy sola|solo el dueno|solo la duena)\.?$/', $texto)) {
            return 0;
        }

        if (! preg_match('/\d+/', $texto, $m)) {
            return null;
        }

        return (int) $m[0];
    }

    /**
     * La guarda de `calificado` (D1 del plan, 17/10/2026): devuelve `contactado` en lugar de
     * `calificado` cuando no hay al menos un empleado registrado, ni en el lead ni en el
     * `guardar_calificacion` de este mismo paquete. Cualquier otro estado vuelve tal cual.
     *
     * Compartida entre create_pending_agendamiento_message() (para el badge del mensaje retenido) y
     * apply_parsed_response() (donde se aplica de verdad), así las dos dicen lo mismo.
     *
     * @param Lead                 $lead
     * @param string               $estado Slug ya normalizado.
     * @param array<string, mixed> $parsed
     *
     * @return string
     */
    protected function degradar_calificado_sin_empleados(Lead $lead, string $estado, array $parsed): string
    {
        if ($estado !== 'calificado') {
            return $estado;
        }

        /* La guarda es para el AVANCE a calificado. Un lead que ya está en calificado (o más adelante,
         * y el agente devuelve calificado como estado base durante la coordinación) no se retrocede a
         * contactado por no tener la cuenta cargada: lo calificó alguien antes de esta regla, o a mano. */
        if (! in_array((string) $lead->status, ['nuevo', 'contactado'], true)) {
            return 'calificado';
        }

        $en_el_lead    = (int) $lead->cantidad_empleados;
        $en_el_paquete = isset($parsed['guardar_calificacion']['empleados'])
            ? self::leer_cantidad_de_empleados($parsed['guardar_calificacion']['empleados'])
            : null;

        if ($en_el_lead >= 1 || ($en_el_paquete !== null && $en_el_paquete >= 1)) {
            return 'calificado';
        }

        Log::info('LeadAiService: estado "calificado" degradado a "contactado": sin empleados registrados.', [
            'lead_id'               => $lead->id,
            'cantidad_empleados'    => $lead->cantidad_empleados,
            'empleados_del_paquete' => $en_el_paquete,
        ]);

        return 'contactado';
    }

    /**
     * ¿El texto de un mensaje nombra una hora concreta?
     *
     * 🔴 El criterio ENTERO vive en LeadMessage::texto_menciona_una_hora(), con la lista de patrones
     * comentada uno por uno y el detalle de qué cubre y qué no. Acá sólo se delega, y a propósito:
     * las dos puntas del contrato flexible tienen que usar exactamente el mismo detector. Una es
     * ésta —el servidor decidiendo si le cree al modelo que su mensaje no nombró ninguna hora— y la
     * otra es el permiso del margen releyendo, un turno después, el texto que efectivamente le llegó
     * al lead (LeadMessage::ultima_oferta_fue_flexible()). Con dos implementaciones habría dos
     * criterios, y el mensaje que pasó por uno podría no pasar por el otro.
     *
     * 🔴 Y NO son las dos regex de $lead_proposed_time (más arriba, en
     * generate_suggestion_with_availability()). Aquéllas detectan el horario que propone el LEAD,
     * alimentan otro camino y valen para las dos dinámicas: tocarlas para esto les cambiaría el
     * sentido. Este detector tiene patrones propios, más amplios, y ellas quedan intactas.
     *
     * Sólo sirve para ENDURECER la guarda de `horarios_ofrecidos`, nunca para aflojarla: si devuelve
     * true, un mensaje que se declaró "oferta flexible" pierde esa credencial y se frena para
     * revisión humana.
     *
     * @param string $texto Texto del mensaje sugerido por el modelo.
     *
     * @return bool true si el texto nombra una hora.
     */
    protected function mensaje_menciona_una_hora(string $texto): bool
    {
        return LeadMessage::texto_menciona_una_hora($texto);
    }

    /**
     * ¿El modelo declaró de verdad `oferta_flexible: true`?
     *
     * 🔴 Hasta la revisión de esta misma rama esto era un `! empty($parsed['oferta_flexible'])`, y
     * eso tomaba el STRING `"false"` como verdadero — que es la forma en que un modelo de lenguaje
     * devuelve un booleano cuando se le escapa el JSON, y no es rara. Un `"false"` prendía la
     * credencial que saltea la guarda: el valor decía exactamente lo contrario de lo que el sistema
     * entendía. Lo mismo con `"no"`, con un array o con un objeto, que también son no-vacíos.
     *
     * Acá se acepta un true DE VERDAD y nada más: el booleano `true`, el entero `1`, el string `"1"`
     * y el string `"true"` (sin distinguir mayúsculas y tolerando espacios alrededor, que es lo
     * único que el modelo agrega sin querer). Cualquier otra cosa —incluidos `0`, `"0"`, `"false"`,
     * `null`, un array o un objeto— es false, o sea: no hay credencial y la guarda decide como antes
     * de esta misión.
     *
     * @param mixed $valor Valor crudo de la clave `oferta_flexible` del JSON del modelo.
     *
     * @return bool
     */
    protected function declara_oferta_flexible($valor): bool
    {
        if (is_bool($valor)) {
            return $valor === true;
        }

        if (is_int($valor)) {
            return $valor === 1;
        }

        if (is_string($valor)) {
            $normalizado = strtolower(trim($valor));

            return $normalizado === '1' || $normalizado === 'true';
        }

        return false;
    }

    /**
     * ¿El texto AFIRMA que la instancia ya se está preparando o que el turno ya está tomado?
     *
     * Es la mitad textual del criterio que limita la credencial flexible a la APERTURA (ver la
     * guarda de `horarios_ofrecidos` en generate_suggestion_with_availability()). Una apertura
     * OFRECE; este patrón busca lo contrario, la afirmación de que el trabajo ya arrancó o ya
     * terminó: "la estoy preparando", "se está armando", "ya quedó agendada", "ya la reservé".
     *
     * 🔴 Sólo GERUNDIOS y formas ya-hechas, nunca el presente simple. La diferencia importa y no es
     * estilística: el prompt le dicta al modelo una apertura que dice "te la dejo lista ahora mismo",
     * y "te la dejo / te la preparo" en presente es exactamente cómo se ofrece algo en rioplatense.
     * Meterlos en esta lista trabaría la apertura legítima que la misión vino a destrabar. El
     * gerundio y el pretérito, en cambio, no pueden ser un ofrecimiento.
     *
     * @param string $texto Texto del mensaje sugerido por el modelo.
     *
     * @return bool true si el texto afirma trabajo en curso o turno ya tomado.
     */
    protected function afirma_trabajo_en_curso(string $texto): bool
    {
        if (trim($texto) === '') {
            return false;
        }

        return preg_match(
            '/\b(?:'
            . 'est(?:oy|amos|[áa])\s+(?:prepar|arm|configur|reserv|dej|gener|cre)ando'
            . '|se\s+est[áa]\s+(?:prepar|arm|configur|gener|cre)ando'
            . '|(?:ya\s+)?qued[óo]\s+(?:agendad|reservad|confirmad|list)'
            . '|ya\s+est[áa]\s+(?:agendad|reservad|confirmad|list)'
            . '|ya\s+(?:la\s+|lo\s+|te\s+la\s+|te\s+lo\s+)?(?:agend[ée]|reserv[ée]|confirm[ée])'
            . ')/iu',
            $texto
        ) === 1;
    }

    /**
     * Resuelve la OFERTA PRIMARIA (grupo 306, prompt 03): el primer momento disponible real, para
     * que el agente solo lo redacte en vez de elegir entre una lista. Solo tiene sentido para leads
     * en la dinámica nueva — se devuelve `hay_disponibilidad: false` si no lo es, como resguardo si
     * algún llamador se equivoca de bandera.
     *
     * @param array<string, mixed> $availability_data     Estructura devuelta por build_availability_json().
     * @param bool                 $usa_experiencia_nueva
     *
     * @return array<string, mixed> Ver ejemplo en el prompt: hay_disponibilidad, es_hoy, fecha,
     *                              dia_label, hora, demo_id, texto_referencia, y oferta_manana
     *                              (misma forma, primer slot en una fecha posterior a hoy).
     */
    protected function resolve_oferta_primaria(array $availability_data, bool $usa_experiencia_nueva): array
    {
        if (! $usa_experiencia_nueva) {
            return ['hay_disponibilidad' => false];
        }

        $demos_json = isset($availability_data['demos']) && is_array($availability_data['demos'])
            ? $availability_data['demos']
            : [];

        $hoy_key    = AppTime::now()->format('Y-m-d');
        $manana_key = AppTime::now()->copy()->addDay()->format('Y-m-d');

        $primaria = $this->primer_slot_disponible($demos_json, null);
        if ($primaria === null) {
            return ['hay_disponibilidad' => false];
        }

        $result = [
            'hay_disponibilidad' => true,
            'es_hoy'             => $primaria['fecha'] === $hoy_key,
            'fecha'              => $primaria['fecha'],
            'dia_label'          => $primaria['dia_label'],
            'hora'               => $primaria['hora'],
            'demo_id'            => $primaria['demo_id'],
            'texto_referencia'   => $this->texto_referencia_oferta($primaria['fecha'], $primaria['hora'], $hoy_key, $manana_key),
        ];

        /* Primer slot en una fecha POSTERIOR a hoy (no necesariamente mañana: si mañana está lleno,
         * es el próximo día con lugar). Es lo que el agente necesita para "si hoy no podés...". */
        $manana = $this->primer_slot_disponible($demos_json, $hoy_key);
        $result['oferta_manana'] = $manana === null
            ? ['hay_disponibilidad' => false]
            : [
                'hay_disponibilidad' => true,
                'es_hoy'             => false,
                'fecha'              => $manana['fecha'],
                'dia_label'          => $manana['dia_label'],
                'hora'               => $manana['hora'],
                'demo_id'            => $manana['demo_id'],
                'texto_referencia'   => $this->texto_referencia_oferta($manana['fecha'], $manana['hora'], $hoy_key, $manana_key),
            ];

        return $result;
    }

    /**
     * Encuentra, entre todas las demos, el slot más temprano (fecha y hora) — opcionalmente
     * excluyendo una fecha puntual (para buscar "el primero después de hoy").
     *
     * Las fechas de las claves de $demos_json[demo_id] vienen como "día Y-m-d" (ej.
     * "lunes 2026-08-03"); se comparan por el sufijo Y-m-d, que ordena cronológicamente como
     * string. Los horarios "HH:MM" también ordenan cronológicamente como string.
     *
     * @param array<int, array<string, array<int, string>>> $demos_json
     * @param string|null                                    $fecha_excluida Y-m-d a saltear, o null.
     *
     * @return array{fecha: string, dia_label: string, hora: string, demo_id: int}|null
     */
    private function primer_slot_disponible(array $demos_json, ?string $fecha_excluida): ?array
    {
        $mejor = null;

        foreach ($demos_json as $demo_id => $slots_por_fecha) {
            if (! is_array($slots_por_fecha)) {
                continue;
            }
            foreach ($slots_por_fecha as $date_label => $slots) {
                if (! is_array($slots) || empty($slots)) {
                    continue;
                }
                if (! preg_match('/(\d{4}-\d{2}-\d{2})$/', (string) $date_label, $m)) {
                    continue;
                }
                $fecha = $m[1];
                if ($fecha_excluida !== null && $fecha === $fecha_excluida) {
                    continue;
                }

                $slots_ordenados = array_map('strval', $slots);
                sort($slots_ordenados);
                $primer_hora = $slots_ordenados[0];

                if ($mejor === null || $fecha < $mejor['fecha'] || ($fecha === $mejor['fecha'] && $primer_hora < $mejor['hora'])) {
                    $mejor = [
                        'fecha'     => $fecha,
                        'dia_label' => (string) $date_label,
                        'hora'      => $primer_hora,
                        'demo_id'   => (int) $demo_id,
                    ];
                }
            }
        }

        return $mejor;
    }

    /**
     * Texto de referencia para el modelo ("hoy a las 18:05", "mañana a las 09:00", "el 2026-08-10 a
     * las 10:00") — material para que el agente redacte, no un texto que se envía tal cual al lead.
     *
     * @param string $fecha      Y-m-d del slot.
     * @param string $hora       HH:MM del slot.
     * @param string $hoy_key    Y-m-d de hoy.
     * @param string $manana_key Y-m-d de mañana.
     *
     * @return string
     */
    private function texto_referencia_oferta(string $fecha, string $hora, string $hoy_key, string $manana_key): string
    {
        if ($fecha === $hoy_key) {
            $dia_texto = 'hoy';
        } elseif ($fecha === $manana_key) {
            $dia_texto = 'mañana';
        } else {
            $dia_texto = 'el ' . $fecha;
        }

        return "{$dia_texto} a las {$hora}";
    }

    /**
     * Revalida los horarios que el TEXTO del mensaje declaró haber ofrecido (grupo 306, prompt 04)
     * contra un cálculo FRESCO de disponibilidad, justo antes de enviar.
     *
     * La disponibilidad se calcula al GENERAR la sugerencia, pero el mensaje se envía recién
     * después de la aprobación humana — minutos u horas más tarde. Hasta este prompt, la única
     * revalidación era la del horario que el lead ELIGIÓ (agendar_demo, con lock por demo_id); los
     * horarios que el MENSAJE ofrece nunca se revalidaban, así que una sugerencia aprobada tarde
     * podía ofrecer horarios ya tomados o ya pasados.
     *
     * @param Lead                              $lead
     * @param array<int, array<string, string>> $horarios_ofrecidos Declarados por el modelo:
     *                                           [{fecha: Y-m-d, desde: HH:MM, hasta: HH:MM}, ...].
     *
     * @return array<int, mixed> Los ítems de $horarios_ofrecidos que YA NO están disponibles en
     *                           ninguna demo. Vacío = todos siguen en pie.
     */
    public function revalidar_horarios_ofrecidos(Lead $lead, array $horarios_ofrecidos): array
    {
        /* Ampliar la ventana si algún horario declarado cae más allá de los 7 días default (mismo
         * fix que el bug del lead #232, 2/7/2026): la oferta primaria puede reflejar una fecha
         * lejana si el lead pidió explícitamente "en 10 días" y eso ensanchó la ventana al generar
         * la sugerencia. Sin esto, esa fecha nunca aparecería en el recálculo por defecto y se
         * marcaría como caducada aunque siga libre. */
        $fecha_mas_lejana = null;
        foreach ($horarios_ofrecidos as $item_fecha) {
            if (! is_array($item_fecha) || ! isset($item_fecha['fecha'])) {
                continue;
            }
            $fecha_item = trim((string) $item_fecha['fecha']);
            if ($fecha_item !== '' && ($fecha_mas_lejana === null || $fecha_item > $fecha_mas_lejana)) {
                $fecha_mas_lejana = $fecha_item;
            }
        }

        $usa_experiencia_nueva    = $lead->usa_experiencia_demo_nueva();
        $calendar_snapshot_unused = null;
        /* El margen mínimo de anticipación decide qué se puede OFRECER, no si lo ya ofrecido sigue
         * en pie. Como la oferta primaria es siempre el primer slot que sobrevive a ese margen,
         * revalidar con el margen puesto cancela la oferta más cercana ante cualquier demora de
         * aprobación mayor a un minuto -- pasó con el lead 30 el 4/8/2026: 11:30 ofrecido 11:14,
         * cancelado al aprobar, con el slot todavía libre. Acá el margen va en 0 a propósito; lo
         * que sigue vigente es "ya pasó" (filtro de slots pasados, sin tocar) y "se ocupó" (capa 1
         * de bloqueo por demo_id, sin tocar).
         *
         * Caso borde DECIDIDO a propósito, no un olvido: si el horario ofrecido queda a menos del
         * margen pero todavía no pasó (ej. 11:30 aprobado 11:29), el mensaje SALE igual. Es lo
         * correcto -- el lead recibe un horario real y la instancia se prepara con lo que haya. El
         * costo de mandarlo es que el setup arranque justo; el costo de cancelarlo es un lead
         * caliente sin respuesta. No "arreglar" esto reintroduciendo el margen acá: es exactamente
         * el bug que este comentario describe arriba. */
        $availability_fresca      = $this->build_availability_json(self::DIAS_DISPONIBILIDAD, $calendar_snapshot_unused, $fecha_mas_lejana, (int) $lead->id, $usa_experiencia_nueva, 0);
        $demos_json = isset($availability_fresca['demos']) && is_array($availability_fresca['demos'])
            ? $availability_fresca['demos']
            : [];

        $caducados = [];
        foreach ($horarios_ofrecidos as $item) {
            if (! is_array($item)) {
                $caducados[] = $item;
                continue;
            }

            $fecha     = isset($item['fecha']) ? trim((string) $item['fecha']) : '';
            $desde_raw = isset($item['desde']) ? trim((string) $item['desde']) : '';
            /* Normalizar a HH:MM (mismo criterio que descartar_agendamiento_fuera_de_slots()). */
            $desde = '';
            if (preg_match('/(\d{1,2}):(\d{2})/', $desde_raw, $m)) {
                $desde = str_pad($m[1], 2, '0', STR_PAD_LEFT) . ':' . $m[2];
            }

            if ($fecha === '' || $desde === '') {
                $caducados[] = $item;
                continue;
            }

            $sigue_disponible = false;
            foreach ($demos_json as $slots_por_fecha) {
                if (! is_array($slots_por_fecha)) {
                    continue;
                }
                foreach ($slots_por_fecha as $date_label => $slots) {
                    if (! is_array($slots)) {
                        continue;
                    }
                    if (! preg_match('/(\d{4}-\d{2}-\d{2})$/', (string) $date_label, $m_fecha) || $m_fecha[1] !== $fecha) {
                        continue;
                    }
                    if (in_array($desde, array_map('strval', $slots), true)) {
                        $sigue_disponible = true;
                        break 2;
                    }
                }
            }

            if (! $sigue_disponible) {
                $caducados[] = $item;
            }
        }

        return $caducados;
    }

    /**
     * ¿Este (fecha, hora) sigue en pie aunque el margen mínimo de anticipación ya lo haya sacado
     * de la grilla, porque es un horario que YA le ofrecimos a ESTE lead en un mensaje enviado?
     *
     * El margen decide qué se puede OFRECER, no si lo ya ofrecido sigue en pie. Como la oferta
     * primaria es siempre el primer slot que sobrevive al margen, nace pegada al borde: al turno
     * siguiente, cuando el lead acepta, el reloj ya la sacó de la grilla. Este método es el
     * segundo chequeo, acotado, que rescata exactamente ese caso — y sólo ese.
     *
     * El orden del cuerpo importa y es barato primero: gate por dinámica, después la consulta a
     * `horarios_ofrecidos` (una alucinación del modelo muere ahí, sin pagar el recálculo), y recién
     * al final la grilla margen-0.
     *
     * 🔴 Lo que este método NO relaja: "ya pasó" (la grilla margen-0 sigue descartando un slot que
     * arrancó) y "lo ocupó otro" (la grilla pasa igual por la capa 1 de bloqueo por demo_id, con
     * exclude_lead_id = este lead). Sólo puede convertir un "no" en un "sí" cuando las tres cosas
     * se dan juntas — está en un mensaje enviado a ESTE lead, no pasó, y nadie más lo tiene.
     *
     * ⚠️ Alcance exacto de esa garantía, para no afirmar de más: este método corre ADENTRO del lock
     * `demo_slot_hold_{demo_id}`, así que ÉL no abre ninguna ventana de doble-booking. Pero existe
     * una ventana PREEXISTENTE, anterior a este fix y fuera de su alcance: el lock se libera bastante
     * antes del único $lead->save() que persiste demo_date/demo_start_time, así que dos aprobaciones
     * concurrentes sobre la misma instancia pueden validar las dos y recién chocar al escribir. Ese
     * agujero no se toca acá (es cirugía sobre el ciclo de vida del lock, decisión aparte): lo que
     * este método garantiza es que no la ensancha.
     *
     * @param Lead       $lead                 Lead que está aceptando el horario.
     * @param int        $demo_id              Instancia física de demo.
     * @param string     $demo_date            Fecha en Y-m-d.
     * @param string     $demo_start           Horario de inicio en HH:MM.
     * @param array|null $ventanas_sin_margen  Referencia de salida: las ventanas extendidas de la
     *                                         MISMA grilla margen-0. Si el slot se rescata, su
     *                                         ventana tiene que salir de acá y no de la grilla con
     *                                         margen, donde ese slot ni existe.
     * @param string|null $permiso_por_horario Horario VIEJO con el que se consulta el permiso, en
     *                                         vez de $demo_start (misión reagendado-al-proximo-slot).
     *                                         Default null = comportamiento de siempre.
     *
     * @return bool true si el horario se rescata del margen.
     */
    protected function oferta_vigente_sin_margen(Lead $lead, int $demo_id, string $demo_date, string $demo_start, &$ventanas_sin_margen = null, ?string $permiso_por_horario = null): bool
    {
        $ventanas_sin_margen = [];

        if ($demo_id <= 0 || $demo_date === '' || $demo_start === '') {
            return false;
        }

        /* Gate por dinámica. En la dinámica actual el margen es 30 hardcodeado en
         * compute_day_slots_for_demo() y el override no lo toca, así que el recálculo daría
         * exactamente lo mismo: el gate ahorra una grilla entera y deja escrito que este fix es de
         * la dinámica nueva (igual que el del grupo 330). */
        if (! $lead->usa_experiencia_demo_nueva()) {
            return false;
        }

        /* 🔴 Gate por fecha, y va ANTES de la consulta y de la grilla porque es el que saca el
         * costo del camino mayoritario. El margen mínimo de anticipación SÓLO filtra slots de HOY:
         * el filtro de compute_day_slots_for_demo() es `if ($is_today && $slot_start < $now_minutes
         * + $margen)`. Para cualquier otra fecha, la grilla margen-0 devuelve exactamente lo mismo
         * que la grilla con margen, así que el rescate no puede cambiar nada y recalcular sería
         * pagar una grilla entera (N+1 medido: ~365 queries / ~475ms con una sola demo, y en
         * producción hay 3) adentro de un lock con TTL de 8s, para nada.
         *
         * No sacar esto por creerlo redundante: agendar para mañana o más adelante es el caso
         * mayoritario, y es justo el que este gate deja afuera. */
        if ($demo_date !== AppTime::now()->format('Y-m-d')) {
            return false;
        }

        /* Primero la pregunta barata: ¿se lo ofrecimos nosotros? Una alucinación del modelo (un
         * horario que el lead nunca recibió) muere acá, sin pagar el recálculo de la grilla.
         *
         * 🔴 $permiso_por_horario (misión reagendado-al-proximo-slot): el permiso para saltar el
         * margen es "este horario se lo ofrecimos nosotros" y vive en `lead_messages.horarios_ofrecidos`
         * de un mensaje ENVIADO. Cuando el sistema le corre el turno al próximo slot, ese slot nuevo
         * no está en ninguno: lo eligió PHP hace un minuto y el mensaje todavía es `sugerido`. Por
         * eso lo que viaja en el paquete no es un permiso, es el horario VIEJO —el que sí se le
         * ofreció— y acá se consulta con ÉL: mismo criterio de siempre, misma consulta a la misma
         * base.
         *
         * ⚠️ Este método NO sanea ese parámetro y no puede hacerlo: le llega ya resuelto. Quien lo
         * sanea es el llamador de la aprobación (apply_parsed_response() →
         * marca_reagendado_coherente()), porque la clave la escribe el modelo y una marca inventada
         * es una exención del margen. Con ese saneamiento, lo que el parámetro NO puede regalar es
         * un slot inexistente (la grilla margen-0 de abajo sigue exigiendo que el horario pedido no
         * haya arrancado y esté libre) ni una exención fuera de la ventana del reagendado. Si algún
         * día aparece otro llamador que lo pase, tiene que sanearlo igual.
         *
         * Sin esta marca, el reagendado se frena solo en los 5 minutos previos al slot nuevo, que es
         * justo cuando el admin aprueba. */
        /* 🔴 UNA sola lectura de "¿vino marca de reagendado?", y de acá para abajo se usa siempre
         * ésta. El string vacío cuenta como AUSENCIA de marca, igual que null: hasta la revisión de
         * esta rama, este bloque trataba `''` como "sin marca" (caía a $demo_start) mientras que la
         * segunda fuente del permiso, más abajo, preguntaba `=== null` y por lo tanto lo trataba
         * como "con marca". Dos lecturas distintas del mismo valor dejan un caso que no es ni una
         * cosa ni la otra. El saneamiento del llamador (apply_parsed_response()) hoy sólo produce
         * null o un string no vacío, así que esto no cambia ningún camino real: cierra la grieta
         * antes de que aparezca un segundo llamador. */
        $hay_marca_de_reagendado = ($permiso_por_horario !== null && $permiso_por_horario !== '');

        $hora_del_permiso = $hay_marca_de_reagendado
            ? $permiso_por_horario
            : $demo_start;

        $permiso_por_oferta = LeadMessage::horario_figura_como_ofrecido((int) $lead->id, $demo_date, $hora_del_permiso);

        /* 🔴 SEGUNDA FUENTE DEL PERMISO: la cadena de OFERTA FLEXIBLE.
         *
         * Cuando la apertura no nombró ninguna hora ("ahora mismo o cuando te quede cómodo") y el
         * lead contesta "dale, ahora", el horario que el sistema elige sale de una grilla fresca y
         * NUNCA se le ofreció a nadie: no figura en ningún `horarios_ofrecidos`, así que la primera
         * fuente no puede darle permiso y el margen lo frena. Sin esto, la oferta flexible no
         * arreglaría el problema de caducidad: lo MUDARÍA del mensaje de apertura al que confirma
         * el turno, y el lead quedaría trabado igual.
         *
         * 🔴 Y qué cuenta como "cadena flexible" es más estrecho de lo que parece, a propósito: NO
         * alcanza con que el último mensaje enviado tenga `horarios_ofrecidos` en `[]`. Ese `[]` lo
         * escriben también los mensajes que el prompt manda declarar así cuando no ofrecen horarios,
         * incluidos los que ofrecen un horario EN PROSA y lo declaran mal — la patología que el
         * warning de más abajo existe para denunciar. ultima_oferta_fue_flexible() exige además que
         * el TEXTO que le llegó al lead no nombre ninguna hora, y busca el último mensaje que HABLÓ
         * DE AGENDA (no el último a secas, que cualquier saliente automático del medio desplazaba).
         *
         * Lo que esta segunda fuente NO afloja, y es todo lo que importa:
         * - "ya pasó" sigue en pie: la grilla margen-0 de abajo sigue exigiendo que el slot no haya
         *   arrancado.
         * - "lo ocupó otro" sigue en pie: esa misma grilla pasa por la capa 1 de bloqueo por demo_id.
         * - Sólo HOY, dos veces: el gate de fecha de más arriba, y la ventana de un día de la propia
         *   ultima_oferta_fue_flexible(). Y sólo dinámica nueva (gate de dinámica).
         * - Sólo se renuncia AL MARGEN, que es la misma renuncia ya decidida y documentada en
         *   revalidar_horarios_ofrecidos().
         * - No toca el permiso del reagendado: sólo corre cuando $permiso_por_horario es null.
         * - Se apaga sola con el rollback del `.md` (contrato_oferta_flexible_activo()).
         */
        $permiso_por_cadena_flexible = false;
        if (! $permiso_por_oferta && ! $hay_marca_de_reagendado) {
            $permiso_por_cadena_flexible = $this->contrato_oferta_flexible_activo($lead)
                && LeadMessage::ultima_oferta_fue_flexible((int) $lead->id, self::ESTADOS_REQUIEREN_SUPERVISION_AGENDAMIENTO);

            /* 🔴 Acá NO se loguea el rescate. Otorgar el permiso no es rescatar: la grilla margen-0
             * de más abajo todavía puede negar el horario (si ya arrancó, o si lo ocupó otro lead),
             * y en ese caso una línea que dijera "Horario rescatado" estaría afirmando un hecho que
             * no ocurrió. La línea sale una sola vez, cuando el rescate se confirma de verdad. */
        }

        if (! $permiso_por_oferta && ! $permiso_por_cadena_flexible) {
            /* 🔴 Alerta a propósito, y en warning: este es el único camino por el que el rescate
             * NO dispara sin que haya pasado nada raro con el horario. Hay un guard conocido (ver
             * el bloque que exige `horarios_ofrecidos` en el paquete del agente) que existe
             * justamente porque el modelo a veces NO declara los horarios que ofreció; cuando eso
             * pasa, el permiso no existe, el rescate no dispara y el síntoma del 25/8/2026 vuelve
             * — sólo que ahora el lead queda mudo en vez de recibir un correctivo falso. Queremos
             * poder verlo en el log en vez de deducirlo. */
            Log::channel('disponibilidad')->warning(
                '[DISPONIBILIDAD] El horario no se rescató del margen: no figura como ofrecido a este lead en ningún mensaje enviado.',
                [
                    'lead_id'          => $lead->id,
                    'demo_id'          => $demo_id,
                    'demo_date'        => $demo_date,
                    'demo_start'       => $demo_start,
                    'hora_del_permiso' => $hora_del_permiso,
                ]
            );

            return false;
        }

        /* 🔴 El 0 va acá, como argumento explícito de ESTA llamada, y no como bandera de instancia
         * ni como setting: una bandera con estado se filtra a la próxima llamada del mismo request
         * y convierte esto en un bug intermitente imposible de reproducir (grupo 330, prompt 01,
         * textual). El resto del sistema sigue leyendo la setting como siempre. */
        $snapshot_unused = null;
        $config_unused   = null;
        $ventanas_grilla = null;
        /* Ventana de UN día en vez de self::DIAS_DISPONIBILIDAD, y es seguro: acá $demo_date ya es
         * HOY (lo garantiza el gate de arriba), y prepare_slot_availability_context() con
         * $specific_date recorre desde la fecha mínima aceptable —que en la dinámica nueva es hoy—
         * hasta el mayor entre (mínima + days_ahead - 1) y la fecha pedida. Con days_ahead = 1 los
         * dos extremos son hoy, así que working_days queda en [hoy]. Los slots de una fecha se
         * calculan por fecha (blocked_by_demo[$demo_id][$fecha], closer_busy[$fecha]) y no dependen
         * de qué otras fechas haya en la ventana, así que el resultado para $demo_date es idéntico
         * al de la ventana completa — con una fracción de las queries, que es lo que importa
         * cuando esto corre adentro de un lock con TTL de 8s.
         *
         * La llamada va en UNA sola línea, igual que la de revalidar_horarios_ofrecidos(): el
         * detector del §7 de la misión enumera los call sites que NO pasan margen, y es un awk
         * línea por línea. Partida en varias líneas, este call site aparecería como candidato en
         * cada triage futuro aunque el 0 esté puesto. */
        $fresca = $this->build_availability_json(1, $snapshot_unused, $demo_date, (int) $lead->id, true, 0, $config_unused, $ventanas_grilla);

        $slots_por_fecha = isset($fresca['demos'][$demo_id]) && is_array($fresca['demos'][$demo_id])
            ? $fresca['demos'][$demo_id]
            : [];

        $rescatado = false;
        foreach ($slots_por_fecha as $date_label => $slots) {
            /* Las claves vienen como "martes 2026-08-25": mismo criterio de sufijo Y-m-d que ya
             * usan descartar_agendamiento_fuera_de_slots(), revalidar_horarios_ofrecidos() y la
             * revalidación bajo lock. */
            if (! is_array($slots) || ! preg_match('/(\d{4}-\d{2}-\d{2})$/', (string) $date_label, $m_fecha) || $m_fecha[1] !== $demo_date) {
                continue;
            }

            if (in_array($demo_start, array_map('strval', $slots), true)) {
                $rescatado = true;
                break;
            }
        }

        /* Se asigna al final y de una sola vez: si el rescate no prosperó, el llamador recibe un
         * array vacío y nunca un mapa a medio llenar (mismo criterio que build_availability_json). */
        $ventanas_sin_margen = ($rescatado && is_array($ventanas_grilla)) ? $ventanas_grilla : [];

        /* La línea que hace medible el rescate por cadena flexible. Va en info y no en warning: acá
         * no pasó nada raro, es el camino previsto — pero es el único que convierte un "no" del
         * margen en un "sí" sin que el horario figure en ningún mensaje enviado, así que tiene que
         * poder verse en el log en vez de deducirse. */
        if ($rescatado && $permiso_por_cadena_flexible) {
            Log::channel('disponibilidad')->info(
                '[DISPONIBILIDAD] Horario rescatado del margen por cadena de oferta flexible.',
                [
                    'lead_id'    => $lead->id,
                    'demo_id'    => $demo_id,
                    'demo_date'  => $demo_date,
                    'demo_start' => $demo_start,
                ]
            );
        }

        return $rescatado;
    }

    /**
     * Envoltorio fail-safe de oferta_vigente_sin_margen(): si el rescate revienta, se degrada a
     * "no rescata" y el flujo sigue por el camino normal.
     *
     * 🔴 Por qué existe, y por qué los DOS llamadores entran por acá y no por el método directo:
     * el rescate corre adentro del lock `demo_slot_hold_{demo_id}` y hace una consulta a base más
     * una grilla completa. Si cualquiera de las dos tira (deadlock de MySQL, error en el armado de
     * la grilla), la excepción se propaga, se saltea el release() del lock, y el lock queda tomado
     * sus 8s de TTL: en esa ventana toda otra aprobación sobre esa misma instancia cae en el camino
     * de "no se pudo tomar el lock". Un error de infraestructura no puede dejar un lock colgado ni
     * tumbar una aprobación.
     *
     * Es la misma degradación segura que ya usa LeadSuggestionSendService alrededor de
     * revalidar_horarios_ofrecidos(): se sigue, y queda constancia en el log.
     *
     * @param Lead       $lead
     * @param int        $demo_id
     * @param string     $demo_date
     * @param string     $demo_start
     * @param array|null  $ventanas_sin_margen Referencia de salida (ver oferta_vigente_sin_margen()).
     * @param string|null $permiso_por_horario Horario VIEJO con el que se consulta el permiso (ver
     *                                         oferta_vigente_sin_margen()). Default null = de siempre.
     *
     * @return bool true si el horario se rescata del margen; false también si el rescate falló.
     */
    protected function rescate_del_margen_seguro(Lead $lead, int $demo_id, string $demo_date, string $demo_start, &$ventanas_sin_margen = null, ?string $permiso_por_horario = null): bool
    {
        try {
            return $this->oferta_vigente_sin_margen($lead, $demo_id, $demo_date, $demo_start, $ventanas_sin_margen, $permiso_por_horario);
        } catch (\Throwable $e) {
            Log::channel('disponibilidad')->warning(
                '[DISPONIBILIDAD] Falló el rescate del margen de anticipación; se sigue por el camino normal (sin rescate).',
                [
                    'lead_id'    => $lead->id,
                    'demo_id'    => $demo_id,
                    'demo_date'  => $demo_date,
                    'demo_start' => $demo_start,
                    'error'      => $e->getMessage(),
                ]
            );

            $ventanas_sin_margen = [];

            return false;
        }
    }

    /**
     * Ajusta el vencimiento del token de ingreso al turno recién escrito en $lead (extraído del
     * bloque de agendar_demo el 10/9/2026 para que la demo directa lo reutilice; el porqué completo
     * es el que sigue, tal cual estaba inline).
     *
     * El TOKEN de ingreso acompaña al reagendado, igual que ya hace
     * LeadController::update_demo_end_time_json() con la edición manual desde el
     * panel (mismo servicio, mismo criterio de extender/acortar, mismo piso de
     * `now + gracia`). Sin esto, un lead que reagenda por WhatsApp —el camino más
     * común— se queda con el vencimiento calculado contra el turno VIEJO: el gate
     * público (`DemoExperienciaController::evaluar_ingreso()`) lo deja pasar porque
     * lee la hora en vivo, pero el login real contra la instancia
     * (`DemoIngresoController::store()`) rechaza el token vencido y el lead nunca
     * entra, sin ningún error visible para nadie (bug medido en producción el
     * 3/9/2026, lead 594).
     *
     * Igual que el panel: sólo si hay un token emitido y no revocado (uno revocado
     * se revocó a propósito, extenderlo acá lo reviviría; sin token todavía no hay
     * nada que ajustar — lo resuelve calcular_expiracion() cuando se emita).
     *
     * 🔴 Desde el 11/9/2026 SÍ delega en DemoIngresoTokenService::calcular_expiracion() (antes este
     * método evitaba a propósito ese servicio porque parseaba sin timezone explícito, y acá se
     * replicaba el cálculo de update_demo_end_time_json en su lugar). Dejó de ser necesario:
     * calcular_expiracion() ahora fija el timezone explícito en sus dos Carbon::parse() y además
     * agrega el piso de bloqueo_real_minutos (ver LeadDemoSettings::KEY_BLOQUEO_REAL_MINUTOS), que
     * duplicar acá a mano hubiera sido la tercera copia de la misma fórmula.
     *
     * Si el aviso a la instancia falla, a propósito NO se revierte el reagendado
     * (a diferencia del panel, que sí revierte): acá el agente ya le confirmó al
     * lead el horario nuevo por WhatsApp, y revertir dejaría al lead creyendo que
     * tiene un turno que el sistema deshizo. Queda logueado; si el token no se pudo
     * ajustar, el lead va a repetir el mismo síntoma de hoy y se resuelve a mano con
     * "Reemitir" desde el panel.
     *
     * 🔴 SE LE PASA AL SERVICIO UNA INSTANCIA APARTE de Lead, no `$lead`. Adentro,
     * extender_vencimiento()/acortar_vencimiento() hacen `$lead->update([...])`, que
     * persiste TODOS los atributos sucios del modelo en ese momento — y acá `$lead`
     * todavía tiene en memoria `demo_flexible`, `status` y todo lo que el resto de
     * apply_parsed_response() (otras ~1000 líneas: intervención humana, mensaje,
     * flags de notificación) va a seguir mutando antes de EL ÚNICO `$lead->save()`
     * del método (documentado como tal en varios puntos de este archivo). Guardar acá
     * a través de `$lead` dejaría, ante cualquier excepción posterior sin catch, el
     * reagendado y el token persistidos a medias sin el resto de los flags — exactamente
     * el estado "a medias" que este archivo evita a propósito en otros lugares (ver
     * el `Lead::query()->whereKey()->update()` de más abajo en el método). Una
     * instancia recién traída de la base no tiene ninguna otra mutación pendiente, así
     * que su propio `update()` toca únicamente la columna del token (y `demo_id`, si
     * hiciera falta fijarlo para resolver la demo correcta — ver abajo).
     *
     * @param Lead   $lead          Lead con demo_id/demo_date/demo_end_time YA escritos en memoria.
     * @param int    $demo_id       Instancia asignada (se fija explícito en la instancia aparte).
     * @param string $demo_date     Y-m-d del turno.
     * @param string $demo_end      HH:MM de fin del turno.
     * @param bool   $es_reagendado Sólo para el log.
     *
     * @return void
     */
    public function ajustar_token_de_ingreso_al_turno(Lead $lead, int $demo_id, string $demo_date, string $demo_end, bool $es_reagendado): void
    {
        if (! empty($lead->demo_ingreso_token) && is_null($lead->demo_ingreso_token_revocado_at)) {
            try {
                $gracia_token             = LeadDemoSettings::get_gracia_minutos_post();
                $token_service_reagendado = new \App\Services\DemoIngresoTokenService();

                /* Vencimiento del turno NUEVO (11/9/2026): delegado a calcular_expiracion(), que ya
                 * incluye el piso de bloqueo_real_minutos además de fin+gracia. $lead trae
                 * demo_date/demo_start_time/demo_end_time YA escritos en memoria con el turno nuevo
                 * (ver el docblock del parámetro) -- recalcularlo acá con solo fin+gracia, como se
                 * hacía antes, dejaba el token más corto de lo que la política real pide. */
                $expira_nueva_token = $token_service_reagendado->calcular_expiracion($lead);

                /* Instancia aparte (ver docblock de arriba). demo_id se fija explícito
                 * por si el reagendado cambió también de instancia de demo: sin esto,
                 * loadMissing('demo') adentro del servicio resolvería la demo VIEJA. */
                $lead_para_token = Lead::find($lead->id);
                if ($lead_para_token !== null) {
                    $lead_para_token->demo_id = $demo_id;

                    if ($lead->demo_ingreso_token_expira_at === null
                        || $lead->demo_ingreso_token_expira_at->lt($expira_nueva_token)) {
                        $token_service_reagendado->extender_vencimiento($lead_para_token, $expira_nueva_token);
                    } else {
                        /* Piso del acorte: nunca un vencimiento en el pasado. */
                        $ahora_para_token = AppTime::now();
                        $piso_token       = $ahora_para_token->copy()->addMinutes($gracia_token);
                        $expira_objetivo_token = $expira_nueva_token->lt($piso_token) ? $piso_token : $expira_nueva_token;
                        $token_service_reagendado->acortar_vencimiento($lead_para_token, $expira_objetivo_token);
                    }
                }
            } catch (\Throwable $e) {
                Log::error('LeadAiService: no se pudo ajustar el token de ingreso al reagendar la demo por WhatsApp.', [
                    'lead_id'       => $lead->id,
                    'demo_id'       => $demo_id,
                    'demo_date'     => $demo_date,
                    'demo_end'      => $demo_end,
                    'is_reagendado' => $es_reagendado,
                    'error'         => $e->getMessage(),
                ]);
            }
        }
    }

    /**
     * Frena una APROBACIÓN cuyo horario ya no está disponible: no se le envía nada al lead, se le
     * avisa al admin y se tira, para que LeadController devuelva 422.
     *
     * 🔴 La regla, desde el 25/8/2026: nunca más se envía un texto reescrito firmado con el nombre
     * del admin que aprobó otra cosa. Hasta acá, cuando el slot se caía entre la aprobación y la
     * escritura, el sistema pisaba el `content` del mensaje aprobado con un correctivo y lo mandaba
     * igual — y como el mensaje ya tenía `sent_by_admin_id`, al lead le salía "Sugerido por la IA ·
     * aprobado por <admin>" arriba de un texto que ese admin nunca leyó. Peor todavía con texto
     * editado: approve_message_with_edit_json() usa el texto del admin y descarta el correctivo, o
     * sea que el lead recibía "confirmado 17:05" sin que hubiera demo agendada.
     *
     * Es, además, lo que el docblock de LeadSuggestionSendService::send_suggestion() ya declaraba
     * ("si la validación falla no se envía nada al lead: el error se propaga para que
     * LeadController devuelva 422") y el código contradecía. Esto no cambia un contrato: hace que
     * el código cumpla el que ya tenía escrito.
     *
     * Mismo mecanismo que el bloque de horarios caducados de LeadSuggestionSendService (pasa el
     * mensaje a `rechazado` + requiere_verificacion, marca el lead, deja bloque rojo en el hilo,
     * refresca el panel), que ya cumplía esta regla.
     *
     * 🔴 Esto es SÓLO para descartes LEGÍTIMOS y definitivos: el turno ya pasó, lo tomó otro lead,
     * o la franja prometida ya no entra. Reintentar no los cambia, y por eso acá se paga el precio
     * completo (lead marcado, tarea abierta, mensaje rechazado). Un timeout del lock de la
     * instancia NO entra por acá: es contención transitoria y reintentable, y tiene su propia
     * excepción (AprobacionEnCursoException), que no marca nada y sólo le pide al admin que vuelva
     * a aprobar en unos segundos.
     *
     * @param Lead             $lead             Lead dueño de la conversación.
     * @param LeadMessage|null $existing_message Mensaje aprobado que se estaba aplicando.
     * @param int              $demo_id          Instancia física de demo (solo para el log).
     * @param string           $demo_date        Fecha en Y-m-d.
     * @param string           $demo_start       Horario de inicio en HH:MM.
     * @param string           $motivo           Motivo legible, va al log y al bloque rojo.
     *
     * @throws HorarioYaNoDisponibleException Siempre. Es el punto de la función.
     *
     * @return void
     */
    private function frenar_por_horario_no_disponible(Lead $lead, ?LeadMessage $existing_message, int $demo_id, string $demo_date, string $demo_start, string $motivo): void
    {
        Log::channel('disponibilidad')->error(
            '[DISPONIBILIDAD] Aprobación frenada: el horario que el mensaje confirmaba ya no está disponible. No se envió nada al lead.',
            [
                'lead_id'    => $lead->id,
                'demo_id'    => $demo_id,
                'demo_date'  => $demo_date,
                'demo_start' => $demo_start,
                'message_id' => $existing_message !== null ? $existing_message->id : null,
                'motivo'     => $motivo,
            ]
        );

        /* Cancela el token del job y limpia ai_auto_send_at: la burbuja no puede seguir mostrando
         * un countdown que va a fallar igual (mismo criterio que
         * LeadSuggestionSendService::handle_auto_send_agendamiento_gate()). */
        if ($existing_message !== null) {
            (new LeadAiSuggestionAutoSendScheduler())->cancel_for_message((int) $existing_message->id);
        }

        /* 🔴 El mensaje NO puede quedar en `sugerido`, y esto no es cosmético del panel.
         * build_user_content() sólo tiene rama especial para `rechazado` ("SISTEMA (sugerencia no
         * enviada al lead)"); un `sugerido` cae en la rama genérica y se le manda a Claude como
         * "[fecha] SISTEMA: <texto que confirma las 17:05>", así que la PRÓXIMA generación cree que
         * al lead se le confirmó el turno — cuando no se le envió nada y no hay demo en la base.
         * Además el panel seguiría mostrando el botón de aprobar sobre un paquete que ya se frenó,
         * y LeadAiSuggestionScheduler::clear_stale_pending_suggestions() BORRA los `sugerido` en el
         * próximo inbound, con lo que se perdería el rastro.
         *
         * Se reutiliza `rechazado` + requiere_verificacion, exactamente como el bloque de horarios
         * caducados de LeadSuggestionSendService: no se inventa un estado nuevo, y el registro
         * queda en el hilo (no se borra) para poder auditar qué se había aprobado y por qué no
         * salió. */
        if ($existing_message !== null) {
            $existing_message->status                = 'rechazado';
            $existing_message->requiere_verificacion = true;
            $existing_message->save();
        }

        /* 🔴 Update acotado sobre el query builder, y NO $lead->save(). Para cuando se llega acá,
         * $lead ya tiene mutaciones en memoria de bloques anteriores del mismo método
         * (cancelar_demo pudo haber limpiado demo_date, guardar_nombre pudo haber cambiado
         * contact_name). Un save() las persistiría A MEDIAS: la demo vieja cancelada y la nueva sin
         * agendar. Esto es exactamente lo que alguien "simplificaría" a $lead->save(): no se hace.
         *
         * 🔴 Y se marca SOLO requiere_intervencion_humana: claude_auto_reply NO se apaga. Apagarlo
         * deja al lead mudo — LeadAiSuggestionScheduler corta al toque si claude_auto_reply es
         * false, así que el lead escribe "¿che, quedó lo de las 17:05?" y no pasa nada; y resolver
         * requiere_intervencion_humana desde el panel NO lo vuelve a prender (LeadController lo
         * documenta). Lucas pidió que quede pendiente, marcado para intervención humana y con el
         * error visible en la conversación; apagar el agente es una consecuencia extra que no
         * pidió. */
        Lead::query()->whereKey($lead->id)->update([
            'requiere_intervencion_humana' => true,
            /* Toda escalada deja su motivo: sin él la bandeja no la pone en rojo y primero. */
            'intervencion_motivo'          => mb_substr('El horario que el mensaje confirmaba ya no está disponible (' . $motivo . ')', 0, 255),
        ]);

        /* Bajar `tiene_sugerencia_pendiente` ahora que el mensaje pasó a `rechazado`: si queda
         * prendida, LeadFollowupService y los comandos de recordatorio saltean el lead hasta el
         * próximo ciclo de sugerencias.
         *
         * 🔴 Va sobre un $lead->fresh() y NO sobre $lead: sync_suggestion_flags() termina en un
         * save(), y el $lead de este método ya tiene mutaciones a medias en memoria (ver el
         * comentario de arriba). El fresh() es un modelo recién leído de la base — trae el
         * requiere_intervencion_humana que se acaba de escribir y no arrastra nada sin persistir. */
        $lead_fresco = $lead->fresh();
        if ($lead_fresco !== null) {
            $lead_fresco->sync_suggestion_flags();
        }

        /* 🔴 Y alguien se tiene que enterar fuera del navegador. El camino normal de
         * requiere_intervencion_humana (apply_parsed_response) crea una AdminTask, busca el
         * is_default_task_assignee y notifica; acá, sin eso, el único aviso sería el toast del 422
         * en la pantalla del admin que apretó aprobar — si cerró la pestaña o estaba aprobando en
         * tanda, el lead se enfría sin que nada lo denuncie. Es el MISMO mecanismo, no una copia:
         * el bloque se extrajo a crear_tarea_de_intervencion_humana() y lo llaman los dos. No tira
         * nunca (try/catch adentro): fallar creando una tarea no puede impedir el freno. */
        $this->crear_tarea_de_intervencion_humana(
            $lead,
            'No se envió la sugerencia aprobada: el turno del ' . $demo_date . ' a las ' . $demo_start
            . ' ya no está disponible (' . $motivo . '). La demo no se agendó. Revisá la conversación y '
            . 'pedí una sugerencia nueva con disponibilidad fresca.'
        );

        /* El log del hilo emite emit_conversation_updated() por dentro (ver
         * LeadConversationErrorLogger::log()), así que acá NO se vuelve a emitir: serían dos
         * eventos Pusher y dos GET de la conversación desde el SPA por un solo cambio. */
        (new LeadConversationErrorLogger())->log(
            (int) $lead->id,
            'No se envió: el horario que este mensaje confirmaba ya no está disponible',
            'El turno del ' . $demo_date . ' a las ' . $demo_start . ' ya no está libre (' . $motivo . '). '
            . 'No se le envió nada al lead y la demo no se agendó. Pedí una sugerencia nueva con disponibilidad fresca.'
        );

        throw new HorarioYaNoDisponibleException(
            'El horario que este mensaje confirmaba ya no está disponible. No se envió nada al lead: pedí una sugerencia nueva.'
        );
    }

    /**
     * Crea la AdminTask de "revisar conversación" para un lead que quedó marcado para intervención
     * humana, la asigna a los setters y notifica.
     *
     * 🔴 Es el bloque que antes vivía inline en apply_parsed_response(), extraído tal cual y sin
     * cambiarle una línea de comportamiento, porque ahora tiene DOS llamadores: el camino normal
     * (`requiere_intervencion_humana` en el paquete del agente) y el freno por horario ya no
     * disponible (frenar_por_horario_no_disponible()). Ese segundo camino marca el lead igual que
     * el primero, y sin la tarea el único aviso sería el toast del 422 en el navegador del admin
     * que apretó aprobar: si cerró la pestaña o estaba aprobando en tanda, el lead se enfría sin
     * que nada lo denuncie.
     *
     * No tira nunca: todo el cuerpo está envuelto en try/catch, porque fallar creando una tarea no
     * puede impedir ni el procesamiento del mensaje ni el freno de la aprobación.
     *
     * Una sola tarea abierta por lead escalado (29/11/2026): como escalar ya no apaga al agente, el lead sigue generando turnos
     * escalados. Si el lead ya estaba escalado y tiene una tarea `lead_alert` abierta, NO se crea otra: el motivo nuevo se suma al
     * contenido de la abierta (si no estaba) y la función devuelve false para que el llamador no repita push ni WhatsApp.
     *
     * @param Lead      $lead                Lead que requiere revisión humana.
     * @param string    $motivo_intervencion Motivo legible; vacío cae a un texto por defecto.
     * @param bool|null $ya_estaba_escalado  false = el lead NO estaba escalado antes de este turno (la escalada es nueva: siempre
     *                                       tarea nueva); true o null = estaba escalado o no se sabe (se reutiliza la tarea abierta).
     *
     * @return bool false sólo si se reutilizó la tarea abierta (no se avisa de nuevo); true si se creó una nueva o si falló al crearla (se avisa igual).
     */
    private function crear_tarea_de_intervencion_humana(Lead $lead, string $motivo_intervencion, ?bool $ya_estaba_escalado = null): bool
    {
        try {
            /* La tarea de alerta abierta del lead, si la hay y el lead sigue escalado. */
            if ($ya_estaba_escalado !== false) {
                $abierta = \App\Models\AdminTask::query()
                    ->where('lead_id', (int) $lead->id)
                    ->where('created_via', 'lead_alert')
                    ->where('is_done', false)
                    ->orderByDesc('id')
                    ->first();
                if ($abierta !== null) {
                    $motivo_nuevo = trim($motivo_intervencion);
                    if ($motivo_nuevo !== '' && mb_strpos((string) $abierta->content, $motivo_nuevo) === false) {
                        $abierta->content = trim((string) $abierta->content) . "\n— " . $motivo_nuevo;
                        $abierta->save();
                    }

                    Log::info('LeadAiService: el lead sigue escalado con su tarea abierta; no se crea otra ni se avisa de nuevo.', [
                        'lead_id' => $lead->id,
                        'task_id' => $abierta->id,
                    ]);

                    return false;
                }
            }

            /* Obtener el admin con is_default_task_assignee = true para notificarlo (si existe). */
            $default_assignee = \App\Models\Admin::where('is_default_task_assignee', true)->first();

            /* Armar título legible: priorizar nombre del lead, luego empresa, luego teléfono. */
            $identificador = '';
            if (! empty($lead->contact_name)) {
                $identificador = $lead->contact_name;
            } elseif (! empty($lead->company_name)) {
                $identificador = $lead->company_name;
            } else {
                $identificador = $lead->phone ?? "Lead #{$lead->id}";
            }

            $task_title   = "Revisar conversación de {$identificador}";
            $task_content = $motivo_intervencion !== ''
                ? $motivo_intervencion
                : 'Claude detectó que esta conversación requiere revisión humana.';

            /* Obtener el sort_order más bajo disponible para que aparezca primero. */
            \App\Models\AdminTask::increment('sort_order');

            /* Admin creador: default assignee, primer admin o ID 1 (compatible PHP 7, sin ?->). */
            $created_by_admin_id = 1;
            if ($default_assignee) {
                $created_by_admin_id = $default_assignee->id;
            } else {
                $fallback_admin = \App\Models\Admin::first();
                if ($fallback_admin) {
                    $created_by_admin_id = $fallback_admin->id;
                }
            }

            /* Se crea sin asignar por defecto: la asignación real (si corresponde) se
             * resuelve más abajo vía la pivot admin_task_assignees. "Sin asignar" significa
             * que la puede tomar cualquier admin, no que la vean todos (corrección de Lucas,
             * grupo 180 prompt 05). */
            $task = \App\Models\AdminTask::create([
                'created_by_admin_id' => $created_by_admin_id,
                'assigned_admin_id'   => null,
                'lead_id'             => $lead->id,
                'title'               => $task_title,
                'content'             => $task_content,
                'todos'               => null,
                'is_done'             => false,
                'sort_order'          => 0,
                /* Origen de la tarea: alerta automática generada por LeadAiService. */
                'created_via'         => 'lead_alert',
            ]);

            /* Regla nueva (grupo 180, prompt 05): las tareas que nacen de conversaciones de
             * leads se asignan a todos los admins marcados como "setter". Si no hay ninguno
             * configurado, la tarea queda sin asignar (comportamiento previo, "la puede
             * tomar cualquiera") y no se rompe nada. */
            $setter_ids = \App\Services\AdminTaskAssignmentResolver::for_lead_task();
            if (! empty($setter_ids)) {
                $task->assigned_admins()->sync($setter_ids);

                /* Mantener sincronizada la columna legacy assigned_admin_id con el primer id
                 * de la lista, mismo criterio que el resto de los orígenes de AdminTask
                 * (AdminTaskController, ClaudeTaskIngestController). */
                $task->assigned_admin_id = $setter_ids[0];
                $task->save();
            }

            /* Notificaciones in-app (+ broadcast / Web Push) para los admins asignados (o
             * todos, si quedó sin asignar). Envuelto en try/catch propio: un fallo acá no
             * debe impedir que la tarea recién creada quede persistida ni que el mensaje del
             * lead se siga procesando. */
            try {
                \App\Services\AdminTaskNotificationService::create_for_task($task);
            } catch (\Throwable $e) {
                Log::error('LeadAiService: error al crear notificaciones de tarea de alerta.', [
                    'lead_id' => $lead->id,
                    'task_id' => $task->id,
                    'error'   => $e->getMessage(),
                ]);
            }

            Log::info('LeadAiService: tarea de alerta creada por intervención humana requerida.', [
                'lead_id'            => $lead->id,
                'motivo'             => $task_content,
                'assigned_admin_ids' => $setter_ids,
            ]);

            return true;
        } catch (\Throwable $e) {
            Log::error('LeadAiService: error al crear tarea de alerta de intervención humana.', [
                'lead_id' => $lead->id,
                'error'   => $e->getMessage(),
            ]);

            /* Si falló crear la tarea, el aviso sale igual (como antes de esta regla): sin tarea, el push es lo único que le llega a una persona. */
            return true;
        }
    }

    /**
     * A partir del JSON de disponibilidad (build_availability_json), arma por cada fecha un texto
     * legible con los horarios agrupados en bloques contiguos y partidos por turno (mañana/tarde),
     * para que el agente los ofrezca como rangos ("de 8 a 9 de la mañana, y de 13 a 16:30 de la
     * tarde") en vez de enumerar todos los slots.
     *
     * La unión se hace entre demos (un horario es ofrecible si está libre en cualquier demo física).
     * El corte de bloque usa la frecuencia de slots configurada: dos horarios consecutivos pertenecen
     * al mismo bloque solo si están separados por <= frecuencia_slots_min; cualquier hueco mayor abre
     * un bloque nuevo. Los slots se separan primero por turno (mañana < 12:00, tarde >= 12:00) y luego
     * se agrupan, para que ningún bloque cruce el mediodía. Un bloque de un solo horario se expresa
     * como "a las HH" en vez de "de HH a HH".
     *
     * @param array<string, mixed> $availability_data Estructura devuelta por build_availability_json().
     *
     * @return array<string, string> Mapa "día Y-m-d" => texto legible (o '' si no hay slots ese día).
     */
    private function format_availability_readable(array $availability_data): array
    {
        $frecuencia = (int) LeadDemoSettings::get_frecuencia_slots_minutos();
        if ($frecuencia <= 0) {
            $frecuencia = 30;
        }

        $demos = isset($availability_data['demos']) && is_array($availability_data['demos'])
            ? $availability_data['demos']
            : [];

        /* Unir los slots de todas las demos por fecha (ofrecible si está libre en cualquiera). */
        $slots_por_fecha = [];
        foreach ($demos as $demo_slots_by_date) {
            if (! is_array($demo_slots_by_date)) {
                continue;
            }
            foreach ($demo_slots_by_date as $date_label => $slots) {
                if (! is_array($slots)) {
                    continue;
                }
                if (! isset($slots_por_fecha[$date_label])) {
                    $slots_por_fecha[$date_label] = [];
                }
                foreach ($slots as $slot) {
                    /* Clave por valor para deduplicar entre demos. */
                    $slots_por_fecha[$date_label][(string) $slot] = true;
                }
            }
        }

        $result = [];
        foreach ($slots_por_fecha as $date_label => $slot_set) {
            /* Pasar cada "HH:MM" a minutos desde medianoche. */
            $minutos = [];
            foreach (array_keys($slot_set) as $hhmm) {
                if (preg_match('/^(\d{1,2}):(\d{2})$/', (string) $hhmm, $m)) {
                    $minutos[] = (int) $m[1] * 60 + (int) $m[2];
                }
            }
            if (empty($minutos)) {
                $result[$date_label] = '';
                continue;
            }
            sort($minutos, SORT_NUMERIC);

            /* Separar por turno ANTES de agrupar, para que ningún bloque cruce el mediodía. */
            $manana = [];
            $tarde  = [];
            foreach ($minutos as $mn) {
                if ($mn < 12 * 60) {
                    $manana[] = $mn;
                } else {
                    $tarde[] = $mn;
                }
            }

            $partes = array_merge(
                $this->describe_slot_blocks($manana, $frecuencia, 'de la mañana'),
                $this->describe_slot_blocks($tarde, $frecuencia, 'de la tarde')
            );

            $result[$date_label] = implode(', y ', $partes);
        }

        return $result;
    }

    /**
     * Agrupa una lista de minutos ya ordenada en bloques contiguos (corte cuando el salto supera la
     * frecuencia) y devuelve la descripción legible de cada bloque, con la etiqueta de turno dada.
     *
     * @param int[]  $minutos_ordenados Minutos desde medianoche, ordenados ascendente.
     * @param int    $frecuencia        Frecuencia de slots en minutos (separación esperada entre contiguos).
     * @param string $turno             Etiqueta de turno ("de la mañana" / "de la tarde").
     *
     * @return string[] Descripciones de cada bloque contiguo.
     */
    private function describe_slot_blocks(array $minutos_ordenados, int $frecuencia, string $turno): array
    {
        if (empty($minutos_ordenados)) {
            return [];
        }

        $partes = [];
        $inicio = $minutos_ordenados[0];
        $prev   = $minutos_ordenados[0];
        $count  = count($minutos_ordenados);

        for ($i = 1; $i < $count; $i++) {
            if ($minutos_ordenados[$i] - $prev > $frecuencia) {
                $partes[] = $this->describe_single_block($inicio, $prev, $turno);
                $inicio   = $minutos_ordenados[$i];
            }
            $prev = $minutos_ordenados[$i];
        }
        $partes[] = $this->describe_single_block($inicio, $prev, $turno);

        return $partes;
    }

    /**
     * Describe un bloque contiguo como texto legible. Un bloque de un solo horario ("desde" ==
     * "hasta") se expresa como "a las HH"; un rango como "de HH a HH". Ambos con el turno.
     *
     * @param int    $desde Minuto de inicio del bloque.
     * @param int    $hasta Minuto de fin del bloque (último slot ofrecible).
     * @param string $turno Etiqueta de turno.
     *
     * @return string
     */
    private function describe_single_block(int $desde, int $hasta, string $turno): string
    {
        if ($desde === $hasta) {
            return 'a las ' . self::format_minutes_to_hhmm($desde) . ' ' . $turno;
        }

        return 'de ' . self::format_minutes_to_hhmm($desde) . ' a ' . self::format_minutes_to_hhmm($hasta) . ' ' . $turno;
    }

    /**
     * Resuelve el horario configurado (H:i-H:i) para un día de semana dado, según la dinámica.
     *
     * En la dinámica nueva la franja es la propia de la demo (grupo 306) — no tiene días sin
     * trabajo, porque la demo se ofrece siempre. En la dinámica actual sigue siendo el horario
     * laboral del closer (vacío = no trabaja ese día).
     *
     * @param int                   $dow                   Día de semana Carbon (0=domingo … 6=sábado).
     * @param bool                  $usa_experiencia_nueva
     * @param array<string, string> $horario_closer_por_dia Claves 'lv' | 'sab' | 'dom'.
     * @param array<string, string> $horario_demo_por_dia   Mismas claves, franja propia de la demo.
     *
     * @return string
     */
    private function horario_por_dia_semana(int $dow, bool $usa_experiencia_nueva, array $horario_closer_por_dia, array $horario_demo_por_dia): string
    {
        $tabla = $usa_experiencia_nueva ? $horario_demo_por_dia : $horario_closer_por_dia;

        if ($dow === 0) {
            return $tabla['dom'];
        }
        if ($dow === 6) {
            return $tabla['sab'];
        }

        return $tabla['lv'];
    }

    /**
     * Prepara días hábiles, consulta de bloqueos y mapa de fechas para disponibilidad.
     *
     * Centraliza la lógica compartida entre get_available_slots() y build_availability_json().
     * Si algún día queda sin slots libres en la unión de demos, agrega un día hábil extra.
     *
     * Cuando se provee $specific_date, la fecha objetivo AMPLÍA la ventana en vez de
     * recortarla: el rango recorrido va desde mañana hasta el mayor entre
     * (mañana + $days_ahead - 1 días) y la fecha solicitada, inclusive (solo días con
     * horario configurado). Esto evita que una fecha pedida por el lead cercana a hoy
     * achique la ventana y deje afuera días que el lead podía llegar a pedir después
     * (causa raíz del bug del lead #12, 13/7/2026).
     *
     * @param int         $days_ahead    Cantidad de días CORRIDOS (no hábiles) a recorrer desde mañana.
     *                                   Antes representaba días hábiles a juntar; desde el 13/7/2026
     *                                   representa el largo fijo de la ventana en días corridos
     *                                   (self::DIAS_DISPONIBILIDAD). Los días sin horario configurado
     *                                   se excluyen del resultado pero no extienden el recorrido.
     * @param string|null $specific_date Fecha objetivo en formato Y-m-d, o null para comportamiento por defecto.
     * @param int|null    $margen_hoy_override Reemplaza el margen mínimo de anticipación SOLO para
     *                                   esta llamada (grupo 330, prompt 01). null = usa la setting
     *                                   configurada, igual que siempre.
     *
     * @return array<string, mixed>
     */
    protected function prepare_slot_availability_context(int $days_ahead = self::DIAS_DISPONIBILIDAD, ?string $specific_date = null, ?int $exclude_lead_id = null, bool $usa_experiencia_nueva = false, ?int $margen_hoy_override = null): array
    {
        /* Parámetros de configuración de demos. */
        $duracion    = LeadDemoSettings::get_duracion_minutos();
        $setup_antes = LeadDemoSettings::get_setup_minutos_antes();
        $gracia_post = LeadDemoSettings::get_gracia_minutos_post();

        /* Parámetros para generación dinámica de slots (incorporados en prompt 075/076). */
        /* Horarios laborales del closer por día de semana, en formato H:i-H:i. */
        $horario_lv        = LeadDemoSettings::get_closer_horario_lunes_viernes();
        $horario_sab       = LeadDemoSettings::get_closer_horario_sabado();
        $horario_dom       = LeadDemoSettings::get_closer_horario_domingo();
        /* Franja propia de la demo por día de semana (grupo 306): independiente del closer. */
        $demo_horario_lv   = LeadDemoSettings::get_demo_horario_lunes_viernes();
        $demo_horario_sab  = LeadDemoSettings::get_demo_horario_sabado();
        $demo_horario_dom  = LeadDemoSettings::get_demo_horario_domingo();
        /* Frecuencia en minutos entre slots candidatos (ej. 30 = :00 y :30). */
        $frecuencia_slots  = LeadDemoSettings::get_frecuencia_slots_minutos();
        /* Checkbox: si true la llamada del closer también debe terminar dentro del horario. */
        $llamada_termina   = LeadDemoSettings::get_llamada_debe_terminar_en_horario();
        /* Duración de la llamada del closer post-demo en minutos. */
        $duracion_closer   = LeadDemoSettings::get_duracion_llamada_closer_minutos();
        /* Margen mínimo para ofrecer un horario de HOY (grupo 306, prompt 02). Solo aplica en la
         * dinámica nueva; la actual sigue sin ofrecer horarios de hoy.
         * $margen_hoy_override (grupo 330, prompt 01): distinto de null solo cuando el llamador
         * pide explícitamente reemplazar la setting para ESTA llamada (revalidar_horarios_ofrecidos()
         * pasa 0) -- el resto de los llamadores no lo pasan, así que siguen leyendo la setting igual
         * que siempre. */
        $demo_minimo_minutos_desde_ahora = $margen_hoy_override !== null
            ? $margen_hoy_override
            : LeadDemoSettings::get_demo_minimo_minutos_desde_ahora();

        /*
         * Config agrupada para pasarla a compute_day_slots_for_demo() y get_all_slots_for_day()
         * sin tener que extender la firma con 6+ parámetros individuales.
         */
        $slot_config = [
            'horario_lv'                       => $horario_lv,
            'horario_sab'                      => $horario_sab,
            'horario_dom'                      => $horario_dom,
            'demo_horario_lv'                  => $demo_horario_lv,
            'demo_horario_sab'                 => $demo_horario_sab,
            'demo_horario_dom'                 => $demo_horario_dom,
            'usa_experiencia_nueva'            => $usa_experiencia_nueva,
            'frecuencia_slots'                 => $frecuencia_slots,
            'duracion'                         => $duracion,
            'gracia_post'                      => $gracia_post,
            'duracion_llamada_closer'          => $duracion_closer,
            'llamada_debe_terminar_en_horario' => $llamada_termina,
            'demo_minimo_minutos_desde_ahora'  => $demo_minimo_minutos_desde_ahora,
        ];

        /* Tabla horario por día de semana, una para el closer y otra para la demo (grupo 306):
         * la dinámica nueva resuelve el día contra la franja propia de la demo, que no tiene
         * días sin trabajo — el closer no gobierna cuándo se ofrece la demo. */
        $horario_closer_por_dia = ['lv' => $horario_lv, 'sab' => $horario_sab, 'dom' => $horario_dom];
        $horario_demo_por_dia   = ['lv' => $demo_horario_lv, 'sab' => $demo_horario_sab, 'dom' => $demo_horario_dom];

        /* Log de diagnóstico: config activa para esta ejecución, facilita comparar con slots resultantes. */
        Log::channel('disponibilidad')->info(
            '[DISPONIBILIDAD] Config activa: '
            . "duracion={$duracion}min, setup_antes={$setup_antes}min, gracia_post={$gracia_post}min, "
            . "duracion_closer={$duracion_closer}min, frecuencia_slots={$frecuencia_slots}min, "
            . 'llamada_termina=' . ($llamada_termina ? 'si' : 'no') . ', '
            . "horario_lv={$horario_lv}, horario_sab={$horario_sab}, "
            . 'horario_dom=' . ($horario_dom !== '' ? $horario_dom : 'sin trabajo')
        );

        /* Demos activas; sin ellas se delega al algoritmo legacy en get_available_slots(). */
        $demos = \App\Models\Demo::orderBy('id')->get();

        /* Instante actual en Argentina. */
        $now         = AppTime::now();
        $now_minutes = $now->hour * 60 + $now->minute;
        $today_key   = $now->copy()->startOfDay()->format('Y-m-d');
        /* El cursor arranca HOY en la dinámica nueva (grupo 306, prompt 02): el closer ya no
         * participa de la decisión de cuándo se hace la demo, así que no hace falta un día de
         * anticipación — la demo se ofrece lo antes posible, incluso ahora mismo. En la dinámica
         * actual el cursor sigue arrancando en mañana, sin cambios. */
        $cursor      = $usa_experiencia_nueva
            ? $now->copy()->startOfDay()
            : $now->copy()->startOfDay()->addDay();

        /* Lista inicial de días hábiles: solo fechas con horario configurado para ese día de semana. */
        $working_days = [];

        /*
         * Cuando se pide una fecha específica lejana, calcular el rango desde mañana hasta
         * esa fecha inclusive (solo días con horario configurado). Esto le da a Claude el
         * contexto de todo el rango intermedio para poder ofrecer alternativas si el día
         * exacto no tiene slots. Si la fecha es inválida o pasada, se cae al comportamiento
         * por defecto de $days_ahead.
         */
        $use_specific_date = false;
        if ($specific_date !== null) {
            /* Validar formato Y-m-d y que la fecha sea futura (>= mañana). */
            $target_date = null;
            try {
                $target_date = \Carbon\Carbon::createFromFormat('Y-m-d', $specific_date, 'America/Argentina/Buenos_Aires')
                    ->startOfDay();
            } catch (\Throwable $e) {
                $target_date = null;
            }

            /* Fecha mínima aceptable: HOY en la dinámica nueva (un lead puede pedir "hoy a las
             * 20" y eso ahora es válido), mañana en la dinámica actual — grupo 306, prompt 02. */
            $fecha_minima_aceptable = $usa_experiencia_nueva
                ? $now->copy()->startOfDay()
                : $now->copy()->startOfDay()->addDay();

            if ($target_date !== null && $target_date->gte($fecha_minima_aceptable)) {
                /* La ventana por defecto (N días corridos desde la fecha mínima aceptable) es el
                 * PISO: una fecha pedida dentro de ese rango no la achica. Solo una fecha
                 * posterior la extiende. Antes, una fecha_solicitada cercana recortaba la ventana
                 * y dejaba afuera días que el lead sí podía llegar a pedir — causa raíz del bug
                 * del lead #12 (13/7/2026). */
                $ventana_default_fin = $fecha_minima_aceptable->copy()->addDays($days_ahead - 1);
                $end_date            = $target_date->gt($ventana_default_fin) ? $target_date->copy() : $ventana_default_fin;

                /* Recorrer desde la fecha mínima aceptable hasta $end_date inclusive, incluyendo
                 * solo días con horario configurado. */
                $cursor_specific = $fecha_minima_aceptable->copy();
                while ($cursor_specific->lte($end_date)) {
                    $horario_dia = $this->horario_por_dia_semana($cursor_specific->dayOfWeek, $usa_experiencia_nueva, $horario_closer_por_dia, $horario_demo_por_dia);
                    if ($horario_dia !== '') {
                        $working_days[] = $cursor_specific->copy();
                    }
                    $cursor_specific->addDay();
                }

                /* Si el rango produjo al menos un día hábil, usarlo; de lo contrario caer al default. */
                if (! empty($working_days)) {
                    $use_specific_date = true;
                    /* Adelantar el cursor principal al día siguiente del fin de ventana
                     * para que la lógica de "día extra" arranque desde ahí si es necesaria. */
                    $cursor = $end_date->copy()->addDay();
                }
            }
        }

        /* Comportamiento por defecto: ventana fija de $days_ahead días CORRIDOS desde mañana.
         * A diferencia del comportamiento anterior (días hábiles a juntar), acá el recorrido
         * tiene largo fijo: un día sin horario configurado consume su lugar en la ventana y
         * se descarta, en vez de forzar al cursor a seguir avanzando más allá de los N días. */
        if (! $use_specific_date) {
            for ($i = 0; $i < $days_ahead; $i++) {
                /* 0=domingo, 6=sábado, 1-5=lunes a viernes (convención Carbon). Horario según la
                 * franja propia de la demo o la del closer, según la dinámica del lead. */
                $horario_dia = $this->horario_por_dia_semana($cursor->dayOfWeek, $usa_experiencia_nueva, $horario_closer_por_dia, $horario_demo_por_dia);

                /* Incluir el día solo si tiene rango horario configurado (no vacío).
                 * A diferencia del comportamiento anterior, un día sin horario NO extiende la
                 * ventana: consume su lugar en los N días corridos y se descarta. */
                if ($horario_dia !== '') {
                    $working_days[] = $cursor->copy();
                }
                $cursor->addDay();
            }
        }

        $date_strings = [];
        foreach ($working_days as $day) {
            $date_strings[] = $day->format('Y-m-d');
        }

        /* Log de diagnóstico: ventana efectiva de fechas consultadas, para poder auditar
         * de un vistazo (sin recorrer el JSON completo) qué rango se le mandó a Claude y si
         * el dia_solicitado resuelto por PHP amplió la ventana por defecto (bug lead #12,
         * 13/7/2026). $specific_date acá ya es la fecha Y-m-d resuelta, nunca lo que Claude
         * mandó crudo. */
        Log::channel('disponibilidad')->info(
            '[DISPONIBILIDAD] Ventana consultada: '
            . (empty($date_strings) ? '(vacía)' : reset($date_strings) . ' a ' . end($date_strings))
            . ' — ' . count($date_strings) . ' día(s) con horario configurado'
            . ' (ventana pedida: ' . $days_ahead . ' días corridos desde ' . ($usa_experiencia_nueva ? 'hoy' : 'mañana')
            . ($specific_date !== null ? ', fecha_resuelta: ' . $specific_date : '')
            . ')'
        );

        /* Minutos reales de bloqueo desde el inicio (11/9/2026): separado de $duracion, que es lo
         * que se le comunica al lead. Ver el docblock de LeadDemoSettings::KEY_BLOQUEO_REAL_MINUTOS. */
        $bloqueo_real = LeadDemoSettings::get_bloqueo_real_minutos();

        /* Rangos bloqueados por demo y rangos de closer ocupado para los días iniciales.
         * Ambas estructuras se construyen en un solo recorrido sobre la misma query de leads. */
        $load_result     = $this->load_blocked_ranges_by_demo($demos, $date_strings, $duracion, $setup_antes, $gracia_post, $exclude_lead_id, $bloqueo_real);
        $blocked_by_demo = $load_result['blocked_by_demo'];
        $closer_busy     = $load_result['closer_busy'];

        /* Snapshot legible de eventos Google del closer (solo para debug en admin-spa). */
        $google_calendar_snapshot = null;

        /*
         * Tercera capa de bloqueo: eventos del calendario Google del closer.
         * Si la API de Google falla, se degrada de forma segura (continúa sin esta capa)
         * para no romper el flujo de WhatsApp por un error externo.
         *
         * En la dinámica nueva esta capa no aplica (grupo 306): el closer no participa de la
         * decisión de cuándo se hace la demo, así que su calendario no puede descartar un slot.
         * Se salta la consulta (ahorra una llamada a la API de Google por mensaje) y se deja un
         * snapshot mínimo con nota explícita, porque el panel de debug de admin-spa lo consume y
         * un null suelto ahí se ve como error.
         */
        if ($usa_experiencia_nueva) {
            $google_calendar_snapshot = ['nota' => 'no_aplica_experiencia_nueva'];
            Log::channel('disponibilidad')->info(
                '[DISPONIBILIDAD] Dinámica nueva: NO se consultó Google Calendar del closer '
                . '(el closer no gobierna la franja de la demo, ver contexto/demo_experiencia.md §3.19).'
            );
        } else {
            try {
                $google_busy_service = new CloserGoogleCalendarBusyService(
                    app(\App\Services\GoogleCalendarOAuthService::class)
                );
                $google_busy_result = $google_busy_service->get_busy_ranges_for_dates($date_strings);
                $google_busy        = $google_busy_result['ranges'] ?? [];
                $google_calendar_snapshot = $google_busy_result['snapshot'] ?? null;

                /* Log explícito cuando ningún closer tiene calendario conectado o aplicable. */
                $this->log_google_calendar_connection_diagnosis($google_calendar_snapshot);

                // Fusionar rangos de Google Calendar con los rangos de agenda interna.
                foreach ($date_strings as $date) {
                    if (! empty($google_busy[$date])) {
                        $closer_busy[$date] = array_merge(
                            $closer_busy[$date] ?? [],
                            $google_busy[$date]
                        );
                    }
                }
            } catch (\Exception $e) {
                // Degradación segura: loguear y continuar sin la capa de Google Calendar.
                Log::warning('LeadAiService: fallo en CloserGoogleCalendarBusyService, se continúa sin la tercera capa', [
                    'error' => $e->getMessage(),
                ]);
            }
        }

        /* Diagnóstico: rangos de closer ocupado ya combinados (capa 2 interna + capa 3 Google),
         * por fecha y en formato HH:MM legible, antes de calcular los slots libres.
         * Permite comparar de un vistazo contra el log "closer_busy interno" y ver qué
         * aportó la capa de Google Calendar. Va al canal propio 'disponibilidad'. */
        $lineas_combinado = [];
        foreach ($date_strings as $fecha) {
            $lineas_combinado[] = '  ' . $fecha . ': ' . self::format_busy_ranges_for_date($closer_busy[$fecha] ?? []);
        }
        Log::channel('disponibilidad')->info(
            "[DISPONIBILIDAD] closer_busy combinado (interno + Google) por fecha:\n"
            . implode("\n", $lineas_combinado)
        );

        /* Mapa fecha → Carbon y unión de slots para detectar días sin disponibilidad. */
        $dates_map = [];
        $any_full  = false;

        foreach ($working_days as $day) {
            $date_key              = $day->format('Y-m-d');
            $dates_map[$date_key]  = $day;
            $union_available       = [];

            foreach ($demos as $demo) {
                $demo_slots = $this->compute_day_slots_for_demo(
                    $day,
                    $blocked_by_demo[$demo->id][$date_key] ?? [],
                    $now,
                    $today_key,
                    $now_minutes,
                    $duracion,
                    $closer_busy[$date_key] ?? [],
                    $gracia_post,
                    $slot_config,
                    $usa_experiencia_nueva
                );
                foreach ($demo_slots as $slot) {
                    if (! in_array($slot, $union_available, true)) {
                        $union_available[] = $slot;
                    }
                }
            }

            if (empty($union_available)) {
                $any_full = true;
            }
        }

        /*
         * Si algún día quedó sin slots en la unión, agregar el siguiente día hábil
         * para que Claude siempre tenga alternativas concretas.
         */
        if ($any_full) {
            /* Avanzar el cursor hasta el próximo día con horario configurado (p. ej. domingo si aplica). */
            $horario_extra = '';
            while ($horario_extra === '') {
                $horario_extra = $this->horario_por_dia_semana($cursor->dayOfWeek, $usa_experiencia_nueva, $horario_closer_por_dia, $horario_demo_por_dia);
                if ($horario_extra === '') {
                    $cursor->addDay();
                }
            }
            $extra_key  = $cursor->format('Y-m-d');
            $dates_map[$extra_key] = $cursor->copy();

            /* Cargar bloqueos del día extra y fusionarlos con los ya existentes. */
            $extra_result = $this->load_blocked_ranges_by_demo($demos, [$extra_key], $duracion, $setup_antes, $gracia_post, $exclude_lead_id, $bloqueo_real);
            foreach ($demos as $demo) {
                $blocked_by_demo[$demo->id][$extra_key] = $extra_result['blocked_by_demo'][$demo->id][$extra_key] ?? [];
            }
            /* Fusionar rangos de closer del día extra (agenda interna). */
            $closer_busy[$extra_key] = $extra_result['closer_busy'][$extra_key] ?? [];

            /* Agregar también la tercera capa (Google Calendar) para el día extra — salvo en la
             * dinámica nueva, donde esta capa no aplica (ver el bloque de arriba). */
            if (! $usa_experiencia_nueva) {
                try {
                    $google_busy_service_extra = new CloserGoogleCalendarBusyService(
                        app(\App\Services\GoogleCalendarOAuthService::class)
                    );
                    $google_busy_extra_result = $google_busy_service_extra->get_busy_ranges_for_dates([$extra_key]);
                    $google_busy_extra        = $google_busy_extra_result['ranges'] ?? [];

                    if (! empty($google_busy_extra[$extra_key])) {
                        $closer_busy[$extra_key] = array_merge(
                            $closer_busy[$extra_key],
                            $google_busy_extra[$extra_key]
                        );
                    }

                    /* Acumular eventos del día extra en el snapshot principal. */
                    if (! empty($google_busy_extra_result['snapshot'])) {
                        $google_calendar_snapshot = $this->merge_google_calendar_snapshots(
                            $google_calendar_snapshot,
                            $google_busy_extra_result['snapshot']
                        );
                    }
                } catch (\Exception $e) {
                    Log::warning('LeadAiService: fallo en CloserGoogleCalendarBusyService para día extra', [
                        'extra_key' => $extra_key,
                        'error'     => $e->getMessage(),
                    ]);
                }
            }

            /* Diagnóstico: closer_busy combinado para el día extra agregado.
             * Prefijo distinto ([DISPONIBILIDAD - día extra]) para no confundirlo con el
             * bloque del ciclo principal; la función produce dos bloques cuando hay día extra. */
            Log::channel('disponibilidad')->info(
                "[DISPONIBILIDAD - día extra] closer_busy combinado (interno + Google) del día extra agregado:\n"
                . '  ' . $extra_key . ': ' . self::format_busy_ranges_for_date($closer_busy[$extra_key] ?? [])
            );
        }

        return [
            'duracion'                 => $duracion,
            'gracia_post'              => $gracia_post,
            /* Minutos que la instancia queda tomada ANTES del inicio. Ya se lee arriba para el
             * bloqueo; se expone para que el cálculo de la ventana extendida (misión 47) use ese
             * mismo valor en vez de releer la setting por su cuenta. */
            'setup_antes'              => $setup_antes,
            'now'                      => $now,
            'now_minutes'              => $now_minutes,
            'today_key'                => $today_key,
            'demos'                    => $demos,
            'dates_map'                => $dates_map,
            'blocked_by_demo'          => $blocked_by_demo,
            'closer_busy'              => $closer_busy,
            /* Config de generación de slots para pasar a compute_day_slots_for_demo(). */
            'slot_config'              => $slot_config,
            /* Snapshot de eventos Google consultados al calcular disponibilidad. */
            'google_calendar_snapshot' => $google_calendar_snapshot,
        ];
    }

    /**
     * Registra en el canal disponibilidad si la capa de Google Calendar no aporta bloqueos.
     *
     * Facilita el diagnóstico en producción cuando no hay closers marcados,
     * ninguno tiene calendario conectado o todos fallaron al consultar la API.
     *
     * @param array<string, mixed>|null $snapshot Snapshot devuelto por CloserGoogleCalendarBusyService.
     * @return void
     */
    protected function log_google_calendar_connection_diagnosis(?array $snapshot): void
    {
        if (empty($snapshot)) {
            Log::channel('disponibilidad')->warning(
                '[DISPONIBILIDAD] Google Calendar: snapshot nulo tras consultar disponibilidad.'
                . ' La tercera capa de bloqueo no aportó datos de diagnóstico.'
            );

            return;
        }

        $closers = $snapshot['closers'] ?? [];

        if (empty($closers)) {
            Log::channel('disponibilidad')->warning(
                '[DISPONIBILIDAD] Google Calendar: ningún admin marcado como closer (is_closer=true).'
                . ' La tercera capa no bloquea slots por eventos del calendario.'
            );

            return;
        }

        $closers_con_calendario = 0;

        foreach ($closers as $closer_entry) {
            $estado = $closer_entry['estado'] ?? '';
            $nombre = $closer_entry['nombre'] ?? ('admin #' . ($closer_entry['admin_id'] ?? '?'));

            if ($estado === 'consultado' || $estado === 'cacheado') {
                $closers_con_calendario++;
                continue;
            }

            if ($estado === 'sin_calendario') {
                Log::channel('disponibilidad')->warning(
                    '[DISPONIBILIDAD] Google Calendar: closer "' . $nombre . '" (admin #'
                    . ($closer_entry['admin_id'] ?? '?') . ') sin calendario conectado o conexión inactiva.'
                    . ' Esta capa no aplica bloqueos para ese closer.'
                );
                continue;
            }

            Log::channel('disponibilidad')->warning(
                '[DISPONIBILIDAD] Google Calendar: closer "' . $nombre . '" (admin #'
                . ($closer_entry['admin_id'] ?? '?') . ') excluido de la capa por estado "' . $estado . '".'
            );
        }

        if ($closers_con_calendario === 0) {
            Log::channel('disponibilidad')->warning(
                '[DISPONIBILIDAD] Google Calendar: ningún closer con calendario consultable.'
                . ' Los slots no se filtran por eventos externos del calendario.'
            );
        }
    }

    /**
     * Fusiona dos snapshots de calendario Google acumulando eventos por closer.
     *
     * Se usa cuando la consulta principal y la de día extra consultan fechas distintas.
     *
     * @param array<string, mixed>|null $base_snapshot   Snapshot de la consulta principal.
     * @param array<string, mixed>|null $extra_snapshot  Snapshot de la consulta del día extra.
     * @return array<string, mixed>|null Snapshot combinado o el único disponible.
     */
    protected function merge_google_calendar_snapshots(?array $base_snapshot, ?array $extra_snapshot): ?array
    {
        if (empty($base_snapshot)) {
            return $extra_snapshot;
        }
        if (empty($extra_snapshot)) {
            return $base_snapshot;
        }

        $merged_closers = [];
        foreach ($base_snapshot['closers'] ?? [] as $closer_entry) {
            $merged_closers[(int) $closer_entry['admin_id']] = $closer_entry;
        }

        foreach ($extra_snapshot['closers'] ?? [] as $closer_entry) {
            $admin_id = (int) $closer_entry['admin_id'];

            if (! isset($merged_closers[$admin_id])) {
                $merged_closers[$admin_id] = $closer_entry;
                continue;
            }

            $existing_eventos = $merged_closers[$admin_id]['eventos'] ?? [];
            $extra_eventos    = $closer_entry['eventos'] ?? [];

            if (! empty($extra_eventos)) {
                $merged_closers[$admin_id]['eventos'] = array_merge($existing_eventos, $extra_eventos);
            }

            /* Si el segundo snapshot trae un estado más informativo, conservarlo. */
            if (($merged_closers[$admin_id]['estado'] ?? '') === 'cacheado'
                && ($closer_entry['estado'] ?? '') !== 'cacheado') {
                $merged_closers[$admin_id]['estado'] = $closer_entry['estado'];
            }
        }

        return [
            'consultado_en' => $base_snapshot['consultado_en'] ?? ($extra_snapshot['consultado_en'] ?? AppTime::now()->toIso8601String()),
            'closers'       => array_values($merged_closers),
        ];
    }

    /**
     * Consulta leads con demo agendada y arma rangos bloqueados por demo y fecha,
     * junto con los rangos de ocupación del closer (transversales a todas las demos).
     *
     * El closer queda ocupado desde [fin_demo + gracia_post] hasta
     * [fin_demo + gracia_post + duracion_llamada_closer_minutos].
     * Ese bloqueo es independiente del entorno técnico (demo_id) y evita que
     * dos leads liberen su demo en ventanas solapadas que requieran al closer.
     *
     * @param \Illuminate\Support\Collection $demos         Colección de Demo.
     * @param string[]                       $date_strings  Fechas Y-m-d a consultar.
     * @param int                            $duracion      Duración de la demo en minutos.
     * @param int                            $setup_antes   Margen de setup antes del inicio.
     * @param int                            $gracia_post   Margen de gracia después del fin.
     * @param int                            $bloqueo_real  Minutos reales de bloqueo desde el inicio (11/9/2026).
     *
     * @return array{
     *   blocked_by_demo: array<int, array<string, array<int, array{0: int, 1: int}>>>,
     *   closer_busy: array<string, array<int, array{0: int, 1: int}>>
     * }
     */
    protected function load_blocked_ranges_by_demo($demos, array $date_strings, int $duracion, int $setup_antes, int $gracia_post, ?int $exclude_lead_id = null, int $bloqueo_real = 0): array
    {
        /* Inicializar estructura vacía por demo y fecha. */
        $blocked_by_demo = [];
        foreach ($demos as $demo) {
            $blocked_by_demo[$demo->id] = [];
            foreach ($date_strings as $date) {
                $blocked_by_demo[$demo->id][$date] = [];
            }
        }

        /* Inicializar estructura de closer ocupado por fecha (transversal a demos). */
        $closer_busy = [];
        foreach ($date_strings as $date) {
            $closer_busy[$date] = [];
        }

        if (empty($date_strings)) {
            return ['blocked_by_demo' => $blocked_by_demo, 'closer_busy' => $closer_busy];
        }

        /* Duración de la llamada del closer; define el ancho de la ventana ocupada post-gracia. */
        $duracion_closer = LeadDemoSettings::get_duracion_llamada_closer_minutos();

        /* Leads con demo en las fechas solicitadas.
         * demo_date es una columna DATE pura (sin hora ni timezone), por lo que se compara
         * directamente con whereIn sin ninguna conversión de zona horaria. */
        $booked_query = Lead::whereIn('demo_date', $date_strings)
            ->whereNotNull('demo_start_time')
            ->whereNotNull('demo_id');

        /* FIX (auto-colisión de horarios — detectado en testing 6/7/2026, lead #10):
         * la disponibilidad se calculaba contra TODAS las demos agendadas, incluida la del
         * propio lead que se está atendiendo. Cuando un lead ya tenía una demo (reconfirmar el
         * mismo slot, reagendar, o cualquier re-disparo del agendamiento en la misma
         * conversación), su propia reserva bloqueaba su propio horario y el slot se rechazaba
         * como "no disponible" — un choque del lead consigo mismo, que disparaba la tercera
         * llamada correctiva y reescribía el mensaje ya aprobado por el operador. Al excluir su
         * propia demo, un lead nunca colisiona contra sí mismo; sigue chocando con las de otros
         * leads. Un lead tiene a lo sumo una demo (su propia fila), que se sobreescribe al
         * agendar de nuevo, así que nunca hay doble reserva para el mismo lead. */
        if ($exclude_lead_id !== null) {
            $booked_query->where('id', '!=', $exclude_lead_id);
        }

        $booked_leads = $booked_query
            ->get(['id', 'demo_id', 'demo_date', 'demo_start_time', 'demo_end_time', 'demo_flexible']);

        /* Diagnóstico: detalle de cada demo agendada encontrada para las fechas consultadas,
         * como texto plano legible (una línea por demo) en el canal propio 'disponibilidad'.
         * Permite confirmar qué leads (capa 1 y 2) está considerando el cálculo de disponibilidad. */
        $lineas_demos = [];
        foreach ($booked_leads as $bl_log) {
            $fecha_demo = $bl_log->demo_date ? $bl_log->demo_date->format('Y-m-d') : 's/fecha';
            $hora_inicio = self::time_string_to_hhmm($bl_log->demo_start_time);
            $hora_fin    = self::time_string_to_hhmm($bl_log->demo_end_time);
            $lineas_demos[] = '  - Lead #' . $bl_log->id . ' | Demo #' . $bl_log->demo_id
                . ' | ' . $fecha_demo . ' | ' . $hora_inicio . ' a ' . $hora_fin;
        }

        /* Cantidad de demos para la línea de resumen (con pluralización correcta).
         * Se loguea aunque sea 0 para distinguir "no hay demos" de "no se ejecutó el log". */
        $cantidad_demos = $booked_leads->count();
        $resumen_demos  = '(' . $cantidad_demos . ' demo' . ($cantidad_demos === 1 ? '' : 's')
            . ' encontrada' . ($cantidad_demos === 1 ? '' : 's') . ')';

        $mensaje_demos = '[DISPONIBILIDAD] Demos agendadas encontradas para ' . implode(', ', $date_strings) . ':' . "\n";
        if ($cantidad_demos > 0) {
            $mensaje_demos .= implode("\n", $lineas_demos) . "\n";
        }
        $mensaje_demos .= $resumen_demos;

        Log::channel('disponibilidad')->info($mensaje_demos, ['cantidad' => $cantidad_demos]);

        foreach ($booked_leads as $bl) {
            $demo_id  = (int) $bl->demo_id;
            /* demo_date es una fecha de calendario pura; no tiene timezone, se formatea directamente. */
            $date_key = $bl->demo_date->format('Y-m-d');

            if (! preg_match('/(\d{1,2}):(\d{2})/', (string) $bl->demo_start_time, $m)) {
                continue;
            }
            $start_minutes = (int) $m[1] * 60 + (int) $m[2];

            if ($bl->demo_end_time && preg_match('/(\d{1,2}):(\d{2})/', (string) $bl->demo_end_time, $m2)) {
                $end_minutes = (int) $m2[1] * 60 + (int) $m2[2];
            } else {
                $end_minutes = $start_minutes + $duracion;
            }

            /* Bloqueo por demo: impide que dos leads usen el mismo entorno técnico en simultáneo.
             * Fin real del bloqueo (11/9/2026): el mayor entre "fin nominal + gracia" (respeta un
             * demo_end_time manual amplio, ej. demo_flexible) y "inicio + bloqueo real" (180 min por
             * defecto). Sin este segundo término la instancia quedaba libre para otro lead a los
             * ~70 minutos aunque el lead original siguiera adentro o quisiera reingresar. */
            $bloqueo_fin_minutes = max($end_minutes + $gracia_post, $start_minutes + $bloqueo_real);

            if (isset($blocked_by_demo[$demo_id][$date_key])) {
                $blocked_by_demo[$demo_id][$date_key][] = [$start_minutes - $setup_antes, $bloqueo_fin_minutes];
            }

            /*
             * Si el lead tiene demo_flexible = true, NO reservar ventana de closer. La demo se le
             * deja abierta en un rango amplio (ej. todo un día) para que la use cuando pueda; la
             * llamada del closer se coordina aparte, manualmente, cuando el lead confirma que
             * terminó — no es una ventana fija post-gracia como en el caso normal. Sin este
             * chequeo, el sistema reservaba automáticamente una ventana de closer justo después
             * del fin del rango (ej. justo después de las 18:00), un bloqueo fantasma que le
             * restaba disponibilidad real a otros leads sin que nadie fuera a usar esa ventana.
             */
            if (! $bl->demo_flexible && isset($closer_busy[$date_key])) {
                /* Inicio de la ventana del closer: cuando el lead queda listo post-gracia. */
                $closer_start = $end_minutes + $gracia_post;
                /* Fin de la ventana: inicio + duración estimada de la llamada. */
                $closer_end   = $closer_start + $duracion_closer;
                $closer_busy[$date_key][] = [$closer_start, $closer_end];
            }
        }

        /* Diagnóstico: closer_busy interno (agenda calculada a partir de las demos, antes de
         * mezclar con Google Calendar), por fecha y en formato HH:MM legible. Se compara luego
         * contra el log "closer_busy combinado" para ver exactamente qué aportó la capa de Google. */
        $lineas_busy_interno = [];
        foreach ($closer_busy as $fecha => $rangos) {
            $lineas_busy_interno[] = '  ' . $fecha . ': ' . self::format_busy_ranges_for_date($rangos);
        }

        Log::channel('disponibilidad')->info(
            "[DISPONIBILIDAD] closer_busy interno (agenda calculada) por fecha:\n"
            . implode("\n", $lineas_busy_interno)
        );

        return ['blocked_by_demo' => $blocked_by_demo, 'closer_busy' => $closer_busy];
    }

    /**
     * Calcula los slots libres de una demo en un día concreto.
     *
     * Aplica dos capas de bloqueo independientes:
     *   1. Bloqueo por demo_id: evita que dos leads usen el mismo entorno técnico en simultáneo.
     *   2. Bloqueo por closer: evita que el closer deba atender dos leads en ventanas solapadas.
     *
     * Un slot candidato es válido solo si pasa ambas validaciones.
     *
     * Nota sobre el linde exacto en la capa 2 (closer): si closer_release == cstart
     * el slot queda BLOQUEADO (comparación >=). Esto evita el bug del caso Patricia/Lead #105,
     * donde dos demos adyacentes compartían exactamente el mismo instante de liberación
     * y el segundo slot se ofrecía erróneamente como disponible.
     *
     * @param Carbon                            $day                         Día a evaluar.
     * @param array<int, array{0: int, 1: int}> $blocked_ranges              Rangos bloqueados por demo en minutos del día.
     * @param Carbon                            $now                         Instante actual en Argentina.
     * @param string                            $today_key                   Fecha de hoy (Y-m-d).
     * @param int                               $now_minutes                 Minutos transcurridos hoy.
     * @param int                               $duracion                    Duración de la demo en minutos.
     * @param array<int, array{0: int, 1: int}> $closer_busy_ranges_for_date Rangos de closer ocupado para este día.
     * @param int                               $gracia_post                 Minutos de gracia post-demo.
     * @param array<string, mixed>              $slot_config                 Config de generación de slots (horarios, frecuencia, flags).
     *
     * @return string[] Horarios disponibles en formato HH:MM.
     */
    protected function compute_day_slots_for_demo(Carbon $day, array $blocked_ranges, Carbon $now, string $today_key, int $now_minutes, int $duracion, array $closer_busy_ranges_for_date = [], int $gracia_post = 0, array $slot_config = [], bool $usa_experiencia_nueva = false): array
    {
        $date_key  = $day->format('Y-m-d');
        $is_today  = $date_key === $today_key;

        /* Slots candidatos del día: generados dinámicamente según horario del closer y frecuencia. */
        $all_slots = $this->get_all_slots_for_day($day, $slot_config);

        $available = [];
        foreach ($all_slots as $slot) {
            [$sh, $sm]  = explode(':', $slot);
            $slot_start = (int) $sh * 60 + (int) $sm;
            $slot_end   = $slot_start + $duracion;

            /* Hoy: descartar slots pasados o con menos del margen configurado.
             * Dinámica nueva (grupo 306, prompt 02): el margen es la setting configurable
             * (default 15 min, tiempo en que el lead entra a la página y completa el formulario).
             * Dinámica actual: se mantiene el margen fijo de 30 min, sin cambios. */
            $margen_hoy_minutos = ($usa_experiencia_nueva && isset($slot_config['demo_minimo_minutos_desde_ahora']))
                ? (int) $slot_config['demo_minimo_minutos_desde_ahora']
                : 30;
            if ($is_today && $slot_start < $now_minutes + $margen_hoy_minutos) {
                continue;
            }

            $slot_free = true;

            /* Capa 1: chequeo por demo_id; impide solapar entornos técnicos.
             * El rango bloqueado es [inicio_demo - setup_antes, fin_demo + gracia_post].
             * Se bloquea si el slot se solapa con ese rango. */
            foreach ($blocked_ranges as [$bstart, $bend]) {
                if ($slot_start < $bend && $slot_end > $bstart) {
                    $slot_free = false;
                    break;
                }
            }

            /*
             * Capa 2: chequeo por closer; impide que el closer atienda dos leads en simultáneo.
             * Se verifica si el instante en que el lead candidato liberaría al closer
             * (slot_end + gracia_post = inicio_llamada proyectada) cae dentro de una ventana
             * ya comprometida por otra demo.
             *
             * Bug fix (prompt 076): comparación cambiada de estricta (>) a >= para el linde exacto.
             * Si closer_release == cstart, el closer arrancaría justo al liberar la demo anterior,
             * lo que hace imposible intercalar la llamada. Se bloquea correctamente con >=.
             *
             * En la dinámica nueva esta capa no aplica (grupo 306): el closer no participa de la
             * decisión de cuándo se hace la demo, así que su agenda proyectada no puede descartar
             * un slot de demo. La capa 1 (bloqueo por demo_id) sigue intacta arriba.
             */
            if (! $usa_experiencia_nueva && $slot_free && ! empty($closer_busy_ranges_for_date)) {
                /* Instante en que este lead candidato quedaría listo para el closer. */
                $closer_release = $slot_end + $gracia_post;
                foreach ($closer_busy_ranges_for_date as [$cstart, $cend]) {
                    /* Bloqueado si closer_release cae DENTRO de la ventana comprometida (inclusive el inicio). */
                    if ($closer_release >= $cstart && $closer_release < $cend) {
                        $slot_free = false;
                        break;
                    }
                }
            }

            if ($slot_free) {
                $available[] = $slot;
            }
        }

        return $available;
    }

    /**
     * Consulta los horarios de demo ocupados y devuelve los slots disponibles por día.
     *
     * Incluye los próximos $days_ahead días hábiles (lunes a sábado) a partir de mañana.
     * Si alguno de esos días queda sin disponibilidad, agrega el siguiente día hábil.
     *
     * Horarios posibles:
     *   - Lunes a viernes: cada hora de 09:00 a 17:00 (9 bloques, el último termina a las 18:00)
     *   - Sábado: 09:00, 10:00, 11:00, 12:00 (4 bloques, el último termina a las 13:00)
     *
     * Un slot está ocupado si existe un lead con `demo_date` en esa fecha
     * y `demo_start_time` que coincide con el inicio del bloque.
     *
     * @param int $days_ahead Cantidad de días CORRIDOS (no hábiles) a incluir desde mañana
     *                        (default: self::DIAS_DISPONIBILIDAD). Antes representaba días hábiles
     *                        a juntar; desde el 13/7/2026 es el largo fijo de la ventana en días
     *                        corridos (ver prepare_slot_availability_context()).
     * @param bool $usa_experiencia_nueva Si true, la demo usa su franja propia y el closer no la
     *                        gobierna (grupo 306). Default false para no romper ningún caller.
     *
     * @return array<string, string[]> Mapa fecha (Y-m-d) → array de slots disponibles ('HH:MM').
     */
    public function get_available_slots(int $days_ahead = self::DIAS_DISPONIBILIDAD, bool $usa_experiencia_nueva = false): array
    {
        /* Obtener todas las demos registradas para el cálculo multi-demo. */
        $demos = \App\Models\Demo::orderBy('id')->get();

        /*
         * Fallback: si no hay demos registradas, usar el algoritmo legacy
         * (bloquea exactamente el slot de inicio sin márgenes). El algoritmo legacy no conoce la
         * franja propia de la demo: es un camino de respaldo para cuando no hay ninguna demo
         * registrada, escenario que no aplica a la dinámica nueva.
         */
        if ($demos->isEmpty()) {
            return $this->get_available_slots_legacy($days_ahead);
        }

        /* Contexto compartido con build_availability_json(). */
        $context = $this->prepare_slot_availability_context($days_ahead, null, null, $usa_experiencia_nueva);
        $result  = [];

        foreach ($context['dates_map'] as $date_key => $day) {
            $union_available = [];

            /* Rangos de closer ocupado para esta fecha (transversal a todas las demos). */
            $closer_busy_for_date = $context['closer_busy'][$date_key] ?? [];

            foreach ($context['demos'] as $demo) {
                $demo_slots = $this->compute_day_slots_for_demo(
                    $day,
                    $context['blocked_by_demo'][$demo->id][$date_key] ?? [],
                    $context['now'],
                    $context['today_key'],
                    $context['now_minutes'],
                    $context['duracion'],
                    $closer_busy_for_date,
                    $context['gracia_post'],
                    $context['slot_config'] ?? [],
                    $usa_experiencia_nueva
                );

                foreach ($demo_slots as $slot) {
                    if (! in_array($slot, $union_available, true)) {
                        $union_available[] = $slot;
                    }
                }
            }

            $result[$date_key] = $union_available;
        }

        return $result;
    }

    /**
     * Algoritmo legacy de disponibilidad: bloquea exactamente el slot de inicio_time
     * sin márgenes ni soporte multi-demo. Se usa como fallback cuando no hay demos.
     *
     * Un slot está ocupado si existe un lead con `demo_date` en esa fecha
     * y `demo_start_time` que coincide con el inicio del bloque.
     *
     * @param int $days_ahead Cantidad de días CORRIDOS (no hábiles) a incluir desde mañana
     *                        (default: self::DIAS_DISPONIBILIDAD). Antes representaba días hábiles
     *                        a juntar; desde el 13/7/2026 es el largo fijo de la ventana en días
     *                        corridos, en línea con get_available_slots() y build_availability_json().
     *
     * @return array<string, string[]> Mapa fecha (Y-m-d) → array de slots disponibles ('HH:MM').
     */
    public function get_available_slots_legacy(int $days_ahead = self::DIAS_DISPONIBILIDAD): array
    {
        /* Construir lista de días hábiles a partir de HOY. */
        $working_days = [];
        /* Instante actual en Argentina; se usa para filtrar slots de hoy ya pasados. */
        $now = AppTime::now();
        /* Minutos transcurridos del día actual (para comparar contra horas de slot). */
        $now_minutes = $now->hour * 60 + $now->minute;
        /* Fecha de hoy (Y-m-d) para detectar el día actual dentro del loop de slots. */
        $today_key = $now->copy()->startOfDay()->format('Y-m-d');
        /* El cursor arranca en mañana: nunca se ofrece el día actual como opción de demo.
         * El closer necesita al menos un día de anticipación para prepararse. */
        $cursor    = $now->copy()->startOfDay()->addDay();

        /* Horarios laborales del closer para decidir qué días son hábiles en el algoritmo legacy. */
        $horario_lv  = LeadDemoSettings::get_closer_horario_lunes_viernes();
        $horario_sab = LeadDemoSettings::get_closer_horario_sabado();
        $horario_dom = LeadDemoSettings::get_closer_horario_domingo();

        while (count($working_days) < $days_ahead) {
            /* 0=domingo, 6=sábado, 1-5=lunes a viernes (convención Carbon). */
            $dow = $cursor->dayOfWeek;
            /* Horario laboral del closer según el día de la semana evaluado. */
            $horario_dia = '';
            if ($dow === 0) {
                $horario_dia = $horario_dom;
            } elseif ($dow === 6) {
                $horario_dia = $horario_sab;
            } else {
                $horario_dia = $horario_lv;
            }

            /* Incluir el día solo si tiene rango horario configurado (no vacío). */
            if ($horario_dia !== '') {
                $working_days[] = $cursor->copy();
            }
            $cursor->addDay();
        }

        $date_strings = array_map(function ($day) {
            return $day->format('Y-m-d');
        }, $working_days);

        /* demo_date es DATE puro; se compara directamente sin conversión de timezone. */
        $booked_leads = Lead::whereIn('demo_date', $date_strings)
            ->whereNotNull('demo_start_time')
            ->get(['demo_date', 'demo_start_time']);

        /* Agrupar horarios ocupados por fecha. */
        $occupied_by_date = [];
        foreach ($booked_leads as $booked_lead) {
            /* demo_date no tiene timezone: formatear directamente sin setTimezone(). */
            $date_key = $booked_lead->demo_date->format('Y-m-d');
            $time_raw = trim((string) $booked_lead->demo_start_time);
            if (preg_match('/(\d{1,2}):(\d{2})/', $time_raw, $m)) {
                $occupied_by_date[$date_key][] = str_pad($m[1], 2, '0', STR_PAD_LEFT).':'.$m[2];
            }
        }

        $result   = [];
        $any_full = false;

        foreach ($working_days as $day) {
            $date_key  = $day->format('Y-m-d');
            /* Slots candidatos del día según protocolo (método centralizado). */
            $all_slots = $this->get_all_slots_for_day($day);

            /* Indica si el día que estamos evaluando es hoy. */
            $is_today = $date_key === $today_key;

            $booked    = isset($occupied_by_date[$date_key]) ? $occupied_by_date[$date_key] : [];
            $available = array_values(array_filter($all_slots, function ($slot) use ($booked, $is_today, $now_minutes) {
                /*
                 * Para el día de hoy, descartar los slots cuyo horario de inicio
                 * ya pasó o está demasiado cerca (margen mínimo de 30 minutos).
                 */
                if ($is_today) {
                    [$sh, $sm]  = explode(':', $slot);
                    $slot_start = (int) $sh * 60 + (int) $sm;
                    if ($slot_start < $now_minutes + 30) {
                        return false;
                    }
                }

                return ! in_array($slot, $booked, true);
            }));

            if (empty($available)) {
                $any_full = true;
            }
            $result[$date_key] = $available;
        }

        if ($any_full) {
            /* Avanzar el cursor hasta el próximo día con horario configurado (p. ej. domingo si aplica). */
            $horario_extra = '';
            while ($horario_extra === '') {
                $dow_extra = $cursor->dayOfWeek;
                if ($dow_extra === 0) {
                    $horario_extra = $horario_dom;
                } elseif ($dow_extra === 6) {
                    $horario_extra = $horario_sab;
                } else {
                    $horario_extra = $horario_lv;
                }
                if ($horario_extra === '') {
                    $cursor->addDay();
                }
            }
            $extra_key   = $cursor->format('Y-m-d');
            /* demo_date es DATE puro; comparar directamente sin conversión de timezone. */
            $extra_leads = Lead::where('demo_date', $extra_key)
                ->whereNotNull('demo_start_time')
                ->get(['demo_date', 'demo_start_time']);

            $extra_booked = [];
            foreach ($extra_leads as $el) {
                $time_raw = trim((string) $el->demo_start_time);
                if (preg_match('/(\d{1,2}):(\d{2})/', $time_raw, $m)) {
                    $extra_booked[] = str_pad($m[1], 2, '0', STR_PAD_LEFT).':'.$m[2];
                }
            }

            /* Slots del día extra: usar el mismo método centralizado. */
            $extra_all_slots = $this->get_all_slots_for_day($cursor);

            $result[$extra_key] = array_values(array_filter($extra_all_slots, function ($slot) use ($extra_booked) {
                return ! in_array($slot, $extra_booked, true);
            }));
        }

        return $result;
    }

    /**
     * Devuelve los slots candidatos para un día concreto, generados dinámicamente
     * a partir del horario laboral del closer y la frecuencia de slots configurada.
     *
     * Un slot HH:MM es ofrecible si la llamada del closer proyectada (que arranca en
     * slot_inicio + duracion_demo + gracia_post) cae dentro del horario laboral del closer:
     *   - inicio_llamada >= inicio_horario_closer (el closer ya entró a trabajar)
     *   - inicio_llamada <= fin_horario_closer    (la llamada empieza antes de que el closer salga)
     *   - Si checkbox llamada_debe_terminar_en_horario ON:
     *     también fin_llamada <= fin_horario_closer
     *
     * Si el horario del closer para ese día de semana está vacío, se devuelve array vacío
     * y el día queda sin slots (el algoritmo de días hábiles agrega un día extra si hace falta).
     *
     * Nota: el método legacy get_available_slots_legacy() sigue usando este mismo método
     * sin $slot_config (array vacío), por lo que usa los defaults hardcodeados del fallback.
     *
     * @param Carbon               $day         Día a evaluar.
     * @param array<string, mixed> $slot_config Config de generación (horario_lv, horario_sab,
     *                                          horario_dom, demo_horario_lv, demo_horario_sab,
     *                                          demo_horario_dom, usa_experiencia_nueva,
     *                                          frecuencia_slots, duracion, gracia_post,
     *                                          duracion_llamada_closer,
     *                                          llamada_debe_terminar_en_horario). Con
     *                                          usa_experiencia_nueva=true (grupo 306) el día se
     *                                          resuelve contra la franja propia de la demo
     *                                          (demo_horario_*), no contra el horario del closer.
     *
     * @return string[] Horarios en formato HH:MM, ordenados de menor a mayor.
     */
    private function get_all_slots_for_day(Carbon $day, array $slot_config = []): array
    {
        /*
         * Extraer config con fallbacks a valores hardcodeados históricos,
         * para que el algoritmo legacy siga funcionando cuando no hay $slot_config.
         */
        /* Horario laboral del closer por día de semana (H:i-H:i). */
        $horario_lv  = isset($slot_config['horario_lv'])  ? (string) $slot_config['horario_lv']  : '09:00-17:00';
        $horario_sab = isset($slot_config['horario_sab']) ? (string) $slot_config['horario_sab'] : '09:00-13:00';
        $horario_dom = isset($slot_config['horario_dom']) ? (string) $slot_config['horario_dom'] : '';
        /* Frecuencia entre slots candidatos en minutos (ej. 60 = en punto, 30 = :00 y :30). */
        $frecuencia  = isset($slot_config['frecuencia_slots']) ? (int) $slot_config['frecuencia_slots'] : 60;
        /* Parámetros de la demo necesarios para proyectar cuándo arranca la llamada del closer. */
        $duracion    = isset($slot_config['duracion'])    ? (int) $slot_config['duracion']    : 60;
        $gracia      = isset($slot_config['gracia_post']) ? (int) $slot_config['gracia_post'] : 0;
        /* Duración de la llamada del closer (para la restricción del checkbox). */
        $dur_closer  = isset($slot_config['duracion_llamada_closer'])          ? (int)  $slot_config['duracion_llamada_closer']          : 30;
        /* Checkbox: true = la llamada también debe terminar dentro del horario. */
        $llamada_termina = isset($slot_config['llamada_debe_terminar_en_horario']) ? (bool) $slot_config['llamada_debe_terminar_en_horario'] : false;
        /* Dinámica nueva (grupo 306): la demo tiene franja propia, el closer no la gobierna. */
        $usa_experiencia_nueva = isset($slot_config['usa_experiencia_nueva']) ? (bool) $slot_config['usa_experiencia_nueva'] : false;
        $demo_horario_lv  = isset($slot_config['demo_horario_lv'])  ? (string) $slot_config['demo_horario_lv']  : '00:00-23:59';
        $demo_horario_sab = isset($slot_config['demo_horario_sab']) ? (string) $slot_config['demo_horario_sab'] : '00:00-23:59';
        $demo_horario_dom = isset($slot_config['demo_horario_dom']) ? (string) $slot_config['demo_horario_dom'] : '00:00-23:59';

        /*
         * Grilla fina para HOY en la dinámica nueva (grupo 306, prompt 02): con la frecuencia
         * configurada (30 min por defecto) un lead que escribe a las 17:47 recibe como "lo antes
         * posible" las 18:30 — 43 minutos de espera para una demo que podría empezar a las 18:05.
         * Los días futuros siguen con la frecuencia configurada, sin cambios.
         */
        if ($usa_experiencia_nueva && $day->format('Y-m-d') === AppTime::now()->format('Y-m-d')) {
            $frecuencia = 5;
        }

        /*
         * Frecuencia mínima de 5 minutos para evitar loops infinitos o listas exageradamente largas.
         * En producción siempre vendrá un valor del conjunto {5, 10, 15, 30, 60}.
         */
        if ($frecuencia < 5) {
            $frecuencia = 5;
        }

        /* Seleccionar el horario según día de semana (0=domingo, 6=sábado). */
        $dow = $day->dayOfWeek;

        /* La grilla de demos se genera desde la franja de la DEMO, no desde el horario del closer.
         * La demo es autogestionada: el closer no participa. Atarla a su horario dejaba sin ningún
         * slot al lead que escribe a las 20:00, que es justo el lead caliente que hay que atender.
         * Ver contexto/demo_experiencia.md §3.19. */
        if ($usa_experiencia_nueva) {
            if ($dow === 0) {
                $horario_raw = $demo_horario_dom;
            } elseif ($dow === 6) {
                $horario_raw = $demo_horario_sab;
            } else {
                $horario_raw = $demo_horario_lv;
            }
        } else {
            if ($dow === 0) {
                /* Domingo */
                $horario_raw = $horario_dom;
            } elseif ($dow === 6) {
                /* Sábado */
                $horario_raw = $horario_sab;
            } else {
                /* Lunes a viernes */
                $horario_raw = $horario_lv;
            }
        }

        /* Horario vacío significa que el closer no trabaja ese día: sin slots. */
        if ($horario_raw === '') {
            return [];
        }

        /* Parsear "HH:MM-HH:MM" → inicio y fin en minutos del día. */
        $partes = explode('-', $horario_raw);
        if (count($partes) !== 2) {
            return [];
        }

        /* Extraer inicio del horario. */
        if (! preg_match('/(\d{1,2}):(\d{2})/', $partes[0], $mi)) {
            return [];
        }
        /* Extraer fin del horario. */
        if (! preg_match('/(\d{1,2}):(\d{2})/', $partes[1], $mf)) {
            return [];
        }

        /* Minutos del día para el inicio y fin del horario laboral del closer. */
        $horario_inicio = (int) $mi[1] * 60 + (int) $mi[2];
        $horario_fin    = (int) $mf[1] * 60 + (int) $mf[2];

        /*
         * Generar todos los slots desde medianoche hasta el final del día en pasos de $frecuencia,
         * y retener solo los que cumplan las condiciones de ofrecibilidad.
         * El ancla es 0 (medianoche): con frecuencia=30 los slots son :00 y :30; con 60 solo :00.
         */
        $slots = [];
        for ($slot_min = 0; $slot_min < 1440; $slot_min += $frecuencia) {
            if ($usa_experiencia_nueva) {
                /* El closer no participa de esta decisión: el slot vale si ENTRA COMPLETO en la
                 * franja propia de la demo (inicio Y fin), sin proyectar ninguna llamada.
                 *
                 * Correctivo grupo 310 (checker del grupo 306): validar solo el inicio dejaba
                 * ofrecer un slot que cruza medianoche (ej. 23:30 con duración 60), y ese slot
                 * no aparece en los rangos bloqueados de MAÑANA porque load_blocked_ranges_by_demo()
                 * los guarda por date_key en minutos del día — debilitaba la capa 1 de bloqueo por
                 * demo_id, permitiendo doble reserva de la misma instancia técnica. */
                if ($slot_min < $horario_inicio || $slot_min + $duracion > $horario_fin) {
                    continue;
                }
            } else {
                /*
                 * Proyectar el instante en que el closer tomaría la llamada para este slot:
                 *   inicio_llamada = inicio_demo + duracion_demo + gracia_post
                 */
                $inicio_llamada = $slot_min + $duracion + $gracia;
                /* Fin de la llamada del closer (relevante solo si el checkbox está activo). */
                $fin_llamada    = $inicio_llamada + $dur_closer;

                /* La llamada debe COMENZAR dentro del horario laboral del closer. */
                if ($inicio_llamada < $horario_inicio || $inicio_llamada > $horario_fin) {
                    continue;
                }

                /* Si el checkbox está activado: la llamada también debe TERMINAR dentro del horario. */
                if ($llamada_termina && $fin_llamada > $horario_fin) {
                    continue;
                }
            }

            $slots[] = self::format_minutes_to_hhmm($slot_min);
        }

        return $slots;
    }

    /**
     * Construye el cliente HTTP configurado para el proveedor de IA que corre (Claude o DeepSeek).
     *
     * Centraliza el setup de headers, timeout y opciones TLS (necesario en WAMP/Windows)
     * para reutilizarlo en la primera y segunda llamada al modelo.
     *
     * Los headers `anthropic-version` y `anthropic-beta` viajan también a DeepSeek: su endpoint
     * compatible con Anthropic los ignora sin romper (medido en empresa-api el 22/9/2026), y así hay
     * un solo juego de headers para los dos proveedores. Ver LeadAiProveedor.
     *
     * @return PendingRequest
     */
    protected function build_http_client(): PendingRequest
    {
        $api_key = LeadAiProveedor::api_key();

        $http = Http::withHeaders([
            'x-api-key'         => $api_key,
            'anthropic-version' => '2023-06-01',
            'anthropic-beta'    => 'prompt-caching-2024-07-31',
            'content-type'      => 'application/json',
        ])->timeout(self::TIMEOUT_HTTP_SEGUNDOS);

        /* Configuración TLS según entorno (cacert para WAMP en Windows). */
        $verify_ssl = LeadAiProveedor::verify_ssl();
        $ca_bundle  = LeadAiProveedor::ca_bundle();

        if (! $verify_ssl) {
            $http = $http->withoutVerifying();
        } elseif (is_string($ca_bundle) && $ca_bundle !== '' && is_file($ca_bundle)) {
            $http = $http->withOptions(['verify' => $ca_bundle]);
        }

        return $http;
    }

    /**
     * Extrae el texto concatenado de todos los bloques de contenido de la respuesta de Claude.
     *
     * @param array<string, mixed> $body Respuesta JSON decodificada de la API.
     *
     * @return string Texto completo extraído.
     */
    protected function extract_response_text(array $body): string
    {
        $text = '';

        if (isset($body['content']) && is_array($body['content'])) {
            foreach ($body['content'] as $block) {
                if (is_array($block) && isset($block['text'])) {
                    $text .= (string) $block['text'];
                }
            }
        }

        return $text;
    }

    /**
     * Crea el LeadMessage y actualiza el estado del lead a partir del JSON de Claude.
     *
     * Operación compartida entre la primera y segunda llamada a Claude. Punto de entrada
     * delgado: decide si el paquete (mensaje + acciones) puede aplicarse de una, o si por el
     * motivo "agendamiento" tiene que quedar pendiente de aprobación humana (ver
     * requires_agendamiento_verification_gate(), decisión de negocio del 2/7/2026). El chequeo
     * se hace ANTES de correr guardar_nombre/agendar_demo/etc. para que ninguna acción con
     * efectos secundarios (WhatsApp a admins, escritura de demo, evento de Google Calendar,
     * mail) corra todavía cuando el resultado va a quedar pendiente.
     *
     * @param Lead                 $lead        Lead a actualizar.
     * @param array<string, mixed> $parsed      JSON decodificado de la respuesta de Claude.
     * @param bool                 $is_followup true si el trigger fue el scheduler de inactividad.
     *
     * @throws \RuntimeException Si el mensaje o el estado sugerido vienen vacíos.
     *
     * @return LeadMessage Mensaje creado con status `sugerido` (sin envío a WhatsApp).
     */
    protected function create_message_and_update_lead(
        Lead $lead,
        array $parsed,
        bool $is_followup,
        ?array $calendar_snapshot = null,
        ?RespaldoDeepSeek $respaldo_deepseek = null
    ): LeadMessage {
        /* Misión martin-mensaje-puntos, ronda 2: por acá pasan TODAS las sugerencias que genera el agente (la primera
         * llamada, el fallback de la segunda y la segunda misma). Si el mensaje es un marcador de lugar o está vacío,
         * se retiene para una persona con el mensaje de espera, antes de cualquier política de envío o de agenda. */
        $mensaje_inutilizable = false;

        /* Autorrespuesta de un comercio (simulación del embudo, U7, caso Lubricentro): no se le contesta. Queda un evento de estado en el
         * hilo, el entrante marcado y atendido, y ninguna otra acción del paquete se aplica. Sólo en respuestas, no en seguimientos. */
        if (! $is_followup && ! empty($parsed['es_autorrespuesta'])) {
            return LeadPideBajaDetector::registrar_autorrespuesta($lead);
        }

        $parsed               = $this->retener_el_mensaje_inutilizable($parsed, $mensaje_inutilizable);

        /* Pedido de hablar con una persona (Lucas, 29/11/2026): escala al lead y el mensaje cierra con FRASE_PERSONA. Sólo en respuestas, no en seguimientos. */
        if (! $is_followup) {
            $parsed = LeadPidePersonaDetector::aplicar_al_paquete($lead, $parsed);
            /* Ruido del embudo (U7): la baja se confirma y se marca; el cliente con un reclamo de soporte sale del embudo de ventas. */
            $parsed = LeadPideBajaDetector::aplicar_baja_al_paquete($lead, $parsed);
            $parsed = LeadPideBajaDetector::aplicar_cliente_al_paquete($lead, $parsed);
        }

        if ($mensaje_inutilizable) {
            /* 🔴 El lead queda marcado para intervención humana YA (no recién al aprobar): es lo que le dice al respaldo
             * automático (LeadAiSuggestionAutoSendScheduler) que este mensaje de espera NO se auto-envía nunca, y la tarea
             * le avisa a una persona con el motivo. Update acotado y sin tocar claude_auto_reply, igual que
             * frenar_por_horario_no_disponible(): apagar el agente deja al lead mudo y no se revierte desde el panel. */
            Lead::query()->whereKey($lead->id)->update(['requiere_intervencion_humana' => true, 'intervencion_motivo' => mb_substr((string) $parsed['motivo_intervencion'], 0, 255)]);
            $lead->requiere_intervencion_humana = true;
            $lead->intervencion_motivo          = mb_substr((string) $parsed['motivo_intervencion'], 0, 255);

            $this->crear_tarea_de_intervencion_humana($lead, (string) $parsed['motivo_intervencion']);

            /* Marca para el paquete retenido: al aprobarse, apply_parsed_response() no crea otra tarea ni vuelve a escalar. */
            $parsed['tarea_de_intervencion_ya_creada'] = true;
        }

        // Antes de cambiar el estado o encolar: nunca confirmar una liberación sin su acción.
        if (app(AgendaDemoAutomaticaPolicy::class)->cancelacion_sin_accion($lead->fresh() ?: $lead, $parsed)) {
            $parsed['requiere_verificacion'] = true;
            $parsed['razonamiento'] = trim((string) ($parsed['razonamiento'] ?? ''))
                . ' ⚠️ Cancelación pedida o afirmada sin cancelar_demo: la reserva y el estado se conservan hasta revisión del operador.';
        }
        if (AgendaDemoAutomaticaPolicy::activa()) {
            if (! empty($parsed['agendar_demo'])) {
                $parsed['agendar_demo']['evidencia_temporal'] = app(AgendaDemoTemporalService::class)->pedido($lead);
            }
            if (! empty($parsed['agendar_demo']) || ! empty($parsed['guardar_email']) || ! empty($parsed['reenviar_mail_demo'])) {
                $parsed['evidencia_correo'] = app(AgendaDemoTemporalService::class)->correo_reciente($lead);
                $correo_accion = trim((string) ($parsed['guardar_email'] ?? ''));
                $parsed['destinatario_correo'] = $correo_accion !== '' ? $correo_accion : trim((string) $lead->email);
            }
            $decision = app(AgendaDemoAutomaticaPolicy::class)->evaluar($lead->fresh() ?: $lead, $parsed, null, 'generacion');
            $parsed['decision_agenda'] = $decision;

            /* 🔴 Ronda 5 (30/11/2026, simulación con la configuración de PRODUCCIÓN: la clave vale '1'): con el envío sin aprobación
             * prendido la política NUNCA retiene el mensaje. Si no permite la agenda, se descarta la ACCIÓN (agendar_demo/cancelar_demo:
             * no se reserva nada, y el texto no confirma un horario) y el paquete sigue por el camino común de abajo, que aplica sus
             * acciones en el momento (escalada, tarea, estado) y deja salir el mensaje solo. Con la política permitiendo, o con el
             * interruptor apagado (camino de vuelta), todo sigue como estaba. */
            if (! $decision['permitido'] && LeadEnvioSinAprobacion::activo()) {
                LeadEnvioSinAprobacion::avisar_a_juan_de_la_agenda($lead, $parsed);
                $parsed = LeadEnvioSinAprobacion::sin_la_accion_de_agenda($parsed, (string) $lead->status);
            } else {
                // También el camino automático difiere los efectos hasta el servicio de envío:
                // disponibilidad y permisos se releen bajo los locks existentes, sin promesas huérfanas.
                return $this->create_pending_agendamiento_message($lead, $parsed, $is_followup, $calendar_snapshot, ! $decision['permitido']);
            }
        }
        /*
         * GENERALIZACIÓN (prompt 319, 9/7/2026): hasta acá solo el tramo de agenda difería sus
         * acciones (pending_actions sin aplicar) hasta la aprobación humana. Lucas quiere que
         * CUALQUIER mensaje que vaya a quedar retenido para aprobación difiera igual, para que el
         * panel de "esto es lo que va a pasar" (y su edición) sirva en todos los casos. Un mensaje
         * se considera "retenido para verificación" si se cumple cualquiera de estas tres condiciones:
         *
         *   1. El tramo de agenda lo exige, Y el interruptor global de Cuenta está prendido (ver
         *      requires_agendamiento_verification_gate() y retencion_por_tramo_de_agenda_activa();
         *      condicional desde el 1/9/2026, antes era incondicional).
         *   2. Una guarda de integridad marcó el paquete (requiere_verificacion: true). Desde el
         *      22/10/2026 el que pide la IA por su cuenta ya no cuenta (ver parse_json_response()).
         *   3. El lead tiene requiere_verificacion_mensajes = true (toggle por-lead / auto-encendido al
         *      entrar al tramo de agenda, ver Lead::booted, prompt 406).
         *
         * Si ninguna aplica, el mensaje se envía de inmediato y aplica sus acciones en el acto,
         * como siempre (apply_parsed_response()).
         */
        /* 🔴 22/10/2026: ver el_paquete_queda_retenido(). La condición 1 solo vale para el lead que
         * todavía está fuera del tramo. */
        $retenido_para_verificacion = $this->requires_agendamiento_verification_gate($lead, $parsed)
            || $this->el_paquete_queda_retenido($lead, $parsed);

        if ($retenido_para_verificacion) {
            /* 🔴 22/10/2026: si lo que retiene es el gate (un agendar_demo de un lead que TODAVÍA está
             * fuera del tramo y con el escudo apagado), este es el momento en que el lead entra al
             * tramo: el escudo se prende ahora, igual que lo haría el latch de Lead::booted(). Si no,
             * el mensaje quedaría esperando aprobación con el escudo mostrándose apagado, y el estado
             * (demo_agendada) recién cambia al aprobar. */
            if (! (bool) $lead->requiere_verificacion_mensajes
                && $this->requires_agendamiento_verification_gate($lead, $parsed)) {
                $lead->requiere_verificacion_mensajes = true;
                $lead->save();
            }

            return $this->create_pending_agendamiento_message($lead, $parsed, $is_followup, $calendar_snapshot);
        }

        return $this->apply_parsed_response($lead, $parsed, $is_followup, $calendar_snapshot, null, false, false, $respaldo_deepseek);
    }

    /**
     * Predice, sin ejecutar ninguna acción ni tocar el lead, si esta respuesta de Claude va a
     * requerir verificación humana por el motivo "agendamiento" (ver
     * ESTADOS_REQUIEREN_SUPERVISION_AGENDAMIENTO). Espeja las mismas condiciones que fuerzan el
     * estado dentro de apply_parsed_response() — agendar_demo, cancelar_demo, confirmar_ingreso,
     * marcar_no_ingreso — pero sin correr el lock de disponibilidad, sin escribir el lead y sin
     * disparar notificaciones. confirmar_fin_demo (→ demo_realizada) queda deliberadamente
     * afuera: ese estado no está en la lista gateada (closer_activo en adelante es 100% manual).
     *
     * Desde el 1/9/2026, TODO este gate está condicionado al interruptor global de Cuenta (ver
     * retencion_por_tramo_de_agenda_activa()): con el interruptor apagado devuelve false sin
     * evaluar ninguna condición, y las acciones de agenda (agendar_demo, cancelar_demo,
     * confirmar_ingreso, marcar_no_ingreso) se aplican en el acto, con efecto real sobre el
     * calendario del closer, sin que nadie las revise antes.
     *
     * 🔴 Desde el 17/10/2026 (misión flujo-lead-landing-closer, D3 del plan, decisión de Lucas) este
     * gate YA NO mira el `estado_sugerido`. Hasta esa fecha, un lead en `calificado` cuyo mensaje lo
     * llevaba a `solicita_disponibilidad` quedaba retenido por el solo hecho de que ese estado
     * destino cae en el tramo, y eso es exactamente lo que Lucas describió como «un lead en
     * calificado con un mensaje esperando mi aprobación», que no quiere nunca más: hasta
     * `solicita_disponibilidad` la respuesta es automática, y la aprobación arranca DESDE ahí. Por
     * eso el gate retiene por lo que el lead YA ES (está en el tramo) y por lo que la acción HACE
     * (agendar, cancelar, confirmar ingreso, marcar no ingreso), nunca por a dónde apunta el estado
     * sugerido: el mensaje que lo mete al tramo sale solo, y a partir del siguiente —con el lead ya
     * adentro y el escudo por lead prendido por el latch de `Lead::saving`— todo espera el ok, como
     * hoy. (Desde el 22/10/2026 ya no es «como hoy»: con el lead adentro y el escudo apagado no se
     * retiene; ver abajo.) La derivación a humano (`requiere_intervencion_humana`) y las guardas de
     * integridad (`requiere_verificacion`) siguen reteniendo, y viven en el llamador, ver
     * el_paquete_queda_retenido().
     * El respaldo hermano de apply_parsed_response() (el `$req_verif` del final) cambió igual.
     *
     * @param Lead                 $lead
     * @param array<string, mixed> $parsed
     *
     * @return bool
     */
    protected function requires_agendamiento_verification_gate(Lead $lead, array $parsed): bool
    {
        /* 🔴 29/11/2026 (Lucas: «ningún mensaje a un lead debe requerir mi confirmación»): con el envío sin aprobación prendido,
         * ni el tramo de agenda retiene. Con el interruptor apagado (camino de vuelta) todo sigue como estaba. */
        if (LeadEnvioSinAprobacion::activo()) {
            return false;
        }

        /*
         * INTERRUPTOR GLOBAL (1/9/2026, decisión explícita de Lucas, viendo la consecuencia). Este
         * gate era, hasta hoy, independiente de cualquier flag: retenía el paquete por el solo
         * hecho del tramo de agenda (decisiones del 2/7 y 6/7/2026). Lucas pidió romper esa
         * independencia a propósito: con el interruptor de Cuenta apagado, cualquier mensaje puede
         * salir solo durante el tramo, incluidos los que agendan o cancelan una demo real, confirman
         * ingreso o marcan no-ingreso. Va primero y corta de una: apagado el interruptor, ninguna de
         * las condiciones de abajo tiene por qué evaluarse. Esto NO desarma la verificación por-lead
         * ni las guardas/derivaciones del paquete: viven en el llamador (create_message_and_update_lead(),
         * los otros dos operandos del OR) y siguen reteniendo con el interruptor apagado.
         */
        if (! $this->retencion_por_tramo_de_agenda_activa()) {
            return false;
        }

        /*
         * 🔴 22/10/2026 (decisión de Lucas, lead Christian): la verificación solo la prende SOLA el
         * latch de `Lead::booted()` en el instante en que el lead pasa de FUERA a DENTRO del tramo, y
         * desde ahí la maneja una persona con el escudo de la conversación. Estar dentro del tramo ya
         * NO retiene nada por sí mismo: hasta hoy este gate difería TODA respuesta de un lead en
         * solicita_disponibilidad..demo_pendiente_de_terminar (y sus acciones de agenda), así que el
         * escudo apagado a mano no servía de nada y el lead seguía esperando aprobación. Con el lead
         * adentro, lo único que retiene es el escudo prendido, y ese operando vive en el llamador
         * (create_message_and_update_lead()): acá no hay nada más que mirar.
         */
        if (in_array((string) $lead->status, Lead::ESTADOS_VENTANA_VERIFICACION_MENSAJES, true)) {
            return false;
        }

        /* Acá había, hasta el 17/10/2026, una cláusula que retenía si el `estado_sugerido` caía en el
         * tramo. Se sacó a propósito (ver el docblock): el mensaje que lleva al lead a
         * `solicita_disponibilidad` sale solo. No la vuelvas a poner "por seguridad".
         *
         * Lo que sigue es para el lead que TODAVÍA está fuera del tramo (nuevo, contactado,
         * calificado…) y cuya acción de agenda lo va a meter adentro en este mismo turno: ese es el
         * momento en que el latch prende el escudo, así que el paquete que lo provoca queda retenido
         * igual que el escudo que se enciende con él. Las acciones que solo existen con el lead ya
         * adentro (confirmar_ingreso, marcar_no_ingreso: piden demo_agendada) dejaron de gatearse
         * acá a propósito, por lo de arriba. */

        /* agendar_demo siempre termina en 'demo_agendada' (slot válido) o 'solicita_disponibilidad'
         * (slot inválido / lock ocupado por otra request) — ambos ya están en la lista gateada. */
        if (! empty($parsed['agendar_demo'])) {
            return true;
        }

        /* cancelar_demo ya no se gatea desde acá (22/10/2026): desde un lead fuera del tramo no lo
         * mete adentro (el destino es `calificado`), así que no hay latch que prenda el escudo y el
         * paquete quedaría retenido para siempre sin escudo. Desde adentro lo cubre el escudo. */

        return false;
    }

    /**
     * ¿Este paquete queda retenido para aprobación humana?
     *
     * 🔴 22/10/2026 (decisión de Lucas, lead Christian). Retiene en dos casos y nada más:
     *
     *   - `$lead->requiere_verificacion_mensajes`: el escudo de la conversación. Lo prende solo
     *     `Lead::booted()` al entrar al tramo, y desde ahí lo apaga o prende una persona. Apagado,
     *     queda apagado: nada lo vuelve a prender hasta que el lead salga del tramo y entre de nuevo.
     *   - `$parsed['requiere_verificacion']`, pero ya sin el que pide la IA por su cuenta: ese se
     *     separa al leer la respuesta (parse_json_response(): queda en
     *     `requiere_verificacion_pedida_por_claude` y no retiene). Lo que sobrevive en esta clave es
     *     lo que ponen las GUARDAS DE INTEGRIDAD del archivo (respaldo documental, correo dudoso,
     *     cancelación sin acción, horario descartado, disponibilidad caída, oferta mal formada…) y
     *     el mensaje que mete al lead en el tramo (ver la segunda llamada de disponibilidad): son
     *     paquetes que el SISTEMA detectó defectuosos, no una «verificación» que Lucas controle.
     *
     *   - `$parsed['requiere_intervencion_humana']` JUNTO CON el `requiere_verificacion` que pidió la
     *     IA: la IA derivó el caso a una persona (reclamo, tema legal, algo que no sabe resolver) y,
     *     como el prompt le pide en ese caso, marcó el borrador para que «el setter decida si lo
     *     usa». No es una sugerencia para enviar sola: retenerlo es el control de la derivación, no
     *     el escudo de verificación. Es exactamente lo que retenía antes del 22/10/2026. La derivación
     *     SIN ese pedido sigue como siempre (se aplica en el acto y el mensaje sale), y la inseguridad
     *     suelta sin derivación ya no retiene.
     *
     * Ya NO retiene: que la IA se muestre insegura (`requiere_verificacion` de su propia respuesta),
     * ni estar parado en un estado del tramo.
     *
     * @param Lead                 $lead
     * @param array<string, mixed> $parsed
     *
     * @return bool
     */
    protected function el_paquete_queda_retenido(Lead $lead, array $parsed): bool
    {
        /* 🔴 29/11/2026 (Lucas: «ningún mensaje a un lead debe requerir mi confirmación»): ni el escudo del lead, ni las guardas de
         * integridad, ni la derivación retienen el mensaje: sale solo. Las guardas siguen reescribiendo el texto a uno neutro y
         * la derivación sigue avisando y creando la tarea; lo que ya no hacen es dejar al lead esperando. Con el interruptor
         * apagado (camino de vuelta) todo sigue como estaba. */
        if (LeadEnvioSinAprobacion::activo()) {
            return false;
        }

        return (bool) $lead->requiere_verificacion_mensajes
            || ! empty($parsed['requiere_verificacion'])
            || (! empty($parsed['requiere_intervencion_humana']) && ! empty($parsed['requiere_verificacion_pedida_por_claude']));
    }

    /**
     * ¿Sigue vigente la retención automática de mensajes por estar el lead en el tramo de agenda?
     *
     * Interruptor global de Cuenta (1/9/2026, decisión explícita de Lucas). En true —el default y
     * el comportamiento histórico— todo el tramo solicita_disponibilidad..demo_pendiente_de_terminar
     * espera aprobación humana, igual que antes de este cambio. En false NADA se retiene por el
     * solo hecho del tramo: el mensaje sale solo y sus acciones (agendar_demo, cancelar_demo,
     * confirmar_ingreso, marcar_no_ingreso) se aplican en el acto, con efectos reales sobre el
     * calendario del closer.
     *
     * Consumido acá (requires_agendamiento_verification_gate), en la elevación de estado de la
     * segunda llamada a Claude (generate_suggestion_with_availability) y en el respaldo de
     * apply_parsed_response(). También en LeadFollowupService, para seguimientos por plantilla.
     *
     * Lo que este interruptor NO apaga, y no debe apagar nunca: el flag por-lead
     * requiere_verificacion_mensajes (toggle del escudo en la conversación) ni las guardas de error
     * del archivo (respuesta sin respaldo documental, agenda fuera de secuencia, slot descartado,
     * discrepancia de fecha).
     *
     * 🔴 22/10/2026 (decisión de Lucas, lead Christian): este interruptor gobierna ÚNICAMENTE el
     * momento en que el escudo del lead se prende solo (Lead::booted(), al entrar al tramo) y la
     * retención del mensaje que provoca esa entrada. Ya no retiene a un lead que está adentro del
     * tramo con el escudo apagado, y el `requiere_verificacion` que pide la IA por su cuenta ya no
     * retiene nunca (ver el_paquete_queda_retenido()).
     *
     * No se memoiza a propósito: son a lo sumo tres SELECT por generación de mensaje, contra una
     * llamada a la API de Claude, y cachearlo en la instancia rompería los tests que apagan y
     * prenden el interruptor sobre el mismo service.
     *
     * @return bool
     */
    private function retencion_por_tramo_de_agenda_activa(): bool
    {
        return LeadWhatsappOnboardingSettings::get_auto_activar_verificacion_al_solicitar_disponibilidad();
    }

    /**
     * Valida los campos obligatorios de la respuesta de Claude. Compartido entre
     * create_pending_agendamiento_message() y apply_parsed_response() para no duplicar la regla.
     *
     * @param array<string, mixed> $parsed
     *
     * @throws \RuntimeException Si el mensaje o el estado sugerido vienen vacíos.
     *
     * @return void
     */
    private function validate_parsed_response(array $parsed): void
    {
        $mensaje    = isset($parsed['mensaje_sugerido']) ? trim((string) $parsed['mensaje_sugerido']) : '';
        $estado_raw = isset($parsed['estado_sugerido']) ? trim((string) $parsed['estado_sugerido']) : '';

        /*
         * Permitir mensaje vacío únicamente cuando Claude solicita disponibilidad (flujo normal de agenda).
         * En ese caso el mensaje vacío es intencional: el sistema hará una segunda llamada con los slots.
         * Fuera de ese caso, mensaje o estado vacío sigue siendo un error real.
         */
        $solicita_disponibilidad_flag = ! empty($parsed['solicita_disponibilidad']);
        if ($estado_raw === '' || ($mensaje === '' && ! $solicita_disponibilidad_flag)) {
            throw new \RuntimeException('Respuesta de Claude incompleta (mensaje o estado vacío).');
        }
    }

    /**
     * Crea el LeadMessage pendiente de aprobación cuando create_message_and_update_lead() detecta
     * que el paquete (mensaje + acciones) tiene que esperar aprobación humana — ya sea por el tramo
     * de agenda, por una guarda de integridad o una derivación a humano, o por demora general de auto-envío
     * (ver GENERALIZACIÓN en create_message_and_update_lead(), prompt 319). No corre NINGUNA acción
     * (guardar_nombre, agendar_demo, cancelar_demo, etc.) — se guarda el $parsed crudo en
     * pending_actions y se aplica recién al aprobar, vía apply_pending_actions(), que revalida
     * disponibilidad en ese momento (no la de cuando Claude respondió acá).
     *
     * La notificación al admin usa el mismo criterio que apply_parsed_response(): si el estado
     * sugerido/actual cae dentro del tramo de agenda (ESTADOS_REQUIEREN_SUPERVISION_AGENDAMIENTO) se
     * notifica con LeadVerificacionAgendamientoNotificationService (incluye alerta de sonido); fuera
     * del tramo se reutiliza LeadVerificacionWhatsappService, el mismo canal que ya usa
     * apply_parsed_response() para requiere_verificacion fuera de agenda. No se inventa un canal nuevo.
     *
     * @param Lead                 $lead
     * @param array<string, mixed> $parsed
     * @param bool                 $is_followup
     * @param array|null           $calendar_snapshot
     *
     * @return LeadMessage
     */
    protected function create_pending_agendamiento_message(Lead $lead, array $parsed, bool $is_followup, ?array $calendar_snapshot, bool $espera_humana = true): LeadMessage
    {
        $this->validate_parsed_response($parsed);

        $mensaje_sugerido = isset($parsed['mensaje_sugerido']) ? trim((string) $parsed['mensaje_sugerido']) : '';
        $razonamiento     = isset($parsed['razonamiento']) ? (string) $parsed['razonamiento'] : null;
        $estado_raw       = isset($parsed['estado_sugerido']) ? trim((string) $parsed['estado_sugerido']) : '';
        $previous_status  = (string) $lead->status;

        $pipeline_status       = LeadPipelineStatus::ensure_exists($estado_raw);
        $estado                = $pipeline_status->slug;
        $suggested_lead_status = $estado !== $previous_status ? $estado : null;

        /*
         * FIX (prompt 275): guardia "no retroceder de tramo". Una vez que el lead entró al tramo de
         * agenda/demo (solicita_disponibilidad en adelante, hasta antes del cierre manual del closer),
         * el agente devuelve estado base "calificado" durante toda la coordinación. Eso NO debe hacer
         * retroceder al lead ni mostrar chip de cambio de estado. Si el estado sugerido tiene menor
         * rango que el estado actual dentro de ese tramo (y no es un reagendado explícito), se conserva
         * el estado actual. Reagendado (cancelar_demo presente) sí puede volver a calificado a propósito.
         */
        $es_reagendado = ! empty($parsed['cancelar_demo']);
        if (! $es_reagendado) {
            $previous_ps       = LeadPipelineStatus::ensure_exists($previous_status);
            $tramo_agenda_rank = (int) LeadPipelineStatus::ensure_exists('solicita_disponibilidad')->sort_order;
            $closer_rank       = (int) LeadPipelineStatus::ensure_exists('closer_activo')->sort_order;
            $prev_rank         = (int) $previous_ps->sort_order;
            $sug_rank          = (int) $pipeline_status->sort_order;

            if ($prev_rank >= $tramo_agenda_rank && $prev_rank < $closer_rank && $sug_rank < $prev_rank) {
                $estado                = $previous_status;
                $suggested_lead_status = null;
            }
        }

        /* Guarda de `calificado` (17/10/2026): el badge del mensaje retenido no puede prometer un
         * estado que apply_parsed_response() va a degradar al aprobar. Misma regla, ver el método. */
        $estado_degradado = $this->degradar_calificado_sin_empleados($lead, $estado, $parsed);
        if ($estado_degradado !== $estado) {
            $estado                = $estado_degradado;
            $suggested_lead_status = $estado !== $previous_status ? $estado : null;
        }

        $msg = LeadMessage::create([
            'lead_id'               => $lead->id,
            'sender'                => 'sistema',
            'content'               => $mensaje_sugerido,
            'ai_reasoning'          => $razonamiento,
            /* Snapshot de eventos Google del closer al ofrecer disponibilidad (debug admin-spa). */
            'calendar_snapshot'     => $calendar_snapshot
                ? json_encode($calendar_snapshot, JSON_UNESCAPED_UNICODE)
                : null,
            'suggested_lead_status' => $suggested_lead_status,
            /* $parsed crudo de Claude, sin aplicar; apply_pending_actions() lo consume al aprobar. */
            'pending_actions'       => $parsed,
            /* Horarios que el TEXTO de este mensaje declara ofrecer (grupo 306, prompt 04). Null si
             * el modelo no declaró el campo (dinámica actual); array (posiblemente vacío []) si lo
             * declaró. Se revalida en LeadSuggestionSendService::send_suggestion() justo antes de
             * enviar, contra un cálculo fresco de disponibilidad. */
            'horarios_ofrecidos'    => array_key_exists('horarios_ofrecidos', $parsed) ? $parsed['horarios_ofrecidos'] : null,
            'status'                => 'sugerido',
            'is_followup'           => $is_followup,
            'requiere_verificacion' => $espera_humana,
            'sent_at'               => null,
        ]);

        $lead->tiene_sugerencia_pendiente = true;
        if ($is_followup) {
            $lead->requiere_seguimiento      = true;
            $lead->tiene_seguimiento_sin_ver = true;
        }

        /*
         * FIX (6/7/2026, decisión de Lucas): solicita_disponibilidad es la ÚNICA transición que se
         * aplica al lead de forma automática, en el mismo momento en que el agente detecta el
         * pedido de horarios — aunque el mensaje quede pendiente de aprobación. Así el lead entra
         * al filtro "Solicita disponibilidad" que mira el setter, sin esperar a que se apruebe el
         * mensaje. El resto del tramo (demo_agendada, ciclo de demo) NO se aplica acá: su estado
         * cambia recién al aprobar (ver apply_pending_actions / apply_parsed_response). El badge de
         * cambio de estado se conserva porque suggested_lead_status ya se calculó contra el estado
         * previo, y apply_suggested_pipeline_status() tiene guardia para no repetir el save.
         * $estado y $previous_status ya están calculados más arriba en este mismo método.
         */
        if ($estado === 'solicita_disponibilidad' && $estado !== $previous_status) {
            $lead->status = 'solicita_disponibilidad';
        }

        /* Embudo nuevo (E2 de embudo-whatsapp-precios): `implementacion_pedida` es la otra transición inmediata. El lead
         * quiere que se lo carguemos nosotros: pasa YA a ese estado, aunque el mensaje quede esperando aprobación, y se
         * crea la tarea del vendedor (una sola por lead). Sólo mueve desde los estados del embudo; no toca la demo. */
        LeadTareaVendedorService::guardar_ficha($lead, $parsed);
        LeadFlujoEntradaService::aplicar_implementacion_pedida($lead, $estado);
        /* Charla antes de la demo: el «sí» (`acepto_probar`) es la otra transición inmediata; el servidor la valida. */
        LeadFlujoEntradaService::aplicar_acepto_probar($lead, $estado);

        $lead->save();

        if (! $espera_humana) {
            // Diferir las acciones no difiere la programación: el generador debe entregar el
            // paquete al job inmediato antes de salir, igual que el camino común de abajo.
            (new LeadAiSuggestionAutoSendScheduler())->schedule_for_suggested_message($msg);
            $msg = $msg->fresh();
            LeadSuggestionCreated::dispatch($lead->id);
            LeadBroadcastService::emit_conversation_updated((int) $lead->id, (int) $msg->id);
            return $msg;
        }

        /*
         * GENERALIZACIÓN (prompt 319): antes este bloque solo cubría el tramo de agenda. Ahora
         * $msg puede quedar diferido también fuera de ese tramo (requiere_verificacion explícito
         * de Claude, o demora general de auto-envío > 0). Se elige el canal de notificación con el
         * mismo criterio que ya usa apply_parsed_response() para requiere_verificacion: dentro del
         * tramo de agenda va por LeadVerificacionAgendamientoNotificationService (con alerta de
         * sonido); fuera del tramo se reutiliza LeadVerificacionWhatsappService, sin inventar un
         * canal nuevo.
         */
        $es_tramo_agenda = in_array($estado, self::ESTADOS_REQUIEREN_SUPERVISION_AGENDAMIENTO, true);

        $admin_notifications_log = [];
        try {
            if ($es_tramo_agenda) {
                $agendamiento_service = new \App\Services\LeadVerificacionAgendamientoNotificationService(
                    new \App\Services\WhatsappSendService()
                );
                $verif_notified = $agendamiento_service->notify($lead->fresh(), $msg);
                $evento_label   = 'Requiere verificación (coordinando agenda)';

                /* Sonido en el navegador para admins con la pestaña abierta (solo tramo de agenda). */
                event(new \App\Events\LeadVerificacionAgendamientoAlert($lead->fresh(), $msg));
            } else {
                $verificacion_service = new \App\Services\LeadVerificacionWhatsappService(
                    new \App\Services\WhatsappSendService()
                );
                $verif_notified = $verificacion_service->notify($lead->fresh(), $msg);
                $evento_label   = 'Requiere verificación humana';
            }

            if (! empty($verif_notified)) {
                $admin_notifications_log[] = ['evento' => $evento_label, 'admins' => $verif_notified];
            }
        } catch (\Throwable $e) {
            Log::error('LeadAiService: error al notificar verificacion pendiente (acciones diferidas).', [
                'lead_id'    => $lead->id,
                'message_id' => $msg->id,
                'error'      => $e->getMessage(),
            ]);
        }

        if (! empty($admin_notifications_log)) {
            $msg->update(['admin_notifications' => $admin_notifications_log]);
        }

        /* Mismo timer de respaldo que el flujo normal: si nadie aprueba a tiempo, se envía solo
         * (con la demora propia y más larga de LeadWhatsappOnboardingSettings). Al dispararse,
         * AutoSendLeadAiSuggestionJob llama a LeadSuggestionSendService::send_suggestion(), que
         * ahora aplica pending_actions antes de enviar (ver Paso 3). */
        (new LeadAiSuggestionAutoSendScheduler())->schedule_for_suggested_message($msg);
        $msg = $msg->fresh();

        LeadSuggestionCreated::dispatch($lead->id);
        LeadBroadcastService::emit_conversation_updated((int) $lead->id, (int) $msg->id);

        return $msg;
    }

    /**
     * Aplica las acciones que quedaron pendientes de un mensaje con pending_actions (motivo
     * agendamiento) tras la aprobación del admin — llamado desde
     * LeadSuggestionSendService::send_suggestion() antes de enviar por WhatsApp.
     *
     * Revalida disponibilidad en este momento, no la de cuando Claude respondió: dentro de
     * apply_parsed_response(), el bloque de agendar_demo vuelve a llamar build_availability_json()
     * de forma fresca, con el mismo lock por demo_id que usa el flujo normal (ver el FIX de
     * colisión de horarios de apply_parsed_response). Actualiza el mensaje pendiente in-place en
     * vez de crear uno nuevo, para que la conversación no muestre un mensaje duplicado.
     *
     * FIX (prompt 320): además de las pending_actions originales de Claude, el admin puede haber
     * editado/desactivado acciones antes de aprobar (payload `final_actions`, ver contrato abajo).
     * Cuando viene, se mergea sobre la base de Claude (el admin manda) y se guarda el diff en
     * `actions_override_log` del mensaje, para poder auditar después dónde el agente se equivocó.
     *
     * Contrato de `$final_actions` (armado por admin-spa):
     * ```
     * final_actions: {
     *   estado_sugerido: string|null,               // null = no tocó el estado, se conserva el de Claude
     *   agendar_demo: {demo_id, demo_date, demo_start_time, ventana_extendida?, ventana_hasta?} | null, // null = admin desactivó la demo
     *                                                // ventana_extendida (bool, misión 47): el modelo
     *                                                // pide la MODALIDAD; la hora de fin la calcula
     *                                                // el servidor. demo_end_time nunca se lee de acá.
     *                                                // ventana_hasta (HH:MM, tarea 62): la franja que
     *                                                // negoció el agente; solo válida junto con
     *                                                // ventana_extendida y validada por el servidor
     *                                                // contra el tope de la 47.
     *   forzar_slot: bool,                           // true = agendar aunque el slot figure ocupado
     *   enviar_mail_demo: bool,                       // Mail 1 on/off (solo aplica si hay demo)
     *   guardar_nombre: string|null,
     *   guardar_email: string|null,
     *   cancelar_demo: bool,
     *   confirmar_fin_demo: bool,                   // decisión explícita del operador al aprobar
     *   requiere_intervencion_humana: bool,
     *   motivo_intervencion: string|null
     * }
     * ```
     *
     * @param LeadMessage $message       Mensaje `sugerido` con pending_actions poblado.
     * @param array|null  $final_actions Acciones editadas por el admin (opcional); ver contrato arriba.
     *
     * @throws \InvalidArgumentException Si el mensaje no tiene pending_actions válido (ej. ya se aplicó,
     *                                    o el horario que Claude había ofrecido ya no está disponible).
     *
     * @return LeadMessage Mismo mensaje, actualizado in-place con el resultado real de aplicar las acciones.
     */
    public function apply_pending_actions(LeadMessage $message, ?array $final_actions = null, bool $automatico = false, ?string $texto_aprobado = null): LeadMessage
    {
        if ($automatico && ($final_actions !== null || $texto_aprobado !== null)) {
            throw new \InvalidArgumentException('El envío automático no puede traer correcciones ni forzados del operador.');
        }
        $lead_fin_manual = $this->validar_confirmacion_fin_demo_manual($message, $final_actions);
        /* Base = lo que Claude había sugerido originalmente (pending_actions). */
        $parsed = $message->pending_actions;
        // Un operador puede confirmar sobre una sugerencia de texto sin paquete del modelo.
        // False o ausencia no deben convertir el camino histórico vacío en una ejecución nueva.
        if (empty($parsed) && $lead_fin_manual !== null) {
            $parsed = [
                'mensaje_sugerido' => (string) $message->content,
                'estado_sugerido' => (string) $lead_fin_manual->status,
            ];
        }
        if (empty($parsed) || ! is_array($parsed)) {
            throw new \InvalidArgumentException('Este mensaje no tiene acciones pendientes de aplicar.');
        }

        $lead = $lead_fin_manual ?? $message->lead ?? Lead::find($message->lead_id);
        if ($lead === null) {
            throw new \InvalidArgumentException('Lead no encontrado para el mensaje.');
        }

        /* Paquete efectivo a aplicar: por defecto, el de Claude sin cambios. */
        $parsed_efectivo = $parsed;
        unset($parsed_efectivo['correo_corregido_manualmente'], $parsed_efectivo['texto_validado_por_operador']);
        if (! $automatico && $texto_aprobado !== null) {
            $parsed_efectivo['texto_validado_por_operador'] = $texto_aprobado;
        }
        if ($automatico) {
            $lead = $lead->fresh() ?: $lead;
            $decision = app(AgendaDemoAutomaticaPolicy::class)->evaluar($lead, $parsed_efectivo, $message->fresh() ?: $message, 'aplicacion');
            if (! $decision['permitido']) {
                /* Ronda 5: sin aprobación la política no frena el mensaje. Lo único que no se aplica solo es la acción de agenda. */
                if (! LeadEnvioSinAprobacion::activo()) {
                    throw new \InvalidArgumentException('Agenda retenida: ' . $decision['motivo']);
                }
                unset($parsed_efectivo['agendar_demo'], $parsed_efectivo['cancelar_demo']);
            }
            unset($parsed_efectivo['forzar_slot'], $parsed_efectivo['correo_corregido_manualmente']);
            $parsed_efectivo['origen_agenda_automatico'] = true;
        }

        /*
         * FIX (prompt 409): true cuando el admin eligió, desde el panel, un estado DISTINTO al que
         * sugirió Claude. Viaja a apply_parsed_response() para que, si ese estado colapsa
         * suggested_lead_status a null (porque coincide con el estado ACTUAL del lead: caso "dejar
         * como está"), NO se restaure el estado crudo de Claude y por ende no se re-aplique al enviar.
         */
        $admin_override_estado = false;

        if ($final_actions !== null) {
            /* Campos del contrato `final_actions` que tienen equivalente directo en el esquema de
             * Claude ($parsed) y se mergean 1 a 1: el admin manda sobre lo sugerido. */

            /* estado_sugerido: null significa "el admin no tocó el estado" (se conserva el de
             * Claude), porque apply_parsed_response()/validate_parsed_response() exige un estado
             * no vacío para poder procesar el paquete. */
            if (array_key_exists('estado_sugerido', $final_actions)) {
                $estado_admin = $final_actions['estado_sugerido'];
                if ($estado_admin !== null && trim((string) $estado_admin) !== '') {
                    $parsed_efectivo['estado_sugerido'] = $estado_admin;
                    /*
                     * FIX (prompt 409): solo es override real si el admin eligió un estado DISTINTO al
                     * que sugirió Claude. Si dejó el que Claude proponía, no es override (se respeta el
                     * fallback de badge de apply_parsed_response). Si es distinto, la bandera evita que
                     * ese fallback restaure el estado crudo de Claude cuando el admin pidió a propósito
                     * conservar el estado actual (estado elegido == estado actual → suggested null).
                     */
                    $estado_claude = isset($parsed['estado_sugerido']) ? trim((string) $parsed['estado_sugerido']) : '';
                    if (trim((string) $estado_admin) !== $estado_claude) {
                        $admin_override_estado = true;
                    }
                }
            }

            /* agendar_demo: el admin puede desactivarla (null) o dejar la que Claude propuso editada
             * (array con demo_id/demo_date/demo_start_time). En ambos casos, manda directo.
             *
             * 🔴 Con UNA excepción, y no es un detalle (misión 47): el panel RECONSTRUYE este objeto
             * clave por clave en el front, así que cualquier clave que no esté en esa lista llega
             * ausente y, pisando el objeto entero, se pierde para siempre. `ventana_extendida` no es
             * un campo que el admin edite: es la MODALIDAD que pidió el agente, y perderla convierte
             * una ventana de seis horas en una demo normal de una hora, con el mensaje que le
             * prometía la ventana ya enviado al lead. Si el panel no la manda, se conserva la del
             * paquete original. Si la manda, gana el panel — ahí sí es una decisión explícita. */
            if (array_key_exists('agendar_demo', $final_actions)) {
                $agendar_admin = $final_actions['agendar_demo'];

                /* Demo directa (misión demo-agendado-directo): el panel manda `{ahora: true}` a
                 * secas, y las dos claves de previsión que escribió el servidor al generar
                 * (`demo_id_previsto`, `url_tienda_prevista`) se conservan del paquete original.
                 * Misma lección que `ventana_extendida`: el front reconstruye el objeto clave por
                 * clave y lo que no conoce se pierde. Sólo son informativas (log y corrección de la
                 * URL de la tienda), pero sin ellas el log de la asignación no puede decir si la
                 * instancia cambió entre generar y aprobar. */
                if (is_array($agendar_admin) && ! empty($agendar_admin['ahora']) && is_array($parsed['agendar_demo'] ?? null)) {
                    foreach (['demo_id_previsto', 'url_tienda_prevista', 'evidencia_temporal', 'conflicto_temporal'] as $clave_prevision) {
                        if (! array_key_exists($clave_prevision, $agendar_admin) && array_key_exists($clave_prevision, $parsed['agendar_demo'])) {
                            $agendar_admin[$clave_prevision] = $parsed['agendar_demo'][$clave_prevision];
                        }
                    }
                }

                /* Demo directa para un momento concreto (`{dia, hora}`, misión flujo-lead-landing-closer,
                 * 17/10/2026): CUARTA clave de la serie de `ventana_extendida`, y por el mismo motivo.
                 * El panel de verificación de hoy no conoce `dia`/`hora`/`inicio_resuelto`: si las deja
                 * caer, el paquete llegaría sin `ahora` y sin fecha de grilla, y la demo no se asignaría
                 * en silencio. Se preservan del paquete original SOLO si el admin no eligió otra cosa
                 * (ni `ahora`, ni una fecha/hora de grilla): ahí sí manda el panel. */
                if (is_array($agendar_admin)
                    && is_array($parsed['agendar_demo'] ?? null)
                    && ! empty($parsed['agendar_demo']['dia'])
                    && empty($agendar_admin['ahora'])
                    && empty($agendar_admin['demo_date'])
                    && empty($agendar_admin['demo_start_time'])) {
                    foreach (['dia', 'hora', 'inicio_resuelto', 'demo_id_previsto', 'url_tienda_prevista', 'evidencia_temporal', 'conflicto_temporal'] as $clave_turno) {
                        if (! array_key_exists($clave_turno, $agendar_admin) && array_key_exists($clave_turno, $parsed['agendar_demo'])) {
                            $agendar_admin[$clave_turno] = $parsed['agendar_demo'][$clave_turno];
                        }
                    }
                }

                if (is_array($agendar_admin)
                    && ! array_key_exists('ventana_extendida', $agendar_admin)
                    && isset($parsed['agendar_demo']['ventana_extendida'])) {
                    $agendar_admin['ventana_extendida'] = $parsed['agendar_demo']['ventana_extendida'];
                }

                /* `ventana_hasta` (tarea 62): misma lección que `ventana_extendida` — el panel
                 * reconstruye el objeto clave por clave, así que un SPA que no conozca la clave la
                 * dejaría caer y la franja negociada ("de 12 a 18") degradaría en silencio al tope
                 * automático. Si el panel no la manda, se conserva la del paquete original. */
                if (is_array($agendar_admin)
                    && ! array_key_exists('ventana_hasta', $agendar_admin)
                    && isset($parsed['agendar_demo']['ventana_hasta'])) {
                    $agendar_admin['ventana_hasta'] = $parsed['agendar_demo']['ventana_hasta'];
                }

                /* `reagendado_desde` (misión reagendado-al-proximo-slot): TERCERA clave de la serie
                 * de `ventana_extendida` y `ventana_hasta`, por el mismo motivo — el panel
                 * reconstruye agendar_demo clave por clave y lo que no conoce se pierde. Sin esto,
                 * la marca se cae al aprobar y el turno que el sistema corrió se frena solo en los
                 * 5 minutos previos al slot nuevo.
                 *
                 * 🔴 Con una salvaguarda propia: se preserva SÓLO si el horario efectivo es el
                 * mismo que el que el sistema eligió. Si el admin movió la hora (o la fecha) a
                 * mano, el reagendado del sistema ya no aplica y el permiso no puede viajar con una
                 * hora que nadie eligió: ahí manda su `forzar_slot`, como con cualquier otra
                 * edición manual. */
                /* 🔴 La comparación va sobre los valores NORMALIZADOS, no con === sobre el string
                 * crudo. El resto del archivo lee las horas con el regex tolerante
                 * (\d{1,2}):(\d{2}) + cero a la izquierda, así que "17:15", "17:15:00" y "9:05" son
                 * el mismo horario en todos lados menos acá. Con la comparación estricta, un panel
                 * que mande "17:15:00" sin que el admin haya tocado nada tira la marca en silencio
                 * y el reagendado se frena solo — que es EXACTAMENTE el modo de falla que la marca
                 * existe para evitar. Normalizar no debilita la salvaguarda: una edición real
                 * (17:20) sigue difiriendo de 17:15. Mismo criterio para la fecha. */
                /* 🔴 `is_scalar` antes de los cuatro casts, misma clase ya registrada y comentada en
                 * LeadMessage::horarios_ofrecidos_cubren(). Las dos puntas son datos que escribe el
                 * modelo (`$parsed`) o el panel (`$final_actions`), sin validación de forma: un
                 * {"demo_start_time": ["17:15"]} convierte el cast en "Array to string conversion",
                 * que con error_reporting(-1) es una ErrorException y no una InvalidArgumentException.
                 * Acá no hay lock de por medio, pero es el mismo descuido: se trata como "no
                 * comparable" y la marca simplemente no se preserva. */
                if (is_array($agendar_admin)
                    && ! array_key_exists('reagendado_desde', $agendar_admin)
                    && ! empty($parsed['agendar_demo']['reagendado_desde'])
                    && isset($agendar_admin['demo_start_time'], $parsed['agendar_demo']['demo_start_time'])
                    && isset($agendar_admin['demo_date'], $parsed['agendar_demo']['demo_date'])
                    && is_scalar($agendar_admin['demo_start_time']) && is_scalar($parsed['agendar_demo']['demo_start_time'])
                    && is_scalar($agendar_admin['demo_date']) && is_scalar($parsed['agendar_demo']['demo_date'])) {
                    $hora_admin   = $this->normalizar_hhmm_tolerante((string) $agendar_admin['demo_start_time']);
                    $hora_sistema = $this->normalizar_hhmm_tolerante((string) $parsed['agendar_demo']['demo_start_time']);
                    $fecha_admin   = $this->normalizar_ymd_tolerante((string) $agendar_admin['demo_date']);
                    $fecha_sistema = $this->normalizar_ymd_tolerante((string) $parsed['agendar_demo']['demo_date']);

                    if ($hora_admin !== '' && $hora_admin === $hora_sistema
                        && $fecha_admin !== '' && $fecha_admin === $fecha_sistema) {
                        $agendar_admin['reagendado_desde'] = $parsed['agendar_demo']['reagendado_desde'];
                    }
                }

                $parsed_efectivo['agendar_demo'] = $agendar_admin;
            }

            /* guardar_nombre / guardar_email: string editable o null para suprimir la acción.
             * Nota: un valor null en el array hace que isset() lo trate como "no seteado" más abajo
             * en apply_parsed_response(), que es exactamente el comportamiento de "acción desactivada". */
            if (array_key_exists('guardar_nombre', $final_actions)) {
                $parsed_efectivo['guardar_nombre'] = $final_actions['guardar_nombre'];
            }
            if (array_key_exists('guardar_email', $final_actions)) {
                $parsed_efectivo['guardar_email'] = $final_actions['guardar_email'];
                // Corregir una dirección desde el panel es una decisión humana; repetir el campo
                // precargado del modelo al apretar Aprobar no acredita esa corrección.
                if (is_string($final_actions['guardar_email'])
                    && filter_var($final_actions['guardar_email'], FILTER_VALIDATE_EMAIL)
                    && strcasecmp(trim($final_actions['guardar_email']), trim((string) ($parsed['guardar_email'] ?? ''))) !== 0) {
                    $parsed_efectivo['correo_corregido_manualmente'] = true;
                }
            }

            /* cancelar_demo / requiere_intervencion_humana: flags booleanas, el admin las prende o apaga. */
            if (array_key_exists('cancelar_demo', $final_actions)) {
                $parsed_efectivo['cancelar_demo'] = (bool) $final_actions['cancelar_demo'];
            }
            if (array_key_exists('confirmar_fin_demo', $final_actions)) {
                $parsed_efectivo['confirmar_fin_demo'] = $final_actions['confirmar_fin_demo'];
            }
            if (array_key_exists('requiere_intervencion_humana', $final_actions)) {
                $parsed_efectivo['requiere_intervencion_humana'] = (bool) $final_actions['requiere_intervencion_humana'];
            }
            if (array_key_exists('motivo_intervencion', $final_actions)) {
                $parsed_efectivo['motivo_intervencion'] = $final_actions['motivo_intervencion'];
            }

            /* forzar_slot / enviar_mail_demo: no existen en el esquema de Claude, son flags nuevas del
             * admin que apply_parsed_response() lee directo de $parsed (ver bloques agendar_demo y
             * Mail 1). Default: no forzar, y enviar el mail (comportamiento actual) si no viene. */
            $parsed_efectivo['forzar_slot']      = ! empty($final_actions['forzar_slot']);
            $parsed_efectivo['enviar_mail_demo']  = array_key_exists('enviar_mail_demo', $final_actions)
                ? (bool) $final_actions['enviar_mail_demo']
                : true;

            /* reenviar_mail_demo (grupo 212, prompt 01): a diferencia de forzar_slot/enviar_mail_demo,
             * esta flag SÍ puede venir sugerida por Claude directamente (ver
             * build_demo_access_context() en build_user_content()). Por eso, si el admin no la tocó
             * en el panel (no vino en final_actions), se respeta el valor sugerido por Claude en vez
             * de forzar un default fijo; si el admin la tocó, manda su valor. */
            $parsed_efectivo['reenviar_mail_demo'] = array_key_exists('reenviar_mail_demo', $final_actions)
                ? (bool) $final_actions['reenviar_mail_demo']
                : ! empty($parsed['reenviar_mail_demo']);

            /* --- Diff campo por campo (base de Claude vs efectivo del admin), para auditoría --- */
            $diff              = [];
            $campos_a_comparar = [
                'estado_sugerido',
                'agendar_demo',
                'guardar_nombre',
                'guardar_email',
                'cancelar_demo',
                'confirmar_fin_demo',
                'requiere_intervencion_humana',
                'motivo_intervencion',
                'reenviar_mail_demo',
            ];
            foreach ($campos_a_comparar as $campo) {
                $valor_claude = $parsed[$campo] ?? null;
                $valor_admin  = $parsed_efectivo[$campo] ?? null;
                /* Comparación laxa a propósito: normaliza diferencias de tipo (ej. "1" vs true)
                 * que no representan un cambio real de decisión del admin. */
                if ($valor_claude != $valor_admin) {
                    $diff[] = [
                        'campo'               => $campo,
                        'sugerido_por_claude' => $valor_claude,
                        'elegido_por_admin'   => $valor_admin,
                    ];
                }
            }
            /* forzar_slot / enviar_mail_demo no tienen base en Claude (siempre false/true implícito);
             * solo se registran en el diff cuando el admin las usó activamente. */
            if (! empty($parsed_efectivo['forzar_slot'])) {
                $diff[] = ['campo' => 'forzar_slot', 'sugerido_por_claude' => false, 'elegido_por_admin' => true];
            }
            if ($parsed_efectivo['enviar_mail_demo'] === false) {
                $diff[] = ['campo' => 'enviar_mail_demo', 'sugerido_por_claude' => true, 'elegido_por_admin' => false];
            }

            /* Persistir el diff en el mensaje (null si el admin no cambió nada realmente). */
            $message->actions_override_log = ! empty($diff) ? $diff : null;
        }

        return $this->apply_parsed_response(
            $lead,
            $parsed_efectivo,
            (bool) $message->is_followup,
            null,
            $message,
            true,
            $admin_override_estado
        );
    }

    /**
     * La decisión agregada desde el panel es humana y se valida antes de cualquier efecto.
     * Se relee el estado: una burbuja abierta no habilita cerrar una demo ya cancelada.
     */
    public function validar_confirmacion_fin_demo_manual(LeadMessage $message, ?array $final_actions, bool $is_auto_send = false, ?int $sent_by_admin_id = null): ?Lead
    {
        if ($final_actions === null || ! array_key_exists('confirmar_fin_demo', $final_actions)) {
            return null;
        }
        if (! is_bool($final_actions['confirmar_fin_demo'])) {
            throw new \InvalidArgumentException('Confirmar el fin de la demo debe ser verdadero o falso.');
        }
        if ($final_actions['confirmar_fin_demo'] !== true) {
            return null;
        }
        $admin = \Illuminate\Support\Facades\Auth::user();
        if ($is_auto_send || ! ($admin instanceof \App\Models\Admin)
            || ($sent_by_admin_id !== null && (int) $admin->id !== $sent_by_admin_id)) {
            throw new \InvalidArgumentException('El fin de la demo requiere aprobación de un administrador autenticado.');
        }
        if ((string) $message->status !== 'sugerido' || (string) $message->sender !== 'sistema'
            || ($message->is_followup && ! empty($message->followup_template_id))) {
            throw new \InvalidArgumentException('Confirmá el fin desde una sugerencia de texto pendiente de aprobación.');
        }
        $lead = Lead::find($message->lead_id);
        if ($lead === null || ! in_array((string) $lead->status, ['demo_en_curso', 'demo_pendiente_de_terminar'], true)) {
            throw new \InvalidArgumentException('Solo se puede confirmar el fin de una demo en curso o pendiente de terminar.');
        }
        // Cerrar la demo no autoriza una agenda o un pase al closer oculto en el paquete.
        $pending = is_array($message->pending_actions) ? $message->pending_actions : [];
        foreach (['agendar_demo', 'cancelar_demo', 'agendar_llamada_closer', 'confirmar_interes_closer',
            'descartar_llamada_closer', 'confirmar_ingreso', 'marcar_no_ingreso', 'posponer_check_fin_demo'] as $accion) {
            // El panel precarga el fin inferido. Conservarlo no agrega una decisión nueva:
            // los paquetes históricos fin + interés/descarte siguen siendo revisables juntos.
            if (($pending['confirmar_fin_demo'] ?? false) === true
                && in_array($accion, ['confirmar_interes_closer', 'descartar_llamada_closer'], true)) {
                continue;
            }
            $valor = in_array($accion, ['agendar_demo', 'cancelar_demo'], true) && array_key_exists($accion, $final_actions)
                ? $final_actions[$accion] : ($pending[$accion] ?? null);
            if (! empty($valor)) {
                throw new \InvalidArgumentException('Confirmá el fin de la demo por separado de las acciones de agenda, ingreso o closer.');
            }
        }
        return $lead;
    }

    /**
     * Aplica de una todas las acciones estructuradas del JSON de Claude (guardar_nombre,
     * guardar_email, cancelar_demo, agendar_demo, confirmar_ingreso, confirmar_fin_demo,
     * posponer_check_fin_demo, marcar_no_ingreso, agendar_llamada_closer, descartar_llamada_closer,
     * sugerir_socio, requiere_intervencion_humana) y crea (o actualiza,
     * cuando viene de una aprobación diferida) el LeadMessage con el resultado.
     *
     * Cuando $for_approval es true (llamado desde apply_pending_actions()), NO se vuelve a forzar
     * requiere_verificacion=true por el motivo agendamiento (ya se aprobó) ni se programa un nuevo
     * timer de auto-envío (LeadSuggestionSendService::send_suggestion() ya envía a continuación,
     * en el mismo request).
     *
     * @param Lead                 $lead              Lead a actualizar.
     * @param array<string, mixed> $parsed            JSON decodificado de la respuesta de Claude.
     * @param bool                 $is_followup        true si el trigger fue el scheduler de inactividad.
     * @param array|null           $calendar_snapshot Snapshot de Google Calendar de esta consulta; si es null
     *                                                 y $existing_message trae uno propio, se conserva el existente.
     * @param LeadMessage|null     $existing_message  Mensaje pendiente a actualizar in-place, o null para crear uno nuevo.
     * @param bool                 $for_approval      true cuando se llama tras la aprobación humana de un paquete diferido.
     *
     * @throws \RuntimeException Si el mensaje o el estado sugerido vienen vacíos.
     *
     * @return LeadMessage Mensaje creado o actualizado con status `sugerido` (sin envío a WhatsApp).
     */
    protected function apply_parsed_response(
        Lead $lead,
        array $parsed,
        bool $is_followup,
        ?array $calendar_snapshot = null,
        ?LeadMessage $existing_message = null,
        bool $for_approval = false,
        bool $admin_override_estado = false,
        ?RespaldoDeepSeek $respaldo_deepseek = null
    ): LeadMessage {
        $respaldo_deepseek = $respaldo_deepseek ?? new RespaldoDeepSeek('agente_de_leads');
        $this->validate_parsed_response($parsed);

        // La advertencia no se resuelve apretando Aprobar sin corregir sus datos.
        if ($for_approval && ! empty($parsed['conflicto_correo'])) {
            $para_verificar = $parsed;
            if (isset($parsed['texto_validado_por_operador'])) {
                $para_verificar['mensaje_sugerido'] = $parsed['texto_validado_por_operador'];
            }
            $verificado = $this->normalizar_correo_de_agenda($lead, $para_verificar, false);
            if (! empty($verificado['conflicto_correo'])) {
                throw new \InvalidArgumentException($verificado['conflicto_correo'] . ' Corregí el correo y el texto antes de aprobar.');
            }
            unset($parsed['conflicto_correo']);
        }

        /* Extraer los campos obligatorios de la respuesta (ya validados por validate_parsed_response). */
        $mensaje    = isset($parsed['mensaje_sugerido']) ? trim((string) $parsed['mensaje_sugerido']) : '';
        $estado_raw = isset($parsed['estado_sugerido']) ? trim((string) $parsed['estado_sugerido']) : '';

        /* Estado del lead antes de aplicar la sugerencia (para badge en el mensaje). */
        $previous_status = (string) $lead->status;

        /* Crea el estado en catálogo si Claude devolvió uno nuevo; normaliza slug. */
        $pipeline_status = LeadPipelineStatus::ensure_exists($estado_raw);
        $estado          = $pipeline_status->slug;

        $razonamiento = isset($parsed['razonamiento']) ? (string) $parsed['razonamiento'] : null;
        /* 🔴 22/10/2026: un mensaje que llega acá sin ser una aprobación queda marcado «requiere
         * verificación» solo si el escudo del lead está prendido o una guarda de integridad lo marcó
         * (ver el_paquete_queda_retenido()). El que pide la IA por su cuenta ya no llega en esta clave
         * (parse_json_response()): antes sí, y por eso un lead con el escudo apagado igual avisaba
         * «Requiere verificación humana» y salía con la demora de respaldo. En una aprobación el
         * mensaje ya estaba retenido y se conserva la marca que traía. */
        $req_verif    = $for_approval
            ? ! empty($parsed['requiere_verificacion'])
            : $this->el_paquete_queda_retenido($lead, $parsed);

        /* Solo marcamos el mensaje si la sugerencia implica un cambio de estado del lead. */
        $suggested_lead_status = $estado !== $previous_status ? $estado : null;

        /*
         * FIX (prompt 275): guardia "no retroceder de tramo". Una vez que el lead entró al tramo de
         * agenda/demo (solicita_disponibilidad en adelante, hasta antes del cierre manual del closer),
         * el agente devuelve estado base "calificado" durante toda la coordinación. Eso NO debe hacer
         * retroceder al lead ni mostrar chip de cambio de estado. Si el estado sugerido tiene menor
         * rango que el estado actual dentro de ese tramo (y no es un reagendado explícito), se conserva
         * el estado actual. Reagendado (cancelar_demo presente) sí puede volver a calificado a propósito.
         */
        /* Nota: nombre distinto de la variable $es_reagendado que se declara más abajo (línea ~2015)
         * para el flag de reagendado real de la demo (usado en el template del mail); esta es solo
         * una lectura puntual de $parsed para la guardia de arriba, no debe pisar esa otra variable. */
        $es_reagendado_pipeline_guard = ! empty($parsed['cancelar_demo']);
        if (! $es_reagendado_pipeline_guard) {
            $previous_ps       = LeadPipelineStatus::ensure_exists($previous_status);
            $tramo_agenda_rank = (int) LeadPipelineStatus::ensure_exists('solicita_disponibilidad')->sort_order;
            $closer_rank       = (int) LeadPipelineStatus::ensure_exists('closer_activo')->sort_order;
            $prev_rank         = (int) $previous_ps->sort_order;
            $sug_rank          = (int) $pipeline_status->sort_order;

            if ($prev_rank >= $tramo_agenda_rank && $prev_rank < $closer_rank && $sug_rank < $prev_rank) {
                $estado                = $previous_status;
                $suggested_lead_status = null;
            }
        }

        /* --- Procesar acciones estructuradas devueltas por Claude --- */

        /*
         * Acción: guardar nombre del lead.
         * - Flujo automático de Claude ($for_approval = false): solo se completa si el lead NO tiene
         *   nombre (guard anti-alucinación: Claude no pisa un nombre bueno por su cuenta).
         * - FIX (prompt 410): en APROBACIÓN HUMANA ($for_approval = true) el admin revisó el panel, así
         *   que puede CORREGIR un nombre ya cargado. Solo se escribe si el valor realmente cambió.
         */
        $guardar_nombre       = isset($parsed['guardar_nombre']) ? trim((string) $parsed['guardar_nombre']) : '';
        $puede_pisar_contacto = $for_approval && empty($parsed['origen_agenda_automatico']);
        $tenia_nombre_previo  = ! empty($lead->contact_name);
        if ($guardar_nombre !== ''
            && ($puede_pisar_contacto || ! $tenia_nombre_previo)
            && $guardar_nombre !== (string) $lead->contact_name) {
            $lead->contact_name = $guardar_nombre;
            Log::info('LeadAiService: nombre del lead guardado vía acción estructurada.', [
                'lead_id'      => $lead->id,
                'nombre'       => $guardar_nombre,
                'sobreescrito' => $tenia_nombre_previo,
            ]);
        }

        /*
         * Acción: guardar email del lead. Mismo criterio que el nombre (prompt 410): en aprobación
         * humana el admin puede corregir un email ya cargado; en el flujo automático solo se completa
         * si estaba vacío. Al corregirlo se marca $email_nuevo para que el Mail 1 salga a la dirección
         * corregida (ver disparo del Mail 1 más abajo en este método).
         */
        $guardar_email       = isset($parsed['guardar_email']) ? trim((string) $parsed['guardar_email']) : '';
        $tenia_email_previo  = ! empty($lead->email);
        /* Bandera para disparar Mail 1 después del save. */
        $email_nuevo = false;
        if ($guardar_email !== ''
            && filter_var($guardar_email, FILTER_VALIDATE_EMAIL)
            && ($puede_pisar_contacto || ! $tenia_email_previo)
            && $guardar_email !== (string) $lead->email) {
            $lead->email = $guardar_email;
            $email_nuevo = true;
            Log::info('LeadAiService: email del lead guardado vía acción estructurada.', [
                'lead_id'      => $lead->id,
                'email'        => $guardar_email,
                'sobreescrito' => $tenia_email_previo,
            ]);
        }

        /*
         * Acción: guardar_calificacion (misión flujo-lead-landing-closer, 17/10/2026): el rubro, cuántas
         * personas trabajan con el lead y si hoy usa un sistema. Se escribe en memoria y lo consolida el
         * único save() de más abajo. Va ANTES de resolver el estado porque la guarda de `calificado`
         * que sigue cuenta con lo que este mismo paquete trae.
         */
        $this->aplicar_guardar_calificacion($lead, $parsed, $for_approval);

        /*
         * Guarda del servidor para `calificado` (D1 del plan, 17/10/2026): calificado = contó el negocio,
         * dijo cuántos trabajan con él (uno o más) y contestó si tiene sistema. Si el agente devuelve
         * `calificado` sin que haya quedado registrado al menos un empleado (ni antes ni en este
         * paquete), se degrada a `contactado` y queda en el log. El que trabaja solo recibe la demo igual
         * (el "sí" lo lleva a solicita_disponibilidad sin pasar por calificado), pero no cuenta como
         * calificado: ese estado es la métrica del embudo, no un permiso.
         */
        $estado_degradado = $this->degradar_calificado_sin_empleados($lead, $estado, $parsed);
        if ($estado_degradado !== $estado) {
            $estado                = $estado_degradado;
            $pipeline_status       = LeadPipelineStatus::ensure_exists($estado);
            $suggested_lead_status = $estado !== $previous_status ? $estado : null;
        }
        LeadTareaVendedorService::guardar_ficha($lead, $parsed); /* Ficha para Juan (U5): antes de crear la tarea, que la lleva. */
        LeadFlujoEntradaService::aplicar_acepto_probar($lead, $estado); /* Charla: el «sí» pasa ya a `acepto_probar` (idempotente; camino sin retención). */
        LeadFlujoEntradaService::aplicar_implementacion_pedida($lead, $estado); /* Idem para `implementacion_pedida` (camino sin retención; el sí ya lo validó el paquete). */

        /*
         * Flag para detectar si el agendar_demo que sigue es un reagendado (el lead ya tenía demo
         * y pidió cambiar el horario). Se usa para elegir el template correcto en DemoScheduledWhatsappService.
         * Se marca true dentro del bloque cancelar_demo cuando efectivamente había una demo previa.
         */
        $es_reagendado = false;

        /*
         * FIX (mail de demo sin autorización, 3/7/2026, prompt 251): el protocolo
         * (agentes/lead/recursos/demo_agenda.md, Paso 4) exige que guardar_email y
         * agendar_demo viajen juntos en la misma respuesta de Claude — el mail de acceso
         * a la demo (Mail 1) solo debe salir cuando la demo quedó realmente confirmada y
         * validada contra disponibilidad EN ESTE MISMO TURNO. Antes de este fix, el envío
         * del mail dependía únicamente de que hubiera un guardar_email nuevo (o un
         * reagendado con mail ya cargado), sin verificar que el agendar_demo del mismo
         * turno haya sido válido. Se marca true únicamente en el bloque de agendar_demo
         * exitoso (slot validado contra disponibilidad real), más abajo en este método.
         */
        $demo_confirmada_este_turno = false;

        /* Demo directa (misión demo-agendado-directo): true cuando la instancia asignada en este
         * turno es distinta de la que el lead tenía. La carta de acceso ya enviada apunta a la
         * tienda de la instancia vieja, así que se manda otra. */
        $demo_directa_cambio_de_instancia = false;
        /* ...y true cuando cambió SOLO el turno (misma instancia, otra fecha u hora de inicio). */
        $demo_directa_cambio_de_turno = false;

        /*
         * FIX (coherencia del path correctivo de slot inválido — detectado en testing 6/7/2026,
         * lead #10): cuando el servidor descarta el agendar_demo porque el slot no está disponible
         * (o no pudo tomar el lock), el mensaje se reescribe a la disculpa correctiva y el estado se
         * fuerza a solicita_disponibilidad, PERO el resumen de acciones (applied_actions_summary) y el
         * badge de cambio de estado se seguían computando desde el $parsed original de Claude (que
         * todavía trae agendar_demo + estado_sugerido: demo_agendada). Resultado: el mensaje decía
         * "ese horario se ocupó" y al mismo tiempo mostraba "Agendar demo 08:00" y "Demo agendada".
         * Este flag marca que el agendar se descartó, para sanear el resumen y no restaurar el badge
         * viejo más abajo. */
        $agendar_descartado_por_slot_invalido = false;

        /*
         * Variables para coordinar las operaciones de Google Calendar event DESPUÉS del save() principal.
         * Se usan flags para evitar llamadas parciales al servicio antes de que el lead esté persistido.
         */
        // ID del evento anterior de Google Calendar: guardado antes de limpiar el lead.
        $google_event_id_anterior = null;
        // Fecha de la demo anterior: se necesita para invalidar la caché al eliminar el evento.
        $google_event_demo_date_anterior = null;
        // Flag: se debe eliminar el evento existente en Google Calendar del closer.
        $google_event_delete_needed = false;
        // Flag: se debe crear un nuevo evento en Google Calendar del closer.
        $google_event_create_needed = false;
        // Flag: se debe liberar la reserva preventiva del closer (grupo 306, prompt 05).
        $closer_hold_release_needed = false;
        // Flag: se debe actualizar la reserva preventiva del closer a "demo en curso" (grupo 306, prompt 07).
        $closer_hold_mark_demo_en_curso_needed = false;
        // Fecha Y-m-d a invalidar en caché al liberar la reserva (null = usar demo_date del lead
        // fresco; se completa solo cuando el bloque de cancelar_demo limpia demo_date antes).
        $closer_hold_demo_date_anterior = null;
        // Flags de agendar_llamada_closer (grupo 307, prompt 03): se ejecuta en el bloque
        // POST-save de mas abajo, igual que el resto de las operaciones de Google Calendar.
        $closer_call_agendar_needed    = false;
        // true = promover el hold vigente (mismo horario); false = crear un evento nuevo en el
        // horario que el lead confirmo (y liberar el hold viejo, si habia uno, antes de crearlo).
        $closer_call_promover_hold     = false;
        $closer_call_inicio_confirmado = null;

        /* Acumula los eventos de notificación a admins disparados por este mensaje.
         * Cada elemento: ['evento' => string, 'admins' => string[]].
         * Se persiste en $msg->admin_notifications al finalizar.
         *
         * Va ACÁ y no después del bloque de agendar_demo (donde estaba hasta el 10/9/2026): ese
         * bloque ya apendeaba "Demo agendada" y la inicialización posterior la pisaba, así que la
         * notificación se mandaba pero nunca quedaba registrada en el mensaje. */
        $admin_notifications_log = [];

        /* Acción: cancelar demo agendada cuando el lead pide reagendar.
         * Solo tiene efecto si el lead tiene demo_date cargada; si no, el flag se ignora.
         * Limpia los 4 campos de demo para liberar el slot en la disponibilidad de inmediato. */
        $cancelar_demo = ! empty($parsed['cancelar_demo']);
        if ($cancelar_demo && $lead->demo_date !== null) {
            /* Marcar que el próximo agendar_demo es un reagendado. */
            $es_reagendado = true;
            /* Guardar valores anteriores para el log antes de limpiarlos. */
            $demo_date_anterior  = $lead->demo_date ? $lead->demo_date->format('Y-m-d') : 'sin fecha';
            $demo_start_anterior = $lead->demo_start_time ?? 'sin hora';

            /* Marcar que se debe eliminar el evento anterior de Google Calendar del closer.
             * Se guarda el ID y la fecha ANTES de limpiar el lead para usarlos en el POST-save. */
            if (! empty($lead->google_event_id)) {
                $google_event_delete_needed      = true;
                $google_event_id_anterior        = $lead->google_event_id;
                $google_event_demo_date_anterior = $lead->demo_date->format('Y-m-d');
                // Limpiar google_event_id y meet_url en memoria para que el save() principal los persista como null.
                $lead->google_event_id = null;
                $lead->meet_url        = null;
            }

            /* Reserva preventiva del closer (grupo 306, prompt 05, dinámica nueva): marcar para
             * liberar en el bloque POST-save de más abajo, junto con las demás operaciones de
             * Google Calendar — no acá, porque release_hold_for_lead() guarda el lead por su
             * cuenta y en este punto de la función $lead puede tener mutaciones en memoria
             * (contact_name, email) que todavía no deben persistirse (ver "Único save del lead"
             * más abajo). No hace falta guardar el id ni limpiarlo en memoria: el bloque post-save
             * relee el lead fresco de la base, que todavía tiene closer_hold_event_id cargado.
             * La fecha SÍ hay que guardarla acá: unas líneas más abajo se limpia demo_date, así
             * que el lead fresco del post-save ya no la va a tener (mismo motivo que
             * $google_event_demo_date_anterior arriba). */
            if (! empty($lead->closer_hold_event_id)) {
                $closer_hold_release_needed      = true;
                $closer_hold_demo_date_anterior  = $demo_date_anterior;
            }

            /* Limpiar los campos de demo: libera el slot y deja al lead listo para reagendar. */
            $lead->demo_id         = null;
            $lead->demo_date       = null;
            $lead->demo_start_time = null;
            $lead->demo_end_time   = null;
            /* La modalidad se apaga con el turno (misión 47). Si quedara prendida, el lead seguiría
             * excluido de los relojes del ciclo después de reagendar una demo normal.
             *
             * Solo en la dinámica nueva: en la actual esta columna es el checkbox manual de "sin
             * horario de closer" y no le corresponde a una cancelación de demo desactivarlo. */
            if ($lead->usa_experiencia_demo_nueva()) {
                $lead->demo_flexible = false;
            }

            Log::info('LeadAiService: demo cancelada por solicitud de reagendado.', [
                'lead_id'            => $lead->id,
                'demo_date_anterior' => $demo_date_anterior,
                'demo_hora_anterior' => $demo_start_anterior,
            ]);
        }

        /* Acción: agendar demo si Claude devolvió el objeto con los campos requeridos. */
        $agendar_demo = isset($parsed['agendar_demo']) && is_array($parsed['agendar_demo'])
            ? $parsed['agendar_demo']
            : null;
        if ($agendar_demo !== null) {
            /* Extraer campos del objeto agendar_demo (demo_end_time lo calcula el servidor). */
            $demo_id    = isset($agendar_demo['demo_id'])        ? (int) $agendar_demo['demo_id']                 : null;
            $demo_date  = isset($agendar_demo['demo_date'])       ? trim((string) $agendar_demo['demo_date'])      : '';
            $demo_start = isset($agendar_demo['demo_start_time']) ? trim((string) $agendar_demo['demo_start_time']) : '';

            /* Normalizar hora de inicio a HH:MM para comparar con el JSON de disponibilidad. */
            if ($demo_start !== '' && preg_match('/(\d{1,2}):(\d{2})/', $demo_start, $start_match)) {
                $demo_start = str_pad($start_match[1], 2, '0', STR_PAD_LEFT).':'.$start_match[2];
            }

            /*
             * FIX (prompt 320): flag `forzar_slot` del admin (agendar/reagendar demo a mano desde
             * la aprobación con acciones editadas). Cuando viene true, se saltea únicamente la
             * validación de "el slot figura en la lista de libres" más abajo — el lock exclusivo por
             * demo_id se sigue tomando igual, así que dos requests concurrentes sobre la misma demo
             * física siguen serializándose. Solo aplica al camino de slot no disponible; si no se
             * pudo tomar el lock (timeout), se trata igual que hoy (ver bloque siguiente).
             */
            $forzar_slot = ! empty($parsed['forzar_slot']);

            /*
             * DEMO DIRECTA (misión demo-agendado-directo, 10/9/2026): `agendar_demo: {ahora: true}`.
             * No hay slot que validar: se elige la instancia libre EN ESTE INSTANTE para una ventana
             * que arranca en diez minutos (DemoDirectaService), y se escribe. Es la respuesta a la
             * queja concreta de Lucas —"tardo tres minutos en aprobar y ya me sale el error de que
             * ese horario ya no está disponible"—: acá nada caduca entre generar y aprobar, porque
             * la hora no existe hasta que se aprueba.
             *
             * Lock GLOBAL (no por instancia): la elección de instancia y su escritura tienen que
             * ser atómicas entre dos aprobaciones simultáneas de leads distintos, y la instancia
             * no se conoce antes de elegirla.
             *
             * Sin instancia libre, en aprobación se tira SinDemoLibreException (422 reintentable,
             * ver la clase); en el camino de generación sin retención (interruptor de Cuenta
             * apagado) no se manda una promesa incumplible: el texto se reemplaza por uno fijo que
             * dice a partir de qué hora, y el lead queda para intervención humana.
             */
            /* Dos pedidos de la demo directa (17/10/2026): `{ahora: true}` (en diez minutos) y
             * `{dia, hora}` (para el momento concreto que nombró el lead; el instante ya viene resuelto
             * por normalizar_agendar_demo_directa() en `inicio_resuelto`). */
            /* El panel o un recurso anterior puede traer día/hora sin el derivado interno.
             * Antes se caía al camino viejo, devolvía 200 y no asignaba ninguna instancia. */
            if ($lead->usa_experiencia_demo_nueva() && ! empty($agendar_demo['dia']) && empty($agendar_demo['inicio_resuelto'])) {
                $agendar_demo = $this->normalizar_agendar_demo_directa($agendar_demo, $lead);
                if (! empty($agendar_demo['inicio_ilegible'])) {
                    throw new \InvalidArgumentException('No se puede leer el día y la hora de la demo. Corregilos antes de aprobar.');
                }
            }
            $directa_para_un_momento = ! empty($agendar_demo['dia']) && ! empty($agendar_demo['inicio_resuelto']);

            if ((! empty($agendar_demo['ahora']) || $directa_para_un_momento) && $lead->usa_experiencia_demo_nueva()) {
                if (! empty($agendar_demo['conflicto_temporal'])) {
                    throw new \InvalidArgumentException('La acción de agenda contradice el momento pedido por el lead. Corregí la acción y el texto antes de aprobar.');
                }
                $lock_directa    = Cache::lock('demo_asignacion_directa', 8);
                $lock_directa_ok = false;
                try {
                    $lock_directa_ok = (bool) $lock_directa->block(5);
                } catch (LockTimeoutException $e) {
                    $lock_directa_ok = false;
                }

                if ($lock_directa_ok && ! empty($parsed['origen_agenda_automatico'])) {
                    $decision_bajo_lock = app(AgendaDemoAutomaticaPolicy::class)->evaluar($lead->fresh() ?: $lead, $parsed, null, 'asignacion_bajo_lock');
                    if (! $decision_bajo_lock['permitido']) {
                        $lock_directa->release();
                        throw new SinDemoLibreException('Agenda retenida: ' . $decision_bajo_lock['motivo']);
                    }
                }

                $directa       = app(DemoDirectaService::class);
                $ahora_directa = AppTime::now(DemoDirectaService::TZ);

                /* Para el momento pedido, la ventana arranca AHÍ (sin el +10 de "ahora") y antes de
                 * buscar instancia se valida el instante: mínimo de minutos desde ahora, dentro del
                 * horario de la demo de ese día y que entre entera en el día. Se revalida acá, al
                 * aplicar, aunque generate_suggestion() ya lo haya mirado: entre generar y aprobar
                 * pueden pasar minutos, y "hoy a las 18" dicho a las 17:40 vale al generar y no a las
                 * 17:50. */
                $motivo_turno_invalido = null;
                if ($directa_para_un_momento) {
                    $inicio_pedido         = Carbon::parse((string) $agendar_demo['inicio_resuelto'], DemoDirectaService::TZ);
                    $ventana               = $directa->ventana_para($inicio_pedido);
                    $motivo_turno_invalido = $this->validar_inicio_de_demo_pedida($inicio_pedido, $ahora_directa);
                } else {
                    $inicio_pedido = null;
                    $ventana       = $directa->ventana_desde($ahora_directa);
                }

                $libre = ($lock_directa_ok && $ventana['cabe'] && $motivo_turno_invalido === null)
                    ? $directa->instancia_libre($lead, $ventana['inicio'], $ventana['fin'])
                    : null;

                if ($libre === null) {
                    if ($lock_directa_ok) {
                        $lock_directa->release();
                    }
                    $proxima_liberacion = null;
                    if ($lock_directa_ok && $ventana['cabe'] && $motivo_turno_invalido === null) {
                        $proxima_liberacion = $directa_para_un_momento
                            ? $directa->proxima_liberacion_desde($lead, $ventana['inicio'])
                            : $directa->proxima_liberacion($lead, $ahora_directa);
                    }

                    Log::warning('LeadAiService: demo directa sin instancia libre al aplicar.', [
                        'lead_id'            => $lead->id,
                        'lock_ok'            => $lock_directa_ok,
                        'cabe_hoy'           => $ventana['cabe'],
                        'pedido'             => $directa_para_un_momento ? 'dia_hora' : 'ahora',
                        'inicio_pedido'      => $inicio_pedido !== null ? $inicio_pedido->toDateTimeString() : null,
                        'turno_invalido'     => $motivo_turno_invalido,
                        'proxima_liberacion' => $proxima_liberacion !== null ? $proxima_liberacion->toDateTimeString() : null,
                        'for_approval'       => $for_approval,
                    ]);

                    if ($for_approval) {
                        if (! $lock_directa_ok) {
                            throw new AprobacionEnCursoException(
                                'Se está asignando otra demo directa en este mismo instante. '
                                . 'Esperá unos segundos y volvé a aprobar. No se le envió nada al lead.'
                            );
                        }
                        if ($motivo_turno_invalido !== null) {
                            throw new SinDemoLibreException(
                                'El momento que pidió el lead (' . $inicio_pedido->format('d/m H:i') . ') ya no se puede asignar: '
                                . $this->describir_motivo_de_turno_invalido($motivo_turno_invalido)
                                . '. Pedí una sugerencia nueva o editá el texto. No se le envió nada al lead.'
                            );
                        }
                        if (! $ventana['cabe']) {
                            throw new SinDemoLibreException(
                                'Ya no entra una demo hoy: la ventana termina a las 23:59 y no queda ni una hora. '
                                . 'Pedile una sugerencia nueva mañana. No se le envió nada al lead.'
                            );
                        }

                        throw new SinDemoLibreException(
                            ($directa_para_un_momento
                                ? 'Las instancias de demo están todas ocupadas a esa hora (' . $inicio_pedido->format('d/m H:i') . ')'
                                : 'Las instancias de demo están todas ocupadas en este momento')
                            . ($proxima_liberacion !== null ? ' (la primera se libera a las ' . $proxima_liberacion->format('H:i') . ')' : '')
                            . '. Volvé a aprobar más tarde. No se le envió nada al lead.'
                        );
                    }

                    /* Generación sin retención (interruptor de Cuenta apagado): no se manda una
                     * promesa incumplible. Texto fijo sin hora inventada, el paquete saneado (sin
                     * agendar_demo) para que el resumen de la burbuja cuente lo que pasó, y el agente
                     * SIGUE VIVO: cuando el lead avise, el contexto va a decir si hay instancia y se le
                     * vuelve a ofrecer. No se marca intervención humana porque eso apaga
                     * claude_auto_reply y dejaría el "avisame" sin nadie que lo atienda (mismo motivo
                     * de frenar_por_horario_no_disponible()). Con timeout del lock no se dice "se
                     * ocupó", que sería falso.
                     *
                     * Estado: para "ahora" queda el que tenía (como siempre). Para un momento pedido
                     * queda en `solicita_disponibilidad` (plan §4.2): el lead ya dijo que sí y está
                     * coordinando cuándo; si ya estaba más adelante en el tramo, no se lo retrocede. */
                    if (! $lock_directa_ok) {
                        $mensaje = 'No pude confirmarte la demo en este momento. Avisame en un ratito por acá y la arrancamos.';
                    } elseif ($directa_para_un_momento && $motivo_turno_invalido === 'muy_pronto') {
                        $mensaje = 'Para las ' . $inicio_pedido->format('H:i') . ' ya no llego a dejártela lista. Si querés la arrancamos ahora mismo, o decime otra hora y te la preparo.';
                    } elseif ($directa_para_un_momento && $motivo_turno_invalido !== null) {
                        $mensaje = 'A esa hora no tengo lugar para la demo. Decime otro momento que te quede cómodo y te la dejo lista.';
                    } elseif (! $ventana['cabe']) {
                        $mensaje = 'A esa hora ya no llegamos a hacerla tranquilos. Mañana, cuando te sientes frente a la compu, avisame por acá y en diez minutos te la dejo lista.';
                    } elseif ($directa_para_un_momento && $proxima_liberacion !== null) {
                        $mensaje = 'A esa hora no tengo lugar; te la puedo tener lista a partir de las ' . $proxima_liberacion->format('H:i')
                            . '. Decime desde qué hora te queda cómodo y te la preparo.';
                    } elseif ($directa_para_un_momento) {
                        $mensaje = 'A esa hora no tengo lugar para la demo. Decime otro momento que te quede cómodo y te la dejo lista.';
                    } elseif ($proxima_liberacion !== null) {
                        $mensaje = 'Justo en este momento se me ocupó la demo. A partir de las ' . $proxima_liberacion->format('H:i')
                            . ' te la puedo tener lista: avisame por acá y en diez minutos entrás.';
                    } else {
                        $mensaje = 'Justo en este momento se me ocupó la demo. En cuanto se libere te aviso por acá y la arrancamos.';
                    }
                    unset($parsed['agendar_demo']);

                    $estado_tras_el_fallo = $previous_status;
                    if ($directa_para_un_momento && ! in_array($previous_status, self::ESTADOS_REQUIEREN_SUPERVISION_AGENDAMIENTO, true)) {
                        $estado_tras_el_fallo = 'solicita_disponibilidad';
                    }
                    $parsed['estado_sugerido'] = $estado_tras_el_fallo;

                    $pipeline_status       = LeadPipelineStatus::ensure_exists($estado_tras_el_fallo);
                    $estado                = $pipeline_status->slug;
                    $suggested_lead_status = $estado !== $previous_status ? $estado : null;
                } else {
                    $demo_libre = $libre['demo'];
                    $demo_id    = (int) $demo_libre->id;
                    $demo_date  = $ventana['inicio']->format('Y-m-d');
                    $demo_start = $ventana['inicio']->format('H:i');
                    $demo_end   = $libre['fin']->format('H:i');

                    $demo_confirmada_este_turno = true;
                    /* Para la carta de acceso: si cambió la instancia, la carta anterior apunta a la tienda vieja; y si
                     * cambió el TURNO (misión mail-demo-turno-y-asistente), le dice un día y una hora que ya no
                     * son los suyos. En los dos casos hay que mandar otra. Una reasignación casi siempre cae en la
                     * misma instancia (la de menor id libre) con otra hora de inicio. */
                    $demo_directa_cambio_de_instancia = (int) $lead->demo_id !== $demo_id;
                    $demo_directa_cambio_de_turno     = ($lead->demo_date !== null ? $lead->demo_date->format('Y-m-d') : '') !== $demo_date
                        || self::time_string_to_hhmm($lead->demo_start_time) !== $demo_start;

                    /*
                     * 🔴 La asignación se PERSISTE ACÁ, adentro del lock, con un UPDATE directo por
                     * clave (no con $lead->save(): ese persistiría todos los atributos sucios del
                     * modelo, y el único save del método va mucho más abajo). Sin esto, el lock
                     * cubría la elección pero no la escritura, y dos aprobaciones concurrentes de
                     * leads distintos elegían la MISMA instancia —siempre la de menor id libre— y
                     * después la escribían las dos (hallazgo del chequeo adversarial, 10/9/2026).
                     * El mismo patrón de escritura parcial que ya usa este archivo más abajo
                     * (`Lead::query()->whereKey()->update()`), y por la misma razón. En memoria se
                     * escriben los mismos valores para que el save final sea idempotente.
                     *
                     * Se resetean los relojes del turno anterior, si lo hubo (re-asignación después
                     * de un cancelar_demo o de un vencimiento): el recordatorio y el check tienen que
                     * poder salir de nuevo, y el setup tiene que volver a correr —la instancia puede
                     * ser otra, o la misma re-sembrada para otro lead entre medio—; el formulario ya
                     * completado hace que `leads:run-demo-setup` lo dispare en el próximo tick.
                     */
                    /* La lista de campos vive en DemoDirectaService::campos_de_reserva() desde el
                     * 22/10/2026 (misión demo-autogestionada-landing): la reserva de la landing escribe
                     * la MISMA, y un lead agendado desde la web tiene que quedar igual que uno agendado
                     * acá. Mismo resultado que la lista que estaba escrita en este lugar: demo_id,
                     * demo_date, demo_start_time y demo_end_time de la ventana, demo_flexible,
                     * status demo_agendada, relojes del turno anterior reseteados, setup en pendiente y
                     * los dos checks de la demo directa prendidos (el porqué de cada uno, en el
                     * docblock de ese método). */
                    $campos_asignacion = $directa->campos_de_reserva($demo_libre, $ventana['inicio'], $libre['fin']);
                    Lead::query()->whereKey($lead->id)->update($campos_asignacion);
                    foreach ($campos_asignacion as $campo_asignacion => $valor_asignacion) {
                        $lead->{$campo_asignacion} = $valor_asignacion;
                    }

                    // Este UPDATE no dispara observers: acreditar acá cubre la reserva directa real.
                    app(LeadAtribucionService::class)->registrar_reserva($lead);

                    $lock_directa->release();

                    /* El token de ingreso, si ya hay uno vigente (re-asignación después de un
                     * cancelar_demo), acompaña a la ventana nueva. Fuera del lock: pega a la
                     * instancia por HTTP. */
                    $this->ajustar_token_de_ingreso_al_turno($lead, $demo_id, $demo_date, $demo_end, $es_reagendado);

                    $pipeline_status       = LeadPipelineStatus::ensure_exists('demo_agendada');
                    $estado                = $pipeline_status->slug;
                    $suggested_lead_status = $estado !== $previous_status ? $estado : null;

                    /* La URL de la tienda que el modelo escribió salió de la instancia PREVISTA al
                     * generar; si la asignada es otra, se corrige en el texto. Reemplazo de una URL
                     * conocida, no reescritura del mensaje (ver DemoDirectaService). */
                    $mensaje = $directa->corregir_links_de_tienda($mensaje, $demo_libre);

                    Log::info('LeadAiService: demo directa asignada.', [
                        'lead_id'          => $lead->id,
                        'demo_id'          => $demo_id,
                        'demo_id_previsto' => isset($agendar_demo['demo_id_previsto']) ? $agendar_demo['demo_id_previsto'] : null,
                        'pedido'           => $directa_para_un_momento ? 'dia_hora' : 'ahora',
                        'demo_date'        => $demo_date,
                        'demo_start'       => $demo_start,
                        'demo_end'         => $demo_end,
                        'for_approval'     => $for_approval,
                    ]);

                    if ($lead->welcome_variant_id) {
                        $ab_variant_directa = \App\Models\MessageVariant::find($lead->welcome_variant_id);
                        if ($ab_variant_directa) {
                            $ab_variant_directa->increment_scheduled();
                        }
                    }

                    /* SIN reserva preventiva del closer. La reserva se calcula a partir del FIN del
                     * turno (fin + gracia), y en la demo directa el fin es el tope de una ventana de
                     * varias horas, no el momento en que el lead termina: un hueco a las 16:20 en el
                     * calendario del closer por una demo que empezó a las 10:10 es ruido, no una
                     * reserva. La llamada se coordina cuando el lead termina (grupo 307), que sin
                     * hold crea el evento en el horario confirmado. */
                    $google_event_create_needed = false;

                    /* Aviso a los admins fuera del lock: son llamadas a Meta con timeout y reintento,
                     * y adentro vencerían el TTL del lock antes de terminar. */
                    try {
                        $demo_notify_service = new \App\Services\DemoScheduledWhatsappService(
                            new \App\Services\WhatsappSendService()
                        );
                        $demo_notified = $demo_notify_service->notify($lead, $demo_date, $demo_start, $es_reagendado);
                        if (! empty($demo_notified)) {
                            $admin_notifications_log[] = [
                                'evento' => $es_reagendado ? 'Demo reagendada' : 'Demo agendada',
                                'admins' => $demo_notified,
                            ];
                        }
                    } catch (\Throwable $e) {
                        Log::error('LeadAiService: error al notificar demo directa agendada por WhatsApp.', [
                            'lead_id' => $lead->id,
                            'error'   => $e->getMessage(),
                        ]);
                    }
                }
            } elseif ($demo_id && $demo_date !== '' && $demo_start !== '') {
                /*
                 * FIX (bug de colisión de horarios — leads 65, 70, 93, 192, 197, 234 en
                 * producción, detectado 1/7/2026): la validación de disponibilidad (leer
                 * slots libres + decidir si el pedido de Claude es válido) y la escritura
                 * del slot en el lead no eran atómicas. Dos leads pidiendo casi al mismo
                 * tiempo el mismo horario para la misma demo física podían leer el slot como
                 * libre antes de que cualquiera escribiera, generando colisiones repetidas
                 * (hasta 3 seguidas con un mismo lead). Se toma un lock exclusivo por demo_id
                 * (solo hay 3 físicas en el pool) que cubre lectura + validación + escritura,
                 * así dos requests concurrentes sobre la misma demo física se serializan en
                 * vez de pisarse. El bloque original (sin cambios de lógica) queda adentro del
                 * "else" de abajo; se libera en el punto de salida — ver "FIN DEL LOCK" más
                 * abajo, en el punto 3 de este prompt.
                 */
                $demo_slot_lock = Cache::lock("demo_slot_hold_{$demo_id}", 8);

                /* 🔴 block() NO devuelve false cuando vence el tiempo de espera: tira
                 * LockTimeoutException (ver Illuminate\Cache\Lock::block(), que solo puede devolver
                 * true). Sin este try/catch la rama de "no se pudo tomar el lock" era INALCANZABLE
                 * y un timeout de contención salía como error no manejado (500), sin pasar por
                 * ninguno de los dos caminos previstos. Se traduce a la bandera booleana que el
                 * resto del bloque ya esperaba, y de ahí en más la decisión la toma $for_approval. */
                $demo_slot_lock_acquired = false;
                try {
                    $demo_slot_lock_acquired = (bool) $demo_slot_lock->block(5);
                } catch (LockTimeoutException $e) {
                    $demo_slot_lock_acquired = false;
                }

                if (! $demo_slot_lock_acquired) {
                    /* No se pudo tomar el lock en 5s: otra request está asignando esta misma
                     * demo física en este instante. En el camino de GENERACIÓN se trata igual que
                     * un slot recién ocupado, reutilizando la misma tercera llamada correctiva que
                     * ya existe para ese caso, en vez de arriesgar una doble escritura. En el de
                     * APROBACIÓN, ver el bloque de abajo: se pide reintentar. */
                    Log::warning('LeadAiService: no se pudo tomar el lock de demo_id para validar/asignar slot (timeout 5s).', [
                        'lead_id' => $lead->id,
                        'demo_id' => $demo_id,
                    ]);

                    /* 🔴 Camino de APROBACIÓN: no se reescribe ni se envía nada. El mensaje ya lo
                     * firmó un humano, y pisarle el texto con un correctivo lo manda al lead con el
                     * nombre de ese admin arriba de algo que nunca leyó.
                     *
                     * 🔴 Pero esto NO es un descarte legítimo, y por eso NO entra por
                     * frenar_por_horario_no_disponible(). Un block(5) que vence es contención
                     * transitoria y REINTENTABLE: no es "el turno ya pasó" ni "lo ocupó otro lead",
                     * que son los dos únicos motivos por los que un horario se cae de verdad. Si
                     * acá se frenara como allá, un timeout de cinco segundos quemaría la
                     * conversación para siempre — lead marcado, tarea abierta y mensaje rechazado
                     * por un problema de concurrencia que se resuelve apretando aprobar de nuevo.
                     * Así que se tira una excepción distinta, que el admin lee como "reintentá":
                     * no marca el lead, no crea tarea, no toca el status del mensaje y no deja
                     * bloque rojo. Lo único que comparte con el otro camino es que tampoco envía
                     * nada. La diferencia está escrita también en las dos clases de excepción.
                     *
                     * $for_approval es exactamente la pregunta "¿hay un mensaje que un humano ya
                     * firmó?": solo es true cuando el llamador es apply_pending_actions(). Acá no
                     * hay lock que liberar: no se tomó.
                     *
                     * ⚠️ La rama de abajo (el correctivo) HASTA EL 1/9/2026 NO SE ALCANZABA EN
                     * PRODUCCIÓN: el gate de requires_agendamiento_verification_gate() difería todo
                     * paquete con agendar_demo, así que ningún paquete llegaba acá por el camino de
                     * generación — solo la ejercitaban los tests que llaman a
                     * apply_parsed_response() directo (DemoExtendidaHastaElFinDelDiaTest).
                     *
                     * Desde el 1/9/2026 eso YA NO ES CIERTO cuando el interruptor global de Cuenta
                     * está apagado (ver retencion_por_tramo_de_agenda_activa()): el gate deja de
                     * diferir, un paquete con agendar_demo SÍ puede llegar acá por el camino de
                     * generación real, y esta rama pasa a ser código vivo en producción. Se
                     * conserva de todas formas porque sigue siendo el comportamiento correcto ante
                     * un timeout de lock, con interruptor prendido o apagado. */
                    if ($for_approval) {
                        throw new AprobacionEnCursoException(
                            'Se está procesando otra aprobación sobre esta misma instancia de demo. '
                            . 'Esperá unos segundos y volvé a aprobar. No se le envió nada al lead.'
                        );
                    }

                    /* Motivo fijo y deliberadamente opaco: esto es contención técnica (otra request
                     * está asignando la misma instancia física en este instante), no un horario que
                     * se cayó. El lead no tiene por qué enterarse de la concurrencia del pool, y el
                     * prompt para este caso prohíbe explicar la causa — pero el motivo viaja igual,
                     * porque el hueco vacío es justamente lo que hace inventar al modelo. */
                    $mensaje_correctivo = $this->call_corrective_availability_response(
                        $lead, $demo_start, $demo_date, [], 'no pudimos confirmar ese horario en este momento', $respaldo_deepseek
                    );
                    $mensaje            = $mensaje_correctivo !== '' ? $mensaje_correctivo : 'Ese horario se acaba de ocupar. Decime otro día u horario y lo confirmamos.';
                    $estado_raw         = 'solicita_disponibilidad';
                    $agendar_descartado_por_slot_invalido = true;

                    $pipeline_status       = LeadPipelineStatus::ensure_exists($estado_raw);
                    $estado                = $pipeline_status->slug;
                    $suggested_lead_status = $estado !== $previous_status ? $estado : null;
                } else {

                /* Validar que el slot exista en la disponibilidad real para esa demo.
                 * Las claves del JSON incluyen el nombre del día ("domingo 2026-06-28"),
                 * pero Claude devuelve demo_date en formato Y-m-d. Buscar la clave que
                 * contenga la fecha solicitada.
                 *
                 * FIX (bug real, 2/7/2026 — lead 232 "Pablo"): antes de este fix, acá se
                 * llamaba a build_availability_json() sin argumentos, que arma el JSON solo
                 * con los próximos 3 días hábiles desde mañana. Si $demo_date caía fuera de
                 * esa ventana (ej. el lead había agendado para la semana siguiente), el slot
                 * NUNCA aparecía en $slots_demo aunque estuviera libre, y se rechazaba como
                 * "no disponible" — disparando el camino de slot inválido de más abajo con
                 * una demo que en realidad sí se podía agendar. Se pasa $demo_date como
                 * $specific_date para que la consulta cubra el día real que se está
                 * confirmando (prepare_slot_availability_context ya sabe ampliar el rango
                 * hasta esa fecha cuando se le pasa). */
                /* Se recalcula con la MISMA bandera de experiencia del lead. Si esta validación usara
                 * la grilla por defecto, un horario legítimo de hoy (18:05, grilla de 5 min) no
                 * figuraría en la lista y se descartaría como alucinación del modelo. Ver grupo 306
                 * prompt 02. */
                $availability_snapshot_unused = null;
                /* Ventanas extendidas recalculadas en ESTE instante, bajo el lock (misión 47): es
                 * lo que hace que la revalidación cubra la ventana COMPLETA y no solo el slot de
                 * inicio. Entre la oferta y la confirmación otro lead pudo agarrar un horario de
                 * adentro, y entonces la ventana que le prometimos ya no entra. */
                $slot_config_unused    = null;
                $ventanas_revalidadas  = null;
                $availability = $this->build_availability_json(self::DIAS_DISPONIBILIDAD, $availability_snapshot_unused, $demo_date, $lead->id, $lead->usa_experiencia_demo_nueva(), null, $slot_config_unused, $ventanas_revalidadas);
                $slots_demo   = [];
                $demo_slots_by_date = $availability['demos'][$demo_id] ?? [];
                foreach ($demo_slots_by_date as $date_label => $slots) {
                    /* La clave puede ser "Y-m-d" (legacy) o "nombre Y-m-d" (nuevo formato). */
                    if ($date_label === $demo_date || (strlen($demo_date) <= strlen($date_label) && substr($date_label, -strlen($demo_date)) === $demo_date)) {
                        $slots_demo = $slots;
                        break;
                    }
                }

                /* Slot presente en la disponibilidad real leída recién arriba. */
                $slot_disponible = in_array($demo_start, $slots_demo, true);

                /* Mismo rescate que en descartar_agendamiento_fuera_de_slots(): el margen mínimo de
                 * anticipación decide qué se puede OFRECER, no si lo ya ofrecido sigue en pie. La
                 * oferta primaria nace pegada al borde del margen, así que entre que se le ofrece y
                 * que el lead acepta, el reloj sola la saca de la grilla (lead Brisa, 25/8/2026:
                 * 17:05 ofrecido 16:57, aceptado 16:58, con el slot libre). Sólo se rescata si ese
                 * (fecha, hora) figura en un mensaje que YA se le envió a ESTE lead.
                 *
                 * 🔴 Va adentro del lock y ANTES del bloque de ventana extendida a propósito: si el
                 * slot se rescata, su ventana tiene que salir de la MISMA grilla margen-0 (en la
                 * grilla con margen ese slot no existe, y su ventana tampoco). Y no se toca la
                 * grilla de arriba: $slots_demo sigue alimentando las alternativas del mensaje
                 * correctivo, que con margen 0 le ofrecerían al lead horarios imposibles. */
                /* 🔴 `reagendado_desde` (misión reagendado-al-proximo-slot): cuando el turno lo
                 * corrió el SISTEMA en generación, el permiso se consulta con el horario VIEJO.
                 * El permiso para saltar el margen es "este horario se lo ofrecimos nosotros" y
                 * vive en `lead_messages.horarios_ofrecidos` de un mensaje ENVIADO; el slot nuevo
                 * no está en ninguno (lo eligió PHP y el mensaje todavía era `sugerido`). Por eso
                 * lo que viaja en el paquete no es un permiso, es el horario viejo: acá se llama a
                 * `horario_figura_como_ofrecido()` con ÉL, o sea el mismo criterio de siempre y
                 * contra la misma base, y la grilla margen-0 sigue exigiendo que el slot nuevo no
                 * haya arrancado y esté libre.
                 *
                 * ⚠️ Eso sólo alcanza CON la marca saneada abajo: la clave la escribe el modelo, así
                 * que sin sanearla puede inventarla y consultar el permiso con un horario que nunca
                 * reagendó nadie. Con el saneamiento puesto, lo que no puede inventar es ni un slot
                 * inexistente ni una exención del margen fuera de la ventana del reagendado. Sin
                 * esta marca, el reagendado se frena solo en los 5 minutos previos al slot nuevo,
                 * que es justo la ventana en que el admin aprueba. */
                /* 🔴 `is_scalar` ANTES del cast, y no `(string)` a secas. Es exactamente la clase ya
                 * registrada y comentada en LeadMessage::horarios_ofrecidos_cubren(): `agendar_demo`
                 * lo escribe el modelo de lenguaje y se guarda CRUDO en `pending_actions`, sin
                 * validar forma, así que un {"reagendado_desde": ["17:05"]} alcanza para que el cast
                 * emita "Array to string conversion". Y en Laravel eso no es cosmético —
                 * HandleExceptions corre con error_reporting(-1) y lo convierte en ErrorException,
                 * que NO es InvalidArgumentException: se saltearía el catch que devuelve 422 y, peor,
                 * el release() de este lock (que se libera con una sentencia suelta, sin try/finally).
                 * El lock `demo_slot_hold_{demo_id}` quedaría tomado sus 8s de TTL y toda otra
                 * aprobación sobre esa instancia caería en AprobacionEnCursoException, marcando leads
                 * que no tenían nada. Un valor no escalar se trata como "sin marca". */
                $permiso_reagendado = isset($agendar_demo['reagendado_desde']) && is_scalar($agendar_demo['reagendado_desde'])
                    && trim((string) $agendar_demo['reagendado_desde']) !== ''
                    ? trim((string) $agendar_demo['reagendado_desde'])
                    : null;

                /* 🔴 Saneamiento OBLIGATORIO de la marca, y no es defensa en profundidad: `agendar_demo`
                 * lo escribe el MODELO, así que sin esto `reagendado_desde` es una clave que el modelo
                 * puede inventar para exigir que el permiso se consulte con un horario distinto del que
                 * pidió. El caso concreto que rompe: ofrecimos 17:30, el lead escribe a las 17:00, el
                 * modelo devuelve {demo_start_time: 17:20, reagendado_desde: 17:30}; en generación 17:20
                 * está en la grilla, así que el bloque del reagendado ni corre y la clave inventada
                 * viaja intacta hasta acá — y el permiso de 17:30 (que sí figura como ofrecido)
                 * habilitaría agendar a 4 minutos vista, justo lo que el rescate del margen prohíbe.
                 * Por eso se honra sólo si es coherente con un reagendado REAL del sistema; si no, se
                 * ignora y el permiso se consulta con el horario pedido, exactamente como si la clave
                 * no viniera. */
                if ($permiso_reagendado !== null
                    && ! $this->marca_reagendado_coherente($lead, $demo_date, $demo_start, $permiso_reagendado)) {
                    $permiso_reagendado = null;
                }

                if (! $slot_disponible) {
                    $ventanas_sin_margen = null;
                    if ($this->rescate_del_margen_seguro($lead, $demo_id, $demo_date, $demo_start, $ventanas_sin_margen, $permiso_reagendado)) {
                        $slot_disponible      = true;
                        $ventanas_revalidadas = is_array($ventanas_sin_margen) ? $ventanas_sin_margen : [];

                        Log::channel('disponibilidad')->info(
                            '[DISPONIBILIDAD] Horario ya ofrecido rescatado del margen de anticipación (aprobación).',
                            [
                                'lead_id'    => $lead->id,
                                'demo_id'    => $demo_id,
                                'demo_date'  => $demo_date,
                                'demo_start' => $demo_start,
                            ]
                        );
                    }
                }

                /* Foto de si la HORA estaba bien, tomada antes de que el bloque de ventana extendida
                 * de abajo pueda poner $slot_disponible en false por su cuenta. La usa el
                 * clasificador del motivo real: si lo que falló fue la hora, esa es la causa que el
                 * lead tiene que escuchar, aunque de paso la franja tampoco entrara. Misma
                 * precedencia que el $motivo de descartar_agendamiento_fuera_de_slots(). */
                $hora_estaba_disponible = $slot_disponible;

                /* Ventana extendida (misión 47). El "hasta" lo resuelve el servidor: el modelo solo
                 * pide la modalidad con un booleano. Si pidió ventana y en este instante ya no
                 * entra, el agendamiento cae por el MISMO camino de slot inválido que ya está
                 * construido y probado — que reofrece. 🔴 Prohibido recortarla en silencio para que
                 * entre: el lead ya recibió un mensaje que dice hasta qué hora la tiene. */
                $quiere_ventana_extendida = ! empty($agendar_demo['ventana_extendida'])
                    && $lead->usa_experiencia_demo_nueva();
                $fin_ventana_extendida    = null;
                /* Bandera propia del `ventana_hasta` inválido (tarea 62): fuerza el camino de
                 * slot inválido INCLUSO con forzar_slot. El panel no edita esta clave (solo la
                 * conserva), así que un valor fuera del tope nunca es una decisión del admin:
                 * escribir otro fin en silencio es justo lo que la 47 prohíbe. */
                $ventana_hasta_invalida = false;

                if ($quiere_ventana_extendida) {
                    $fin_ventana_extendida = $this->buscar_ventana_ofrecida(
                        is_array($ventanas_revalidadas) ? $ventanas_revalidadas : [],
                        $demo_id,
                        $demo_date,
                        $demo_start
                    );

                    if ($fin_ventana_extendida === null && ! $forzar_slot) {
                        Log::error('LeadAiService: ventana extendida ya no disponible al confirmar. Se descarta el agendamiento.', [
                            'lead_id'    => $lead->id,
                            'demo_id'    => $demo_id,
                            'demo_date'  => $demo_date,
                            'demo_start' => $demo_start,
                        ]);

                        /* Cae por el camino de slot inválido: se marca como no disponible y el
                         * bloque de abajo se encarga del mensaje correctivo y del estado. */
                        $slot_disponible = false;
                    } elseif ($fin_ventana_extendida === null && $forzar_slot) {
                        /* El admin forzó el slot: la ventana se calcula igual, pero SIN validar
                         * contra los rangos ocupados —esa validación es justo la que él decidió
                         * saltear— conservando el tope de horas y el corte a las 23:59.
                         *
                         * La alternativa era degradar a demo normal, y es peor de la peor manera:
                         * silenciosa. El mensaje aprobado ya le prometió la ventana al lead, así que
                         * agendarle una hora sin decir nada deja al sistema afirmando una cosa y
                         * haciendo otra. Queda el warning para que el forzado sea rastreable. */
                        $fin_ventana_extendida = $this->calcular_fin_ventana_extendida(
                            $demo_start,
                            [],
                            LeadDemoSettings::get_duracion_minutos(),
                            LeadDemoSettings::get_gracia_minutos_post(),
                            LeadDemoSettings::get_setup_minutos_antes(),
                            LeadDemoSettings::get_ventana_extendida_max_horas()
                        );

                        Log::warning('LeadAiService: ventana extendida forzada por el admin sobre un horario que ya no la admitía.', [
                            'lead_id'    => $lead->id,
                            'demo_id'    => $demo_id,
                            'demo_date'  => $demo_date,
                            'demo_start' => $demo_start,
                            'fin_forzado' => $fin_ventana_extendida,
                        ]);
                    }

                    /* `ventana_hasta` (tarea 62): la franja que el agente negoció con el lead
                     * ("de 12 a 18"). El modelo SIGUE sin escribir demo_end_time: esto es un
                     * pedido que se valida acá, bajo el mismo lock y contra el tope que el
                     * servidor acaba de revalidar (o de forzar) — que ya trae los clamps de la 47
                     * (máximo de horas, 23:59, franja libre). Un "hasta" menor que el tope deja
                     * franja libre por inclusión; uno que no entra (otro día, cruza medianoche,
                     * pasado el tope) tira el agendamiento por el camino de slot inválido, que
                     * reofrece. Si la clave no viene, el fin es el tope calculado — el
                     * comportamiento de la 47, intacto y compatible hacia atrás. */
                    /* isset y no array_key_exists: un `ventana_hasta: null` explícito se trata
                     * como ausente (cae al tope automático), no como franja inválida. */
                    if ($fin_ventana_extendida !== null && isset($agendar_demo['ventana_hasta'])) {
                        $hasta_pedido = $this->normalizar_ventana_hasta(
                            $agendar_demo['ventana_hasta'],
                            $demo_start,
                            $fin_ventana_extendida
                        );

                        if ($hasta_pedido === null) {
                            Log::error('LeadAiService: ventana_hasta fuera de la franja ofrecida. Se descarta el agendamiento.', [
                                'lead_id'       => $lead->id,
                                'demo_id'       => $demo_id,
                                'demo_date'     => $demo_date,
                                'demo_start'    => $demo_start,
                                'ventana_hasta' => (string) $agendar_demo['ventana_hasta'],
                                'tope_ofrecido' => $fin_ventana_extendida,
                            ]);

                            $ventana_hasta_invalida = true;
                            $fin_ventana_extendida  = null;
                        } else {
                            $fin_ventana_extendida = $hasta_pedido;
                        }
                    }
                }

                if (($slot_disponible === false && ! $forzar_slot) || $ventana_hasta_invalida) {
                    Log::error('LeadAiService: Claude devolvió un agendar_demo con slot no disponible. Se ignora.', [
                        'lead_id'            => $lead->id,
                        'demo_id'            => $demo_id,
                        'demo_date'          => $demo_date,
                        'demo_start'         => $demo_start,
                        'slots_disponibles'  => $slots_demo,
                    ]);

                    /* 🔴 Camino de APROBACIÓN: no se reescribe ni se envía nada. Ver el porqué
                     * completo en frenar_por_horario_no_disponible(). El correctivo de abajo se
                     * conserva SOLO para el camino de generación (borrador que nadie firmó), que
                     * es donde pisar el texto es lo correcto. */
                    if ($for_approval) {
                        /* 🔴 El lock se libera ANTES de tirar: el throw se saltea el "FIN DEL LOCK"
                         * de más abajo. Tiene TTL de 8s y se soltaría solo, pero dejarlo colgado
                         * serializa de más a cualquier otra aprobación sobre la misma instancia
                         * física. */
                        if ($demo_slot_lock_acquired) {
                            $demo_slot_lock->release();
                        }

                        $this->frenar_por_horario_no_disponible(
                            $lead,
                            $existing_message,
                            $demo_id,
                            $demo_date,
                            $demo_start,
                            $ventana_hasta_invalida
                                ? 'la franja que se le prometió ya no entra'
                                : 'el turno ya pasó o lo tomó otro lead'
                        );
                    }

                    /*
                     * Camino "slot inválido detectado por servidor":
                     * Claude alucinó un horario que no figura en el JSON de disponibilidad.
                     * El agendado en BD ya quedó descartado arriba, pero el mensaje sugerido
                     * todavía confirma ese horario falso al lead. Para no enviar una confirmación
                     * mentirosa, se hace una tercera llamada correctiva a Claude (aislada del
                     * historial) para que redacte una disculpa natural con las alternativas reales.
                     */
                    $agendar_descartado_por_slot_invalido = true;

                    /* El motivo real viaja también acá (ver call_corrective_availability_response()).
                     * `fecha_en_ventana` es true por construcción: la grilla de arriba se armó con
                     * $demo_date como $specific_date, así que esa fecha siempre está adentro. Lo que
                     * falla es la hora, o la franja extendida. */
                    $mensaje_correctivo = $this->call_corrective_availability_response(
                        $lead,
                        $demo_start,
                        $demo_date,
                        $slots_demo,
                        $this->motivo_real_del_horario_descartado(
                            $lead,
                            $demo_date,
                            $demo_start,
                            array_map('strval', is_array($slots_demo) ? $slots_demo : []),
                            true,
                            ($hora_estaba_disponible && ($ventana_hasta_invalida || ($quiere_ventana_extendida && $fin_ventana_extendida === null))),
                            /* Misma señal que en generación: si la instancia que pidió el modelo no
                             * está en la grilla, $slots_demo viene vacío POR ESO y las ramas
                             * descriptivas del clasificador mentirían sobre la disponibilidad. */
                            ! isset($availability['demos'][$demo_id])
                        ),
                        $respaldo_deepseek
                    );

                    if ($mensaje_correctivo !== '') {
                        /* Sobrescribir el mensaje mentiroso y forzar estado neutro. */
                        $mensaje    = $mensaje_correctivo;
                        $estado_raw = 'solicita_disponibilidad';
                    } else {
                        /* Fallback fijo si la tercera llamada falló: garantiza que nunca se envíe confirmación falsa. */
                        $alternativas = implode(', ', array_slice($slots_demo, 0, 3));
                        $mensaje = "Ese horario ya no está disponible. "
                            . ($alternativas ? "Te puedo ofrecer: {$alternativas}." : "Escribime para coordinar un horario.");
                        $estado_raw = 'solicita_disponibilidad';
                    }

                    /*
                     * Recalcular el estado derivado. Más arriba (antes de este bloque) ya se
                     * computaron $pipeline_status, $estado y $suggested_lead_status a partir del
                     * $estado_raw original, que en este escenario suele ser 'demo_agendada' (Claude
                     * confirmó el slot alucinado). Como acá forzamos el estado neutro, hay que
                     * rehacer ese cálculo para que el lead NO quede en demo_agendada, sino en
                     * solicita_disponibilidad, conforme al camino de "slot inválido detectado por servidor".
                     */
                    $pipeline_status       = LeadPipelineStatus::ensure_exists($estado_raw);
                    $estado                = $pipeline_status->slug;
                    $suggested_lead_status = $estado !== $previous_status ? $estado : null;
                } else {
                    /* FIX (prompt 320): si se llegó acá por forzar_slot (el slot NO estaba en la
                     * disponibilidad real, el admin decidió agendarlo igual), dejar constancia en el
                     * log — no es el camino normal de slot validado. */
                    if (! $slot_disponible && $forzar_slot) {
                        Log::warning('LeadAiService: slot forzado por admin (no figuraba en disponibilidad real).', [
                            'lead_id'    => $lead->id,
                            'demo_id'    => $demo_id,
                            'demo_date'  => $demo_date,
                            'demo_start' => $demo_start,
                        ]);
                    }

                    /* FIX (prompt 251): slot validado contra disponibilidad real y a punto de
                     * persistirse — recién acá es cierto que hay una demo confirmada este turno. */
                    $demo_confirmada_este_turno = true;

                    /* Fin de demo: inicio + duración configurada (Claude no debe enviar demo_end_time).
                     *
                     * Con ventana extendida (misión 47) el fin sale del valor que el servidor ya
                     * había resuelto y revalidado bajo este mismo lock — nunca de algo que haya
                     * mandado el modelo. Si el JSON parseado trae un demo_end_time, no se lee acá
                     * ni en ningún lado: la regla dura existe porque el agente ya inventó horarios
                     * frente a un lead real (lead #232, 2/7/2026), y darle una hora de fin para
                     * escribir reabre exactamente esa puerta. */
                    $duracion  = LeadDemoSettings::get_duracion_minutos();
                    $demo_end  = Carbon::createFromFormat('H:i', $demo_start)
                        ->addMinutes($duracion)
                        ->format('H:i');

                    $es_ventana_extendida = ($quiere_ventana_extendida && $fin_ventana_extendida !== null);
                    if ($es_ventana_extendida) {
                        $demo_end = $fin_ventana_extendida;
                    }

                    if (isset($agendar_demo['demo_end_time'])) {
                        Log::warning('LeadAiService: el modelo mandó demo_end_time en agendar_demo. Se descarta: la hora de fin la calcula el servidor.', [
                            'lead_id'                => $lead->id,
                            'demo_end_time_modelo'   => (string) $agendar_demo['demo_end_time'],
                            'demo_end_time_servidor' => $demo_end,
                        ]);
                    }

                    $lead->demo_id         = $demo_id;
                    $lead->demo_date       = $demo_date;
                    $lead->demo_start_time = $demo_start;
                    $lead->demo_end_time   = $demo_end;

                    /* El token de ingreso, si ya hay uno vigente, acompaña al turno nuevo (ver el
                     * método, que conserva el porqué completo del bug del lead 594). */
                    $this->ajustar_token_de_ingreso_al_turno($lead, (int) $demo_id, (string) $demo_date, (string) $demo_end, $es_reagendado);

                    /* La modalidad se escribe siempre que el lead sea de la dinámica NUEVA, no solo
                     * cuando es true: un reagendamiento de un lead que antes tenía ventana extendida
                     * a un turno normal tiene que apagar la columna, o quedaría fuera de los relojes
                     * del ciclo para siempre.
                     *
                     * 🔴 Y NO se toca en la dinámica actual, aunque ahí el valor calculado siempre
                     * sea false. `demo_flexible` es una columna preexistente (2/7/2026) con otro
                     * significado —"no reservar ventana de closer"— y es un checkbox que Lucas marca
                     * a mano. Pisarla en cada agendamiento le apagaría esa decisión al reagendar por
                     * WhatsApp, y el lead volvería a reservar ventana de closer automática: el
                     * "bloqueo fantasma" que el fix del 2/7 vino a eliminar. */
                    if ($lead->usa_experiencia_demo_nueva()) {
                        $lead->demo_flexible = $es_ventana_extendida;
                    }

                    /*
                     * FIX (prompt 118): actualizar el status junto con los campos de demo.
                     * La demo ya quedó persistida en BD; no esperar al envío del mensaje por WhatsApp.
                     * Así, si el lead responde antes del auto-send, generate_suggestion() ve demo_agendada.
                     */
                    $lead->status = 'demo_agendada';
                    $pipeline_status       = LeadPipelineStatus::ensure_exists('demo_agendada');
                    $estado                = $pipeline_status->slug;
                    /* El badge de cambio de estado se mantiene (suggested_lead_status != null).
                     * apply_suggested_pipeline_status() tiene guardia para no pisar el status ya aplicado. */
                    $suggested_lead_status = $estado !== $previous_status ? $estado : null;

                    Log::info('LeadAiService: demo agendada vía acción estructurada y validada.', [
                        'lead_id'    => $lead->id,
                        'demo_id'    => $demo_id,
                        'demo_date'  => $demo_date,
                        'demo_start' => $demo_start,
                        'demo_end'   => $demo_end,
                    ]);

                    // Incrementar scheduled_count en la variante A/B al agendar la demo.
                    if ($lead->welcome_variant_id) {
                        $ab_variant_sched = \App\Models\MessageVariant::find($lead->welcome_variant_id);
                        if ($ab_variant_sched) {
                            $ab_variant_sched->increment_scheduled();
                        }
                    }

                    /* Marcar que se debe crear el evento en Google Calendar del closer
                     * después del save() principal del lead. */
                    $google_event_create_needed = true;

                    /* Notificar por WhatsApp a los admins suscritos a demos agendadas.
                     * Si $es_reagendado = true se usa el template de cambio de horario. */
                    try {
                        $demo_notify_service = new \App\Services\DemoScheduledWhatsappService(
                            new \App\Services\WhatsappSendService()
                        );
                        $demo_notified = $demo_notify_service->notify($lead, $demo_date, $demo_start, $es_reagendado);
                        if (! empty($demo_notified)) {
                            $admin_notifications_log[] = [
                                'evento' => $es_reagendado ? 'Demo reagendada' : 'Demo agendada',
                                'admins' => $demo_notified,
                            ];
                        }
                    } catch (\Throwable $e) {
                        Log::error('LeadAiService: error al notificar demo agendada por WhatsApp.', [
                            'lead_id'       => $lead->id,
                            'is_reagendado' => $es_reagendado,
                            'error'         => $e->getMessage(),
                        ]);
                    }
                }
                } // cierra el "else" del lock adquirido (ver FIX de colisión de horarios, punto 2)

                /* FIN DEL LOCK: se libera apenas termina la validación + escritura del slot,
                 * sin retenerlo durante el resto de create_message_and_update_lead (nombre,
                 * email, etc. no dependen de este demo_id puntual). */
                if ($demo_slot_lock_acquired) {
                    $demo_slot_lock->release();
                }
            }
        }

        /*
         * Flags de notificación WhatsApp a admins para las acciones de inferencia del ciclo de demo.
         * Se marcan true únicamente cuando la acción se procesa de verdad (primera vez, anti-duplicado).
         * Las notificaciones se disparan después del $lead->save() para que los timestamps estén persistidos.
         */
        $notificar_ingreso_confirmado = false;
        $notificar_fin_confirmado     = false;
        $notificar_no_ingreso         = false;
        $notificar_llamada_agendada   = false;

        /* ($admin_notifications_log se inicializa más arriba, antes de cancelar/agendar demo.) */

        /* Acción: confirmar que el lead ingresó a la demo (inferencia conversacional).
         * Solo válida si el lead está en demo_agendada. Ya no hace falta para los leads con
         * demo v2 conectada (el ingreso real lo marca automático
         * DemoEventosController::avanzar_pipeline_por_ingreso_real, misión
         * demo-v2-estados-automaticos), pero sigue sirviendo como camino de respaldo para leads
         * en dinámica `actual` (sin Magic Link, sin telemetría) y como confirmación redundante
         * inofensiva si el lead lo menciona por chat después de haber entrado.
         * Si ya estaba confirmado, no se repite el timestamp ni se re-dispara nada. */
        $confirmar_ingreso = ! empty($parsed['confirmar_ingreso']);
        if ($confirmar_ingreso && $lead->usa_experiencia_demo_nueva()) {
            /*
             * DINÁMICA NUEVA (misión flujo-lead-landing-closer, 17/10/2026, decisión de Lucas): lo que
             * el lead DICE no mueve el estado. "Ya entré" se le cree y se sigue la conversación, pero
             * `demo_en_curso` lo escribe únicamente el evento real `demo.ingreso` que manda la
             * instancia al validar el token (DemoEventosController::avanzar_pipeline_por_ingreso_real).
             * Hasta hoy este bloque forzaba `demo_en_curso` por inferencia, y un lead que decía "sí,
             * entré" sin haber entrado quedaba en un estado que ningún reloj del ciclo iba a corregir.
             * Queda un rastro en el hilo (evento de estado, para que Lucas vea que el lead lo dijo) y
             * el log. Solo si todavía no entró de verdad: si ya está en demo_en_curso, no hay nada
             * que anotar.
             */
            if ((string) $lead->status === 'demo_agendada' || (string) $lead->status === 'demo_pendiente_de_ingreso') {
                LeadMessage::create([
                    'lead_id'               => $lead->id,
                    'sender'                => 'sistema',
                    'content'               => 'El lead dice que entró a la demo; el ingreso real lo confirma la instancia.',
                    'status'                => 'enviado',
                    'is_followup'           => false,
                    'is_status_event'       => true,
                    'requiere_verificacion' => false,
                ]);
                Log::info('LeadAiService: el lead dice que entró a la demo; el estado lo mueve el evento demo.ingreso.', [
                    'lead_id' => $lead->id,
                    'status'  => (string) $lead->status,
                ]);
            }
        } elseif ($confirmar_ingreso) {
            /* Dinámica actual (retirada el 14/10/2026; queda como camino de respaldo, no lo alcanza
             * ningún lead): la inferencia sigue forzando el estado como siempre. */
            /* Estados desde los cuales tiene sentido confirmar el ingreso. */
            $estados_validos_ingreso = ['demo_agendada'];
            if (in_array((string) $lead->status, $estados_validos_ingreso, true)) {
                /* Anti-duplicado: solo setear la fecha la primera vez que se confirma. */
                if (! $lead->demo_ingreso_confirmado) {
                    /* Marcar el flag y registrar el momento exacto de confirmación. */
                    $lead->demo_ingreso_confirmado    = true;
                    $lead->demo_ingreso_confirmado_at = AppTime::now();
                    /* Habilitar la notificación a admins (se dispara después del save). */
                    $notificar_ingreso_confirmado = true;
                    /* Actualizar la reserva preventiva del closer a "demo en curso" (grupo 306,
                     * prompt 07), junto con las demás operaciones de Google Calendar del
                     * post-save. Adentro del anti-duplicado: si el agente vuelve a inferir un
                     * ingreso ya confirmado -y lo hace, porque la inferencia conversacional se
                     * evalúa en cada mensaje- no tiene que pegarle a Google una vez por mensaje. */
                    $closer_hold_mark_demo_en_curso_needed = true;
                    Log::info('LeadAiService: ingreso a demo confirmado por inferencia.', [
                        'lead_id' => $lead->id,
                    ]);
                }

                /* Forzar el estado a demo_en_curso independientemente de lo que Claude sugirió. */
                $estado_raw      = 'demo_en_curso';
                $pipeline_status = LeadPipelineStatus::ensure_exists($estado_raw);
                $estado          = $pipeline_status->slug;
                /* Recalcular el diff de estado para que el badge del mensaje sea correcto. */
                $suggested_lead_status = $estado !== $previous_status ? $estado : null;
            }
        }

        /* Acción: confirmar que el lead terminó la demo (inferencia conversacional).
         * Válida en demo_en_curso o demo_pendiente_de_terminar.
         * Anti-duplicado igual que confirmar_ingreso.
         * Cubre también la reanudación (evento 8): lead en demo_pendiente_de_terminar
         * que vuelve y confirma el fin. El mismo enganche sirve para ambos estados. */
        $confirmar_fin_demo = ! empty($parsed['confirmar_fin_demo']);
        if ($confirmar_fin_demo) {
            /* Estados desde los cuales tiene sentido confirmar el fin. */
            $estados_validos_fin = ['demo_en_curso', 'demo_pendiente_de_terminar'];
            if (in_array((string) $lead->status, $estados_validos_fin, true)) {
                /* Anti-duplicado: solo setear la fecha la primera vez que se confirma el fin. */
                if (! $lead->demo_terminada_confirmada) {
                    /* Marcar el flag y registrar el momento exacto de confirmación de fin. */
                    $lead->demo_terminada_confirmada    = true;
                    $lead->demo_terminada_confirmada_at = AppTime::now();
                    /* En la dinamica nueva el agente NO se apaga al terminar la demo: le pregunta
                     * al lead si le sirvio y le coordina la llamada con el closer. Se apaga recien
                     * cuando la llamada queda agendada (agendar_llamada_closer) o cuando el lead
                     * dice que no quiere avanzar (descartar_llamada_closer).
                     * Ver contexto/demo_experiencia.md 3.19. */
                    if (! $lead->usa_experiencia_demo_nueva()) {
                        /* El closer toma el control tras la demo: Claude deja de responder automáticamente. */
                        $lead->claude_auto_reply = false;
                    }
                    /* Habilitar la notificación a admins (se dispara después del save). */
                    $notificar_fin_confirmado = true;
                    Log::info('LeadAiService: fin de demo confirmado por inferencia.', [
                        'lead_id' => $lead->id,
                    ]);
                }

                /* Forzar el estado a demo_realizada independientemente de lo que Claude sugirió. */
                $estado_raw      = 'demo_realizada';
                $pipeline_status = LeadPipelineStatus::ensure_exists($estado_raw);
                $estado          = $pipeline_status->slug;
                /* Recalcular el diff de estado para que el badge del mensaje sea correcto. */
                $suggested_lead_status = $estado !== $previous_status ? $estado : null;
            }
        }

        /* Acción: posponer el check automático de fin de demo (grupo 307, prompt 01). Claude la
         * devuelve cuando el lead avisa explícitamente que le falta un rato ("estoy viendo lo de
         * compras", "dame 20 minutos"). Válida en los mismos estados que confirmar_fin_demo. No
         * cambia el estado del lead: solo reprograma CheckDemoFin::handle(). */
        $posponer_check_fin_demo_minutos = isset($parsed['posponer_check_fin_demo']) ? (int) $parsed['posponer_check_fin_demo'] : null;
        // Un modelo que devuelve todas las claves de acción puede mandar `false`/`0` cuando NO
        // corresponde posponer -- eso no es "posponer 0 minutos", es "no pedido". Igual que el resto
        // de las acciones booleanas de este método (que usan !empty en vez de isset).
        if ($posponer_check_fin_demo_minutos !== null && $posponer_check_fin_demo_minutos > 0) {
            $estados_validos_posponer = ['demo_en_curso', 'demo_pendiente_de_terminar'];
            if (in_array((string) $lead->status, $estados_validos_posponer, true)) {
                /* Acotar a un rango sano: viene de un modelo interpretando lenguaje natural, y
                 * "dame un rato" no puede convertirse en 8 horas. */
                $minutos = $posponer_check_fin_demo_minutos;
                if ($minutos < 5 || $minutos > 120) {
                    Log::warning('LeadAiService: posponer_check_fin_demo fuera de rango, se acota.', [
                        'lead_id'           => $lead->id,
                        'minutos_recibidos' => $posponer_check_fin_demo_minutos,
                    ]);
                    $minutos = max(5, min(120, $minutos));
                }

                $lead->demo_fin_check_reprogramado_para = AppTime::now()->addMinutes($minutos);

                Log::info('LeadAiService: check de fin de demo pospuesto a pedido del lead.', [
                    'lead_id' => $lead->id,
                    'minutos' => $minutos,
                ]);
            }
        }

        /* Acción: marcar que el lead no va a poder ingresar a la demo.
         * Claude la usa cuando el lead dice explícitamente que no puede o no quiere entrar.
         * Solo válida si el lead está en demo_agendada. */
        $marcar_no_ingreso = ! empty($parsed['marcar_no_ingreso']);
        if ($marcar_no_ingreso && (string) $lead->status === 'demo_agendada') {
            /* Retroceder a demo_pendiente_de_ingreso para que el sistema pueda reintentar el flujo. */
            $estado_raw      = 'demo_pendiente_de_ingreso';
            $pipeline_status = LeadPipelineStatus::ensure_exists($estado_raw);
            $estado          = $pipeline_status->slug;
            /* Recalcular el diff de estado para el badge. */
            $suggested_lead_status = $estado !== $previous_status ? $estado : null;
            /* Habilitar la notificación a admins (se dispara después del save). */
            $notificar_no_ingreso = true;
            Log::info('LeadAiService: no ingreso a demo marcado por inferencia.', [
                'lead_id' => $lead->id,
            ]);

            /* Liberar la reserva preventiva del closer (grupo 306, prompt 05): el lead nunca
             * entró, así que ese hueco no le sirve a nadie colgado — es justo el que el grupo 307
             * va a necesitar para el próximo lead. Se marca acá y se ejecuta en el bloque
             * POST-save de más abajo, mismo motivo que en el bloque de cancelar_demo: no persistir
             * nada a mitad de función. */
            if (! empty($lead->closer_hold_event_id)) {
                $closer_hold_release_needed = true;
            }

            /* Demo directa (misión demo-agendado-directo): "no voy a poder entrar" LIBERA la
             * instancia. Se limpia el turno (igual que cancelar_demo) y el setup vuelve a
             * `pendiente`: sin esto la página seguía mostrando el botón habilitado —turno activo,
             * setup exitoso— y el lead podía entrar más tarde a una instancia ya re-sembrada para
             * otro (hallazgo del chequeo adversarial). Cuando vuelva, el agente le ofrece la demo
             * de nuevo y se le asigna una instancia fresca. Sólo la demo directa (ventana
             * extendida de la dinámica nueva): en la dinámica actual el turno es una hora fija y el
             * lead puede entrar más tarde dentro de ella. */
            if ($lead->usa_experiencia_demo_nueva() && (bool) $lead->demo_flexible) {
                $lead->demo_id           = null;
                $lead->demo_date         = null;
                $lead->demo_start_time   = null;
                $lead->demo_end_time     = null;
                $lead->demo_flexible     = false;
                $lead->demo_setup_status = 'pendiente';
            }
        }

        /*
         * Acción: sugerir socio adicional cuando el lead lo menciona en post-llamada (closer_activo).
         * Solo aplica si el lead está en closer_activo; fuera de ese estado se ignora la acción.
         */
        $sugerir_socio = isset($parsed['sugerir_socio']) && is_array($parsed['sugerir_socio'])
            ? $parsed['sugerir_socio']
            : null;
        if ($sugerir_socio !== null && (string) $lead->status === 'closer_activo') {
            $nombre   = trim((string) ($sugerir_socio['nombre']   ?? ''));
            $telefono = trim((string) ($sugerir_socio['telefono'] ?? ''));
            $rol      = trim((string) ($sugerir_socio['rol']      ?? ''));

            if ($nombre !== '' || $telefono !== '') {
                LeadPartner::create([
                    'lead_id'              => $lead->id,
                    'name'                 => $nombre !== '' ? $nombre : null,
                    'phone'                => $telefono !== '' ? $telefono : null,
                    'notes'                => $rol !== '' ? "Rol: {$rol}" : null,
                    'source'               => 'whatsapp_suggestion',
                    'pending_confirmation' => true,
                ]);

                Log::info('LeadAiService: socio sugerido desde WhatsApp post-llamada.', [
                    'lead_id' => $lead->id,
                    'nombre'  => $nombre,
                    'telefono'=> $telefono,
                ]);
            }
        }

        /* Acción: el agente coordina la llamada del closer con el lead (grupo 307, prompt 03,
         * dinámica nueva). Reemplaza al viejo "el closer toma el control" de confirmar_fin_demo:
         * acá el agente sigue vivo y agenda él mismo, recién soltando el control cuando la
         * LeadCall queda creada. Solo válida en demo_realizada -- el mismo estado al que
         * confirmar_fin_demo ya fuerza al lead. */
        $agendar_llamada = isset($parsed['agendar_llamada_closer']) && is_array($parsed['agendar_llamada_closer'])
            ? $parsed['agendar_llamada_closer']
            : null;

        if ($agendar_llamada !== null && $lead->usa_experiencia_demo_nueva() && (string) $lead->status === 'demo_realizada') {
            /* Idempotencia (criterio de éxito 9): un lead que confirma "dale" varias veces no
             * puede terminar con varias LeadCall ni varios eventos en el calendario del closer. */
            $ya_tiene_llamada_pendiente = $lead->calls()->where('estado', 'pendiente')->exists();

            if ($ya_tiene_llamada_pendiente) {
                Log::info('LeadAiService: agendar_llamada_closer ignorado, el lead ya tiene una llamada pendiente.', [
                    'lead_id' => $lead->id,
                ]);
            } else {
                $inicio_raw    = isset($agendar_llamada['inicio']) ? trim((string) $agendar_llamada['inicio']) : '';
                $inicio_parsed = null;
                if ($inicio_raw !== '') {
                    try {
                        $inicio_parsed = Carbon::parse($inicio_raw, 'America/Argentina/Buenos_Aires');
                    } catch (\Exception $e) {
                        $inicio_parsed = null;
                    }
                }

                if ($inicio_parsed === null) {
                    $parsed['requiere_intervencion_humana'] = true;
                    $parsed['motivo_intervencion']           = 'El agente intentó agendar la llamada del closer con un horario ilegible.';
                } else {
                    /* Defensa (misma razón que ya protege agendar_demo en
                     * descartar_agendamiento_fuera_de_slots()): el horario confirmado tiene que
                     * salir de lo que el sistema ofreció de verdad, recalculado AHORA -- el
                     * modelo no calcula horarios, los copia. Dos formas de ser válido: coincide
                     * con la reserva preventiva vigente (grupo 306), o coincide con uno de los
                     * próximos huecos reales recalculados con CloserAgendaService (grupo 307,
                     * prompt 02). */
                    $agenda_service = app(CloserAgendaService::class);

                    $hold_start   = null;
                    $hold_vigente = false;
                    if (! empty($lead->closer_hold_event_id)) {
                        $hold_vigente = $agenda_service->is_hold_still_valid($lead);
                        if ($hold_vigente) {
                            $google_oauth_service_hold = app(GoogleCalendarOAuthService::class);
                            $calendar_service_hold     = new CloserGoogleCalendarEventService(
                                $google_oauth_service_hold,
                                new CloserGoogleCalendarBusyService($google_oauth_service_hold)
                            );
                            [$hold_start, ] = $calendar_service_hold->get_call_event_times($lead);
                        }
                    }

                    $inicio_coincide_con_hold = $hold_vigente && $hold_start !== null
                        && $hold_start->format('Y-m-d H:i') === $inicio_parsed->format('Y-m-d H:i');

                    $slot_ofrecido_valido = false;
                    if (! $inicio_coincide_con_hold) {
                        foreach ($agenda_service->next_slots(8) as $slot_candidato) {
                            if ($slot_candidato['inicio']->format('Y-m-d H:i') === $inicio_parsed->format('Y-m-d H:i')) {
                                $slot_ofrecido_valido = true;
                                break;
                            }
                        }
                    }

                    if (! $inicio_coincide_con_hold && ! $slot_ofrecido_valido) {
                        Log::channel('disponibilidad')->error(
                            '[CLOSER_AGENDA] agendar_llamada_closer DESCARTADO: el horario confirmado no sale de los huecos reales.',
                            [
                                'lead_id'       => $lead->id,
                                'inicio_pedido' => $inicio_raw,
                            ]
                        );
                        $parsed['requiere_intervencion_humana'] = true;
                        $parsed['motivo_intervencion']           = 'El agente confirmó un horario de llamada con el closer que el sistema nunca ofreció.';
                    } else {
                        /* Se ejecuta en el bloque POST-save de más abajo: crear/promover el
                         * evento de Google requiere el lead ya persistido. */
                        $closer_call_agendar_needed    = true;
                        $closer_call_promover_hold     = $inicio_coincide_con_hold;
                        $closer_call_inicio_confirmado = $inicio_parsed;

                        /* Forzar el estado a closer_activo: es el punto de entrega al closer.
                         * Recién ACÁ se apaga el agente -- a diferencia de confirmar_fin_demo en
                         * la dinámica actual, que lo apaga al toque, acá el agente siguió vivo
                         * hasta tener la llamada agendada de verdad (criterio de éxito 11). */
                        $estado_raw      = 'closer_activo';
                        $pipeline_status = LeadPipelineStatus::ensure_exists($estado_raw);
                        $estado          = $pipeline_status->slug;
                        $suggested_lead_status = $estado !== $previous_status ? $estado : null;
                        $lead->claude_auto_reply = false;

                        Log::info('LeadAiService: llamada con el closer confirmada por el lead.', [
                            'lead_id' => $lead->id,
                            'inicio'  => $inicio_parsed->toDateTimeString(),
                        ]);
                    }
                }
            }
        }

        /*
         * Acción: confirmar_interes_closer (misión flujo-lead-landing-closer, 17/10/2026, decisión de
         * Lucas). El lead terminó la demo y dice que quiere la videollamada con Thomás. Reemplaza en la
         * práctica a agendar_llamada_closer (que se conserva por compatibilidad): el agente ya no
         * coordina día y hora, los coordina Thomás. Lo que hace el servidor:
         *  - si hacía falta, marca el fin de la demo (misma anotación que confirmar_fin_demo);
         *  - fuerza `closer_activo` y apaga el agente (`claude_auto_reply = false`): desde acá habla
         *    Thomás, no Martín;
         *  - NO crea evento de calendario ni LeadCall: no hay horario que registrar;
         *  - la oportunidad en el tablero "Leads" de Pipelines sale al aplicarse el estado, al enviar el mensaje
         *    (LeadSuggestionSendService::apply_suggested_pipeline_status y el hook `saved` de Lead),
         *    por el mismo camino que cualquier paso a closer_activo. No se duplican acá: si el admin
         *    rechazara el mensaje, no hay cambio de estado. Lucas revisa y coordina la llamada:
         *    no sale un aviso automático a Thomás (decisión del 20/10/2026).
         * Válida desde demo_realizada, demo_en_curso o demo_pendiente_de_terminar: el turno en que el
         * lead dice "sí, me sirvió, hablemos" puede ser el mismo en que confirma que terminó.
         */
        $confirmar_interes_closer = ! empty($parsed['confirmar_interes_closer']);
        if ($confirmar_interes_closer && $lead->usa_experiencia_demo_nueva()
            && in_array((string) $lead->status, ['demo_realizada', 'demo_en_curso', 'demo_pendiente_de_terminar'], true)) {
            if (! $lead->demo_terminada_confirmada) {
                $lead->demo_terminada_confirmada    = true;
                $lead->demo_terminada_confirmada_at = AppTime::now();
                $notificar_fin_confirmado           = true;
            }

            $estado_raw            = 'closer_activo';
            $pipeline_status       = LeadPipelineStatus::ensure_exists($estado_raw);
            $estado                = $pipeline_status->slug;
            $suggested_lead_status = $estado !== $previous_status ? $estado : null;
            $lead->claude_auto_reply = false;

            Log::info('LeadAiService: el lead confirmó interés en la llamada con ' . self::NOMBRE_DEL_CLOSER . ' (confirmar_interes_closer).', [
                'lead_id'       => $lead->id,
                'status_previo' => $previous_status,
            ]);
        }

        /* Acción: el lead dice que no quiere avanzar con la llamada del closer (grupo 307,
         * prompt 03, dinámica nueva). Libera la reserva preventiva (si había) -- es el caso más
         * frecuente de reserva colgada comiéndole un hueco a Thomás.
         *
         * Desde el 17/10/2026 (misión flujo-lead-landing-closer, decisión de Lucas) YA NO prende
         * requiere_intervencion_humana ni apaga el agente: un "no, gracias" después de la demo no es
         * un caso para una persona, es un lead que queda en `demo_realizada` y lo retoman los
         * seguimientos automáticos. Hasta hoy cada descarte abría una tarea y apagaba el agente, y el
         * lead quedaba mudo. Queda el motivo en el hilo, como evento, para que se vea por qué.
         *
         * Válida desde los mismos tres estados que confirmar_interes_closer: «terminé, pero no me
         * interesa» llega con el lead todavía en demo_en_curso (el estado se aplica al enviar), y hasta
         * el 17/10/2026 ese descarte se ignoraba en silencio por exigir demo_realizada. */
        $descartar_llamada = ! empty($parsed['descartar_llamada_closer']);
        if ($descartar_llamada && $lead->usa_experiencia_demo_nueva()
            && in_array((string) $lead->status, ['demo_realizada', 'demo_en_curso', 'demo_pendiente_de_terminar'], true)) {
            $motivo_descarte = isset($parsed['motivo_descarte_llamada']) && trim((string) $parsed['motivo_descarte_llamada']) !== ''
                ? trim((string) $parsed['motivo_descarte_llamada'])
                : null;
            if ($motivo_descarte === null && is_array($parsed['descartar_llamada_closer']) && ! empty($parsed['descartar_llamada_closer']['motivo'])) {
                /* El contrato nuevo (plan §4.2) lo trae adentro: descartar_llamada_closer: {"motivo": "..."}. */
                $motivo_descarte = trim((string) $parsed['descartar_llamada_closer']['motivo']);
            }
            if ($motivo_descarte === null || $motivo_descarte === '') {
                $motivo_descarte = 'El lead no quiere avanzar con la llamada con ' . self::NOMBRE_DEL_CLOSER . '.';
            }

            if (! empty($lead->closer_hold_event_id)) {
                $closer_hold_release_needed = true;
            }

            LeadMessage::create([
                'lead_id'               => $lead->id,
                'sender'                => 'sistema',
                'content'               => 'El lead no quiere avanzar con la llamada con ' . self::NOMBRE_DEL_CLOSER . '. Motivo: ' . $motivo_descarte,
                'status'                => 'enviado',
                'is_followup'           => false,
                'is_status_event'       => true,
                'requiere_verificacion' => false,
            ]);

            Log::info('LeadAiService: lead descartó la llamada con el closer; queda en demo_realizada.', [
                'lead_id' => $lead->id,
                'motivo'  => $motivo_descarte,
            ]);
        }

        /* --- Fin de acciones estructuradas --- */

        /* Acción: crear tarea de alerta si Claude detectó que se requiere intervención humana. */
        $requiere_intervencion = ! empty($parsed['requiere_intervencion_humana']);
        $motivo_intervencion   = isset($parsed['motivo_intervencion']) ? trim((string) $parsed['motivo_intervencion']) : '';

        if ($requiere_intervencion) {
            /* ¿Ya estaba escalado antes de este turno? Se lee ANTES de prender la marca: sin esto el aviso se repetiría en cada turno
             * escalado (el agente ya no se apaga al escalar, 29/11/2026). */
            /* Con motivo: la marca vieja (sin motivo, de hace meses) no cuenta como «ya escalado» (misma regla que la bandeja). */
            $ya_estaba_escalado = (bool) $lead->requiere_intervencion_humana && $lead->intervencion_motivo !== null;
            $motivo_anterior    = trim((string) $lead->intervencion_motivo);

            // Persistir la flag de intervención humana y desactivar respuesta automática de Claude.
            // Ambos campos se salvan en el único $lead->save() de más abajo.
            $lead->requiere_intervencion_humana = true;
            /* 🔴 29/11/2026 (Lucas, caso Omar): escalar un tema NO apaga al agente: sigue contestando el resto de la charla. Antes acá se
             * ponía claude_auto_reply = false y el lead quedaba mudo (6 mensajes sin respuesta). El motivo queda en el lead para la
             * bandeja (rojo y primero) y para el prompt del turno siguiente. */
            /* Un turno escalado sin motivo no pisa el motivo que el lead ya tenía. */
            $lead->intervencion_motivo          = mb_substr(
                $motivo_intervencion !== '' ? $motivo_intervencion : ($ya_estaba_escalado && $motivo_anterior !== '' ? $motivo_anterior : 'Claude detectó que esta conversación requiere revisión humana.'),
                0,
                255
            );

            /* 🔴 Misión martin-mensaje-puntos, ronda 3: el paquete retenido por no tener un mensaje utilizable ya creó su
             * tarea y avisó a las personas (notificaciones de la tarea) al GENERARSE, en
             * create_message_and_update_lead(), y dejó esta marca en pending_actions. Al aprobar el mensaje de espera NO se
             * crea otra tarea idéntica ni se vuelve a escalar: una sola tarea por mensaje retenido. Sin la marca
             * (derivaciones comunes) todo sigue como siempre. */
            $aviso_ya_dado = ! empty($parsed['tarea_de_intervencion_ya_creada']);

            if (! $aviso_ya_dado) {
                /* La tarea vive en su propio método porque este mismo bloque lo necesita también el
                 * freno por horario ya no disponible (frenar_por_horario_no_disponible()): ese camino
                 * marca el lead igual que este, y sin tarea el único aviso sería un toast en el
                 * navegador del admin que apretó aprobar. Extraído sin cambiarle el comportamiento. */
                $se_creo_la_tarea = $this->crear_tarea_de_intervencion_humana($lead, $motivo_intervencion, $ya_estaba_escalado);

                /* Notificar por WhatsApp a los admins suscritos a escalaciones de lead.
                 * Se ejecuta en bloque separado para que un fallo en WhatsApp no afecte
                 * el AdminTask ya creado ni el flujo principal del mensaje.
                 * 🔴 Sólo si la tarea es NUEVA: un lead que sigue escalado con su tarea abierta no vuelve a mandar push ni WhatsApp
                 * (el motivo nuevo ya se sumó a la tarea abierta). */
                try {
                    /* Web Push primero: llega al teléfono con el admin cerrado y no gasta plantilla.
                     * El WhatsApp queda como red de seguridad, solo para los admins que no tienen
                     * ningún device registrado. Ver EscalationPushNotificationService. */
                    $reparto_escalado = $se_creo_la_tarea
                        ? app(\App\Services\EscalationPushNotificationService::class)->notificar_lead($lead, $motivo_intervencion)
                        : ['sin_device' => []];

                    /* Por el contenedor (resuelve el WhatsappSendService igual que el `new` de antes) para que los tests puedan espiar el envío. */
                    $escalation_service = app(\App\Services\LeadEscalationWhatsappService::class);
                    /* Lista vacía = nadie a quien avisar (notify() devuelve [] sin consultar): es el caso de la escalada repetida. */
                    $escalation_notified = $escalation_service->notify($lead, $motivo_intervencion, $reparto_escalado['sin_device']);
                    if (! empty($escalation_notified)) {
                        $admin_notifications_log[] = ['evento' => 'Escalación a humano requerida', 'admins' => $escalation_notified];
                    }
                } catch (\Throwable $e) {
                    Log::error('LeadAiService: error al notificar escalación por WhatsApp.', [
                        'lead_id' => $lead->id,
                        'error'   => $e->getMessage(),
                    ]);
                }
            }
        }

        /*
         * REGLA DE NEGOCIO (1/7/2026, decisión de Lucas): desde que un lead entra a coordinar la
         * agenda de la demo hasta que llega a closer_activo, el mensaje que arma Claude requiere
         * revisión humana antes de salir — es el tramo de mayor riesgo (bugs de colisión de
         * horario y confusión de fecha, ver prompts 226/227) y de leads más valiosos. Esta regla
         * fue incondicional hasta el 1/9/2026: desde esa fecha depende del interruptor global de
         * Cuenta (ver bloque de abajo) — el flag por-lead requiere_verificacion_mensajes sigue
         * forzando siempre, sin excepción, sea cual sea el interruptor.
         * Se evalúa acá, al final de la función, sobre el $estado ya recalculado por todas las
         * inferencias conversacionales de arriba (confirmar_ingreso, confirmar_fin_demo,
         * marcar_no_ingreso, colisión/slot inválido) — es el valor que realmente termina
         * aplicándose al lead como suggested_lead_status al enviarse el mensaje, no el estado
         * crudo que sugirió Claude en un primer momento. closer_activo en adelante ya es 100%
         * manual (Thomás, el closer), no se toca acá.
         *
         * Cuando $for_approval es true, este bloque se salta: el paquete ya pasó por
         * requires_agendamiento_verification_gate() y fue aprobado por un humano, así que no
         * corresponde volver a marcarlo como pendiente de verificación (ver apply_pending_actions()).
         */
        /*
         * Regla de negocio (actualizada 15/7/2026, prompt 407): la verificación ya no depende de si
         * el lead salió de la "zona automática" por estado. Ahora la maneja el flag por-lead
         * requiere_verificacion_mensajes (toggle manual / auto-encendido al entrar al tramo de
         * agenda, ver Lead::booted, prompt 406), sumado al tramo de agenda propiamente dicho
         * (ESTADOS_REQUIEREN_SUPERVISION_AGENDAMIENTO), que forzaba verificación como respaldo del
         * gate de agendamiento SIEMPRE — hasta el 1/9/2026. Desde esa fecha (decisión explícita de
         * Lucas), ese respaldo por tramo también queda condicionado al interruptor global de
         * Cuenta (retencion_por_tramo_de_agenda_activa()): el flag por-lead sigue forzando siempre,
         * sin excepción, sea cual sea el interruptor.
         *
         * El flag por-lead va primero en el OR: es un atributo ya cargado en memoria, así que
         * cuando está prendido el corto-circuito evita el SELECT del getter del interruptor.
         */
        /*
         * 🔴 17/10/2026 (misión flujo-lead-landing-closer, D3 del plan): el respaldo mira el estado en
         * que el lead YA ESTÁ ($previous_status), no el que este paquete le sugiere ($estado). Hasta
         * hoy miraba $estado, y por eso el mensaje que llevaba a un lead de `calificado` a
         * `solicita_disponibilidad` —que el gate ya dejaba pasar— volvía a quedar retenido acá, con el
         * temporizador de 30 minutos. Es el mismo cambio que en requires_agendamiento_verification_gate()
         * y por el mismo motivo: hasta `solicita_disponibilidad` la respuesta es automática. Las
         * acciones de agenda que fuerzan un estado del tramo (agendar_demo, cancelar_demo) nunca llegan
         * acá sin pasar por el gate, así que el respaldo no las pierde.
         */
        /* 🔴 22/10/2026 (decisión de Lucas): el respaldo por tramo se sacó. Estar en el tramo con el
         * escudo apagado a mano ya no marca nada: solo lo marca el escudo prendido, y eso ya lo
         * resolvió el cálculo de `$req_verif` arriba (el_paquete_queda_retenido()). */

        /* Payload común a la creación (mensaje nuevo) y a la actualización in-place (aprobación
         * de un paquete diferido, ver $existing_message). calendar_snapshot: si esta llamada no
         * consultó disponibilidad de nuevo (por ejemplo al aprobar un agendar_demo ya resuelto),
         * conservar el snapshot que ya tenía el mensaje pendiente en vez de pisarlo con null. */
        /*
         * FIX (prompt 275): al aprobar un mensaje diferido, el estado del lead ya fue avanzado en la
         * creación del mensaje (ej. solicita_disponibilidad se aplica al toque en
         * create_pending_agendamiento_message). Recalcular suggested_lead_status contra ese estado ya
         * avanzado lo deja en null y borra el chip de cambio de estado que el mensaje mostró al crearse.
         * Cuando esto pasa (aprobación de un mensaje existente y el recálculo lo anularía), preservar el
         * valor que el mensaje ya tenía guardado.
         */
        /*
         * FIX (prompt 409): si el admin eligió a propósito un estado distinto al de Claude y ese
         * estado coincide con el actual del lead (suggested_lead_status quedó null = "no mover"), NO
         * restaurar el estado crudo de Claude. De lo contrario apply_suggested_pipeline_status() lo
         * re-aplicaría al enviar y pisaría la decisión del admin de conservar el estado.
         */
        if ($for_approval && $existing_message !== null
            && $suggested_lead_status === null
            && ! empty($existing_message->suggested_lead_status)
            && ! $agendar_descartado_por_slot_invalido
            && ! $admin_override_estado) {
            $suggested_lead_status = $existing_message->suggested_lead_status;
        }

        /* Registro de acciones ejecutadas por este mensaje, para mostrarlas en la burbuja una vez
         * aprobado/enviado (prompt 277). Se computa desde el mismo $parsed que se acaba de aplicar.
         * Se pasa $previous_status como "lead_status" de referencia para que el ítem "Cambiar estado"
         * refleje el cambio respecto al estado que el lead tenía ANTES de aplicar este mensaje. */
        /* Coherencia con el path correctivo de slot inválido: si el agendar se descartó, el
         * resumen no debe listar "Agendar demo" ni "Cambiar estado a Demo agendada" (que salían
         * del $parsed original de Claude). Se computa sobre una copia saneada que refleja lo que
         * realmente pasó: sin agendar_demo y con el estado neutro que se forzó. */
        $parsed_para_resumen = $parsed;
        if ($agendar_descartado_por_slot_invalido) {
            unset($parsed_para_resumen['agendar_demo']);
            $parsed_para_resumen['estado_sugerido'] = 'solicita_disponibilidad';
        }
        $applied_actions_summary = \App\Models\LeadMessage::build_actions_summary($parsed_para_resumen, $previous_status);
        if ($confirmar_fin_demo && in_array($previous_status, ['demo_en_curso', 'demo_pendiente_de_terminar'], true)) {
            $applied_actions_summary[] = 'Confirmar que terminó la demo';
        }

        $message_payload = [
            'lead_id'               => $lead->id,
            'sender'                => 'sistema',
            'content'               => $mensaje,
            'ai_reasoning'          => $razonamiento,
            /* Snapshot de eventos Google del closer al ofrecer disponibilidad (debug admin-spa). */
            'calendar_snapshot'     => $calendar_snapshot
                ? json_encode($calendar_snapshot, JSON_UNESCAPED_UNICODE)
                : ($existing_message ? $existing_message->calendar_snapshot : null),
            'suggested_lead_status'           => $suggested_lead_status,
            /* Marca en el mensaje si el agente confirmó ingreso/fin de demo en esta respuesta. */
            'marca_demo_ingreso_confirmado'   => $notificar_ingreso_confirmado,
            'marca_demo_terminada_confirmada' => $notificar_fin_confirmado,
            'status'                          => 'sugerido',
            'is_followup'           => $is_followup,
            'requiere_verificacion' => $req_verif,
            'sent_at'               => null,
            /* Acciones efectivamente aplicadas por este mensaje (prompt 277), persistidas para
             * seguir mostrándose en la burbuja aunque pending_actions ya se haya limpiado a null. */
            'applied_actions_summary' => ! empty($applied_actions_summary) ? $applied_actions_summary : null,
            /* Horarios que el TEXTO de este mensaje declara ofrecer (grupo 306, prompt 04). A
             * diferencia de pending_actions, esto NO se limpia cuando el mensaje ya aplicó sus
             * acciones: el envío real sigue pasando por LeadSuggestionSendService::send_suggestion(),
             * que revalida este campo justo antes de mandar por WhatsApp. */
            'horarios_ofrecidos'      => array_key_exists('horarios_ofrecidos', $parsed) ? $parsed['horarios_ofrecidos'] : null,
        ];

        if ($existing_message !== null) {
            /* Ya se aplicaron las acciones: limpiar pending_actions para que no vuelva a ofrecerse
             * (y para que la burbuja en admin-spa deje de mostrar el aviso de "acciones pendientes"). */
            $message_payload['pending_actions'] = null;
            $existing_message->update($message_payload);
            $msg = $existing_message;
        } else {
            $msg = LeadMessage::create($message_payload);
        }

        $lead->tiene_sugerencia_pendiente = true;

        if ($is_followup) {
            $lead->requiere_seguimiento     = true;
            /* Alerta en tabla de leads hasta que el setter abra la pestaña de conversación. */
            $lead->tiene_seguimiento_sin_ver = true;
        }

        /* Único save del lead: consolida nombre, email, demo y flags de sugerencia. */
        $lead->save();

        /*
         * Operaciones de Google Calendar del closer: se ejecutan después del save() para que
         * los campos de demo (demo_date, demo_start_time, etc.) estén ya persistidos en BD.
         * Son best-effort: si fallan, no rompen el flujo de agendamiento.
         *
         * Cuatro escenarios posibles:
         *   1. Solo cancelar_demo sin agendar_demo: eliminar el evento existente.
         *   2. cancelar_demo + agendar_demo (reagendado): eliminar el viejo y crear el nuevo.
         *   3. Solo agendar_demo (primer agendado): crear el evento nuevo.
         *   4. Reserva preventiva del closer (grupo 306, prompt 05, dinámica nueva) a liberar por
         *      cancelación/reagendado o por no-ingreso — independiente de los tres de arriba.
         */
        if ($google_event_delete_needed || $google_event_create_needed || $closer_hold_release_needed || $closer_hold_mark_demo_en_curso_needed) {
            try {
                $google_oauth_service = app(GoogleCalendarOAuthService::class);
                $google_event_service = new CloserGoogleCalendarEventService(
                    $google_oauth_service,
                    new CloserGoogleCalendarBusyService($google_oauth_service)
                );

                if ($google_event_delete_needed) {
                    // Eliminar el evento anterior usando el ID guardado antes de limpiar el lead.
                    // (google_event_id ya está null en el lead por lo que pasamos el ID guardado).
                    $google_event_service->delete_event_by_id(
                        $google_event_id_anterior,
                        $google_event_demo_date_anterior
                    );
                }

                if ($closer_hold_release_needed) {
                    // Lead fresco: closer_hold_event_id todavía está cargado en la base (no se
                    // limpió en memoria arriba), release_hold_for_lead() lo borra y persiste.
                    // $closer_hold_demo_date_anterior cubre el caso cancelación/reagendado, donde
                    // demo_date ya está en null en ese lead fresco.
                    $google_event_service->release_hold_for_lead($lead->fresh(), $closer_hold_demo_date_anterior);
                }

                if ($closer_hold_mark_demo_en_curso_needed) {
                    /* Gate por dinámica (grupo 306, prompt 07): los leads de la dinámica actual
                     * nunca tienen reserva preventiva (create_hold_for_lead() solo corre para
                     * demo_experiencia = nueva) -- mark_hold_as_demo_en_curso() ya es un no-op sin
                     * closer_hold_event_id, pero el gate explícito documenta la intención y evita
                     * un fresh() + llamada de más para el caso más común (dinámica actual). */
                    $lead_fresco_ingreso = $lead->fresh();
                    if ($lead_fresco_ingreso->usa_experiencia_demo_nueva()) {
                        $google_event_service->mark_hold_as_demo_en_curso($lead_fresco_ingreso);
                    }
                }

                if ($google_event_create_needed) {
                    /* Gate por dinámica (grupo 306, prompt 05): en la dinámica nueva el closer no
                     * participa de la decisión de cuándo se hace la demo, así que no se le crea
                     * una llamada confirmada con invitación — solo una reserva preventiva
                     * condicional (create_hold_for_lead()). La dinámica actual sigue exactamente
                     * igual que siempre. */
                    $lead_fresco = $lead->fresh();
                    if ($lead_fresco->usa_experiencia_demo_nueva()) {
                        $google_event_service->create_hold_for_lead($lead_fresco);
                    } else {
                        // Crear el nuevo evento usando el lead fresco con los datos de demo persistidos.
                        $google_event_service->create_event_for_lead($lead_fresco);
                    }
                }
            } catch (\Throwable $e) {
                Log::error('LeadAiService: error en operaciones de Google Calendar del closer.', [
                    'lead_id' => $lead->id,
                    'error'   => $e->getMessage(),
                ]);
            }
        }

        /*
         * Coordinación de la llamada del closer (grupo 307, prompt 03): promueve la reserva
         * preventiva a llamada real, o crea un evento nuevo en el horario que el lead confirmó, y
         * crea (o reutiliza, idempotencia) la LeadCall correspondiente. Después del save() del
         * lead por el mismo motivo que el resto de las operaciones de Google Calendar de arriba:
         * necesita demo_date/demo_start_time ya persistidos para calcular el rango del hold.
         */
        if ($closer_call_agendar_needed) {
            try {
                $lead_fresco_llamada = $lead->fresh();

                $google_oauth_service_llamada = app(GoogleCalendarOAuthService::class);
                $google_event_service_llamada = new CloserGoogleCalendarEventService(
                    $google_oauth_service_llamada,
                    new CloserGoogleCalendarBusyService($google_oauth_service_llamada)
                );

                if ($closer_call_promover_hold) {
                    $resultado_evento_llamada = $google_event_service_llamada->promote_hold_to_call($lead_fresco_llamada);
                } else {
                    /* No hay reserva vigente para este horario: liberar la vieja si existía (si
                     * no, le queda un bloqueo fantasma a Thomás comiéndole un hueco) y crear el
                     * evento en el horario que el lead confirmó. */
                    if (! empty($lead_fresco_llamada->closer_hold_event_id)) {
                        $google_event_service_llamada->release_hold_for_lead($lead_fresco_llamada);
                    }

                    $duracion_llamada_closer = LeadDemoSettings::get_duracion_llamada_closer_minutos();
                    $evento_fin_llamada      = $closer_call_inicio_confirmado->copy()->addMinutes($duracion_llamada_closer);

                    $resultado_evento_llamada = $google_event_service_llamada->create_call_event_at(
                        $lead_fresco_llamada->fresh(),
                        $closer_call_inicio_confirmado,
                        $evento_fin_llamada
                    );
                }

                /* Best-effort, igual que LeadCallService::create_new_call_now(): si Google falló,
                 * la LeadCall igual se crea (sin meet_url/google_event_id) para que quede
                 * registrada la intención de llamada; no se pierde el agendamiento por un fallo
                 * de la API externa. */
                $call_service_llamada = app(\App\Services\LeadCallService::class);
                $call_service_llamada->schedule_closer_call(
                    $lead_fresco_llamada,
                    $closer_call_inicio_confirmado,
                    $resultado_evento_llamada['google_event_id'] ?? null,
                    $resultado_evento_llamada['meet_url'] ?? null
                );

                $notificar_llamada_agendada = true;

                Log::channel('disponibilidad')->info(
                    '[CLOSER_AGENDA] Llamada del closer coordinada por el agente.',
                    [
                        'lead_id'   => $lead->id,
                        'inicio'    => $closer_call_inicio_confirmado->toDateTimeString(),
                        'promovido' => $closer_call_promover_hold,
                    ]
                );
            } catch (\Throwable $e) {
                Log::error('LeadAiService: error al coordinar la llamada del closer.', [
                    'lead_id' => $lead->id,
                    'error'   => $e->getMessage(),
                ]);
            }
        }

        /*
         * Notificaciones WhatsApp a admins del ciclo de demo.
         * Se disparan después del save() para que los timestamps (_at) ya estén persistidos.
         * Cada bloque es independiente: un fallo en uno no afecta a los demás.
         */
        if ($notificar_ingreso_confirmado) {
            try {
                $ciclo_service = new \App\Services\DemoCicloAdminNotificationService(
                    new \App\Services\WhatsappSendService()
                );
                $ingreso_notified = $ciclo_service->notify_ingreso_confirmado($lead->fresh());
                if (! empty($ingreso_notified)) {
                    $admin_notifications_log[] = ['evento' => 'Ingreso a demo confirmado', 'admins' => $ingreso_notified];
                }
            } catch (\Throwable $e) {
                Log::error('LeadAiService: error al notificar ingreso_confirmado a admins.', [
                    'lead_id' => $lead->id,
                    'error'   => $e->getMessage(),
                ]);
            }
        }

        if ($notificar_fin_confirmado) {
            try {
                $ciclo_service = new \App\Services\DemoCicloAdminNotificationService(
                    new \App\Services\WhatsappSendService()
                );
                $fin_notified = $ciclo_service->notify_fin_confirmado($lead->fresh());
                if (! empty($fin_notified)) {
                    $admin_notifications_log[] = ['evento' => 'Fin de demo confirmado', 'admins' => $fin_notified];
                }
            } catch (\Throwable $e) {
                Log::error('LeadAiService: error al notificar fin_confirmado a admins.', [
                    'lead_id' => $lead->id,
                    'error'   => $e->getMessage(),
                ]);
            }
        }

        if ($notificar_no_ingreso) {
            try {
                $ciclo_service = new \App\Services\DemoCicloAdminNotificationService(
                    new \App\Services\WhatsappSendService()
                );
                $no_ingreso_notified = $ciclo_service->notify_no_ingreso($lead->fresh(), 'el lead indicó que no podía ingresar');
                if (! empty($no_ingreso_notified)) {
                    $admin_notifications_log[] = ['evento' => 'Lead no pudo ingresar a la demo', 'admins' => $no_ingreso_notified];
                }
            } catch (\Throwable $e) {
                Log::error('LeadAiService: error al notificar no_ingreso a admins.', [
                    'lead_id' => $lead->id,
                    'error'   => $e->getMessage(),
                ]);
            }
        }

        if ($notificar_llamada_agendada) {
            /* Notificar a Thomás por los mismos canales que ya se usan para el escalado a
             * humano (grupo 307, prompt 03) -- no hay un canal específico de "llamada agendada",
             * y este es exactamente ese caso: el lead pasa a manos del closer. */
            try {
                $escalation_service_llamada = new \App\Services\LeadEscalationWhatsappService(
                    new \App\Services\WhatsappSendService()
                );
                $llamada_notified = $escalation_service_llamada->notify(
                    $lead->fresh(),
                    'El lead confirmó la llamada post-demo. Revisá el calendario para coordinarla.'
                );
                if (! empty($llamada_notified)) {
                    $admin_notifications_log[] = ['evento' => 'Llamada con el closer agendada', 'admins' => $llamada_notified];
                }
            } catch (\Throwable $e) {
                Log::error('LeadAiService: error al notificar llamada agendada al closer.', [
                    'lead_id' => $lead->id,
                    'error'   => $e->getMessage(),
                ]);
            }
        }

        /*
         * Disparar Mail 1 (videos + acceso a la demo) en dos casos:
         *   1. $email_nuevo: primera vez que el lead da su email — comportamiento original.
         *   2. FIX (1/7/2026): $es_reagendado y el lead ya tiene email cargado — antes esto NO
         *      reenviaba el mail (solo se reenviaba el email_nuevo), mientras que el evento de
         *      Google Calendar SÍ se recreaba con el horario nuevo. El lead quedaba con un
         *      invite de Calendar actualizado y el mail de la demo desactualizado/perdido.
         *
         * FIX (prompt 251, 3/7/2026): ninguno de los dos casos alcanza por sí solo — además
         * se exige $demo_confirmada_este_turno (ver flag más arriba). Sin esto, un
         * guardar_email suelto (sin agendar_demo validado en el mismo turno, ej. un dato
         * raro colado en el historial) disparaba el mail con datos de acceso a una demo que
         * no existía. Con reagendado, evita el mismo problema si Claude cancela
         * (cancelar_demo) sin coordinar el horario nuevo en la misma respuesta.
         */
        /*
         * FIX (hueco #3, 6/7/2026, prompt 267): $demo_confirmada_este_turno (prompt 251) solo es
         * true cuando agendar_demo se valida EN ESTE MISMO turno. Eso dejaba un hueco: si la demo
         * ya había quedado agendada en un turno anterior y el email llega recién ahora (turno
         * distinto, sin agendar_demo en el $parsed actual), el mail nunca se disparaba porque
         * $demo_confirmada_este_turno quedaba en false — el caso del lead #3. Se agrega
         * $lead_ya_agendado como fuente alternativa: si el lead ya está en demo_agendada o una
         * etapa posterior del ciclo de demo, hay un slot confirmado real (de este turno o de uno
         * anterior) y el mail puede salir igual. No reemplaza $demo_confirmada_este_turno: ambas
         * protegen contra el caso original (guardar_email suelto sin ningún slot confirmado, ni
         * ahora ni antes).
         */
        $lead_ya_agendado = in_array((string) $lead->status, [
            'demo_agendada',
            'demo_pendiente_de_ingreso',
            'demo_en_curso',
            'demo_pendiente_de_terminar',
        ], true);
        $demo_lista_para_mail  = $demo_confirmada_este_turno || $lead_ya_agendado;
        /*
         * FIX (prompt 320): `enviar_mail_demo` es una flag del paquete efectivo de acciones
         * (viene de final_actions del admin al aprobar). Si no está presente (flujos viejos, o
         * ejecución automática sin aprobación editada), se comporta como hoy: enviar siempre que
         * corresponda. Si el admin la puso en false, se suprime el Mail 1 aunque el resto de las
         * condiciones (demo lista + email nuevo/reagendado) se cumplan.
         */
        $enviar_mail_demo_flag = array_key_exists('enviar_mail_demo', $parsed) ? (bool) $parsed['enviar_mail_demo'] : true;
        /*
         * FIX (prompt 411): permitir que el check "enviar Mail 1" FUERCE el envío, no solo lo suprima.
         * Antes $enviar_mail_demo_flag solo entraba como `&& $flag` sobre un disparo que exigía
         * $email_nuevo o reagendado; si el lead ya tenía el email cargado y se agendaba la demo desde
         * el panel, tildar el check no mandaba nada. Ahora, SOLO en aprobación humana ($for_approval,
         * para no cambiar el flujo automático de Claude), con el check en true, demo lista, email
         * cargado y el Mail 1 todavía no enviado (demo_mail_sent_at vacío), se dispara igual. La
         * guardia de demo_mail_sent_at evita reenvíos accidentales.
         */
        $mail_forzado_por_admin = $for_approval
            && array_key_exists('enviar_mail_demo', $parsed)
            && (bool) $parsed['enviar_mail_demo'] === true
            && $demo_lista_para_mail
            && ! empty($lead->email)
            && empty($lead->demo_mail_sent_at);
        /*
         * FIX (correctivo grupo 308/prompt 03): en la dinámica nueva el Mail 1 nunca sale -- manda
         * credenciales (usuario/contraseña de acceso) que en esta dinámica no existen, el acceso
         * es el link de la página inmersiva. Es una decisión del SERVIDOR, no del modelo: se
         * gatea la expresión entera (incluido $mail_forzado_por_admin) para que ni siquiera el
         * agente devolviendo enviar_mail_demo: true lo dispare. El reenvío manual explícito
         * (reenviar_mail_demo, grupo 212) queda AFUERA de este gate a propósito -- es la salida
         * de emergencia de Lucas, se resuelve más abajo, en su propio bloque.
         */
        $debe_enviar_mail_demo = ! $lead->usa_experiencia_demo_nueva() && (
            (
                $demo_lista_para_mail
                && ($email_nuevo || ($es_reagendado && ! empty($lead->email)))
                && $enviar_mail_demo_flag
            ) || $mail_forzado_por_admin
        );
        if ($debe_enviar_mail_demo) {
            try {
                $lead->loadMissing('demo');
                $mailable = \App\Mail\Helpers\LeadDemoMailHelper::build($lead);
                \Illuminate\Support\Facades\Mail::to($lead->email)->send($mailable);

                /* 🔴 Que `send()` no tire NO quiere decir que el mail salió. Si el servidor rechaza la casilla
                 * (550 en el RCPT TO) SwiftMailer no tira nada y la deja en `failures()`. Esta línea lo
                 * convierte en una excepción, que cae en el `catch` de abajo como cualquier otro fallo: sin
                 * `demo_mail_sent_at`, sin el evento "enviado" y con el motivo en `demo_mail_last_error`. Va
                 * ANTES de anotar el éxito, no después: con un rechazo anotado como enviado, el recordatorio
                 * de la demo le dice al lead "los accesos están en el mail que te mandamos". */
                RechazosDeCorreoHelper::fallar_si_hubo_rechazos();

                /* `demo_mail_last_error => null`: un envío que salió limpia el fallo de uno anterior. Sin
                 * esto, un mail que falló una vez y después salió dejaría la tarjeta del panel en "Fallido"
                 * para siempre (el SPA le da prioridad al error sobre la fecha de envío). */
                $lead->update(['demo_mail_sent_at' => AppTime::now(), 'demo_mail_last_error' => null]);
                Log::info('LeadAiService: Mail 1 enviado.', [
                    'lead_id'       => $lead->id,
                    'email'         => $lead->email,
                    'es_reagendado' => $es_reagendado,
                    'email_nuevo'   => $email_nuevo,
                ]);
                $admin_notifications_log[] = [
                    'evento' => $email_nuevo ? 'Mail de demo enviado' : 'Mail de demo reenviado (reagendado)',
                    'admins' => [],
                ];
            } catch (\Throwable $e) {
                Log::error('LeadAiService: error al enviar Mail 1.', [
                    'lead_id' => $lead->id,
                    'error'   => $e->getMessage(),
                ]);

                /* Antes este `catch` era SOLO el log de arriba: la ficha no se enteraba. Ahora deja el motivo
                 * en la ficha, un evento en el mensaje y la corrección de su resumen de acciones (ver
                 * `anotar_el_mail_que_no_salio()`). */
                $this->anotar_el_mail_que_no_salio($lead, $e, 'Mail de demo no enviado', $admin_notifications_log, $msg);
            }
        }

        /*
         * FIX (grupo 212, prompt 01, 24/7/2026 — bug real, lead #451): reenvío explícito del
         * Mail 1 a pedido del lead (ver build_demo_access_context() en build_user_content()). Es
         * un camino independiente del envío automático de arriba: ahí solo se manda en
         * agendamiento/reagendado, y una vez que demo_mail_sent_at ya está cargado no había forma
         * de reenviarlo desde la conversación. Acá SÍ se reenvía aunque demo_mail_sent_at ya esté
         * seteado, con una guardia anti-ráfaga de 5 minutos.
         */
        // Flag sugerida por Claude (o forzada por el admin vía final_actions/apply_pending_actions).
        $reenviar_mail_flag = ! empty($parsed['reenviar_mail_demo']);

        // Evitar el doble envío: si ya se mandó el Mail 1 en este mismo paquete (arriba), no reenviar de nuevo.
        // En la dinámica nueva no hay Mail 1: `reenviar_mail_demo` reenvía la carta de acceso, en el
        // bloque siguiente (misión demo-agendado-directo). Sin este gate, la exigencia de doc_number de
        // abajo mandaba a intervención humana a todo lead de la dinámica nueva que pidiera el mail.
        if ($reenviar_mail_flag && ! $debe_enviar_mail_demo && ! $lead->usa_experiencia_demo_nueva()) {
            // Datos mínimos indispensables para poder armar y mandar el mail sin romper el helper/blade.
            $tiene_datos_para_reenviar = ! empty($lead->email)
                && ! empty($lead->demo_id)
                && ! empty($lead->doc_number)
                && ! empty($lead->demo_date);

            if ($tiene_datos_para_reenviar) {
                // Guardia anti-ráfaga: si el Mail 1 se mandó hace menos de 5 minutos, no reenviar
                // (evita que dos mensajes seguidos del lead disparen dos mails idénticos).
                $reenviado_recientemente = $lead->demo_mail_sent_at
                    && $lead->demo_mail_sent_at->diffInMinutes(AppTime::now()) < 5;

                if ($reenviado_recientemente) {
                    Log::warning('LeadAiService: se pidió reenviar el Mail 1 pero se envió hace menos de 5 minutos, se omite.', [
                        'lead_id'           => $lead->id,
                        'demo_mail_sent_at' => optional($lead->demo_mail_sent_at)->toIso8601String(),
                    ]);
                } else {
                    try {
                        $lead->loadMissing('demo');
                        $mailable = \App\Mail\Helpers\LeadDemoMailHelper::build($lead);
                        \Illuminate\Support\Facades\Mail::to($lead->email)->send($mailable);

                        /* 🔴 Que `send()` no tire NO quiere decir que el mail salió (un 550 en el RCPT TO no
                         * tira nada): si el servidor rechazó la casilla esto tira, y el `catch` de abajo
                         * deja la fecha del envío ANTERIOR como estaba. Ver el primer bloque de Mail 1. */
                        RechazosDeCorreoHelper::fallar_si_hubo_rechazos();

                        $lead->update(['demo_mail_sent_at' => AppTime::now(), 'demo_mail_last_error' => null]);
                        Log::info('LeadAiService: Mail 1 reenviado a pedido del lead.', [
                            'lead_id' => $lead->id,
                            'email'   => $lead->email,
                        ]);
                        $admin_notifications_log[] = [
                            'evento' => 'Mail de demo reenviado (pedido del lead)',
                            'admins' => [],
                        ];
                    } catch (\Throwable $e) {
                        Log::error('LeadAiService: error al reenviar el Mail 1 a pedido del lead.', [
                            'lead_id' => $lead->id,
                            'error'   => $e->getMessage(),
                        ]);

                        $this->anotar_el_mail_que_no_salio($lead, $e, 'Mail de demo no enviado', $admin_notifications_log, $msg);
                    }
                }
            } else {
                // Faltan datos indispensables: no reenviar y derivar a intervención humana enumerando qué falta.
                $faltantes_reenvio = [];
                if (empty($lead->email)) {
                    $faltantes_reenvio[] = 'email';
                }
                if (empty($lead->demo_id)) {
                    $faltantes_reenvio[] = 'demo asignada';
                }
                if (empty($lead->doc_number)) {
                    $faltantes_reenvio[] = 'documento de prueba';
                }
                if (empty($lead->demo_date)) {
                    $faltantes_reenvio[] = 'fecha de demo';
                }

                Log::warning('LeadAiService: se pidió reenviar el Mail 1 pero faltan datos, se deriva a intervención humana.', [
                    'lead_id'   => $lead->id,
                    'faltantes' => $faltantes_reenvio,
                ]);

                /* Mismo mecanismo que ya usa el archivo para setear esta flag desde $parsed (ver
                 * guardar_email sin agendar_demo, más arriba en este método). El bloque que crea
                 * la AdminTask de intervención humana ya corrió para este paquete antes de llegar
                 * acá, así que además de dejar la marca en $parsed (por consistencia/auditoría) se
                 * persiste directo sobre el lead para que quede efectivamente marcado. */
                $parsed['requiere_intervencion_humana'] = true;
                $parsed['motivo_intervencion'] = 'Se pidió reenviar el Mail 1 de demo pero faltan datos: '
                    . implode(', ', $faltantes_reenvio) . '.';
                $lead->update([
                    'requiere_intervencion_humana' => true,
                    'intervencion_motivo'          => mb_substr((string) $parsed['motivo_intervencion'], 0, 255),
                    'claude_auto_reply'            => false,
                ]);
            }
        }

        /*
         * CARTA DE ACCESO por mail (dinámica nueva, misión demo-agendado-directo, 10/9/2026).
         * Es la "llave" que Lucas pidió: el lead recibe por WhatsApp los links de su página y de
         * la tienda demo, y por mail los mismos dos accesos como botones, para abrirlos desde la
         * computadora. Sale en tres situaciones, todas con la demo YA asignada:
         *
         *   1. Al asignar la demo directa, si ya teníamos el email (y el admin no apagó el mail).
         *   2. Cuando el email llega después (guardar_email suelto, que en esta dinámica es el
         *      camino normal: se pide en el mismo mensaje que lleva el link).
         *   3. A pedido del lead (reenviar_mail_demo), con la misma guardia anti-ráfaga de 5
         *      minutos que el Mail 1.
         *
         * `demo_mail_sent_at` es la marca de "ya salió", compartida con el Mail 1 sin conflicto:
         * en esta dinámica el Mail 1 nunca sale (ver $debe_enviar_mail_demo).
         */
        if ($lead->usa_experiencia_demo_nueva()) {
            $lead_con_demo_asignada = ! empty($lead->demo_id) && in_array((string) $lead->status, [
                'demo_agendada',
                'demo_pendiente_de_ingreso',
                'demo_en_curso',
                'demo_pendiente_de_terminar',
            ], true);
            $carta_ya_enviada = ! empty($lead->demo_mail_sent_at);

            /* Al asignar: si no salió nunca, o si la instancia cambió (la carta vieja apunta a otra
             * tienda). Con email nuevo: siempre que el admin no haya apagado el mail — un email
             * CORREGIDO en aprobación también cuenta como nuevo, y la carta anterior fue a una
             * casilla equivocada. Reenvío a pedido: con la guardia anti-ráfaga de 5 minutos. */
            /* Cambió la INSTANCIA: la carta vieja apunta a otra tienda y manda siempre otra. Cambió solo el TURNO
             * (misma instancia, otra hora): manda otra, pero con la guardia anti-ráfaga de 5 minutos, para que un
             * doble `agendar_demo` (el modelo que repite, una doble aprobación) no mande dos cartas con horas
             * distintas. La PRIMERA carta nunca se frena. */
            $carta_reciente        = $lead->demo_mail_sent_at && $lead->demo_mail_sent_at->diffInMinutes(AppTime::now()) < 5;
            $carta_por_asignacion  = $demo_confirmada_este_turno && $enviar_mail_demo_flag
                && (! $carta_ya_enviada
                    || $demo_directa_cambio_de_instancia
                    || ($demo_directa_cambio_de_turno && ! $carta_reciente));
            $carta_por_email_nuevo = $email_nuevo && $enviar_mail_demo_flag;
            $carta_por_reenvio     = $reenviar_mail_flag
                && ! ($lead->demo_mail_sent_at && $lead->demo_mail_sent_at->diffInMinutes(AppTime::now()) < 5);

            if ($lead_con_demo_asignada && ! empty($lead->email)
                && ($carta_por_asignacion || $carta_por_email_nuevo || $carta_por_reenvio)) {
                try {
                    /* load() y no loadMissing(): el contexto pudo dejar la relación cargada como
                     * null cuando el lead todavía no tenía demo, y loadMissing() no la recarga. */
                    $lead->load('demo');
                    $carta = \App\Mail\Helpers\LeadDemoAccesoMailHelper::build($lead);
                    \Illuminate\Support\Facades\Mail::to($lead->email)->send($carta);

                    /* 🔴 Que `send()` no tire NO quiere decir que el mail salió (un 550 en el RCPT TO no tira
                     * nada): si el servidor rechazó la casilla esto tira, y el `catch` de abajo deja
                     * `demo_mail_sent_at` como estaba. Acá pesa más que en cualquier otro lado: esa marca decide
                     * `$carta_ya_enviada` (más arriba), la guardia anti-ráfaga, el contexto que ve el agente
                     * ("Carta de acceso por mail: ya enviada") y el texto del recordatorio de la demo. */
                    RechazosDeCorreoHelper::fallar_si_hubo_rechazos();

                    $lead->update(['demo_mail_sent_at' => AppTime::now(), 'demo_mail_last_error' => null]);

                    $motivo_carta = $carta_por_reenvio && ! $carta_por_asignacion && ! $carta_por_email_nuevo
                        ? 'Carta de acceso reenviada (pedido del lead)'
                        : 'Carta de acceso enviada';
                    Log::info('LeadAiService: carta de acceso a la demo enviada.', [
                        'lead_id' => $lead->id,
                        'email'   => $lead->email,
                        'motivo'  => $motivo_carta,
                    ]);
                    $admin_notifications_log[] = ['evento' => $motivo_carta, 'admins' => []];
                } catch (\Throwable $e) {
                    Log::error('LeadAiService: error al enviar la carta de acceso a la demo.', [
                        'lead_id' => $lead->id,
                        'error'   => $e->getMessage(),
                    ]);

                    $this->anotar_el_mail_que_no_salio($lead, $e, 'Carta de acceso no enviada', $admin_notifications_log, $msg);
                }
            } elseif ($reenviar_mail_flag) {
                /* Sin correo, o sin demo asignada (estado fuera del ciclo): no hay nada que
                 * reenviar. El agente tiene que pedir el mail u ofrecer la demo de nuevo. Queda
                 * logueado, sin intervención (no es un error). */
                Log::info('LeadAiService: se pidió la carta de acceso pero no se puede mandar.', [
                    'lead_id'    => $lead->id,
                    'tiene_email' => ! empty($lead->email),
                    'status'     => (string) $lead->status,
                    'demo_id'    => $lead->demo_id,
                ]);
            }
        }

        /*
         * Notificar cuando la sugerencia requiere verificación manual. Dos motivos posibles,
         * dos servicios distintos (ver prompt 230):
         *   - Agendamiento: el lead está en el tramo solicita_disponibilidad..demo_pendiente_de_terminar
         *     (regla de negocio forzada más arriba en este método cuando el interruptor global de
         *     Cuenta está prendido, no un error). Push siempre + WhatsApp opcional vía
         *     notify_verificacion_agendamiento_whatsapp.
         *   - Error: cualquier otro caso (ej. fallback de disponibilidad). WhatsApp vía el flag
         *     viejo notify_verificacion_whatsapp, comportamiento sin cambios.
         */
        if ($req_verif) {
            try {
                if (in_array($estado, self::ESTADOS_REQUIEREN_SUPERVISION_AGENDAMIENTO, true)) {
                    $agendamiento_service = new \App\Services\LeadVerificacionAgendamientoNotificationService(
                        new \App\Services\WhatsappSendService()
                    );
                    $verif_notified = $agendamiento_service->notify($lead->fresh(), $msg);
                    $evento_label   = 'Requiere verificación (coordinando agenda)';

                    /* Sonido en el navegador para admins con la pestaña abierta (canal aparte del push/WhatsApp). */
                    event(new \App\Events\LeadVerificacionAgendamientoAlert($lead->fresh(), $msg));
                } else {
                    $verificacion_service = new \App\Services\LeadVerificacionWhatsappService(
                        new \App\Services\WhatsappSendService()
                    );
                    $verif_notified = $verificacion_service->notify($lead->fresh(), $msg);
                    $evento_label   = 'Requiere verificación humana';
                }
                if (! empty($verif_notified)) {
                    $admin_notifications_log[] = ['evento' => $evento_label, 'admins' => $verif_notified];
                }
            } catch (\Throwable $e) {
                Log::error('LeadAiService: error al notificar verificacion pendiente.', [
                    'lead_id'    => $lead->id,
                    'message_id' => $msg->id,
                    'error'      => $e->getMessage(),
                ]);
            }
        }

        /* Persistir el resumen de notificaciones a admins disparadas por este mensaje, si hubo alguna. */
        if (! empty($admin_notifications_log)) {
            $msg->update(['admin_notifications' => $admin_notifications_log]);
        }

        /* Programar auto-envío antes del broadcast: el payload Pusher debe incluir ai_auto_send_at.
         * Si $for_approval es true, LeadSuggestionSendService::send_suggestion() ya va a enviar el
         * mensaje a continuación en el mismo request: programar un timer acá sería redundante. */
        if (! $for_approval) {
            (new LeadAiSuggestionAutoSendScheduler())->schedule_for_suggested_message($msg);
            $msg = $msg->fresh();
        }

        // Notificar a admin-spa vía socket para actualizar la fila del lead en tiempo real.
        LeadSuggestionCreated::dispatch($lead->id);
        LeadBroadcastService::emit_conversation_updated((int) $lead->id, (int) $msg->id);

        return $msg;
    }

    /**
     * Deja anotado que un mail al lead NO salió: el motivo en la ficha y un evento en el mensaje.
     *
     * Lo llaman los `catch` de los tres envíos de mail de `apply_parsed_response()` (el Mail 1 automático o
     * forzado por el admin, el Mail 1 reenviado a pedido del lead y la carta de acceso). Hasta la misión
     * mails-a-leads-rechazados-por-smtp (6/10/2026) esos `catch` eran SOLO un `Log::error`: la ficha no se
     * enteraba y quedaba en "Pendiente" sin explicación. Y el rechazo del servidor ni siquiera llegaba al
     * `catch`, porque SwiftMailer no tira cuando contesta 550 (ver `RechazosDeCorreoHelper`).
     *
     * Qué deja:
     *   - `demo_mail_last_error` = el mensaje de la falla. Para un rechazo es el motivo fijo de
     *     `MailRechazadoPorElServidorException` (sin la casilla); para cualquier otra falla, lo que tiró el
     *     envío. El SPA lo lee y pinta la tarjeta del mail en "Fallido".
     *   - Un evento en `admin_notifications` del mensaje ("<mail> no enviado: ...") con `admins` vacío, igual
     *     que los de "enviado". 🔴 OJO: la burbuja del panel NO dibuja los eventos con `admins` vacío
     *     (`admin_notifications_parsed`, en `MessageBubble.vue`, los filtra), ni los de "enviado" ni este: queda
     *     como dato del mensaje (API y base), no como algo que se vea en pantalla. Lo que SÍ se ve es la tarjeta
     *     "Fallido" y el resumen de acciones corregido (el punto que sigue).
     *   - La línea "Enviar mail de acceso a la demo a <casilla>" del resumen de "acciones ejecutadas" del mensaje
     *     (`applied_actions_summary`) se reemplaza por "No se pudo enviar el mail de acceso a la demo". Ese resumen
     *     se arma con el paquete de acciones ANTES de mandar nada y se guarda con el mensaje, así que sin esto la
     *     burbuja seguía mostrando, con su tilde, que el mail se mandó (y la casilla entera) aunque el servidor lo
     *     hubiera rechazado: el mismo "enviado" que no es, en otra pantalla. Ver
     *     `corregir_el_resumen_del_mail_que_no_salio()`.
     *   - 🔴 **`demo_mail_sent_at` NO se toca**: si ya había salido un mail antes, esa fecha sigue siendo verdad.
     *
     * Se anota CUALQUIER falla del envío y no solo el rechazo: es el mismo `catch`, y una ficha que dice
     * "Pendiente" cuando el SMTP no respondió es tan engañosa como una que dice "Exitoso" cuando lo rechazó.
     *
     * 🔴 **Tiene su propio `try/catch` que loguea y traga, y no es defensividad de más.** Quien llama es un
     * `catch` que hoy no puede romper el flujo de la IA (es solo un log), y este método no puede empezar a
     * poder. Si anotar el fallo tirara —la base caída justo ahí—, la excepción subiría hasta
     * `apply_pending_actions()` y el admin vería un 500 al aprobar un paquete cuyo mail ni siquiera era lo
     * importante: el mensaje, el estado y la demo ya están aplicados. Por la misma razón el evento se arma
     * ANTES de tocar la base: si la ficha no se puede escribir, el evento igual llega al mensaje.
     *
     * No cambia nada de lo que se le manda al lead ni a quién, no toca el prompt ni el contexto del agente
     * y no escala el caso a intervención humana (sería una regla de negocio nueva).
     *
     * @param Lead                             $lead                    Lead al que no le llegó el mail.
     * @param \Throwable                       $falla                   Lo que tiró el envío, o `MailRechazadoPorElServidorException`
     *                                                                  si el servidor rechazó la casilla.
     * @param string                           $titulo_del_evento       El nombre del mail con su participio, tal como se titula el evento:
     *                                                                  `Mail de demo no enviado` o `Carta de acceso no enviada`. Va completo
     *                                                                  y no se arma acá porque el participio concuerda con el nombre (los de
     *                                                                  éxito ya dicen "Mail de demo enviado" y "Carta de acceso enviada").
     * @param array<int, array<string, mixed>> $admin_notifications_log Los eventos del mensaje, por referencia: acá se agrega el de fallo.
     * @param LeadMessage|null                 $mensaje                 El mensaje cuyo resumen de acciones hay que corregir. Opcional: sin él
     *                                                                  se anota todo lo demás y el resumen queda como estaba.
     *
     * @return void
     */
    private function anotar_el_mail_que_no_salio(Lead $lead, \Throwable $falla, string $titulo_del_evento, array &$admin_notifications_log, ?LeadMessage $mensaje = null): void
    {
        try {
            // Qué pasó, para que el evento distinga "el servidor no aceptó la casilla" de "no se pudo ni mandar".
            $fue_rechazo = $falla instanceof MailRechazadoPorElServidorException;

            $admin_notifications_log[] = [
                'evento' => $titulo_del_evento . ': ' . ($fue_rechazo ? 'el servidor de correo rechazó la casilla' : 'falló el envío'),
                'admins' => [],
            ];

            $lead->update(['demo_mail_last_error' => $falla->getMessage()]);

            // Lo último, y por eso lo menos importante: el motivo en la ficha y el evento ya quedaron anotados.
            if ($mensaje !== null) {
                $this->corregir_el_resumen_del_mail_que_no_salio($mensaje, $fue_rechazo);
            }
        } catch (\Throwable $segunda_falla) {
            Log::error('LeadAiService: no se pudo anotar que el mail al lead no salió.', [
                'lead_id' => $lead->id,
                'error'   => $segunda_falla->getMessage(),
            ]);
        }
    }

    /**
     * Reemplaza, en el resumen de "acciones ejecutadas" de un mensaje, la línea que dice que se manda el mail de
     * acceso a la demo cuando ese mail NO salió.
     *
     * 🔴 **Por qué existe.** `LeadMessage::build_actions_summary()` arma esas líneas a partir del paquete de acciones
     * y `apply_parsed_response()` las guarda con el mensaje ANTES de mandar ningún mail. Si el paquete trae
     * `guardar_email` (el camino normal de la dinámica nueva: el lead pasa su casilla después de recibir los
     * links), el resumen dice "Enviar mail de acceso a la demo a <casilla>" y la burbuja del panel lo muestra bajo
     * "Acciones ejecutadas" con su tilde. Con un mail que el servidor rechazó, la tarjeta de la ficha decía
     * "Fallido" y la conversación decía, con tilde, que se había mandado, y encima repetía la casilla entera: el
     * mismo "enviado" falso, en otra pantalla. Lo encontró el chequeo independiente de la misión
     * mails-a-leads-rechazados-por-smtp (6/10/2026): el relevamiento de "qué hace el resto del flujo con un
     * enviado" había mirado las marcas `*_mail_sent_at` pero no este resumen.
     *
     * Se reemplaza la línea (no se borra) para que quien lee la conversación vea que se intentó y que no salió, y
     * la nueva no lleva la casilla. Las demás líneas del resumen no se tocan. Si el mensaje no tiene esa línea
     * (no había `guardar_email` en el paquete) no hace nada.
     *
     * @param LeadMessage $mensaje      Mensaje cuyo resumen se corrige.
     * @param bool        $fue_rechazo  true si el servidor rechazó la casilla; false si el envío falló por otra causa.
     *
     * @return void
     */
    private function corregir_el_resumen_del_mail_que_no_salio(LeadMessage $mensaje, bool $fue_rechazo): void
    {
        // El resumen es un array de textos (cast del modelo); sin resumen no hay nada que corregir.
        $resumen = $mensaje->applied_actions_summary;

        if (! is_array($resumen)) {
            return;
        }

        $se_corrigio = false;

        foreach ($resumen as $posicion => $linea) {
            // `strpos(...) === 0` y no `str_starts_with()`: admin-api corre PHP 7.4.
            if (is_string($linea) && strpos($linea, self::PREFIJO_RESUMEN_MAIL_DE_ACCESO) === 0) {
                $resumen[$posicion] = 'No se pudo enviar el mail de acceso a la demo'
                    . ($fue_rechazo ? ' (el servidor de correo rechazó la casilla)' : '');
                $se_corrigio = true;
            }
        }

        if ($se_corrigio) {
            $mensaje->update(['applied_actions_summary' => $resumen]);
        }
    }

    /**
     * Normaliza una hora suelta a "HH:MM", o '' si no es legible.
     *
     * Es la MISMA regex tolerante que usan descartar_agendamiento_fuera_de_slots(),
     * revalidar_horarios_ofrecidos() y LeadMessage::horarios_ofrecidos_cubren(): tolera "9:05",
     * " 09:05 " y "17:15:00". Existe para poder comparar dos horas sin repetir el patrón ni
     * inventar una forma nueva de leerlas — comparar con === sobre el string crudo hace que
     * "17:15" y "17:15:00" sean horarios distintos, que es un bug esperando.
     *
     * 🔴 Y VALIDA EL RANGO (00-23 / 00-59), igual que LeadMessage::normalizar_hora_ofrecida(), que
     * es el método que este imita. No es cosmético allá y no puede faltar acá: "25:99" o "99:99"
     * son "legibles" para el preg_match, y como todas las comparaciones de hora del archivo son
     * lexicográficas sobre "HH:MM", una hora basura gana contra cualquier hora real. Allá eso
     * ensanchaba el permiso para saltarse el margen (por eso se le agregó la validación); acá, hoy,
     * los dos llamadores sólo comparan igualdad y no rompe — pero copiar el helper SIN el fix deja
     * la variante vieja a mano para el próximo que lo reuse, que es cómo vuelve un agujero ya
     * cerrado. Una hora fuera de rango es ilegible ('').
     *
     * @param string $hora
     *
     * @return string "HH:MM", o '' si no se pudo leer o está fuera de rango.
     */
    private function normalizar_hhmm_tolerante(string $hora): string
    {
        if (! preg_match('/(\d{1,2}):(\d{2})/', $hora, $m)) {
            return '';
        }

        $h = (int) $m[1];
        $i = (int) $m[2];
        if ($h < 0 || $h > 23 || $i < 0 || $i > 59) {
            return '';
        }

        return str_pad($m[1], 2, '0', STR_PAD_LEFT) . ':' . $m[2];
    }

    /**
     * Extrae la fecha "Y-m-d" de un string, o '' si no la tiene.
     *
     * Mismo criterio de sufijo que ya usa el archivo para leer las claves de fecha del JSON de
     * disponibilidad ("martes 2026-08-25"), y que tolera un "2026-08-25T00:00:00".
     *
     * @param string $fecha
     *
     * @return string "Y-m-d" o ''.
     */
    private function normalizar_ymd_tolerante(string $fecha): string
    {
        if (! preg_match('/(\d{4}-\d{2}-\d{2})/', $fecha, $m)) {
            return '';
        }

        return $m[1];
    }

    /**
     * Convierte "HH:MM" (o "H:MM") a minutos desde medianoche, o null si no es una hora legible.
     *
     * Contraparte de format_minutes_to_hhmm(). Existe para que el clasificador del motivo y el
     * reagendado no repitan la misma regex tolerante que ya usa el resto del archivo.
     *
     * @param string $hora
     *
     * @return int|null
     */
    private function hhmm_a_minutos(string $hora): ?int
    {
        if (! preg_match('/^\s*(\d{1,2}):(\d{2})\s*$/', $hora, $m)) {
            return null;
        }

        $minutos = (int) $m[1] * 60 + (int) $m[2];

        return ($minutos < 0 || $minutos > self::FIN_DEL_DIA_MINUTOS) ? null : $minutos;
    }

    /**
     * Traduce a una frase en castellano llano POR QUÉ se descartó un horario, para que el prompt
     * correctivo pueda dárselo al modelo en vez de dejarlo inventar la causa.
     *
     * 🔴 Nunca devuelve "se ocupó". El sistema no puede distinguir hoy "lo tomó otro lead" de
     * "nunca fue un slot de la grilla" sin recalcular, y afirmarlo es exactamente el bug que Lucas
     * reportó el 25/8/2026 (lead Brisa: el horario había caído por el margen y el modelo escribió
     * "uh, justo se ocupó el de las 17:05"). Cuando no se sabe, la frase es descriptiva ("no figura
     * entre los disponibles") y el prompt le prohíbe explicar.
     *
     * El orden de evaluación va de la causa más específica a la más genérica: primero la fecha
     * pasada, después la fecha fuera de ventana, después la franja extendida, después el reloj (ya
     * arrancó / está demasiado cerca), después la instancia inválida, y recién al final las dos
     * descriptivas.
     *
     * @param Lead     $lead                Lead que está aceptando el horario (decide el margen).
     * @param string   $demo_date           Fecha pedida, en Y-m-d.
     * @param string   $demo_start          Horario pedido, en HH:MM.
     * @param string[] $slots_de_esa_fecha  Slots realmente disponibles para esa demo y fecha.
     * @param bool     $fecha_en_ventana    Si la fecha estaba dentro de la ventana consultada.
     * @param bool     $ventana_invalida    Si lo que falló fue la franja extendida, no la hora.
     * @param bool     $demo_id_invalido    Si la instancia pedida no existe en la grilla. La lista
     *                                      de slots viene vacía POR ESO, no porque no queden
     *                                      horarios: sin este dato las dos ramas descriptivas
     *                                      mienten.
     *
     * @return string Frase llana, sin punto final, lista para inyectar en el prompt.
     */
    private function motivo_real_del_horario_descartado(Lead $lead, string $demo_date, string $demo_start, array $slots_de_esa_fecha, bool $fecha_en_ventana, bool $ventana_invalida, bool $demo_id_invalido = false): string
    {
        $slot_min = $this->hhmm_a_minutos($demo_start);
        /* Un solo AppTime::now() para la fecha y para la hora: dos lecturas separadas pueden caer a
         * los dos lados del borde de un minuto (y con la hora y los minutos leídos por separado, la
         * hora sale corrida hasta 59 minutos), y en local cada llamada es una consulta a
         * admin_settings. */
        $ahora  = AppTime::now();
        $hoy    = $ahora->format('Y-m-d');
        $es_hoy = ($demo_date !== '' && $demo_date === $hoy);

        /* 🔴 La fecha PASADA va primero, antes que la ventana, y es el cruce de medianoche: le
         * ofrecimos las 23:55, el lead contesta "dale" a las 00:03. La fecha de ayer no está en la
         * ventana consultada (arranca hoy), así que sin esta rama el motivo salía "la fecha que
         * pidió no está dentro de la ventana de disponibilidad" — y el lead NO pidió ninguna fecha:
         * aceptó la nuestra. Afirmarle eso es tan falso como el "se ocupó" que esta misión cerró.
         * La verdad, y la única que se puede afirmar sin saber quién propuso qué, es que ese
         * horario era de un día que ya pasó. */
        $fecha_pedida = $this->normalizar_ymd_tolerante($demo_date);
        if ($fecha_pedida !== '' && $fecha_pedida < $hoy) {
            return 'ese horario era de un día que ya pasó';
        }

        if (! $fecha_en_ventana) {
            return 'la fecha que pidió no está dentro de la ventana de disponibilidad que consultamos';
        }

        if ($ventana_invalida) {
            return 'la franja extendida que se le había prometido ya no entra completa';
        }

        if ($es_hoy && $slot_min !== null) {
            $now_min = (int) $ahora->format('H') * 60 + (int) $ahora->format('i');

            if ($slot_min < $now_min) {
                /* El caso central de esta misión: el horario ya arrancó. */
                return 'ese horario ya arrancó';
            }

            /* Mismo margen que aplica compute_day_slots_for_demo(): la setting en la dinámica
             * nueva, los 30 minutos fijos en la actual. */
            $margen = $lead->usa_experiencia_demo_nueva()
                ? LeadDemoSettings::get_demo_minimo_minutos_desde_ahora()
                : 30;

            if ($slot_min < $now_min + $margen) {
                return 'ese horario queda demasiado cerca: la demo necesita unos minutos de anticipación para prepararse';
            }
        }

        /* 🔴 Instancia inválida: va acá, justo ANTES de las dos ramas descriptivas, y no es un
         * detalle de orden. Las dos de abajo se calculan sobre $slots_de_esa_fecha, y cuando el
         * modelo pide un demo_id que no existe esa lista viene vacía POR ESO — no porque no queden
         * horarios. Sin esta rama el clasificador devolvía "no quedan horarios disponibles en esa
         * fecha" y el lead escuchaba "hoy no queda nada" con la agenda de las otras instancias
         * llena de slots libres: una mentira nueva, de la misma familia que el "se ocupó".
         *
         * Va DESPUÉS de las ramas del reloj a propósito: "ya arrancó" y "queda demasiado cerca" son
         * afirmaciones sobre el reloj, ciertas sea cual sea la instancia, y son la causa más útil
         * para el lead. Esta rama, en cambio, no afirma NADA sobre la disponibilidad general — es
         * lo único honesto que se puede decir sin recalcular la grilla, que acá no se hace.
         *
         * Es la misma rama que el $motivo del log de descartar_agendamiento_fuera_de_slots() ya
         * tenía ('demo_id inválido') y que este clasificador no modelaba. */
        if ($demo_id_invalido) {
            return 'no pudimos confirmar ese horario en este momento';
        }

        if (! empty($slots_de_esa_fecha)) {
            return 'ese horario no figura entre los disponibles de esa fecha';
        }

        return 'no quedan horarios disponibles en esa fecha';
    }

    /**
     * Llamada aislada que redacta el mensaje del REAGENDADO: el horario que el lead aceptó ya
     * arrancó, el sistema le corrió el turno al próximo slot y este texto se lo CONFIRMA.
     *
     * Es hermana de call_corrective_availability_response() —misma estructura, mismo aislamiento
     * del historial, mismo rechazo de respuesta estructurada, mismo `''` como señal de fallo— pero
     * con un prompt propio, y no se pueden unificar: el correctivo OFRECE y pide disculpas, este
     * CONFIRMA un hecho consumado; y este lleva el link de la experiencia, que allá no va nunca.
     *
     * 🔴 El prompt dice el motivo REAL y prohíbe explícitamente los inventados ("se ocupó", "se
     * llenó"). Es la misma lección del correctivo: un prompt que afirma un hecho negativo sin su
     * causa obliga al modelo a inventarla.
     *
     * Si devuelve `''` el llamador NO reagenda y no toca el paquete. Ese es el motivo por el que
     * esta llamada va ANTES de cualquier mutación: no hay estado a medias que revertir. Y no se
     * inventa un texto fijo de PHP en la voz del agente.
     *
     * @param Lead   $lead              Lead al que se le confirma el turno nuevo.
     * @param string $slot_que_arranco  Horario que el lead aceptó y que ya arrancó (HH:MM).
     * @param string $slot_nuevo        Horario que el sistema le dejó agendado (HH:MM).
     * @param string $demo_date         Fecha, en Y-m-d. Siempre hoy.
     *
     * @return string Texto del mensaje al lead, o string vacío si falló.
     */
    private function call_reagendado_al_proximo_slot_response(
        Lead $lead,
        string $slot_que_arranco,
        string $slot_nuevo,
        string $demo_date,
        ?RespaldoDeepSeek $respaldo_deepseek = null
    ): string {
        try {
            $hora_actual = AppTime::now()->format('H:i');

            /*
             * Igual que en el correctivo: NO se usa build_user_content() a propósito. Ese arma el
             * prompt completo con el historial de la conversación, que es justo lo que hace que el
             * modelo vuelva a confirmar el horario viejo.
             */
            $user_content  = "El lead aceptó la demo para hoy {$demo_date} a las {$slot_que_arranco}, pero ese horario YA ARRANCÓ (ahora son las {$hora_actual}) y la demo necesita unos minutos de anticipación para prepararse.\n\n";
            $user_content .= "YA LE DEJAMOS AGENDADA la demo para HOY a las {$slot_nuevo}. Está hecho: no es una propuesta.\n\n";
            $user_content .= "Redactá el mensaje que le confirma eso, en este orden:\n";
            $user_content .= "1. Que la de las {$slot_que_arranco} ya arrancó y que necesitamos unos minutos de antelación.\n";
            $user_content .= "   🔴 Ese es el motivo REAL y es el único que podés dar. PROHIBIDO decir que \"se ocupó\", que \"se llenó\", que \"lo tomó otro\" o cualquier otra causa: es falso.\n";
            $user_content .= "2. Que se la dejaste lista para las {$slot_nuevo} de hoy. UN SOLO HORARIO. Prohibido enumerar alternativas, prohibido preguntarle si le sirve, prohibido pedirle que confirme.\n";

            /* 🔴 La instrucción del link SÓLO si el bloque del link existe. build_demo_experiencia_context()
             * devuelve '' cuando el lead no tiene URL de experiencia (uuid sin backfillear), y pedirle
             * al modelo "copiá TEXTUAL el link de acá abajo" cuando abajo no hay ningún link es una
             * invitación a que lo invente: es la misma clase de esta misión —el prompt que afirma
             * algo y no da el dato— en versión link. */
            $bloque_link = $this->build_demo_experiencia_context($lead);
            if ($bloque_link !== '') {
                $user_content .= "3. El link, copiado TEXTUAL de acá abajo.\n";
                $user_content .= $bloque_link;
            }
            $user_content .= "\n\nNunca menciones un horario que no sea {$slot_que_arranco} o {$slot_nuevo}. No devuelvas JSON ni bloques de código: sólo el texto del mensaje al lead.";

            /* Mismo system prompt que el flujo normal; max_tokens acotado a un mensaje corto. */
            $system = $this->build_system_prompt();
            $model  = LeadAiProveedor::modelo();
            $http   = $this->build_http_client();

            $response = LeadAiProveedor::enviar($http, [
                'model'      => $model,
                'max_tokens' => 400,
                'system'     => [
                    [
                        'type'          => 'text',
                        'text'          => $system,
                        'cache_control' => ['type' => 'ephemeral'],
                    ],
                ],
                'messages'   => [
                    ['role' => 'user', 'content' => $user_content],
                ],
            ], self::TIMEOUT_HTTP_SEGUNDOS, $respaldo_deepseek ?? new RespaldoDeepSeek('redaccion_de_reagendado'));

            if ($response->failed()) {
                Log::error('LeadAiService: fallo HTTP en la llamada del reagendado al próximo slot.', [
                    'lead_id' => $lead->id,
                    'status'  => $response->status(),
                    'proveedor' => LeadAiProveedor::nombre(),
                ]);
                return '';
            }

            $texto = trim($this->extract_response_text($response->json()));

            /*
             * Si la respuesta empieza con bloque de código o JSON, el modelo ignoró la restricción
             * (intentó devolver estructura). Se trata como fallo: el llamador no reagenda.
             */
            if ($texto === '' || strncmp($texto, '```', 3) === 0 || strncmp($texto, '{', 1) === 0) {
                Log::error('LeadAiService: la llamada del reagendado devolvió contenido estructurado o vacío. No se reagenda.', [
                    'lead_id'  => $lead->id,
                    'response' => $texto,
                ]);
                return '';
            }

            return $texto;
        } catch (\Throwable $e) {
            Log::error('LeadAiService: excepción en la llamada del reagendado al próximo slot.', [
                'lead_id' => $lead->id,
                'error'   => $e->getMessage(),
            ]);
            return '';
        }
    }

    /**
     * Tercera llamada correctiva a Claude cuando el servidor descartó un agendar_demo
     * por slot inválido (camino "slot inválido detectado por servidor").
     *
     * Claude alucinó un horario que no figura en el JSON de disponibilidad y, aun así,
     * el mensaje sugerido ya confirma ese horario al lead. Para no enviar esa confirmación
     * falsa, se hace una llamada AISLADA del historial de la conversación (el historial es
     * justamente lo que confunde al modelo) con un prompt mínimo y restringido: solo puede
     * redactar una disculpa con las alternativas reales, nunca devolver agendar_demo ni JSON.
     *
     * Si la respuesta parece estructurada (empieza con ``` o {) se trata como fallo y se
     * devuelve string vacío para que el caller active su fallback fijo de PHP.
     *
     * 🔴 Desde el 25/8/2026 este método sirve SOLO al camino de GENERACIÓN: los llamadores reales
     * son descartar_agendamiento_fuera_de_slots() y las ramas `$for_approval === false` de
     * apply_parsed_response(). En la APROBACIÓN ya no se reescribe nada: si el horario que el
     * mensaje confirmaba ya no está disponible, se frena y se avisa (ver
     * frenar_por_horario_no_disponible()). El porqué es de Lucas: pisar in-place el contenido de un
     * mensaje que un admin ya aprobó hace que el correctivo herede la autoría de lo que reemplazó,
     * y el lead termina recibiendo —con el nombre de esa persona— un texto que esa persona nunca
     * leyó. En generación no hay nadie que haya firmado el borrador, así que ahí pisarlo sigue
     * siendo lo correcto.
     *
     * @param Lead     $lead                Lead al que se le responde.
     * @param string   $slot_invalido       Horario alucinado que el servidor descartó (HH:MM).
     * @param string   $demo_date           Fecha de la demo propuesta (Y-m-d).
     * @param string[] $slots_disponibles   Slots realmente disponibles para esa demo y fecha.
     * @param string   $motivo_real         Frase llana con el motivo del descarte (ver
     *                                      motivo_real_del_horario_descartado()). Vacío = no se
     *                                      sabe, y entonces el prompt le prohíbe explicar.
     *
     * @return string Mensaje natural al lead, o string vacío si falló (activa fallback).
     */
    private function call_corrective_availability_response(
        Lead $lead,
        string $slot_invalido,
        string $demo_date,
        array $slots_disponibles,
        string $motivo_real = '',
        ?RespaldoDeepSeek $respaldo_deepseek = null
    ): string {
        try {
            /* Lista legible de alternativas para inyectar en el prompt (ej: "18:00, 19:00, 20:00"). */
            $alternativas_legibles = implode(', ', $slots_disponibles);

            /*
             * Prompt de usuario mínimo y restringido. NO se usa build_user_content() a propósito:
             * ese arma el prompt completo con historial, que es lo que hace alucinar al modelo.
             * Esta llamada debe estar completamente aislada de la conversación.
             */
            /* 🔴 El motivo real, y por qué es obligatorio que viaje. Hasta el 25/8/2026 este prompt
             * le decía al modelo "ese horario ya no está disponible" SIN DECIRLE POR QUÉ, y el
             * modelo rellenaba el hueco con la causa más plausible: le escribió a la lead Brisa
             * "Uh, justo se ocupó el de las 17:05" — y era falso, el horario estaba libre y había
             * caído por el margen de anticipación. Un prompt que afirma un hecho negativo sin su
             * causa NO deja un hueco: obliga a inventarla, y la invención sale firmada por el
             * sistema y le llega al lead como un hecho. El motivo viaja siempre, y cuando no se
             * sabe, la instrucción explícita es NO explicar. */
            /* 🔴 La frase es NEUTRA: "el horario de las X", no "el lead propuso las X". Este método
             * lo llaman los dos caminos y en el más común el lead NO propuso nada — aceptó un
             * horario que le ofrecimos NOSOTROS (es el caso entero de la misión del reagendado:
             * ofrecemos 17:05, contesta "dale" a las 17:10). Atribuirle una propuesta que no hizo
             * es de la misma familia que el "se ocupó": una afirmación falsa que el modelo repite
             * como un hecho ("como me pediste las 17:05..."). Distinguir los dos casos acá exige
             * otra consulta a `lead_messages.horarios_ofrecidos`, que no se justifica: neutro es
             * verdadero en los dos. */
            $user_content = "El horario de las {$slot_invalido} para el {$demo_date} no se pudo confirmar.\n";

            if ($motivo_real !== '') {
                $user_content .= "MOTIVO REAL, y es el único que podés dar: {$motivo_real}.\n";
                $user_content .= "🔴 PROHIBIDO inventar otra causa. Si acá no dice que se ocupó, NO digas que se ocupó ni que se llenó la agenda: es falso y ya pasó (lead Brisa, 25/8/2026).\n";
            } else {
                $user_content .= "No tenés el motivo. NO lo inventes: no expliques por qué, simplemente ofrecé el horario nuevo.\n";
            }

            /* 🔴 Los dos textos NO se unifican, y la bifurcación no es cosmética. El protocolo v2
             * de la dinámica nueva dice textual "el mensaje ofrece UN momento, no una lista"
             * ("enumerar rangos por turno era la forma vieja: alarga el mensaje, suena a robot y le
             * da al lead una decisión que no pidió tomar"); la dinámica actual, en cambio, ofrece
             * la lista. Es el mismo par que ya obligó a bifurcar el encabezado de RANGOS DEL DÍA
             * más arriba en este archivo — unificarlos rompe uno de los dos. Y lo que está en el
             * prompt se usa: pasarle la lista entera al modelo de la dinámica nueva es garantizar
             * que la enumere. */
            if ($lead->usa_experiencia_demo_nueva()) {
                $primero = ! empty($slots_disponibles) ? trim((string) reset($slots_disponibles)) : '';

                $user_content .= $primero !== ''
                    ? "El próximo horario disponible es: {$primero}. Ofrecele ESE, uno solo. PROHIBIDO enumerar alternativas ni mencionar ningún otro horario.\n"
                    : "No tenés horarios reales para ofrecer en este momento. NO inventes fechas ni horarios bajo ningún motivo — pedile al lead que te confirme qué día prefiere, para volver a consultar la disponibilidad real antes de ofrecerle algo.\n";
                $user_content .= "Redactá un mensaje natural y breve para el lead: el motivo de arriba y el horario nuevo (o el pedido de que confirme otro día, si no tenés horario real).\n";
            } else {
                $user_content .= $alternativas_legibles !== ''
                    ? "Los próximos horarios disponibles son: {$alternativas_legibles}.\n"
                    : "No tenés horarios reales para ofrecer en este momento. NO inventes fechas ni horarios bajo ningún motivo — pedile al lead que te confirme qué día prefiere, para volver a consultar la disponibilidad real antes de ofrecerle algo.\n";
                $user_content .= "Redactá un mensaje natural y breve para el lead disculpándote y ofreciéndole esas alternativas (o pidiéndole que confirme otro día, si no tenés alternativas reales).\n";
            }

            $user_content .= "No uses `agendar_demo`. Solo devolvé el texto del mensaje, sin JSON, sin estructura, solo el mensaje al lead. Nunca menciones un horario o fecha que no te haya sido dado explícitamente arriba.";

            /* Mismo system prompt que el flujo normal; max_tokens acotado a un mensaje corto. */
            $system = $this->build_system_prompt();
            $model  = LeadAiProveedor::modelo();
            $http   = $this->build_http_client();

            $response = LeadAiProveedor::enviar($http, [
                'model'      => $model,
                'max_tokens' => 400,
                'system'     => [
                [
                    'type'          => 'text',
                    'text'          => $system,
                    'cache_control' => ['type' => 'ephemeral'],
                ],
            ],
                'messages'   => [
                    ['role' => 'user', 'content' => $user_content],
                ],
            ], self::TIMEOUT_HTTP_SEGUNDOS, $respaldo_deepseek ?? new RespaldoDeepSeek('redaccion_de_slot_correctivo'));

            if ($response->failed()) {
                Log::error('LeadAiService: fallo HTTP en tercera llamada correctiva (slot inválido).', [
                    'lead_id' => $lead->id,
                    'status'  => $response->status(),
                    'proveedor' => LeadAiProveedor::nombre(),
                ]);
                return '';
            }

            /* Texto limpio de la respuesta. */
            $texto = trim($this->extract_response_text($response->json()));

            /*
             * Si la respuesta empieza con bloque de código o JSON, el modelo ignoró la restricción
             * (intentó devolver estructura). Se trata como fallo para caer al fallback fijo.
             */
            if ($texto === '' || strncmp($texto, '```', 3) === 0 || strncmp($texto, '{', 1) === 0) {
                Log::error('LeadAiService: tercera llamada correctiva devolvió contenido estructurado o vacío. Se ignora.', [
                    'lead_id'  => $lead->id,
                    'response' => $texto,
                ]);
                return '';
            }

            return $texto;
        } catch (\Throwable $e) {
            Log::error('LeadAiService: excepción en tercera llamada correctiva (slot inválido).', [
                'lead_id' => $lead->id,
                'error'   => $e->getMessage(),
            ]);
            return '';
        }
    }

    /**
     * Define las tools que Claude puede usar para pedir conocimiento bajo demanda:
     * `get_protocolo_recurso` (protocolo de ventas) y `get_manual_file` (manual del sistema).
     *
     * `get_manual_file` se llama igual y tiene el mismo esquema de entrada que la tool del
     * agente de soporte (`SupportAiSuggestionService::build_github_tools()`) a propósito: es la
     * misma capacidad sobre el mismo repositorio, y un segundo contrato para lo mismo solo
     * garantiza que dentro de un año los dos estén distintos.
     *
     * @return array<int, array<string, mixed>> Definición de tools para la API de Anthropic.
     */
    private function build_tools(): array
    {
        return [
            [
                'name'        => 'get_protocolo_recurso',
                /* 🔴 La descripción anterior decía "usá esta tool cuando la información no está en
                 * tu contexto actual", y esa cláusula era una invitación a no releer: entre el 1/9
                 * y el 10/9/2026 el agente citó `posicionamiento` sin haberlo pedido en 11 de 16
                 * respuestas frenadas por el gate, todas en conversaciones donde ya lo había leído
                 * en un turno anterior. La API no tiene esa memoria: cada llamada arranca limpia.
                 * Ver generar_paquete_verificado(). */
                'description' => 'Devuelve el contenido de un recurso del protocolo de ventas. ' .
                                 'Pedilo SIEMPRE que vayas a afirmar algo sobre ComercioCity —qué ' .
                                 'hace, qué no hace, cuánto sale, para qué sirve—, aunque creas que ' .
                                 'ya sabés la respuesta o la hayas pedido en un turno anterior de ' .
                                 'esta conversación: cada llamada arranca sin memoria de las ' .
                                 'anteriores y el sistema verifica que la lectura haya ocurrido en ' .
                                 'ESTA llamada. Si citás un recurso que no pediste acá, tu mensaje ' .
                                 'no le llega al lead.',
                'input_schema' => [
                    'type'       => 'object',
                    'properties' => [
                        'nombre' => [
                            'type'        => 'string',
                            'description' => 'Nombre del recurso. Valores válidos: ' .
                                            implode(', ', self::PROTOCOLO_RECURSOS),
                            'enum'        => self::PROTOCOLO_RECURSOS,
                        ],
                    ],
                    'required'   => ['nombre'],
                ],
            ],
            [
                'name'        => 'get_manual_file',
                'description' => 'Lee el contenido de un archivo del manual del sistema de ' .
                                 'ComercioCity. Usá esta herramienta cuando el lead pregunta ' .
                                 'CÓMO se hace algo o DÓNDE está (pantalla, menú, pasos): ese ' .
                                 'detalle operativo solo lo respalda el manual, nunca el ' .
                                 'protocolo de ventas. El manual está organizado en carpetas ' .
                                 'por módulo y el índice de archivos disponibles está en tu ' .
                                 'system prompt.',
                'input_schema' => [
                    'type'       => 'object',
                    'properties' => [
                        'path' => [
                            'type'        => 'string',
                            'description' => 'Ruta completa del archivo tal como figura en el ' .
                                             'índice. Ejemplo: "manual_sistema/vender/armar-una-venta.md".',
                        ],
                    ],
                    'required'   => ['path'],
                ],
            ],
        ];
    }

    /**
     * Ejecuta la tool get_protocolo_recurso y devuelve el contenido del recurso solicitado.
     *
     * @param string               $tool_name  Nombre de la tool invocada por Claude.
     * @param array<string, mixed> $tool_input Parámetros de entrada de la tool.
     * @param Lead|null            $lead       Lead en curso, para resolver la variante de la
     *                                         dinámica de demo (grupo 293). Se pasa explícito
     *                                         por parámetro (NO como propiedad de instancia):
     *                                         el servicio se resuelve del contenedor y una
     *                                         propiedad podría sobrevivir entre leads distintos
     *                                         dentro de un mismo worker de cola.
     * @param array<int, string>   $leidas     Se le agrega el nombre del recurso solo si se pudo
     *                                         servir con contenido. Es la evidencia contra la que
     *                                         KnowledgeGroundingGate verifica lo que el agente
     *                                         dice haber consultado; por el mismo motivo que
     *                                         $lead, viaja por parámetro y no como propiedad.
     * @return string Contenido del recurso, o mensaje de error si el recurso es desconocido.
     */
    private function execute_tool(string $tool_name, array $tool_input, ?Lead $lead = null, array &$leidas = []): string
    {
        if ($tool_name === 'get_protocolo_recurso') {
            return $this->execute_tool_protocolo_recurso($tool_input, $lead, $leidas);
        }

        if ($tool_name === 'get_manual_file') {
            return $this->execute_tool_manual_file($tool_input, $leidas);
        }

        return 'Error: tool desconocida.';
    }

    /**
     * Sirve un recurso del protocolo de ventas (tool `get_protocolo_recurso`).
     *
     * @param array<string, mixed> $tool_input Parámetros de entrada de la tool.
     * @param Lead|null            $lead       Lead en curso, para resolver la variante de la
     *                                         dinámica de demo (grupo 293).
     * @param array<int, string>   $leidas     Evidencia de lecturas efectivas; ver execute_tool().
     *
     * @return string Contenido del recurso, o el texto de recurso caído.
     */
    private function execute_tool_protocolo_recurso(array $tool_input, ?Lead $lead, array &$leidas): string
    {
        /* Validar que el nombre del recurso sea uno de los válidos. */
        $nombre = isset($tool_input['nombre']) ? (string) $tool_input['nombre'] : '';

        if (! in_array($nombre, self::PROTOCOLO_RECURSOS, true)) {
            return 'Error: recurso desconocido. Recursos válidos: ' . implode(', ', self::PROTOCOLO_RECURSOS);
        }

        /* Dinámica de demo estampada en el lead (grupo 293). Sin lead en alcance, la vigente. */
        $variante  = $lead ? $lead->demo_experiencia_efectiva() : Lead::EXPERIENCIA_ACTUAL;
        $contenido = app(WhatsappProtocolService::class)->getRecurso($nombre, $variante);

        if ($contenido === '') {
            /* 🔴 Hasta el 27/8/2026 esto decía "Intentá responder con la información que tenés",
             * que es exactamente lo contrario de lo que se le pide al agente: un recurso que no
             * sincronizó no vuelve opcional el protocolo, lo deja sin fundamento. Si el archivo
             * que respalda la respuesta no está, no hay respuesta: hay escalado. */
            return "El recurso '{$nombre}' no está disponible en este momento, así que no podés "
                . "usarlo como respaldo ni dar por sabido su contenido. Si tu respuesta dependía de "
                . "él, devolvé requiere_intervencion_humana: true con motivo_intervencion "
                . "explicando qué información falta. NO improvises ni contestes de memoria.";
        }

        /* Recurso servido de verdad: recién acá cuenta como leído. */
        $leidas[] = $nombre;

        return $contenido;
    }

    /**
     * Sirve un archivo del manual del sistema (tool `get_manual_file`).
     *
     * Es la mitad operativa del conocimiento del agente, y existe por un caso real del
     * 2/9/2026: al lead Juan, que preguntó cómo cargar artículos desde una imagen, el agente le
     * contestó "Inventario → Artículos → el botón de + arriba a la derecha". El escaneo de
     * facturas vive en **Compras**. El agente citó `posicionamiento` —que efectivamente había
     * leído y que efectivamente dice que el escaneo existe— y el gate lo dejó pasar, porque el
     * gate verifica que el documento citado se haya LEÍDO, no que DIGA lo que se afirmó. Un
     * recurso que confirma que una función existe no dice en qué pantalla vive; para eso hace
     * falta el manual, y hasta hoy el agente de leads no lo tenía.
     *
     * @param array<string, mixed> $tool_input Parámetros de entrada de la tool.
     * @param array<int, string>   $leidas     Evidencia de lecturas efectivas; ver execute_tool().
     *
     * @return string Contenido del archivo, o el texto de archivo caído.
     */
    private function execute_tool_manual_file(array $tool_input, array &$leidas): string
    {
        $path = isset($tool_input['path']) ? trim((string) $tool_input['path']) : '';

        try {
            /* La guarda de prefijo vive en ManualRepositoryService: acá no se valida la ruta a
             * mano para no terminar con dos criterios de qué se puede leer. */
            $contenido = app(ManualRepositoryService::class)->get_file($path);
        } catch (\Throwable $e) {
            Log::warning('LeadAiService: no se pudo leer un archivo del manual.', [
                'path'  => $path,
                'error' => $e->getMessage(),
            ]);

            $contenido = '';
        }

        if (trim($contenido) === '') {
            /* Mismo criterio que un recurso del protocolo caído (27/8/2026): un archivo que no
             * se pudo leer no vuelve opcional el respaldo, deja a la respuesta sin fundamento.
             * Y no se anota en $leidas, así que si el agente lo cita igual, el gate lo agarra. */
            return "El archivo '{$path}' del manual no está disponible o no existe, así que no "
                . "podés usarlo como respaldo ni dar por sabido su contenido. Si tu respuesta "
                . "dependía de él, devolvé requiere_intervencion_humana: true con "
                . "motivo_intervencion explicando qué información falta. NO improvises ni "
                . "contestes de memoria en qué pantalla o con qué botón se hace algo.";
        }

        /* Archivo servido de verdad: recién acá cuenta como leído, y se anota la ruta COMPLETA
         * (manual_sistema/vender/armar-una-venta.md), que es la que el agente tiene que citar en
         * fuentes_kb. KnowledgeGroundingGate::normalizar_lista() solo trimea, saca la barra
         * inicial y baja a minúsculas: conserva carpetas y extensión, así que la ruta funciona
         * como fuente sin tocarle nada al gate. */
        $leidas[] = $path;

        return $contenido;
    }

    /**
     * Ejecuta la llamada a Claude con soporte de tool use.
     *
     * Si Claude responde con tool_use, resuelve el recurso solicitado, agrega el resultado
     * al historial de mensajes y repite hasta MAX_TOOL_ITERATIONS.
     * Devuelve el texto JSON final de Claude (igual que extract_response_text devolvía antes).
     *
     * @param array<int, array<string, mixed>> $system_payload Bloque system con cache_control.
     * @param string                           $user_content   Contenido del mensaje user inicial.
     * @param int                              $max_tokens     Límite de tokens de la respuesta.
     * @param PendingRequest                   $http           Cliente HTTP configurado.
     * @param string                           $model          Modelo de Claude a usar.
     * @param Lead|null                        $lead           Lead en curso (grupo 293), threading
     *                                                          explícito hasta execute_tool() para
     *                                                          resolver la variante de protocolo
     *                                                          que le corresponde. Ver docblock de
     *                                                          execute_tool() sobre por qué NO se
     *                                                          guarda como propiedad de instancia.
     * @param array<int, string>               $leidas         Se llena con los recursos que el
     *                                                          agente consultó CON ÉXITO en esta
     *                                                          llamada. Lo arma el ejecutor de
     *                                                          tools, nunca el modelo: es contra
     *                                                          esto que el gate verifica sus citas.
     *
     * @throws \RuntimeException Si falla HTTP, si la respuesta se corta por max_tokens o por un
     *                           stop_reason inesperado, o si se superan las iteraciones sin respuesta final.
     *
     * @return string Texto JSON de la respuesta final de Claude.
     */
    private function run_with_tools(
        array $system_payload,
        string $user_content,
        int $max_tokens,
        PendingRequest $http,
        string $model,
        RespaldoDeepSeek $respaldo_deepseek,
        ?Lead $lead = null,
        array &$leidas = []
    ): string {
        /* Historial de mensajes del loop: arranca con el mensaje inicial del usuario. */
        $messages   = [['role' => 'user', 'content' => $user_content]];
        $tools      = $this->build_tools();
        $iterations = 0;

        while ($iterations < self::MAX_TOOL_ITERATIONS) {
            $iterations++;

            $response = LeadAiProveedor::enviar($http, [
                'model'      => $model,
                'max_tokens' => $max_tokens,
                'system'     => $system_payload,
                'tools'      => $tools,
                'messages'   => $messages,
            ], self::TIMEOUT_HTTP_SEGUNDOS, $respaldo_deepseek);

            if ($response->failed()) {
                /* El texto del log y de la excepción lleva el proveedor que corre: con DeepSeek un 402
                 * ("Insufficient Balance", pasó el 10/10/2026 en empresa) no puede leerse como un
                 * problema de Claude. Con Claude el texto sigue siendo el de siempre. */
                Log::error('LeadAiService run_with_tools: ' . LeadAiProveedor::etiqueta() . ' error', [
                    'status'    => $response->status(),
                    'iteration' => $iterations,
                    'proveedor' => LeadAiProveedor::nombre(),
                    'modelo'    => $respaldo_deepseek->modelo_efectivo() ?? $model,
                ]);
                throw new \RuntimeException('Error ' . LeadAiProveedor::etiqueta() . ' HTTP ' . $response->status());
            }

            $data        = $response->json();
            $stop_reason = isset($data['stop_reason']) ? (string) $data['stop_reason'] : '';
            $content     = isset($data['content']) && is_array($data['content']) ? $data['content'] : [];

            /* Claude terminó sin tool_use: extraer el bloque de texto y retornar. */
            if ($stop_reason === 'end_turn') {
                /* Anthropic nunca cierra un turno con `end_turn` llevando un bloque `tool_use`. Un
                 * endpoint compatible podría hacerlo (empresa-api lo tiene como hipótesis sin confirmar
                 * con DeepSeek, informe 20261010): no se cambia el comportamiento del loop por una
                 * sospecha, pero si pasa tiene que quedar escrito, porque la sugerencia saldría vacía. */
                foreach ($content as $block) {
                    if (isset($block['type']) && (string) $block['type'] === 'tool_use') {
                        Log::warning('LeadAiService: la respuesta trae un tool_use pero el stop_reason es end_turn; la tool NO se ejecuta.', [
                            'proveedor' => LeadAiProveedor::nombre(),
                            'iteration' => $iterations,
                            'tool'      => isset($block['name']) ? (string) $block['name'] : '?',
                        ]);
                        break;
                    }
                }

                foreach ($content as $block) {
                    $type = isset($block['type']) ? (string) $block['type'] : '';
                    if ($type === 'text') {
                        return (string) $block['text'];
                    }
                }
                return '';
            }

            /* Claude pausó para usar una tool: ejecutarla y continuar el loop. */
            if ($stop_reason === 'tool_use') {
                /* Agregar la respuesta de Claude (con los bloques tool_use) al historial. */
                $messages[] = ['role' => 'assistant', 'content' => $content];

                /* Procesar cada bloque tool_use y acumular los resultados. */
                $tool_results = [];
                foreach ($content as $block) {
                    $type = isset($block['type']) ? (string) $block['type'] : '';
                    if ($type !== 'tool_use') {
                        continue;
                    }

                    $tool_id    = isset($block['id'])    ? (string) $block['id']    : '';
                    $tool_name  = isset($block['name'])  ? (string) $block['name']  : '';
                    $tool_input = isset($block['input']) && is_array($block['input']) ? $block['input'] : [];

                    /* `nombre` para get_protocolo_recurso, `path` para get_manual_file: sin esto
                     * el log de una lectura del manual salía siempre con '?' y no se podía saber
                     * desde producción qué archivo pidió el agente. */
                    if (isset($tool_input['nombre'])) {
                        $recurso_nombre = $tool_input['nombre'];
                    } elseif (isset($tool_input['path'])) {
                        $recurso_nombre = $tool_input['path'];
                    } else {
                        $recurso_nombre = '?';
                    }

                    /* Variante servida (grupo 293): se loguea para poder verificar desde
                     * producción qué variante recibió cada lead, sin tocar la base. */
                    $variante_log = $lead ? $lead->demo_experiencia_efectiva() : Lead::EXPERIENCIA_ACTUAL;
                    Log::debug('LeadAiService: tool_use', [
                        'tool'     => $tool_name,
                        'recurso'  => $recurso_nombre,
                        'iter'     => $iterations,
                        'variante' => $variante_log,
                    ]);

                    $tool_result  = $this->execute_tool($tool_name, $tool_input, $lead, $leidas);
                    $tool_results[] = [
                        'type'        => 'tool_result',
                        'tool_use_id' => $tool_id,
                        'content'     => $tool_result,
                    ];
                }

                /* Agregar los resultados de las tools al historial para la siguiente iteración. */
                if (! empty($tool_results)) {
                    $messages[] = ['role' => 'user', 'content' => $tool_results];
                }

                continue;
            }

            /* stop_reason inesperado: loguear y cortar. */
            Log::warning('LeadAiService: stop_reason inesperado en run_with_tools', [
                'stop_reason' => $stop_reason,
                'iteration'   => $iterations,
            ]);

            /* 🔴 La respuesta llegó cortada por el tope de tokens: no es un problema de iteraciones. Hasta
             * el 22/10/2026 este caso hacía `break` y caía en el throw de abajo, que decía "se superaron
             * las iteraciones" (lead #111, iteración 5 de 10) y mandaba a buscar la causa a otro lado. */
            if ($stop_reason === 'max_tokens') {
                throw new \RuntimeException(
                    'LeadAiService: la respuesta se cortó por el tope de tokens (max_tokens ' . $max_tokens
                    . ') en la iteración ' . $iterations . ' del loop de tool use.'
                );
            }

            throw new \RuntimeException(
                'LeadAiService: el modelo cortó con un stop_reason inesperado ("' . $stop_reason
                . '") en la iteración ' . $iterations . ' del loop de tool use.'
            );
        }

        throw new \RuntimeException(
            'LeadAiService: se superaron las iteraciones de tool use (' . self::MAX_TOOL_ITERATIONS . ') sin respuesta final.'
        );
    }

    /**
     * Arma el system prompt: identidad + system prompt BD + system base modular (tool use).
     *
     * Requiere que el system base modular esté sincronizado; si no lo está, lanza
     * RuntimeException en vez de caer a un fallback (ver prompt 271).
     *
     * @param bool $demo_directa true cuando la demo directa está viva para el lead de este turno
     *                           (misión demo-agendado-directo): reemplaza la prohibición de rangos
     *                           sin JSON —que en esa dinámica exigiría pedir una disponibilidad que
     *                           ya no existe— por la nota que la contradice. Cambia el prefijo
     *                           cacheado del system prompt, así que hay dos variantes en caché, no
     *                           una: es el precio de no darle al modelo dos órdenes opuestas.
     *
     * @throws \RuntimeException Si el system base modular no está sincronizado en BD.
     * @return string
     */
    protected function build_system_prompt(bool $demo_directa = false): string
    {
        $prompt_activo = AiSystemPrompt::obtener_activo();

        if (! $prompt_activo) {
            throw new \RuntimeException(
                'No hay system prompt activo en la BD. '.
                'Correr AiSystemPromptSeeder o UpdateAiSystemPromptSeeder.'
            );
        }

        /** Texto base editable desde admin (contexto + formato JSON de respuesta). */
        $contenido = trim((string) $prompt_activo->contenido);

        /* Inyectar identidad del agente si existe registro activo. */
        $agent_identity = \App\Models\AgentIdentity::obtener_activo();
        if ($agent_identity) {
            $contenido = "IDENTIDAD DEL AGENTE:\n" . trim($agent_identity->description) . "\n\n" . $contenido;
        }

        /*
         * El agente opera exclusivamente en modo modular (tool use): el system base (índice de
         * recursos) más los recursos que Claude pide bajo demanda. El protocolo monolítico viejo
         * (comercial/leads_protocolo_whatsapp.md) fue deprecado el 6/7/2026 (ver prompt 271): la
         * estructura modular cubre todo su contenido vigente y el viejo tenía reglas
         * desactualizadas. Ya no se usa como fallback: si el system base no está sincronizado,
         * es un error de configuración que hay que resolver sincronizando los prompts del agente,
         * NO operar con un protocolo viejo silenciosamente.
         */
        $system_base = app(WhatsappProtocolService::class)->getSystemBase();

        if ($system_base === '') {
            throw new \RuntimeException(
                'El system base modular del agente de leads no está sincronizado (whatsapp_system_base '
                . 'vacío en SyncedGithubFile). Sincronizá los prompts del agente desde Cuenta → '
                . '"Prompts desde GitHub" antes de generar sugerencias. El protocolo monolítico viejo '
                . 'fue deprecado (ver prompt 271) y ya no se usa como fallback.'
            );
        }

        /* Modo tool use: system base pequeño con índice de recursos integrado. */
        $contenido .= "\n\n" . $system_base;

        /*
         * Regla de código adicional (prompt 151): refuerza que sin JSON de disponibilidad
         * en el contexto actual el agente no puede afirmar rangos horarios propios.
         *
         * En la demo directa esa regla manda justo lo contrario de lo que hay que hacer (pedir
         * `solicita_disponibilidad`), así que se reemplaza por la nota de la dinámica. El detalle
         * operativo (cómo ofrecer, qué devolver, qué links) va en el contexto del turno, en
         * build_demo_directa_context(): acá solo la regla de fondo.
         */
        if ($demo_directa) {
            $contenido .= "\n\n" . self::NOTA_DEMO_DIRECTA;
        } else {
            $contenido .= "\n\n" . self::PROHIBICION_RANGO_HORARIO_SIN_JSON;
        }

        /* Índice del manual del sistema (2/9/2026). Puede venir vacío a propósito: ver el
         * comentario dentro de build_bloque_manual() sobre por qué acá no se escala. */
        $contenido .= $this->build_bloque_manual();

        return $contenido;
    }

    /**
     * Arma el bloque del manual del sistema para el system prompt: el índice de archivos
     * disponibles más la regla de cuándo hay que leer uno.
     *
     * La regla que este bloque instala separa dos clases de afirmación que hasta el 2/9/2026
     * estaban mezcladas, y esa mezcla produjo los dos errores del lead Juan en el mismo día:
     * escalar un descuento por medio de pago que el sistema sí configura, e inventar la pantalla
     * del escaneo de facturas. `posicionamiento` respalda QUE ALGO EXISTE; solo un archivo de
     * `manual_sistema/` respalda CÓMO SE HACE o DÓNDE ESTÁ.
     *
     * @return string Bloque listo para concatenar al system prompt, o cadena vacía si el índice
     *                no se pudo cargar.
     */
    private function build_bloque_manual(): string
    {
        /* Cacheado y no pelado: `build_system_prompt()` se llama desde cuatro sitios y cada
         * llamada bajaba el árbol entero del repo con `timeout(15)`, adentro del camino de
         * generación de una sugerencia. El índice cambia cuando alguien publica un archivo
         * nuevo al manual; el TTL y por qué un fallo no se cachea están en el servicio. */
        $indice = trim(app(ManualRepositoryService::class)->file_list_cacheada());

        if ($indice === '' || strpos($indice, '(') === 0) {
            /* file_list() devuelve sus fallbacks entre paréntesis cuando GitHub falla o el árbol
             * no trae archivos del manual.
             *
             * 🔴 ACÁ EL AGENTE DE LEADS NO ESCALA, y es una diferencia DELIBERADA con
             * SupportAiSuggestionService, que en este mismo caso llena $fallos_repositorio y
             * manda a KnowledgeGroundingGate::escalar_por_repositorio_caido(). Los dos agentes
             * no están en la misma situación: soporte sin manual no tiene absolutamente nada con
             * qué respaldar una respuesta sobre el sistema, mientras que el de leads conserva
             * sus 9 recursos de protocolo y sigue pudiendo calificar, coordinar demos y cerrar.
             * Escalar todo el pipeline comercial porque GitHub tuvo un mal minuto es un costo
             * mucho más alto que el problema que evita. Se omite el bloque —el agente queda como
             * estaba antes del 2/9/2026, sin manual— y se loguea. NO "unifiques" esto con el
             * comportamiento de soporte. */
            Log::warning(
                'LeadAiService: no se pudo cargar el índice del manual; el agente sigue con sus recursos de protocolo.',
                ['respuesta_indice' => $indice]
            );

            return '';
        }

        /* Ojo con el identificador del heredoc: desde PHP 7.3 una línea del cuerpo que empiece
         * con él lo cierra, y la primera línea de este bloque arranca con la palabra "MANUAL". */
        return "\n\n" . <<<BLOQUE_DEL_MANUAL
MANUAL DEL SISTEMA (tool get_manual_file)

Además del protocolo de ventas tenés el manual del sistema. Se lee con la tool get_manual_file,
pasándole la ruta completa tal como figura en el índice de abajo.

CUÁNDO USARLO. La regla no es de tema, es de QUÉ CLASE DE AFIRMACIÓN estás por hacer:

1. QUE ALGO EXISTE (afirmación comercial: "el sistema tiene escaneo de facturas", "maneja
   descuentos por medio de pago y cuotas") lo respaldan `posicionamiento` y los demás recursos
   del protocolo. Para eso NO necesitás el manual.

2. CÓMO SE HACE o DÓNDE ESTÁ (en qué pantalla, en qué menú, qué botón, en qué orden van los
   pasos) lo respalda ÚNICAMENTE un archivo de manual_sistema/. Si el lead pide ese nivel de
   detalle, leé el archivo del manual que corresponda y citá su ruta completa en fuentes_kb.

PROHIBIDO contestar detalle operativo de memoria o deducido de `posicionamiento`: que un recurso
confirme que una función existe NO dice en qué pantalla vive. Si leíste el manual y tampoco lo
dice, no lo inventes: decile al lead que ese paso se lo muestra el asesor en la llamada, y seguí
con la coordinación de la demo.

ARCHIVOS DISPONIBLES:
{$indice}
BLOQUE_DEL_MANUAL;
    }

    /**
     * Normaliza la URL de la demo del lead para asegurar protocolo absoluto (http/https), igual
     * que hace el mail de demo.
     *
     * FIX (grupo 212, prompt 01, 24/7/2026): misma lógica que
     * `LeadDemoMailHelper::normalize_mail_url()`, que es privado en esa clase y no se puede
     * reutilizar directo desde acá. Se reimplementaba localmente en vez de acoplar ambas clases;
     * si el criterio de normalización cambia, hay que actualizar los dos lugares.
     *
     * ✅ 17/8/2026: el criterio cambió (los hosts locales van por HTTP) y esa deuda se pagó. Las
     * dos copias delegan ahora en `DemoUrlNormalizer::absolute()`, que es el único lugar donde
     * vive la regla. Este método queda como envoltorio para no tocar sus llamadores.
     *
     * @param string $raw_url URL cruda tal como está guardada en `demos.erp_spa_url`.
     *
     * @return string URL normalizada con protocolo absoluto, o cadena vacía si $raw_url es vacía.
     */
    private function normalize_demo_url(string $raw_url): string
    {
        return DemoUrlNormalizer::absolute($raw_url);
    }

    /**
     * Arma el bloque "DATOS DE ACCESO DEL LEAD" que se inyecta en el contexto de Claude durante
     * todo el tramo de demo (ver `ESTADOS_REQUIEREN_SUPERVISION_AGENDAMIENTO`), no solo en
     * `ingresando_demo`.
     *
     * FIX (grupo 212, prompt 01, 24/7/2026 — bug real, lead #451): antes este bloque solo se
     * armaba dentro del `if` de `ingresando_demo`, así que un lead que pedía los datos de acceso
     * estando en cualquier otro estado del tramo (ej. `demo_agendada`) se quedaba sin esa
     * información en el contexto. Además, el link salía de `config('services.demo_url')` (clave
     * inexistente, siempre caía al default hardcodeado) en vez del link real de la demo asignada
     * al lead (`$lead->demo->erp_spa_url`, la misma que usa el Mail 1).
     *
     * @param Lead $lead Lead para el que se arma el bloque (puede no tener demo/doc_number aún).
     *
     * @return string Bloque de texto listo para concatenar al prompt, o cadena vacía si no aplica.
     */
    private function build_demo_access_context(Lead $lead): string
    {
        // Asegurar que la relación demo esté cargada antes de leerla.
        $lead->loadMissing('demo');

        // URL de la landing pública de la demo (prompt 213/02): mismo dato que ve el Mail 1
        // como link de respaldo. Solo se calcula acá (no en el caso incompleto de más abajo):
        // si todavía no hay acceso armado, mandar la landing solo confunde al lead.
        $url_landing = !empty($lead->uuid) ? route('demo.landing', ['uuid' => $lead->uuid]) : '';

        // Link real de la demo asignada al lead (no un config genérico).
        $demo_url_raw = $lead->demo ? trim((string) $lead->demo->erp_spa_url) : '';
        $demo_url     = $demo_url_raw !== '' ? $this->normalize_demo_url($demo_url_raw) : '';

        // Documento de prueba del lead: es a la vez usuario y contraseña de acceso a la demo.
        $doc_number = trim((string) ($lead->doc_number ?? ''));

        // Caso incompleto: falta el link, el documento, o los dos. Nunca inventar ni aproximar.
        if ($demo_url === '' || $doc_number === '') {
            // Enumerar explícitamente qué dato falta, para que el motivo de intervención sea claro.
            $faltantes = [];
            if ($demo_url === '') {
                $faltantes[] = 'link de la demo';
            }
            if ($doc_number === '') {
                $faltantes[] = 'documento de prueba';
            }
            $faltantes_txt = implode(' y ', $faltantes);

            return "\n\nDATOS DE ACCESO DEL LEAD: NO DISPONIBLES (falta: {$faltantes_txt}).\n"
                . "PROHIBIDO inventar un link o un documento de prueba, y PROHIBIDO prometer pasarlos\n"
                . "\"en un momento\" como si los tuvieras: no los tenés.\n"
                . "Si el lead pide los datos de acceso, respondele solo que en un momento le confirman el\n"
                . "acceso, y devolvé requiere_intervencion_humana: true con motivo_intervencion indicando\n"
                . "exactamente qué falta ({$faltantes_txt}).";
        }

        // Fecha de envío del Mail 1 (si ya se mandó), para que el agente sepa si insistir con reenviarlo.
        $mail_enviado_texto = $lead->demo_mail_sent_at
            ? 'si (' . $lead->demo_mail_sent_at->format('d/m/Y H:i') . ')'
            : 'no';

        // Caso completo: link y documento presentes, se arma el bloque completo para el agente.
        // Línea de la landing (prompt 213/02): solo si hay uuid; se agrega debajo del link de
        // la demo, dentro del mismo bloque de datos de acceso.
        $landing_linea = $url_landing !== ''
            ? "  Pagina con todo (videos + acceso): {$url_landing}\n"
            : '';

        // Instrucción adicional (prompt 213/02): cuándo y por qué ofrecer la landing como
        // alternativa al mail. Solo tiene sentido si hay landing para ofrecer.
        $landing_instruccion = $url_landing !== ''
            ? "Si el lead dice que no le llega el mail o que no lo encuentra, ademas de reenviarlo podes pasarle\n"
                . "esta pagina: tiene los mismos videos tutoriales y los mismos datos de acceso que el mail, y se abre\n"
                . "desde el celular sin instalar nada. Es la forma mas rapida de destrabarlo.\n"
            : '';

        return "\n\nDATOS DE ACCESO DEL LEAD (USAR SIEMPRE ESTOS, TEXTUALES — NUNCA INVENTAR NI APROXIMAR):\n"
            . "  Link de la demo: {$demo_url}\n"
            . $landing_linea
            . "  Usuario: {$doc_number}\n"
            . "  Contraseña: {$doc_number}\n"
            . "  Mail 1 enviado: {$mail_enviado_texto}\n"
            . "Estos datos SOLO se le pasan al lead si el lead reporta que no le llegó el mail, que no lo\n"
            . "encuentra o que no puede entrar. No los ofrezcas por iniciativa propia: el canal normal es\n"
            . "el Mail 1.\n"
            . "Cuando los pases, en el MISMO mensaje pedile que igual busque el mail (revisando spam y\n"
            . "\"No deseados\") porque los videos tutoriales están solo ahí, y ofrecele reenviárselo.\n"
            . "Si el lead dice que no le llegó, que no lo encuentra o pide que se lo manden de nuevo,\n"
            . "devolvé reenviar_mail_demo: true en el JSON.\n"
            . $landing_instruccion
            . "PROHIBIDO escribir un placeholder entre corchetes o prometer pasar estos datos más tarde.";
    }

    /**
     * Arma el bloque de acceso a la demo para leads en la dinámica NUEVA (correctivo del grupo
     * 308, prompt 03): REEMPLAZA a `build_demo_access_context()` (nunca conviven -- el agente no
     * puede ofrecer las dos cosas en el mismo mensaje). Sin credenciales ni mail: el acceso es el
     * link de la página inmersiva (`/experiencia/{uuid}`, grupo 300), que se manda apenas se
     * confirma el horario.
     *
     * A diferencia de `build_demo_access_context()`, el llamador de este método NO lo gatea por
     * `ESTADOS_REQUIEREN_SUPERVISION_AGENDAMIENTO` (fix B del correctivo): el único dato que
     * necesita es el `uuid` del lead, que existe desde que el lead se crea.
     *
     * @param Lead $lead Lead para el que se arma el bloque.
     *
     * @return string Bloque de texto listo para concatenar al prompt, o cadena vacía si no aplica.
     */
    private function build_demo_experiencia_context(Lead $lead): string
    {
        // El uuid existe desde que se crea el lead, así que esto solo da vacío en un caso
        // anómalo (columna sin backfillear). Sin link, no hay nada que pasarle al agente.
        $url = $lead->demo_experiencia_url;
        if (empty($url)) {
            return '';
        }

        return "\n\nPAGINA DE ACCESO A LA DEMO (dinamica nueva -- NO se pide email para esto):\n"
            . "  Pagina: {$url}\n"
            . "Apenas confirmes un horario con el lead (agendar_demo), pasale esta pagina en el MISMO\n"
            . "mensaje: ahi ve el scroll de la demo, completa un formulario corto de configuracion, mira\n"
            . "el video de introduccion y entra con un boton propio cuando llegue su turno.\n"
            . "NUNCA pidas el email para poder hacer la demo: en esta dinamica no hace falta (el email\n"
            . "se pide mas adelante, para el contrato y la facturacion, y no lo maneja este flujo).\n"
            . "No existen usuario ni contraseña para ofrecer: todo el acceso pasa por el boton de la\n"
            . "pagina, nunca por credenciales sueltas.";
    }

    /**
     * Hasta cuándo sigue vigente el turno asignado al lead para el agente: el mayor entre el fin del
     * turno más la gracia y el inicio más el bloqueo real. Null si el turno no se puede leer (sin fecha,
     * o una hora que no parsea): para el agente, un turno ilegible está vencido.
     *
     * Mismo piso de bloqueo_real_minutos que el gate real de ingreso (11/9/2026,
     * DemoExperienciaController::build_turno()): si el link todavía deja entrar, el agente no le puede
     * decir al lead que su demo venció y ofrecerle una instancia nueva -- quedaría hablando de dos demos
     * distintas para el mismo turno.
     *
     * Extraído tal cual de `build_demo_directa_context()` el 22/10/2026 (misión
     * demo-autogestionada-landing, segunda vuelta): lo usa también la reserva de la landing para decidir
     * si un lead "ya tiene demo" (409) o si su demo venció y se le puede reservar otra.
     *
     * @param Lead $lead
     *
     * @return Carbon|null
     */
    public static function fin_real_del_turno_asignado(Lead $lead): ?Carbon
    {
        if ($lead->demo_date === null) {
            return null;
        }

        try {
            $inicio_asignada = Carbon::parse(
                $lead->demo_date->format('Y-m-d') . ' ' . self::time_string_to_hhmm($lead->demo_start_time),
                DemoDirectaService::TZ
            );
            $fin_por_gracia  = Carbon::parse(
                $lead->demo_date->format('Y-m-d') . ' ' . self::time_string_to_hhmm($lead->demo_end_time),
                DemoDirectaService::TZ
            )->addMinutes(LeadDemoSettings::get_gracia_minutos_post());
            $fin_por_bloqueo = $inicio_asignada->copy()->addMinutes(LeadDemoSettings::get_bloqueo_real_minutos());

            return $fin_por_bloqueo->gt($fin_por_gracia) ? $fin_por_bloqueo : $fin_por_gracia;
        } catch (\Exception $e) {
            return null;
        }
    }

    /**
     * Línea del bloque DEMO DIRECTA para el lead que reservó su demo él mismo desde la landing (misión
     * demo-autogestionada-landing, 22/10/2026, D11 del plan). Vacía para cualquier otro lead, o si la
     * demo de esa reserva ya no está vigente.
     *
     * La línea «Demo:» ya le dice al agente el turno asignado (instancia, inicio, fin, qué día). Esto
     * agrega solo lo que esa línea no sabe: que el turno no lo coordinó él sino que lo eligió el lead en
     * la web, qué le llegó (la carta, si `demo_mail_sent_at`; el WhatsApp de confirmación, si salió) y
     * que por eso no hay que ofrecerle la demo ni pedirle el mail. Sin esto, el primer mensaje de ese lead
     * («hola, reservé para el jueves») recibía la oferta de la demo y el pedido del correo, como si fuera
     * un lead nuevo.
     *
     * @param Lead $lead
     * @param bool $demo_vigente_asignada
     *
     * @return string
     */
    private function linea_de_la_reserva_desde_la_web(Lead $lead, bool $demo_vigente_asignada): string
    {
        if ($lead->demo_reservada_desde_landing_at === null || ! $demo_vigente_asignada) {
            return '';
        }

        $recibio = [];
        if ($lead->demo_mail_sent_at) {
            $recibio[] = 'la carta por mail con el dia, la hora y el acceso';
        }
        $whatsapp_enviado = LeadMessage::query()
            ->where('lead_id', $lead->id)
            ->where('system_message_kind', \App\Jobs\ConfirmarReservaLandingJob::KIND_CONFIRMACION)
            ->whereNotNull('whatsapp_message_id')
            ->exists();
        if ($whatsapp_enviado) {
            $recibio[] = 'un WhatsApp de confirmacion con el link de su pagina';
        }

        return "  Reserva desde la web: este turno lo eligio EL MISMO desde el formulario de comerciocity.com ("
            . $lead->demo_reservada_desde_landing_at->copy()->setTimezone(DemoDirectaService::TZ)->format('d/m H:i') . ")"
            . (! empty($recibio) ? '; ya recibio ' . implode(' y ', $recibio) : '; todavia no le confirmamos nada por mail ni por WhatsApp')
            . ". NO le ofrezcas la demo ni le pidas el mail de nuevo: confirmale su turno, pasale el link de su pagina si lo pide y\n"
            . "    resolve lo que pregunte.\n";
    }

    /**
     * Bloque "DEMO DIRECTA" del contexto (misión demo-agendado-directo, 10/9/2026): reemplaza al de
     * la página inmersiva cuando el marcador está vivo. Lleva lo que el modelo tiene que COPIAR (los
     * dos links), lo que tiene que SABER (si hay email, si la demo ya está asignada, si hay una
     * instancia libre ahora mismo) y las reglas del turno.
     *
     * La instancia que figura acá es una PREVISIÓN (DemoDirectaService::elegir_prevista()): sirve
     * para escribir la URL de la tienda y para no ofrecer "ahora" cuando no hay ninguna libre. La
     * asignación real la hace apply_parsed_response() al aplicar el paquete, y si la instancia
     * cambió, corrige la URL de la tienda en el texto.
     *
     * @param Lead $lead
     *
     * @return string
     */
    private function build_demo_directa_context(Lead $lead): string
    {
        $url_pagina = (string) $lead->demo_experiencia_url;
        if ($url_pagina === '') {
            /* Sin link no hay nada que ofrecer: el `.md` ya manda frenar con intervención humana. */
            return "\n\nDEMO DIRECTA: este lead no tiene link de página de acceso (sin uuid ni teléfono). No ofrezcas la demo: devolvé requiere_intervencion_humana: true con el motivo.";
        }

        $directa  = app(DemoDirectaService::class);
        $ahora    = AppTime::now(DemoDirectaService::TZ);
        $prevista = $directa->elegir_prevista($lead, $ahora);

        /* La demo YA asignada cuenta sólo si su ventana sigue abierta. Una demo de ayer, o de hoy
         * pero vencida, se informa como vencida: el lead que vuelve con "ahora sí puedo" recibe la
         * oferta de nuevo, no un "entrá con el link" a una página que dice vencido. Sin
         * loadMissing('demo') sobre $lead: con demo_id null dejaría la relación cacheada como null
         * y el bloque de la carta, en el mismo request, no la volvería a cargar. */
        $tiene_demo_asignada = $lead->demo_id !== null && $lead->demo_date !== null
            && in_array((string) $lead->status, self::ESTADOS_REQUIEREN_SUPERVISION_AGENDAMIENTO, true)
            && (string) $lead->status !== 'solicita_disponibilidad';
        $demo_asignada_vencida = false;
        if ($tiene_demo_asignada) {
            /* El fin real del turno vive en fin_real_del_turno_asignado() desde el 22/10/2026: la reserva
             * de la landing decide `ya_tiene_demo` con este MISMO cálculo (si la landing y el agente
             * tuvieran dos definiciones de "demo vigente", el agente le ofrecería de nuevo la demo a un
             * lead al que la web le dice que ya tiene una). */
            $fin_asignada          = self::fin_real_del_turno_asignado($lead);
            $demo_asignada_vencida = $fin_asignada === null || $ahora->gt($fin_asignada);
        }

        /* La tienda que se muestra es la de la demo YA asignada y vigente si la hay; si no, la prevista. */
        $demo_para_tienda = ($tiene_demo_asignada && ! $demo_asignada_vencida)
            ? \App\Models\Demo::find($lead->demo_id)
            : $prevista['demo'];
        $url_tienda       = DemoDirectaService::url_tienda($demo_para_tienda);

        $email = trim((string) $lead->email);

        if ($tiene_demo_asignada && ! $demo_asignada_vencida) {
            /* La demo puede ser de hoy o de otro día (17/10/2026, `agendar_demo: {dia, hora}`): se dice
             * cuál, para que el agente no le diga "hoy" a una demo de mañana. */
            $dia_asignada = Carbon::parse($lead->demo_date->format('Y-m-d'), DemoDirectaService::TZ)->startOfDay();
            $dias_hasta   = (int) $ahora->copy()->startOfDay()->diffInDays($dia_asignada, false);
            if ($dias_hasta === 0) {
                $cuando_asignada = 'de hoy';
            } elseif ($dias_hasta === 1) {
                $cuando_asignada = 'de manana (' . $dia_asignada->format('d/m') . ')';
            } else {
                $cuando_asignada = 'del ' . $dia_asignada->format('d/m');
            }
            $estado_demo = 'YA ASIGNADA (instancia ' . (int) $lead->demo_id . ', arranca a las '
                . self::time_string_to_hhmm($lead->demo_start_time) . ' y queda abierta hasta las '
                . self::time_string_to_hhmm($lead->demo_end_time) . ' ' . $cuando_asignada . '). No la vuelvas a agendar; si el lead dice que a esa hora no puede, cancelar_demo: true (y si nombra otro momento, en el mismo paquete agendar_demo con el dia y la hora nuevos).';
        } elseif ($tiene_demo_asignada && $prevista['demo'] !== null) {
            $estado_demo = 'la anterior VENCIÓ sin que entrara. Hay una instancia libre ahora: si el lead quiere hacerla, ofrecésela de nuevo (ahora, o para cuando diga) y devolvé agendar_demo cuando acepte.';
        } elseif (! $prevista['cabe_hoy']) {
            $estado_demo = 'SIN ASIGNAR, y ya no entra una demo hoy (la ventana termina a las 23:59 y no queda ni una hora). No devuelvas agendar_demo para ahora: ofrecésela para mañana, preguntale a qué hora y, cuando la diga, agendar_demo: {"dia": "manana", "hora": "HH:MM"}.';
        } elseif ($prevista['demo'] !== null) {
            $estado_demo = 'SIN ASIGNAR, y hay una instancia libre ahora mismo: podés ofrecerla para ahora, o para el momento que el lead diga.';
        } elseif ($prevista['proxima_liberacion'] !== null) {
            $estado_demo = 'SIN ASIGNAR, y NO hay ninguna instancia libre ahora: la primera se libera a las '
                . $prevista['proxima_liberacion']->format('H:i') . '. No devuelvas agendar_demo para ahora; decile a partir de qué hora se la podés tener lista, y si elige una hora concreta desde esa, agendar_demo: {"dia": "hoy", "hora": "HH:MM"}.';
        } else {
            $estado_demo = 'SIN ASIGNAR, y no hay instancias de demo cargadas. No devuelvas agendar_demo: requiere_intervencion_humana: true.';
        }

        /* Calificación mínima (17/10/2026): lo que ya sabemos del lead, para que el agente no vuelva a
         * preguntar lo que ya contó y sepa qué le falta antes de ofrecer la demo. */
        $linea_calificacion = 'rubro=' . (trim((string) $lead->business_type) !== '' ? trim((string) $lead->business_type) : '(sin dato)')
            . '; empleados=' . ($lead->cantidad_empleados !== null ? (int) $lead->cantidad_empleados : '(sin dato)')
            . '; sistema actual=' . (trim((string) $lead->sistema_actual) !== '' ? trim((string) $lead->sistema_actual) : '(sin dato)');

        /* Link de ingreso DIRECTO con token (17/10/2026): la salida para el lead que ya tiene la demo
         * y dice que no puede entrar desde su página (entra derecho al sistema, con la barra de
         * videos). Solo cuando los tres existen: demo asignada y vigente, setup `exitoso` (antes no hay
         * nada adonde entrar) y token vigente (emitido por el setup, no revocado, no vencido). Si no,
         * se dice el motivo para que el agente no lo prometa. */
        $linea_link_ingreso = $this->linea_del_link_de_ingreso_directo($lead, $tiene_demo_asignada && ! $demo_asignada_vencida, $ahora);

        /* La página dejó de ser sólo la puerta de la demo: desde la misión experiencia-landing
         * (11/9/2026) es la landing que Martín le pasa al lead ANTES de ofrecerle la demo, y el
         * bloque le cuenta al agente qué hizo el lead con ella (la abrió, llegó al final, pidió la
         * demo desde el botón) para que pueda nombrarlo y para que reconozca el "quiero hacer la
         * demo" que manda ese botón como un sí. */
        $estado_pagina = $this->describir_estado_de_la_pagina($lead, $ahora);

        /* La frase que el agente le dice al lead cuando acepta. Sale de las settings, nunca
         * escrita a mano: ver frase_de_la_reserva(). El fin REAL es el de la demo ya asignada si la
         * tiene vigente, y el de la ventana prevista si todavía no. */
        $fin_para_la_frase     = null;
        $minutos_de_la_reserva = null;
        if ($tiene_demo_asignada && ! $demo_asignada_vencida) {
            $fin_para_la_frase     = self::time_string_to_hhmm($lead->demo_end_time);
            $minutos_de_la_reserva = self::minutos_entre_horas($lead->demo_start_time, $lead->demo_end_time);
        } elseif ($prevista['fin'] !== null) {
            $fin_para_la_frase     = $prevista['fin']->format('H:i');
            $inicio_previsto       = $directa->ventana_desde($ahora)['inicio'];
            $minutos_de_la_reserva = (int) $inicio_previsto->diffInMinutes($prevista['fin']);
        }
        /* Antes de aprobar todavía no hay fin real: el turno «ahora» se calcula al aprobar. */
        $frase_de_la_reserva = $this->frase_de_la_reserva($fin_para_la_frase, $minutos_de_la_reserva, ! ($tiene_demo_asignada && ! $demo_asignada_vencida));

        /* ORDEN DEL CORREO (misión mail-demo-turno-y-asistente, 16/10/2026, decisión de Lucas): el mail se pide
         * al aceptar y ANTES de los links, para que el mail con el día y la hora de la demo sea lo que se manda
         * junto con ellos. Hasta el 15/10 se pedía DESPUÉS, en el mismo mensaje de los links.
         *
         * Solo aplica con la demo todavía sin asignar. Con la demo ya asignada (`YA ASIGNADA`) no hay nada que
         * agendar: el lead que pasa su correo después sigue por el `guardar_email` suelto de siempre. */
        $demo_vigente_asignada = $tiene_demo_asignada && ! $demo_asignada_vencida;

        /* Sin instancia para asignar (todas ocupadas, no entra hoy, no hay cargadas) no tiene sentido pedir el mail:
         * la reserva no existe. El estado `Demo:` de arriba ya dice qué responder. */
        $hay_instancia_para_asignar = $prevista['demo'] !== null && $prevista['cabe_hoy'];

        /* Cuántas veces ya se le pidió el correo (se cuenta en PHP, no se le deja contar al modelo): a la segunda
         * sin respuesta, la regla pasa a "no insistas: links igual". Sin este contador, un lead que ignora el
         * pedido o cambia de tema quedaría sin links indefinidamente. */
        $pedidos_del_mail = ($email === '' && ! $demo_vigente_asignada) ? $this->contar_pedidos_del_mail($lead) : 0;
        $ya_insistio      = $pedidos_del_mail >= 2;

        $mail_primero          = $email === '' && ! $demo_vigente_asignada && $hay_instancia_para_asignar && ! $ya_insistio;
        $texto_pedido_del_mail = '"¿a qué mail te mando todo? Ahí te llegan el día y la hora de tu demo, cómo aprovecharla y el acceso"';

        $frases_de_los_botones = LeadOrigenService::frases_de_cta_para_el_prompt();

        /* Lo que se devuelve cuando el lead nombró un MOMENTO CONCRETO en vez de "ahora" (17/10/2026): la misma
         * secuencia que el "ahora" (mail primero si no lo tenemos; con el mail, agendar_demo + los dos links),
         * con `{dia, hora}` en lugar de `{ahora: true}` y la hora escrita en el mensaje. Se arma una vez y se
         * pega en cada variante, para que ninguna variante le dé al modelo una orden opuesta a la regla del
         * momento concreto de más abajo. */
        $agendar_para_un_momento = 'agendar_demo: {"dia": "hoy|manana|lunes...", "hora": "HH:MM"}';
        $clausula_momento_con_mail = "  - Si en vez de ahora NOMBRO UN MOMENTO CONCRETO (manana a las 10, hoy a las 18) y ya tenemos su mail (o lo pasa en\n"
            . "    este mensaje): devolve " . $agendar_para_un_momento . " (mas guardar_email si el correo llego ahora) y en el MISMO mensaje los dos\n"
            . "    links de arriba, escribiendo esa misma hora (HH:MM) y que se la reservamos " . self::horas_en_letras(LeadDemoSettings::get_ventana_extendida_max_horas()) . " desde esa hora. Vale aunque\n"
            . "    la linea Demo: diga que AHORA no hay instancia: la instancia se busca para ese momento, no para ahora.\n";
        $clausula_momento_sin_mail = "  - Si NOMBRO UN MOMENTO CONCRETO (manana a las 10, hoy a las 18) y todavia no tenemos su mail: confirmale el momento con\n"
            . "    palabras, pedile el mail con una sola pregunta y NO devuelvas agendar_demo ni links todavia; estado_sugerido\n"
            . "    \"solicita_disponibilidad\". Con el mail, " . $agendar_para_un_momento . " y los dos links, escribiendo esa hora (HH:MM). Vale aunque la\n"
            . "    linea Demo: diga que AHORA no hay instancia. Si solo dijo una parte del dia (\"a la tarde\"), preguntale la hora.\n";

        if (! $demo_vigente_asignada && ! $hay_instancia_para_asignar) {
            /* Es un sí, pero AHORA no hay nada que asignar: para "ahora" ni se pide el mail ni se pasan links (el estado
             * `Demo:` dice qué contestar). Para un momento concreto, en cambio, la demo sí se puede dejar fijada
             * (17/10/2026): la instancia se busca para ESE momento, no para ahora, así que el mail y el agendar_demo
             * con {dia, hora} van igual. Hasta el 17/10 esta variante le negaba el pedido del mail al lead que a las
             * 22:30 decía «sí, mañana a las 10». */
            $regla_del_si = "  - Si el lead pide la demo (por ejemplo " . $frases_de_los_botones . ", que es lo que\n"
                . "    mandan el boton de su pagina, el de la web y el de Instagram, o cualquier frase equivalente), es un SI, pero ahora NO se\n"
                . "    puede asignar ninguna instancia (ver la linea Demo: de arriba). Si quiere hacerla AHORA: no pidas el mail, no pases ningun link y no devuelvas\n"
                . "    agendar_demo. Segui lo que dice esa linea (desde que hora se la podes tener lista, o que sea manana). Si NOMBRA UN MOMENTO\n"
                . "    CONCRETO, es distinto: ver las dos lineas siguientes.\n"
                . ($email === '' ? $clausula_momento_sin_mail : '')
                . $clausula_momento_con_mail;
            $regla_de_aceptar = '';
        } elseif ($mail_primero) {
            $regla_del_si = "  - Si el lead pide la demo (por ejemplo " . $frases_de_los_botones . ", que es lo que\n"
                . "    mandan el boton de su pagina, el de la web y el de Instagram, o cualquier frase equivalente), es un SI. TODAVIA NO\n"
                . "    TENEMOS SU MAIL y es lo PRIMERO que se pide: en ese mensaje confirmale que si, que la haga desde una computadora\n"
                . "    y en un lugar tranquilo, decile que " . $this->frase_de_la_reserva($fin_para_la_frase, $minutos_de_la_reserva, true) . ", y pedile el mail con\n"
                . "    una sola pregunta: " . $texto_pedido_del_mail . ". NO devuelvas agendar_demo todavia, NO pases ningun link (ni el de\n"
                . "    su pagina: esto pisa lo que diga la linea de su pagina) y NO digas que ya la estas preparando: la demo se asigna cuando pasa\n"
                . "    el mail. No digas ninguna hora. Devolve estado_sugerido \"solicita_disponibilidad\" (dijo que si y todavia no agendamos),\n"
                . "    NO demo_agendada: todavia no hay ninguna demo asignada."
                . (trim((string) $lead->contact_first_name) === '' ? " Si todavia no tenemos su nombre, pedilo en la misma pregunta." : '')
                . "\n";

            $regla_de_aceptar = "  - Cuando acepta hacerla ahora y te pasa su mail (respuesta a ese pedido): devolve guardar_email con el correo Y\n"
                . "    agendar_demo: {\"ahora\": true} EN EL MISMO paquete, y en el MISMO mensaje pasale los dos\n"
                . "    links de arriba (la pagina —aunque ya la tenga, se repite: ahi ve el formulario, el video y el boton— y la\n"
                . "    tienda, copiados textuales), decile que " . $frase_de_la_reserva . " y que le mandaste el mail con todo.\n"
                . "    NO escribas \"en diez minutos\" ni \"en unos minutos\" en ese mensaje (el sistema lo toma por un horario concreto): deci\n"
                . "    \"ya la estoy preparando\". El sistema asigna la instancia libre al enviar y la demo arranca diez minutos despues:\n"
                . "    no inventes hora ni fecha, el mail trae las reales. Si el correo viene con un error evidente (sin arroba, dominio\n"
                . "    cortado), pedile que lo revise y no devuelvas nada todavia.\n"
                . $clausula_momento_sin_mail
                . $clausula_momento_con_mail
                . "  - Si no quiere pasar el mail (se niega, no tiene, prefiere no): explicale UNA sola vez para que sirve (el dia y la\n"
                . "    hora de su demo, como aprovecharla y que es su llave para abrirla desde la compu). Si sigue sin querer, no\n"
                . "    insistas: devolve agendar_demo: {\"ahora\": true} y pasale los dos links igual, sin volver a pedirle el mail\n"
                . "    (o " . $agendar_para_un_momento . " si habia nombrado un momento concreto, con esa hora escrita en el mensaje).\n";
        } elseif ($email === '' && ! $demo_vigente_asignada) {
            /* Ya se le pidió el correo dos veces o más y no lo dio: se sigue sin él. */
            $regla_del_si = "  - Si el lead pide la demo (por ejemplo " . $frases_de_los_botones . ", que es lo que\n"
                . "    mandan el boton de su pagina, el de la web y el de Instagram, o cualquier frase equivalente), es un SI. YA LE PEDISTE EL\n"
                . "    MAIL " . $pedidos_del_mail . " VECES y no lo paso: NO se lo pidas de nuevo. Devolve agendar_demo: {\"ahora\": true} ahora, con los\n"
                . "    dos links, y decile que " . $frase_de_la_reserva . ". Si el ULTIMO mensaje del lead trae su correo (por ejemplo, lo paso\n"
                . "    justo despues de tu explicacion), devolve guardar_email con ese correo Y agendar_demo juntos, y deci que le mandaste el mail\n"
                . "    con todo. Si lo pasa mas tarde, con la demo ya asignada, guardar_email solo.\n";

            $regla_de_aceptar = "  - Cuando acepta hacerla ahora: devolve agendar_demo: {\"ahora\": true} y en el MISMO mensaje pasale los dos\n"
                . "    links de arriba (la pagina —aunque ya la tenga, se repite: ahi ve el formulario, el video y el boton— y la\n"
                . "    tienda, copiados textuales), sin pedirle el mail. NO escribas \"en diez minutos\" ni \"en unos minutos\" en ese mensaje.\n"
                . "  - Si en vez de ahora NOMBRO UN MOMENTO CONCRETO (manana a las 10, hoy a las 18): devolve " . $agendar_para_un_momento . " con los dos\n"
                . "    links, escribiendo esa misma hora (HH:MM) en el mensaje, sin pedirle el mail. Si solo dijo una parte del dia, preguntale la hora.\n";
        } elseif ($email !== '' && ! $demo_vigente_asignada) {
            $regla_del_si = "  - Si el lead pide la demo (por ejemplo " . $frases_de_los_botones . ", que es lo que\n"
                . "    mandan el boton de su pagina, el de la web y el de Instagram, o cualquier frase equivalente), es un SI. Ya tenemos\n"
                . "    su mail (" . $email . "): en el mismo mensaje confirmale que la haga desde una computadora y en un lugar tranquilo,\n"
                . "    decile que " . $frase_de_la_reserva . ", devolve agendar_demo: {\"ahora\": true} con los dos links y decile que\n"
                . "    le mandas todo a ese mail (si es otro, que te avise).\n";

            $regla_de_aceptar = "  - Cuando acepta hacerla ahora: devolve agendar_demo: {\"ahora\": true} y en el MISMO mensaje pasale los dos\n"
                . "    links de arriba (la pagina —aunque ya la tenga, se repite: ahi ve el formulario, el video y el boton— y la\n"
                . "    tienda, copiados textuales). No le pidas el mail: ya lo tenemos. NO escribas \"en diez minutos\" ni \"en unos minutos\" en\n"
                . "    ese mensaje (el sistema lo toma por un horario concreto). El sistema asigna la instancia libre al enviar\n"
                . "    y la demo arranca diez minutos despues: no inventes hora ni fecha.\n"
                . $clausula_momento_con_mail;
        } else {
            /* Demo ya asignada: no hay nada que aceptar ni agendar; las reglas de abajo (ahora no puede, mail suelto)
             * son las que aplican. Si pide cambiarla a otro momento, cancelar_demo + agendar_demo con dia y hora en
             * el mismo paquete (17/10/2026). */
            $regla_del_si = "  - Si el lead pide la demo (por ejemplo " . $frases_de_los_botones . ", que es lo que\n"
                . "    mandan el boton de su pagina, el de la web y el de Instagram, o cualquier frase equivalente) y ya la tiene\n"
                . "    asignada, no la vuelvas a agendar: pasale de nuevo el link de su pagina y decile que " . $frase_de_la_reserva . ".\n"
                . "    Si pide CAMBIARLA a otro momento concreto: cancelar_demo: true y " . $agendar_para_un_momento . " en el mismo paquete, con esa\n"
                . "    hora escrita en el mensaje.\n";
            $regla_de_aceptar = '';
        }

        /* El asistente personal para probar durante la demo (misión mail-demo-turno-y-asistente). Solo se
         * nombra si el numero esta LISTO (`AsistenteDemoLeadService::disponible()`); si no, el agente no puede
         * prometerlo. El mail trae el detalle: el agente no lo explica por su cuenta. */
        if (AsistenteDemoLeadService::disponible_para($lead, $demo_para_tienda)) {
            $linea_del_asistente_en_reglas = "  - Asistente personal para probar durante la demo: DISPONIBLE (" . AsistenteDemoLeadService::numero_visible() . "). El mail de\n"
                . "    acceso se lo explica. Si el lead pregunta, decile que durante su turno puede escribir al numero dedicado del asistente indicado arriba y en el mail,\n"
                . "    en un chat separado del comercial, y pedirle cosas sobre los datos de su demo (ventas del dia, stock, cargar un cliente). No lo ofrezcas\n"
                . "    por tu cuenta y no prometas mas que eso.\n";
        } else {
            $linea_del_asistente_en_reglas = "  - Asistente personal para probar durante la demo: NO DISPONIBLE todavia. No lo menciones ni prometas un numero: en la\n"
                . "    demo todavia no se prueba por WhatsApp. Si el lead pregunta por el asistente, respondele con lo que dice\n"
                . "    posicionamiento (es parte del sistema real) y nada mas.\n";
        }

        $bloque = "\n\nDEMO DIRECTA (dinamica nueva -- la demo se asigna sola: AHORA, o para el momento concreto que el lead diga):\n"
            . LeadOrigenService::encabezado_de_la_pagina($lead, $url_pagina)
            . "  Estado de su pagina: {$estado_pagina}\n"
            . "  Tienda online conectada a su demo (copiar textual): " . ($url_tienda !== '' ? $url_tienda : '(sin tienda disponible: no la menciones)') . "\n"
            . "  Email del lead: " . ($email !== '' ? $email : '(no lo tenemos)') . "\n"
            . "  Calificacion: {$linea_calificacion}\n"
            . "  Carta de acceso por mail: " . ($lead->demo_mail_sent_at ? 'ya enviada (' . $lead->demo_mail_sent_at->copy()->setTimezone(DemoDirectaService::TZ)->format('H:i') . ')' : 'todavia no enviada') . "\n"
            . "  Demo: {$estado_demo}\n"
            . $this->linea_de_la_reserva_desde_la_web($lead, $demo_vigente_asignada)
            . $linea_link_ingreso
            . "Reglas de este turno:\n"
            . LeadOrigenService::regla_de_la_pagina_al_primer_contacto($lead)
            . "  - Calificacion minima: antes de ofrecer la demo (o mientras la coordinas, si el lead ya la pidio) tenes que saber a que se dedica,\n"
            . "    cuantas personas trabajan con el y si hoy usa algun sistema (la linea Calificacion: dice que falta). Devolve\n"
            . "    guardar_calificacion {\"rubro\": \"...\", \"empleados\": N, \"sistema_actual\": \"...\"} apenas lo cuente (solo las claves que\n"
            . "    conto). Una pregunta por mensaje. estado_sugerido \"calificado\" recien cuando conto el negocio, cuantos trabajan con el\n"
            . "    (uno o mas) y si tiene sistema; el que trabaja solo recibe la demo igual pero queda en \"contactado\".\n"
            . "  - La demo se ofrece cuando el lead ya conto su rubro y su problema (calificado), o antes si el la pide. Si el\n"
            . "    bloque dice que ya abrio su pagina, podes nombrarlo (\"vi que le pegaste una mirada\").\n"
            . $regla_del_si
            . LeadOrigenService::linea_del_si_explicito($lead)
            . "  - La oferta, completa y una sola vez: es una instancia completa de la plataforma (el sistema de gestion, la tienda online\n"
            . "    conectada y el sistema de agentes de IA: el asistente para el y su equipo y el agente que atiende a sus clientes), dura\n"
            /* La duración sale de DemoTurnoTexto::duracion_en_palabras() («menos de una hora»), la misma
             * frase que dicta la reserva unas líneas más abajo y que dice el mail de acceso: una sola
             * fuente para que el agente y el mail no se contradigan. Lucas dictó «aproximadamente una hora»
             * (16/10/2026); si quiere ese texto, es una línea en duracion_en_palabras(), no acá. */
            /* Y la reserva sale de la setting, en letras (horas_en_letras), como en frase_de_la_reserva(): con la
             * ventana en 3 el bloque dice «tres horas» en todas sus líneas, no «dos» en una y «tres» en otra. */
            . "    " . DemoTurnoTexto::duracion_en_palabras() . " y se la reservamos " . self::horas_en_letras(LeadDemoSettings::get_ventana_extendida_max_horas()) . "; que la haga desde una computadora, en un lugar tranquilo y, si quiere,\n"
            . "    con la gente que decide con el; nosotros le hacemos soporte por aca mientras la recorre, gratis y sin compromiso; y si le\n"
            . "    gusta, despues coordinamos una videollamada para ver como se implementa en su negocio. Cerra con UNA pregunta: ¿la hace\n"
            . "    ahora o cuando le queda comodo? Sin grilla y sin pedir disponibilidad.\n"
            . "  - Si dice AHORA: pedi el mail (si no lo tenemos) y con el mail devolve guardar_email + agendar_demo {\"ahora\": true}.\n"
            . "    Si dijo 'en media hora' o 'en N minutos', NO es ahora: tomá la hora de ESE mensaje del lead, sumá la demora y\n"
            . "    devolvé dia y hora concretos; pedir el mail después no mueve el momento pedido. Si es ambiguo, preguntá la hora.\n"
            . "    Antes de aprobar no prometas una hora de fin: la carta y su página mostrarán el turno real al asignarse.\n"
            . "  - Si nombra un momento concreto (hoy a las 18, manana a las 10, el lunes a las 9): si no tenemos el mail pediselo primero; con\n"
            . "    el mail devolve agendar_demo {\"dia\": \"hoy|manana|pasado_manana|lunes...domingo|<dia>_proximo|+N\", \"hora\": \"HH:MM\"} y\n"
            . "    escribi esa misma hora en el mensaje (HH:MM). Minimo quince minutos desde ahora. Si solo dice una parte del dia (\"a la\n"
            . "    tarde\"), preguntale la hora antes de devolver agendar_demo. El sistema asigna la instancia para ese momento y la carta de\n"
            . "    acceso sale con ese dia y esa hora.\n"
            . "  - estado_sugerido \"solicita_disponibilidad\" cuando dijo que si y todavia no agendamos (por ejemplo, mientras le pedis el mail o\n"
            . "    la hora); \"demo_agendada\" solo junto con agendar_demo.\n"
            . $regla_de_aceptar
            . "  - El mail que sale solo (la carta de acceso) trae el DIA Y LA HORA reales de su demo, como aprovecharla y que\n"
            . "    incluye: una instancia completa con el sistema de gestion, la tienda online y el sistema de agentes. Podes\n"
            . "    decirle que le llega eso y nada mas: no inventes la hora ni nombres otra cosa que traiga el mail.\n"
            . "  - Cuando el lead pasa su mail con la demo YA asignada, o en cualquier otro momento: guardar_email con el correo,\n"
            . "    solo. El sistema le manda la carta de acceso solo. (Con la demo todavia sin asignar va junto con agendar_demo,\n"
            . "    como dice arriba.)\n"
            . $linea_del_asistente_en_reglas
            . "  - Si dice que ahora no puede y no nombra ningun momento: no agendes nada; preguntale cuando le queda comodo (una sola\n"
            . "    pregunta) o decile que cuando pueda sentarse te avise. Si nombra un momento, aplica la regla del momento concreto.\n"
            . "  - Si dice que entro y la linea Demo: dice que sigue sin ingreso, creele y segui, pero no devuelvas confirmar_ingreso como si lo\n"
            . "    hubieras verificado: el sistema lo confirma solo. Si dice que NO PUEDE ENTRAR despues de tener el link de su pagina, pasale\n"
            . "    el link de ingreso directo de arriba, copiado textual: entra derecho al sistema con la barra de videos. Si ese link dice\n"
            . "    \"todavia no disponible\", explicale el motivo con naturalidad (se esta preparando / mira el video) y no inventes otro acceso.\n"
            . "  - NUNCA solicita_disponibilidad: true, NUNCA dia_solicitado, NUNCA demo_id/demo_date/demo_start_time: el dia y la hora van\n"
            . "    SOLO adentro de agendar_demo.\n"
            . "  - No existen usuario ni contrasena: todo el acceso pasa por el boton de la pagina (o por el link de ingreso directo de arriba).";

        $pedido_temporal = app(AgendaDemoTemporalService::class)->pedido($lead);
        if ($pedido_temporal !== null) {
            $bloque .= "\n\nAUTORIDAD TEMPORAL DEL SERVIDOR (prevalece sobre interpretar el historial de nuevo):\n"
                . 'Fuente: mensaje ' . $pedido_temporal['mensaje_id'] . ', enviado ' . $pedido_temporal['anclado_en'] . ".\n";
            if ($pedido_temporal['tipo'] === 'ahora') {
                $bloque .= "La última intención explícita es AHORA. La oferta de ahora no caduca porque pasaron uno o cinco minutos. "
                    . "Si acepta, agendar_demo {\"ahora\": true}; el servidor prepara el inicio desde la aplicación. "
                    . "No conviertas una hora escrita en una oferta anterior en una falta de disponibilidad. La ocupación real indicada arriba sí manda.\n";
            } elseif ($pedido_temporal['tipo'] === 'conservar') {
                $bloque .= "El lead está esperando/entrando a SU turno. Conservá la reserva y su hora de fin. No devuelvas agendar_demo ni cancelar_demo. "
                    . "Pasar el minuto de inicio no significa que haya vencido.\n";
            } elseif ($pedido_temporal['tipo'] === 'ambiguo') {
                $bloque .= "El último pedido está incompleto o es ambiguo. Hacé una sola pregunta para aclarar día/hora; no heredes el pedido anterior ni confirmes una reserva nueva.\n";
            } else {
                $inicio = Carbon::parse($pedido_temporal['inicio'], DemoDirectaService::TZ);
                $dias = $ahora->copy()->startOfDay()->diffInDays($inicio->copy()->startOfDay(), false);
                $dia_accion = $dias === 0 ? 'hoy' : ($dias === 1 ? 'manana' : '+' . $dias);
                $motivo = $this->validar_inicio_de_demo_pedida($inicio, $ahora);
                $ventana_pedida = $directa->ventana_para($inicio);
                $instancia_pedida = $motivo === null ? $directa->instancia_libre($lead, $inicio, $ventana_pedida['fin']) : null;
                $bloque .= 'El pedido anclado es ' . $inicio->format('Y-m-d H:i') . '. El correo posterior no cambia ese día. '
                    . 'Para la acción usá dia="' . $dia_accion . '", hora="' . $inicio->format('H:i') . '". '
                    . 'Disponibilidad para ESE momento: ' . ($motivo !== null ? 'conflicto temporal: ' . $motivo : ($instancia_pedida === null ? 'sin instancia libre' : 'instancia libre')) . ".\n";
                if ($instancia_pedida !== null) {
                    $bloque .= 'Tienda para ESE turno (prevalece sobre la prevista para ahora): ' . DemoDirectaService::url_tienda($instancia_pedida['demo']) . ".\n";
                }
                $bloque .= "Si existe conflicto, no confirmes ni inventes que se ocupó por el reloj. Dejá requiere_verificacion=true con la causa real para revisar antes de negarle lo ofrecido.\n";
            }
        }

        return $bloque;
    }

    /**
     * El renglón «Link de ingreso directo a la demo» del bloque DEMO DIRECTA (misión
     * flujo-lead-landing-closer, 17/10/2026): el link con token (`Lead::demo_ingreso_url`) cuando el lead
     * puede usarlo, o el motivo por el que todavía no.
     *
     * Tres condiciones, en este orden (el primero que falla es el motivo que se informa):
     *  1. demo asignada y vigente: sin turno no hay instancia a la que entrar;
     *  2. `demo_setup_status === 'exitoso'`: antes de eso la instancia no está sembrada para él y el
     *     token, si existe, todavía no abre nada que le sirva;
     *  3. token vigente: emitido (lo emite el setup), no revocado y no vencido (DemoIngresoTokenService
     *     maneja el vencimiento; acá solo se lee).
     *
     * El link viaja en claro al modelo porque el modelo lo tiene que COPIAR; la regla del bloque le dice
     * que lo use solo si el lead dice que no puede entrar desde su página.
     *
     * @param Lead   $lead
     * @param bool   $demo_asignada_vigente Lo que ya resolvió build_demo_directa_context().
     * @param Carbon $ahora
     *
     * @return string El renglón con su salto de línea.
     */
    private function linea_del_link_de_ingreso_directo(Lead $lead, bool $demo_asignada_vigente, Carbon $ahora): string
    {
        $encabezado = '  Link de ingreso directo a la demo (SOLO si el lead dice que no puede entrar desde su pagina; copiar textual): ';

        if (! $demo_asignada_vigente) {
            return $encabezado . "(todavia no disponible: no hay demo asignada)\n";
        }

        /* `fallido` no es "se esta preparando": el armado reventó y nadie lo va a terminar solo. El agente no
         * tiene cómo arreglarlo: que no prometa el link y que lo escale. */
        if ((string) $lead->demo_setup_status === 'fallido') {
            return $encabezado . "(todavia no disponible: el armado de la demo fallo; no prometas el link, decile que lo revisa el equipo y devolve requiere_intervencion_humana: true con el motivo)\n";
        }

        if ((string) $lead->demo_setup_status !== 'exitoso') {
            return $encabezado . "(todavia no disponible: la demo se esta preparando)\n";
        }

        $token_vigente = trim((string) $lead->demo_ingreso_token) !== ''
            && $lead->demo_ingreso_token_revocado_at === null
            && ($lead->demo_ingreso_token_expira_at === null || $lead->demo_ingreso_token_expira_at->gt($ahora));

        if (! $token_vigente) {
            return $encabezado . "(todavia no disponible: el token vencio)\n";
        }

        /* Token vigente pero sin URL: la instancia no tiene `erp_spa_url` cargada. No es un token vencido, es un
         * dato que falta en el módulo de Demos. */
        $url = (string) $lead->demo_ingreso_url;
        if ($url === '') {
            return $encabezado . "(todavia no disponible: la instancia no tiene link de ingreso cargado; requiere_intervencion_humana: true si el lead lo necesita)\n";
        }

        return $encabezado . $url . "\n";
    }

    /**
     * Cuántas veces el agente le pidió el correo a este lead en las últimas doce horas.
     *
     * Se cuenta mirando lo que SALIÓ del agente (con `sent_at`), nombra el mail o el correo y PREGUNTA (lleva un
     * signo de pregunta: "te mando todo por mail" no es un pedido). Es la
     * base de la regla "a la segunda sin respuesta, links igual" del bloque DEMO DIRECTA: el modelo no
     * tiene que acordarse de cuántas veces preguntó, lo cuenta el servidor.
     *
     * @param Lead $lead
     *
     * @return int
     */
    private function contar_pedidos_del_mail(Lead $lead): int
    {
        return LeadMessage::query()
            ->where('lead_id', (int) $lead->id)
            ->where('sender', '!=', 'lead')
            ->where('is_status_event', false)
            ->whereNotNull('sent_at')
            ->where('created_at', '>=', AppTime::now()->subHours(12))
            ->where('content', 'like', '%?%')
            ->where(function ($consulta) {
                $consulta->where('content', 'like', '%mail%')->orWhere('content', 'like', '%correo%');
            })
            ->count();
    }

    /**
     * Qué le decimos al lead sobre cuánto dura la demo y cuánto se la reservamos (misión
     * demo-dos-horas-y-experiencia, 13/10/2026).
     *
     * Hasta hoy la regla del "sí" decía *"que la haga desde una computadora, en un lugar tranquilo
     * y con una hora disponible"* — una hora escrita a mano, que además pedía al lead que se
     * reservara él una hora, cuando lo que le estábamos reservando nosotros eran seis. Lucas lo dio
     * vuelta: lo que se COMUNICA es que dura poco, y aparte que el turno es generoso.
     *
     * La frase sale ENTERA de las settings. Ninguno de los dos números se escribe acá:
     *
     *   - la duración, de `LeadDemoSettings::get_duracion_minutos()` (60 hoy);
     *   - el tope de la reserva, de `get_ventana_extendida_max_horas()` (2 hoy);
     *   - la hora de fin, del turno real que le pasa el llamador.
     *
     * 🔴 Y los dos van en LETRAS, no en dígitos, y esto no es estilo: es una restricción técnica.
     * `LeadMessage::texto_menciona_una_hora()` —que gobierna la credencial de "oferta flexible" y
     * frena para revisión humana el mensaje que nombra una hora— tiene un patrón para el sufijo
     * `hs`/`h` pegado a un número, así que un "2 hs" o un "2hs" en el texto del lead lo retiene.
     * "dos horas" y "menos de una hora" no disparan ningún patrón. Si alguna vez hay que escribir
     * un número de horas en un mensaje al lead, se escribe con `horas_en_letras()`.
     *
     * La hora de fin es la única parte opcional: si el lead todavía no tiene turno y tampoco hay
     * instancia prevista, la frase se arma sin ella. Nunca se inventa una hora.
     *
     * 🔴 La hora de fin SÍ va en dígitos ("hasta las 15:37": es lo que pidió Lucas), y eso pega en
     * dos patrones del detector. Por eso el chequeo del "sí" en la demo directa la exime —a ella
     * sola, con su hora real— antes de buscar horarios: ver `sin_la_frase_de_la_reserva()`.
     *
     * Cerca de la medianoche la ventana viene recortada a las 23:59 (`ventana_desde()`), y ahí
     * "reservada dos horas" sería falso: con `$minutos_reales` por debajo del tope la frase no
     * nombra las horas y dice sólo hasta cuándo ("la tenés reservada hasta las 23:59").
     *
     * Sobre el "menos de una hora" con la duración en 60 exactos: es el texto que pidió Lucas y
     * describe bien la demo real (un recorrido guiado que no llega a la hora); los 60 minutos son
     * el techo del turno, no su duración medida. Si alguna vez la duración sube de 60, la frase se
     * adapta al siguiente tope en horas y sigue siendo verdadera.
     *
     * @param string|null $fin_hhmm       Hora de fin real del turno en "HH:MM", o null si no hay ninguna.
     * @param int|null    $minutos_reales Largo real de la ventana (inicio a fin), o null si no se sabe.
     * @param bool        $sin_hora       true para el pedido del mail, que sale ANTES de asignar la demo: no
     *                                    lleva la hora de fin, pero sí respeta el recorte de la medianoche.
     *
     * @return string Frase sin mayúscula inicial ni punto final: se incrusta en la regla del "sí".
     */
    private function frase_de_la_reserva(?string $fin_hhmm, ?int $minutos_reales = null, bool $sin_hora = false): string
    {
        /* La cuenta de la duración ("menos de una hora", "menos de dos horas"...) vive en UN solo lugar, que el
         * mail también usa: lo que el agente dice por el chat y lo que dice el mail no pueden diferir. */
        $duracion_en_palabras = 'dura ' . DemoTurnoTexto::duracion_en_palabras();

        $horas_de_reserva = LeadDemoSettings::get_ventana_extendida_max_horas();
        $tiene_fin        = $fin_hhmm !== null && trim($fin_hhmm) !== '';
        $recortada        = $tiene_fin && $minutos_reales !== null && $minutos_reales < $horas_de_reserva * 60;

        /* Sin hora (misión mail-demo-turno-y-asistente): el pedido del mail va ANTES de que la demo se asigne, y
         * la hora de fin real recién existe cuando se asigna. Se dice la duración y, si el turno va a ser entero,
         * cuánto se reserva; con la ventana recortada por la medianoche no se promete ningún número de horas. */
        if ($sin_hora) {
            $frase = $recortada
                ? $duracion_en_palabras
                : $duracion_en_palabras . '; la tenés reservada ' . self::horas_en_letras($horas_de_reserva);

            return '"' . $frase . ', para que la recorras tranquilo"';
        }

        if ($recortada) {
            $frase = $duracion_en_palabras . '; la tenés reservada hasta las ' . trim($fin_hhmm);
        } else {
            $frase = $duracion_en_palabras . '; la tenés reservada ' . self::horas_en_letras($horas_de_reserva);
            if ($tiene_fin) {
                $frase .= ', hasta las ' . trim($fin_hhmm);
            }
        }

        return '"' . $frase . ', para que la recorras tranquilo"';
    }

    /**
     * Minutos entre dos horas "HH:MM" del mismo día, o null si alguna no parsea o el resultado no
     * es positivo.
     *
     * @param mixed $desde Hora de inicio (texto libre, como `demo_start_time`).
     * @param mixed $hasta Hora de fin (texto libre, como `demo_end_time`).
     *
     * @return int|null
     */
    private static function minutos_entre_horas($desde, $hasta): ?int
    {
        $a = self::time_string_to_hhmm($desde);
        $b = self::time_string_to_hhmm($hasta);
        if (! preg_match('/^(\d{1,2}):(\d{2})$/', (string) $a, $ma) || ! preg_match('/^(\d{1,2}):(\d{2})$/', (string) $b, $mb)) {
            return null;
        }
        $minutos = ((int) $mb[1] * 60 + (int) $mb[2]) - ((int) $ma[1] * 60 + (int) $ma[2]);

        return $minutos > 0 ? $minutos : null;
    }

    /**
     * El texto del "sí" sin la frase de la reserva, para pasarlo por el detector de horarios
     * (15/10/2026, misión demo-dos-horas-y-experiencia).
     *
     * La regla del "sí" le pide al agente decir *"la tenés reservada dos horas, hasta las 15:37"*
     * (`frase_de_la_reserva()`), y "hasta las 15:37" pega en dos patrones de
     * `LeadMessage::PATRONES_DE_HORA`. Sin esta exención, cada "sí" que obedece el prompt quedaba
     * retenido con la nota "el agente escribió un horario concreto", que en ese caso es falsa.
     *
     * Se exime SÓLO esa construcción ("reservada ... hasta las HH:MM") y SÓLO si la hora es la que
     * el sistema le dio al agente: el fin del turno ya asignado o el de la ventana prevista, con
     * cinco minutos de tolerancia (el previsto se recalcula acá unos segundos después de armar el
     * prompt y puede correrse un minuto). Una hora distinta queda en el texto y el detector la
     * agarra como antes. Cualquier otra hora del mensaje, también.
     *
     * @param string $texto Texto sugerido por el modelo.
     * @param Lead   $lead  Lead del turno.
     *
     * @return string
     */
    private function sin_la_frase_de_la_reserva(string $texto, Lead $lead): string
    {
        $finales = [];
        $fin_asignado = self::time_string_to_hhmm($lead->demo_end_time);
        if (preg_match('/^\d{1,2}:\d{2}$/', (string) $fin_asignado)) {
            $finales[] = (string) $fin_asignado;
        }
        try {
            $prevista = app(DemoDirectaService::class)->elegir_prevista($lead, AppTime::now(DemoDirectaService::TZ));
            if ($prevista['fin'] !== null) {
                $finales[] = $prevista['fin']->format('H:i');
            }
        } catch (\Throwable $e) {
            /* Sin previsión no hay nada que eximir: el texto pasa entero por el detector. */
        }
        if (empty($finales)) {
            return $texto;
        }

        return (string) preg_replace_callback(
            '/reservad[ao]\s+(?:[^,.;\n]{1,30}?,?\s+)?hasta\s+las\s+(\d{1,2}):(\d{2})/iu',
            function ($m) use ($finales) {
                $dicho = (int) $m[1] * 60 + (int) $m[2];
                foreach ($finales as $fin) {
                    $partes = explode(':', $fin);
                    if (abs(((int) $partes[0] * 60 + (int) $partes[1]) - $dicho) <= 5) {
                        return 'reservada';
                    }
                }

                return $m[0];
            },
            $texto
        );
    }

    /**
     * Una cantidad de horas escrita en letras: 1 -> "una hora", 2 -> "dos horas", 12 -> "doce
     * horas".
     *
     * Cubre 1 a 12 porque ése es el clamp de la ventana extendida
     * (`LeadDemoSettings::MIN_HORAS_VENTANA` a `MAX_HORAS_VENTANA`) y también alcanza para la
     * duración, que está acotada a 240 minutos (`MAX_MINUTOS`) y como mucho da "cinco horas".
     *
     * 🔴 Existe por una razón concreta y no por estilo: lo que sale en un mensaje al lead no puede
     * nombrar un número de horas en dígitos, porque `LeadMessage::texto_menciona_una_hora()` lo
     * retiene para revisión humana ("2 hs" entra por el patrón del sufijo). Ver
     * `frase_de_la_reserva()`.
     *
     * Fuera de rango devuelve los dígitos, que es el lado seguro acá: una frase rara que alguien
     * va a ver es mejor que una frase muda. Con el clamp puesto no debería pasar nunca.
     *
     * @param int $horas Cantidad de horas.
     *
     * @return string
     */
    public static function horas_en_letras(int $horas): string
    {
        $numeros = [
            1  => 'una',
            2  => 'dos',
            3  => 'tres',
            4  => 'cuatro',
            5  => 'cinco',
            6  => 'seis',
            7  => 'siete',
            8  => 'ocho',
            9  => 'nueve',
            10 => 'diez',
            11 => 'once',
            12 => 'doce',
        ];

        if (! isset($numeros[$horas])) {
            return $horas . ($horas === 1 ? ' hora' : ' horas');
        }

        return $numeros[$horas] . ($horas === 1 ? ' hora' : ' horas');
    }

    /**
     * La línea "Estado de su pagina" del bloque DEMO DIRECTA (misión experiencia-landing,
     * 11/9/2026): qué hizo el lead con su página como landing, leído de los tres eventos que la
     * página reporta (`DemoExperienciaController::store_evento_json()`).
     *
     * Una de cuatro frases, de la más fuerte a la más débil: pidió la demo desde el botón, llegó al
     * final, la abrió (con cuántas veces), o todavía no la abrió. UNA sola consulta, agrupada por
     * nombre: este bloque se arma en cada sugerencia y no puede costar tres idas a la base. Es la
     * misma lectura que hace la fila "Página de experiencia" del panel
     * (`LeadController::pagina_de_experiencia_del_lead()`), que la resuelve sobre la consulta de
     * eventos que el roadmap ya paga.
     *
     * Horas en la zona de la demo (`DemoDirectaService::TZ`). Si la apertura no fue hoy se agrega
     * el día ("el 10/9 a las 14:32"): un "la abrio a las 14:32" pelado de hace tres días haría que
     * el agente diga "recién" sobre algo viejo.
     *
     * @param Lead   $lead
     * @param Carbon $ahora Reloj del turno, ya en DemoDirectaService::TZ.
     *
     * @return string
     */
    private function describir_estado_de_la_pagina(Lead $lead, Carbon $ahora): string
    {
        $filas = DemoEventoRecibido::query()
            ->where('lead_id', $lead->id)
            ->whereIn('nombre', DemoExperienciaController::EVENTOS_PAGINA)
            ->selectRaw('nombre, MIN(ocurrido_at) as primera, COUNT(*) as cantidad')
            ->groupBy('nombre')
            ->get()
            ->keyBy('nombre');

        $abierta = $filas->get(DemoExperienciaController::EVENTO_PAGINA_ABIERTA);
        $final   = $filas->get(DemoExperienciaController::EVENTO_PAGINA_FINAL);
        $cta     = $filas->get(DemoExperienciaController::EVENTO_CTA_TOCADO);

        if ($cta !== null && ! empty($cta->primera)) {
            return 'pidio la demo desde la pagina ' . $this->momento_de_pagina_legible((string) $cta->primera, $ahora);
        }

        if ($abierta === null || empty($abierta->primera)) {
            return 'todavia no la abrio';
        }

        $cuando = $this->momento_de_pagina_legible((string) $abierta->primera, $ahora);

        if ($final !== null && ! empty($final->primera)) {
            return 'la abrio ' . $cuando . ' y llego al final';
        }

        $veces = (int) $abierta->cantidad;

        return 'la abrio ' . $cuando . ' (' . $veces . ($veces === 1 ? ' vez' : ' veces') . ')';
    }

    /**
     * "a las 14:32" si fue hoy, "el 10/9 a las 14:32" si no, en la zona de la demo.
     *
     * @param string $ocurrido_at Valor crudo de la base (hora de la app, que es la de Argentina).
     * @param Carbon $ahora       Reloj del turno, ya en DemoDirectaService::TZ.
     *
     * @return string
     */
    private function momento_de_pagina_legible(string $ocurrido_at, Carbon $ahora): string
    {
        $momento = Carbon::parse($ocurrido_at)->setTimezone(DemoDirectaService::TZ);

        if ($momento->isSameDay($ahora)) {
            return 'a las ' . $momento->format('H:i');
        }

        return 'el ' . $momento->format('j/n') . ' a las ' . $momento->format('H:i');
    }

    /**
     * Bloque "COORDINACIÓN DE LA LLAMADA CON EL CLOSER" (grupo 307, prompt 04): huecos reales del
     * closer (armados con CloserAgendaService, grupo 307, prompt 02) y las instrucciones del tramo
     * post-demo. Sin este bloque el agente tiene las acciones (agendar_llamada_closer,
     * descartar_llamada_closer, posponer_check_fin_demo) pero no sabe qué horarios existen, y va a
     * inventarlos (lead #232, @contexto/estado_y_decisiones.md §3.22) -- por eso el caso de agenda
     * vacía se dice EXPLÍCITAMENTE en vez de omitirse.
     *
     * @param Lead $lead
     *
     * @return string
     */
    private function build_coordinacion_llamada_closer_context(Lead $lead): string
    {
        /*
         * REESCRITO el 17/10/2026 (misión flujo-lead-landing-closer, decisión de Lucas). Hasta hoy
         * este bloque traía los huecos reales del calendario del closer (CloserAgendaService) y el
         * agente coordinaba día y hora con agendar_llamada_closer. Lucas lo cambió: el objetivo del
         * tramo es que el lead ACEPTE la videollamada con Thomás, y el día y la hora los coordina
         * Thomás, no el agente. Sin horarios no hay horarios que inventar (el modo de falla del lead
         * #232), así que el bloque ya no consulta el calendario: es texto fijo con el nombre del closer
         * (NOMBRE_DEL_CLOSER) y las dos acciones del tramo (confirmar_interes_closer /
         * descartar_llamada_closer). agendar_llamada_closer sigue existiendo en el servidor por
         * compatibilidad con recursos viejos en caché, pero este bloque ya no lo nombra.
         */
        $closer = self::NOMBRE_DEL_CLOSER;

        return "\n\nCOORDINACIÓN DE LA LLAMADA CON " . mb_strtoupper($closer, 'UTF-8') . " (asesor comercial):\n"
            . "- Cuando el lead confirme que terminó la demo, preguntale primero si pudo recorrerla y si le sirvió. No propongas la\n"
            . "  llamada sobre el reloj.\n"
            . "- El objetivo de este tramo es que acepte una videollamada de 20 a 40 minutos con {$closer}. Explicale para qué: resolver\n"
            . "  las dudas técnicas que le hayan quedado (qué se puede y qué no), y armar juntos la estrategia para implementar la\n"
            . "  plataforma en su negocio, con toda su información cargada y con soporte, para que en menos de una semana ya estén\n"
            . "  trabajando con ella.\n"
            . "- Si acepta: devolvé confirmar_interes_closer: true y decile que el equipo revisa cómo le fue y coordina con él por acá\n"
            . "  la videollamada. NO prometas que {$closer} ya recibió un aviso ni que le va a escribir automáticamente.\n"
            . "  NO ofrezcas horarios ni links de reunión: primero lo revisa Lucas y después se coordina la llamada.\n"
            . "- Si no quiere avanzar: devolvé descartar_llamada_closer: {\"motivo\": \"...\"}, sin insistir ni rebatir.\n"
            . "- Si pregunta precio: la inversión depende de lo que necesite su implementación y lo evalúa {$closer} en la llamada; la\n"
            . "  mensualidad sí se puede adelantar (recurso precios).\n"
            . "  Esta regla POST-DEMO prevalece sobre los escalones de precio anteriores: NO preguntes cuánto pensaba invertir,\n"
            . "  no cotices la puesta en marcha ni digas que ya se lo cotizaste. Respondé corto y cerrá con UNA pregunta sobre la llamada.\n"
            . "- Si plantea algo técnico o una necesidad puntual: el sistema se adapta y lo que no esté tal cual se desarrolla a medida\n"
            . "  para su negocio; por eso la charla es con {$closer}, que se lo confirma y, si algo no se puede, se lo explica. No afirmes\n"
            . "  que una función concreta existe si no está en tus recursos.\n"
            . "- Si dice que todavía no terminó, devolvé posponer_check_fin_demo con los minutos que dé a entender (\"dame 20 minutos\"\n"
            . "  -> 20; \"estoy viendo compras\" -> estimá un valor razonable). No vuelvas a preguntarle en el mismo turno.";
    }

    /**
     * Arma el historial de la conversación tal como lo lee un modelo de IA: una línea por turno,
     * con fecha, quién habla y el texto.
     *
     * 🔴 Es EL lugar donde se decide qué cuenta como conversación y qué no (mensajes borrados del
     * contexto, bloques de error internos, reacciones, formularios de WhatsApp Flow, sugerencias
     * que nunca se enviaron, textos editados al aprobar). Salió de `build_user_content()` sin
     * cambiar una línea de su lógica para que lo use también el redactor de recordatorios
     * (`LeadReminderComposer`): copiar estos filtros a otro servicio los haría divergir en silencio,
     * y esa es justo la familia de errores del 25/8/2026 (el bug de la causa inventada). Si hay que
     * cambiar qué ve la IA del hilo, se cambia acá y lo ven todos.
     *
     * @param Lead $lead Lead; sus mensajes se cargan por la relación `messages` si no lo estaban.
     *
     * @return string Historial, con un salto de línea al final de cada turno ('' si no hay turnos).
     */
    public function historial_de_la_conversacion(Lead $lead): string
    {
        $historial = '';

        /* Misión wa-conversaciones-lead (27/11/2026): además del hilo con Martín, el historial lleva lo que Lucas habló con el lead
         * por su WhatsApp personal y lo que el lead charló en soporte (los últimos 30 de cada canal, ya con su etiqueta). Los turnos
         * extra se INTERCALAN por fecha SIN reordenar los `lead_messages`: cada uno sale justo antes del primer mensaje del lead cuya
         * `created_at` es posterior a su momento (si empatan, después del del lead). Así el orden del hilo de siempre queda idéntico y,
         * sin turnos extra, la salida es byte a byte la de antes. El interruptor `lead_historial_otros_canales` ('0') lo apaga sin
         * deploy; cualquier falla de esta parte se registra y deja el historial como estaba (nunca rompe a Martín). */
        $turnos_extra = [];
        if ((string) \App\Models\AdminSetting::get('lead_historial_otros_canales', '1') === '1') {
            try {
                $turnos_extra = app(\App\Services\Conversations\SubjectConversationsService::class)->history_turns_for_lead($lead);
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('Historial de Martín: no se pudieron leer los otros canales.', ['lead_id' => $lead->id, 'error' => get_class($e)]);
                $turnos_extra = [];
            }
        }
        $siguiente_extra = 0;

        foreach ($lead->messages as $msg) {
            /* Turnos de otros canales que ocurrieron antes de este mensaje del lead. */
            if ($msg->created_at) {
                while ($siguiente_extra < count($turnos_extra) && $turnos_extra[$siguiente_extra]['momento']->lt($msg->created_at)) {
                    $historial .= $turnos_extra[$siguiente_extra]['linea'];
                    $siguiente_extra++;
                }
            }

            /* Saltar mensajes que el operador marcó como eliminados del contexto de IA. */
            if ($msg->deleted_from_context) {
                continue;
            }

            /* 🔴 Bloques rojos de error interno (is_error, siempre junto con is_status_event): NUNCA
             * se enviaron al lead. Son diagnóstico para el admin en el hilo, no turnos de la
             * conversación, y meterlos acá los convierte en algo que el modelo lee como si el lead
             * lo hubiera recibido. El caso concreto (25/8/2026): cuando una sugerencia caduca
             * esperando aprobación, LeadConversationErrorLogger escribe "el horario que este mensaje
             * ofrecía dejó de estar disponible"; el modelo leía esa línea y le repetía al lead una
             * causa que nadie le dijo —el bug de la causa inventada, entrando por la única puerta
             * que los prompts aislados no cubren, porque este es el único que lleva historial. */
            if ((bool) $msg->is_error) {
                continue;
            }

            /* $sender se asigna primero para poder usarlo en los filtros siguientes. */
            $sender = (string) $msg->sender;

            /* Reacciones de WhatsApp no son mensajes de texto del lead (legacy o mal parseadas). */
            if ((string) ($msg->kind ?? '') === 'reaction') {
                continue;
            }
            if ($sender === 'lead' && LeadWhatsappReactionService::is_legacy_reaction_content((string) $msg->content)) {
                continue;
            }

            /* FIX (grupo 186, prompt 02, 22/7/2026): un WhatsApp Flow (formulario nativo de
             * Meta, externo a ComercioCity) se guarda en base con `kind = 'flow'` y una nota
             * corta y legible (ver WhatsappWebhookController::format_whatsapp_flow_note()), para
             * que el setter la vea limpia en el chat. Acá, al armar el contexto que recibe la
             * IA, se reconstruye el bloque completo de instrucciones (self::FLOW_NOTE_INSTRUCCION)
             * componiéndolo con esa nota corta, para que el agente siga recibiendo exactamente la
             * misma información y la misma prohibición que antes de este cambio. */
            if ((string) ($msg->kind ?? '') === 'flow') {
                $fecha_flow = $msg->created_at ? $msg->created_at->format('d/m/Y H:i') : '';
                $nota_flow  = trim((string) $msg->content);
                $historial .= "[{$fecha_flow}] NOTA DE SISTEMA (no es un mensaje escrito por el lead): "
                    . "{$nota_flow}. " . self::FLOW_NOTE_INSTRUCCION . "\n";

                continue;
            }
            $status = (string) $msg->status;
            $label = strtoupper($sender);
            // Audio: content es la transcripción Kapso; el prefijo orienta a Claude como en soporte.
            if ($sender === 'lead' && (string) ($msg->kind ?? 'text') === 'audio') {
                $label = 'LEAD (audio transcripto)';
            }
            $fecha = $msg->created_at ? $msg->created_at->format('d/m/Y H:i') : '';

            /* Sugerencia de Claude que el setter no envió (canceló envío automático o rechazó). */
            if ($sender === 'sistema' && $status === 'rechazado') {
                $body = LeadWhatsAppPasteCleaner::clean_export_paste(LeadAtribucionService::contenido_para_agente($msg));
                $historial .= "[{$fecha}] SISTEMA (sugerencia no enviada al lead): {$body}\n";

                continue;
            }

            /* Si el setter aprobó con ajustes, usar el texto enviado y marcar el historial para Claude. */
            $edited = trim((string) ($msg->edited_content ?? ''));
            if ($edited !== '') {
                $label .= ' (enviado con ajuste)';
                $body = LeadWhatsAppPasteCleaner::clean_export_paste($edited);
            } else {
                $body = LeadWhatsAppPasteCleaner::clean_export_paste(LeadAtribucionService::contenido_para_agente($msg));
            }
            $historial .= "[{$fecha}] {$label}: {$body}\n";

            /* Ronda 7 (Seba #2492): el agente tiene que ver que el lead mandó un archivo; sin esto pedía «mandámela» con el Excel ya
               recibido. Una planilla ya quedó en manos del equipo (tarea para importarla). */
            if ($sender === 'lead') {
                foreach ($msg->attachments as $adjunto) {
                    $nombre = trim((string) ($adjunto->display_filename !== null ? $adjunto->display_filename : 'archivo'));
                    $es_planilla = preg_match('/\.(?:xlsx?|csv|ods)$/i', $nombre) === 1;
                    $historial .= "[{$fecha}] NOTA DE SISTEMA: [El lead mandó un archivo: {$nombre}" . ($es_planilla ? ' — ya se le pasó al equipo' : '') . "]\n";
                }
            }
        }

        /* Los turnos de otros canales posteriores a todo el hilo del lead. */
        while ($siguiente_extra < count($turnos_extra)) {
            $historial .= $turnos_extra[$siguiente_extra]['linea'];
            $siguiente_extra++;
        }

        return $historial;
    }

    /**
     * Construye el contenido user con historial y datos del lead.
     *
     * Si se proporciona $availability_context, se agrega al final del contenido
     * para que Claude pueda sugerir horarios concretos de demo al setter.
     *
     * @param Lead   $lead                 Lead con mensajes cargados.
     * @param bool   $is_followup          true si el trigger fue inactividad del lead.
     * @param string $availability_context Contexto de slots disponibles; vacío si no aplica.
     *
     * @return string Contenido listo para enviar como mensaje user a la API.
     */
    protected function build_user_content(Lead $lead, bool $is_followup, string $availability_context = '', ?string $intencion_forzada = null, bool $demo_directa = false): string
    {
        /* El historial sale de historial_de_la_conversacion(): ahí viven los filtros del hilo. */
        $historial = $this->historial_de_la_conversacion($lead);

        $extra = $is_followup
            ? "\nATENCIÓN: seguimiento automático por inactividad del lead. Generá un mensaje de seguimiento apropiado.\n"
            : '';

        /* Intención forzada por el operador (botón "Ofrecer/agendar demo", ver
         * LeadController::offer_demo_json()). Se agrega, no reemplaza: is_followup y la intención
         * forzada nunca coinciden en la práctica (el botón manual no es un seguimiento automático),
         * pero si algún día lo hicieran, las dos instrucciones tienen que llegarle al modelo. */
        if ($intencion_forzada !== null && $intencion_forzada !== '') {
            $extra .= "\n{$intencion_forzada}\n";
        }

        $demo = $lead->demo_date ? $lead->demo_date->format('Y-m-d') : '';

        /*
         * Fecha y hora actual en Argentina para que Claude pueda calcular referencias
         * temporales relativas ("dentro de 5 días", "el viernes que viene", etc.)
         * tanto en la primera como en la segunda llamada.
         */
        $now_ar    = AppTime::now();
        $day_names = ['domingo', 'lunes', 'martes', 'miércoles', 'jueves', 'viernes', 'sábado'];
        $fecha_hoy = ucfirst($day_names[$now_ar->dayOfWeek])
            . ' ' . $now_ar->format('d/m/Y')
            . ', ' . $now_ar->format('H:i') . 'hs (hora Argentina)';

        /* Primer nombre para el trato (misión experiencia-landing, 11/9/2026; decisión de Lucas del
         * 8/9 reiterada el 11/9): `Contacto:` sigue llevando el nombre completo porque es el dato,
         * pero el modelo saludaba con nombre y apellido ("Hola Juan Pérez") porque era lo único que
         * veía. La línea va con el salto de línea adentro para que, sin nombre, no quede un renglón
         * vacío en el prompt. */
        $primer_nombre       = trim((string) $lead->contact_first_name);
        $linea_primer_nombre = $primer_nombre !== ''
            ? "Tratalo por su primer nombre: {$primer_nombre} (nunca por nombre y apellido)\n"
            : '';

        $txt = <<<TXT
FECHA Y HORA ACTUAL: {$fecha_hoy}

Conversación del lead:
{$historial}

Estado actual: {$lead->status}
Última actualización lead: {$lead->updated_at}
Contacto: {$lead->contact_name} | Empresa: {$lead->company_name}
{$linea_primer_nombre}Teléfono: {$lead->phone} | Email: {$lead->email}
Rubro/tipo negocio: {$lead->business_type}
Notas internas: {$lead->notes}
Demo fecha: {$demo}
{$extra}
TXT;

        /* Leads de otros medios (misión leads-referidos-compromisos, E1): cómo llegó, quién lo refirió y lo ya hablado. */
        $bloque_de_origen = app(LeadAltaExternaService::class)->bloque_para_el_agente($lead);
        if ($bloque_de_origen !== '') {
            $txt .= "\n\n" . $bloque_de_origen;
        }

        /* Tablero de Juan (E1): lo que Juan habló por teléfono con el lead (las últimas 5 llamadas), para no repreguntarlo. */
        $bloque_de_llamadas = app(LeadLlamadaService::class)->bloque_para_agente($lead);
        if ($bloque_de_llamadas !== '') {
            $txt .= "\n\n" . $bloque_de_llamadas;
        }

        /* Compromisos de contacto (misión leads-referidos-compromisos, E2): si ya quedó acordado cuándo se retoma el contacto,
           Martín lo sabe y no propone otro día. Vacío con el motor apagado o sin compromiso abierto. */
        $bloque_del_compromiso = app(LeadCompromisoService::class)->bloque_para_el_agente($lead);
        if ($bloque_del_compromiso !== '') {
            $txt .= "\n\n" . $bloque_del_compromiso;
        }

        /* Inyectar disponibilidad de demos si se provee (segunda llamada con slots). */
        if ($availability_context !== '') {
            $txt .= "\n\nDISPONIBILIDAD DE DEMOS:\n{$availability_context}";
        }

        /* Inyectar el objetivo activo según el estado de la demo.
         * Este bloque le indica a Claude qué debe perseguir en cada momento del ciclo de la demo,
         * de forma análoga a cómo persigue el agendamiento cuando solicita disponibilidad.
         * El detalle fino de comportamiento está en el protocolo (sección CICLO DE LA DEMO). */
        $lead_status_for_context = (string) $lead->status;

        /*
         * FIX (grupo 212, prompt 01, 24/7/2026 — bug real, lead #451): los datos de acceso a la
         * demo (link + documento) se inyectan ahora en TODO el tramo de demo
         * (ESTADOS_REQUIEREN_SUPERVISION_AGENDAMIENTO), no solo en ingresando_demo, para que el
         * agente los tenga disponibles apenas el lead los pida, en cualquier estado del ciclo.
         * Se agrega antes de resolver el objetivo puntual de cada estado (el if de abajo).
         */
        /*
         * FIX (correctivo grupo 308/prompt 03, fix B): para la dinámica NUEVA el link de la
         * página inmersiva no depende de ningún dato que se genere recién con la demo agendada
         * -- es solo el `uuid` del lead, que existe desde que el lead se crea. Por eso este bloque
         * NO se gatea por ESTADOS_REQUIEREN_SUPERVISION_AGENDAMIENTO (ese gate usa el status YA
         * PERSISTIDO, y hay un turno real donde el status persistido todavía no refleja que Claude
         * está por confirmar demo_agendada en la respuesta que se está armando ahora mismo). Se
         * inyecta siempre que el lead use la dinámica nueva, sin importar su status.
         */
        if (LeadFlujoEntradaService::oculta_la_demo($lead)) {
            /* Lead del flujo de entrada que todavía no pidió la demo (misión embudo-prueba-martin-precios): ni la
             * página de acceso ni la demo directa; sólo el bloque corto de qué hacer si la pide con sus palabras.
             * La segunda llamada (con disponibilidad) no necesita esto: sin demo oculta es la única que llega con un
             * `solicita_disponibilidad` válido, y ahí `oculta_la_demo()` ya da false. */
            $txt .= LeadFlujoEntradaService::bloque_de_la_demo_a_pedido((string) $lead->status);
        } elseif ($demo_directa) {
            /* Demo directa (misión demo-agendado-directo): el bloque trae los dos links, el email,
             * el estado de la demo y si hay instancia libre. Reemplaza al de la página inmersiva. */
            $txt .= $this->build_demo_directa_context($lead);
        } elseif ($lead->usa_experiencia_demo_nueva()) {
            $demo_experiencia_context = $this->build_demo_experiencia_context($lead);
            if ($demo_experiencia_context !== '') {
                $txt .= $demo_experiencia_context;
            }
        } elseif (in_array($lead_status_for_context, self::ESTADOS_REQUIEREN_SUPERVISION_AGENDAMIENTO, true)) {
            // Dinámica actual: el bloque viejo sigue gateado por el tramo de agendamiento, porque
            // depende del link real de la demo y del doc_number -- datos que solo existen una vez
            // que hay demo asignada. Los dos bloques son excluyentes (nunca los dos a la vez).
            $demo_access_context = $this->build_demo_access_context($lead);
            if ($demo_access_context !== '') {
                $txt .= $demo_access_context;
            }
        }

        if ($lead_status_for_context === 'demo_agendada' && $lead->usa_experiencia_demo_nueva()) {
            /* Dinámica nueva: el acceso es la página (link de arriba), no hay credenciales. Hasta
             * el 10/9/2026 este estado recibía el bloque de abajo, que habla de usuario y
             * contraseña, y el `.md` de demo_ciclo tenía que desmentirlo. */
            /* Con la demo para un momento futuro (agendar_demo {dia, hora}, 17/10/2026) el botón de su página
             * está en "antes" (cuenta regresiva): apurarlo a entrar sería mandarlo contra un botón apagado. El
             * objetivo "que entre" vale recién cuando el turno arrancó. */
            $inicio_del_turno = $this->inicio_del_turno_de($lead);
            if ($inicio_del_turno !== null && $inicio_del_turno->gt(AppTime::now(DemoDirectaService::TZ))) {
                $txt .= "\n\nCONTEXTO DE DEMO - INGRESO (dinámica nueva, turno TODAVÍA NO ARRANCÓ):\n"
                    . "La demo del lead quedó para el " . $inicio_del_turno->format('d/m') . " a las " . $inicio_del_turno->format('H:i') . ". El botón de su\n"
                    . "página se habilita a esa hora (antes muestra la cuenta regresiva): NO lo apures a entrar ni le digas que\n"
                    . "ya puede. Si pregunta, decile desde cuándo se habilita y que mientras tanto puede completar el formulario y\n"
                    . "mirar el video de introducción en su página (link copiado textual del bloque de arriba). Si dice que a esa\n"
                    . "hora no va a poder, cancelar_demo: true (y agendar_demo con el día y la hora nuevos si nombra otro momento).\n"
                    . "NO hay usuario, contraseña ni documento de prueba. No devuelvas confirmar_ingreso.";
            } else {
            $txt .= "\n\nCONTEXTO DE DEMO - INGRESO (dinámica nueva):\n"
                . "El lead tiene la demo asignada y todavía no entró de verdad. El sistema detecta solo el ingreso\n"
                . "cuando abre la demo desde su página; si te escribe antes, tu objetivo es que entre.\n"
                . "Si dice que no puede entrar, volvé a pasarle el link de su página (copiado textual del bloque de\n"
                . "arriba): ahí mira el video de introducción y entra con un botón. Si ya tiene el link de su página y\n"
                . "sigue sin poder entrar, pasale el link de ingreso directo del bloque DEMO DIRECTA (si está disponible),\n"
                . "copiado textual: entra derecho al sistema. NO hay usuario, contraseña ni documento de prueba, y no\n"
                . "existe ningún mail con credenciales.\n"
                . "Si dice que ya entró, creele y seguí la conversación, pero NO devuelvas confirmar_ingreso como si lo\n"
                . "hubieras verificado: el estado lo mueve el ingreso real que detecta el sistema. Si dice claramente que\n"
                . "no va a poder o no quiere entrar, devolvé marcar_no_ingreso: true. Si intentaste resolverlo y aun así\n"
                . "no puede, devolvé requiere_intervencion_humana: true con motivo_intervencion claro.";
            }
        } elseif ($lead_status_for_context === 'demo_agendada') {
            /* El lead está en el tramo de la demo agendada, todavía sin confirmar el ingreso real
             * (con demo v2 conectada, ese ingreso lo detecta solo DemoEventosController apenas
             * abre el Magic Link -- este bloque cubre el caso en que escribe ANTES de eso, ya sea
             * porque no puede entrar o porque avisa por chat que ya está adentro). */
            $txt .= "\n\nCONTEXTO DE DEMO - INGRESO:\n"
                . "El lead tiene la demo agendada y todavía no se confirmó que haya podido ingresar al sistema.\n"
                . "\n"
                . "Tu objetivo es asegurarte de que entre. Si dice que tuvo un problema para entrar,\n"
                . "pasale los datos exactos que figuran en DATOS DE ACCESO DEL LEAD (link, usuario y contraseña).\n"
                . "NUNCA uses un número de documento diferente al que figura arriba.\n"
                . "Cuando el lead confirme que ya entró (infieras de su mensaje, no por una palabra exacta),\n"
                . "devolvé la acción confirmar_ingreso: true en el JSON.\n"
                . "Si el lead dice claramente que no va a poder o no quiere entrar, devolvé marcar_no_ingreso: true.\n"
                . "Si intentaste resolver el acceso y aun así no puede, devolvé requiere_intervencion_humana: true\n"
                . "con motivo_intervencion claro.";
        } elseif ($lead_status_for_context === 'demo_en_curso') {
            /* El lead ya está dentro de la demo, haciendo el recorrido. */
            $txt .= "\n\nCONTEXTO DE DEMO - EN CURSO:\n"
                . "El lead ya está dentro de la demo. Respondé cualquier duda técnica que tenga sobre el sistema\n"
                . "con naturalidad. Pero tu objetivo permanente es saber cuándo terminó la demo: si ya se le\n"
                . "preguntó si terminó y responde otra cosa, respondele lo que pregunte y volvé a preguntar al\n"
                . "final si ya terminó. No te quedes esperando pasivamente.\n"
                . "Cuando infieras que el lead terminó la demo (aunque te lo diga indirectamente, o te diga que sí\n"
                . "y encima te haga una pregunta), devolvé confirmar_fin_demo: true, respondé lo que haya que\n"
                . "responder, y dejá que el sistema lo avance.\n"
                . "Si en cambio te dice explícitamente que le falta un rato (\"estoy viendo lo de compras\",\n"
                . "\"dame 20 minutos\"), devolvé posponer_check_fin_demo con los minutos que pidió (entre 5 y 120;\n"
                . "si no dio un número, usá tu criterio dentro de ese rango) para que el sistema no lo interrumpa\n"
                . "antes de esa demora.";
        } elseif ($lead_status_for_context === 'demo_pendiente_de_terminar') {
            /* El lead volvió a escribir después de que el sistema no pudo confirmar el fin de la demo. */
            $txt .= "\n\nCONTEXTO DE DEMO - PENDIENTE DE TERMINAR:\n"
                . "Se había dado por no confirmada la finalización de la demo de este lead, pero volvió a escribir.\n"
                . "Si de su mensaje se infiere que efectivamente terminó la demo, devolvé confirmar_fin_demo: true.\n"
                . "Si todavía está en la demo, seguí ayudándolo y volvé a perseguir saber cuándo termina.\n"
                . "Si te dice explícitamente que le falta un rato, devolvé posponer_check_fin_demo con los minutos\n"
                . "que pidió (entre 5 y 120).";
        } elseif ($lead_status_for_context === 'closer_activo') {
            /* Post-llamada: el lead ya tuvo la demo con el closer y puede mencionar socios u otros contactos. */
            $txt .= "\n\nCONTEXTO POST-LLAMADA - CLOSER ACTIVO:\n"
                . "El lead ya tuvo la llamada de cierre con el closer. Si en su mensaje menciona explícitamente\n"
                . "a otra persona que participa en la decisión (socio, cónyuge, contador, etc.) con nombre\n"
                . "y/o número de teléfono, devolvé la acción sugerir_socio con los datos detectados.\n"
                . "Solo usar cuando el lead lo mencione con datos de contacto concretos. Si no hay socio nuevo,\n"
                . "omití sugerir_socio o ponelo en null.";
        }

        /*
         * Coordinación de la llamada con el closer (grupo 307, prompt 04). Independiente del
         * if/elseif de arriba a propósito: se inyecta ADEMÁS del bloque de cada estado (no lo
         * reemplaza), en los TRES estados del tramo post-demo -- demo_en_curso,
         * demo_pendiente_de_terminar y demo_realizada -- no solo el último. Mismo bug que hubo
         * que corregir en el grupo 320: el turno en que el lead dice "sí, me sirvió" puede ser el
         * MISMO en que se confirma el fin de la demo, y en ese momento el status persistido
         * todavía puede ser demo_en_curso. Si el bloque solo se inyectara desde demo_realizada,
         * faltaría justo en el turno que más importa. Solo dinámica nueva.
         */
        $estados_coordinacion_llamada = ['demo_en_curso', 'demo_pendiente_de_terminar', 'demo_realizada'];
        if ($lead->usa_experiencia_demo_nueva() && in_array($lead_status_for_context, $estados_coordinacion_llamada, true)) {
            $coordinacion_llamada_context = $this->build_coordinacion_llamada_closer_context($lead);
            if ($coordinacion_llamada_context !== '') {
                $txt .= $coordinacion_llamada_context;
            }
        }

        /* Precios vigentes, desde la fuente del admin (E1 de embudo-whatsapp-precios): en TODAS las llamadas y
         * ANTES del bloque de la oferta, que tiene que seguir siendo el último. Cuenta como respaldo del gate
         * bajo `precios_vigentes` (FUENTE_PRECIOS_VIGENTES). */
        $txt .= "\n\n" . PreciosVigentesSettings::bloque_para_el_agente() . "\n";

        /* La oferta de la prueba gratis al lead de la web (misión martin-link-prueba-landing, 13/11/2026):
         * va ÚLTIMA, después de los bloques de la demo, porque los pisa (calificar, ofrecer y agendar la
         * demo). Vacío para el lead al que no se le hizo la oferta y que no tiene prueba. */
        /* Con el flujo de entrada nuevo prendido (E2 de embudo-whatsapp-precios), su bloque REEMPLAZA al de la oferta de la
         * web: trae los puntos obligatorios del turno, el link a pedido y la implementación pedida. Vacío si el flujo está
         * apagado o el lead está en otro estado (con su prueba, rige «YA CREO SU PRUEBA»; en la demo, el flujo de la demo). */
        $bloque_del_flujo = LeadFlujoEntradaService::bloque_para_el_agente($lead);
        $txt .= $bloque_del_flujo !== '' ? $bloque_del_flujo : LeadOfertaDePruebaService::bloque_para_el_agente($lead);

        /* Tema ya derivado a una persona (U3): el agente no lo repite ni promete plazos, y sigue con el resto. */
        /* Sólo con motivo: la marca vieja (de hace meses, sin motivo) no lleva el bloque; toda escalada nueva guarda su intervencion_motivo. */
        if ((bool) $lead->requiere_intervencion_humana && $lead->intervencion_motivo !== null) {
            $motivo_derivado = trim((string) $lead->intervencion_motivo) !== '' ? trim((string) $lead->intervencion_motivo) : 'revisión humana de la conversación';
            $txt .= "\nTEMA DERIVADO A UNA PERSONA: " . $motivo_derivado . ". Ya le dijiste que lo consulta una persona del equipo; no lo repitas ni prometas plazos. Seguí contestando todo lo demás.\n";
        }

        /* Cliente que escribe a ventas (U7): no se le vende, se lo manda a Soporte. */
        $txt .= LeadPideBajaDetector::bloque_de_cliente_para_el_agente($lead);

        $txt .= "\n¿Qué respuesta sugerís y en qué estado debería quedar el lead?";

        return $txt;
    }

    /**
     * Extrae y decodifica el JSON de la respuesta de Claude.
     *
     * Claude a veces autocorrige dentro de la misma respuesta (primer JSON incorrecto,
     * texto intermedio y segundo JSON correcto). En ese caso se retorna el último
     * bloque JSON válido encontrado, no el span completo entre el primer { y el último }.
     *
     * @param string $raw Texto crudo devuelto por la API (puede tener texto extra fuera del JSON).
     *
     * @throws \RuntimeException Si no se encuentra un JSON válido en la respuesta.
     *
     * @return array<string, mixed>
     */
    protected function parse_json_response(string $raw): array
    {
        // Candidatos JSON válidos encontrados al recorrer cada apertura `{`.
        $candidates = [];
        // Posición desde la cual buscar la próxima apertura `{`.
        $pos = 0;

        while (($start = strpos($raw, '{', $pos)) !== false) {
            // Probar desde el `}` más a la derecha hacia atrás hasta emparejar con este `{`.
            $end = strrpos($raw, '}');

            while ($end !== false && $end >= $start) {
                // Fragmento candidato entre el `{` actual y el `}` en evaluación.
                $candidate = substr($raw, $start, $end - $start + 1);
                $decoded   = json_decode($candidate, true);

                if (is_array($decoded)) {
                    $candidates[] = $decoded;
                    break;
                }

                // Si no decodifica, probar con el `}` anterior más cercano a este `{`.
                $prev_end_relative = strrpos(substr($raw, $start, $end - $start), '}');

                if ($prev_end_relative === false) {
                    break;
                }

                $end = $start + $prev_end_relative;
            }

            $pos = $start + 1;
        }

        /* Ronda 5 (Rubén #2358): respuestas en markdown (```json … ```) o prosa con el objeto adentro y saltos de línea LITERALES
         * dentro de las cadenas. `json_decode` las rechaza y el barrido de arriba sólo veía sub-objetos (la ficha para Juan), que
         * tomaba por el paquete. Se suman los objetos balanceados del texto, ya reparados. */
        foreach ($this->objetos_json_del_texto($raw) as $objeto) {
            $candidates[] = $objeto;
        }

        if (empty($candidates)) {
            throw new \RuntimeException('Claude no devolvió JSON válido: '.$raw);
        }

        /*
         * Priorizar el último candidato que contenga 'mensaje_sugerido': eso garantiza
         * que nunca se devuelva un sub-objeto anidado (como agendar_demo) en lugar del
         * objeto raíz. Si ningún candidato tiene 'mensaje_sugerido', usar el último
         * válido como fallback (comportamiento original para respuestas sin esa clave).
         */
        $candidates_with_mensaje = array_filter($candidates, function ($c) {
            return array_key_exists('mensaje_sugerido', $c);
        });

        $elegido = ! empty($candidates_with_mensaje) ? end($candidates_with_mensaje) : end($candidates);

        /* Misión martin-mensaje-puntos (27/11/2026, lead 718): si `mensaje_sugerido` es un marcador de lugar («...»), se
         * recupera el texto real del bloque de código o se deriva a una persona; nunca sale «...» al lead. */
        $elegido = $this->reparar_el_mensaje_marcador_de_lugar($elegido, $raw);

        return $this->separar_la_verificacion_pedida_por_claude($elegido);
    }

    /**
     * Falla si el paquete leído no se puede usar: sin estado, o sin mensaje cuando no hay otra razón para que esté vacío.
     *
     * El mensaje vacío es legítimo con un pedido de disponibilidad (el sistema hace la segunda llamada), con una derivación a una
     * persona y con una autorrespuesta de un comercio (no se contesta). Todo lo demás sin mensaje o sin estado es una respuesta
     * inválida: el llamador la trata igual que a un JSON ilegible (un reintento).
     *
     * @param array<string, mixed> $parsed Paquete ya leído.
     *
     * @throws \RuntimeException Si falta el mensaje o el estado.
     *
     * @return void
     */
    protected function exigir_un_paquete_completo(array $parsed): void
    {
        if (! empty($parsed['es_autorrespuesta'])) {
            return;
        }

        $mensaje = isset($parsed['mensaje_sugerido']) && is_string($parsed['mensaje_sugerido']) ? trim($parsed['mensaje_sugerido']) : '';
        $estado  = isset($parsed['estado_sugerido']) && is_string($parsed['estado_sugerido']) ? trim($parsed['estado_sugerido']) : '';

        $vacio_a_proposito = ! empty($parsed['solicita_disponibilidad']) || ! empty($parsed['requiere_intervencion_humana']);
        if ($estado === '' || ($mensaje === '' && ! $vacio_a_proposito)) {
            throw new \RuntimeException('Respuesta de Claude incompleta (mensaje o estado vacío).');
        }
    }

    /**
     * Los objetos JSON que hay en un texto (bloque ```json```, prosa con el objeto adentro), decodificados.
     *
     * Recorre el texto buscando cada `{` y su `}` balanceado (sin contar llaves dentro de cadenas). Si el fragmento no decodifica tal
     * cual se le repara lo que suelen romper los modelos al escribir en markdown: saltos de línea o tabulaciones LITERALES dentro de
     * una cadena y comas antes de `}` o `]`. Un fragmento que ni así decodifica se ignora (y se mira lo que tiene adentro).
     *
     * @param string $raw Texto crudo devuelto por la API.
     *
     * @return array<int, array<string, mixed>> Objetos hallados, en el orden del texto.
     */
    protected function objetos_json_del_texto(string $raw): array
    {
        $objetos = [];
        $largo   = strlen($raw);
        $i       = 0;

        while ($i < $largo) {
            if ($raw[$i] !== '{') {
                $i++;
                continue;
            }

            $fin = $this->cierre_del_objeto_json($raw, $i);
            if ($fin === null) {
                $i++;
                continue;
            }

            $fragmento    = substr($raw, $i, $fin - $i + 1);
            $decodificado = json_decode($fragmento, true);
            if (! is_array($decodificado)) {
                $decodificado = json_decode($this->reparar_json_de_markdown($fragmento), true);
            }

            if (is_array($decodificado)) {
                $objetos[] = $decodificado;
                $i         = $fin + 1;
                continue;
            }

            $i++;
        }

        return $objetos;
    }

    /**
     * Posición de la llave que cierra el objeto abierto en `$inicio`, sin contar las llaves que están dentro de cadenas.
     *
     * @param string $texto  Texto completo.
     * @param int    $inicio Posición de la `{` que abre el objeto.
     *
     * @return int|null Posición de la `}` o null si el objeto no cierra.
     */
    private function cierre_del_objeto_json(string $texto, int $inicio): ?int
    {
        $largo     = strlen($texto);
        $nivel     = 0;
        $en_cadena = false;
        $escapado  = false;

        for ($i = $inicio; $i < $largo; $i++) {
            $caracter = $texto[$i];

            if ($en_cadena) {
                if ($escapado) {
                    $escapado = false;
                } elseif ($caracter === '\\') {
                    $escapado = true;
                } elseif ($caracter === '"') {
                    $en_cadena = false;
                }
                continue;
            }

            if ($caracter === '"') {
                $en_cadena = true;
            } elseif ($caracter === '{') {
                $nivel++;
            } elseif ($caracter === '}') {
                $nivel--;
                if ($nivel === 0) {
                    return $i;
                }
            }
        }

        return null;
    }

    /**
     * Repara el JSON escrito a mano por un modelo: escapa los saltos de línea y tabulaciones literales dentro de cadenas y saca las
     * comas que quedan antes de `}` o `]`.
     *
     * @param string $json Fragmento que `json_decode` rechazó.
     *
     * @return string El fragmento reparado (puede seguir sin ser JSON válido).
     */
    private function reparar_json_de_markdown(string $json): string
    {
        $largo     = strlen($json);
        $salida    = '';
        $en_cadena = false;
        $escapado  = false;

        for ($i = 0; $i < $largo; $i++) {
            $caracter = $json[$i];

            if ($en_cadena) {
                if ($escapado) {
                    $escapado = false;
                    $salida  .= $caracter;
                } elseif ($caracter === '\\') {
                    $escapado = true;
                    $salida  .= $caracter;
                } elseif ($caracter === '"') {
                    $en_cadena = false;
                    $salida   .= $caracter;
                } elseif ($caracter === "\n") {
                    $salida .= '\\n';
                } elseif ($caracter === "\r") {
                    $salida .= '\\r';
                } elseif ($caracter === "\t") {
                    $salida .= '\\t';
                } else {
                    $salida .= $caracter;
                }
                continue;
            }

            if ($caracter === '"') {
                $en_cadena = true;
            } elseif ($caracter === ',' && preg_match('/\G\s*[}\]]/', $json, $coincidencia, 0, $i + 1) === 1) {
                /* Coma antes de un cierre: se la saca. */
                continue;
            }

            $salida .= $caracter;
        }

        return $salida;
    }

    /**
     * Evita que un marcador de lugar («...», «…», «<mensaje>», vacío) salga como mensaje al lead.
     *
     * Por qué existe (lead 718 «Rubén (ENSAYO)», 27/11/2026, lead_messages 17448): el modelo escribió el texto real en
     * un bloque de código FUERA del JSON y dejó `"mensaje_sugerido": "..."`; el JSON se tomó tal cual y los tres puntos
     * salieron por WhatsApp. No se confía en que el prompt lo evite: es una defensa determinista sobre lo que ya llegó.
     *
     * Qué hace, en orden:
     *   1. Si `mensaje_sugerido` NO es un marcador de lugar, no toca nada (un texto con «...» adentro es un texto).
     *   2. Si es un marcador y el mensaje vacío es intencional (`solicita_disponibilidad`: el sistema hace la segunda
     *      llamada con los horarios), tampoco toca nada.
     *   3. Si la respuesta trae un bloque ``` sin JSON y con texto real, ese texto pasa a ser el mensaje.
     *   4. Si no hay bloque utilizable, deriva a una persona: `requiere_intervencion_humana`, mensaje '' (no queda
     *      nada que pueda salir) y la nota en `razonamiento` y `motivo_intervencion`.
     *
     * 🔴 No «simplificar» quitando el paso 2: sin él, el flujo normal de la agenda (mensaje vacío a propósito) se
     * derivaría a una persona en cada pedido de horarios.
     *
     * @param array<string, mixed> $paquete Paquete ya decodificado (el objeto raíz elegido).
     * @param string               $raw     Respuesta cruda del modelo, de donde se saca el bloque de código.
     *
     * @return array<string, mixed> El paquete, con el mensaje recuperado, derivado a una persona o intacto.
     */
    protected function reparar_el_mensaje_marcador_de_lugar(array $paquete, string $raw): array
    {
        if (! array_key_exists('mensaje_sugerido', $paquete)) {
            return $paquete;
        }

        $mensaje = $paquete['mensaje_sugerido'];

        /* Sólo se analiza un texto (o null, que el resto del código lee como vacío): cualquier otro tipo queda como vino. */
        if ($mensaje !== null && ! is_string($mensaje)) {
            return $paquete;
        }

        if (! $this->es_marcador_de_lugar((string) $mensaje)) {
            return $paquete;
        }

        /* El vacío que acompaña a un pedido de disponibilidad es intencional (ver el docblock). */
        $pide_disponibilidad = ! empty($paquete['solicita_disponibilidad']);
        if ($pide_disponibilidad && trim((string) $mensaje) === '') {
            return $paquete;
        }

        $texto_del_bloque = $this->primer_bloque_de_codigo_con_texto_real($raw);

        if ($texto_del_bloque !== '') {
            Log::channel('daily')->warning('LeadAiService: mensaje_sugerido era un marcador de lugar; se tomó el texto del bloque de código.', [
                'mensaje_original' => $mensaje,
            ]);

            $paquete['mensaje_sugerido'] = $texto_del_bloque;

            return $paquete;
        }

        /* Con un pedido de disponibilidad y un marcador («...»), el mensaje de esta llamada no es el que sale: lo reemplaza
         * el de la segunda llamada. No se deriva a nadie por eso. */
        if ($pide_disponibilidad) {
            return $paquete;
        }

        Log::channel('daily')->warning('LeadAiService: mensaje_sugerido era un marcador de lugar y no hay texto utilizable; se deriva a una persona.', [
            'mensaje_original' => $mensaje,
        ]);

        $nota = 'La IA no devolvió un mensaje utilizable (llegó «' . trim((string) $mensaje) . '» y no había texto real en la respuesta): no se envía nada al lead.';

        $paquete['mensaje_sugerido']             = '';
        $paquete['requiere_intervencion_humana'] = true;
        /* El motivo que trajo el paquete (si ya pedía intervención) se conserva a continuación de la nota. */
        $motivo_previo                           = isset($paquete['motivo_intervencion']) && is_string($paquete['motivo_intervencion']) ? trim($paquete['motivo_intervencion']) : '';
        $paquete['motivo_intervencion']          = trim($nota . ' Revisá la conversación y contestale a mano. ' . $motivo_previo);
        $paquete['razonamiento']                 = trim((isset($paquete['razonamiento']) && is_string($paquete['razonamiento']) ? $paquete['razonamiento'] : '') . ' ⚠️ ' . $nota);

        return $paquete;
    }

    /**
     * Última red: una sugerencia nunca se guarda con un marcador de lugar («...») ni vacía como mensaje.
     *
     * `reparar_el_mensaje_marcador_de_lugar()` (al leer la respuesta) recupera el texto del bloque de código o deriva a
     * una persona, pero deja pasar a propósito el marcador cuando hay `solicita_disponibilidad` (el mensaje de esa
     * llamada lo reemplaza el de la segunda). Ese reemplazo no siempre ocurre: con la demo directa no hay segunda
     * llamada, `guardar_email` sin `agendar_demo` la anula y si la segunda llamada falla se conserva el mensaje de la
     * primera. Y la derivación de la lectura deja el mensaje en '' (el contrato de parse_json_response()), que en
     * validate_parsed_response() es una excepción y no deja nada guardado para que la persona lo vea.
     *
     * Se resuelve con el mismo mecanismo que aplicar_gate_de_respaldo(): el mensaje neutro
     * MENSAJE_DE_ESPERA_SIN_RESPALDO, `requiere_verificacion` (el paquete queda retenido y no se auto-envía),
     * `requiere_intervencion_humana` con el motivo a la vista («La IA no devolvió un mensaje utilizable») y el
     * agendamiento neutralizado: si no se confía en el texto, tampoco en la acción que viene con él.
     *
     * Se llama desde create_message_and_update_lead(): es el único lugar donde terminan las sugerencias del agente
     * (primera llamada, fallback y segunda llamada). Un mensaje con texto real pasa intacto.
     *
     * @param array<string, mixed> $parsed     Paquete que está por convertirse en sugerencia.
     * @param bool                 $retenido   Queda en true si el mensaje era inutilizable y el paquete se retuvo.
     *
     * @return array<string, mixed> El paquete retenido, o el mismo si el mensaje es utilizable.
     */
    protected function retener_el_mensaje_inutilizable(array $parsed, bool &$retenido = false): array
    {
        $retenido = false;

        $mensaje = isset($parsed['mensaje_sugerido']) ? $parsed['mensaje_sugerido'] : null;

        /* Sólo se juzga un texto (o su ausencia): cualquier otro tipo lo trata validate_parsed_response() como siempre. */
        if ($mensaje !== null && ! is_string($mensaje)) {
            return $parsed;
        }

        if (! $this->es_marcador_de_lugar((string) $mensaje)) {
            return $parsed;
        }

        Log::channel('daily')->warning('LeadAiService: la sugerencia no tiene un mensaje utilizable; queda retenida para una persona.', [
            'mensaje_original' => $mensaje,
        ]);

        /* La nota del motivo: la misma que escribe la lectura de la respuesta; no se repite si ya está. */
        $nota = 'La IA no devolvió un mensaje utilizable (llegó «' . trim((string) $mensaje) . '» y no había texto real en la respuesta): no se envía nada al lead.';

        $razonamiento = isset($parsed['razonamiento']) && is_string($parsed['razonamiento']) ? $parsed['razonamiento'] : '';
        if (strpos($razonamiento, 'La IA no devolvió un mensaje utilizable') === false) {
            $parsed['razonamiento'] = trim($razonamiento . ' ⚠️ ' . $nota);
        }

        $motivo_previo = isset($parsed['motivo_intervencion']) && is_string($parsed['motivo_intervencion']) ? trim($parsed['motivo_intervencion']) : '';
        if (strpos($motivo_previo, 'La IA no devolvió un mensaje utilizable') === false) {
            $parsed['motivo_intervencion'] = trim($nota . ' Revisá la conversación y contestale a mano. ' . $motivo_previo);
        }

        $parsed['requiere_intervencion_humana'] = true;
        $parsed['requiere_verificacion']        = true;
        $parsed['mensaje_sugerido']             = self::MENSAJE_DE_ESPERA_SIN_RESPALDO;
        $parsed['agendar_demo']                 = null;

        $retenido = true;

        return $parsed;
    }

    /**
     * ¿El texto es un marcador de lugar y no un mensaje?
     *
     * Lo es si está vacío, o si sacando espacios y puntuación (incluidos «…», «.» y los signos < > [ ]) no queda ninguna
     * letra ni número («...», «. . .», «—»), o si es un rótulo corto envuelto entero en < > o [ ] («<mensaje>», «[mensaje]»).
     * Un texto con puntos suspensivos entre palabras («Un almacén... bárbaro») NO lo es. Un emoji solo tampoco: los
     * símbolos no se cuentan como puntuación.
     *
     * @param string $texto Valor de `mensaje_sugerido` o contenido de un bloque de código.
     *
     * @return bool
     */
    private function es_marcador_de_lugar(string $texto): bool
    {
        $recortado = trim($texto);

        if ($recortado === '') {
            return true;
        }

        /* Sin espacios, puntuación ni los signos < > (que son símbolos y no puntuación), ¿queda algo? */
        $sin_signos = preg_replace('/[\s\p{P}\p{Z}<>]+/u', '', $recortado);
        if ($sin_signos === null || $sin_signos === '') {
            return true;
        }

        /* «<mensaje>» y «[mensaje]»: el rótulo de la plantilla que el modelo copió sin reemplazar. Sólo si ENVUELVE todo el
         * texto y es corto; «[Hola] ¿cómo andás?» no entra. */
        return preg_match('/^[<\[][^<>\[\]\r\n]{0,40}[>\]]$/u', $recortado) === 1;
    }

    /**
     * Texto del primer bloque de código (``` ... ```) que no contiene JSON y tiene texto real.
     *
     * Se saltea el bloque vacío, el que es otro marcador de lugar y el que trae JSON adentro (el del propio paquete,
     * con o sin la etiqueta ```json). Devuelve el contenido sin las vallas y recortado. No importa si el bloque viene
     * antes o después del JSON: lo que descarta un bloque es lo que tiene adentro, no dónde está.
     *
     * @param string $raw Respuesta cruda del modelo.
     *
     * @return string El texto, o '' si no hay ningún bloque utilizable.
     */
    private function primer_bloque_de_codigo_con_texto_real(string $raw): string
    {
        /* Las vallas, con una etiqueta de lenguaje opcional pegada a la apertura (```json, ```text). */
        if (preg_match_all('/```[A-Za-z0-9_+-]*[ \t]*\R(.*?)```/su', $raw, $bloques) === 0) {
            return '';
        }

        foreach ($bloques[1] as $bloque) {
            /* Contenido del bloque, sin las vallas ni espacios de los bordes. */
            $contenido = trim($bloque);

            if ($this->es_marcador_de_lugar($contenido)) {
                continue;
            }

            /* Un bloque con un objeto JSON adentro es el paquete, no el mensaje. */
            if (strpos($contenido, '{') !== false && strrpos($contenido, '}') !== false) {
                continue;
            }

            return $contenido;
        }

        return '';
    }

    /**
     * Separa el `requiere_verificacion` que la IA devuelve por su cuenta, para que no retenga.
     *
     * 🔴 22/10/2026 (decisión de Lucas, lead Christian): el escudo de verificación de la conversación
     * es el único dueño de «este lead espera mi aprobación». Con el escudo apagado, todo lo que la IA
     * sugiere tiene que salir solo; antes, que Claude marcara `requiere_verificacion: true` (porque no
     * estaba segura, o porque el prompt se lo pide al escalar) alcanzaba para retener el mensaje, avisar
     * «Requiere verificación humana» al admin y mandarlo con la demora de respaldo, aunque el escudo
     * estuviera apagado.
     *
     * Se mueve a `requiere_verificacion_pedida_por_claude` (queda a la vista en pending_actions y la
     * sigue leyendo la política opcional AgendaDemoAutomaticaPolicy) y la clave `requiere_verificacion`
     * queda para lo que ponen las guardas de integridad del sistema, que sí retienen (ver
     * el_paquete_queda_retenido()). No toca `requiere_intervencion_humana`: derivar a una persona es
     * otro control, con su propio aviso y su propio apagado de las respuestas automáticas.
     *
     * @param array<string, mixed> $parsed Respuesta ya decodificada.
     *
     * @return array<string, mixed>
     */
    protected function separar_la_verificacion_pedida_por_claude(array $parsed): array
    {
        if (array_key_exists('requiere_verificacion', $parsed)) {
            $parsed['requiere_verificacion_pedida_por_claude'] = ! empty($parsed['requiere_verificacion']);
            unset($parsed['requiere_verificacion']);
        }

        return $parsed;
    }
}



