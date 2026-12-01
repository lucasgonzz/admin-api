<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\LeadCompromiso;
use App\Models\PruebaWhatsappEnvio;
use App\Models\SupportMessage;
use App\Services\LeadCompromisoCorreccionService;
use App\Services\Prueba\PruebaEnvioCorreccionService;
use App\Services\SoporteEntregaCorreccionService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * Los carriles AUDITABLES para corregir y reintentar la entrega de un compromiso, desde los endpoints `claude/*` (misión
 * entrega-real-compromisos, 1/12/2026). La clave `X-Claude-Task-Key` la exige el middleware del grupo de rutas.
 *
 *  - `POST claude/lead-compromisos/{id}/corregir`: `{status, motivo, solicitante, resultado?, entrega_error?, dry_run}`. 🔴 `dry_run`
 *    por defecto TRUE. `status` sólo `revisar`, `cumplido` o `cancelado`. No envía nada ni crea mensajes ni tareas.
 *  - `POST claude/lead-compromisos/{id}/reintentar`: `{motivo, solicitante, confirmo_sin_contacto_por_otro_canal, dry_run}`. 🔴 `dry_run`
 *    por defecto TRUE. Un solo reintento, sólo si se cumplen todas las condiciones (422 con los códigos estables si no).
 *  - `POST claude/prueba-envios/{id}/corregir` (etapa B): `{estado, motivo, solicitante, dry_run}` sobre la fila de un hito de la prueba
 *    gratuita (`prueba_whatsapp_envios`). `estado` ∈ revisar|fallido|enviado. 🔴 `dry_run` por defecto TRUE. No envía nada.
 *  - `POST claude/support-messages/{id}/corregir-entrega` (ronda 3): `{estado=fallido, codigo?, texto?, motivo, solicitante, dry_run}` sobre un mensaje
 *    saliente de soporte que Meta no entregó pero el admin dejó como aceptado. 🔴 `dry_run` por defecto TRUE. No envía nada.
 *
 * Sin lógica de negocio: vive en {@see LeadCompromisoCorreccionService}, {@see PruebaEnvioCorreccionService} y {@see SoporteEntregaCorreccionService}. Controlador propio sobre `Controller` (admin-api no tiene
 * `CommonLaravel\__base_controller`).
 */
class ClaudeCorreccionesDeEntregaController extends Controller
{
    /**
     * ¿El pedido es una simulación? Es el DEFAULT: sólo `dry_run` explícitamente falso escribe.
     *
     * @param Request $request
     *
     * @return bool
     */
    private function es_simulacion(Request $request): bool
    {
        if (! $request->has('dry_run')) {
            return true;
        }

        return filter_var($request->input('dry_run'), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) !== false;
    }

    /**
     * Respuesta 422 con `errors.<campo>` (formato de Laravel) y mensajes en castellano.
     *
     * @param \Illuminate\Contracts\Validation\Validator $validador
     *
     * @return \Illuminate\Http\JsonResponse
     */
    private function respuesta_invalida($validador)
    {
        return response()->json(['message' => 'Los datos no son válidos.', 'errors' => $validador->errors()], 422);
    }

    /**
     * Corrige el estado de un compromiso (simulado por defecto).
     *
     * @param Request                         $request
     * @param int|string                      $id       Id del compromiso.
     * @param LeadCompromisoCorreccionService $servicio
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function corregir_compromiso_json(Request $request, $id, LeadCompromisoCorreccionService $servicio)
    {
        $compromiso = LeadCompromiso::query()->find((int) $id);
        if ($compromiso === null) {
            return response()->json(['message' => 'El compromiso no existe.'], 404);
        }

        $validador = Validator::make($request->all(), [
            'status'        => 'required|string|in:' . implode(',', LeadCompromisoCorreccionService::DESTINOS),
            'motivo'        => 'required|string|min:10|max:1000',
            'solicitante'   => 'required|string|max:60',
            'resultado'     => 'nullable|string|max:1000',
            'entrega_error' => 'nullable|string|max:500',
        ], [
            'status.in'          => 'El destino tiene que ser revisar, cumplido o cancelado (ejecutado sólo lo da una entrega real).',
            'status.required'    => 'Falta el status destino.',
            'motivo.required'    => 'Falta el motivo de la corrección.',
            'motivo.min'         => 'El motivo tiene que explicar qué pasó (al menos 10 caracteres).',
            'solicitante.required' => 'Falta quién pide la corrección.',
        ]);
        if ($validador->fails()) {
            return $this->respuesta_invalida($validador);
        }

        $resultado = $servicio->corregir($compromiso, $request->only(['status', 'motivo', 'solicitante', 'resultado', 'entrega_error']), $this->es_simulacion($request), $request->ip());

        return response()->json($resultado['body'], $resultado['http']);
    }

    /**
     * Reintenta el envío de un compromiso cuyo mensaje Meta no entregó (simulado por defecto).
     *
     * @param Request                         $request
     * @param int|string                      $id       Id del compromiso.
     * @param LeadCompromisoCorreccionService $servicio
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function reintentar_compromiso_json(Request $request, $id, LeadCompromisoCorreccionService $servicio)
    {
        $compromiso = LeadCompromiso::query()->find((int) $id);
        if ($compromiso === null) {
            return response()->json(['message' => 'El compromiso no existe.'], 404);
        }

        $validador = Validator::make($request->all(), [
            'motivo'                               => 'required|string|min:10|max:1000',
            'solicitante'                          => 'required|string|max:60',
            'confirmo_sin_contacto_por_otro_canal' => 'required|accepted',
        ], [
            'motivo.required'                                  => 'Falta el motivo del reintento.',
            'motivo.min'                                       => 'El motivo tiene que explicar qué pasó (al menos 10 caracteres).',
            'solicitante.required'                             => 'Falta quién pide el reintento.',
            'confirmo_sin_contacto_por_otro_canal.required'    => 'Tenés que confirmar que nadie le escribió al lead por otro canal (WhatsApp personal, llamada).',
            'confirmo_sin_contacto_por_otro_canal.accepted'    => 'Tenés que confirmar que nadie le escribió al lead por otro canal (WhatsApp personal, llamada).',
        ]);
        if ($validador->fails()) {
            return $this->respuesta_invalida($validador);
        }

        $resultado = $servicio->reintentar($compromiso, $request->only(['motivo', 'solicitante']), $this->es_simulacion($request), $request->ip());

        return response()->json($resultado['body'], $resultado['http']);
    }

    /**
     * Corrige el estado de la fila de un hito de la prueba (simulado por defecto).
     *
     * @param Request                       $request
     * @param int|string                    $id       Id de la fila de `prueba_whatsapp_envios`.
     * @param PruebaEnvioCorreccionService  $servicio
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function corregir_prueba_envio_json(Request $request, $id, PruebaEnvioCorreccionService $servicio)
    {
        $fila = PruebaWhatsappEnvio::query()->find((int) $id);
        if ($fila === null) {
            return response()->json(['message' => 'La fila de la prueba no existe.'], 404);
        }

        $validador = Validator::make($request->all(), [
            'estado'      => 'required|string|in:' . implode(',', PruebaEnvioCorreccionService::DESTINOS),
            'motivo'      => 'required|string|min:10|max:1000',
            'solicitante' => 'required|string|max:60',
        ], [
            'estado.required'      => 'Falta el estado destino.',
            'estado.in'            => 'El estado tiene que ser revisar, fallido o enviado.',
            'motivo.required'      => 'Falta el motivo de la corrección.',
            'motivo.min'           => 'El motivo tiene que explicar qué pasó (al menos 10 caracteres).',
            'solicitante.required' => 'Falta quién pide la corrección.',
        ]);
        if ($validador->fails()) {
            return $this->respuesta_invalida($validador);
        }

        $resultado = $servicio->corregir($fila, $request->only(['estado', 'motivo', 'solicitante']), $this->es_simulacion($request), $request->ip());

        return response()->json($resultado['body'], $resultado['http']);
    }

    /**
     * Corrige la entrega REAL de un mensaje saliente de soporte (simulado por defecto): lo deja `fallido` con el motivo de Meta.
     *
     * @param Request                         $request
     * @param int|string                      $id       Id del `support_message`.
     * @param SoporteEntregaCorreccionService $servicio
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function corregir_entrega_de_soporte_json(Request $request, $id, SoporteEntregaCorreccionService $servicio)
    {
        $mensaje = SupportMessage::query()->find((int) $id);
        if ($mensaje === null) {
            return response()->json(['message' => 'El mensaje de soporte no existe.'], 404);
        }

        $validador = Validator::make($request->all(), [
            'estado'      => 'required|string|in:' . implode(',', SoporteEntregaCorreccionService::DESTINOS),
            'codigo'      => 'nullable|integer|min:1|max:999999',
            'texto'       => 'nullable|string|max:500',
            'motivo'      => 'required|string|min:10|max:1000',
            'solicitante' => 'required|string|max:60',
        ], [
            'estado.required'      => 'Falta el estado destino.',
            'estado.in'            => 'El único destino permitido es fallido (una entrega real nunca se inventa por este carril).',
            'codigo.integer'       => 'El código de Meta tiene que ser un número entero (por ejemplo 131042).',
            'motivo.required'      => 'Falta el motivo de la corrección.',
            'motivo.min'           => 'El motivo tiene que explicar qué pasó (al menos 10 caracteres).',
            'solicitante.required' => 'Falta quién pide la corrección.',
        ]);
        if ($validador->fails()) {
            return $this->respuesta_invalida($validador);
        }

        $resultado = $servicio->corregir($mensaje, $request->only(['estado', 'codigo', 'texto', 'motivo', 'solicitante']), $this->es_simulacion($request), $request->ip());

        return response()->json($resultado['body'], $resultado['http']);
    }
}
