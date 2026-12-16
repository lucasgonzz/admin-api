<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Client;
use App\Models\ClientVersionUpgrade;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Informa el cierre confirmado del sistema al que se conecta el agente de impresión. */
class PrintAgentUpgradeController extends Controller
{
    /** Estados que pueden dejar el frente accesible antes del cierre definitivo. */
    private const ACTIVE_DEPLOYMENT_STATUSES = ['running', 'paused', 'paused_post_tasks'];

    /**
     * Devuelve un identificador estable para el frente activo y la versión que ERP está ejecutando.
     *
     * @param Request $request Consulta autenticada con la clave saliente del ERP.
     * @return JsonResponse
     */
    public function show(Request $request): JsonResponse
    {
        /** @var Client $client Cliente resuelto por la clave, independiente de la consulta. */
        $client = $request->attributes->get('sync_client');

        // El frente y la versión informados deben coincidir con el estado actual de Admin.
        $front_id = filter_var($request->query('front_id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $version = $request->query('version');
        if ($front_id === false || !is_string($version) || strlen($version) > 30) {
            return $this->offer(null);
        }

        // La relación activa debe pertenecer al propio negocio incluso si quedó mal cargada.
        $active_front = $client->active_client_api()->where('client_id', $client->id)->first();
        $current_version = $client->current_version;
        if ($active_front === null || (int) $active_front->id !== $front_id
            || $current_version === null || $current_version->version !== $version) {
            return $this->offer(null);
        }

        // Se elige primero el último intento iniciado. Filtrar por éxito acá resucitaría una oferta
        // anterior después de fallar o revertirse un intento nuevo del mismo negocio.
        $latest_attempt = ClientVersionUpgrade::where('client_id', $client->id)
            ->whereNotNull('deployment_started_at')
            ->whereNotExists(function ($active_upgrades) use ($client) {
                $active_upgrades->selectRaw('1')->from('client_version_upgrades as active_upgrade')
                    ->where('active_upgrade.client_id', $client->id)
                    ->whereIn('active_upgrade.deployment_status', self::ACTIVE_DEPLOYMENT_STATUSES);
            })
            ->orderByRaw('COALESCE(deployment_running_since, deployment_started_at) DESC')
            ->orderByDesc('id')
            ->first([
                'uuid', 'target_client_api_id', 'to_version_id', 'status', 'deployment_status',
                'default_version_sync_status', 'sistema_configurado_at', 'finished_at',
            ]);

        if ($latest_attempt === null || (int) $latest_attempt->target_client_api_id !== $front_id
            || (int) $latest_attempt->to_version_id !== (int) $current_version->id
            || $latest_attempt->status !== 'terminada' || $latest_attempt->deployment_status !== 'completed'
            || $latest_attempt->default_version_sync_status !== 'success'
            || $latest_attempt->sistema_configurado_at === null || $latest_attempt->finished_at === null) {
            return $this->offer(null);
        }

        return $this->offer($latest_attempt->uuid);
    }

    /**
     * Informa un cierre o su ausencia sin permitir que un intermediario lo cachee.
     * @param string|null $upgrade_uuid Identificador, sin datos de otras instancias.
     * @return JsonResponse
     */
    private function offer(?string $upgrade_uuid): JsonResponse
    {
        return response()->json(['upgrade_id' => $upgrade_uuid])->header('Cache-Control', 'no-store');
    }
}
