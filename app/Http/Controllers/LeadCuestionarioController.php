<?php

namespace App\Http\Controllers;

use App\Models\Lead;
use App\Models\LeadCuestionario;
use App\Services\Cuestionario\CuestionarioCatalogo;
use App\Services\Cuestionario\CuestionarioEliminacionService;
use App\Services\Cuestionario\CuestionarioListadoService;
use App\Services\Cuestionario\CuestionarioPresenter;
use App\Services\Diagnostico\DiagnosticoWhatsappSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Los cuestionarios del diagnóstico web de un lead, para su ficha del admin (misión formulario-calificacion-leads, contrato C5:
 * `GET api/admin/lead/{id}/cuestionarios`) y el listado general del módulo «Diagnósticos» (misión diagnosticos-admin,
 * `GET api/admin/cuestionarios`). Interno: va dentro del grupo autenticado, las respuestas de un lead no son públicas.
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

    /**
     * El listado general de los cuestionarios (módulo «Diagnósticos»): todos los que completaron el formulario, sean o no calificados, con
     * sus respuestas, filtros, paginado y el resumen por resultado. Sólo delega en {@see CuestionarioListadoService}: la lógica no vive acá.
     *
     * @param Request $request Query string opcional: `resultado`, `desde`, `hasta`, `q`, `con_reunion`, `incluir_ensayos`, `page`, `per_page`.
     *
     * @return JsonResponse 200 con `{cuestionarios, pagina, ultima_pagina, por_pagina, total, resumen}`; 422 con `{errores: {campo: [mensaje]}}` si un parámetro es inválido.
     */
    public function listado(Request $request): JsonResponse
    {
        $servicio = new CuestionarioListadoService();
        $validado = $servicio->validar($request->query());

        if (! empty($validado['errores'])) {
            return response()->json(['errores' => $validado['errores']], 422);
        }

        /* Sólo el admin habilitado ve las marcas de WhatsApp del número personal (misión diagnostico-whatsapp-auto): el resto, `false` y `whatsapp = null`. */
        $con_whatsapp = DiagnosticoWhatsappSettings::puede_ver_la_conversacion($request->user());

        $respuesta                            = $servicio->listar($validado['filtros'], $con_whatsapp);
        $respuesta['resumen']                 = $servicio->resumen($validado['filtros']);
        $respuesta['conversacion_habilitada'] = $con_whatsapp;

        return response()->json($respuesta);
    }

    /**
     * Elimina un diagnóstico (borrado lógico, misión diagnosticos-conversacion-sugerencia): deja de aparecer en el listado y en todo proceso automático, y se
     * cancelan sus envíos pendientes por WhatsApp Web. Sólo delega en {@see CuestionarioEliminacionService}: la lógica no vive acá.
     *
     * @param Request $request Pedido autenticado (el admin sale de `$request->user()`).
     * @param int|string $id   Id del diagnóstico.
     *
     * @return JsonResponse 200 con `{eliminado, id, eliminado_at, envios_cancelados}`; 404 `cuestionario_inexistente` si no existe o ya estaba eliminado.
     */
    public function eliminar(Request $request, $id): JsonResponse
    {
        $resultado = (new CuestionarioEliminacionService())->eliminar((int) $id, $request->user());

        return response()->json($resultado['body'], $resultado['status']);
    }
}
