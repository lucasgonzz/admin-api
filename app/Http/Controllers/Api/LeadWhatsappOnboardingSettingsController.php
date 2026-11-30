<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\LeadWhatsappOnboardingSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * API para editar mensajes automáticos de onboarding WhatsApp de leads (sección Cuenta en admin-spa).
 */
class LeadWhatsappOnboardingSettingsController extends Controller
{
    /**
     * Devuelve plantillas y demora configuradas (con defaults si no hay registro en BD).
     *
     * @return JsonResponse
     */
    public function show(): JsonResponse
    {
        LeadWhatsappOnboardingSettings::seed_defaults_if_missing();

        return response()->json(LeadWhatsappOnboardingSettings::to_array(), 200);
    }

    /**
     * Persiste plantillas y demora validadas.
     *
     * @param Request $request
     *
     * @return JsonResponse
     */
    public function update(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'auto_message_with_name'       => 'required|string|min:1|max:4000',
            'auto_message_without_name'    => 'required|string|min:1|max:4000',
            'welcome_message_with_name'    => 'required|string|min:1|max:4000',
            'welcome_message_without_name' => 'required|string|min:1|max:4000',
            'welcome_delay_seconds'        => 'required|integer|min:' . LeadWhatsappOnboardingSettings::DELAY_MIN_SECONDS
                . '|max:' . LeadWhatsappOnboardingSettings::DELAY_MAX_SECONDS,
            'ai_suggestion_delay_seconds'  => 'required|integer|min:' . LeadWhatsappOnboardingSettings::AI_SUGGESTION_DELAY_MIN_SECONDS
                . '|max:' . LeadWhatsappOnboardingSettings::AI_SUGGESTION_DELAY_MAX_SECONDS,
            'verificacion_agendamiento_auto_send_delay_minutes' => 'required|integer|min:'
                . LeadWhatsappOnboardingSettings::VERIFICACION_AGENDAMIENTO_AUTO_SEND_DELAY_MIN_MINUTES,
            'auto_activar_verificacion_al_solicitar_disponibilidad' => 'required|boolean',
            /* El lead de un botón (landing, landing vieja, Instagram; misión flujo-lead-landing-closer,
             * 17/10/2026): su auto inmediato y la demora hasta la presentación de Martín. OPCIONALES a
             * propósito: el SPA que ya está en producción no las manda, y un `required` acá le daría
             * 422 a cada guardado de la pantalla de Cuenta hasta que se despliegue el SPA nuevo.
             * `persist_from_request()` las escribe solo si vinieron. Sin placeholder `{nombre}`: el
             * lead de la landing casi nunca llega con nombre. Mismo rango que la demora genérica. */
            'auto_message_landing'          => 'sometimes|nullable|string|max:4000',
            'welcome_delay_seconds_landing' => 'sometimes|nullable|integer|min:' . LeadWhatsappOnboardingSettings::DELAY_MIN_SECONDS
                . '|max:' . LeadWhatsappOnboardingSettings::DELAY_MAX_SECONDS,
            /* Flujo de entrada nuevo (misión embudo-whatsapp-precios, E2): el interruptor y los textos precargados de los
             * anuncios. OPCIONALES por la misma razón: un SPA que no los manda no puede apagar el flujo (`persist_from_request`
             * los escribe sólo si vinieron). */
            'flujo_entrada_activo'          => 'sometimes|nullable|boolean',
            /* Ningún mensaje a un lead espera aprobación (misión simulacion-embudo-perfiles, U2): OPCIONAL, un SPA viejo no lo manda. */
            'mensajes_sin_aprobacion'       => 'sometimes|nullable|boolean',
            'flujo_textos_precargados'      => 'sometimes|nullable|string|max:8000',
            /* Charla antes de la demo (misión leads-charla-antes-de-la-demo): su interruptor. OPCIONAL por la misma razón: un SPA que no lo
             * manda no puede prenderla ni apagarla. */
            'charla_antes_de_la_demo_activa' => 'sometimes|nullable|boolean',
            /* Motor de compromisos y leads de otros medios (misión leads-referidos-compromisos, E2): tres interruptores y dos nombres de
             * plantilla de Meta. OPCIONALES por la misma razón: un SPA que no los manda no puede apagar el motor. */
            'compromisos_activo'            => 'sometimes|nullable|boolean',
            'compromisos_deteccion_ia'      => 'sometimes|nullable|boolean',
            'compromisos_envio_automatico'  => 'sometimes|nullable|boolean',
            'compromiso_plantilla'          => 'sometimes|nullable|string|max:120',
            'referido_plantilla'            => 'sometimes|nullable|string|max:120',
        ]);

        // La variante con nombre debe incluir el placeholder para personalizar saludos.
        if (strpos($validated['auto_message_with_name'], LeadWhatsappOnboardingSettings::PLACEHOLDER_NOMBRE) === false) {
            return response()->json([
                'message' => 'El mensaje automático con nombre debe incluir el placeholder '
                    . LeadWhatsappOnboardingSettings::PLACEHOLDER_NOMBRE . '.',
            ], 422);
        }

        if (strpos($validated['welcome_message_with_name'], LeadWhatsappOnboardingSettings::PLACEHOLDER_NOMBRE) === false) {
            return response()->json([
                'message' => 'El mensaje de bienvenida con nombre debe incluir el placeholder '
                    . LeadWhatsappOnboardingSettings::PLACEHOLDER_NOMBRE . '.',
            ], 422);
        }

        LeadWhatsappOnboardingSettings::persist_from_request($validated);

        return response()->json(LeadWhatsappOnboardingSettings::to_array(), 200);
    }
}
