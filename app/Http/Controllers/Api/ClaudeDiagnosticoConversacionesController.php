<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\RespuestasParaClaude;
use App\Http\Controllers\Controller;
use App\Services\Diagnostico\DiagnosticoConversacionesService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Lectura de las conversaciones de los diagnósticos web para el agente de Claude (misión diagnostico-embudo-propio, U6, 18/12/2026).
 *
 * Controlador fino: valida el pedido y delega en {@see DiagnosticoConversacionesService}. Vive en el grupo `claude/*` (clave `X-Claude-Task-Key`). Sólo
 * lectura, y sin teléfono ni mail del lead.
 */
class ClaudeDiagnosticoConversacionesController extends Controller
{
    use RespuestasParaClaude;

    /**
     * `GET claude/diagnosticos/conversaciones`: los diagnósticos (no ensayos ni eliminados) con su historial, audios transcriptos y sugerencias.
     *
     * Query (todos opcionales): `id`, `dias` (60; 1..365), `pagina` (1), `por_pagina` (10; 1..25), `incluir_descalificados` (0). Un valor fuera de rango o que
     * no es número es 422.
     *
     * @param Request                           $request  Pedido.
     * @param DiagnosticoConversacionesService  $servicio Servicio de las conversaciones.
     *
     * @return JsonResponse
     */
    public function index_json(Request $request, DiagnosticoConversacionesService $servicio): JsonResponse
    {
        $invalido = $this->validar_o_422($request, [
            'id'                     => 'sometimes|integer|min:1',
            'dias'                   => 'sometimes|integer|min:1|max:' . DiagnosticoConversacionesService::DIAS_MAXIMOS,
            'pagina'                 => 'sometimes|integer|min:1',
            'por_pagina'             => 'sometimes|integer|min:1|max:' . DiagnosticoConversacionesService::POR_PAGINA_MAXIMO,
            'incluir_descalificados' => 'sometimes|boolean',
        ]);
        if ($invalido !== null) {
            return $invalido;
        }

        return response()->json($servicio->listar(
            $request->query('id') !== null ? (int) $request->query('id') : null,
            (int) $request->query('dias', DiagnosticoConversacionesService::DIAS_POR_DEFECTO),
            (int) $request->query('pagina', 1),
            (int) $request->query('por_pagina', DiagnosticoConversacionesService::POR_PAGINA_POR_DEFECTO),
            filter_var($request->query('incluir_descalificados', false), FILTER_VALIDATE_BOOLEAN)
        ));
    }
}
