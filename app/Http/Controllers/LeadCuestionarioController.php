<?php

namespace App\Http\Controllers;

use App\Models\Lead;
use App\Models\LeadCuestionario;
use App\Services\Cuestionario\CuestionarioCatalogo;
use App\Services\Cuestionario\CuestionarioPresenter;
use Illuminate\Http\JsonResponse;

/**
 * Los cuestionarios del diagnóstico web de un lead, para su ficha del admin (misión formulario-calificacion-leads, contrato C5:
 * `GET api/admin/lead/{id}/cuestionarios`). Interno: va dentro del grupo autenticado, las respuestas de un lead no son públicas.
 *
 * Sólo arma la respuesta; las preguntas, las etiquetas legibles y los resultados salen de {@see CuestionarioCatalogo}, y la forma de cada
 * ítem la arma {@see CuestionarioPresenter} (la misma que usa el listado de Diagnósticos).
 */
class LeadCuestionarioController extends Controller
{
    /** Cuántos cuestionarios como máximo devuelve (el más nuevo primero). */
    const MAXIMO = 10;

    /**
     * Los cuestionarios de un lead, del más nuevo al más viejo.
     *
     * @param int|string $id Id del lead.
     *
     * @return JsonResponse `{cuestionarios: [...]}` (vacío si nunca contestó); 404 si el lead no existe.
     */
    public function index($id): JsonResponse
    {
        $lead = Lead::query()->findOrFail((int) $id);

        $cuestionarios = LeadCuestionario::query()
            ->where('lead_id', (int) $lead->id)
            ->orderBy('id', 'desc')
            ->limit(self::MAXIMO)
            ->get();

        $lista = [];
        foreach ($cuestionarios as $cuestionario) {
            $lista[] = CuestionarioPresenter::presentar($cuestionario);
        }

        return response()->json(['cuestionarios' => $lista]);
    }
}
