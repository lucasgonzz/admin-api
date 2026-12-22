<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Admin;
use App\Services\Diagnostico\DiagnosticoInvitacionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * La invitación por mail a la reunión de un diagnóstico (misión invitacion-reunion-diagnostico, 21/12/2026). Rutas bajo
 * `api/admin/cuestionarios/{id}/invitacion/…`, con la misma protección que la conversación (`admin.conversacion_personal`). La lógica vive en
 * {@see DiagnosticoInvitacionService}; acá sólo se lee el pedido y se traduce a HTTP.
 */
class DiagnosticoInvitacionController extends Controller
{
    /** @var DiagnosticoInvitacionService Lógica de la invitación. */
    private $invitaciones;

    /**
     * @param DiagnosticoInvitacionService $invitaciones Servicio de la invitación.
     */
    public function __construct(DiagnosticoInvitacionService $invitaciones)
    {
        $this->invitaciones = $invitaciones;
    }

    /**
     * `POST {id}/invitacion/preparar`: lee la charla y devuelve los campos para revisar. No escribe nada.
     *
     * @param Request $request Pedido.
     * @param int     $id      Id del diagnóstico.
     *
     * @return JsonResponse
     */
    public function preparar(Request $request, int $id): JsonResponse
    {
        return $this->responder($this->invitaciones->preparar($id, $this->admin($request)));
    }

    /**
     * `POST {id}/invitacion/vista-previa`: el mail con esos datos.
     *
     * @param Request $request Pedido.
     * @param int     $id      Id del diagnóstico.
     *
     * @return JsonResponse
     */
    public function vista_previa(Request $request, int $id): JsonResponse
    {
        return $this->responder($this->invitaciones->vista_previa($id, $this->admin($request), (array) $request->input()));
    }

    /**
     * `POST {id}/invitacion/enviar`: crea la sala, asienta la reunión y manda el mail.
     *
     * @param Request $request Pedido.
     * @param int     $id      Id del diagnóstico.
     *
     * @return JsonResponse
     */
    public function enviar(Request $request, int $id): JsonResponse
    {
        return $this->responder($this->invitaciones->enviar($id, $this->admin($request), (array) $request->input()));
    }

    /**
     * Traduce `{status, body}` a JSON.
     *
     * @param array{status: int, body: array<string, mixed>} $respuesta Lo que devolvió el servicio.
     *
     * @return JsonResponse
     */
    private function responder(array $respuesta): JsonResponse
    {
        return response()->json($respuesta['body'], $respuesta['status']);
    }

    /**
     * El admin que hace el pedido (el middleware garantizó que es un humano habilitado).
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
}
