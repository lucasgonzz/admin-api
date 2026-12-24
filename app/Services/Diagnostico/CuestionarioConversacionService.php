<?php

namespace App\Services\Diagnostico;

use App\Models\Admin;
use App\Models\DiagnosticoSugerencia;
use App\Models\LeadCuestionario;
use App\Models\WhatsappConfig;
use App\Models\WhatsappWebEnvio;
use App\Services\AudioContainerSniffer;
use App\Services\Conversations\SubjectConversationsService;
use App\Services\Cuestionario\CuestionarioMarcaService;
use App\Services\Cuestionario\CuestionarioPresenter;
use App\Services\WhatsappPersonal\WhatsappPersonalEnvioService;
use App\Services\WhatsappPersonal\WhatsappPersonalLecturaService;
use App\Services\WhatsappSessionWindowService;
use App\Services\WhatsappWeb\WhatsappWebColaService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * La conversación de WhatsApp de un diagnóstico web, vista y operada desde el admin (misión diagnostico-whatsapp-auto, 13/12/2026; contrato C1 del PLAN).
 *
 * Junta lo que Lucas necesita al abrir la tarjeta de un diagnóstico: los mensajes del chat del número personal con ese teléfono, la ventana de 24 h, el
 * primer contacto automático, los envíos manuales por WhatsApp Web, la sugerencia vigente y el estado del worker. Y deja que Lucas conteste:
 *
 *  - **Texto** (1 a 6 burbujas): con el número personal listo y la ventana abierta sale por la Cloud API de Kapso, una llamada por burbuja y en orden
 *    ({@see WhatsappPersonalEnvioService}); si no, se encola un envío `admin` para el worker de WhatsApp Web (202).
 *  - **Audio**: sólo con la ventana abierta y por la Cloud API, sin reintento (un reintento duplicaría la nota de voz).
 *  - Cancelar, volver a programar y mandar a mano («Enviar estos mensajes») los envíos por WhatsApp Web.
 *
 * Todo error vuelve como `['status' => int, 'body' => ['message' => ..., 'code' => ...]]` (sin repetir nunca el texto de los mensajes). El controlador
 * sólo lo traduce a HTTP. Quien manda es siempre un admin humano de `cuestionario.conversacion_admin_ids` (lo garantiza el middleware): el envío queda
 * auditado con `enviado_por_admin_id` / `creado_por_admin_id` y un `Log::info`.
 */
class CuestionarioConversacionService
{
    /** Formato válido de una `op` (id de la operación, para la idempotencia). */
    const FORMATO_DE_OP = '/^[A-Za-z0-9._:-]{8,80}$/';

    /** Máximo de burbujas por pedido de envío. */
    const MAXIMO_DE_BURBUJAS = 6;

    /** Máximo de caracteres de una burbuja (el tope de WhatsApp para un texto). */
    const MAXIMO_DE_CARACTERES = 4096;

    /** Máximo de caracteres, sumadas todas las burbujas, de un texto que sale por la cola de WhatsApp Web (el worker lo tipea en el navegador). */
    const MAXIMO_DE_CARACTERES_POR_WHATSAPP_WEB = 1200;

    /** Tamaño máximo de un audio, en bytes (16 MB, el tope de WhatsApp para audio). */
    const MAXIMO_DE_AUDIO = 16777216;

    /** Largo de la `op` que cabe en `whatsapp_personal_messages.op_id` (80) una vez sumado el `:n` de cada burbuja. */
    const LARGO_DE_OP_POR_BURBUJA = 76;

    /** Minutos sin latido a partir de los cuales el worker se da por caído. */
    const MINUTOS_DE_LATIDO = 5;

    /** Cuántos envíos manuales por WhatsApp Web se muestran en la conversación. */
    const ENVIOS_WEB_VISIBLES = 20;

    /** Minutos dentro de los cuales un pedido idéntico al que sigue en la cola no la duplica (doble click, reintento del navegador). */
    const MINUTOS_ANTIDUPLICADO = 10;

    /** Claves que acepta `POST conversacion/enviar` (lista cerrada). */
    const CLAVES_DEL_ENVIO = ['burbujas', 'op', 'sugerencia_id'];

    /** Contenedores de audio que se aceptan para mandar (ogg, webm, mp4 y mp3: los mimes del contrato). */
    const CONTENEDORES_DE_AUDIO = [
        AudioContainerSniffer::OGG_OPUS,
        AudioContainerSniffer::OGG_VORBIS,
        AudioContainerSniffer::OGG_OTHER,
        AudioContainerSniffer::WEBM,
        AudioContainerSniffer::MP4,
        AudioContainerSniffer::MP3,
    ];

    /** @var SubjectConversationsService Mensajes del chat del número personal. */
    private $conversaciones;

    /** @var WhatsappPersonalEnvioService Envío por la Cloud API del número personal. */
    private $personal;

    /** @var PrimerContactoService Rearma las burbujas y re-chequea la charla previa del primer contacto. */
    private $primer_contacto;

    /** @var DiagnosticoSugerenciaService Sugerencias de respuesta de la IA. */
    private $sugerencias;

    /**
     * @param SubjectConversationsService   $conversaciones  Lectura de los mensajes del chat.
     * @param WhatsappPersonalEnvioService  $personal        Envío por la Cloud API.
     * @param PrimerContactoService         $primer_contacto Servicio del primer contacto.
     * @param DiagnosticoSugerenciaService  $sugerencias     Sugerencias de respuesta.
     */
    public function __construct(SubjectConversationsService $conversaciones, WhatsappPersonalEnvioService $personal, PrimerContactoService $primer_contacto, DiagnosticoSugerenciaService $sugerencias)
    {
        $this->conversaciones  = $conversaciones;
        $this->personal        = $personal;
        $this->primer_contacto = $primer_contacto;
        $this->sugerencias     = $sugerencias;
    }

    /**
     * El diagnóstico con ese id, o null.
     *
     * @param int $id Id de `lead_cuestionarios`.
     *
     * @return LeadCuestionario|null
     */
    public function buscar(int $id): ?LeadCuestionario
    {
        return LeadCuestionario::query()->find($id);
    }

    // ---------------------------------------------------------------------------------------------
    // Lectura
    // ---------------------------------------------------------------------------------------------

    /**
     * La conversación completa de un diagnóstico (C1, `GET conversacion`).
     *
     * @param LeadCuestionario                                 $cuestionario El diagnóstico.
     * @param array{momento: string, rango: int, id: int}|null $cursor       Cursor decodificado de `antes_de` (o null).
     * @param int                                              $limite       Tamaño de página (1 a 100).
     *
     * @return array<string, mixed>
     */
    public function mostrar(LeadCuestionario $cuestionario, ?array $cursor, int $limite): array
    {
        $telefono = (string) $cuestionario->telefono;
        $pagina   = $this->conversaciones->personal_messages_for_phone($telefono, $cursor, $limite);

        /* Abrir la conversación (primera página, sin `antes_de`) es «verla»: se mueve el cursor interno `leido_hasta` de los chats del teléfono para que el
           listado deje de marcarlo sin ver. Paginar hacia atrás no lo toca. No se manda acuse de lectura a Meta (así Lucas sigue viendo sus tildes). */
        if ($cursor === null) {
            $lectura = app(WhatsappPersonalLecturaService::class);
            foreach ($this->conversaciones->personal_chats([$telefono]) as $chat) {
                $lectura->leer((string) $chat);
            }
        }
        $ventana  = (new WhatsappSessionWindowService())->window_state($telefono, WhatsappConfig::PROPOSITO_PERSONAL);

        $primer = WhatsappWebEnvio::query()
            ->where('lead_cuestionario_id', $cuestionario->id)
            ->where('origen', WhatsappWebEnvio::ORIGEN_PRIMER_CONTACTO)
            ->orderByDesc('id')
            ->first();

        /* Los últimos envíos manuales y la confirmación de la reunión, el más nuevo al final. */
        $envios = WhatsappWebEnvio::query()
            ->where('lead_cuestionario_id', $cuestionario->id)
            ->whereIn('origen', [WhatsappWebEnvio::ORIGEN_ADMIN, WhatsappWebEnvio::ORIGEN_CONFIRMACION_REUNION])
            ->orderByDesc('id')
            ->limit(self::ENVIOS_WEB_VISIBLES)
            ->get()
            ->reverse();
        $envios_web = [];
        foreach ($envios as $envio) {
            $envios_web[] = $this->presentar_envio($envio);
        }

        $sugerencia = $this->sugerencia_vigente($cuestionario);

        /* El diagnóstico presentado, con qué pasó con el aviso de lead bueno a Meta (una consulta): el encabezado de la conversación lo necesita. */
        $presentado = CuestionarioPresenter::presentar($cuestionario);
        if ($cuestionario->lead_id !== null) {
            $estados_de_meta = app(CuestionarioMarcaService::class)->estados_de_lead_bueno([(int) $cuestionario->lead_id]);
            if (isset($estados_de_meta[(int) $cuestionario->lead_id])) {
                $presentado['meta_lead_bueno'] = $estados_de_meta[(int) $cuestionario->lead_id];
            }
        }

        return [
            'cuestionario'    => ['lead_id' => $cuestionario->lead_id !== null ? (int) $cuestionario->lead_id : null] + $presentado,
            'telefono'        => $telefono,
            'mensajes'        => $pagina['mensajes'],
            'hay_mas'         => $pagina['hay_mas'],
            'antes_de'        => $pagina['antes_de'],
            'ventana'         => ['abierta' => (bool) $ventana['open'], 'vence_at' => $ventana['expires_at']],
            'primer_contacto' => $primer !== null ? $this->presentar_envio($primer) : null,
            'envios_web'      => $envios_web,
            'sugerencia'      => $sugerencia !== null ? $this->presentar_sugerencia($sugerencia) : null,
            'worker'          => $this->estado_del_worker(),
            /* La última invitación por mail y con qué cuenta se entra a la sala (misión invitacion-reunion-diagnostico). Siempre viaja: así la
               SPA sabe que la API la soporta. */
            'invitacion'      => app(DiagnosticoInvitacionService::class)->resumen_para_la_conversacion($cuestionario),
        ];
    }

    /**
     * La sugerencia que se muestra en la conversación: la más reciente de las que están `lista` o `fallida`, salvo una `fallida` que quedó vieja.
     *
     * Una `fallida` deja de valer apenas hay una fila MÁS NUEVA de cualquier estado (una `generando`, o una que ya se `enviada`, `descartada` o
     * `reemplazada`): así una fallida vieja no reaparece después de enviar o descartar la lista que la superó (hallazgo F1 de la ronda 2). Una `lista`
     * se sigue mostrando aunque haya una fila posterior que no sea lista: mientras se genera la nueva, la lista anterior sigue vigente (pasa a
     * `reemplazada` recién cuando la nueva termina).
     *
     * Sólo valen las de origen `manual` (las que Lucas pide con el botón). Las `automatica` (comando viejo) y las `seguimiento` (las que deja Claude sola)
     * no se muestran ni cuentan como «una más nueva»: la sugerencia aparece recién cuando Lucas la pide.
     *
     * @param LeadCuestionario $cuestionario El diagnóstico.
     *
     * @return DiagnosticoSugerencia|null
     */
    private function sugerencia_vigente(LeadCuestionario $cuestionario): ?DiagnosticoSugerencia
    {
        $candidata = DiagnosticoSugerencia::query()
            ->where('lead_cuestionario_id', $cuestionario->id)
            ->where('origen', DiagnosticoSugerencia::ORIGEN_MANUAL)
            ->whereIn('estado', [DiagnosticoSugerencia::ESTADO_LISTA, DiagnosticoSugerencia::ESTADO_FALLIDA])
            ->orderByDesc('id')
            ->first();

        if ($candidata === null || $candidata->estado === DiagnosticoSugerencia::ESTADO_LISTA) {
            return $candidata;
        }

        /* Fallida: sólo vale si es la fila más nueva del diagnóstico. */
        $hay_mas_nueva = DiagnosticoSugerencia::query()
            ->where('lead_cuestionario_id', $cuestionario->id)
            ->where('origen', DiagnosticoSugerencia::ORIGEN_MANUAL)
            ->where('id', '>', $candidata->id)
            ->exists();

        return $hay_mas_nueva ? null : $candidata;
    }

    /**
     * Un envío por WhatsApp Web con la forma del contrato C1 (`Envio`).
     *
     * `ecos_recibidos` es sólo lectura: en un envío `enviado`, cuántas burbujas aparecen como mensaje saliente de cuerpo idéntico (sin espacios de más)
     * en el chat, desde 10 minutos antes del envío. No escribe nada.
     *
     * @param WhatsappWebEnvio $envio El envío.
     *
     * @return array<string, mixed>
     */
    public function presentar_envio(WhatsappWebEnvio $envio): array
    {
        $burbujas = array_values((array) $envio->burbujas);

        return [
            'id'                => (int) $envio->id,
            'origen'            => (string) $envio->origen,
            'estado'            => (string) $envio->estado,
            'burbujas'          => $burbujas,
            'programado_para'   => $envio->programado_para !== null ? Carbon::parse($envio->programado_para)->toIso8601String() : null,
            'vence_at'          => $envio->vence_at !== null ? Carbon::parse($envio->vence_at)->toIso8601String() : null,
            'enviado_at'        => $envio->enviado_at !== null ? Carbon::parse($envio->enviado_at)->toIso8601String() : null,
            'burbujas_enviadas' => (int) $envio->burbujas_enviadas,
            'ecos_recibidos'    => $this->contar_ecos($envio, $burbujas),
            'detalle'           => $envio->resultado_detalle !== null && $envio->resultado_detalle !== '' ? (string) $envio->resultado_detalle : null,
            'cancelable'        => $envio->estado === WhatsappWebEnvio::ESTADO_PROGRAMADO,
            'reprogramable'     => $envio->origen !== WhatsappWebEnvio::ORIGEN_CONFIRMACION_REUNION
                && in_array($envio->estado, [WhatsappWebEnvio::ESTADO_VENCIDO, WhatsappWebEnvio::ESTADO_FALLO], true),
            /* «Enviar estos mensajes»: más amplio que `reprogramable`, que se deja igual porque lo usa el SPA anterior. */
            'reenviable'        => $envio->es_reenviable(),
        ];
    }

    /**
     * Una sugerencia con la forma del contrato C1 (`Sugerencia`).
     *
     * @param DiagnosticoSugerencia $sugerencia La sugerencia.
     *
     * @return array<string, mixed>
     */
    public function presentar_sugerencia(DiagnosticoSugerencia $sugerencia): array
    {
        $advertencias = [];
        foreach ((array) $sugerencia->advertencias as $advertencia) {
            if (is_array($advertencia) && isset($advertencia['codigo'])) {
                $advertencias[] = ['codigo' => (string) $advertencia['codigo'], 'texto' => isset($advertencia['texto']) ? (string) $advertencia['texto'] : ''];
            }
        }

        return [
            'id'                    => (int) $sugerencia->id,
            'estado'                => (string) $sugerencia->estado,
            'origen'                => (string) $sugerencia->origen,
            'burbujas'              => array_values((array) $sugerencia->burbujas),
            'razonamiento'          => $sugerencia->razonamiento !== null ? (string) $sugerencia->razonamiento : null,
            'advertencias'          => $advertencias,
            'responde_a_mensaje_id' => $sugerencia->responde_a_mensaje_id !== null ? (int) $sugerencia->responde_a_mensaje_id : null,
            'creada_at'             => $sugerencia->created_at !== null ? Carbon::parse($sugerencia->created_at)->toIso8601String() : null,
            'error'                 => $sugerencia->error !== null ? (string) $sugerencia->error : null,
        ];
    }

    /**
     * Estado del worker de WhatsApp Web según su último latido: `activo` si latió hace menos de 5 minutos.
     *
     * @return array{ultimo_latido_at: string|null, vinculado: bool|null, activo: bool}
     */
    public function estado_del_worker(): array
    {
        $latido = WhatsappWebColaService::ultimo_latido();
        $at     = $latido !== null && isset($latido['at']) ? Carbon::parse($latido['at']) : null;

        return [
            'ultimo_latido_at' => $at !== null ? $at->toIso8601String() : null,
            'vinculado'        => $latido !== null && isset($latido['vinculado']) ? (bool) $latido['vinculado'] : null,
            'activo'           => $at !== null && $at->gt(Carbon::now()->subMinutes(self::MINUTOS_DE_LATIDO)),
        ];
    }

    /**
     * Las marcas de WhatsApp de cada fila del listado de Diagnósticos, con una cantidad FIJA de consultas (no crece con el tamaño de la página).
     *
     * @param array<int, LeadCuestionario> $filas Los diagnósticos de la página.
     *
     * @return array<int, array{primer_contacto: string|null, primer_contacto_forzado: bool, respondio: bool, sugerencia_lista: bool, ultimo_mensaje_at: string|null, ultimo_mensaje_direccion: string|null, sin_ver: bool}> Indexado por id de diagnóstico.
     */
    public function marcas_para_el_listado(array $filas): array
    {
        $ids       = [];
        $telefonos = [];
        foreach ($filas as $fila) {
            $ids[]       = (int) $fila->id;
            $telefonos[] = (string) $fila->telefono;
        }
        if ($ids === []) {
            return [];
        }

        /* 1. Estado del primer contacto más reciente de cada diagnóstico, y si Lucas lo mandó a mano y sigue en camino. */
        $primeros = [];
        $forzados = [];
        $envios   = DB::table('whatsapp_web_envios')
            ->whereIn('lead_cuestionario_id', $ids)
            ->where('origen', WhatsappWebEnvio::ORIGEN_PRIMER_CONTACTO)
            ->orderBy('id')
            ->get(['lead_cuestionario_id', 'estado', 'forzado_at']);
        foreach ($envios as $envio) {
            $primeros[(int) $envio->lead_cuestionario_id] = (string) $envio->estado;
            /* Manda el último (van por id): sólo vale «forzado» mientras está `programado` o `reclamado`. */
            $forzados[(int) $envio->lead_cuestionario_id] = $envio->forzado_at !== null
                && in_array($envio->estado, [WhatsappWebEnvio::ESTADO_PROGRAMADO, WhatsappWebEnvio::ESTADO_RECLAMADO], true);
        }

        /* 2 y 3. Teléfonos que escribieron (un entrante que no sea del historial sincronizado), por los últimos 10 dígitos para que valga cualquier forma de guardarlo. */
        $respondieron = [];
        /* Fecha del último mensaje (entrante o saliente) de cada chat, por los últimos 10 dígitos. */
        $ultimos_mensajes = [];
        /* Dirección (`in` / `out`) del último mensaje de cada chat, por los últimos 10 dígitos. */
        $direcciones = [];
        /* Últimos 10 dígitos de los chats con un mensaje del lead sin ver. */
        $sin_ver = [];
        $chats        = $this->conversaciones->personal_chats(array_values(array_unique($telefonos)));
        if ($chats !== []) {
            $fecha_del_ultimo = DB::table('whatsapp_personal_messages')
                ->whereIn('chat_telefono', $chats)
                ->groupBy('chat_telefono')
                ->selectRaw('chat_telefono, MAX(COALESCE(sent_at, created_at)) as ultimo');
            foreach ((clone $fecha_del_ultimo)->get() as $ultimo) {
                $ultimos_mensajes[$this->ultimos_diez_digitos((string) $ultimo->chat_telefono)] = Carbon::parse($ultimo->ultimo)->toIso8601String();
            }

            /* Dirección del último mensaje de cada chat: se cruza el mensaje con la fecha más nueva del chat; si hay empate de fecha manda el de id más alto
               (el orden por id hace que el último que se asigna al arreglo sea el más nuevo). */
            $mensajes_ultimos = DB::table('whatsapp_personal_messages as m')
                ->joinSub($fecha_del_ultimo, 'u', function ($union) {
                    $union->on('u.chat_telefono', '=', 'm.chat_telefono')
                        ->whereRaw('u.ultimo = COALESCE(m.sent_at, m.created_at)');
                })
                ->orderBy('m.id')
                ->get(['m.chat_telefono', 'm.direccion']);
            foreach ($mensajes_ultimos as $mensaje) {
                $direcciones[$this->ultimos_diez_digitos((string) $mensaje->chat_telefono)] = $mensaje->direccion === 'in' ? 'in' : 'out';
            }

            /* Chats cuyo último mensaje es un entrante real que Lucas todavía no vio. */
            $sin_ver = $this->chats_sin_ver($chats);
            $entrantes = DB::table('whatsapp_personal_messages')
                ->whereIn('chat_telefono', $chats)
                ->where('direccion', 'in')
                ->where('origen', '!=', 'history_sync')
                ->distinct()
                ->pluck('chat_telefono');
            foreach ($entrantes as $chat) {
                $respondieron[$this->ultimos_diez_digitos((string) $chat)] = true;
            }
        }

        /* 4. Diagnósticos con una sugerencia lista. */
        $con_sugerencia = array_flip(array_map('intval', DB::table('diagnostico_sugerencias')
            ->whereIn('lead_cuestionario_id', $ids)
            ->where('origen', DiagnosticoSugerencia::ORIGEN_MANUAL)
            ->where('estado', DiagnosticoSugerencia::ESTADO_LISTA)
            ->distinct()
            ->pluck('lead_cuestionario_id')
            ->all()));

        $marcas = [];
        foreach ($filas as $fila) {
            $id          = (int) $fila->id;
            $diez        = $this->ultimos_diez_digitos((string) $fila->telefono);
            $marcas[$id] = [
                'primer_contacto'  => isset($primeros[$id]) ? $primeros[$id] : null,
                'primer_contacto_forzado' => ! empty($forzados[$id]),
                'respondio'        => isset($respondieron[$this->ultimos_diez_digitos((string) $fila->telefono)]),
                'sugerencia_lista' => isset($con_sugerencia[$id]),
                'ultimo_mensaje_at' => isset($ultimos_mensajes[$this->ultimos_diez_digitos((string) $fila->telefono)]) ? $ultimos_mensajes[$this->ultimos_diez_digitos((string) $fila->telefono)] : null,
                'ultimo_mensaje_direccion' => isset($direcciones[$diez]) ? $direcciones[$diez] : null,
                'sin_ver'          => isset($sin_ver[$diez]),
            ];
        }

        return $marcas;
    }

    /**
     * Los chats del número personal con un mensaje del lead que Lucas todavía no vio, con UNA consulta.
     *
     * Un chat está «sin ver» cuando su último mensaje (entrante o saliente) es un entrante real —`last_inbound_at` no nulo y no anterior a
     * `last_message_at`; el historial sincronizado no mueve `last_inbound_at`— y `leido_hasta` es null o anterior a ese entrante. Si Lucas respondió
     * después, el último es saliente y el chat deja de estar sin ver.
     *
     * @param array<int, string>|null $chats Teléfonos de chat a mirar; null mira todos (el conjunto de chats sin ver es chico).
     *
     * @return array<string, true> Últimos 10 dígitos del teléfono => true.
     */
    public function chats_sin_ver(?array $chats = null): array
    {
        $consulta = DB::table('whatsapp_personal_chats')
            ->whereNotNull('last_inbound_at')
            ->whereColumn('last_inbound_at', '>=', 'last_message_at')
            ->where(function ($sin_cursor) {
                $sin_cursor->whereNull('leido_hasta')->orWhereColumn('leido_hasta', '<', 'last_inbound_at');
            });
        if ($chats !== null) {
            $consulta->whereIn('chat_telefono', $chats);
        }

        $salida = [];
        foreach ($consulta->pluck('chat_telefono') as $chat) {
            $salida[$this->ultimos_diez_digitos((string) $chat)] = true;
        }

        return $salida;
    }

    // ---------------------------------------------------------------------------------------------
    // Envío humano
    // ---------------------------------------------------------------------------------------------

    /**
     * Manda el texto que Lucas escribió (C1, `POST conversacion/enviar`).
     *
     * @param LeadCuestionario     $cuestionario El diagnóstico.
     * @param Admin                $admin        Quien manda (humano).
     * @param array<string, mixed> $datos        Cuerpo del pedido: `burbujas`, `op` y, opcional, `sugerencia_id`.
     *
     * @return array{status: int, body: array<string, mixed>} 200 por la Cloud API, 202 a la cola de WhatsApp Web, o un error `{message, code}`.
     */
    public function enviar_texto(LeadCuestionario $cuestionario, Admin $admin, array $datos): array
    {
        $pedido = $this->validar_el_envio($datos);
        if (isset($pedido['error'])) {
            return $pedido['error'];
        }

        $telefono = (string) $cuestionario->telefono;

        if ($this->puede_salir_por_la_api($telefono)) {
            $resultado = $this->enviar_por_la_api($cuestionario, $admin, $pedido['burbujas'], $pedido['op']);
            $envio_web = null;
        } else {
            $resultado = $this->encolar_para_whatsapp_web($cuestionario, $admin, $pedido['burbujas'], $pedido['op']);
            /* Sólo hay envío en la cola si quedó encolado (202): con la `op` ya cumplida por la Cloud API (200) o con un error no lo hay. */
            $envio_web = $resultado['status'] === 202 ? WhatsappWebEnvio::query()->find((int) $resultado['body']['envio']['id']) : null;
        }

        /* La sugerencia que Lucas aprobó queda `enviada`, con lo que mandó (ya editado), sólo si el envío salió (200) o quedó en la cola (202). */
        if ($pedido['sugerencia_id'] !== null && ($resultado['status'] === 200 || $resultado['status'] === 202)) {
            $this->sugerencias->marcar_enviada($cuestionario, $pedido['sugerencia_id'], $admin, $pedido['burbujas'], $envio_web);
        }

        return $resultado;
    }

    /**
     * Pide una sugerencia de respuesta a la IA (C1, `POST conversacion/sugerencia`). La anterior `lista` pasa a `reemplazada` al terminar la nueva.
     *
     * @param LeadCuestionario $cuestionario El diagnóstico.
     * @param Admin            $admin        Quien la pide.
     *
     * @return array{status: int, body: array<string, mixed>} 200 con `sugerencia`; 409 `sugerencia_en_curso`; 502 `ia_no_disponible`.
     */
    public function sugerir(LeadCuestionario $cuestionario, Admin $admin): array
    {
        $resultado = $this->sugerencias->pedir_a_mano($cuestionario, $admin);

        if ($resultado['status'] !== 200) {
            return $this->error($resultado['status'], (string) $resultado['code'], (string) $resultado['message']);
        }

        return ['status' => 200, 'body' => ['sugerencia' => $this->presentar_sugerencia($resultado['sugerencia'])]];
    }

    /**
     * Descarta una sugerencia lista (C1, `POST conversacion/sugerencia/{sid}/descartar`).
     *
     * @param LeadCuestionario $cuestionario  El diagnóstico.
     * @param int              $sugerencia_id Id de la sugerencia.
     * @param Admin            $admin         Quien la descarta.
     *
     * @return array{status: int, body: array<string, mixed>} 200 con `sugerencia`; 404 `sugerencia_inexistente`; 409 `sugerencia_no_vigente`.
     */
    public function descartar_sugerencia(LeadCuestionario $cuestionario, int $sugerencia_id, Admin $admin): array
    {
        $resultado = $this->sugerencias->descartar($cuestionario, $sugerencia_id, $admin);

        if ($resultado['status'] !== 200) {
            return $this->error($resultado['status'], (string) $resultado['code'], (string) $resultado['message']);
        }

        return ['status' => 200, 'body' => ['sugerencia' => $this->presentar_sugerencia($resultado['sugerencia'])]];
    }

    /**
     * Manda una nota de voz (C1, `POST conversacion/audio`): sólo con la ventana abierta y el número personal listo, por la Cloud API y sin reintento.
     *
     * Valida el archivo ANTES de guardarlo (ogg, webm, mp4 o mp3 de hasta 16 MB, reconocido por sus bytes) y lo borra siempre al terminar: el audio no
     * se queda en el servidor.
     *
     * @param LeadCuestionario $cuestionario El diagnóstico.
     * @param Admin            $admin        Quien manda (humano).
     * @param mixed            $archivo      Lo que llegó en el campo `audio` (un `UploadedFile`, o null).
     * @param mixed            $op           Lo que llegó en el campo `op`.
     *
     * @return array{status: int, body: array<string, mixed>}
     */
    public function enviar_audio(LeadCuestionario $cuestionario, Admin $admin, $archivo, $op): array
    {
        if (! $archivo instanceof UploadedFile || ! $archivo->isValid() || (int) $archivo->getSize() < 1 || (int) $archivo->getSize() > self::MAXIMO_DE_AUDIO) {
            return $this->error(422, 'audio_invalido', 'El audio no es válido: tiene que ser un archivo de audio (ogg, webm, mp4 o mp3) de hasta 16 MB.');
        }

        $contenedor = AudioContainerSniffer::sniff_file((string) $archivo->getRealPath());
        if ($contenedor === null || ! in_array($contenedor, self::CONTENEDORES_DE_AUDIO, true)) {
            return $this->error(422, 'audio_invalido', 'El archivo no parece un audio (ogg, webm, mp4 o mp3).');
        }

        if (! is_string($op) || preg_match(self::FORMATO_DE_OP, $op) !== 1) {
            return $this->error(422, 'op_invalida', 'La op tiene que tener de 8 a 80 caracteres: letras, números, punto, guion, guion bajo o dos puntos.');
        }

        $telefono = (string) $cuestionario->telefono;
        if (! $this->puede_salir_por_la_api($telefono)) {
            return $this->error(422, 'ventana_cerrada', 'Con la ventana cerrada sólo se puede mandar texto: sale por WhatsApp Web');
        }

        $carpeta = 'diagnostico-audios-tmp';
        $nombre  = Str::uuid() . '.' . AudioContainerSniffer::extension_for($contenedor);
        $ruta    = $carpeta . '/' . $nombre;
        try {
            Storage::disk('local')->putFileAs($carpeta, $archivo, $nombre);

            /* Los envíos a leads de Diagnóstico omiten el tope horario del número personal. */
            $resultado = $this->personal->enviar_audio($telefono, $ruta, AudioContainerSniffer::mime_for($contenedor), $op, (int) $admin->id, true);
        } finally {
            /* El audio no se queda en el servidor, salga bien o mal el envío. */
            Storage::disk('local')->delete($ruta);
        }

        if ($resultado['status'] !== 200) {
            return $this->traducir_el_error($resultado, 0);
        }

        Log::info('Diagnóstico: audio enviado desde la conversación.', ['cuestionario_id' => $cuestionario->id, 'admin_id' => $admin->id, 'mensaje_id' => $resultado['body']['id']]);

        return ['status' => 200, 'body' => ['mensaje_id' => (int) $resultado['body']['id'], 'estado' => (string) $resultado['body']['estado']]];
    }

    /**
     * Cancela un envío por WhatsApp Web que todavía no salió (C1, `POST envios-web/{eid}/cancelar`).
     *
     * @param LeadCuestionario $cuestionario El diagnóstico.
     * @param int              $envio_id     Id del envío.
     * @param Admin            $admin        Quien cancela.
     *
     * @return array{status: int, body: array<string, mixed>} 200 con `envio`; 404 `envio_inexistente`; 409 `no_cancelable` (ya lo reclamó el worker, o ya terminó).
     */
    public function cancelar_envio(LeadCuestionario $cuestionario, int $envio_id, Admin $admin): array
    {
        $envio = $this->envio_del_diagnostico($cuestionario, $envio_id);
        if ($envio === null) {
            return $this->error(404, 'envio_inexistente', 'No hay un envío con ese id en este diagnóstico.');
        }

        /* El UPDATE condicional evita la carrera con el reclamo del worker: si ya no está `programado`, no se toca. */
        $ahora      = Carbon::now()->toDateTimeString();
        $cancelados = WhatsappWebEnvio::query()
            ->where('id', $envio->id)
            ->where('estado', WhatsappWebEnvio::ESTADO_PROGRAMADO)
            ->update([
                'estado'                 => WhatsappWebEnvio::ESTADO_CANCELADO,
                'cancelado_por_admin_id' => (int) $admin->id,
                'cancelado_at'           => $ahora,
                'updated_at'             => $ahora,
            ]);
        if ($cancelados !== 1) {
            return $this->error(409, 'no_cancelable', 'Este envío ya no se puede cancelar: el worker lo tomó o ya terminó.');
        }

        Log::info('Diagnóstico: envío por WhatsApp Web cancelado.', ['envio_id' => $envio->id, 'admin_id' => $admin->id]);

        return ['status' => 200, 'body' => ['envio' => $this->presentar_envio($envio->fresh())]];
    }

    /**
     * Vuelve a programar un envío que no salió (C1, `POST envios-web/{eid}/reprogramar`): sale en el momento y vale 6 horas más.
     *
     * Hay dos modos:
     *  - sin `$forzar` («Volver a programar»): sólo un `vencido` o `fallo`, y un primer contacto se vuelve a mirar antes; si mientras tanto Lucas
     *    le escribió (o el lead escribió), no sale y queda omitido;
     *  - con `$forzar` («Enviar estos mensajes»): Lucas ordena mandarlo desde cualquier estado en que no salió o no sabemos si salió, sin mirar la
     *    charla. Queda la orden en `forzado_at` / `forzado_por_admin_id`, que el worker respeta. Repetir el pedido mientras sigue en camino
     *    devuelve el mismo envío sin tocarlo (doble click).
     *
     * La confirmación de la videollamada no se manda a mano en ningún modo.
     *
     * @param LeadCuestionario $cuestionario El diagnóstico.
     * @param int              $envio_id     Id del envío.
     * @param Admin            $admin        Quien lo pide.
     * @param bool             $forzar       true = orden explícita de mandarlo aunque no sea `vencido`/`fallo` o ya haya charla.
     *
     * @return array{status: int, body: array<string, mixed>} 200 con `envio`; 404 `envio_inexistente`; 409 `no_reprogramable` | `ya_contactado`.
     */
    public function reprogramar_envio(LeadCuestionario $cuestionario, int $envio_id, Admin $admin, bool $forzar = false): array
    {
        /* Transacción con la fila bloqueada: dos pedidos a la vez, o un reclamo del worker en el medio, no pueden pisarse (3 intentos ante un
           deadlock). Los rechazos se devuelven como valor, no con una excepción, para que el `omitido_*` quede guardado. */
        return DB::transaction(function () use ($cuestionario, $envio_id, $admin, $forzar) {
            $envio = $this->envio_del_diagnostico($cuestionario, $envio_id, true);
            if ($envio === null) {
                return $this->error(404, 'envio_inexistente', 'No hay un envío con ese id en este diagnóstico.');
            }

            if ($envio->origen === WhatsappWebEnvio::ORIGEN_CONFIRMACION_REUNION) {
                return $this->error(409, 'no_reprogramable', 'La confirmación automática de la videollamada no se vuelve a programar.');
            }

            /* Para el rastro del log: de qué estado venía. */
            $estado_anterior = (string) $envio->estado;

            if ($forzar) {
                if (! $envio->es_reenviable()) {
                    /* Segundo click de una orden que ya se dio: el envío sigue en camino, no se toca (ni el lease que tiene el worker). */
                    if ($envio->forzado_at !== null
                        && in_array($envio->estado, [WhatsappWebEnvio::ESTADO_PROGRAMADO, WhatsappWebEnvio::ESTADO_RECLAMADO], true)) {
                        return ['status' => 200, 'body' => ['envio' => $this->presentar_envio($envio)]];
                    }

                    return $this->error(409, 'no_reprogramable', 'Este envío ya salió o está en camino.');
                }
            } else {
                if (! in_array($envio->estado, [WhatsappWebEnvio::ESTADO_VENCIDO, WhatsappWebEnvio::ESTADO_FALLO], true)) {
                    return $this->error(409, 'no_reprogramable', 'Sólo se puede volver a programar un envío vencido o que falló.');
                }

                if ($envio->origen === WhatsappWebEnvio::ORIGEN_PRIMER_CONTACTO) {
                    $omision = $this->primer_contacto->motivo_de_omision_por_charla((string) $envio->chat_telefono);
                    if ($omision !== null) {
                        $envio->estado = $omision;
                        $envio->save();

                        return $this->error(409, 'ya_contactado', 'Ya hay una charla con este teléfono: el primer contacto no sale.');
                    }
                }
            }

            /* Sale en el momento, a cualquier hora. Vale 6 horas desde que sale. Se borra todo rastro del intento anterior. */
            $ahora                         = Carbon::now();
            $salida                        = $ahora->copy();
            $envio->estado                 = WhatsappWebEnvio::ESTADO_PROGRAMADO;
            $envio->programado_para        = $salida;
            $envio->vence_at               = $salida->copy()->addHours(PrimerContactoService::HORAS_DE_VIGENCIA);
            $envio->intentos               = 0;
            $envio->burbujas_enviadas      = 0;
            $envio->resultado_detalle      = null;
            $envio->worker                 = null;
            $envio->lease_token            = null;
            $envio->lease_vence_at         = null;
            $envio->reclamado_at           = null;
            $envio->enviado_at             = null;
            $envio->cancelado_at           = null;
            $envio->cancelado_por_admin_id = null;
            /* Sin forzar se borra una orden anterior: vuelve a regirse por las reglas automáticas. */
            $envio->forzado_at             = $forzar ? $ahora : null;
            $envio->forzado_por_admin_id   = $forzar ? (int) $admin->id : null;
            $envio->save();

            /* El saludo y «hoy / mañana» dependen de la hora de salida: se rearman para la nueva. */
            $this->primer_contacto->recalcular($envio, $envio->programado_para);

            Log::info('Diagnóstico: envío por WhatsApp Web vuelto a programar.', [
                'envio_id'        => $envio->id,
                'admin_id'        => $admin->id,
                'forzado'         => $forzar,
                'estado_anterior' => $estado_anterior,
            ]);

            return ['status' => 200, 'body' => ['envio' => $this->presentar_envio($envio->fresh())]];
        }, 3);
    }

    // ---------------------------------------------------------------------------------------------
    // Internos
    // ---------------------------------------------------------------------------------------------

    /**
     * Valida la FORMA del pedido de envío de texto: lista cerrada de claves, 1 a 6 burbujas de 1 a 4096 caracteres tras recortar espacios y `op` válida.
     *
     * @param array<string, mixed> $datos Cuerpo del pedido.
     *
     * @return array<string, mixed> `['burbujas' => string[], 'op' => string, 'sugerencia_id' => int|null]`, o `['error' => {status, body}]`.
     */
    private function validar_el_envio(array $datos): array
    {
        foreach (array_keys($datos) as $clave) {
            if (! in_array($clave, self::CLAVES_DEL_ENVIO, true)) {
                return ['error' => $this->error(422, 'clave_desconocida', 'El pedido trae una clave que no existe.')];
            }
        }

        $burbujas = [];
        $recibidas = isset($datos['burbujas']) ? $datos['burbujas'] : null;
        if (! is_array($recibidas) || $recibidas === [] || count($recibidas) > self::MAXIMO_DE_BURBUJAS) {
            return ['error' => $this->error(422, 'burbujas_invalidas', 'Mandá de 1 a ' . self::MAXIMO_DE_BURBUJAS . ' burbujas.')];
        }
        foreach ($recibidas as $burbuja) {
            $texto = is_string($burbuja) ? trim($burbuja) : '';
            if ($texto === '' || mb_strlen($texto) > self::MAXIMO_DE_CARACTERES) {
                return ['error' => $this->error(422, 'burbujas_invalidas', 'Cada burbuja tiene que tener de 1 a ' . self::MAXIMO_DE_CARACTERES . ' caracteres.')];
            }
            $burbujas[] = $texto;
        }

        $op = isset($datos['op']) ? $datos['op'] : null;
        if (! is_string($op) || preg_match(self::FORMATO_DE_OP, $op) !== 1) {
            return ['error' => $this->error(422, 'op_invalida', 'La op tiene que tener de 8 a 80 caracteres: letras, números, punto, guion, guion bajo o dos puntos.')];
        }

        $sugerencia_id = null;
        if (isset($datos['sugerencia_id'])) {
            if (! is_int($datos['sugerencia_id']) || $datos['sugerencia_id'] < 1) {
                return ['error' => $this->error(422, 'sugerencia_invalida', 'sugerencia_id tiene que ser el id de una sugerencia.')];
            }
            $sugerencia_id = (int) $datos['sugerencia_id'];
        }

        return ['burbujas' => $burbujas, 'op' => $op, 'sugerencia_id' => $sugerencia_id];
    }

    /**
     * Si el texto puede salir por la Cloud API: el número personal está listo y la ventana de 24 h de ese teléfono está abierta.
     *
     * @param string $telefono Teléfono del diagnóstico.
     *
     * @return bool
     */
    private function puede_salir_por_la_api(string $telefono): bool
    {
        if (WhatsappConfig::canalListo(WhatsappConfig::PROPOSITO_PERSONAL) === null) {
            return false;
        }

        $ventana = (new WhatsappSessionWindowService())->window_state($telefono, WhatsappConfig::PROPOSITO_PERSONAL);

        return (bool) $ventana['open'];
    }

    /**
     * Manda cada burbuja por la Cloud API del número personal, una llamada por burbuja y en orden, y corta en la primera que no sale.
     *
     * Cada burbuja es su propia operación (`<op>:<n>`), así repetir el pedido no manda nada dos veces; todas comparten el lote `<op>` para que el tope de
     * 10 segundos entre mensajes al mismo teléfono no frene a las burbujas de un mismo pedido (sigue el tope de 20 por hora).
     *
     * @param LeadCuestionario $cuestionario El diagnóstico.
     * @param Admin            $admin        Quien manda.
     * @param array<int, string> $burbujas   Los textos, ya validados.
     * @param string           $op           Id de la operación.
     *
     * @return array{status: int, body: array<string, mixed>}
     */
    private function enviar_por_la_api(LeadCuestionario $cuestionario, Admin $admin, array $burbujas, string $op): array
    {
        $telefono = (string) $cuestionario->telefono;
        $ultimos  = substr((string) preg_replace('/\D+/', '', $telefono), -4);
        $base     = mb_substr($op, 0, self::LARGO_DE_OP_POR_BURBUJA);
        $enviados = [];

        foreach ($burbujas as $indice => $texto) {
            $n = $indice + 1;
            /* Los envíos a leads de Diagnóstico omiten el tope horario del número personal. */
            $resultado = $this->personal->enviar([
                'telefono'         => $telefono,
                'texto'            => $texto,
                'dry_run'          => false,
                'confirm_telefono' => $ultimos,
                'op'               => $base . ':' . $n,
                'admin_id'         => (int) $admin->id,
                'lote'             => $base,
            ], true);

            if ($resultado['status'] !== 200) {
                return $this->traducir_el_error($resultado, count($enviados));
            }

            $enviados[] = ['n' => $n, 'mensaje_id' => (int) $resultado['body']['id'], 'estado' => (string) $resultado['body']['estado']];
        }

        Log::info('Diagnóstico: texto enviado desde la conversación por la Cloud API.', ['cuestionario_id' => $cuestionario->id, 'admin_id' => $admin->id, 'burbujas' => count($enviados)]);

        return ['status' => 200, 'body' => ['canal' => 'cloud_api', 'enviados' => $enviados]];
    }

    /**
     * Deja el texto en la cola de WhatsApp Web (origen `admin`) para que lo escriba el worker: programado para ya, a cualquier hora, y vigente 6 horas desde que sale
     * (el worker lo toma antes que cualquier primer contacto automático que esté esperando).
     *
     * Es idempotente por `op` (hallazgo F3 de la ronda 2):
     *  - si ya hay un envío de este diagnóstico con esa `op` (en cualquier estado) se devuelve ESE envío (202, mismo cuerpo) y no se crea otro: sirve para
     *    el reintento del navegador que perdió el 202;
     *  - si la misma `op` ya mandó burbujas por la Cloud API (la ventana se cerró a mitad del pedido, filas `op_id = "<op>:<n>"` enviadas, entregadas o leídas),
     *    sólo se encolan las que no salieron; si salieron todas no se encola nada y se responde 200 como un envío por la Cloud API.
     * El total de caracteres de lo que se encola no puede pasar de {@see MAXIMO_DE_CARACTERES_POR_WHATSAPP_WEB} (hallazgo F4).
     * Además se mantiene el antiduplicado por contenido: un pedido idéntico (mismas burbujas, mismo admin, mismo diagnóstico) que sigue en la cola desde hace
     * menos de 10 minutos devuelve ese mismo envío (doble click con otra `op`).
     *
     * @param LeadCuestionario   $cuestionario El diagnóstico.
     * @param Admin              $admin        Quien manda.
     * @param array<int, string> $burbujas     Los textos, ya validados.
     * @param string             $op           Id de la operación del pedido.
     *
     * @return array{status: int, body: array<string, mixed>} 202 con el envío encolado, 200 si ya salió todo por la Cloud API, 422 `demasiado_largo_para_whatsapp_web` si pasa de 1200 caracteres.
     */
    private function encolar_para_whatsapp_web(LeadCuestionario $cuestionario, Admin $admin, array $burbujas, string $op): array
    {
        $ahora = Carbon::now();

        /* 1. Mismo pedido ya encolado: se devuelve ese envío, sea cual sea su estado. */
        $de_la_misma_op = WhatsappWebEnvio::query()
            ->where('lead_cuestionario_id', $cuestionario->id)
            ->where('origen', WhatsappWebEnvio::ORIGEN_ADMIN)
            ->where('op', $op)
            ->orderBy('id')
            ->first();
        if ($de_la_misma_op !== null) {
            return ['status' => 202, 'body' => ['canal' => 'whatsapp_web', 'envio' => $this->presentar_envio($de_la_misma_op)]];
        }

        /* 2. Burbujas de esta `op` que ya salieron por la Cloud API: no se vuelven a mandar. */
        $ya_salieron = $this->burbujas_ya_enviadas_por_la_api($op, count($burbujas));
        $pendientes  = [];
        foreach ($burbujas as $indice => $texto) {
            if (! isset($ya_salieron[$indice + 1])) {
                $pendientes[] = $texto;
            }
        }
        if ($pendientes === []) {
            $enviados = [];
            foreach ($ya_salieron as $n => $fila) {
                $enviados[] = ['n' => (int) $n, 'mensaje_id' => (int) $fila->id, 'estado' => (string) $fila->estado];
            }

            return ['status' => 200, 'body' => ['canal' => 'cloud_api', 'enviados' => $enviados]];
        }
        $burbujas = $pendientes;

        /* Tope de largo para WhatsApp Web (hallazgo F4): el worker escribe todo a mano en el navegador y no puede con textos largos. */
        $total_de_caracteres = 0;
        foreach ($burbujas as $texto) {
            $total_de_caracteres += mb_strlen($texto);
        }
        if ($total_de_caracteres > self::MAXIMO_DE_CARACTERES_POR_WHATSAPP_WEB) {
            return $this->error(422, 'demasiado_largo_para_whatsapp_web', 'Con la ventana cerrada el mensaje sale por WhatsApp Web y tiene que tener hasta ' . self::MAXIMO_DE_CARACTERES_POR_WHATSAPP_WEB . ' caracteres en total. Acortalo o esperá a que el cliente escriba.');
        }

        /* 3. Antiduplicado por contenido. */
        $repetido = WhatsappWebEnvio::query()
            ->where('lead_cuestionario_id', $cuestionario->id)
            ->where('origen', WhatsappWebEnvio::ORIGEN_ADMIN)
            ->where('creado_por_admin_id', (int) $admin->id)
            ->whereIn('estado', [WhatsappWebEnvio::ESTADO_PROGRAMADO, WhatsappWebEnvio::ESTADO_RECLAMADO])
            ->where('created_at', '>=', $ahora->copy()->subMinutes(self::MINUTOS_ANTIDUPLICADO)->toDateTimeString())
            ->orderByDesc('id')
            ->get()
            ->first(function ($existente) use ($burbujas) {
                return array_values((array) $existente->burbujas) === $burbujas;
            });
        if ($repetido !== null) {
            return ['status' => 202, 'body' => ['canal' => 'whatsapp_web', 'envio' => $this->presentar_envio($repetido)]];
        }

        /* Lo que manda Lucas sale en el momento, a cualquier hora (19/12/2026): no espera la franja 08:30–21:30; vale 6 horas desde que sale. */
        $salida = $ahora->copy();

        $envio = WhatsappWebEnvio::query()->create([
            'uuid'                 => (string) Str::uuid(),
            'origen'               => WhatsappWebEnvio::ORIGEN_ADMIN,
            'lead_cuestionario_id' => $cuestionario->id,
            'chat_telefono'        => (string) $cuestionario->telefono,
            'contacto_nombre'      => mb_substr(trim((string) $cuestionario->nombre), 0, 80),
            'burbujas'             => $burbujas,
            'estado'               => WhatsappWebEnvio::ESTADO_PROGRAMADO,
            'programado_para'      => $salida,
            'vence_at'             => $salida->copy()->addHours(PrimerContactoService::HORAS_DE_VIGENCIA),
            'creado_por_admin_id'  => (int) $admin->id,
            'op'                   => $op,
        ]);

        Log::info('Diagnóstico: texto encolado para WhatsApp Web.', ['cuestionario_id' => $cuestionario->id, 'envio_id' => $envio->id, 'admin_id' => $admin->id, 'burbujas' => count($burbujas)]);

        return ['status' => 202, 'body' => ['canal' => 'whatsapp_web', 'envio' => $this->presentar_envio($envio)]];
    }

    /**
     * Las burbujas de una `op` que ya salieron por la Cloud API: filas de `whatsapp_personal_messages` con `op_id = "<op>:<n>"` en estado enviado,
     * entregado, leído o simulado (las `fallido`, `pendiente` o `incierto` no cuentan como enviadas).
     *
     * @param string $op       `op` del pedido.
     * @param int    $cantidad Cuántas burbujas trae el pedido.
     *
     * @return array<int, object> Filas indexadas por el número de burbuja (1 a `$cantidad`).
     */
    private function burbujas_ya_enviadas_por_la_api(string $op, int $cantidad): array
    {
        $base   = mb_substr($op, 0, self::LARGO_DE_OP_POR_BURBUJA);
        $op_ids = [];
        for ($n = 1; $n <= $cantidad; $n++) {
            $op_ids[$base . ':' . $n] = $n;
        }

        $filas = DB::table('whatsapp_personal_messages')
            ->whereIn('op_id', array_keys($op_ids))
            ->whereIn('estado', ['enviado', 'entregado', 'leido', 'simulado'])
            ->get(['id', 'op_id', 'estado']);

        $salieron = [];
        foreach ($filas as $fila) {
            $salieron[$op_ids[(string) $fila->op_id]] = $fila;
        }
        ksort($salieron);

        return $salieron;
    }

    /**
     * Traduce el error de {@see WhatsappPersonalEnvioService} (`{code, mensaje}`) a la forma de estos endpoints (`{message, code}`), con los códigos de C1.
     *
     * @param array{status: int, body: array<string, mixed>} $resultado Respuesta del servicio de envío.
     * @param int                                            $enviados  Cuántas burbujas ya habían salido antes del fallo.
     *
     * @return array{status: int, body: array<string, mixed>}
     */
    private function traducir_el_error(array $resultado, int $enviados): array
    {
        $codigo  = isset($resultado['body']['code']) ? (string) $resultado['body']['code'] : '';
        $mensaje = isset($resultado['body']['mensaje']) ? (string) $resultado['body']['mensaje'] : 'No se pudo enviar.';

        switch ($codigo) {
            case 'tope_de_envios':
            case 'demasiado_rapido':
                return $this->error(429, 'tope_de_envios', $mensaje);
            case 'op_con_otro_contenido':
            case 'op_incierta':
            case 'op_en_curso':
                return $this->error(409, $codigo, $mensaje, ['enviados' => $enviados]);
            case 'envio_incierto':
                return $this->error(502, 'envio_incierto', $mensaje, ['enviados' => $enviados]);
            default:
                /* `envio_rechazado` y todo lo demás (ventana que se cerró en el medio, número que dejó de estar listo): no salió. */
                return $this->error(422, 'envio_rechazado', $mensaje, ['enviados' => $enviados]);
        }
    }

    /**
     * El envío de ese id SI pertenece al diagnóstico (un envío de otro diagnóstico no se toca desde éste).
     *
     * @param LeadCuestionario $cuestionario El diagnóstico.
     * @param int              $envio_id     Id del envío.
     * @param bool             $bloquear     true = `SELECT ... FOR UPDATE` (sólo dentro de una transacción).
     *
     * @return WhatsappWebEnvio|null
     */
    private function envio_del_diagnostico(LeadCuestionario $cuestionario, int $envio_id, bool $bloquear = false): ?WhatsappWebEnvio
    {
        $consulta = WhatsappWebEnvio::query()
            ->where('id', $envio_id)
            ->where('lead_cuestionario_id', $cuestionario->id);
        if ($bloquear) {
            $consulta->lockForUpdate();
        }

        return $consulta->first();
    }

    /**
     * Cuántas burbujas de un envío ya `enviado` figuran como mensaje saliente de cuerpo idéntico en el chat (conciliación de sólo lectura).
     *
     * @param WhatsappWebEnvio   $envio    El envío.
     * @param array<int, string> $burbujas Sus burbujas.
     *
     * @return int 0 si el envío no está `enviado`.
     */
    private function contar_ecos(WhatsappWebEnvio $envio, array $burbujas): int
    {
        if ($envio->estado !== WhatsappWebEnvio::ESTADO_ENVIADO || $envio->enviado_at === null) {
            return 0;
        }

        $telefono = (string) $envio->chat_telefono;
        $chats    = array_values(array_unique(array_merge([$telefono], $this->conversaciones->personal_chats([$telefono]))));
        $desde    = Carbon::parse($envio->enviado_at)->subMinutes(10)->toDateTimeString();

        $cuerpos = [];
        $salientes = DB::table('whatsapp_personal_messages')
            ->whereIn('chat_telefono', $chats)
            ->where('direccion', 'out')
            ->where('sent_at', '>=', $desde)
            ->pluck('cuerpo');
        foreach ($salientes as $cuerpo) {
            $cuerpos[trim((string) $cuerpo)] = true;
        }

        $ecos = 0;
        foreach ($burbujas as $burbuja) {
            if (isset($cuerpos[trim($burbuja)])) {
                $ecos++;
            }
        }

        return $ecos;
    }

    /**
     * Los últimos 10 dígitos de un teléfono (característica y abonado): sirve para reconocer el mismo número guardado como `+549…`, `+54…` o sin país.
     *
     * @param string $telefono Teléfono en cualquier formato.
     *
     * @return string
     */
    private function ultimos_diez_digitos(string $telefono): string
    {
        return substr((string) preg_replace('/\D+/', '', $telefono), -10);
    }

    /**
     * Un error con la forma de los endpoints nuevos: `{message, code}` (más lo extra). Nunca repite el texto de los mensajes.
     *
     * @param int                  $status  Estado HTTP.
     * @param string               $code    Código estable.
     * @param string               $mensaje Texto en español.
     * @param array<string, mixed> $extra   Campos extra (`enviados`).
     *
     * @return array{status: int, body: array<string, mixed>}
     */
    private function error(int $status, string $code, string $mensaje, array $extra = []): array
    {
        return ['status' => $status, 'body' => ['message' => $mensaje, 'code' => $code] + $extra];
    }
}
