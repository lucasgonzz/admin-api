<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Admin;
use App\Services\Local\MisionesDelLocal;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class LocalMisionesController extends Controller
{
    public function iniciar(Request $request, $id, MisionesDelLocal $misiones): JsonResponse
    {
        abort_unless($request->user() instanceof Admin, 403);

        $input = $request->validate(['mission_id' => 'sometimes|integer|min:1', 'mission_sha256' => 'sometimes|string|regex:/^[a-f0-9]{64}$/']);

        return response()->json($misiones->solicitar((int) $id, $input['mission_sha256'] ?? null, $input['mission_id'] ?? null), 202);
    }

    /**
     * Detalle de una misión pendiente: pedido del cliente y prompt que se mandaría a construir.
     *
     * @param Request          $request  Pedido autenticado.
     * @param int|string       $mission_id Id de support_codex_missions.
     * @param MisionesDelLocal $misiones Lógica de misiones del local.
     *
     * @return JsonResponse
     */
    public function detalle(Request $request, $mission_id, MisionesDelLocal $misiones): JsonResponse
    {
        abort_unless($request->user() instanceof Admin, 403);

        return response()->json($misiones->detalle((int) $mission_id));
    }

    /**
     * Edita el prompt de una misión que todavía no empezó (con control por sha256).
     *
     * @param Request          $request  Pedido autenticado con `mission` y `mission_sha256`.
     * @param int|string       $mission_id Id de support_codex_missions.
     * @param MisionesDelLocal $misiones Lógica de misiones del local.
     *
     * @return JsonResponse
     */
    public function editar(Request $request, $mission_id, MisionesDelLocal $misiones): JsonResponse
    {
        abort_unless($request->user() instanceof Admin, 403);

        $input = $request->validate(['mission' => 'required|string|max:60000', 'mission_sha256' => ['required', 'string', 'regex:/^[a-fA-F0-9]{64}$/']]);

        return response()->json($misiones->editar((int) $mission_id, $input['mission'], $input['mission_sha256']));
    }

    public function pendientes(MisionesDelLocal $misiones): JsonResponse
    {
        return response()->json(['items' => $misiones->solicitudes()]);
    }

    public function reclamar(Request $request, $id, MisionesDelLocal $misiones): JsonResponse
    {
        $input = $request->validate(['mission_id' => 'sometimes|integer|min:1', 'solicitud_id' => 'required|uuid', 'claim_token' => 'required|uuid']);

        return response()->json(['claimed' => $misiones->reclamar((int) $id, $input['solicitud_id'], $input['claim_token'], $input['mission_id'] ?? null)]);
    }
}
