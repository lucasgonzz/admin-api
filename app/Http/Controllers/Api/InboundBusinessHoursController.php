<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\SyncClientScheduleJob;
use App\Services\ClientScheduleReplacementService;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Recibe el horario comercial que el negocio cargó desde SU sistema (misión
 * agente-empleados-horario-laboral, contrato C2 del plan).
 *
 * El cliente se resuelve por la clave `X-Admin-Api-Key` (middleware `admin.inbound.strict`, que lo
 * deja en `sync_client`): nada del body lo identifica. La validación y la regla "gana la última
 * edición" viven en `ClientScheduleReplacementService::aplicar_desde_empresa()`.
 */
class InboundBusinessHoursController extends Controller
{
    /**
     * Aplica el horario de empresa o lo rechaza por viejo.
     *
     * @param Request                          $request   Body `{editado_en, timezone, dias}`.
     * @param ClientScheduleReplacementService $reemplazo Valida y escribe.
     *
     * @return \Illuminate\Http\JsonResponse 200 `{ok, editado_en}`, 409 si el admin tiene uno más
     *                                       nuevo, 422 si el cuerpo es inválido (sin escribir nada).
     */
    public function update(Request $request, ClientScheduleReplacementService $reemplazo)
    {
        // Cliente de la clave (nunca del body).
        $client = $request->attributes->get('sync_client');

        try {
            $resultado = $reemplazo->aplicar_desde_empresa($client, $request->all());
        } catch (ValidationException $e) {
            // Explícito: la respuesta tiene que ser 422 en JSON aunque empresa no mande Accept.
            return response()->json([
                'message' => $e->validator->errors()->first(),
                'errors'  => $e->errors(),
            ], 422);
        }

        if (! $resultado['aplicado']) {
            /* Se encola acá, ya confirmada la transacción: empresa tiene que recibir el horario más
             * nuevo del admin. Conexión explícita: la default es `sync`. */
            SyncClientScheduleJob::dispatch($client->id)->onConnection('database');

            return response()->json([
                'error'      => 'horario_mas_nuevo_en_el_admin',
                'message'    => 'El admin tiene un horario cargado después que este. No se pisó: se vuelve a enviar al sistema.',
                'editado_en' => $resultado['editado_en']->toIso8601String(),
            ], 409);
        }

        return response()->json([
            'ok'         => true,
            'editado_en' => $resultado['editado_en']->toIso8601String(),
        ], 200);
    }
}
