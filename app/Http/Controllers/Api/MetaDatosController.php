<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\MetaBorrado;
use App\Services\MetaBorradoService;
use App\Services\MetaSignedRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Borrado de datos y desautorización que Meta le pide a la app (misión meta-conexion-clientes, contrato C5).
 *
 * Públicas: las llama Meta con un `signed_request` firmado con el app secret. Sin firma válida no se registra
 * nada ni se le habla a ningún ERP.
 */
class MetaDatosController extends Controller
{
    /**
     * Borrado de datos: registra el pedido y devuelve a Meta la URL y el código de confirmación.
     *
     * @param  Request             $request
     * @param  MetaSignedRequest   $firma
     * @param  MetaBorradoService  $servicio
     * @return JsonResponse
     */
    public function borrar(Request $request, MetaSignedRequest $firma, MetaBorradoService $servicio): JsonResponse
    {
        $user_id = $this->user_id_firmado($request, $firma);
        if ($user_id === null) {
            return response()->json(['error' => 'signed_request_invalido'], 400);
        }

        $codigo = $servicio->registrar('borrado_de_datos', $user_id);

        return response()->json([
            'url'               => \App\Helpers\AdminApiPublicUrl::api('meta/borrado-de-datos/' . $codigo),
            'confirmation_code' => $codigo,
        ]);
    }

    /**
     * Estado de un pedido de borrado por su código de confirmación.
     *
     * @param  string  $codigo
     * @return JsonResponse
     */
    public function estado(string $codigo): JsonResponse
    {
        $filas = MetaBorrado::where('codigo', $codigo)->get();
        if ($filas->isEmpty()) {
            return response()->json(['error' => 'no_encontrado'], 404);
        }

        // Un pedido puede tener una fila por conexión (misma persona en varios comercios): estado agregado.
        $estados = $filas->pluck('estado')->all();
        if (in_array('fallido', $estados, true)) {
            $estado = 'fallido';
        } elseif (in_array('recibido', $estados, true)) {
            $estado = 'recibido';
        } elseif (in_array('hecho', $estados, true)) {
            $estado = 'hecho';
        } else {
            $estado = 'sin_conexion';
        }

        $ultima = $filas->max('updated_at');

        return response()->json([
            'confirmation_code' => $codigo,
            'estado'            => $estado,
            'actualizado_at'    => $ultima ? $ultima->toIso8601String() : null,
        ]);
    }

    /**
     * Desautorización: la persona quitó la app desde Facebook.
     *
     * @param  Request             $request
     * @param  MetaSignedRequest   $firma
     * @param  MetaBorradoService  $servicio
     * @return JsonResponse
     */
    public function desautorizar(Request $request, MetaSignedRequest $firma, MetaBorradoService $servicio): JsonResponse
    {
        $user_id = $this->user_id_firmado($request, $firma);
        if ($user_id === null) {
            return response()->json(['error' => 'signed_request_invalido'], 400);
        }

        $servicio->registrar('desautorizacion', $user_id);

        return response()->json(['ok' => true]);
    }

    /**
     * `user_id` del signed_request si la firma es válida; null si no.
     *
     * @param  Request            $request
     * @param  MetaSignedRequest  $firma
     * @return string|null
     */
    protected function user_id_firmado(Request $request, MetaSignedRequest $firma): ?string
    {
        // El secret sólo se lee de la configuración: nunca se loguea ni se devuelve.
        $payload = $firma->parse($request->input('signed_request'), trim((string) config('services.meta_clientes.app_secret')));

        if ($payload === null || ! isset($payload['user_id']) || ! is_scalar($payload['user_id']) || (string) $payload['user_id'] === '') {
            return null;
        }

        return (string) $payload['user_id'];
    }
}
