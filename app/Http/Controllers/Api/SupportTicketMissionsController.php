<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\SupportTicket;
use App\Services\SupportMissionHistoryService;

/**
 * Historial de misiones de un ticket para el modal del panel (misión soporte-modal-misiones, 21/12/2026).
 *
 * `GET admin/support-ticket/{id}/missions` (`auth:sanctum`, como la bandeja). Sólo lectura: no escribe nada ni llama a
 * GitHub ni al sistema del cliente. Las reglas viven en `SupportMissionHistoryService`.
 */
class SupportTicketMissionsController extends Controller
{
    /**
     * Misiones del ticket con sus etapas, quién la desarrolló, entrega en producción y aviso al cliente.
     *
     * @param int                          $id      Ticket de soporte.
     * @param SupportMissionHistoryService $history Servicio del historial.
     *
     * @return \Illuminate\Http\JsonResponse 404 JSON si el ticket no existe.
     */
    public function index($id, SupportMissionHistoryService $history)
    {
        if (! SupportTicket::whereKey((int) $id)->exists()) {
            return response()->json(['message' => 'Ticket no encontrado'], 404);
        }

        return response()->json($history->for_ticket((int) $id));
    }
}
