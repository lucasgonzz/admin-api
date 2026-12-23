<?php

namespace App\Http\Controllers;

use App\Models\Lead;
use App\Models\LeadVideollamadaVideo;
use App\Services\SignedAttachmentResponder;
use App\Services\VideoDeVideollamadaService;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;

/**
 * Videos y transcripciones de las videollamadas para el panel (misión videollamada-grabar-video). La lógica está en {@see VideoDeVideollamadaService}.
 */
class LeadVideollamadaVideoController extends Controller
{
    /**
     * `GET admin/lead/{id}/videollamada-videos?lead_call_id=`.
     *
     * @param Request                    $request
     * @param int|string                 $id     Lead.
     * @param VideoDeVideollamadaService $videos
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function del_lead(Request $request, $id, VideoDeVideollamadaService $videos)
    {
        $lead    = Lead::findOrFail((int) $id);
        $call_id = (int) $request->query('lead_call_id', 0);

        return response()->json($videos->listar_del_lead((int) $lead->id, $request->user(), $call_id > 0 ? $call_id : null));
    }

    /**
     * `GET admin/cuestionarios/{id}/videollamada-videos`.
     *
     * @param int|string                 $id     Diagnóstico.
     * @param VideoDeVideollamadaService $videos
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function del_cuestionario($id, VideoDeVideollamadaService $videos)
    {
        $lista = $videos->listar_del_cuestionario((int) $id);
        if ($lista === null) {
            return response()->json(['message' => 'No hay un diagnóstico con ese id.', 'code' => 'cuestionario_inexistente'], 404);
        }

        return response()->json(['videos' => $lista]);
    }

    /**
     * `GET admin/lead/{id}/videollamada-transcripciones/{origen}/{registro_id}`.
     *
     * @param Request                    $request
     * @param int|string                 $id          Lead.
     * @param string                     $origen      `llamada` o `diagnostico`.
     * @param int|string                 $registro_id Id del registro.
     * @param VideoDeVideollamadaService $videos
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function transcripcion(Request $request, $id, $origen, $registro_id, VideoDeVideollamadaService $videos)
    {
        $texto = $videos->transcripcion((int) $id, (string) $origen, (int) $registro_id, $request->user());
        if ($texto === null) {
            return response()->json(['message' => 'No hay una transcripción para mostrar.'], 404);
        }

        return response()->json(['transcripcion' => $texto]);
    }

    /**
     * `GET admin/videollamada-videos/{id}/enlace`.
     *
     * @param Request                    $request
     * @param int|string                 $id
     * @param VideoDeVideollamadaService $videos
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function enlace(Request $request, $id, VideoDeVideollamadaService $videos)
    {
        $resultado = $videos->enlace((int) $id, $request->user());

        return response()->json($resultado['body'], $resultado['status']);
    }

    /**
     * `POST admin/videollamada-videos/{id}/reintentar`.
     *
     * @param Request                    $request
     * @param int|string                 $id
     * @param VideoDeVideollamadaService $videos
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function reintentar(Request $request, $id, VideoDeVideollamadaService $videos)
    {
        $resultado = $videos->reintentar((int) $id, $request->user());

        return response()->json($resultado['body'], $resultado['status']);
    }

    /**
     * Sirve el archivo detrás de una URL firmada, con rangos (206). Disco no local: redirige a una URL temporal.
     *
     * @param Request                    $request
     * @param int|string                 $id
     * @param VideoDeVideollamadaService $videos
     * @param SignedAttachmentResponder  $responder
     *
     * @return \Symfony\Component\HttpFoundation\Response
     */
    public function servir(Request $request, $id, VideoDeVideollamadaService $videos, SignedAttachmentResponder $responder)
    {
        $video = LeadVideollamadaVideo::findOrFail((int) $id);
        if ($video->estado !== LeadVideollamadaVideo::ESTADO_LISTO) {
            abort(404, 'El video no está disponible.');
        }

        $nombre = 'videollamada-' . $video->id . '.mp4';
        $disco  = $video->disco ?: 'local';
        if (! $videos->es_local($disco)) {
            $opciones = $request->query('disposition') === 'attachment' ? ['ResponseContentDisposition' => 'attachment; filename="' . $nombre . '"'] : [];

            return redirect()->away(Storage::disk($disco)->temporaryUrl($video->ruta, Carbon::now()->addHour(), $opciones));
        }

        $ruta = $videos->ruta_local($video);
        if ($ruta === null) {
            abort(404, 'El video ya no está en el servidor.');
        }

        $respuesta = $responder->respond($request, $ruta, 'video/mp4', $nombre);
        /* La voz y la cara de una persona: el navegador no lo guarda como fresco. */
        $respuesta->setMaxAge(0);

        return $respuesta;
    }
}
