<?php

namespace App\Services\Pipelines;

use App\Models\Lead;
use App\Models\Pipeline;
use App\Models\PipelineOpportunity;
use App\Models\PipelineStage;
use App\Services\AdminTaskAssignmentResolver;
use App\Services\Cuestionario\CuestionarioEmbudoPropioService;
use App\Services\LeadPruebaYReunionService;
use App\Services\LeadTareaVendedorService;
use Database\Seeders\PipelineLeadSeeder;
use Illuminate\Support\Facades\Log;

/**
 * El tablero de Juan (misión embudo-juan-pipeline, E1): las 8 columnas del pipeline «Leads» y lo que las llena SOLO.
 *
 * Columnas (claves estables de `pipeline_stages.stage_key`): `interesados`, `esperando_llamada` («Volver a llamar»),
 * `en_prueba_sola`, `implementacion_acordada`, `en_implementacion`, `en_seguimiento` («Para cerrar»), `cerrado`
 * («Cliente») y `no_avanza`.
 *
 * Entrada automática a «Interesados» (idempotente: si el lead ya tiene una tarjeta abierta en el pipeline, no se crea otra):
 *  - el lead pasa a `link_enviado` o a `implementacion_pedida` (esta además vuelve a Interesados a quien estaba esperando);
 *  - el lead pasa a `acepto_probar`: dijo que sí a ver la plataforma en la charla y Juan lo tiene que llamar
 *    (misión leads-charla-antes-de-la-demo);
 *  - el lead crea su prueba (la alta escribe el estado por query builder, así que la llama de forma explícita);
 *  - negocio grande: `cantidad_empleados >= 3` en un lead que todavía no avanzó.
 * Y cuando el lead pasa a `cerrado_ganado` su tarjeta abierta va a «Cliente».
 *
 * Todo pasa por `PipelineOpportunityService` (alta y mover), nunca por SQL directo, así quedan la actividad y el funnel.
 *
 * RONDA 2 (misión embudo-prueba-y-reunion-lucas, 3/12/2026): con el modo «prueba y reunión» prendido ({@see LeadPruebaYReunionService::activo()})
 * el pipeline es el de los leads CALIFICADOS que Lucas trabaja a mano (columnas Calificados → Demo → En prueba → Videollamada → …; ver
 * {@see ColumnasDeCalificadosService}) y cambian las entradas automáticas:
 *  - entra a «Calificados» (clave `interesados`) el lead que pasa a `calificado` ({@see entrar_en_calificados()}, también lo llama
 *    `LeadCalificadoService` con la nota de lo que contó); `link_enviado`, `acepto_probar` y el negocio grande YA NO lo meten solos;
 *  - el alta de la prueba lleva (o crea) la tarjeta en «En prueba» (clave `en_prueba_sola`);
 *  - el responsable de toda tarjeta que nace sola es Lucas (el admin de la reunión), no Juan.
 * Con el modo apagado todo queda como antes.
 *
 * 🔴 Cada entrada pública se traga sus errores y los loguea, igual que `PipelineLeadFunnelService`: `Lead::saved` corre en
 * el webhook de WhatsApp, en `LeadAiService` y en el scheduler, y un error del CRM no puede tirar nada de eso.
 */
class TableroDeJuanService
{
    /** Columna «Interesados». */
    const ETAPA_INTERESADOS = PipelineLeadSeeder::ETAPA_INTERESADOS;

    /** Columna «Volver a llamar». */
    const ETAPA_VOLVER_A_LLAMAR = PipelineLeadSeeder::ETAPA_ESPERANDO_LLAMADA;

    /** Columna «En prueba por su cuenta» (desde la ronda 2 se llama «En prueba»). */
    const ETAPA_EN_PRUEBA_SOLA = 'en_prueba_sola';

    /** Columna «Demo» (ronda 2). */
    const ETAPA_DEMO = ColumnasDeCalificadosService::ETAPA_DEMO;

    /** Columna «Videollamada» (ronda 2; es la clave `esperando_llamada` de siempre). */
    const ETAPA_VIDEOLLAMADA = PipelineLeadSeeder::ETAPA_ESPERANDO_LLAMADA;

    /** Columna «Implementación acordada». */
    const ETAPA_IMPLEMENTACION_ACORDADA = 'implementacion_acordada';

    /** Columna «En implementación». */
    const ETAPA_EN_IMPLEMENTACION = 'en_implementacion';

    /** Columna «Para cerrar». */
    const ETAPA_PARA_CERRAR = PipelineLeadSeeder::ETAPA_EN_SEGUIMIENTO;

    /** Columna «Cliente» (ganada). */
    const ETAPA_CLIENTE = PipelineLeadSeeder::ETAPA_CERRADO;

    /** Columna «No avanza» (perdida). */
    const ETAPA_NO_AVANZA = PipelineLeadSeeder::ETAPA_NO_AVANZA;

    /** Desde cuántos empleados un negocio se considera grande y entra solo al tablero. */
    const EMPLEADOS_NEGOCIO_GRANDE = 3;

    /** Estados del lead desde los que un negocio grande entra al tablero (los que todavía no avanzaron). */
    const ESTADOS_DEL_NEGOCIO_GRANDE = ['nuevo', 'contactado', 'calificado', 'acepto_probar', 'link_enviado', 'implementacion_pedida'];

    /** @var PipelineOpportunityService */
    private $oportunidades;

    /**
     * @param PipelineOpportunityService $oportunidades Alta y movimiento de tarjetas del CRM.
     */
    public function __construct(PipelineOpportunityService $oportunidades)
    {
        $this->oportunidades = $oportunidades;
    }

    /**
     * El lead cambió de estado (lo llama `Lead::saved` cuando `status` cambió).
     *
     * @param Lead $lead
     *
     * @return void
     */
    public function al_cambiar_estado(Lead $lead)
    {
        try {
            /* Modo «prueba y reunión»: el único estado que mete al lead al tablero es `calificado`. `link_enviado` y `acepto_probar` ya no
               (Martín no pasa el link y la charla con Juan no existe). */
            $con_el_modo = LeadPruebaYReunionService::activo();

            switch ((string) $lead->status) {
                case 'calificado':
                    /* Un lead del embudo propio del diagnóstico (misión diagnostico-embudo-propio, U2) no entra al tablero: su embudo es Diagnósticos. */
                    if ($con_el_modo && ! app(CuestionarioEmbudoPropioService::class)->debe_quedar_sin_tarjeta($lead)) {
                        $this->entrar_en_calificados($lead, 'Pasó a calificado.');
                    }
                    break;
                case 'link_enviado':
                    if (! $con_el_modo) {
                        $this->entrar_en_interesados($lead, 'le mandaron el link de la prueba');
                    }
                    break;
                case 'acepto_probar':
                    /* Charla antes de la demo: el lead aceptó ver la plataforma; Juan lo llama desde «Interesados». */
                    if (! $con_el_modo) {
                        $this->entrar_en_interesados($lead, 'aceptó probar la plataforma en la charla');
                    }
                    break;
                case 'implementacion_pedida':
                    $this->al_pedir_la_implementacion($lead);
                    break;
                case 'cerrado_ganado':
                    $this->mover_a($lead, self::ETAPA_CLIENTE);
                    break;
                case 'en_pausa':
                case 'cerrado_perdido':
                    /* El lead dejó de ser un prospecto: sus tareas de Juan abiertas se cierran solas (misión simulacion-embudo-perfiles, U5). */
                    LeadTareaVendedorService::cerrar_las_abiertas_por_estado($lead);
                    break;
                default:
                    break;
            }
        } catch (\Throwable $error) {
            $this->avisar('no se pudo actualizar el tablero por el estado del lead', $error, ['lead_id' => $lead->id]);
        }
    }

    /**
     * Cambió `cantidad_empleados` del lead (lo llama `Lead::saved`): un negocio grande entra solo.
     *
     * @param Lead $lead
     *
     * @return void
     */
    public function al_cambiar_empleados(Lead $lead)
    {
        try {
            /* Con el modo «prueba y reunión» la regla de entrada es el criterio de tres puntos de Martín: un negocio grande no entra solo. */
            if (LeadPruebaYReunionService::activo()) {
                return;
            }

            if ((int) $lead->cantidad_empleados < self::EMPLEADOS_NEGOCIO_GRANDE) {
                return;
            }

            if (! in_array((string) $lead->status, self::ESTADOS_DEL_NEGOCIO_GRANDE, true)) {
                return;
            }

            $this->entrar_en_interesados($lead, 'negocio con ' . (int) $lead->cantidad_empleados . ' empleados');
        } catch (\Throwable $error) {
            $this->avisar('no se pudo dar de alta el negocio grande', $error, ['lead_id' => $lead->id]);
        }
    }

    /**
     * La alta de la prueba escribe el estado del lead por query builder (no dispara `Lead::saved`): el servicio de alta
     * llama a este método de forma explícita.
     *
     * @param Lead $lead
     *
     * @return PipelineOpportunity|null
     */
    public function al_crear_la_prueba(Lead $lead)
    {
        try {
            /* Modo «prueba y reunión»: la prueba lleva la tarjeta a «En prueba» (o la crea ahí), con Lucas de responsable. */
            if (LeadPruebaYReunionService::activo()) {
                $pipeline = $this->pipeline();
                if ($pipeline !== null && $this->tarjeta_abierta($lead, $pipeline) !== null) {
                    return $this->mover_a($lead, self::ETAPA_EN_PRUEBA_SOLA, ['note' => 'Creó su prueba']);
                }

                return $this->alta_en($lead, self::ETAPA_EN_PRUEBA_SOLA, 'Creó su prueba.');
            }

            return $this->entrar_en_interesados($lead, 'creó su prueba');
        } catch (\Throwable $error) {
            $this->avisar('no se pudo dar de alta al lead que creó su prueba', $error, ['lead_id' => $lead->id]);

            return null;
        }
    }

    /**
     * Da de alta la tarjeta del lead en «Interesados» si no tiene una abierta en el pipeline.
     *
     * La nota del alta es «Entró solo: <motivo>» y el responsable es el de {@see responsable()} (Juan; con el modo «prueba y reunión», Lucas).
     *
     * @param Lead   $lead
     * @param string $motivo Por qué entró, para la nota.
     *
     * @return PipelineOpportunity|null La tarjeta (nueva o la que ya estaba abierta); null si no hay pipeline.
     */
    public function entrar_en_interesados(Lead $lead, string $motivo)
    {
        return $this->alta_en($lead, self::ETAPA_INTERESADOS, 'Entró solo: ' . $motivo);
    }

    /**
     * El lead quedó calificado (ronda 2): su tarjeta entra a «Calificados» (clave `interesados`) con la nota tal cual, sin el «Entró solo:». Si ya
     * tiene una tarjeta abierta en CUALQUIER columna no se la mueve (Lucas la está trabajando): se le suma la nota y pasa a Lucas de responsable.
     *
     * @param Lead   $lead
     * @param string $nota Qué contó el lead (empleados, problema, plazo) o el motivo del pase.
     *
     * @return PipelineOpportunity|null La tarjeta; null si no hay pipeline o columna.
     */
    public function entrar_en_calificados(Lead $lead, string $nota)
    {
        $pipeline = $this->pipeline();
        if ($pipeline === null) {
            return null;
        }

        $abierta = $this->tarjeta_abierta($lead, $pipeline);
        if ($abierta !== null) {
            $this->oportunidades->agregar_nota($abierta, $nota, null, null, null);

            /* Al calificar, la tarjeta que ya existía pasa a Lucas (era de Juan); la columna no se mueve. */
            $responsable = $this->responsable();
            if ($responsable !== null && (int) $abierta->owner_admin_id !== $responsable) {
                $this->oportunidades->actualizar($abierta, ['owner_admin_id' => $responsable], null);
            }

            return $abierta->fresh();
        }

        return $this->alta_en($lead, self::ETAPA_INTERESADOS, $nota);
    }

    /**
     * Da de alta la tarjeta del lead en una columna si no tiene una abierta en el pipeline (idempotente).
     *
     * @param Lead   $lead
     * @param string $clave `stage_key` de la columna inicial.
     * @param string $nota  Nota de la actividad `created`.
     *
     * @return PipelineOpportunity|null La tarjeta (nueva o la que ya estaba abierta); null si no hay pipeline o columna.
     */
    private function alta_en(Lead $lead, string $clave, string $nota)
    {
        $pipeline = $this->pipeline();
        if ($pipeline === null) {
            return null;
        }

        $abierta = $this->tarjeta_abierta($lead, $pipeline);
        if ($abierta !== null) {
            return $abierta;
        }

        $etapa = $this->etapa($pipeline, $clave);
        if ($etapa === null) {
            return null;
        }

        $this->oportunidades->alta_masiva(
            $pipeline,
            [['type' => PipelineOpportunity::SUBJECT_LEAD, 'id' => (int) $lead->id]],
            (int) $etapa->id,
            $this->responsable(),
            $nota,
            null
        );

        return $this->tarjeta_abierta($lead, $pipeline);
    }

    /**
     * El responsable de las tarjetas que nacen solas: con el modo «prueba y reunión» Lucas (el admin de la reunión, `lead_reunion_admin_id`);
     * apagado, el primer admin de la tarea del embudo (Juan).
     *
     * @return int|null Id del admin; null si no hay ninguno.
     */
    public function responsable()
    {
        $ids = LeadPruebaYReunionService::activo()
            ? AdminTaskAssignmentResolver::for_reunion_task()
            : AdminTaskAssignmentResolver::for_embudo_task();

        return $ids !== [] ? (int) $ids[0] : null;
    }

    /**
     * Mueve la tarjeta abierta del lead a otra columna (por `PipelineOpportunityService::mover`).
     *
     * @param Lead                 $lead
     * @param string               $clave    `stage_key` destino.
     * @param array<string, mixed> $extra    Datos del movimiento (`note`, `next_action_at`, `next_action_note`, `lost_reason`…).
     * @param int|null             $admin_id Quién mueve (null = el sistema).
     *
     * @return PipelineOpportunity|null La tarjeta ya movida; null si no hay tarjeta abierta, o pipeline, o ya estaba ahí.
     */
    public function mover_a(Lead $lead, string $clave, array $extra = [], $admin_id = null)
    {
        $pipeline = $this->pipeline();
        if ($pipeline === null) {
            return null;
        }

        $tarjeta = $this->tarjeta_abierta($lead, $pipeline);
        $etapa   = $this->etapa($pipeline, $clave);
        if ($tarjeta === null || $etapa === null || (int) $tarjeta->stage_id === (int) $etapa->id) {
            return $tarjeta;
        }

        $resultado = $this->oportunidades->mover($tarjeta, array_merge(['stage_id' => (int) $etapa->id], $extra), $admin_id);

        return $resultado[0];
    }

    /**
     * El pipeline «Leads».
     *
     * @return Pipeline|null
     */
    public function pipeline()
    {
        return Pipeline::query()->where('slug', PipelineLeadSeeder::SLUG)->first();
    }

    /**
     * La etapa del pipeline por su clave estable.
     *
     * @param Pipeline $pipeline
     * @param string   $clave
     *
     * @return PipelineStage|null
     */
    public function etapa(Pipeline $pipeline, string $clave)
    {
        return PipelineStage::query()->where('pipeline_id', $pipeline->id)->where('stage_key', $clave)->first();
    }

    /**
     * La tarjeta abierta del lead en el pipeline (la más vieja si hubiera más de una).
     *
     * @param Lead          $lead
     * @param Pipeline|null $pipeline Null = el pipeline de leads.
     *
     * @return PipelineOpportunity|null
     */
    public function tarjeta_abierta(Lead $lead, Pipeline $pipeline = null)
    {
        $pipeline = $pipeline !== null ? $pipeline : $this->pipeline();
        if ($pipeline === null) {
            return null;
        }

        return PipelineOpportunity::query()
            ->where('pipeline_id', $pipeline->id)
            ->where('lead_id', (int) $lead->id)
            ->whereNull('closed_at')
            ->orderBy('id')
            ->first();
    }

    /**
     * El lead pidió la implementación: entra a Interesados y, si estaba esperando (en prueba por su cuenta o para volver a
     * llamar), vuelve a Interesados con la nota «Pidió la implementación» para que Juan lo vea.
     *
     * @param Lead $lead
     *
     * @return void
     */
    private function al_pedir_la_implementacion(Lead $lead)
    {
        $pipeline = $this->pipeline();
        if ($pipeline === null) {
            return;
        }

        $abierta = $this->tarjeta_abierta($lead, $pipeline);
        if ($abierta === null) {
            $this->entrar_en_interesados($lead, 'pidió la implementación');

            return;
        }

        $actual = PipelineStage::query()->find((int) $abierta->stage_id);
        if ($actual !== null && in_array((string) $actual->stage_key, [self::ETAPA_EN_PRUEBA_SOLA, self::ETAPA_VOLVER_A_LLAMAR], true)) {
            $this->mover_a($lead, self::ETAPA_INTERESADOS, ['note' => 'Pidió la implementación']);
        }
    }

    /**
     * Deja un aviso en el log sin romper a quien llamó.
     *
     * @param string               $mensaje
     * @param \Throwable           $error
     * @param array<string, mixed> $contexto
     *
     * @return void
     */
    private function avisar(string $mensaje, \Throwable $error, array $contexto)
    {
        Log::channel('daily')->warning('TableroDeJuanService: ' . $mensaje . '.', array_merge($contexto, ['error' => $error->getMessage()]));
    }
}
