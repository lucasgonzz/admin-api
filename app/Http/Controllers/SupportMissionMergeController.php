<?php

namespace App\Http\Controllers;

use App\Http\Controllers\CommonLaravel\BaseController;
use App\Services\SupportMissionMergeService;
use Illuminate\Http\Request;

/**
 * Misión de soporte mergeada (misión admin-mision-hecha-ticket). La llama `misiones_cc.py publicar-marcas` con el
 * token de agente cuando el merge de una misión de soporte quedó verificado en origin. La lógica vive en
 * `SupportMissionMergeService`; acá sólo se valida el cuerpo y se delega.
 */
class SupportMissionMergeController extends BaseController
{
    /**
     * Marca la misión como mergeada: 200 `{mission, already_merged, marks}`.
     *
     * @param Request                   $request
     * @param int|string                $id      Id de `support_codex_missions`.
     * @param SupportMissionMergeService $service
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function store(Request $request, $id, SupportMissionMergeService $service)
    {
        $repos = 'empresa-api,empresa-spa,admin-api,admin-spa,tienda-api,tienda-spa';
        $data = $request->validate([
            'ticket_id' => 'required|integer|min:1',
            'commits' => 'required|array:' . $repos . '|min:1|max:6',
            'commits.*' => ['required', 'string', 'regex:/\A[0-9a-f]{40}\z/'],
            // Fecha real del merge (ISO8601); no puede ser futura (5 minutos de tolerancia por relojes distintos).
            'merged_at' => ['sometimes', 'date', 'before_or_equal:' . now()->addMinutes(5)->toIso8601String()],
            'owner_notice' => 'sometimes|array:sistema,tienda|min:1|max:2',
            'owner_notice.*' => 'required|array:title,body',
            'owner_notice.*.title' => 'required|string|min:1|max:120',
            'owner_notice.*.body' => 'required|string|min:1|max:1500',
        ]);

        return response()->json($service->register_merge((int) $id, $data));
    }
}
