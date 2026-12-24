<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Admin;
use App\Models\LeadCuestionario;
use App\Services\Conversations\ConversationCursor;
use App\Services\Conversations\SubjectConversationsService;
use App\Services\Diagnostico\CuestionarioConversacionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * La conversación de WhatsApp de un diagnóstico web, para el panel de Diagnósticos (misión diagnostico-whatsapp-auto, 13/12/2026; contrato C1).
 *
 * Rutas bajo `api/admin/cuestionarios/{id}/…`, con `auth:sanctum`, `admin.solo_leads` y `admin.conversacion_personal` (sólo los admins humanos de
 * `cuestionario.conversacion_admin_ids`: cualquier otro recibe 404). La lógica vive en {@see CuestionarioConversacionService}; acá sólo se lee el pedido,
 * se busca el diagnóstico (404 `cuestionario_inexistente`) y se traduce a HTTP. Los errores salen como `{message, code}`.
 */
class CuestionarioConversacionController extends Controller
{
    /** @var CuestionarioConversacionService Lógica de la conversación. */
    private $conversacion;

    /**
     * @param CuestionarioConversacionService $conversacion Servicio de la conversación del diagnóstico.
     */
    public function __construct(CuestionarioConversacionService $conversacion)
    {
        $this->conversacion = $conversacion;
    }

    /**
     * `GET {id}/conversacion[?limite=1..100&antes_de=<cursor>]`: mensajes, ventana, primer contacto, envíos web, sugerencia y estado del worker.
     *
     * @param Request $request Pedido.
     * @param int     $id      Id del diagnóstico.
     *
     * @return JsonResponse
     */
    public function mostrar(Request $request, int $id): JsonResponse
    {
        $cuestionario = $this->conversacion->buscar($id);
        if ($cuestionario === null) {
            return $this->cuestionario_inexistente();
        }

        /* Cursor opaco: si viene y no se puede leer es un error del pedido, no una página vacía. */
        $cursor   = null;
        $recibido = $request->query('antes_de');
        if ($recibido !== null && $recibido !== '') {
            $cursor = is_string($recibido) ? ConversationCursor::decode($recibido) : null;
            if ($cursor === null) {
                return $this->error(422, 'cursor_invalido', 'El cursor «antes_de» no es válido.');
            }
        }

        $limite = is_numeric($request->query('limite')) ? (int) $request->query('limite') : SubjectConversationsService::LIMITE_POR_DEFECTO;

        return response()->json($this->conversacion->mostrar($cuestionario, $cursor, $limite));
    }

    /**
     * `POST {id}/conversacion/enviar`: manda 1 a 6 burbujas de texto (200 por la Cloud API, 202 a la cola de WhatsApp Web).
     *
     * @param Request $request Pedido (`burbujas`, `op`, `sugerencia_id` opcional).
     * @param int     $id      Id del diagnóstico.
     *
     * @return JsonResponse
     */
    public function enviar(Request $request, int $id): JsonResponse
    {
        $cuestionario = $this->conversacion->buscar($id);
        if ($cuestionario === null) {
            return $this->cuestionario_inexistente();
        }

        $respuesta = $this->conversacion->enviar_texto($cuestionario, $this->admin($request), (array) $request->input());

        return response()->json($respuesta['body'], $respuesta['status']);
    }

    /**
     * `POST {id}/conversacion/audio` (multipart: `audio`, `op`): manda una nota de voz por la Cloud API, sólo con la ventana abierta.
     *
     * @param Request $request Pedido.
     * @param int     $id      Id del diagnóstico.
     *
     * @return JsonResponse
     */
    public function audio(Request $request, int $id): JsonResponse
    {
        $cuestionario = $this->conversacion->buscar($id);
        if ($cuestionario === null) {
            return $this->cuestionario_inexistente();
        }

        $respuesta = $this->conversacion->enviar_audio($cuestionario, $this->admin($request), $request->file('audio'), $request->input('op'));

        return response()->json($respuesta['body'], $respuesta['status']);
    }

    /**
     * `POST {id}/conversacion/sugerencia` (`reemplazar` opcional): le pide una sugerencia de respuesta a la IA. Nunca la manda: la aprueba Lucas.
     *
     * @param Request $request Pedido.
     * @param int     $id      Id del diagnóstico.
     *
     * @return JsonResponse
     */
    public function sugerir(Request $request, int $id): JsonResponse
    {
        $cuestionario = $this->conversacion->buscar($id);
        if ($cuestionario === null) {
            return $this->cuestionario_inexistente();
        }

        $respuesta = $this->conversacion->sugerir($cuestionario, $this->admin($request));

        return response()->json($respuesta['body'], $respuesta['status']);
    }

    /**
     * `POST {id}/conversacion/sugerencia/{sid}/descartar`: descarta una sugerencia que sigue lista.
     *
     * @param Request $request Pedido.
     * @param int     $id      Id del diagnóstico.
     * @param int     $sid     Id de la sugerencia.
     *
     * @return JsonResponse
     */
    public function descartar(Request $request, int $id, int $sid): JsonResponse
    {
        $cuestionario = $this->conversacion->buscar($id);
        if ($cuestionario === null) {
            return $this->cuestionario_inexistente();
        }

        $respuesta = $this->conversacion->descartar_sugerencia($cuestionario, $sid, $this->admin($request));

        return response()->json($respuesta['body'], $respuesta['status']);
    }

    /**
     * `POST {id}/envios-web/{eid}/cancelar`: cancela un envío por WhatsApp Web que todavía no salió.
     *
     * @param Request $request Pedido.
     * @param int     $id      Id del diagnóstico.
     * @param int     $eid     Id del envío.
     *
     * @return JsonResponse
     */
    public function cancelar(Request $request, int $id, int $eid): JsonResponse
    {
        $cuestionario = $this->conversacion->buscar($id);
        if ($cuestionario === null) {
            return $this->cuestionario_inexistente();
        }

        $respuesta = $this->conversacion->cancelar_envio($cuestionario, $eid, $this->admin($request));

        return response()->json($respuesta['body'], $respuesta['status']);
    }

    /**
     * `POST {id}/envios-web/{eid}/reprogramar`: vuelve a programar un envío vencido o que falló. Con `forzar: true` («Enviar estos mensajes») manda
     * cualquier envío que no salió, aunque ya haya charla; sin el campo (el SPA anterior) se comporta igual que antes.
     *
     * @param Request $request Pedido.
     * @param int     $id      Id del diagnóstico.
     * @param int     $eid     Id del envío.
     *
     * @return JsonResponse
     */
    public function reprogramar(Request $request, int $id, int $eid): JsonResponse
    {
        $cuestionario = $this->conversacion->buscar($id);
        if ($cuestionario === null) {
            return $this->cuestionario_inexistente();
        }

        $respuesta = $this->conversacion->reprogramar_envio($cuestionario, $eid, $this->admin($request), $request->boolean('forzar'));

        return response()->json($respuesta['body'], $respuesta['status']);
    }

    /**
     * El admin que hace el pedido (el middleware ya garantizó que es un humano habilitado).
     *
     * @param Request $request Pedido.
     *
     * @return Admin
     */
    private function admin(Request $request): Admin
    {
        /** @var Admin $admin */
        $admin = $request->user();

        return $admin;
    }

    /**
     * El 404 de un diagnóstico que no existe.
     *
     * @return JsonResponse
     */
    private function cuestionario_inexistente(): JsonResponse
    {
        return $this->error(404, 'cuestionario_inexistente', 'No hay un diagnóstico con ese id.');
    }

    /**
     * Error con la forma de los endpoints nuevos: `{message, code}`.
     *
     * @param int    $status  Estado HTTP.
     * @param string $code    Código estable.
     * @param string $mensaje Texto en español.
     *
     * @return JsonResponse
     */
    private function error(int $status, string $code, string $mensaje): JsonResponse
    {
        return response()->json(['message' => $mensaje, 'code' => $code], $status);
    }
}
