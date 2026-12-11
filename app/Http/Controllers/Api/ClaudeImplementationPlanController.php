<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\RespuestasParaClaude;
use App\Http\Controllers\Controller;
use App\Models\Implementation;
use App\Services\ImplementationCancellationService;
use App\Services\ImplementationFollowups\SeguimientoException;
use App\Services\ImplementationPlan\ImplementationPlanService;
use Illuminate\Http\Request;

/**
 * El plan por etapas de una implementación, con evidencia (misión `seguimiento-implementacion-contextual`, 1/12/2026):
 *
 *  - `GET  claude/implementations/{id}/plan`: los 11 ítems (siete etapas y los hitos prueba, validación, migración definitiva y
 *    aceptación) con su estado y si se pueden declarar entregados.
 *  - `POST claude/implementations/{id}/plan` `{activar, dry_run}`: activa o desactiva el plan contextual de esa implementación.
 *  - `POST claude/implementations/{id}/hitos` `{hito, estado, evidencia?, motivo?, dry_run}`: marca un hito. `cumplido` pide
 *    evidencia; `no_aplica`, motivo.
 *
 * 🔴 `dry_run` por defecto TRUE en las dos escrituras: sin `dry_run=false` explícito no se guarda nada. Sin migración: todo
 * vive en `implementation_stages.data`. Las reglas viven en {@see ImplementationPlanService}; acá sólo hay validación y
 * respuesta (controlador sobre `Controller`: admin-api no tiene `CommonLaravel\__base_controller`).
 */
class ClaudeImplementationPlanController extends Controller
{
    use RespuestasParaClaude;

    /** Parámetros que acepta `POST .../plan`. */
    const PARAMETROS_DEL_PLAN = ['activar', 'dry_run'];

    /** Parámetros que acepta `POST .../hitos`. */
    const PARAMETROS_DE_LOS_HITOS = ['hito', 'estado', 'evidencia', 'motivo', 'dry_run'];

    /** @var ImplementationPlanService */
    private $servicio;

    /**
     * @param ImplementationPlanService $servicio El plan.
     */
    public function __construct(ImplementationPlanService $servicio)
    {
        $this->servicio = $servicio;
    }

    /**
     * `GET claude/implementations/{id}/plan`.
     *
     * @param Request    $request La request.
     * @param int|string $id      La implementación.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function show_json(Request $request, $id)
    {
        $implementation = Implementation::find((int) $id);
        if ($implementation === null) {
            return $this->error_404('no existe la implementación ' . (int) $id);
        }

        return response()->json($this->servicio->plan($implementation), 200);
    }

    /**
     * `POST claude/implementations/{id}/plan` `{activar, dry_run}`.
     *
     * @param Request    $request Body: activar (obligatorio), dry_run (default true).
     * @param int|string $id      La implementación.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function activar_json(Request $request, $id)
    {
        $rechazo = $this->rechazar_parametros_de_mas($request, self::PARAMETROS_DEL_PLAN, 'POST claude/implementations/{id}/plan');
        if ($rechazo !== null) {
            return $rechazo;
        }

        $invalido = $this->validar_o_422($request, ['activar' => 'required|boolean', 'dry_run' => 'nullable|boolean']);
        if ($invalido !== null) {
            return $invalido;
        }

        $implementation = Implementation::find((int) $id);
        if ($implementation === null) {
            return $this->error_404('no existe la implementación ' . (int) $id);
        }

        /* Una cancelada no se opera (409): se reabre primero. */
        $cancelada = app(ImplementationCancellationService::class)->rechazo_si_esta_cancelada($implementation);
        if ($cancelada !== null) {
            return $cancelada;
        }

        try {
            $resultado = $this->servicio->activar($implementation, $this->booleano_o_null($request, 'activar') === true, $this->es_simulacro($request));
        } catch (SeguimientoException $e) {
            return response()->json($e->cuerpo(), $e->status());
        }

        return response()->json($resultado, 200);
    }

    /**
     * `POST claude/implementations/{id}/hitos` `{hito, estado, evidencia?, motivo?, dry_run}`.
     *
     * @param Request    $request Body: hito, estado, evidencia?, motivo?, dry_run (default true).
     * @param int|string $id      La implementación.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function hitos_json(Request $request, $id)
    {
        $rechazo = $this->rechazar_parametros_de_mas($request, self::PARAMETROS_DE_LOS_HITOS, 'POST claude/implementations/{id}/hitos');
        if ($rechazo !== null) {
            return $rechazo;
        }

        $invalido = $this->validar_o_422($request, [
            'hito'              => 'required|string|max:60',
            'estado'            => 'required|string|max:20',
            'evidencia'         => 'nullable|array',
            'evidencia.tipo'    => 'nullable|string|max:40',
            'evidencia.ref'     => 'nullable|string|max:' . ImplementationPlanService::LARGO_DE_LA_REFERENCIA,
            'evidencia.detalle' => 'nullable|string|max:' . ImplementationPlanService::LARGO_DE_LA_REFERENCIA,
            'motivo'            => 'nullable|string|max:' . ImplementationPlanService::LARGO_DE_LA_REFERENCIA,
            'dry_run'           => 'nullable|boolean',
        ]);
        if ($invalido !== null) {
            return $invalido;
        }

        $implementation = Implementation::find((int) $id);
        if ($implementation === null) {
            return $this->error_404('no existe la implementación ' . (int) $id);
        }

        /* Una cancelada no se opera (409): se reabre primero. */
        $cancelada = app(ImplementationCancellationService::class)->rechazo_si_esta_cancelada($implementation);
        if ($cancelada !== null) {
            return $cancelada;
        }

        try {
            $resultado = $this->servicio->marcar_hito(
                $implementation,
                (string) $request->input('hito'),
                (string) $request->input('estado'),
                is_array($request->input('evidencia')) ? $request->input('evidencia') : null,
                $this->texto_o_null($request->input('motivo')),
                $this->es_simulacro($request)
            );
        } catch (SeguimientoException $e) {
            return response()->json($e->cuerpo(), $e->status());
        }

        return response()->json($resultado, 200);
    }

    /**
     * `dry_run`: true salvo que venga un `false` explícito (la regla de todo este bloque).
     *
     * @param Request $request La request.
     *
     * @return bool
     */
    protected function es_simulacro(Request $request): bool
    {
        $dry_run = $this->booleano_o_null($request, 'dry_run');

        return $dry_run === null ? true : $dry_run;
    }

    /**
     * La lista blanca de parámetros: cualquier clave de más es 422 y no se hace nada.
     *
     * @param Request            $request   La request.
     * @param array<int, string> $aceptados Los parámetros que sí acepta.
     * @param string             $endpoint  «MÉTODO claude/...» para el mensaje.
     *
     * @return \Illuminate\Http\JsonResponse|null Null si no hay nada de más.
     */
    protected function rechazar_parametros_de_mas(Request $request, array $aceptados, $endpoint)
    {
        $de_mas = array_values(array_diff(array_keys($request->all()), $aceptados));

        if (count($de_mas) === 0) {
            return null;
        }

        return $this->error_422(
            'Parámetros que ' . $endpoint . ' no acepta: ' . implode(', ', $de_mas) . '. No se hizo nada.',
            ['motivo' => 'parametros_de_mas', 'parametros_aceptados' => $aceptados]
        );
    }
}
