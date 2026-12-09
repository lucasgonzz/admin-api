<?php

namespace App\Services;

use App\Models\AdminTask;
use App\Models\Lead;
use Illuminate\Support\Facades\Log;

/**
 * La tarea del embudo (lo que antes se llamaba «tarea para Juan»; misión embudo-whatsapp-precios, E2).
 *
 * Cuando un lead crea su prueba gratis, pide que se la carguen nosotros (`implementacion_pedida`) o acepta ver la
 * plataforma en la charla (`acepto_probar`), alguien del
 * equipo lo tiene que llamar. Se crea UNA `AdminTask` por lead y motivo, asignada según
 * {@see AdminTaskAssignmentResolver::for_embudo_task()} y con su aviso (push y pila de avisos) creado por
 * {@see AdminTaskNotificationService}.
 *
 * Es un aviso interno: no cambia nada de lo que ve el lead, así que corre siempre, con o sin el interruptor del
 * flujo de entrada.
 */
class LeadTareaVendedorService
{
    /** Motivo: el lead creó su prueba gratis. */
    public const MOTIVO_PRUEBA_CREADA = 'prueba_creada';

    /** Motivo: el lead pidió que se lo carguemos nosotros (implementación). */
    public const MOTIVO_IMPLEMENTACION_PEDIDA = 'implementacion_pedida';

    /** Motivo: el lead aceptó ver la plataforma en la charla antes de la demo (misión leads-charla-antes-de-la-demo). */
    public const MOTIVO_ACEPTO_PROBAR = 'acepto_probar';

    /** Motivo: el lead pidió agendar, cancelar o reagendar una demo y la política no dejó hacerlo solo (ronda 6). */
    public const MOTIVO_PEDIDO_DE_AGENDA = 'pedido_agenda';

    /** Comienzo de la línea del contenido con el pedido de agenda del lead. */
    public const MARCA_PEDIDO_DE_AGENDA = 'Pedido de agenda: ';

    /**
     * Motivo => [valor de `created_via`, cola del título].
     *
     * 🔴 `admin_tasks.created_via` es varchar(20): `embudo_implementacion_pedida` (28) no entra, por eso el
     * valor de la implementación es `embudo_impl_pedida` (18). No se agrega una migración por esto. `embudo_acepto_probar`
     * mide justo 20 y entra.
     */
    private const MOTIVOS = [
        self::MOTIVO_PRUEBA_CREADA          => ['created_via' => 'embudo_prueba_creada', 'titulo' => 'creó su prueba'],
        self::MOTIVO_IMPLEMENTACION_PEDIDA => ['created_via' => 'embudo_impl_pedida', 'titulo' => 'pidió la implementación'],
        self::MOTIVO_ACEPTO_PROBAR         => ['created_via' => 'embudo_acepto_probar', 'titulo' => 'quiere ver la demo'],
        self::MOTIVO_PEDIDO_DE_AGENDA      => ['created_via' => 'embudo_pedido_agenda', 'titulo' => 'pidió cambiar la demo'],
    ];

    /** Los `created_via` de las tareas del embudo que Juan trabaja: de estas hay UNA sola abierta por lead. */
    private const VIAS_DE_JUAN = ['embudo_prueba_creada', 'embudo_impl_pedida', 'embudo_acepto_probar', 'embudo_pedido_agenda'];

    /** Comienzo de la línea del contenido que dice cuándo quedó pactada la llamada (la deja el compromiso `llamar`). */
    public const MARCA_LLAMADA_PACTADA = 'Llamada pactada: ';

    /** Claves de la ficha que Martín le deja a Juan y largo máximo de cada valor. */
    private const CLAVES_DE_LA_FICHA = ['dolor', 'horario_pedido', 'cotizado', 'prometido'];

    /** Largo máximo de cada valor de la ficha. */
    private const LARGO_DE_LA_FICHA = 300;

    /** Valores válidos de `motivo_interes`. */
    private const MOTIVOS_DE_INTERES = ['demo', 'llamada', 'implementacion'];

    /**
     * Crea la tarea del embudo del lead para el motivo dado, una sola vez.
     *
     * Idempotente: si ya hay una tarea del lead con el mismo `created_via` (abierta o cerrada) no crea otra y
     * devuelve la existente. Un motivo distinto es otra tarea. Si falla la asignación o el aviso, la tarea queda
     * creada igual (se loguea): un aviso caído no puede tirar el alta de la prueba ni la respuesta del agente.
     *
     * @param Lead   $lead
     * @param string $motivo `prueba_creada`, `implementacion_pedida` o `acepto_probar`.
     * @param bool   $avisar false = no crea el aviso (push y pila) de la tarea: la tarea nace para quedar cerrada en el mismo pedido.
     *
     * @return AdminTask|null La tarea (nueva o existente); null si el motivo no existe o no se pudo crear.
     */
    public static function crear(Lead $lead, string $motivo, bool $avisar = true, bool $nueva_si_la_anterior_esta_cerrada = false): ?AdminTask
    {
        if (! isset(self::MOTIVOS[$motivo])) {
            Log::channel('daily')->warning('LeadTareaVendedor: motivo desconocido.', ['lead_id' => $lead->id, 'motivo' => $motivo]);

            return null;
        }

        $created_via = self::MOTIVOS[$motivo]['created_via'];

        $existente = AdminTask::query()->where('lead_id', (int) $lead->id)->where('created_via', $created_via)->first();
        /* Ronda 6: la idempotencia vale sólo contra una tarea ABIERTA cuando quien llama lo pide (un pedido nuevo no puede perderse). */
        if ($existente !== null && ! ($nueva_si_la_anterior_esta_cerrada && (bool) $existente->is_done)) {
            return $existente;
        }

        /* Una sola tarea de Juan abierta por lead (caso Alina: pasó por dos estados y quedaron dos). Si ya hay una abierta de otro
           motivo, se la actualiza (título y contenido) en vez de crear otra. */
        $abierta = self::tarea_abierta_de_juan($lead);
        if ($abierta !== null) {
            self::reescribir($abierta, $lead, $motivo);

            return $abierta;
        }

        try {
            $task = AdminTask::create([
                /* Creador cero: la tarea la crea el sistema, no una persona. AdminTaskNotificationService nunca le
                   avisa al creador: poner acá a un admin real dejaría sin aviso justo a quien tiene que enterarse
                   (mismo criterio que support:check-clients-without-phone). */
                'created_by_admin_id' => 0,
                'assigned_admin_id'   => null,
                'lead_id'             => (int) $lead->id,
                'title'               => self::titulo($lead, self::cola_del_titulo($lead, $motivo)),
                'content'             => self::contenido($lead),
                'todos'               => null,
                'is_done'             => false,
                'sort_order'          => 0,
                'created_via'         => $created_via,
            ]);
        } catch (\Throwable $e) {
            Log::channel('daily')->error('LeadTareaVendedor: no se pudo crear la tarea del embudo.', [
                'lead_id' => $lead->id,
                'motivo'  => $motivo,
                'error'   => $e->getMessage(),
            ]);

            return null;
        }

        /* La asignación y el aviso van en su propio try: la tarea YA está creada, reportar «no se pudo crear» sería
           mentira y el aviso no se reintentaría nunca. */
        try {
            $ids = AdminTaskAssignmentResolver::for_embudo_task();
            if (! empty($ids)) {
                $task->assigned_admins()->sync($ids);
                /* Columna legacy sincronizada con el primer asignado, como el resto de los orígenes de tareas. */
                $task->assigned_admin_id = $ids[0];
                $task->save();
            }

            if ($avisar) {
                AdminTaskNotificationService::create_for_task($task);
            }
        } catch (\Throwable $e) {
            Log::channel('daily')->error('LeadTareaVendedor: la tarea quedó creada pero la asignación o el aviso fallaron.', [
                'task_id' => $task->id,
                'error'   => $e->getMessage(),
            ]);
        }

        return $task;
    }

    /**
     * Título: «Llamar a <nombre> (<empresa>): <motivo>». Sin la empresa, sin los paréntesis.
     *
     * @param Lead   $lead
     * @param string $cola Cola del título («creó su prueba», «pidió la implementación»).
     *
     * @return string
     */
    private static function titulo(Lead $lead, string $cola): string
    {
        $nombre  = trim((string) $lead->contact_name);
        $empresa = trim((string) $lead->company_name);

        if ($nombre === '') {
            $nombre = $empresa !== '' ? $empresa : (trim((string) $lead->phone) !== '' ? trim((string) $lead->phone) : 'Lead #' . $lead->id);
            $empresa = '';
        }

        return 'Llamar a ' . $nombre . ($empresa !== '' ? ' (' . $empresa . ')' : '') . ': ' . $cola;
    }

    /**
     * Contenido: teléfono, rubro, empleados, la ficha de Martín (horario pedido, dolor, cotizado, prometido; sólo las líneas con dato) y
     * el link a la conversación del lead en el admin.
     *
     * @param Lead $lead
     *
     * @return string
     */
    private static function contenido(Lead $lead): string
    {
        $base = rtrim((string) config('app.frontend_url', env('FRONTEND_URL', 'https://admin.comerciocity.com')), '/');

        $lineas   = [];
        $lineas[] = 'Teléfono: ' . (trim((string) $lead->phone) !== '' ? trim((string) $lead->phone) : 'sin cargar');
        $rubro    = trim((string) $lead->business_type);
        if ($rubro !== '') {
            $lineas[] = 'Rubro: ' . $rubro;
        }
        if ($lead->cantidad_empleados !== null) {
            $lineas[] = 'Empleados: ' . (int) $lead->cantidad_empleados;
        }

        /* La ficha que dejó Martín: sólo las líneas con dato. */
        $ficha     = is_array($lead->ficha_vendedor) ? $lead->ficha_vendedor : [];
        $etiquetas = ['horario_pedido' => 'Horario pedido', 'dolor' => 'Dolor', 'cotizado' => 'Cotizado por Martín', 'prometido' => 'Prometido por Martín'];
        foreach ($etiquetas as $clave => $etiqueta) {
            if (isset($ficha[$clave]) && trim((string) $ficha[$clave]) !== '') {
                $lineas[] = $etiqueta . ': ' . trim((string) $ficha[$clave]);
            }
        }

        $lineas[] = 'Conversación: ' . $base . '/leads/' . (int) $lead->id . '/conversacion';

        return implode("\n", $lineas);
    }

    /**
     * La cola del título según el motivo y lo que el lead pidió: «quiere ver la demo» o «pidió que lo llamen» (acepto_probar según
     * `motivo_interes`), «pidió la implementación», «creó su prueba».
     *
     * @param Lead   $lead
     * @param string $motivo Motivo de la tarea.
     *
     * @return string
     */
    private static function cola_del_titulo(Lead $lead, string $motivo): string
    {
        if ($motivo === self::MOTIVO_ACEPTO_PROBAR) {
            $ficha = is_array($lead->ficha_vendedor) ? $lead->ficha_vendedor : [];

            return isset($ficha['motivo_interes']) && $ficha['motivo_interes'] === 'llamada' ? 'pidió que lo llamen' : 'quiere ver la demo';
        }

        return self::MOTIVOS[$motivo]['titulo'];
    }

    /**
     * ¿El lead tiene una tarea de Juan abierta (de las vías del embudo)? Es lo que respalda decirle «Juan se comunica con vos».
     *
     * @param Lead $lead
     *
     * @return bool
     */
    public static function tiene_tarea_abierta_de_juan(Lead $lead): bool
    {
        return self::tarea_abierta_de_juan($lead) !== null;
    }

    /**
     * La tarea de Juan ABIERTA del lead (de las tres vías del embudo), o null.
     *
     * @param Lead $lead
     *
     * @return AdminTask|null
     */
    public static function tarea_abierta_de_juan(Lead $lead): ?AdminTask
    {
        return AdminTask::query()
            ->where('lead_id', (int) $lead->id)
            ->whereIn('created_via', self::VIAS_DE_JUAN)
            ->where('is_done', false)
            ->orderBy('id')
            ->first();
    }

    /**
     * Reescribe título y contenido de una tarea abierta con el motivo y la ficha actuales del lead.
     *
     * @param AdminTask $tarea
     * @param Lead      $lead
     * @param string    $motivo Motivo con el que se redacta el título.
     *
     * @return void
     */
    private static function reescribir(AdminTask $tarea, Lead $lead, string $motivo): void
    {
        /* Ronda 5: si el compromiso `llamar` ya dejó pactada la llamada en esta tarea, ni el título ni esa línea se pisan. */
        $contenido_anterior = (string) $tarea->content;
        $pactada            = self::linea_de_la_llamada_pactada($contenido_anterior);
        if ($pactada === '') {
            $tarea->title = self::titulo($lead, self::cola_del_titulo($lead, $motivo));
        }
        $tarea->content = self::contenido($lead) . ($pactada !== '' ? "\n\n" . $pactada : '');
        /* Y los pedidos de agenda que el lead dejó en la tarea tampoco se pierden. */
        foreach (preg_split('/\R/u', $contenido_anterior) as $linea) {
            if (strpos($linea, self::MARCA_PEDIDO_DE_AGENDA) === 0) {
                $tarea->content .= "\n\n" . trim($linea);
            }
        }
        $tarea->save();
    }

    /**
     * Deja el pedido de agenda del lead donde Juan lo va a ver (ronda 6): en la `lead_alert` abierta si el lead está escalado, en la tarea
     * de Juan abierta si la tiene y, si no, en una tarea nueva del embudo. Una sola vez por pedido.
     *
     * @param Lead   $lead
     * @param string $que        Qué pidió, en palabras («cancelar o reagendar la demo»).
     * @param string $del_lead   Lo que escribió el lead.
     *
     * @return void
     */
    public static function dejar_el_pedido_de_agenda(Lead $lead, string $que, string $del_lead): void
    {
        $linea = self::MARCA_PEDIDO_DE_AGENDA . 'pidió ' . $que . '. Dijo: «' . mb_substr(preg_replace('/\s+/u', ' ', trim($del_lead)), 0, 300) . '»';

        $agregar = function (AdminTask $tarea) use ($linea): void {
            if (strpos((string) $tarea->content, $linea) === false) {
                $tarea->content = rtrim((string) $tarea->content) . "\n\n" . $linea;
                $tarea->save();
            }
        };

        if ((bool) $lead->requiere_intervencion_humana) {
            $alerta = AdminTask::query()->where('lead_id', (int) $lead->id)->where('created_via', 'lead_alert')->where('is_done', false)->orderBy('id')->first();
            if ($alerta !== null) {
                $agregar($alerta);

                return;
            }
        }

        $abierta = self::tarea_abierta_de_juan($lead);
        if ($abierta !== null) {
            $agregar($abierta);

            return;
        }

        $nueva = self::crear($lead, self::MOTIVO_PEDIDO_DE_AGENDA, true, true);
        if ($nueva !== null) {
            $agregar($nueva);
        }
    }

    /**
     * La línea «Llamada pactada: …» de un contenido, o '' si no la tiene.
     *
     * @param string $contenido Contenido de la tarea.
     *
     * @return string
     */
    private static function linea_de_la_llamada_pactada(string $contenido): string
    {
        foreach (preg_split('/\R/u', $contenido) as $linea) {
            if (strpos($linea, self::MARCA_LLAMADA_PACTADA) === 0) {
                return trim($linea);
            }
        }

        return '';
    }

    /**
     * Deja en la tarea de Juan abierta la llamada pactada con el lead (ronda 5: una sola tarea por llamada). Cambia el título por el
     * de la llamada (con el día y la hora) y agrega o reemplaza la línea «Llamada pactada: …» del contenido.
     *
     * @param AdminTask $tarea   Tarea de Juan abierta del lead.
     * @param string    $titulo  Título con el día y la hora de la llamada.
     * @param string    $detalle Qué se pactó, en una línea.
     *
     * @return void
     */
    public static function fijar_la_llamada_pactada(AdminTask $tarea, string $titulo, string $detalle): void
    {
        $sin_la_vieja = [];
        foreach (preg_split('/\R/u', (string) $tarea->content) as $linea) {
            if (strpos($linea, self::MARCA_LLAMADA_PACTADA) !== 0) {
                $sin_la_vieja[] = $linea;
            }
        }

        $tarea->title   = mb_substr($titulo, 0, 250);
        $tarea->content = rtrim(implode("\n", $sin_la_vieja)) . "\n\n" . self::MARCA_LLAMADA_PACTADA . preg_replace('/\s+/u', ' ', trim($detalle));
        $tarea->save();
    }

    /**
     * Mezcla en la ficha del lead lo que el agente devolvió (`ficha_para_juan` y `motivo_interes`): sólo valores no vacíos, de hasta
     * {@see LARGO_DE_LA_FICHA} caracteres. Si hay una tarea abierta de Juan, la refresca. Escribe en memoria: lo persiste el save() del llamador.
     *
     * @param Lead                 $lead
     * @param array<string, mixed> $parsed Paquete del agente.
     *
     * @return void
     */
    public static function guardar_ficha(Lead $lead, array $parsed): void
    {
        $nueva = [];

        $recibida = isset($parsed['ficha_para_juan']) && is_array($parsed['ficha_para_juan']) ? $parsed['ficha_para_juan'] : [];
        foreach (self::CLAVES_DE_LA_FICHA as $clave) {
            if (isset($recibida[$clave]) && is_scalar($recibida[$clave]) && trim((string) $recibida[$clave]) !== '') {
                $nueva[$clave] = mb_substr(trim((string) $recibida[$clave]), 0, self::LARGO_DE_LA_FICHA, 'UTF-8');
            }
        }

        if (isset($parsed['motivo_interes']) && is_string($parsed['motivo_interes']) && in_array(trim($parsed['motivo_interes']), self::MOTIVOS_DE_INTERES, true)) {
            $nueva['motivo_interes'] = trim($parsed['motivo_interes']);
        }

        if (empty($nueva)) {
            return;
        }

        $actual = is_array($lead->ficha_vendedor) ? $lead->ficha_vendedor : [];
        if (array_merge($actual, $nueva) === $actual) {
            return;
        }

        $lead->ficha_vendedor = array_merge($actual, $nueva);

        /* La tarea abierta lleva la ficha nueva (el título sigue al estado actual del lead). */
        $abierta = self::tarea_abierta_de_juan($lead);
        if ($abierta !== null) {
            $motivo = (string) $lead->status === 'implementacion_pedida' ? self::MOTIVO_IMPLEMENTACION_PEDIDA : self::MOTIVO_ACEPTO_PROBAR;
            if ($abierta->created_via === 'embudo_prueba_creada') {
                $motivo = self::MOTIVO_PRUEBA_CREADA;
            }
            self::reescribir($abierta, $lead, $motivo);
        }
    }

    /**
     * Cierra las tareas de Juan abiertas de un lead que dejó de ser un prospecto (pasó a `en_pausa` o `cerrado_perdido`), con la nota de por
     * qué. No toca las del compromiso (algo acordado con el lead) ni las alertas de intervención.
     *
     * @param Lead $lead Lead ya en su estado nuevo.
     *
     * @return int Cantidad de tareas cerradas.
     */
    public static function cerrar_las_abiertas_por_estado(Lead $lead): int
    {
        $cerradas = 0;

        $tareas = AdminTask::query()
            ->where('lead_id', (int) $lead->id)
            ->whereIn('created_via', self::VIAS_DE_JUAN)
            ->where('is_done', false)
            ->get();

        foreach ($tareas as $tarea) {
            $tarea->content = trim((string) $tarea->content) . "\n\nCerrada sola: el lead pasó a " . (string) $lead->status . '.';
            $tarea->is_done = true;
            /* La fecha de cierre: la llamada la usa para saber qué se cerró solo en SU registro. */
            $tarea->done_at = \App\Helpers\AppTime::now();
            $tarea->save();
            $cerradas++;
        }

        return $cerradas;
    }
}
