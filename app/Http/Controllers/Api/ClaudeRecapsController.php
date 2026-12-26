<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Client;
use App\Models\ClientRecap;
use App\Services\ClientRecapService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * Los recaps anuales publicados por link, desde `claude/*` (misión cruzada recap-anual-link, contrato C1):
 * publicar o reemplazar, ver el estado y dar de baja.
 *
 * Ninguna de las tres rutas manda mensajes a nadie. Publicar es lo único que hace público un contenido: por eso lleva dos
 * llaves contra publicar el recap de un negocio en el link de otro (`user_id` igual al del cliente del admin y título del HTML
 * con el nombre y el año) y no escribe NADA si alguna falla. La lógica vive en {@see ClientRecapService}.
 *
 * Errores: `{"error": código, "message": texto}` (401 lo da el middleware `claude.task.key`).
 */
class ClaudeRecapsController extends Controller
{
    /**
     * Publica o reemplaza el recap de un cliente y año (multipart).
     *
     * 201 al publicar (nuevo o tras una baja), 200 al reemplazar. Con `reiniciar_visto` vuelve a "no visto".
     *
     * @param Request            $request   Campos: archivo, nombre, user_id, cliente?, reiniciar_visto?.
     * @param ClientRecapService $service   Lógica del recap.
     * @param int                $client_id Cliente del admin.
     * @param int                $year      Año del recap.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function publicar(Request $request, ClientRecapService $service, $client_id, $year)
    {
        $client = Client::find((int) $client_id);

        if ($client === null) {
            return $this->error('cliente_no_encontrado', 'No existe un cliente con ese id.', 404);
        }

        $year = (int) $year;

        if ($year < ClientRecapService::YEAR_MIN || $year > ClientRecapService::YEAR_MAX) {
            return $this->error('validacion', 'El año tiene que estar entre ' . ClientRecapService::YEAR_MIN . ' y ' . ClientRecapService::YEAR_MAX . '.', 422);
        }

        // Validación del formulario (acá va en el backend: no hay frontend delante, es una operación interna).
        $validador = Validator::make($request->all(), [
            'archivo'         => 'required|file',
            'nombre'          => 'required|string|max:120',
            'user_id'         => 'required|integer',
            'cliente'         => 'nullable|string|max:190',
            'reiniciar_visto' => 'nullable|boolean',
        ]);

        if ($validador->fails()) {
            return $this->error('validacion', $validador->errors()->first(), 422);
        }

        // Primera llave: el negocio. Un cliente sin user_id cargado en el admin no coincide con nadie.
        if ($client->user_id === null || (int) $client->user_id !== (int) $request->input('user_id')) {
            return $this->error('negocio_no_coincide', 'El user_id no es el del cliente indicado en el admin.', 422);
        }

        /* Segunda mitad de la llave del negocio: dos clientes pueden compartir user_id (El Kiosco Verde y Feitoamao). Si viene `cliente`,
           tiene que nombrar al cliente de la URL; si no viene y el user_id está repetido, no se adivina: 422 negocio_ambiguo. */
        $cliente_declarado = $request->input('cliente');

        if ($cliente_declarado !== null) {
            if (! $service->client_matches($client, $cliente_declarado)) {
                return $this->error('negocio_no_coincide', 'El texto de `cliente` no es el nombre, la razón social ni el slug del cliente de la URL.', 422);
            }
        } elseif ($service->shares_user_id($client)) {
            return $this->error('negocio_ambiguo', 'Otro cliente del admin tiene el mismo user_id: mandá `cliente` con el nombre, la razón social o el slug del cliente de la URL.', 422);
        }

        $html = file_get_contents($request->file('archivo')->getRealPath());

        if ($html === false) {
            return $this->error('validacion', 'No se pudo leer el archivo.', 422);
        }

        $nombre   = (string) $request->input('nombre');
        $problema = $service->validate_html($html, $nombre, $year);

        if ($problema !== null) {
            return $this->error($problema['error'], $problema['message'], 422);
        }

        list($recap, $creado) = $service->publish($client, $year, $nombre, $html, $request->boolean('reiniciar_visto'));

        return response()->json(['recap' => $service->recap_as_array($recap, $client->user_id)], $creado ? 201 : 200);
    }

    /**
     * Lista los recaps (todos, o filtrados por cliente y/o año), por año descendente y id.
     *
     * @param Request            $request Query: client_id?, year?.
     * @param ClientRecapService $service Lógica del recap.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function listar(Request $request, ClientRecapService $service)
    {
        $validador = Validator::make($request->query(), [
            'client_id' => 'nullable|integer|min:1',
            'year'      => 'nullable|integer|min:1',
        ]);

        if ($validador->fails()) {
            return $this->error('validacion', $validador->errors()->first(), 422);
        }

        $query = ClientRecap::query();

        if ($request->query('client_id') !== null && $request->query('client_id') !== '') {
            $query->where('client_id', (int) $request->query('client_id'));
        }

        if ($request->query('year') !== null && $request->query('year') !== '') {
            $query->where('year', (int) $request->query('year'));
        }

        $recaps = $query->orderByDesc('year')->orderBy('id')->get();

        // Los user_id de los clientes, de una sola consulta.
        $user_ids = Client::whereIn('id', $recaps->pluck('client_id')->unique()->all())->pluck('user_id', 'id');

        $lista = [];

        foreach ($recaps as $recap) {
            $lista[] = $service->recap_as_array($recap, $user_ids->get($recap->client_id));
        }

        return response()->json(['recaps' => $lista]);
    }

    /**
     * Da de baja el recap de un cliente y año (idempotente).
     *
     * @param ClientRecapService $service   Lógica del recap.
     * @param int                $client_id Cliente del admin.
     * @param int                $year      Año.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function dar_de_baja(ClientRecapService $service, $client_id, $year)
    {
        $client = Client::find((int) $client_id);

        if ($client === null) {
            return $this->error('cliente_no_encontrado', 'No existe un cliente con ese id.', 404);
        }

        $recap = $service->unpublish($client, (int) $year);

        if ($recap === null) {
            return $this->error('recap_no_encontrado', 'Ese cliente no tiene un recap de ese año.', 404);
        }

        return response()->json(['recap' => $service->recap_as_array($recap, $client->user_id)]);
    }

    /**
     * Respuesta de error con la forma del contrato C1.
     *
     * @param string $codigo  Código de error.
     * @param string $mensaje Texto para quien opera.
     * @param int    $status  HTTP.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    private function error($codigo, $mensaje, $status)
    {
        return response()->json(['error' => $codigo, 'message' => $mensaje], $status);
    }
}
