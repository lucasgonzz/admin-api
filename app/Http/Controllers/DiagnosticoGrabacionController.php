<?php

namespace App\Http\Controllers;

use App\Services\Diagnostico\DiagnosticoGrabacionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Grabación de la videollamada de un diagnóstico (misión diagnostico-embudo-propio, U4): mandar el bot de Recall y ver sus grabaciones. Sólo Lucas
 * (subgrupo `admin.conversacion_personal`). La lógica vive en {@see DiagnosticoGrabacionService}; acá sólo se lee el pedido y se arma la respuesta HTTP.
 */
class DiagnosticoGrabacionController extends Controller
{
    /**
     * Manda el bot a la videollamada del diagnóstico.
     *
     * @param Request    $request Cuerpo `{meet_url?, ahora?}`; el admin sale de `$request->user()`.
     * @param int|string $id      Id del diagnóstico.
     *
     * @return JsonResponse 201 `{grabacion}`; 404; 409 si ya hay una en curso; 422 `{errores}`; 502 si Recall falla.
     */
    public function enviar(Request $request, $id): JsonResponse
    {
        $resultado = app(DiagnosticoGrabacionService::class)->enviar((int) $id, $request->all(), $request->user());

        return response()->json($resultado['body'], $resultado['status']);
    }

    /**
     * Cancela la grabación de un diagnóstico: saca al bot programado o al que ya está en la llamada (misión diagnostico-embudo-propio, U4 ronda 2).
     *
     * @param int|string $id           Id del diagnóstico.
     * @param int|string $grabacion_id Id de la grabación.
     *
     * @return JsonResponse 200 `{grabacion, recall_cancelado, aviso}`; 404; 409 si ya no se puede cancelar.
     */
    public function cancelar($id, $grabacion_id): JsonResponse
    {
        $resultado = app(DiagnosticoGrabacionService::class)->cancelar((int) $id, (int) $grabacion_id);

        return response()->json($resultado['body'], $resultado['status']);
    }

    /**
     * Las grabaciones de un diagnóstico.
     *
     * @param int|string $id Id del diagnóstico.
     *
     * @return JsonResponse 200 `{grabaciones}`; 404 si el diagnóstico no existe.
     */
    public function listar($id): JsonResponse
    {
        $resultado = app(DiagnosticoGrabacionService::class)->listar((int) $id);

        return response()->json($resultado['body'], $resultado['status']);
    }
}
