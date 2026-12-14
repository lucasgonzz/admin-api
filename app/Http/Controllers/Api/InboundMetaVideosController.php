<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Client;
use App\Services\MetaVideoEdicionService;
use Illuminate\Http\Request;

/**
 * El video crudo que el ERP del cliente sube al admin (misión `meta-campanas-agente`, etapa E4; contrato V1 a V5).
 *
 * Todas las rutas van detrás de `admin.inbound.strict` (`X-Admin-Api-Key` = `clients.inbound_api_key`): el cliente sale de
 * la clave (`sync_client`) y un uuid de otro cliente es 404. La lógica vive en `MetaVideoEdicionService`.
 */
class InboundMetaVideosController extends Controller
{
    /**
     * El cliente que resolvió el middleware de la clave.
     *
     * @param Request $request
     *
     * @return Client|null
     */
    private function cliente(Request $request)
    {
        $client = $request->attributes->get('sync_client');

        return $client instanceof Client ? $client : null;
    }

    /**
     * Traduce el resultado del servicio a JSON.
     *
     * @param array{http: int, cuerpo: array<string, mixed>} $resultado
     *
     * @return \Illuminate\Http\JsonResponse
     */
    private function responder(array $resultado)
    {
        return response()->json($resultado['cuerpo'], $resultado['http']);
    }

    /**
     * La respuesta cuando el middleware no dejó un cliente (no debería pasar).
     *
     * @return \Illuminate\Http\JsonResponse
     */
    private function sin_cliente()
    {
        return response()->json(['message' => 'La credencial del negocio no es válida.'], 401);
    }

    /**
     * V1 `POST api/inbound/meta-videos`.
     *
     * @param Request                 $request
     * @param MetaVideoEdicionService $videos
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function alta(Request $request, MetaVideoEdicionService $videos)
    {
        $client = $this->cliente($request);

        return $client === null ? $this->sin_cliente() : $this->responder($videos->alta($client, $request->all()));
    }

    /**
     * V2 `POST api/inbound/meta-videos/{uuid}/partes` (multipart `indice`, `sha256`, `parte`).
     *
     * @param Request                 $request
     * @param string                  $uuid
     * @param MetaVideoEdicionService $videos
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function parte(Request $request, $uuid, MetaVideoEdicionService $videos)
    {
        $client = $this->cliente($request);

        return $client === null
            ? $this->sin_cliente()
            : $this->responder($videos->subir_parte($client, $uuid, $request->input('indice'), $request->input('sha256'), $request->file('parte')));
    }

    /**
     * V3 `POST api/inbound/meta-videos/{uuid}/completar`.
     *
     * @param Request                 $request
     * @param string                  $uuid
     * @param MetaVideoEdicionService $videos
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function completar(Request $request, $uuid, MetaVideoEdicionService $videos)
    {
        $client = $this->cliente($request);

        return $client === null ? $this->sin_cliente() : $this->responder($videos->completar($client, $uuid));
    }

    /**
     * V4 `GET api/inbound/meta-videos/{uuid}`.
     *
     * @param Request                 $request
     * @param string                  $uuid
     * @param MetaVideoEdicionService $videos
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function estado(Request $request, $uuid, MetaVideoEdicionService $videos)
    {
        $client = $this->cliente($request);

        return $client === null ? $this->sin_cliente() : $this->responder($videos->estado($client, $uuid));
    }

    /**
     * V5 `POST api/inbound/meta-videos/{uuid}/enlace`.
     *
     * @param Request                 $request
     * @param string                  $uuid
     * @param MetaVideoEdicionService $videos
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function enlace(Request $request, $uuid, MetaVideoEdicionService $videos)
    {
        $client = $this->cliente($request);

        return $client === null ? $this->sin_cliente() : $this->responder($videos->enlace_del_editado($client, $uuid));
    }
}
