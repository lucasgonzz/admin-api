<?php

namespace App\Services\Diagnostico;

use App\Models\DiagnosticoSugerencia;
use App\Models\LeadCuestionario;
use App\Models\LeadPipelineStatus;
use App\Models\Pipeline;
use App\Models\WhatsappWebEnvio;
use App\Services\Conversations\ConversationCursor;
use App\Services\Conversations\SubjectConversationsService;
use App\Services\Cuestionario\CuestionarioCatalogo;
use App\Services\Cuestionario\CuestionarioPresenter;
use Database\Seeders\PipelineLeadSeeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Seguimiento diario de los diagnósticos web abiertos por la tarea programada de Claude Code (misión diagnostico-martin-seguimiento, 13/12/2026).
 *
 * Hace dos cosas, las dos detrás de las rutas `claude/diagnosticos/*`:
 *
 *  1. {@see listar()}: los diagnósticos que todavía no se marcaron como ganados ni perdidos, cada uno con TODO su historial de WhatsApp (con día, fecha y
 *     hora de Argentina por mensaje) y la fecha de «ahora», para que Claude decida si hay que mandar algo, recordar una reunión o seguir esperando.
 *  2. {@see registrar()}: deja la sugerencia de seguimiento de Claude en la tarjeta del diagnóstico (origen `seguimiento`), para que Lucas la lea, la edite
 *     y la mande. **Nunca envía nada**: ni Kapso, ni el número personal, ni la cola de WhatsApp Web.
 *
 * Cuándo un diagnóstico está «abierto» (ver {@see abiertos()}): es calificado o tibio, no es un ensayo, es de los últimos `dias` días, es el más nuevo de su
 * teléfono, y su lead (si tiene) no quedó ganado ni perdido (ni por `leads.status` ni por la tarjeta más nueva del pipeline «Leads»).
 */
class DiagnosticoSeguimientoService
{
    /** Días hacia atrás que se miran por defecto. */
    const DIAS_POR_DEFECTO = 60;

    /** Tope de días hacia atrás. */
    const DIAS_MAXIMOS = 365;

    /** Diagnósticos por página por defecto. */
    const POR_PAGINA_POR_DEFECTO = 10;

    /** Tope de diagnósticos por página (cada uno trae su historial: la respuesta puede pesar). */
    const POR_PAGINA_MAXIMO = 25;

    /** Tope de mensajes de historial por diagnóstico (los más nuevos). */
    const MENSAJES_MAXIMOS = 300;

    /** Mensajes por página al recorrer el historial hacia atrás. */
    const TAMANO_DE_PAGINA_DEL_HISTORIAL = 100;

    /** Cuántas burbujas como máximo trae una sugerencia. */
    const MAXIMO_DE_BURBUJAS = 5;

    /** Largo máximo de una burbuja (el de WhatsApp). */
    const LARGO_DE_BURBUJA = 4096;

    /** Largo máximo del motivo. */
    const LARGO_DEL_MOTIVO = 80;

    /** Largo máximo del razonamiento. */
    const LARGO_DEL_RAZONAMIENTO = 2000;

    /** Modelo que se anota en la fila: la sugerencia la escribe Claude Code, no DeepSeek. */
    const MODELO = 'claude-code';

    /** Estados de un envío por WhatsApp Web que todavía piden atención de Lucas. */
    const ESTADOS_DE_ENVIO_PENDIENTE = [
        WhatsappWebEnvio::ESTADO_PROGRAMADO,
        WhatsappWebEnvio::ESTADO_RECLAMADO,
        WhatsappWebEnvio::ESTADO_VENCIDO,
        WhatsappWebEnvio::ESTADO_FALLO,
        WhatsappWebEnvio::ESTADO_INCIERTO,
    ];

    /** @var SubjectConversationsService Lee el chat del número personal. */
    private $conversaciones;

    /** @var CuestionarioConversacionService Da el contrato de una sugerencia y de un envío (`presentar_*`). */
    private $presentador;

    /** @var DiagnosticoSugerenciaService Aviso por push, último entrante y utilidades de teléfono. */
    private $sugerencias;

    /** @var DiagnosticoSugerenciaPrompt Advertencias de las burbujas (precio, prueba gratis, «soy Lucas»). */
    private $prompt;

    /**
     * @param SubjectConversationsService      $conversaciones Lector del chat personal.
     * @param CuestionarioConversacionService  $presentador    Contrato C1 de sugerencias y envíos.
     * @param DiagnosticoSugerenciaService     $sugerencias    Servicio de las sugerencias automáticas.
     * @param DiagnosticoSugerenciaPrompt      $prompt         Reglas de las burbujas.
     */
    public function __construct(
        SubjectConversationsService $conversaciones,
        CuestionarioConversacionService $presentador,
        DiagnosticoSugerenciaService $sugerencias,
        DiagnosticoSugerenciaPrompt $prompt
    ) {
        $this->conversaciones = $conversaciones;
        $this->presentador    = $presentador;
        $this->sugerencias    = $sugerencias;
        $this->prompt         = $prompt;
    }

    // ---------------------------------------------------------------------------------------------
    // GET: los diagnósticos abiertos
    // ---------------------------------------------------------------------------------------------

    /**
     * El listado de seguimiento: los diagnósticos abiertos, paginados, cada uno con su historial completo.
     *
     * @param int|null $id         Sólo ese diagnóstico (si está abierto).
     * @param int      $dias       Días hacia atrás (se acota a 1..365).
     * @param int      $pagina     Página (desde 1).
     * @param int      $por_pagina Diagnósticos por página (se acota a 1..25).
     *
     * @return array<string, mixed> El cuerpo de la respuesta 200.
     */
    public function listar(?int $id, int $dias, int $pagina, int $por_pagina): array
    {
        $dias       = max(1, min(self::DIAS_MAXIMOS, $dias));
        $por_pagina = max(1, min(self::POR_PAGINA_MAXIMO, $por_pagina));
        $pagina     = max(1, $pagina);
        $ahora      = Carbon::now()->setTimezone(PrimerContactoCatalogo::ZONA);

        $abiertos      = $this->abiertos($id, $dias);
        $total         = count($abiertos);
        $ultima_pagina = max(1, (int) ceil($total / $por_pagina));
        $de_la_pagina  = array_slice($abiertos, ($pagina - 1) * $por_pagina, $por_pagina);

        /* Datos del lead de los que están en la página, con un pedido por tabla (sin consultas por diagnóstico). */
        $leads = $this->datos_de_los_leads($de_la_pagina);

        $diagnosticos = [];
        foreach ($de_la_pagina as $cuestionario) {
            $diagnosticos[] = $this->armar_diagnostico($cuestionario, $ahora, $leads);
        }

        return [
            'ahora'         => $ahora->toIso8601String(),
            'ahora_dia'     => DiagnosticoSugerenciaPrompt::DIAS[(int) $ahora->dayOfWeek],
            'filtros'       => ['id' => $id, 'dias' => $dias],
            'pagina'        => $pagina,
            'por_pagina'    => $por_pagina,
            'total'         => $total,
            'ultima_pagina' => $ultima_pagina,
            'diagnosticos'  => $diagnosticos,
        ];
    }

    /**
     * Los diagnósticos abiertos, del más nuevo al más viejo.
     *
     * Orden de los filtros: (1) calificado o tibio, no ensayo y dentro de los últimos `dias`; (2) uno por teléfono, el más nuevo; (3) fuera los que su lead
     * dejó ganados o perdidos. Un diagnóstico sin lead, o con un lead que ya no existe, queda abierto; `en_pausa` y cualquier otro estado también.
     *
     * @param int|null $id   Sólo ese diagnóstico.
     * @param int      $dias Días hacia atrás.
     *
     * @return array<int, LeadCuestionario>
     */
    public function abiertos(?int $id, int $dias): array
    {
        $desde = Carbon::now()->subDays($dias)->toDateTimeString();

        /* Primero se arma la persona (el diagnóstico más nuevo) y recién después se descarta el «No sirve»: filtrarlo antes en SQL dejaría que un
           diagnóstico anterior sin marca reabriera a una persona que Lucas ya descartó (misión diagnostico-embudo-propio, ronda 2). */
        $consulta = LeadCuestionario::query()
            ->where('ensayo', false)
            ->whereIn('resultado', ['calificado', 'tibio'])
            ->where('created_at', '>=', $desde)
            ->orderByDesc('id');

        /* Uno por persona: como vienen del id más alto al más bajo, gana el primero que aparece de cada teléfono; si tiene lead, ese lead tampoco se
           repite (dos diagnósticos del mismo lead con teléfonos escritos distinto son la misma persona). */
        $por_telefono = [];
        $leads_vistos = [];
        foreach ($consulta->get() as $cuestionario) {
            $clave = $this->sugerencias->ultimos_diez_digitos((string) $cuestionario->telefono);
            $lead  = $cuestionario->lead_id !== null ? (int) $cuestionario->lead_id : null;
            if (isset($por_telefono[$clave]) || ($lead !== null && isset($leads_vistos[$lead]))) {
                continue;
            }
            $por_telefono[$clave] = $cuestionario;
            if ($lead !== null) {
                $leads_vistos[$lead] = true;
            }
        }

        /* Fuera la persona cuyo diagnóstico más nuevo es «No sirve», y, si se pidió uno solo, todo lo que no sea ese. */
        foreach ($por_telefono as $clave => $cuestionario) {
            if ((string) $cuestionario->marca === LeadCuestionario::MARCA_NO_SIRVE || ($id !== null && (int) $cuestionario->id !== $id)) {
                unset($por_telefono[$clave]);
            }
        }
        $candidatos = array_values($por_telefono);

        /* Los leads ya cerrados (ganado o perdido) no se siguen. */
        $cerrados = $this->leads_cerrados($candidatos);

        $abiertos = [];
        foreach ($candidatos as $cuestionario) {
            if ($cuestionario->lead_id !== null && isset($cerrados[(int) $cuestionario->lead_id])) {
                continue;
            }
            $abiertos[] = $cuestionario;
        }

        return $abiertos;
    }

    /**
     * De los leads de unos diagnósticos, cuáles están cerrados: por `leads.status` (ganado o perdido) o porque la tarjeta MÁS NUEVA del lead en el pipeline
     * «Leads» está en una etapa ganada o perdida. (Mover a una etapa ganada no toca `leads.status`: por eso se mira también la tarjeta.)
     *
     * @param array<int, LeadCuestionario> $cuestionarios Los diagnósticos candidatos.
     *
     * @return array<int, bool> Id de lead => true, sólo de los cerrados.
     */
    private function leads_cerrados(array $cuestionarios): array
    {
        $ids = [];
        foreach ($cuestionarios as $cuestionario) {
            if ($cuestionario->lead_id !== null) {
                $ids[(int) $cuestionario->lead_id] = true;
            }
        }
        if ($ids === []) {
            return [];
        }
        $ids = array_keys($ids);

        $cerrados = [];

        /* (a) Por el estado del lead. */
        $estados = DB::table('leads')->whereIn('id', $ids)->pluck('status', 'id')->all();
        foreach ($estados as $lead_id => $estado) {
            if (in_array((string) $estado, ['cerrado_ganado', 'cerrado_perdido'], true)) {
                $cerrados[(int) $lead_id] = true;
            }
        }

        /* (b) Por la etapa de la tarjeta más nueva. */
        foreach ($this->etapas_de_la_tarjeta_mas_nueva($ids) as $lead_id => $etapa) {
            if (in_array($etapa['tipo'], ['won', 'lost'], true)) {
                $cerrados[(int) $lead_id] = true;
            }
        }

        return $cerrados;
    }

    /**
     * La etapa de la tarjeta MÁS NUEVA (mayor id) de cada lead en el pipeline «Leads».
     *
     * @param array<int, int> $lead_ids Ids de lead.
     *
     * @return array<int, array{nombre: string, tipo: string}> Id de lead => etapa; los leads sin tarjeta no figuran.
     */
    private function etapas_de_la_tarjeta_mas_nueva(array $lead_ids): array
    {
        $pipeline = Pipeline::query()->where('slug', PipelineLeadSeeder::SLUG)->first();
        if ($pipeline === null || $lead_ids === []) {
            return [];
        }

        $tarjetas = DB::table('pipeline_opportunities')
            ->join('pipeline_stages', 'pipeline_stages.id', '=', 'pipeline_opportunities.stage_id')
            ->where('pipeline_opportunities.pipeline_id', $pipeline->id)
            ->whereIn('pipeline_opportunities.lead_id', $lead_ids)
            ->orderBy('pipeline_opportunities.id')
            ->get(['pipeline_opportunities.lead_id as lead_id', 'pipeline_stages.name as nombre', 'pipeline_stages.type as tipo']);

        /* Ordenadas de la más vieja a la más nueva: la última que se asigna es la más nueva. */
        $etapas = [];
        foreach ($tarjetas as $tarjeta) {
            $etapas[(int) $tarjeta->lead_id] = ['nombre' => (string) $tarjeta->nombre, 'tipo' => (string) $tarjeta->tipo];
        }

        return $etapas;
    }

    /**
     * Estado, etiqueta y etapa de los leads de la página (un pedido por tabla).
     *
     * @param array<int, LeadCuestionario> $cuestionarios Los diagnósticos de la página.
     *
     * @return array<int, array<string, mixed>> Id de lead => bloque `lead` del contrato; un lead que ya no existe no figura.
     */
    private function datos_de_los_leads(array $cuestionarios): array
    {
        $ids = [];
        foreach ($cuestionarios as $cuestionario) {
            if ($cuestionario->lead_id !== null) {
                $ids[(int) $cuestionario->lead_id] = true;
            }
        }
        if ($ids === []) {
            return [];
        }
        $ids = array_keys($ids);

        $estados   = DB::table('leads')->whereIn('id', $ids)->pluck('status', 'id')->all();
        $etapas    = $this->etapas_de_la_tarjeta_mas_nueva($ids);
        $etiquetas = LeadPipelineStatus::query()->whereIn('slug', array_values(array_unique(array_map('strval', $estados))))->pluck('label', 'slug')->all();

        $datos = [];
        foreach ($estados as $lead_id => $estado) {
            $slug = (string) $estado;
            $datos[(int) $lead_id] = [
                'id'           => (int) $lead_id,
                'estado'       => $slug,
                'estado_label' => isset($etiquetas[$slug]) ? (string) $etiquetas[$slug] : LeadPipelineStatus::humanize_slug($slug),
                'etapa'        => isset($etapas[(int) $lead_id]) ? $etapas[(int) $lead_id]['nombre'] : null,
                'etapa_tipo'   => isset($etapas[(int) $lead_id]) ? $etapas[(int) $lead_id]['tipo'] : null,
            ];
        }

        return $datos;
    }

    /**
     * El bloque de un diagnóstico para el listado: datos, respuestas, reunión, lead, sugerencia vigente, último mensaje, historial y envíos pendientes.
     *
     * @param LeadCuestionario                $cuestionario El diagnóstico.
     * @param Carbon                          $ahora        Momento actual en hora de Argentina.
     * @param array<int, array<string,mixed>> $leads        Bloques `lead` por id de lead (de {@see datos_de_los_leads()}).
     *
     * @return array<string, mixed>
     */
    private function armar_diagnostico(LeadCuestionario $cuestionario, Carbon $ahora, array $leads): array
    {
        $telefono = (string) $cuestionario->telefono;
        $creado   = Carbon::parse($cuestionario->created_at)->setTimezone(PrimerContactoCatalogo::ZONA);

        $reunion_inicio = $cuestionario->reunion_inicio !== null ? Carbon::parse($cuestionario->reunion_inicio)->setTimezone(PrimerContactoCatalogo::ZONA) : null;

        $historial = $this->historial($cuestionario, $telefono);

        /* Último mensaje del chat (sin contar reacciones) y cuántas horas pasaron desde él. */
        $ultimo = $this->ultimo_mensaje_del_chat($telefono);
        $ultimo_mensaje = null;
        if ($ultimo !== null) {
            $momento        = Carbon::parse($ultimo->sent_at, PrimerContactoCatalogo::ZONA);
            $ultimo_mensaje = [
                'id'          => (int) $ultimo->id,
                'direccion'   => $ultimo->direccion === 'in' ? 'in' : 'out',
                'enviado_at'  => $momento->toIso8601String(),
                'horas_desde' => round(($ahora->getTimestamp() - $momento->getTimestamp()) / 3600, 1),
            ];
        }

        /* La sugerencia `lista` más nueva (o null). */
        $vigente = DiagnosticoSugerencia::query()
            ->where('lead_cuestionario_id', $cuestionario->id)
            ->where('estado', DiagnosticoSugerencia::ESTADO_LISTA)
            ->orderByDesc('id')
            ->first();

        /* Envíos por WhatsApp Web que todavía piden atención, el más viejo primero. */
        $envios = WhatsappWebEnvio::query()
            ->where('lead_cuestionario_id', $cuestionario->id)
            ->whereIn('estado', self::ESTADOS_DE_ENVIO_PENDIENTE)
            ->orderBy('id')
            ->get();
        $envios_pendientes = [];
        foreach ($envios as $envio) {
            $envios_pendientes[] = $this->presentador->presentar_envio($envio);
        }

        return [
            'id'              => (int) $cuestionario->id,
            /* Marca manual de Lucas: `{valor, label, at, por_admin_id}` o null si está en «Nuevos» (aditivo). */
            'marca'           => CuestionarioPresenter::marca_de($cuestionario),
            'nombre'          => (string) $cuestionario->nombre,
            'negocio'         => (string) $cuestionario->negocio,
            'telefono'        => $telefono,
            'creado_at'       => $creado->toIso8601String(),
            'creado_dia'      => DiagnosticoSugerenciaPrompt::DIAS[(int) $creado->dayOfWeek],
            'resultado'       => (string) $cuestionario->resultado,
            'resultado_label' => CuestionarioCatalogo::etiqueta_de_resultado((string) $cuestionario->resultado),
            'respuestas'      => CuestionarioCatalogo::respuestas_legibles(is_array($cuestionario->respuestas) ? $cuestionario->respuestas : []),
            'reunion'         => [
                'estado'     => $cuestionario->reunion_estado !== null ? (string) $cuestionario->reunion_estado : null,
                'inicio'     => $reunion_inicio !== null ? $reunion_inicio->toIso8601String() : null,
                'inicio_dia' => $reunion_inicio !== null ? DiagnosticoSugerenciaPrompt::DIAS[(int) $reunion_inicio->dayOfWeek] : null,
                'texto'      => $cuestionario->reunion_texto !== null ? (string) $cuestionario->reunion_texto : null,
                'meet_url'   => $cuestionario->reunion_meet_url !== null ? (string) $cuestionario->reunion_meet_url : null,
            ],
            'lead'               => $cuestionario->lead_id !== null && isset($leads[(int) $cuestionario->lead_id]) ? $leads[(int) $cuestionario->lead_id] : null,
            'sugerencia_vigente' => $vigente !== null ? $this->presentador->presentar_sugerencia($vigente) : null,
            'ultimo_mensaje'     => $ultimo_mensaje,
            'mensajes'           => $historial['mensajes'],
            'mensajes_total'     => $historial['total'],
            'historial_truncado' => $historial['truncado'],
            'envios_pendientes'  => $envios_pendientes,
        ];
    }

    /**
     * El historial del chat de un diagnóstico, del más viejo al más nuevo, con día y hora de Argentina por mensaje.
     *
     * Pagina el chat del número personal hacia atrás de a 100 hasta agotarlo o juntar {@see MENSAJES_MAXIMOS} (si se corta, quedan los más nuevos y
     * `truncado` es true). Las reacciones (un emoji sobre otro mensaje) no cuentan como mensajes.
     *
     * Es público desde la misión diagnostico-embudo-propio (U6): `DiagnosticoConversacionesService` lo reutiliza y su salida no cambió.
     *
     * @param LeadCuestionario $cuestionario El diagnóstico (para saber qué burbujas salieron por WhatsApp Web).
     * @param string           $telefono     Teléfono del diagnóstico.
     *
     * @return array{mensajes: array<int, array<string, mixed>>, total: int, truncado: bool}
     */
    public function historial(LeadCuestionario $cuestionario, string $telefono): array
    {
        /* Páginas hacia atrás: cada una viene ordenada de la más vieja a la más nueva, así que se antepone. */
        $crudos   = [];
        $cursor   = null;
        $hay_mas  = false;
        do {
            $pagina  = $this->conversaciones->personal_messages_for_phone($telefono, $cursor, self::TAMANO_DE_PAGINA_DEL_HISTORIAL);
            $crudos  = array_merge($pagina['mensajes'], $crudos);
            $hay_mas = (bool) $pagina['hay_mas'];
            $cursor  = $hay_mas && is_string($pagina['antes_de']) ? ConversationCursor::decode($pagina['antes_de']) : null;
        } while ($hay_mas && $cursor !== null && count($crudos) < self::MENSAJES_MAXIMOS);

        /* Fuera las reacciones. */
        $mensajes_crudos = [];
        foreach ($crudos as $crudo) {
            if (isset($crudo['tipo']) && $crudo['tipo'] === 'reaction') {
                continue;
            }
            $mensajes_crudos[] = $crudo;
        }

        $truncado = $hay_mas || count($mensajes_crudos) > self::MENSAJES_MAXIMOS;
        if (count($mensajes_crudos) > self::MENSAJES_MAXIMOS) {
            $mensajes_crudos = array_slice($mensajes_crudos, count($mensajes_crudos) - self::MENSAJES_MAXIMOS);
        }

        /* Textos de las burbujas que salieron por WhatsApp Web (envíos `enviado` del diagnóstico), normalizados para compararlos. */
        $textos_web = [];
        $enviados   = WhatsappWebEnvio::query()->where('lead_cuestionario_id', $cuestionario->id)->where('estado', WhatsappWebEnvio::ESTADO_ENVIADO)->get();
        foreach ($enviados as $envio) {
            foreach ((array) $envio->burbujas as $burbuja) {
                $textos_web[$this->normalizar_texto((string) $burbuja)] = true;
            }
        }

        $mensajes = [];
        foreach ($mensajes_crudos as $crudo) {
            $sale    = isset($crudo['direccion']) && $crudo['direccion'] === 'out';
            $momento = Carbon::parse((string) $crudo['enviado_at'])->setTimezone(PrimerContactoCatalogo::ZONA);
            $texto   = isset($crudo['texto']) ? (string) $crudo['texto'] : '';

            $mensajes[] = [
                'id'               => (int) substr((string) $crudo['id'], strpos((string) $crudo['id'], ':') + 1),
                'direccion'        => $sale ? 'out' : 'in',
                'autor'            => $sale ? 'martin' : 'contacto',
                'origen'           => isset($crudo['origen']) ? (string) $crudo['origen'] : 'otro',
                'tipo'             => isset($crudo['tipo']) ? (string) $crudo['tipo'] : 'text',
                'texto'            => $texto,
                'transcripcion'    => ! empty($crudo['transcripcion']),
                'enviado_at'       => $momento->toIso8601String(),
                'dia'              => DiagnosticoSugerenciaPrompt::DIAS[(int) $momento->dayOfWeek],
                'por_whatsapp_web' => $sale && $texto !== '' && isset($textos_web[$this->normalizar_texto($texto)]),
            ];
        }

        /* Si no se cortó, el total es lo que se leyó; si se cortó, se cuenta en la base. */
        $total = count($mensajes);
        if ($truncado) {
            $total = (int) DB::table('whatsapp_personal_messages')->whereIn('chat_telefono', $this->chats_de($telefono))->where('tipo', '!=', 'reaction')->count();
        }

        return ['mensajes' => $mensajes, 'total' => $total, 'truncado' => $truncado];
    }

    /**
     * Un texto sin espacios de más (recortado y con los blancos repetidos colapsados), para comparar lo que salió con lo que se encoló.
     *
     * @param string $texto El texto.
     *
     * @return string
     */
    private function normalizar_texto(string $texto): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $texto));
    }

    /**
     * Los chats del número personal que corresponden a un teléfono (el mismo número guardado como `+549…`, `+54…` o sin país).
     *
     * @param string $telefono Teléfono del diagnóstico.
     *
     * @return array<int, string>
     */
    private function chats_de(string $telefono): array
    {
        return array_values(array_unique(array_merge([$telefono], $this->conversaciones->personal_chats([$telefono]))));
    }

    /**
     * La fila del último mensaje del chat que no sea una reacción (de cualquier dirección y origen), o null.
     *
     * @param string $telefono Teléfono del diagnóstico.
     *
     * @return object|null Fila con `id`, `direccion` y `sent_at`.
     */
    private function ultimo_mensaje_del_chat(string $telefono)
    {
        $fila = DB::table('whatsapp_personal_messages')
            ->whereIn('chat_telefono', $this->chats_de($telefono))
            ->where('tipo', '!=', 'reaction')
            ->orderByDesc('sent_at')
            ->orderByDesc('id')
            ->first(['id', 'direccion', 'sent_at']);

        return $fila !== null ? $fila : null;
    }

    // ---------------------------------------------------------------------------------------------
    // POST: la sugerencia de seguimiento
    // ---------------------------------------------------------------------------------------------

    /**
     * Valida el cuerpo del POST (lo mínimo, porque el que llama es un agente sin formulario: una burbuja vacía o siete llegarían a la tarjeta de Lucas).
     *
     * @param array<string, mixed> $datos Cuerpo recibido.
     *
     * @return array{errores: array<string, array<int, string>>, limpio: array<string, mixed>} Los errores (campo => mensajes) y los datos ya limpios.
     */
    public function validar(array $datos): array
    {
        $errores = [];
        $limpio  = ['burbujas' => [], 'motivo' => '', 'razonamiento' => null, 'enviar_desde' => null, 'ultimo_mensaje_id' => null];

        /* Burbujas: de 1 a 5 textos, cada uno (ya recortado) no vacío y de hasta 4096 caracteres. */
        $burbujas = isset($datos['burbujas']) ? $datos['burbujas'] : null;
        if (! is_array($burbujas) || $burbujas === []) {
            $errores['burbujas'][] = 'Mandá entre 1 y ' . self::MAXIMO_DE_BURBUJAS . ' burbujas (un array de textos).';
        } elseif (count($burbujas) > self::MAXIMO_DE_BURBUJAS) {
            $errores['burbujas'][] = 'No más de ' . self::MAXIMO_DE_BURBUJAS . ' burbujas.';
        } else {
            foreach (array_values($burbujas) as $posicion => $burbuja) {
                $texto = is_string($burbuja) ? trim($burbuja) : '';
                if ($texto === '') {
                    $errores['burbujas'][] = 'La burbuja ' . ($posicion + 1) . ' está vacía o no es un texto.';
                } elseif (mb_strlen($texto) > self::LARGO_DE_BURBUJA) {
                    $errores['burbujas'][] = 'La burbuja ' . ($posicion + 1) . ' pasa de ' . self::LARGO_DE_BURBUJA . ' caracteres.';
                } else {
                    $limpio['burbujas'][] = $texto;
                }
            }
        }

        /* Motivo: obligatorio, hasta 80 caracteres. */
        $motivo = isset($datos['motivo']) && is_string($datos['motivo']) ? trim($datos['motivo']) : '';
        if ($motivo === '') {
            $errores['motivo'][] = 'El motivo es obligatorio (por ejemplo «confirmar reunión»).';
        } elseif (mb_strlen($motivo) > self::LARGO_DEL_MOTIVO) {
            $errores['motivo'][] = 'El motivo pasa de ' . self::LARGO_DEL_MOTIVO . ' caracteres.';
        } else {
            $limpio['motivo'] = $motivo;
        }

        /* Razonamiento: opcional, hasta 2000 caracteres. */
        if (isset($datos['razonamiento']) && $datos['razonamiento'] !== '') {
            if (! is_string($datos['razonamiento']) || mb_strlen(trim($datos['razonamiento'])) > self::LARGO_DEL_RAZONAMIENTO) {
                $errores['razonamiento'][] = 'El razonamiento tiene que ser un texto de hasta ' . self::LARGO_DEL_RAZONAMIENTO . ' caracteres.';
            } else {
                $limpio['razonamiento'] = trim($datos['razonamiento']);
            }
        }

        /* Enviar desde: opcional, una fecha y hora que se lee en hora de Argentina. */
        if (isset($datos['enviar_desde']) && $datos['enviar_desde'] !== '') {
            try {
                if (! is_string($datos['enviar_desde'])) {
                    throw new \InvalidArgumentException('No es un texto.');
                }
                $limpio['enviar_desde'] = Carbon::parse($datos['enviar_desde'], PrimerContactoCatalogo::ZONA)->setTimezone(PrimerContactoCatalogo::ZONA);
            } catch (\Throwable $e) {
                $errores['enviar_desde'][] = 'No se entiende la fecha: usá «AAAA-MM-DD HH:MM» o una fecha ISO.';
            }
        }

        /* Último mensaje leído: opcional, un id entero positivo. */
        if (isset($datos['ultimo_mensaje_id']) && $datos['ultimo_mensaje_id'] !== '') {
            if (is_numeric($datos['ultimo_mensaje_id']) && (int) $datos['ultimo_mensaje_id'] > 0 && (string) (int) $datos['ultimo_mensaje_id'] === (string) $datos['ultimo_mensaje_id']) {
                $limpio['ultimo_mensaje_id'] = (int) $datos['ultimo_mensaje_id'];
            } else {
                $errores['ultimo_mensaje_id'][] = 'El ultimo_mensaje_id tiene que ser un entero positivo.';
            }
        }

        return ['errores' => $errores, 'limpio' => $limpio];
    }

    /**
     * Busca un diagnóstico que se pueda seguir (existe y no es un ensayo).
     *
     * @param int $id Id del diagnóstico.
     *
     * @return LeadCuestionario|null
     */
    public function buscar(int $id): ?LeadCuestionario
    {
        return LeadCuestionario::query()->where('id', $id)->where('ensayo', false)->first();
    }

    /**
     * Deja la sugerencia de seguimiento de Claude en la tarjeta del diagnóstico. **No envía nada.**
     *
     * Reglas, en orden:
     *  1. Si vino `ultimo_mensaje_id` y el último mensaje del chat ya es otro (el lead o Lucas escribió después de que la tarea leyó), 409: la sugerencia
     *     quedó vieja y no se guarda nada.
     *  2. Idempotente por día: si ya hay una `lista` de seguimiento de hoy con exactamente las mismas burbujas, se devuelve esa (200) sin crear ni avisar.
     *  3. Si no, en una transacción la `lista` anterior del diagnóstico pasa a `reemplazada` y se crea la nueva (201), con las advertencias del servidor;
     *     después se avisa por push a Lucas.
     *
     * `motivo` y `enviar_desde` no tienen columna propia: viajan dentro de `razonamiento`, que es lo que la tarjeta del admin ya muestra.
     *
     * @param LeadCuestionario $cuestionario El diagnóstico (ya validado como existente y no ensayo).
     * @param array<string, mixed> $datos    Datos limpios de {@see validar()}.
     *
     * @return array<string, mixed> `status` 201 | 200 | 409 y, según el caso, `sugerencia`/`ya_existia` o `code`/`message`/`ultimo_mensaje_id`.
     */
    public function registrar(LeadCuestionario $cuestionario, array $datos): array
    {
        $telefono = (string) $cuestionario->telefono;

        /* 1. ¿La conversación cambió desde que la tarea la leyó? */
        if ($datos['ultimo_mensaje_id'] !== null) {
            $ultimo    = $this->ultimo_mensaje_del_chat($telefono);
            $ultimo_id = $ultimo !== null ? (int) $ultimo->id : null;
            if ($ultimo_id !== $datos['ultimo_mensaje_id']) {
                return [
                    'status'            => 409,
                    'code'              => 'conversacion_cambio',
                    'message'           => 'La conversación cambió después de que la tarea la leyó: volvé a leer el diagnóstico y rearmá el seguimiento.',
                    'ultimo_mensaje_id' => $ultimo_id,
                ];
            }
        }

        /* 2. Idempotencia: la misma sugerencia de seguimiento ya guardada hoy (fecha de Argentina). */
        $inicio_del_dia = Carbon::now()->setTimezone(PrimerContactoCatalogo::ZONA)->startOfDay()->toDateTimeString();
        $de_hoy = DiagnosticoSugerencia::query()
            ->where('lead_cuestionario_id', $cuestionario->id)
            ->where('origen', DiagnosticoSugerencia::ORIGEN_SEGUIMIENTO)
            ->where('estado', DiagnosticoSugerencia::ESTADO_LISTA)
            ->where('created_at', '>=', $inicio_del_dia)
            ->orderByDesc('id')
            ->get();
        foreach ($de_hoy as $existente) {
            if (array_values((array) $existente->burbujas) === $datos['burbujas']) {
                return ['status' => 200, 'sugerencia' => $this->presentador->presentar_sugerencia($existente), 'ya_existia' => true];
            }
        }

        /* 3. Se guarda: la anterior `lista` deja de valer y manda la nueva. */
        $razonamiento = $this->armar_razonamiento($datos['motivo'], $datos['enviar_desde'], $datos['razonamiento']);
        $ahora        = Carbon::now()->toDateTimeString();
        $sugerencia   = null;

        DB::transaction(function () use (&$sugerencia, $cuestionario, $telefono, $datos, $razonamiento, $ahora) {
            DiagnosticoSugerencia::query()
                ->where('lead_cuestionario_id', $cuestionario->id)
                ->where('estado', DiagnosticoSugerencia::ESTADO_LISTA)
                /* La `manual` la pidió Lucas con el botón: sigue vigente hasta que la use, la descarte o pida otra. */
                ->where('origen', '!=', DiagnosticoSugerencia::ORIGEN_MANUAL)
                ->update(['estado' => DiagnosticoSugerencia::ESTADO_REEMPLAZADA, 'updated_at' => $ahora]);

            $sugerencia = DiagnosticoSugerencia::query()->create([
                'lead_cuestionario_id'  => $cuestionario->id,
                'chat_telefono'         => $telefono,
                /* El último entrante del chat: así el comando de cada minuto no vuelve a sugerir sobre el mismo mensaje y no pisa ésta. */
                'responde_a_mensaje_id' => $this->sugerencias->ultimo_entrante_del_chat($telefono),
                'origen'                => DiagnosticoSugerencia::ORIGEN_SEGUIMIENTO,
                'estado'                => DiagnosticoSugerencia::ESTADO_LISTA,
                'burbujas'              => $datos['burbujas'],
                'razonamiento'          => $razonamiento,
                'advertencias'          => $this->prompt->advertencias($datos['burbujas']),
                'modelo'                => self::MODELO,
            ]);
        });

        /* Sin push: la sugerencia de seguimiento no se avisa; Lucas la pide con el botón de la conversación (ronda 2). */
        $sugerencia = $sugerencia->fresh();

        return ['status' => 201, 'sugerencia' => $this->presentador->presentar_sugerencia($sugerencia->fresh()), 'ya_existia' => false];
    }

    /**
     * El texto de `razonamiento` de una sugerencia de seguimiento: `Seguimiento: <motivo>.` + ` Mandalo el <día> <dd/mm> a las <HH:mm>.` (si hay fecha)
     * + ` <razonamiento>` (si hay).
     *
     * @param string      $motivo       Motivo corto.
     * @param Carbon|null $enviar_desde Desde cuándo conviene mandarlo (hora de Argentina).
     * @param string|null $razonamiento Explicación libre.
     *
     * @return string
     */
    private function armar_razonamiento(string $motivo, ?Carbon $enviar_desde, ?string $razonamiento): string
    {
        $texto = 'Seguimiento: ' . rtrim($motivo, '.') . '.';

        if ($enviar_desde !== null) {
            $texto .= ' Mandalo el ' . DiagnosticoSugerenciaPrompt::DIAS[(int) $enviar_desde->dayOfWeek] . ' ' . $enviar_desde->format('d/m') . ' a las ' . $enviar_desde->format('H:i') . '.';
        }

        if ($razonamiento !== null && $razonamiento !== '') {
            $texto .= ' ' . $razonamiento;
        }

        return $texto;
    }
}
