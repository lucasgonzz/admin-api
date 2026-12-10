<?php

namespace App\Services;

use App\Models\Client;
use App\Models\ClientApi;
use App\Models\MetaConexion;
use Carbon\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Tramo del admin de la conexión de Meta de los clientes (misión meta-conexion-clientes, 10/12/2026).
 *
 * Reusa del relay de Mercado Pago/Libre el parseo del `state` (`<64 alfanuméricos>_<host del ERP>`) y las
 * defensas contra open-redirect (`host_of`, `is_safe_base`), pero a diferencia de ellos el admin SÍ canjea el
 * `code`: el app secret vive sólo acá y ningún ERP lo tiene.
 *
 * Flujo: `build_dialog_url()` arma el diálogo de Login for Business; `handle_callback()` canjea el code, consulta
 * `debug_token` y `/me`, guarda el token CIFRADO con un ticket de un solo uso (sólo su sha256) y devuelve la URL
 * del ERP a la que volver. El ERP retira el token con `MetaCanjeController`.
 *
 * 🔴 El destino NUNCA sale de la request: el host del state se busca en `client_apis` (no en `demos`: no tienen
 * `inbound_api_key` con la que canjear). Ni el code, ni el token, ni el secret se loguean ni viajan por el navegador.
 */
class MetaOAuthService extends MercadoPagoOAuthRelayService
{
    /** Ruta WEB fija del ERP a la que vuelve el navegador (contrato C3). */
    const ERP_CALLBACK_PATH = '/platform-connector/meta/callback';

    /** Prefijo de los mensajes de log. */
    const LOG_TAG = '[META_OAUTH]';

    /** Timeout (segundos) de cada pedido a Graph. */
    const GRAPH_TIMEOUT = 15;

    /**
     * Lee la configuración de Meta del admin.
     *
     * @param  string  $clave  Clave dentro de `services.meta_clientes`.
     * @return string  Texto recortado ('' si no está).
     */
    protected function config_value(string $clave): string
    {
        return trim((string) config('services.meta_clientes.' . $clave));
    }

    /**
     * ¿Están cargados app_id, config_id y secret? Sin alguno de los tres no se puede conectar.
     *
     * @return bool
     */
    public function is_configured(): bool
    {
        return $this->config_value('app_id') !== ''
            && $this->config_value('login_config_id') !== ''
            && $this->config_value('app_secret') !== '';
    }

    /**
     * Resuelve el state a su frente (ClientApi) SÓLO contra `client_apis` (nunca `demos`).
     *
     * Compara el host exacto: el `LIKE` sólo preselecciona filas y después se filtra con `host_of()`.
     *
     * @param  string  $state  Valor crudo de la query.
     * @return array{random: string, host: string, client_api: ClientApi, base_url: string}|null  null si no sirve.
     */
    public function resolve_state(string $state): ?array
    {
        $parsed = $this->parse_state($state);
        if ($parsed === null) {
            Log::warning(static::LOG_TAG . ' state con formato inválido.', [
                'state_largo' => strlen($state),
                'host_crudo'  => $this->sanitize_for_log($this->raw_host_of($state)),
            ]);

            return null;
        }

        $resolver = app(ClientEmpresaApiUrlResolver::class);
        $host     = $parsed['host'];

        $client_apis = ClientApi::where('url', 'like', '%' . $host . '%')->orderBy('id')->get();
        foreach ($client_apis as $client_api) {
            if ($this->host_of((string) $client_api->url) !== $host) {
                continue;
            }

            $base_url = $resolver->normalize_api_base_url($client_api->url, $client_api->hosting_type ?? 'shared_hosting');
            if ($this->is_safe_base($base_url, $host)) {
                return [
                    'random'     => $parsed['random'],
                    'host'       => $host,
                    'client_api' => $client_api,
                    'base_url'   => $base_url,
                ];
            }
        }

        Log::warning(static::LOG_TAG . ' host no registrado en client_apis.', ['host' => $host]);

        return null;
    }

    /**
     * URL del diálogo de Login for Business con la configuración del admin.
     *
     * @param  string  $state  El state tal cual vino (se devuelve idéntico a Meta).
     * @return string
     */
    public function build_dialog_url(string $state): string
    {
        $query = http_build_query([
            'client_id'                      => $this->config_value('app_id'),
            'config_id'                      => $this->config_value('login_config_id'),
            'redirect_uri'                   => $this->config_value('redirect_uri'),
            'state'                          => $state,
            'response_type'                  => 'code',
            'override_default_response_type' => 'true',
        ], '', '&', PHP_QUERY_RFC3986);

        return 'https://www.facebook.com/' . $this->graph_version() . '/dialog/oauth?' . $query;
    }

    /**
     * Versión de Graph configurada.
     *
     * @return string
     */
    public function graph_version(): string
    {
        $version = $this->config_value('graph_version');

        return $version !== '' ? $version : 'v24.0';
    }

    /**
     * Resuelve el callback de Meta: devuelve la URL del ERP a la que volver (con `ticket` o con `error`).
     *
     * @param  array  $query  Query del callback (`code`, `state`, `error`, `error_description`).
     * @return string|null  URL absoluta, o null si el state/host no sirven (→ 422).
     */
    public function handle_callback(array $query): ?string
    {
        $state    = isset($query['state']) && is_string($query['state']) ? $query['state'] : '';
        $resuelto = $this->resolve_state($state);
        if ($resuelto === null) {
            return null;
        }

        $random   = $resuelto['random'];
        $base_url = $resuelto['base_url'];

        // El dueño canceló (o Meta devolvió un error): se reenvía al ERP sin tocar Graph.
        if ($this->forwardable($query, 'error')) {
            $extra = ['error' => $this->error_code($query['error'])];
            if ($this->forwardable($query, 'error_description')) {
                $extra['error_description'] = $query['error_description'];
            }

            return $this->erp_url($base_url, $random, $extra);
        }

        $client_api = $resuelto['client_api'];
        $client     = Client::find($client_api->client_id);

        // Sin credencial de entrada no se podría canjear el ticket después: se corta antes de pedir nada a Graph.
        if (! $client || trim((string) $client->inbound_api_key) === '') {
            return $this->erp_url($base_url, $random, ['error' => 'cliente_sin_credencial']);
        }

        $code = isset($query['code']) && is_string($query['code']) ? $query['code'] : '';
        if ($code === '' || strlen($code) > self::PARAM_MAX_LENGTH) {
            return $this->erp_url($base_url, $random, ['error' => 'canje_fallido']);
        }

        $datos = $this->exchange_code($code);
        if ($datos === null) {
            return $this->erp_url($base_url, $random, ['error' => 'canje_fallido']);
        }

        $ticket = Str::random(64);

        $conexion = new MetaConexion();
        $conexion->client_id             = $client->id;
        $conexion->client_api_id         = $client_api->id;
        $conexion->host                  = $resuelto['host'];
        $conexion->meta_user_id          = $datos['meta_user_id'];
        $conexion->meta_user_id_alterno  = $datos['meta_user_id_alterno'];
        $conexion->meta_user_name        = $datos['meta_user_name'];
        $conexion->tipo_token            = $datos['tipo_token'];
        $conexion->token_expira_at       = $datos['token_expira_at'];
        $conexion->scopes                = $datos['scopes'];
        $conexion->access_token_temporal = $datos['access_token'];
        $conexion->ticket_hash           = hash('sha256', $ticket);
        $conexion->ticket_expira_at      = now()->addMinutes($this->ticket_ttl_minutes());
        $conexion->estado                = 'pendiente_canje';
        $conexion->save();

        return $this->erp_url($base_url, $random, ['ticket' => $ticket]);
    }

    /**
     * Minutos de vida del ticket.
     *
     * @return int
     */
    public function ticket_ttl_minutes(): int
    {
        $minutos = (int) config('services.meta_clientes.ticket_ttl_minutes', 10);

        return $minutos > 0 ? $minutos : 10;
    }

    /**
     * Canjea el code por el token y lo describe con `debug_token` y `/me`.
     *
     * 🔴 El secret viaja en el CUERPO del POST (no en la URL, que Guzzle copia en sus excepciones) y de las
     * excepciones o respuestas de error no se loguea nada más que el estado HTTP.
     *
     * @param  string  $code
     * @return array|null  Datos de la conexión, o null si algún paso falló.
     */
    protected function exchange_code(string $code): ?array
    {
        $base   = 'https://graph.facebook.com/' . $this->graph_version();
        $app_id = $this->config_value('app_id');
        $secret = $this->config_value('app_secret');

        try {
            $token_response = Http::asForm()->timeout(self::GRAPH_TIMEOUT)
                ->withOptions(['allow_redirects' => false])
                ->post($base . '/oauth/access_token', [
                    'client_id'     => $app_id,
                    'client_secret' => $secret,
                    'redirect_uri'  => $this->config_value('redirect_uri'),
                    'code'          => $code,
                ]);

            $token = $token_response->successful() ? $token_response->json('access_token') : null;
            if (! is_string($token) || $token === '') {
                Log::warning(static::LOG_TAG . ' Graph no canjeó el code.', ['status' => $token_response->status()]);

                return null;
            }

            $debug_response = Http::acceptJson()->timeout(self::GRAPH_TIMEOUT)
                ->withOptions(['allow_redirects' => false])
                ->withToken($app_id . '|' . $secret)
                ->get($base . '/debug_token', ['input_token' => $token]);

            $debug = $debug_response->successful() ? $debug_response->json('data') : null;
            if (! is_array($debug)) {
                Log::warning(static::LOG_TAG . ' Graph no respondió debug_token.', ['status' => $debug_response->status()]);

                return null;
            }

            $me_response = Http::acceptJson()->timeout(self::GRAPH_TIMEOUT)
                ->withOptions(['allow_redirects' => false])
                ->withToken($token)
                ->get($base . '/me', ['fields' => 'id,name']);

            $me_id = $me_response->successful() ? $me_response->json('id') : null;
            if (! is_scalar($me_id) || (string) $me_id === '') {
                Log::warning(static::LOG_TAG . ' Graph no respondió /me.', ['status' => $me_response->status()]);

                return null;
            }
        } catch (\Throwable $e) {
            // Sin el mensaje: Guzzle repite la URL y el cuerpo del pedido.
            Log::warning(static::LOG_TAG . ' no se pudo hablar con Graph.', ['excepcion' => get_class($e)]);

            return null;
        }

        $meta_user_id = (string) $me_id;
        $debug_user   = isset($debug['user_id']) && is_scalar($debug['user_id']) ? (string) $debug['user_id'] : '';
        $expira       = isset($debug['expires_at']) ? (int) $debug['expires_at'] : 0;
        $scopes       = isset($debug['scopes']) && is_array($debug['scopes']) ? array_values($debug['scopes']) : [];
        $tipo         = isset($debug['type']) && is_string($debug['type']) ? strtoupper(substr($debug['type'], 0, 20)) : null;
        $nombre       = $me_response->json('name');

        return [
            'access_token'         => $token,
            'meta_user_id'         => $meta_user_id,
            // Meta avisa el borrado con el id de la persona: si difiere del de /me se guarda para encontrar la fila.
            'meta_user_id_alterno' => ($debug_user !== '' && $debug_user !== $meta_user_id) ? substr($debug_user, 0, 60) : null,
            'meta_user_name'       => is_string($nombre) ? substr($nombre, 0, 120) : null,
            'tipo_token'           => $tipo,
            // expires_at = 0 es "no vence" (usuario del sistema).
            'token_expira_at'      => $expira > 0 ? Carbon::createFromTimestamp($expira) : null,
            'scopes'               => $scopes,
        ];
    }

    /**
     * URL de retorno al ERP: base registrada + ruta fija + state (sólo el aleatorio) + los extras permitidos.
     *
     * @param  string  $base_url  Base ya resuelta contra `client_apis`.
     * @param  string  $random    Los 64 alfanuméricos del state.
     * @param  array   $extra     `ticket` o `error` (+ `error_description`).
     * @return string
     */
    protected function erp_url(string $base_url, string $random, array $extra): string
    {
        $params = array_merge(['state' => $random], $extra);

        return rtrim($base_url, '/') . static::ERP_CALLBACK_PATH . '?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * Código de error apto para viajar al ERP: sólo minúsculas y guion bajo, acotado; lo raro cuenta como cancelado.
     *
     * @param  string  $error
     * @return string
     */
    protected function error_code(string $error): string
    {
        return preg_match('/^[a-z_]{1,40}$/', $error) ? $error : 'access_denied';
    }
}
