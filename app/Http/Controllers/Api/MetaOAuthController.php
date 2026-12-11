<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\MetaOAuthService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Conectar y callback de la conexión de Meta de los clientes (misión meta-conexion-clientes, contrato C2).
 *
 * Públicas: pega el NAVEGADOR del dueño (no hay sesión ni header posible). Lo que las protege es que el destino
 * sale de `client_apis` y no de la request. Todas las respuestas llevan `Cache-Control: no-store, private` y
 * `Referrer-Policy: no-referrer` (el `code` y el `state` viajan en la URL).
 */
class MetaOAuthController extends Controller
{
    /**
     * Valida el state y redirige al diálogo de Login for Business, o 422/503 con una página corta.
     *
     * @param  Request           $request
     * @param  MetaOAuthService  $meta
     * @return Response
     */
    public function conectar(Request $request, MetaOAuthService $meta): Response
    {
        if (! $meta->is_configured()) {
            return $this->privada(response($this->pagina('Conexión no disponible', 'La conexión con Meta todavía no está configurada. Probá de nuevo más tarde.'), 503, ['Content-Type' => 'text/html; charset=UTF-8']));
        }

        $state = $request->query('state');
        $state = is_string($state) ? $state : '';

        if ($meta->resolve_state($state) === null) {
            return $this->rechazo();
        }

        return $this->privada(response('', 302, ['Location' => $meta->build_dialog_url($state)]));
    }

    /**
     * Recibe a Meta, canjea el code y devuelve al navegador al ERP del cliente.
     *
     * @param  Request           $request
     * @param  MetaOAuthService  $meta
     * @return Response
     */
    public function callback(Request $request, MetaOAuthService $meta): Response
    {
        $destino = $meta->handle_callback($request->query());

        if ($destino === null) {
            return $this->rechazo();
        }

        return $this->privada(response('', 302, ['Location' => $destino]));
    }

    /**
     * 422 HTML sin Location: el state o el host no sirven.
     *
     * @return Response
     */
    protected function rechazo(): Response
    {
        return $this->privada(response(
            $this->pagina('No pudimos completar la conexión', 'El enlace no es válido o ya venció. Volvé a tu sistema e intentá conectar de nuevo.'),
            422,
            ['Content-Type' => 'text/html; charset=UTF-8']
        ));
    }

    /**
     * Agrega las cabeceras de privacidad a la respuesta.
     *
     * @param  Response  $response
     * @return Response
     */
    protected function privada(Response $response): Response
    {
        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('Referrer-Policy', 'no-referrer');

        return $response;
    }

    /**
     * Página de error genérica (el detalle va al log, no al navegador).
     *
     * @param  string  $titulo
     * @param  string  $texto
     * @return string
     */
    protected function pagina(string $titulo, string $texto): string
    {
        return '<!DOCTYPE html><html lang="es"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<meta name="referrer" content="no-referrer">'
            . '<title>' . e($titulo) . '</title></head>'
            . '<body style="font-family:sans-serif;max-width:480px;margin:15vh auto;padding:0 16px;text-align:center">'
            . '<h1 style="font-size:1.3rem">' . e($titulo) . '</h1><p>' . e($texto) . '</p>'
            . '</body></html>';
    }
}
