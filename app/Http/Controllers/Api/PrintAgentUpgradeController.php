<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Client;
use App\Models\ClientVersionUpgrade;
use App\Services\ClientEmpresaApiUrlResolver;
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
     * @param ClientEmpresaApiUrlResolver $resolver Normalización usada por el propio despliegue.
     * @return JsonResponse
     */
    public function show(Request $request, ClientEmpresaApiUrlResolver $resolver): JsonResponse
    {
        /** @var Client $client Cliente resuelto por la clave, independiente de la consulta. */
        $client = $request->attributes->get('sync_client');

        // El frente y la versión informados deben coincidir con el estado actual de Admin.
        $api_url = $request->query('api_url');
        $version = $request->query('version');
        if (!is_string($api_url) || !is_string($version) || strlen($api_url) > 512 || strlen($version) > 30) {
            return $this->offer(null);
        }

        // La relación activa debe pertenecer al propio negocio incluso si quedó mal cargada.
        $active_front = $client->active_client_api()->where('client_id', $client->id)->first();
        $current_version = $client->current_version;
        if ($active_front === null || $current_version === null || $current_version->version !== $version) {
            return $this->offer(null);
        }

        // Se compara con la dirección canónica sin resolver ni llamar a la URL del pedido.
        $active_url = $resolver->build_api_url_for_env($active_front);
        if (strpos($active_url, 'https://') !== 0 || $active_url !== rtrim($api_url, '/')) {
            return $this->offer(null);
        }

        // El cierre manual y el aviso de mantenimiento no prueban que terminó el despliegue.
        $upgrade_uuid = ClientVersionUpgrade::where('client_id', $client->id)
            ->where('target_client_api_id', $active_front->id)
            ->where('to_version_id', $current_version->id)
            ->where('status', 'terminada')
            ->where('deployment_status', 'completed')
            ->where('default_version_sync_status', 'success')
            ->whereNotNull('sistema_configurado_at')
            ->whereNotNull('finished_at')
            ->whereNotNull('uuid')
            ->whereNotExists(function ($active_upgrades) use ($client) {
                $active_upgrades->selectRaw('1')->from('client_version_upgrades as active_upgrade')
                    ->where('active_upgrade.client_id', $client->id)
                    ->whereIn('active_upgrade.deployment_status', self::ACTIVE_DEPLOYMENT_STATUSES);
            })
            ->orderByDesc('finished_at')
            ->orderByDesc('id')
            ->value('uuid');

        return $this->offer($upgrade_uuid);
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
