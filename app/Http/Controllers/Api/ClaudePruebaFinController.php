<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Controllers\PruebaInstanciaController;
use App\Services\Prueba\PruebaCicloService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * La fecha de fin de la prueba gratuita desde la API de Claude (misión simulacion-embudo-perfiles, U10).
 *
 * Lucas (29/11/2026): «se debe poder cambiar esa fecha de prueba desde el admin y desde Claude Code u OpenClaw vía API». El panel ya
 * tiene `PUT client|lead/{id}/prueba` ({@see PruebaInstanciaController}); estas cuatro rutas `claude/*` (con `X-Claude-Task-Key`) DELEGAN
 * en esos mismos métodos —igual que `demo-media` delega en el panel—: no hay dos definiciones de «cambiar una prueba». Mismos efectos
 * que el panel: `trial_days`/`trial_ends_at`, reactivación de una prueba vencida con fecha futura, despertar de la instancia y aviso al
 * ERP por C3 (su resultado viaja en `c3`).
 *
 *  - `GET  claude/clients/{id}/prueba` y `GET claude/leads/{id}/prueba`: cómo está la prueba (días, vencimiento, instancia).
 *  - `PUT  claude/clients/{id}/prueba` y `PUT claude/leads/{id}/prueba`: `trial_days` (1..365) o `vence_el` (AAAA-MM-DD, hora de
 *    Argentina).
 */
class ClaudePruebaFinController extends Controller
{
    /**
     * Cómo está la prueba de un cliente.
     *
     * @param PruebaInstanciaController $panel Controlador del panel, en el que se delega.
     * @param int|string                $id    Id del cliente.
     *
     * @return JsonResponse
     */
    public function cliente_show(PruebaInstanciaController $panel, $id): JsonResponse
    {
        return $panel->prueba_del_cliente_json($id);
    }

    /**
     * Cambia el fin de la prueba de un cliente (`trial_days` o `vence_el`).
     *
     * @param Request                   $request Cuerpo con `trial_days` o `vence_el`.
     * @param PruebaInstanciaController $panel   Controlador del panel, en el que se delega.
     * @param PruebaCicloService        $ciclo   Servicio del ciclo de la prueba.
     * @param int|string                $id      Id del cliente.
     *
     * @return JsonResponse
     */
    public function cliente_update(Request $request, PruebaInstanciaController $panel, PruebaCicloService $ciclo, $id): JsonResponse
    {
        return $panel->cambiar_dias_del_cliente_json($request, $id, $ciclo);
    }

    /**
     * Cómo está la prueba del cliente de un lead.
     *
     * @param PruebaInstanciaController $panel Controlador del panel, en el que se delega.
     * @param int|string                $id    Id del lead.
     *
     * @return JsonResponse
     */
    public function lead_show(PruebaInstanciaController $panel, $id): JsonResponse
    {
        return $panel->prueba_del_lead_json($id);
    }

    /**
     * Cambia el fin de la prueba del cliente de un lead (`trial_days` o `vence_el`). Un lead sin cliente en prueba da 422.
     *
     * @param Request                   $request Cuerpo con `trial_days` o `vence_el`.
     * @param PruebaInstanciaController $panel   Controlador del panel, en el que se delega.
     * @param PruebaCicloService        $ciclo   Servicio del ciclo de la prueba.
     * @param int|string                $id      Id del lead.
     *
     * @return JsonResponse
     */
    public function lead_update(Request $request, PruebaInstanciaController $panel, PruebaCicloService $ciclo, $id): JsonResponse
    {
        return $panel->cambiar_dias_del_lead_json($request, $id, $ciclo);
    }
}
