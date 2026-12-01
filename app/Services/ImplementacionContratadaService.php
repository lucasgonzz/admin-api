<?php

namespace App\Services;

use App\Helpers\AppTime;
use App\Models\Admin;
use App\Models\AdminTask;
use App\Models\Client;
use App\Models\Implementation;
use App\Models\ImplementationStage;
use App\Models\Lead;
use App\Models\SupportTicket;
use App\Services\ImplementationPlan\FlujoDesdeLaPruebaService;
use App\Services\Pipelines\PipelineRuleException;
use App\Services\Pipelines\TableroDeJuanService;
use App\Services\Prueba\PruebaCicloService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * La implementación contratada del cliente, la pausa de su prueba y las tareas que de ahí salen (misión embudo-juan-pipeline, E2).
 *
 * Es el servicio ÚNICO de la regla «Soporte importa sólo si el negocio contrató la implementación»: lo usan la ficha del cliente
 * (`PUT client/{id}/implementacion-contratada`), la llamada de Juan (`pago_la_mitad` con paquetes), la compuerta de importación
 * de Soporte, la entrega de la implementación y el contexto del agente.
 *
 * Valores de `clients.implementacion_contratada`: `no` (sin implementación), `mitad`, `completa` y `incluida` (los contratos
 * anteriores, que conservan «importación cuando lo necesite»: es el default de la columna).
 *
 * La pausa es «vencimiento al horizonte + marca `prueba_pausada_at`»: con eso `pruebas:vencer`, el asistente, el chat y el ERP
 * (C3) la tratan como vigente sin tocar sus consultas.
 */
class ImplementacionContratadaService
{
    /** Los estados posibles. */
    const ESTADOS = ['no', 'mitad', 'completa', 'incluida'];

    /** Los paquetes que se pueden implementar (Agentes Lite no tiene implementación). */
    const PAQUETES = ['gestion', 'tienda', 'agentes'];

    /** Hasta dónde se lleva el vencimiento de una prueba pausada. */
    const HORIZONTE_DE_PAUSA_DIAS = 365;

    /** Los días de prueba que corren desde la entrega. */
    const DIAS_DESDE_LA_ENTREGA = 7;

    /** Los días desde la entrega en que Juan vuelve a llamar. */
    const DIAS_HASTA_LA_LLAMADA_DE_CIERRE = 5;

    /** @var TableroDeJuanService */
    private $tablero;

    /** @var PruebaCicloService */
    private $ciclo;

    /** @var array<string, mixed>|null El resultado de C3 (aviso al ERP) de la última pausa o reanudación de esta instancia. */
    private $ultimo_c3 = null;

    /**
     * @param TableroDeJuanService $tablero El tablero de Juan (tarjeta y lead).
     * @param PruebaCicloService   $ciclo   El ciclo de la prueba (vencimiento y C3).
     */
    public function __construct(TableroDeJuanService $tablero, PruebaCicloService $ciclo)
    {
        $this->tablero = $tablero;
        $this->ciclo   = $ciclo;
    }

    // ------------------------------------------------------------------------------------------
    // Consultas
    // ------------------------------------------------------------------------------------------

    /**
     * ¿Soporte importa para este cliente? `mitad`, `completa` o `incluida`.
     *
     * @param Client|null $client
     *
     * @return bool
     */
    public function importa_soporte($client): bool
    {
        return $client !== null && in_array((string) $client->implementacion_contratada, ['mitad', 'completa', 'incluida'], true);
    }

    /**
     * ¿Los artículos de la implementación los importa Lucas (no el sistema)? `mitad` o `completa`, y sólo hasta que se marca «Artículos
     * importados OK»: después Soporte importa como a cualquier cliente con importación incluida.
     *
     * @param Client|null $client
     *
     * @return bool
     */
    public function articulos_los_importa_lucas($client): bool
    {
        return $client !== null
            && in_array((string) $client->implementacion_contratada, ['mitad', 'completa'], true)
            && $client->implementacion_articulos_ok_at === null;
    }

    /**
     * ¿La prueba todavía tiene su Excel de artículos gratis? (misión simulacion-embudo-perfiles, U8b: Martín lo promete a toda prueba,
     * también sin implementación contratada). Sólo cuenta para `no` (con `mitad`/`completa` los artículos ya los importa Lucas) y
     * mientras la prueba no gastó el suyo (`prueba_excel_gratis_at` nulo).
     *
     * @param Client|null $client
     *
     * @return bool
     */
    public function excel_gratis_disponible($client): bool
    {
        return $client !== null
            && (string) $client->implementacion_contratada === 'no'
            && $client->prueba_excel_gratis_at === null;
    }

    /**
     * ¿El cliente está EN PRUEBA y todavía tiene su Excel gratis? Es {@see excel_gratis_disponible()} más la condición de estar en
     * prueba: lo que Soporte necesita saber para ofrecerlo (un cliente activo con `no` no tiene prueba que ofrecer).
     *
     * @param Client|null $client
     *
     * @return bool
     */
    public function excel_gratis_en_la_prueba($client): bool
    {
        return $client !== null && \App\Services\Prueba\PruebaCicloService::esta_en_prueba($client) && $this->excel_gratis_disponible($client);
    }

    /**
     * ¿Este mismo adjunto ya fue recibido como el Excel gratis de la prueba? Sirve para que reenviar el MISMO archivo (un reintento) no
     * se confunda con un segundo Excel: la tarea de Lucas ya existe y se devuelve.
     *
     * @param Client|null $client
     * @param int         $attachment_id Id del adjunto del ticket.
     *
     * @return bool
     */
    public function excel_gratis_ya_recibido_el_adjunto($client, int $attachment_id): bool
    {
        if ($client === null || $client->prueba_excel_gratis_at === null) {
            return false;
        }

        $marca = '[cliente:' . (int) $client->id . '] [adjunto:#' . $attachment_id . ' ';

        return AdminTask::query()->where('created_via', 'impl_articulos')->where('content', 'like', '%' . $this->escapar_like($marca) . '%')->exists();
    }

    /**
     * Deja asentado que la prueba gastó su Excel gratis (una sola vez: la fecha original no se pisa).
     *
     * @param Client $client
     *
     * @return void
     */
    public function marcar_excel_gratis_usado(Client $client): void
    {
        if ($client->prueba_excel_gratis_at === null) {
            $client->prueba_excel_gratis_at = AppTime::now();
            $client->save();
        }
    }

    /**
     * ¿La prueba está pausada? (`prueba_pausada_at` y sin reanudar).
     *
     * @param Client|null $client
     *
     * @return bool
     */
    public function esta_pausada($client): bool
    {
        return $client !== null && $client->prueba_pausada_at !== null && $client->prueba_reanudada_at === null;
    }

    /**
     * El bloque `implementacion_contratada` del contexto de Soporte.
     *
     * @param Client|null $client
     *
     * @return array<string, mixed>|null
     */
    public function bloque_para_soporte($client)
    {
        if ($client === null) {
            return null;
        }

        return [
            'estado'                      => (string) $client->implementacion_contratada,
            'paquetes'                    => array_values((array) $client->implementacion_paquetes),
            'importa_soporte'             => $this->importa_soporte($client),
            /* Clave NUEVA y opcional (contrato con soporte.py): el cliente está en prueba, sin implementación y todavía no gastó su Excel
               gratis. No toca `importa_soporte`, que sigue igual por compatibilidad. */
            'excel_gratis_disponible'     => $this->excel_gratis_en_la_prueba($client),
            'articulos_los_importa_lucas' => $this->articulos_los_importa_lucas($client),
            'mitad_pagada_at'             => $this->fecha($client->implementacion_mitad_pagada_at),
            'articulos_recibidos_at'      => $this->fecha($client->implementacion_articulos_recibidos_at),
            'articulos_importados_at'     => $this->fecha($client->implementacion_articulos_ok_at),
            'prueba_pausada'              => $this->esta_pausada($client),
            'prueba_reanudada_at'         => $this->fecha($client->prueba_reanudada_at),
        ];
    }

    // ------------------------------------------------------------------------------------------
    // Fijar el estado
    // ------------------------------------------------------------------------------------------

    /**
     * Fija la implementación contratada del cliente. Si pasa de `no` o `incluida` a `mitad` o `completa`: registra la fecha del
     * pago, pausa la prueba, inicia la implementación, mueve al lead y a su tarjeta a «En implementación» y le crea a Lucas la
     * tarea de verificar el cobro y registrar la venta.
     *
     * @param Client        $client
     * @param string        $estado   Uno de {@see self::ESTADOS}.
     * @param array<mixed>  $paquetes Subconjunto de {@see self::PAQUETES} (obligatorio con `mitad` y `completa`).
     * @param Admin|null    $autor    Quien registra el pago (para sugerir el vendedor de la venta).
     *
     * @return Client El cliente actualizado.
     *
     * @throws PipelineRuleException 422 con `errors.estado` o `errors.paquetes`.
     */
    public function fijar(Client $client, string $estado, array $paquetes, $autor = null): Client
    {
        $paquetes = $this->validar($estado, $paquetes);

        $anterior = (string) $client->implementacion_contratada;
        $paga     = in_array($estado, ['mitad', 'completa'], true);
        $estrena  = $paga && in_array($anterior, ['no', 'incluida'], true);

        $client->implementacion_contratada = $estado;
        $this->ultimo_c3 = null;
        $client->implementacion_paquetes   = $paquetes === [] ? null : $paquetes;
        if ($estrena && $client->implementacion_mitad_pagada_at === null) {
            $client->implementacion_mitad_pagada_at = AppTime::now();
        }
        $client->save();

        /* Volver a `no` o `incluida` con la prueba pausada la reanuda: no puede quedar pausada sin implementación. */
        if (! $paga && $this->esta_pausada($client)) {
            return $this->reanudar_prueba($client);
        }

        if (! $estrena) {
            return $client->fresh();
        }

        /* Sólo un cliente EN PRUEBA se pausa y mueve su lead y su tarjeta: un cliente activo (que compra la implementación) deja el
           dato, la implementación y las tareas, y nada más. */
        $en_prueba = in_array((string) $client->estado, PruebaCicloService::ESTADOS_EN_PRUEBA, true);

        if ($en_prueba && ! $this->esta_pausada($client)) {
            $this->pausar_prueba($client);
        }

        /* Flujo nuevo desde la prueba (1/12/2026): un cliente `no` con marcador que contrata recalcula sus etapas omitidas (las 3, 4 y 6
           vuelven a correr). Sin marcador esto no hace nada y `fijar()` es el de siempre. */
        $existente = Implementation::query()->where('client_id', $client->id)->orderByDesc('id')->first();
        if ($existente !== null) {
            app(FlujoDesdeLaPruebaService::class)->recalcular_al_pagar($existente, $client);
        }

        $this->iniciar_la_implementacion($client);
        if ($en_prueba) {
            $this->mover_el_lead_a_implementacion($client);
        }
        $this->crear_la_tarea_del_cobro($client, $paquetes, $autor);

        return $client->fresh();
    }

    /**
     * Pausa la prueba: marca `prueba_pausada_at`, lleva el vencimiento al horizonte (un año) y le avisa al ERP (C3).
     *
     * @param Client $client
     *
     * @return void
     */
    public function pausar_prueba(Client $client)
    {
        $client->prueba_pausada_at   = AppTime::now();
        $client->prueba_reanudada_at = null;
        $client->save();

        $this->avisar_si_fallo_c3(
            $client,
            $this->ciclo->fijar_vencimiento($client, AppTime::now()->addDays(self::HORIZONTE_DE_PAUSA_DIAS)),
            'pausó'
        );
    }

    /**
     * El resultado de C3 (el aviso de vencimiento al sistema del cliente) de la última pausa o reanudación hecha con este servicio,
     * para que la respuesta de la ficha lo informe.
     *
     * @return array<string, mixed>|null
     */
    public function ultimo_c3()
    {
        return $this->ultimo_c3;
    }

    /**
     * Guarda el resultado de C3 y, si NO salió bien, deja una tarea para Lucas: el sistema del cliente conserva su vencimiento
     * anterior y, si no se corrige, vence en plena implementación (o sigue pausado de más).
     *
     * @param Client               $client
     * @param array<string, mixed> $c3     Lo que devolvió `PruebaCicloService::fijar_vencimiento()`.
     * @param string               $accion `pausó` o `reanudó`.
     *
     * @return void
     */
    private function avisar_si_fallo_c3(Client $client, array $c3, string $accion)
    {
        $this->ultimo_c3 = $c3;

        if (isset($c3['estado']) && $c3['estado'] === 'ok') {
            return;
        }

        $nombre = $this->nombre_del_cliente($client);
        $this->crear_tarea(
            'impl_c3',
            'Avisarle al sistema de ' . $nombre . ' el nuevo vencimiento de la prueba (falló el aviso)',
            'Se ' . $accion . ' la prueba de ' . $nombre . ' pero el aviso al sistema del cliente no salió bien (' . (isset($c3['estado']) ? $c3['estado'] : 'sin estado')
                . (isset($c3['mensaje']) && $c3['mensaje'] !== '' ? ': ' . $c3['mensaje'] : '') . '). Reintentalo cambiando los días desde la ficha del cliente '
                . 'o corrigiendo el vencimiento en su sistema.' . "\n" . '[cliente:' . (int) $client->id . ']',
            null
        );
    }

    /**
     * Reanuda la prueba pausada: siete días desde la entrega, el lead vuelve a `prueba_activa` y su tarjeta a «Para cerrar» con la
     * llamada de cierre a los 5 días.
     *
     * @param Client      $client
     * @param Carbon|null $desde   Desde cuándo corren los días (por defecto, ahora).
     *
     * @return Client
     *
     * @throws PipelineRuleException 409 si la prueba no está pausada.
     */
    public function reanudar_prueba(Client $client, $desde = null): Client
    {
        if (! $this->esta_pausada($client)) {
            throw new PipelineRuleException('La prueba no está pausada.', [], 409);
        }

        $desde = $desde !== null ? $desde->copy() : AppTime::now();

        $this->avisar_si_fallo_c3(
            $client,
            $this->ciclo->fijar_vencimiento($client, $desde->copy()->addDays(self::DIAS_DESDE_LA_ENTREGA), self::DIAS_DESDE_LA_ENTREGA),
            'reanudó'
        );

        $client->prueba_reanudada_at = AppTime::now();
        $client->save();

        $lead = app(PruebaDelClienteService::class)->lead_del_cliente($client);
        if ($lead !== null) {
            if ((string) $lead->status === 'en_implementacion') {
                $lead->status = 'prueba_activa';
                $lead->save();
            }

            $this->tablero->mover_a($lead, TableroDeJuanService::ETAPA_PARA_CERRAR, [
                'next_action_at'   => $desde->copy()->addDays(self::DIAS_HASTA_LA_LLAMADA_DE_CIERRE)->setTime(10, 0, 0)->format('Y-m-d H:i'),
                'next_action_note' => 'Entregada: corre la semana con sus datos',
            ]);
        }

        return $client->fresh();
    }

    /**
     * La tarea para Lucas «Dar de alta e implementar a <empresa> (pagó la mitad, sin prueba)»: Juan registró el pago de un lead que
     * todavía no creó su prueba, así que no hay cliente al que marcarle el dato. Una sola por lead.
     *
     * @param Lead $lead
     *
     * @return AdminTask
     */
    public function crear_la_tarea_de_alta_sin_prueba(Lead $lead): AdminTask
    {
        $existente = AdminTask::query()->where('created_via', 'impl_alta')->where('lead_id', (int) $lead->id)->where('is_done', false)->first();
        if ($existente !== null) {
            return $existente;
        }

        $empresa = trim((string) $lead->company_name) !== '' ? trim((string) $lead->company_name) : trim((string) $lead->contact_name);

        return $this->crear_tarea(
            'impl_alta',
            'Dar de alta e implementar a ' . $empresa . ' (pagó la mitad, sin prueba)',
            'Juan registró que ' . $empresa . ' pagó la mitad de la implementación, pero todavía no creó su prueba. Verificá el cobro, '
                . 'dalo de alta e implementalo; el dato de la implementación se carga en la ficha del cliente cuando exista.',
            (int) $lead->id
        );
    }

    /**
     * La tarea para Lucas cuando Juan registra «pagó la mitad» sobre un lead que ya es cliente (su tarjeta está ganada): el tablero
     * no se mueve, así que la implementación se carga a mano desde la ficha del cliente. Una sola abierta por lead.
     *
     * @param Lead $lead
     *
     * @return AdminTask
     */
    public function crear_la_tarea_desde_la_ficha(Lead $lead): AdminTask
    {
        $existente = AdminTask::query()->where('created_via', 'impl_ficha')->where('lead_id', (int) $lead->id)->where('is_done', false)->first();
        if ($existente !== null) {
            return $existente;
        }

        $empresa = trim((string) $lead->company_name) !== '' ? trim((string) $lead->company_name) : trim((string) $lead->contact_name);

        return $this->crear_tarea(
            'impl_ficha',
            'Cargar la implementación de ' . $empresa . ' desde la ficha del cliente (Juan registró que pagó la mitad)',
            'Juan registró que ' . $empresa . ', que ya es cliente, pagó la mitad de una implementación. Verificá el cobro y cargala desde la ficha del cliente '
                . '(Implementación contratada): eso pausa lo que haga falta, inicia la implementación y deja la tarea de la venta.',
            (int) $lead->id
        );
    }

    // ------------------------------------------------------------------------------------------
    // Artículos
    // ------------------------------------------------------------------------------------------

    /**
     * Soporte recibió el Excel de artículos de un negocio con implementación: no se importa solo, queda una tarea para Lucas.
     * Idempotente por cliente y adjunto.
     *
     * @param Client        $client
     * @param SupportTicket $ticket
     * @param string        $adjunto Descripción del archivo (`#<id> nombre`, o el PDF o la URL de origen).
     *
     * @return AdminTask
     */
    public function marcar_articulos_recibidos(Client $client, SupportTicket $ticket, string $adjunto): AdminTask
    {
        $marca = '[cliente:' . (int) $client->id . '] [adjunto:' . $adjunto . ']';

        $existente = AdminTask::query()->where('created_via', 'impl_articulos')->where('content', 'like', '%' . $this->escapar_like($marca) . '%')->first();
        if ($existente !== null) {
            return $existente;
        }

        if ($client->implementacion_articulos_recibidos_at === null) {
            $client->implementacion_articulos_recibidos_at = AppTime::now();
            $client->save();
        }

        $nombre = $this->nombre_del_cliente($client);
        $tarea  = $this->crear_tarea(
            'impl_articulos',
            'Importar artículos de ' . $nombre,
            "Llegó el Excel de artículos de {$nombre} por Soporte (ticket #{$ticket->id}, adjunto {$adjunto}). "
                . "Importalo vos desde el admin y, cuando esté, apretá «Artículos importados OK» en la ficha del cliente.\n" . $marca,
            null
        );

        $this->agregar_nota($client, 'Soporte recibió el Excel de artículos (ticket #' . $ticket->id . ', adjunto ' . $adjunto . '): lo importa Lucas.');

        return $tarea;
    }

    /**
     * «Artículos importados OK»: cierra las tareas de importar artículos, crea la de seguir la implementación (una sola vez) y deja
     * una nota en la etapa actual. Una segunda llamada no repite nada.
     *
     * @param Client     $client
     * @param Admin|null $admin
     *
     * @return Client
     */
    public function articulos_importados_ok(Client $client, $admin = null): Client
    {
        $marca = '[cliente:' . (int) $client->id . ']';

        if ($client->implementacion_articulos_ok_at === null) {
            $client->implementacion_articulos_ok_at = AppTime::now();
            $client->save();
        }

        AdminTask::query()
            ->where('created_via', 'impl_articulos')
            ->where('is_done', false)
            ->where('content', 'like', '%' . $this->escapar_like($marca) . '%')
            ->update(['is_done' => true, 'done_at' => AppTime::now(), 'done_by_admin_id' => $admin !== null ? (int) $admin->id : null]);

        $ya_hay = AdminTask::query()->where('created_via', 'impl_seguir')->where('content', 'like', '%' . $this->escapar_like($marca) . '%')->exists();
        if (! $ya_hay) {
            $nombre = $this->nombre_del_cliente($client);
            $this->crear_tarea(
                'impl_seguir',
                'Seguir la implementación de ' . $nombre . ' con /implementar',
                'Los artículos de ' . $nombre . ' ya están importados. Seguí la implementación con /implementar: imágenes desde los PDF y webs por código, '
                    . 'Serper para las que falten, descripciones y categorías, capacitación y entrega.' . "\n" . $marca,
                null
            );
            $this->agregar_nota($client, 'Artículos importados OK: sigue la implementación.');
        }

        /* Flujo nuevo desde la prueba (1/12/2026): los datos quedaron CARGADOS; si además están VALIDADOS por el dueño, empiezan los 7 días.
           Sin marcador (todo lo existente) no hace nada. */
        app(FlujoDesdeLaPruebaService::class)->evaluar_inicio_del_plazo($client->fresh());

        return $client->fresh();
    }

    // ------------------------------------------------------------------------------------------
    // Internos
    // ------------------------------------------------------------------------------------------

    /**
     * Valida el estado y los paquetes.
     *
     * @param string       $estado
     * @param array<mixed> $paquetes
     *
     * @return array<int, string> Los paquetes limpios, sin repetidos y en el orden de {@see self::PAQUETES}.
     *
     * @throws PipelineRuleException
     */
    public function validar(string $estado, array $paquetes): array
    {
        $errores = [];

        if (! in_array($estado, self::ESTADOS, true)) {
            $errores['estado'][] = 'El estado tiene que ser no, mitad, completa o incluida.';
        }

        $limpios = [];
        foreach ($paquetes as $paquete) {
            if (! is_string($paquete) || ! in_array($paquete, self::PAQUETES, true)) {
                $errores['paquetes'][] = 'Los paquetes posibles son gestion, tienda y agentes.';
                break;
            }
            $limpios[$paquete] = true;
        }

        if (in_array($estado, ['mitad', 'completa'], true) && $limpios === [] && ! isset($errores['paquetes'])) {
            $errores['paquetes'][] = 'Elegí al menos un paquete implementado.';
        }

        if ($errores !== []) {
            throw PipelineRuleException::validacion($errores);
        }

        return array_values(array_intersect(self::PAQUETES, array_keys($limpios)));
    }

    /**
     * Inicia la implementación manual del cliente si no tiene una, con las etapas 1 y 2 salteadas (la prueba ya está instalada) y la
     * 3 en curso.
     *
     * @param Client $client
     *
     * @return void
     */
    private function iniciar_la_implementacion(Client $client)
    {
        if (Implementation::query()->where('client_id', $client->id)->exists()) {
            return;
        }

        DB::transaction(function () use ($client) {
            $implementacion = app(ImplementationStartService::class)->start($client, true);

            ImplementationStage::query()->where('implementation_id', $implementacion->id)->whereIn('stage_number', [1, 2])
                ->update(['status' => 'skipped', 'completed_at' => AppTime::now()]);
            ImplementationStage::query()->where('implementation_id', $implementacion->id)->where('stage_number', 3)
                ->update(['status' => 'in_progress', 'started_at' => AppTime::now()]);

            $implementacion->current_stage = 3;
            $implementacion->save();

            $this->agregar_nota($client, 'La prueba ya está instalada: se saltean las etapas 1 y 2.');

            /* Flujo nuevo desde la prueba (1/12/2026): si el cliente viene de la prueba y la implementación nace después del corte, se marca (y
               se omite la etapa 5 «Entrega»). Si no, la implementación sigue como siempre. */
            app(FlujoDesdeLaPruebaService::class)->marcar_al_nacer($implementacion->fresh(), $client);
        });
    }

    /**
     * El lead del cliente pasa a `en_implementacion` y su tarjeta a «En implementación».
     *
     * @param Client $client
     *
     * @return void
     */
    private function mover_el_lead_a_implementacion(Client $client)
    {
        $lead = app(PruebaDelClienteService::class)->lead_del_cliente($client);
        if ($lead === null) {
            return;
        }

        if ((string) $lead->status !== 'en_implementacion') {
            \App\Models\LeadPipelineStatus::ensure_exists('en_implementacion');
            $lead->status = 'en_implementacion';
            $lead->save();
        }

        if ($this->tablero->tarjeta_abierta($lead) === null) {
            $this->tablero->entrar_en_interesados($lead, 'pagó la mitad de la implementación');
        }

        $this->tablero->mover_a($lead, TableroDeJuanService::ETAPA_EN_IMPLEMENTACION, ['next_action_at' => null]);
    }

    /**
     * La tarea para Lucas «Verificar el cobro de la mitad…», con los datos para cargar la venta en el módulo de siempre (la venta
     * no se crea sola: hacen falta cuotas, moneda y el cobro real).
     *
     * @param Client        $client
     * @param array<string> $paquetes
     * @param Admin|null    $autor
     *
     * @return AdminTask
     */
    private function crear_la_tarea_del_cobro(Client $client, array $paquetes, $autor): AdminTask
    {
        $nombre = $this->nombre_del_cliente($client);
        $lineas = [];
        $total  = 0.0;
        foreach ($paquetes as $clave) {
            $item = PreciosVigentesSettings::implementacion($clave);
            if ($item !== null) {
                $lineas[] = $item['nombre'] . ' ' . PreciosVigentesSettings::formato_pesos((float) $item['precio']);
                $total   += (float) $item['precio'];
            }
        }

        $config = PreciosVigentesSettings::to_array()['implementaciones'];
        if (count($paquetes) === 3 && isset($config['tres_juntos']['precio'])) {
            $total = (float) $config['tres_juntos']['precio'];
        }
        $porcentaje = (float) $config['anticipo_porcentaje'];

        $contenido = 'Juan registró que ' . $nombre . ' pagó la mitad de la implementación. Verificá el cobro y registrá la venta.' . "\n"
            . 'Para cargar la venta (módulo Ventas del cliente): producto «Implementación».' . "\n"
            . 'Paquetes: ' . implode(' · ', $lineas) . '.' . "\n"
            . 'Precio total: ' . PreciosVigentesSettings::formato_pesos($total) . '. Anticipo del '
            . PreciosVigentesSettings::formato_porcentaje($porcentaje) . ' %: ' . PreciosVigentesSettings::formato_pesos(PreciosVigentesSettings::anticipo_de($total)) . '.' . "\n"
            . 'Vendedor sugerido: ' . ($autor !== null ? $autor->name : 'quien registró la llamada') . '. Si es Juan, la comisión del 15 % se liquida sola.' . "\n"
            . '[cliente:' . (int) $client->id . ']';

        return $this->crear_tarea('impl_mitad', 'Verificar el cobro de la mitad de la implementación de ' . $nombre . ' y registrar la venta', $contenido, null);
    }

    /**
     * Crea una tarea para quien resuelve `AdminTaskAssignmentResolver::for_implementacion_task()`, con su aviso.
     *
     * @param string   $created_via
     * @param string   $titulo
     * @param string   $contenido
     * @param int|null $lead_id
     *
     * @return AdminTask
     */
    private function crear_tarea(string $created_via, string $titulo, string $contenido, $lead_id): AdminTask
    {
        $tarea = AdminTask::create([
            'created_by_admin_id' => 0,
            'assigned_admin_id'   => null,
            'lead_id'             => $lead_id,
            'title'               => $titulo,
            'content'             => $contenido,
            'todos'               => null,
            'is_done'             => false,
            'sort_order'          => 0,
            'created_via'         => $created_via,
        ]);

        /* La tarea ya está creada: un error de la asignación o del aviso no la tira. */
        try {
            $ids = AdminTaskAssignmentResolver::for_implementacion_task();
            if (! empty($ids)) {
                $tarea->assigned_admins()->sync($ids);
                $tarea->assigned_admin_id = $ids[0];
                $tarea->save();
            }

            AdminTaskNotificationService::create_for_task($tarea);
        } catch (\Throwable $e) {
            Log::channel('daily')->error('ImplementacionContratadaService: la tarea quedó creada pero la asignación o el aviso fallaron.', ['task_id' => $tarea->id, 'error' => $e->getMessage()]);
        }

        return $tarea->fresh();
    }

    /**
     * Agrega una nota en `data.notas` de la etapa actual de la implementación del cliente (si tiene una).
     *
     * @param Client $client
     * @param string $texto
     *
     * @return void
     */
    private function agregar_nota(Client $client, string $texto)
    {
        $implementacion = Implementation::query()->where('client_id', $client->id)->orderByDesc('id')->first();
        if ($implementacion === null) {
            return;
        }

        $etapa = ImplementationStage::query()->where('implementation_id', $implementacion->id)->where('stage_number', (int) $implementacion->current_stage)->first();
        if ($etapa === null) {
            return;
        }

        $datos            = is_array($etapa->data) ? $etapa->data : [];
        $datos['notas']   = isset($datos['notas']) && is_array($datos['notas']) ? $datos['notas'] : [];
        $datos['notas'][] = ['texto' => $texto, 'at' => AppTime::now()->toISOString(), 'origen' => 'admin'];
        $etapa->data      = $datos;
        $etapa->save();
    }

    /**
     * El nombre para mostrar del cliente (empresa o nombre).
     *
     * @param Client $client
     *
     * @return string
     */
    private function nombre_del_cliente(Client $client): string
    {
        $nombre = trim((string) $client->company_name) !== '' ? trim((string) $client->company_name) : trim((string) $client->name);

        return $nombre !== '' ? $nombre : 'el cliente #' . $client->id;
    }

    /**
     * Una fecha para el contexto (`Y-m-d H:i:s`, hora de Argentina) o null.
     *
     * @param mixed $valor
     *
     * @return string|null
     */
    private function fecha($valor)
    {
        return $valor === null ? null : Carbon::parse($valor)->setTimezone(AppTime::now()->getTimezone())->format('Y-m-d H:i:s');
    }

    /**
     * Escapa los comodines de un LIKE.
     *
     * @param string $texto
     *
     * @return string
     */
    private function escapar_like(string $texto): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $texto);
    }
}
