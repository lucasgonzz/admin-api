<?php

namespace App\Http\Controllers;

use App\Services\Diagnostico\DiagnosticoRecursosSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Recursos para nutrir al lead de un diagnóstico (misión diagnostico-embudo-propio, U5): leer y editar el catálogo de links que Lucas pega en el
 * compositor. Sólo Lucas (subgrupo `admin.conversacion_personal`). La lógica vive en {@see DiagnosticoRecursosSettings}.
 */
class DiagnosticoRecursosController extends Controller
{
    /**
     * Catálogo vigente (el guardado o, si no hay, el de fábrica).
     *
     * @return JsonResponse 200 `{recursos, personalizado}`.
     */
    public function mostrar(): JsonResponse
    {
        return response()->json([
            'recursos'      => DiagnosticoRecursosSettings::listar(),
            'personalizado' => DiagnosticoRecursosSettings::personalizada(),
        ]);
    }

    /**
     * Guarda la lista completa (alta, baja y orden en un solo pedido).
     *
     * @param Request $request Cuerpo `{recursos: [{id?, titulo, url, tipo}]}`.
     *
     * @return JsonResponse 200 `{recursos, personalizado}`; 422 `{errores}` sin guardar nada.
     */
    public function guardar(Request $request): JsonResponse
    {
        $recursos = $request->input('recursos');
        $errores  = DiagnosticoRecursosSettings::errores($recursos);

        if (count($errores) > 0) {
            return response()->json(['errores' => $errores], 422);
        }

        return response()->json([
            'recursos'      => DiagnosticoRecursosSettings::guardar($recursos),
            'personalizado' => true,
        ]);
    }
}
