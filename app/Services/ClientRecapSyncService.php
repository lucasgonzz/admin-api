<?php

namespace App\Services;

use App\Models\Client;
use App\Models\ClientRecap;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Empuja el estado del recap anual de un cliente a su empresa-api
 * (`PUT {base}/api/admin-sync/recap-anual`, contrato C2 de la misión recap-anual-link), para que el sistema sepa, sin
 * preguntarle nunca al admin, si tiene un recap sin ver y a qué link abrirlo.
 *
 * Molde: `ClientSessionLockSyncService`, con estas diferencias a propósito:
 *
 *  1. **Nunca lanza.** Todos los caminos terminan escribiendo `sync_status` y devolviendo, aun con una excepción inesperada.
 *  2. **Sin reintento HTTP** y con 10 s de espera: el reintento es el comando `recaps:sincronizar`, cada hora.
 *  3. **`synced_version` es la versión ENVIADA**, no la vigente: si el estado cambió mientras el pedido estaba en vuelo,
 *     el recap queda pendiente y el próximo push lleva lo nuevo. Sólo avanza (nunca retrocede).
 *  4. **Nada sensible en logs ni en mensajes:** ni la clave del cliente, ni el link, ni el cuerpo de la respuesta (podría
 *     reflejar lo que mandamos). El mensaje guardado sólo lleva el código HTTP y, de la respuesta, un código de error de una
 *     lista cerrada.
 */
class ClientRecapSyncService
{
    /** Todavía no se intentó (no se guarda: es el estado que se informa cuando `sync_status` es null). */
    const ESTADO_PENDIENTE = 'pendiente';

    /** El sistema del cliente confirmó con 2xx. */
    const ESTADO_SUCCESS = 'success';

    /** El sistema del cliente todavía no tiene la ruta (404/405): se completa solo cuando se actualice. */
    const ESTADO_VERSION_VIEJA = 'version_vieja';

    /** Falta URL, clave o `user_id` del cliente en el admin: lo resuelve una persona. */
    const ESTADO_FALTA_CONFIGURAR = 'falta_configurar';

    /** El cliente está inactivo: no se llama a nadie y no es un fallo. */
    const ESTADO_INACTIVO = 'inactivo';

    /** Caída, 5xx, 401, 409, 422 o cualquier respuesta inesperada. */
    const ESTADO_FAILED = 'failed';

    /** Segundos que se le espera al sistema del cliente. */
    const TIMEOUT_SEGUNDOS = 10;

    /** Códigos de error de la respuesta del cliente que se copian al mensaje (lista cerrada: el resto no se guarda). */
    const ERRORES_CONOCIDOS = ['dueno_no_resoluble', 'dueno_no_coincide', 'validacion'];

    /**
     * @var ClientEmpresaApiUrlResolver Resuelve la URL base del empresa-api del cliente.
     */
    protected $api_url_resolver;

    /**
     * @param ClientEmpresaApiUrlResolver|null $api_url_resolver Inyectable para tests.
     */
    public function __construct(?ClientEmpresaApiUrlResolver $api_url_resolver = null)
    {
        $this->api_url_resolver = $api_url_resolver === null ? new ClientEmpresaApiUrlResolver() : $api_url_resolver;
    }

    /**
     * Empuja el estado actual del recap a su cliente y persiste el desenlace.
     *
     * 🔴 No lanza NUNCA: lo que falle queda escrito en `sync_status` / `sync_message`.
     *
     * @param ClientRecap $recap Fila ya leída por quien llama (el job la lee al correr, no al despachar).
     *
     * @return array ['status' => string, 'message' => string|null, 'synced_at' => string|null]
     */
    public function sync(ClientRecap $recap)
    {
        try {
            return $this->empujar($recap);
        } catch (\Throwable $error) {
            // Sólo la clase del error: el mensaje podría traer la dirección o la clave.
            Log::warning('ClientRecapSyncService: error inesperado al empujar el recap.', [
                'recap_id' => $recap->id,
                'error'    => get_class($error),
            ]);

            return $this->registrar($recap, self::ESTADO_FAILED, 'Error inesperado al empujar el recap al sistema del cliente.');
        }
    }

    /**
     * Arma el cuerpo de C2 con el estado vigente del recap.
     *
     * @param ClientRecap $recap  Fila del recap.
     * @param Client      $client Cliente dueño (su `user_id` es el `owner_user_id`).
     *
     * @return array {owner_user_id, year, url, viewed_at, state_version}
     */
    public function build_payload(ClientRecap $recap, Client $client)
    {
        return [
            'owner_user_id' => (int) $client->user_id,
            'year'          => (int) $recap->year,
            'url'           => $recap->is_published() ? ClientRecap::public_url_for($recap->token) : null,
            'viewed_at'     => $recap->first_viewed_at === null ? null : $recap->first_viewed_at->toIso8601String(),
            'state_version' => (int) $recap->state_version,
        ];
    }

    /**
     * Hace el envío (las guardas, el PUT y el registro del desenlace). Puede lanzar: `sync()` lo atrapa.
     *
     * @param ClientRecap $recap Fila del recap.
     *
     * @return array
     */
    private function empujar(ClientRecap $recap)
    {
        $client = Client::find($recap->client_id);

        if ($client === null) {
            return $this->registrar($recap, self::ESTADO_FALTA_CONFIGURAR, 'El cliente de este recap ya no existe en el admin.');
        }

        // Corte 1: cliente inactivo. No es un fallo.
        if (! $client->is_active) {
            return $this->registrar($recap, self::ESTADO_INACTIVO, 'El cliente está inactivo: no se le empuja el recap.');
        }

        $url = $this->api_url_resolver->admin_sync_url($client, ClientEmpresaApiUrlResolver::RECAP_PATH);

        // Corte 2: sin dirección del sistema del cliente.
        if ($url === '') {
            return $this->registrar($recap, self::ESTADO_FALTA_CONFIGURAR, 'No hay una dirección válida del sistema de este cliente (ClientApi activa o api_url).');
        }

        // Corte 3: sin la clave que el sistema del cliente exige (ADMIN_API_INBOUND_KEY).
        if (empty($client->api_key)) {
            return $this->registrar($recap, self::ESTADO_FALTA_CONFIGURAR, 'El cliente no tiene api_key cargada en el admin.');
        }

        // Corte 4: sin el id del dueño no se puede decir de quién es el recap.
        if (empty($client->user_id)) {
            return $this->registrar($recap, self::ESTADO_FALTA_CONFIGURAR, 'El cliente no tiene user_id cargado en el admin.');
        }

        $payload = $this->build_payload($recap, $client);

        // Versión que se manda: es la que se marca como sincronizada si el cliente confirma.
        $version_enviada = $payload['state_version'];

        try {
            $respuesta = Http::withHeaders([
                    'X-Admin-Api-Key' => $client->api_key,
                    'Accept'          => 'application/json',
                ])
                ->timeout(self::TIMEOUT_SEGUNDOS)
                ->put($url, $payload);
        } catch (\Throwable $error) {
            // Caída, DNS o timeout: sin respuesta. Sólo la clase del error (el mensaje trae direcciones).
            Log::warning('ClientRecapSyncService: no se pudo contactar al sistema del cliente.', [
                'recap_id'  => $recap->id,
                'client_id' => $client->id,
                'error'     => get_class($error),
            ]);

            return $this->registrar($recap, self::ESTADO_FAILED, 'No se pudo contactar al sistema del cliente.');
        }

        if ($respuesta->successful()) {
            return $this->resolver_respuesta_2xx($recap, $respuesta->json(), $version_enviada);
        }

        $codigo = $respuesta->status();

        if ($codigo === 404 || $codigo === 405) {
            return $this->registrar(
                $recap,
                self::ESTADO_VERSION_VIEJA,
                'El sistema del cliente todavía no tiene el endpoint admin-sync/recap-anual (HTTP ' . $codigo . '). Se completa solo cuando se actualice.'
            );
        }

        $mensaje = 'El sistema del cliente respondió HTTP ' . $codigo . '.';
        if ($codigo === 401) {
            $mensaje .= ' Probablemente la api_key del cliente no coincide con su ADMIN_API_INBOUND_KEY.';
        }

        // Del cuerpo sólo se copia un código de error de la lista cerrada; nada más.
        $error_json = $respuesta->json('error');
        if (is_string($error_json) && in_array($error_json, self::ERRORES_CONOCIDOS, true)) {
            $mensaje .= ' (' . $error_json . ')';
        }

        return $this->registrar($recap, self::ESTADO_FAILED, $mensaje);
    }

    /**
     * Decide qué significa un 2xx.
     *
     * 🔴 Un 200 NO alcanza: el hosting compartido contesta su página genérica con HTTP 200 cuando está saturado (mismo pozo que
     * documentan `ClientAiPlanSyncService` y `ClientModelosIaSyncService`). Sólo `{"ok": true, "applied": true}` (los dos
     * booleanos de verdad, no textos) confirma el push y avanza `synced_version`.
     *
     *  - `ok:true, applied:false`: el sistema del cliente ya tiene una versión más nueva que la enviada. No se toca `synced_version`.
     *    Si la versión enviada sigue siendo la vigente en el admin, queda `failed` con un mensaje claro; si el admin ya tiene una más
     *    nueva, el push nuevo manda y su estado no se pisa.
     *  - cualquier otro 2xx (HTML, vacío, JSON sin esos campos): `failed`, y el recap sigue pendiente.
     *
     * @param ClientRecap $recap           Fila del recap.
     * @param mixed       $datos           Cuerpo decodificado (null si no era JSON).
     * @param int         $version_enviada Versión que se mandó.
     *
     * @return array
     */
    private function resolver_respuesta_2xx(ClientRecap $recap, $datos, $version_enviada)
    {
        $ok      = is_array($datos) && array_key_exists('ok', $datos) && $datos['ok'] === true;
        $applied = $ok && array_key_exists('applied', $datos) ? $datos['applied'] : null;

        if ($ok && $applied === true) {
            return $this->registrar($recap, self::ESTADO_SUCCESS, null, $version_enviada);
        }

        if ($ok && $applied === false) {
            $vigente = (int) DB::table('client_recaps')->where('id', $recap->id)->value('state_version');

            // El admin ya tiene una versión más nueva: su push (encolado o ya terminado) es el que cuenta, no se lo pisa.
            if ($vigente > $version_enviada) {
                $fila = DB::table('client_recaps')->where('id', $recap->id)->first(['sync_status', 'sync_message', 'synced_at']);

                return [
                    'status'    => $fila === null ? self::ESTADO_FAILED : $fila->sync_status,
                    'message'   => $fila === null ? null : $fila->sync_message,
                    'synced_at' => $fila === null || $fila->synced_at === null ? null : (string) $fila->synced_at,
                ];
            }

            return $this->registrar(
                $recap,
                self::ESTADO_FAILED,
                'El sistema del cliente tiene una versión más nueva de este recap que la enviada (applied:false). Revisá el estado de ese sistema.'
            );
        }

        return $this->registrar(
            $recap,
            self::ESTADO_FAILED,
            'El sistema del cliente contestó 2xx pero sin confirmar ({"ok":true,"applied":true}): puede ser la página genérica del hosting. El recap queda pendiente.'
        );
    }

    /**
     * Persiste el desenlace y lo devuelve.
     *
     * Sólo escribe las columnas de sincronización, con un UPDATE directo: no pisa `state_version` ni las vistas que otro
     * proceso haya tocado mientras tanto. `synced_version` y `synced_at` sólo se tocan con éxito, y `synced_version` sólo avanza.
     *
     * @param ClientRecap $recap           Fila del recap.
     * @param string      $estado          Uno de los estados.
     * @param string|null $mensaje         Motivo (no hay en success).
     * @param int|null    $version_enviada Versión confirmada por el cliente (sólo en success).
     *
     * @return array ['status' => string, 'message' => string|null, 'synced_at' => string|null]
     */
    private function registrar(ClientRecap $recap, $estado, $mensaje = null, $version_enviada = null)
    {
        $ahora = now();

        $cambios = [
            'sync_status'  => $estado,
            'sync_message' => $mensaje === null ? null : substr($mensaje, 0, 255),
            'updated_at'   => $ahora,
        ];

        if ($version_enviada !== null) {
            // GREATEST: un envío viejo que termina tarde no puede hacer retroceder una versión ya confirmada.
            $cambios['synced_version'] = DB::raw('GREATEST(synced_version, ' . (int) $version_enviada . ')');
            $cambios['synced_at']      = $ahora;
        }

        DB::table('client_recaps')->where('id', $recap->id)->update($cambios);

        return [
            'status'    => $estado,
            'message'   => $mensaje,
            'synced_at' => $version_enviada === null ? null : (string) $ahora,
        ];
    }
}
