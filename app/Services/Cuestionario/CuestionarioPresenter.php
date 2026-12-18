<?php

namespace App\Services\Cuestionario;

use App\Models\LeadCuestionario;
use App\Models\LeadEventoMeta;
use App\Services\Diagnostico\DiagnosticoGrabacionService;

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
     * Las grabaciones de la videollamada (transcripción y resumen) son tan privadas como el chat de WhatsApp de Lucas: sólo van si quien arma la respuesta
     * puede ver la conversación ({@see \App\Services\Diagnostico\DiagnosticoWhatsappSettings::puede_ver_la_conversacion()}); por defecto NO van.
     *
     * @param LeadCuestionario $cuestionario
     * @param bool             $con_grabaciones   Si suma la clave `grabaciones` (sólo para quien puede ver la conversación).
     * @param bool             $con_transcripcion Si cada grabación lleva la transcripción completa (el listado no la manda: el detalle la pide aparte).
     *
     * @return array<string, mixed>
     */
    public static function presentar(LeadCuestionario $cuestionario, bool $con_grabaciones = false, bool $con_transcripcion = true): array
    {
        /* La reunión existe si hay una agendada o a coordinar, o si Lucas la dio por realizada aunque se haya acordado fuera del sistema. */
        $reunion = null;
        $tiene_estado = $cuestionario->reunion_estado !== null && $cuestionario->reunion_estado !== '';
        if ($tiene_estado || $cuestionario->reunion_realizada_at !== null) {
            $reunion = [
                'estado'       => $tiene_estado ? (string) $cuestionario->reunion_estado : null,
                'texto'        => (string) $cuestionario->reunion_texto,
                'meet_url'     => $cuestionario->reunion_meet_url !== null && $cuestionario->reunion_meet_url !== '' ? (string) $cuestionario->reunion_meet_url : null,
                /* Cuándo es la reunión (ISO) y cuándo se dio por realizada. */
                'inicio'       => $cuestionario->reunion_inicio !== null ? $cuestionario->reunion_inicio->toIso8601String() : null,
                'realizada_at' => $cuestionario->reunion_realizada_at !== null ? $cuestionario->reunion_realizada_at->toIso8601String() : null,
            ];
        }

        /* Hasta cuándo se le puede avisar a Meta que el lead fue bueno: 7 días desde el diagnóstico; sin lead o con un ensayo no hay a quién avisar. */
        $vence_at = null;
        if ($cuestionario->lead_id !== null && ! (bool) $cuestionario->ensayo && $cuestionario->created_at !== null) {
            $vence_at = $cuestionario->created_at->copy()->addDays(LeadEventoMeta::DIAS_PARA_LEAD_BUENO)->toIso8601String();
        }

        $presentado = [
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
            'marca'           => self::marca_de($cuestionario),
            /* El estado de la fila `LeadBueno` del lead lo completa el que arma una lista (en lote, {@see CuestionarioMarcaService::estados_de_lead_bueno()}). */
            'meta_lead_bueno'          => null,
            'meta_lead_bueno_vence_at' => $vence_at,
        ];

        /* Las grabaciones de la videollamada (misión diagnostico-embudo-propio, U4): estado, error, resumen y transcripción; `[]` si no hay ninguna. */
        if ($con_grabaciones) {
            $presentado['grabaciones'] = self::grabaciones_de($cuestionario, $con_transcripcion);
        }

        return $presentado;
    }

    /**
     * Las grabaciones de la videollamada de un diagnóstico, la más nueva primero. Si la lista de diagnósticos ya precargó la relación (`with('grabaciones')`)
     * no hace una consulta por fila.
     *
     * @param LeadCuestionario $cuestionario
     * @param bool             $con_transcripcion Si cada grabación lleva la transcripción completa (por defecto sí: la ficha, el detalle y el agente la necesitan).
     *
     * @return array<int, array<string, mixed>>
     */
    public static function grabaciones_de(LeadCuestionario $cuestionario, bool $con_transcripcion = true): array
    {
        $filas   = $cuestionario->relationLoaded('grabaciones') ? $cuestionario->grabaciones : $cuestionario->grabaciones()->get();
        $servicio = app(DiagnosticoGrabacionService::class);

        $lista = [];
        foreach ($filas as $fila) {
            $lista[] = $servicio->presentar($fila, $con_transcripcion);
        }

        return $lista;
    }

    /**
     * La marca manual de un diagnóstico (misión diagnostico-embudo-propio): valor, etiqueta, cuándo y qué admin; null si no tiene (está en «Nuevos»).
     *
     * @param LeadCuestionario $cuestionario
     *
     * @return array{valor: string, label: string, at: string|null, por_admin_id: int|null}|null
     */
    public static function marca_de(LeadCuestionario $cuestionario): ?array
    {
        if ($cuestionario->marca === null || (string) $cuestionario->marca === '') {
            return null;
        }

        return [
            'valor'        => (string) $cuestionario->marca,
            'label'        => (string) $cuestionario->marca === LeadCuestionario::MARCA_BUENO ? 'Bueno' : 'No sirve',
            'at'           => $cuestionario->marca_at !== null ? $cuestionario->marca_at->toIso8601String() : null,
            'por_admin_id' => $cuestionario->marca_por_admin_id !== null ? (int) $cuestionario->marca_por_admin_id : null,
        ];
    }
}
