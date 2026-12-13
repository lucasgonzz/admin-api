<?php

namespace App\Http\Middleware;

use App\Services\Diagnostico\DiagnosticoWhatsappSettings;
use Closure;
use Illuminate\Http\Request;

/**
 * Middleware `admin.conversacion_personal` (misión diagnostico-whatsapp-auto, 13/12/2026): la conversación de WhatsApp de un diagnóstico es el
 * chat PRIVADO del número personal de Lucas, así que sólo la ve un admin humano que figure en `cuestionario.conversacion_admin_ids` (por
 * defecto el 1).
 *
 * Cualquier otro (otro humano, o un agente) recibe **404** como si la ruta no existiera: no se admite que hay un WhatsApp personal. Va DESPUÉS de
 * `admin.solo_leads`: un perfil «Sólo Leads» recibe su 403 de siempre (como con el resto de `cuestionarios`).
 */
class SoloAdminsDelPersonal
{
    /**
     * Corta con 404 a quien no puede ver la conversación.
     *
     * @param Request $request Pedido ya autenticado.
     * @param Closure $next    Siguiente eslabón.
     *
     * @return mixed
     */
    public function handle(Request $request, Closure $next)
    {
        if (! DiagnosticoWhatsappSettings::puede_ver_la_conversacion($request->user())) {
            return response()->json(['message' => 'Not Found.'], 404);
        }

        return $next($request);
    }
}
