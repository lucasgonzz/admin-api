<?php

namespace App\Http\Controllers;

use App\Models\Lead;
use App\Models\LeadCuestionario;
use App\Services\Cuestionario\CuestionarioCatalogo;
use Illuminate\Http\JsonResponse;

/**
 * Los cuestionarios del diagnóstico web de un lead, para su ficha del admin (misión formulario-calificacion-leads, contrato C5:
 * `GET api/admin/lead/{id}/cuestionarios`). Interno: va dentro del grupo autenticado, las respuestas de un lead no son públicas.
 *
 * Sólo arma la respuesta; las preguntas, las etiquetas legibles y los resultados salen de {@see CuestionarioCatalogo}.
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
            $lista[] = $this->presentar($cuestionario);
        }

        return response()->json(['cuestionarios' => $lista]);
    }

    /**
     * Un cuestionario como lo lee la ficha: respuestas en texto, resultado con su etiqueta, contacto, atribución y reunión.
     *
     * @param LeadCuestionario $cuestionario
     *
     * @return array<string, mixed>
     */
    private function presentar(LeadCuestionario $cuestionario): array
    {
        $reunion = null;
        if ($cuestionario->reunion_estado !== null && $cuestionario->reunion_estado !== '') {
            $reunion = [
                'estado'   => (string) $cuestionario->reunion_estado,
                'texto'    => (string) $cuestionario->reunion_texto,
                'meet_url' => $cuestionario->reunion_meet_url !== null && $cuestionario->reunion_meet_url !== '' ? (string) $cuestionario->reunion_meet_url : null,
            ];
        }

        return [
            'id'              => (int) $cuestionario->id,
            'uuid'            => (string) $cuestionario->uuid,
            'created_at'      => $cuestionario->created_at !== null ? $cuestionario->created_at->toIso8601String() : null,
            'resultado'       => (string) $cuestionario->resultado,
            'resultado_label' => CuestionarioCatalogo::etiqueta_de_resultado((string) $cuestionario->resultado),
            'motivo'          => $cuestionario->motivo,
            'respuestas'      => CuestionarioCatalogo::respuestas_legibles(is_array($cuestionario->respuestas) ? $cuestionario->respuestas : []),
            'contacto'        => [
                'nombre'   => (string) $cuestionario->nombre,
                'negocio'  => (string) $cuestionario->negocio,
                'whatsapp' => (string) $cuestionario->telefono,
                'email'    => $cuestionario->email,
            ],
            'atribucion'      => is_array($cuestionario->atribucion) && ! empty($cuestionario->atribucion) ? $cuestionario->atribucion : new \stdClass(),
            'ensayo'          => (bool) $cuestionario->ensayo,
            'reunion'         => $reunion,
        ];
    }
}
