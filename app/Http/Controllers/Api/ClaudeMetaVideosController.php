<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\MetaVideoEdicion;
use App\Services\MetaVideoEdicionService;
use App\Services\SignedAttachmentResponder;
use Illuminate\Http\Request;

/**
 * La cola de edición de videos de Meta, del lado de Lucas (misión `meta-campanas-agente`, etapa E4). Es la puerta de la
 * PC con Claude Code: `api/claude/meta-videos/*` (middleware `claude.task.key`, molde `ia-imagenes`). El panel de
 * admin-spa usa las mismas acciones desde `MetaVideoEdicionController`, que hereda de esta clase.
 *
 * La lógica vive en `MetaVideoEdicionService`: acá sólo se traduce el pedido y la respuesta.
 */
class ClaudeMetaVideosController extends Controller
{
    /**
     * Traduce el resultado del servicio a JSON.
     *
     * @param array{http: int, cuerpo: array<string, mixed>} $resultado
     *
     * @return \Illuminate\Http\JsonResponse
     */
    protected function responder(array $resultado)
    {
        return response()->json($resultado['cuerpo'], $resultado['http']);
    }

    /**
     * `GET claude/meta-videos/pendientes`.
     *
     * @param MetaVideoEdicionService $videos
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function pendientes(MetaVideoEdicionService $videos)
    {
        return response()->json($videos->pendientes());
    }

    /**
     * `POST claude/meta-videos/{id}/reservar` `{worker_id, lease_token?}`.
     *
     * @param Request                 $request
     * @param int|string              $id
     * @param MetaVideoEdicionService $videos
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function reservar(Request $request, $id, MetaVideoEdicionService $videos)
    {
        $worker = trim((string) $request->input('worker_id'));

        if ($worker === '' || mb_strlen($worker) > 60) {
            return $this->responder(['http' => 422, 'cuerpo' => [
                'code' => 'validacion', 'message' => 'Falta worker_id (hasta 60 caracteres).', 'error' => 'Falta worker_id (hasta 60 caracteres).', 'campo' => 'worker_id',
            ]]);
        }

        $token = $request->input('lease_token');

        return $this->responder($videos->reservar((int) $id, $worker, is_string($token) ? $token : null));
    }

    /**
     * `GET claude/meta-videos/{id}/crudo`: baja el crudo con soporte de rangos (206). 404 si ya se borró.
     *
     * @param Request                 $request
     * @param int|string              $id
     * @param MetaVideoEdicionService $videos
     * @param SignedAttachmentResponder $responder
     *
     * @return \Symfony\Component\HttpFoundation\Response
     */
    public function crudo(Request $request, $id, MetaVideoEdicionService $videos, SignedAttachmentResponder $responder)
    {
        $edicion = MetaVideoEdicion::find((int) $id);
        $ruta    = $edicion !== null ? $videos->ruta_del_crudo($edicion) : null;

        if ($edicion === null || $ruta === null) {
            return response()->json(['code' => 'crudo_borrado', 'message' => 'El crudo no está en el servidor.', 'error' => 'El crudo no está en el servidor.'], 404);
        }

        return $responder->respond($request, $ruta, $edicion->mime, 'crudo-' . $edicion->id . '.' . MetaVideoEdicionService::MIMES[$edicion->mime]);
    }

    /**
     * `POST claude/meta-videos/{id}/editado/iniciar` `{lease_token, bytes, mime?}` (mime: video/mp4 | video/quicktime | video/webm; sin él, el del crudo).
     *
     * @param Request                 $request
     * @param int|string              $id
     * @param MetaVideoEdicionService $videos
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function editado_iniciar(Request $request, $id, MetaVideoEdicionService $videos)
    {
        return $this->responder($videos->editado_iniciar((int) $id, (string) $request->input('lease_token'), $request->input('bytes'), $request->input('mime')));
    }

    /**
     * `POST claude/meta-videos/{id}/editado/partes` multipart `{lease_token, indice, sha256, parte}`.
     *
     * @param Request                 $request
     * @param int|string              $id
     * @param MetaVideoEdicionService $videos
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function editado_parte(Request $request, $id, MetaVideoEdicionService $videos)
    {
        return $this->responder($videos->editado_parte(
            (int) $id,
            (string) $request->input('lease_token'),
            $request->input('indice'),
            $request->input('sha256'),
            $request->file('parte')
        ));
    }

    /**
     * `POST claude/meta-videos/{id}/editado/completar` `{lease_token, duracion_segundos?}`.
     *
     * @param Request                 $request
     * @param int|string              $id
     * @param MetaVideoEdicionService $videos
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function editado_completar(Request $request, $id, MetaVideoEdicionService $videos)
    {
        return $this->responder($videos->editado_completar((int) $id, (string) $request->input('lease_token'), $request->input('duracion_segundos')));
    }

    /**
     * `POST claude/meta-videos/{id}/rechazar` `{nota, lease_token?}`.
     *
     * @param Request                 $request
     * @param int|string              $id
     * @param MetaVideoEdicionService $videos
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function rechazar(Request $request, $id, MetaVideoEdicionService $videos)
    {
        $token = $request->input('lease_token');

        return $this->responder($videos->rechazar((int) $id, $request->input('nota'), is_string($token) ? $token : null));
    }
}
