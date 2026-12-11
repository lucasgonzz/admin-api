<?php

namespace App\Services\Cuestionario;

use App\Models\LeadCuestionario;

/**
 * Cómo se ve un cuestionario del diagnóstico web hacia afuera (misión formulario-calificacion-leads, contrato C5, y misión
 * diagnosticos-admin, listado general). Es la ÚNICA fuente del armado: lo usan la ficha del lead
 * (`GET api/admin/lead/{id}/cuestionarios`) y el listado de Diagnósticos (`GET api/admin/cuestionarios`), así los dos devuelven
 * exactamente la misma forma.
 */
class CuestionarioPresenter
{
    /**
     * Un cuestionario como lo leen la ficha y el listado: respuestas en texto, resultado con su etiqueta, motivo con su etiqueta,
     * contacto, atribución y reunión.
     *
     * @param LeadCuestionario $cuestionario
     *
     * @return array<string, mixed>
     */
    public static function presentar(LeadCuestionario $cuestionario): array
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
            'motivo_label'    => CuestionarioCatalogo::etiqueta_de_motivo((string) $cuestionario->resultado, $cuestionario->motivo !== null ? (string) $cuestionario->motivo : null),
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
