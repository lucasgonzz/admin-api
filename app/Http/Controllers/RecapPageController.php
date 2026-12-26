<?php

namespace App\Http\Controllers;

use App\Models\ClientRecap;
use App\Services\ClientRecapService;
use Illuminate\Http\Request;

/**
 * La página pública del recap anual (misión cruzada recap-anual-link, contrato C4):
 *
 *   GET  /recap/{token}         el recap, sin iniciar sesión (el código largo del link es la única credencial)
 *   POST /recap/{token}/visto   el aviso de que alguien lo empezó (204)
 *   GET  /recap-portada         la imagen de vista previa para WhatsApp y compañía
 *
 * Las rutas están fuera del grupo `web` (sin sesión, sin cookies, sin CSRF) y con tope de pedidos. Todo lo que no es un código
 * vigente da el MISMO 404 (cuerpo y cabeceras idénticos): inexistente, mal formado, dado de baja, con otra mayúscula o con el
 * archivo faltante. Los robots de vista previa reciben una página mínima y nunca los datos del recap.
 */
class RecapPageController extends Controller
{
    /**
     * Agentes de los robots de vista previa. `WhatsApp/` va anclado al principio (un navegador que lo trae en el medio no es un robot).
     *
     * @var string
     */
    const PATRON_DE_ROBOTS = '~^WhatsApp/|facebookexternalhit|Facebot|Twitterbot|TelegramBot|Slackbot|LinkedInBot|Discordbot|Googlebot|bingbot~i';

    /**
     * Sirve el recap (o la vista previa al robot, o el 404 uniforme).
     *
     * `?prueba=1` no inserta el aviso de visto: es para revisar el recap sin marcarlo visto. Un GET nunca cuenta como vista.
     *
     * @param Request            $request Pedido.
     * @param ClientRecapService $service Lógica del recap.
     * @param string             $token   Código del link.
     *
     * @return \Illuminate\Http\Response
     */
    public function show(Request $request, ClientRecapService $service, $token)
    {
        $recap = $service->find_by_token($token);

        // Código que no vale, o archivo faltante: el mismo 404 en todos los casos (también para los robots).
        if ($recap === null || ! $service->file_exists($recap)) {
            return $this->no_disponible();
        }

        if ($this->es_robot((string) $request->userAgent())) {
            return $this->con_cabeceras(response($service->preview_page($recap), 200, ['Content-Type' => 'text/html; charset=UTF-8']));
        }

        $pagina = $service->build_page($recap, $request->query('prueba') === '1');

        if ($pagina === null) {
            return $this->no_disponible();
        }

        $origen = ClientRecap::public_origin();

        // Política de seguridad de la página: el recap es contenido de un tercero y el `sandbox` (sin allow-same-origin) le quita
        // el origen del panel. `connect-src` lleva el origen explícito y no 'self': con el origen opaco del sandbox, 'self' no vale.
        $politica = "default-src 'none'; script-src 'unsafe-inline'; style-src 'unsafe-inline'; img-src data: blob:; font-src data:; "
            . "media-src data: blob:; connect-src " . $origen . "; base-uri 'none'; form-action 'none'; frame-ancestors 'none'; "
            . 'sandbox allow-scripts allow-popups allow-popups-to-escape-sandbox allow-downloads';

        $respuesta = response($pagina, 200, ['Content-Type' => 'text/html; charset=UTF-8']);
        $respuesta->headers->set('Content-Security-Policy', $politica);

        return $this->con_cabeceras($respuesta);
    }

    /**
     * Registra que alguien empezó el recap. 204 sin cuerpo; 404 uniforme si el código no vale.
     *
     * @param ClientRecapService $service Lógica del recap.
     * @param string             $token   Código del link.
     *
     * @return \Illuminate\Http\Response
     */
    public function visto(ClientRecapService $service, $token)
    {
        $recap = $service->find_by_token($token);

        if ($recap === null) {
            return $this->no_disponible();
        }

        $service->register_view($recap);

        return $this->con_cabeceras(response('', 204));
    }

    /**
     * La imagen de vista previa (JPEG 1200x630), cacheable un día. Sin cookies.
     *
     * @return \Symfony\Component\HttpFoundation\Response
     */
    public function portada()
    {
        $ruta = resource_path('recap/portada.jpg');

        if (! is_file($ruta)) {
            return $this->no_disponible();
        }

        $respuesta = response()->file($ruta, ['Content-Type' => 'image/jpeg']);
        $respuesta->headers->set('Cache-Control', 'public, max-age=86400');
        $respuesta->headers->set('X-Content-Type-Options', 'nosniff');

        return $respuesta;
    }

    /**
     * El 404 uniforme: siempre la misma página y las mismas cabeceras.
     *
     * @return \Illuminate\Http\Response
     */
    private function no_disponible()
    {
        return $this->con_cabeceras(response(view('recap.no-disponible')->render(), 404, ['Content-Type' => 'text/html; charset=UTF-8']));
    }

    /**
     * Cabeceras de toda respuesta de `/recap/*`: nada se guarda, nada se indexa, sin referrer, sin adivinar el tipo.
     *
     * @param \Illuminate\Http\Response $respuesta Respuesta a completar.
     *
     * @return \Illuminate\Http\Response
     */
    private function con_cabeceras($respuesta)
    {
        $respuesta->headers->set('Cache-Control', 'no-store, private');
        $respuesta->headers->set('Referrer-Policy', 'no-referrer');
        $respuesta->headers->set('X-Robots-Tag', 'noindex, nofollow, noarchive');
        $respuesta->headers->set('X-Content-Type-Options', 'nosniff');

        return $respuesta;
    }

    /**
     * Si el agente es un robot de vista previa.
     *
     * @param string $agente Cabecera User-Agent.
     *
     * @return bool
     */
    private function es_robot($agente)
    {
        return preg_match(self::PATRON_DE_ROBOTS, $agente) === 1;
    }
}
