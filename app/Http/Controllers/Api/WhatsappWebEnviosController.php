<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Admin;
use App\Services\WhatsappWeb\WhatsappWebColaService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Las tres rutas que usa el worker de WhatsApp Web de lucas-pc (misión diagnostico-whatsapp-auto, 13/12/2026; contrato C2 del PLAN):
 * `POST whatsapp-web-envios/reclamar`, `POST whatsapp-web-envios/{id}/resultado` y `POST whatsapp-web-envios/latido`.
 *
 * Sólo para un `Admin` con `es_agente` (`admin.solo_agente`: un humano recibe 404). La lógica vive en {@see WhatsappWebColaService}; acá sólo se
 * valida la FORMA del pedido y se traduce a HTTP. Los errores salen como `{message, code}` y NUNCA repiten el texto de las burbujas.
 */
class WhatsappWebEnviosController extends Controller
{
    /** @var WhatsappWebColaService Cola de envíos. */
    private $cola;

    /**
     * @param WhatsappWebColaService $cola Servicio de la cola.
     */
    public function __construct(WhatsappWebColaService $cola)
    {
        $this->cola = $cola;
    }

    /**
     * `POST reclamar`: el próximo envío vencido, o `{"envio": null}`.
     *
     * @param Request $request Pedido (`worker` 1 a 60 caracteres, `version` opcional).
     *
     * @return JsonResponse
     */
    public function reclamar(Request $request): JsonResponse
    {
        $worker = $this->leer_worker($request->input('worker'));
        if ($worker === null) {
            return $this->error(422, 'worker_invalido', 'El worker tiene que ser un texto de 1 a 60 caracteres.');
        }

        $usuario = $request->user();

        return response()->json(['envio' => $this->cola->reclamar($worker, $usuario instanceof Admin ? $usuario : null)]);
    }

    /**
     * `POST {id}/resultado`: lo que el worker hizo con un envío reclamado.
     *
     * @param Request $request Pedido (`lease_token`, `resultado`, `burbujas_enviadas`, `detalle`, `captura`).
     * @param int     $id      Id del envío.
     *
     * @return JsonResponse
     */
    public function resultado(Request $request, int $id): JsonResponse
    {
        $enviadas = $request->input('burbujas_enviadas');
        if (is_string($enviadas) && preg_match('/^-?\d+$/', $enviadas) === 1) {
            $enviadas = (int) $enviadas;
        }

        $respuesta = $this->cola->reportar($id, [
            'lease_token'       => $request->input('lease_token'),
            'resultado'         => is_string($request->input('resultado')) ? $request->input('resultado') : '',
            'burbujas_enviadas' => $enviadas,
            'detalle'           => $request->input('detalle'),
            'captura'           => $request->input('captura'),
        ]);

        return response()->json($respuesta['body'], $respuesta['status']);
    }

    /**
     * `POST latido`: «sigo vivo» y si WhatsApp Web sigue vinculado.
     *
     * @param Request $request Pedido (`worker`, `vinculado`, `version` y `detalle` opcionales).
     *
     * @return JsonResponse
     */
    public function latido(Request $request): JsonResponse
    {
        $worker = $this->leer_worker($request->input('worker'));
        if ($worker === null) {
            return $this->error(422, 'worker_invalido', 'El worker tiene que ser un texto de 1 a 60 caracteres.');
        }

        $vinculado = $request->input('vinculado');
        if (is_string($vinculado) && in_array(strtolower($vinculado), ['1', '0', 'true', 'false'], true)) {
            $vinculado = in_array(strtolower($vinculado), ['1', 'true'], true);
        } elseif (is_int($vinculado) && ($vinculado === 0 || $vinculado === 1)) {
            $vinculado = $vinculado === 1;
        }
        if (! is_bool($vinculado)) {
            return $this->error(422, 'vinculado_invalido', 'vinculado tiene que ser verdadero o falso.');
        }

        $version = $request->input('version');
        $detalle = $request->input('detalle');

        return response()->json($this->cola->latido([
            'worker'    => $worker,
            'vinculado' => $vinculado,
            'version'   => is_string($version) ? mb_substr($version, 0, 20) : null,
            'detalle'   => is_string($detalle) ? mb_substr($detalle, 0, 200) : null,
        ]));
    }

    /**
     * El nombre del worker si es válido (texto de 1 a 60 caracteres sin contar espacios de los bordes).
     *
     * @param mixed $valor Lo que mandó el pedido.
     *
     * @return string|null Null si no sirve.
     */
    private function leer_worker($valor): ?string
    {
        if (! is_string($valor)) {
            return null;
        }

        $limpio = trim($valor);

        return $limpio !== '' && mb_strlen($limpio) <= 60 ? $limpio : null;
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
