<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\RespuestasParaClaude;
use App\Http\Controllers\Controller;
use App\Models\Lead;
use App\Services\LeadCualificacionService;
use Illuminate\Http\Request;

/**
 * `GET claude/leads/{id}/cualificacion`: la cualificación REAL de un lead (misión `seguimiento-implementacion-contextual`, 1/12/2026):
 * negocio o necesidad + interés explícito o acuerdo de retomar. Sólo LEE: no manda nada, no escribe mensajes y no cambia el estado del
 * lead. La evaluación vive en {@see LeadCualificacionService}.
 */
class ClaudeLeadCualificacionController extends Controller
{
    use RespuestasParaClaude;

    /**
     * @param Request                  $request La request.
     * @param LeadCualificacionService $servicio La evaluación.
     * @param int|string               $id      El lead.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function show_json(Request $request, LeadCualificacionService $servicio, $id)
    {
        $lead = Lead::find((int) $id);
        if ($lead === null) {
            return $this->error_404('no existe el lead ' . (int) $id);
        }

        return response()->json($servicio->evaluar($lead), 200);
    }
}
