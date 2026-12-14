<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Api\ClaudeMetaVideosController;
use App\Models\MetaVideoEdicion;
use App\Services\MetaVideoEdicionService;
use App\Services\SignedAttachmentResponder;
use Illuminate\Http\Request;

/**
 * "Videos a editar" en admin-spa (misión `meta-campanas-agente`, etapa E4): las rutas `admin/meta-videos/*` con Sanctum.
 *
 * Reservar, subir el editado por partes y rechazar son las mismas acciones de la PC de Lucas, así que se heredan de
 * `ClaudeMetaVideosController` (mismas formas y mismos códigos). Acá se suman el listado, el enlace firmado para bajar el
 * crudo desde el navegador y los dos servidores de archivos de las URL firmadas (crudo y editado, con rangos).
 */
class MetaVideoEdicionController extends ClaudeMetaVideosController
{
    /**
     * `GET admin/meta-videos`: todos los videos que ya terminaron de subirse, los más nuevos primero.
     *
     * @param MetaVideoEdicionService $videos
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function index(MetaVideoEdicionService $videos)
    {
        return response()->json($videos->listado());
    }

    /**
     * `GET admin/meta-videos/{id}/crudo/enlace`: URL firmada para descargar el crudo desde el navegador.
     *
     * @param int|string              $id
     * @param MetaVideoEdicionService $videos
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function crudo_enlace($id, MetaVideoEdicionService $videos)
    {
        return $this->responder($videos->enlace_del_crudo((int) $id));
    }

    /**
     * Sirve el crudo detrás de una URL firmada (`signed`), con rangos (el responder compartido fija nosniff y la CSP).
     *
     * @param Request                   $request
     * @param int|string                $id
     * @param MetaVideoEdicionService   $videos
     * @param SignedAttachmentResponder $responder
     *
     * @return \Symfony\Component\HttpFoundation\Response
     */
    public function servir_crudo(Request $request, $id, MetaVideoEdicionService $videos, SignedAttachmentResponder $responder)
    {
        $edicion = MetaVideoEdicion::findOrFail((int) $id);
        $ruta    = $videos->ruta_del_crudo($edicion);

        if ($ruta === null) {
            abort(404, 'El crudo ya no está en el servidor.');
        }

        return $responder->respond($request, $ruta, $edicion->mime, 'crudo-' . $edicion->id . '.' . MetaVideoEdicionService::MIMES[$edicion->mime]);
    }

    /**
     * Sirve el editado detrás de una URL firmada (`signed`), con rangos (206): la usa Meta para bajar el video y el ERP
     * para la vista previa.
     *
     * @param Request                   $request
     * @param int|string                $id
     * @param MetaVideoEdicionService   $videos
     * @param SignedAttachmentResponder $responder
     *
     * @return \Symfony\Component\HttpFoundation\Response
     */
    public function servir_editado(Request $request, $id, MetaVideoEdicionService $videos, SignedAttachmentResponder $responder)
    {
        $edicion = MetaVideoEdicion::findOrFail((int) $id);
        $ruta    = $videos->ruta_del_editado($edicion);

        if ($ruta === null) {
            abort(404, 'El editado no está disponible.');
        }

        return $responder->respond($request, $ruta, $videos->mime_del_editado($edicion), 'editado-' . $edicion->id . '.' . $videos->extension_del_editado($edicion));
    }
}
