<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Diagnostico\DiagnosticoSeguimientoService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Seguimiento diario de los diagnósticos web por la tarea programada de Claude Code (misión diagnostico-martin-seguimiento, 13/12/2026).
 *
 * Controlador fino: lee el pedido y delega todo en {@see DiagnosticoSeguimientoService}. Las dos rutas viven en el grupo `claude/*` (clave
 * `X-Claude-Task-Key`, 401 sin ella):
 *
 *  - `GET  claude/diagnosticos/seguimiento`: los diagnósticos abiertos con su historial de WhatsApp (sólo lectura).
 *  - `POST claude/diagnosticos/{id}/sugerencia`: deja la sugerencia de seguimiento para que Lucas la lea y la mande. **Nunca envía nada.**
 */
class ClaudeDiagnosticoSeguimientoController extends Controller
{
    /**
     * `GET claude/diagnosticos/seguimiento`: los diagnósticos que todavía no son ganados ni perdidos, con todo su historial.
     *
     * Query (todos opcionales y numéricos; lo que no es número cae al valor por defecto): `id`, `dias` (60; 1..365), `pagina` (1), `por_pagina` (10; 1..25).
     *
     * @param Request                       $request Pedido.
     * @param DiagnosticoSeguimientoService $servicio Servicio del seguimiento.
     *
     * @return JsonResponse
     */
    public function index_json(Request $request, DiagnosticoSeguimientoService $servicio): JsonResponse
    {
        $id         = is_numeric($request->query('id')) ? (int) $request->query('id') : null;
        $dias       = is_numeric($request->query('dias')) ? (int) $request->query('dias') : DiagnosticoSeguimientoService::DIAS_POR_DEFECTO;
        $pagina     = is_numeric($request->query('pagina')) ? (int) $request->query('pagina') : 1;
        $por_pagina = is_numeric($request->query('por_pagina')) ? (int) $request->query('por_pagina') : DiagnosticoSeguimientoService::POR_PAGINA_POR_DEFECTO;

        return response()->json($servicio->listar($id, $dias, $pagina, $por_pagina));
    }

    /**
     * `POST claude/diagnosticos/{id}/sugerencia`: registra la sugerencia de seguimiento (ver {@see DiagnosticoSeguimientoService::registrar()}).
     *
     * Respuestas: 201 (creada), 200 (`ya_existia`: la misma de hoy), 404 `diagnostico_inexistente`, 409 `conversacion_cambio`, 422 `datos_invalidos`.
     *
     * Validación en el backend (poca, y a propósito): el que llama es un agente sin formulario, y una burbuja vacía o siete burbujas llegarían a la
     * tarjeta de Lucas y al envío.
     *
     * @param Request                       $request  Cuerpo: `burbujas`, `motivo`, `razonamiento?`, `enviar_desde?`, `ultimo_mensaje_id?`.
     * @param int                           $id       Id del diagnóstico.
     * @param DiagnosticoSeguimientoService $servicio Servicio del seguimiento.
     *
     * @return JsonResponse
     */
    public function sugerencia_json(Request $request, int $id, DiagnosticoSeguimientoService $servicio): JsonResponse
    {
        $cuestionario = $servicio->buscar($id);
        if ($cuestionario === null) {
            return $this->error(404, 'diagnostico_inexistente', 'No hay un diagnóstico (que no sea un ensayo) con ese id.');
        }

        $validacion = $servicio->validar((array) $request->json()->all());
        if ($validacion['errores'] !== []) {
            return response()->json([
                'error'   => 'datos_invalidos',
                'code'    => 'datos_invalidos',
                'message' => 'Hay datos inválidos: revisá «errores».',
                'errores' => $validacion['errores'],
            ], 422);
        }

        $resultado = $servicio->registrar($cuestionario, $validacion['limpio']);
        if ($resultado['status'] === 409) {
            return response()->json([
                'error'             => $resultado['code'],
                'code'              => $resultado['code'],
                'message'           => $resultado['message'],
                'ultimo_mensaje_id' => $resultado['ultimo_mensaje_id'],
            ], 409);
        }

        return response()->json(['sugerencia' => $resultado['sugerencia'], 'ya_existia' => $resultado['ya_existia']], $resultado['status']);
    }

    /**
     * Respuesta de error con la forma `{error, code, message}`.
     *
     * @param int    $estado  Código HTTP.
     * @param string $code    Código corto.
     * @param string $mensaje Explicación.
     *
     * @return JsonResponse
     */
    private function error(int $estado, string $code, string $mensaje): JsonResponse
    {
        return response()->json(['error' => $code, 'code' => $code, 'message' => $mensaje], $estado);
    }
}
