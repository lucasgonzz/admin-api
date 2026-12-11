<?php

namespace App\Services;

use App\Exceptions\DeepSeekUrlInvalida;
use Illuminate\Support\Facades\Http;

/**
 * Prueba una clave de API contra su proveedor SIN gastar tokens.
 *
 * Sirve para la plantilla .env del admin: antes de aplicarle una clave nueva a toda la flota (env-bulk)
 * y desde el botón "Probar" de la pantalla, se confirma que el proveedor la acepta. Hoy sólo se sabe
 * probar DEEPSEEK_API_KEY (un GET a la lista de modelos de DeepSeek, que no consume tokens); cualquier otra clave
 * —incluida la vieja ANTHROPIC_API_KEY: ComercioCity ya no le habla a Anthropic ni para probar una clave— devuelve
 * `no_soportada` sin salir a la red, y se agrega acá cuando haga falta.
 *
 * 🔴 La clave NUNCA aparece en el mensaje devuelto, en un log ni en una excepción que salga de acá:
 * viaja sólo en el header de la request. No se loguea ninguna cabecera ni el mensaje de las
 * excepciones de red (pueden traer la URL o fragmentos del pedido).
 *
 * Estados posibles:
 *  - valida          el proveedor la aceptó (HTTP 200).
 *  - rechazada       el proveedor la rechazó (HTTP 401/403): aplicarla rompería la IA de los clientes.
 *  - no_concluyente  no se pudo saber (timeout, red caída, 429, 5xx, otra respuesta): no prueba nada.
 *  - no_soportada    no hay prueba disponible para esa variable.
 *  - sin_valor       no hay valor para probar (la variable no existe o está vacía).
 */
class ProbadorDeClaves
{
    /**
     * Estados que devuelve probar() (y que reusan los controladores).
     */
    const VALIDA         = 'valida';
    const RECHAZADA      = 'rechazada';
    const NO_CONCLUYENTE = 'no_concluyente';
    const NO_SOPORTADA   = 'no_soportada';
    const SIN_VALOR      = 'sin_valor';

    /**
     * Endpoint de DeepSeek que lista los modelos (valida la clave y no consume tokens) si la config no lo define
     * (`services.deepseek.models_url`).
     *
     * @var string
     */
    const DEEPSEEK_URL_MODELOS = 'https://api.deepseek.com/models';

    /**
     * Variable de la plantilla .env que se sabe probar.
     *
     * @var string
     */
    const VARIABLE_SOPORTADA = 'DEEPSEEK_API_KEY';

    /**
     * Segundos de espera máxima por la respuesta del proveedor.
     *
     * @var int
     */
    const TIMEOUT_SEGUNDOS = 10;

    /**
     * Indica si hay una prueba disponible para esa variable.
     *
     * @param  string  $key  Nombre de la variable (ej: DEEPSEEK_API_KEY).
     * @return bool
     */
    public function es_soportada(string $key): bool
    {
        return strtoupper($key) === self::VARIABLE_SOPORTADA;
    }

    /**
     * Prueba el valor de una variable contra su proveedor.
     *
     * @param  string       $key    Nombre de la variable.
     * @param  string|null  $valor  Valor en claro a probar.
     * @return array{estado: string, mensaje: string, http: int|null}
     */
    public function probar(string $key, $valor): array
    {
        if (! $this->es_soportada($key)) {
            return $this->resultado(self::NO_SOPORTADA, 'No hay prueba disponible para ' . $key . '.', null);
        }

        if ($valor === null || trim((string) $valor) === '') {
            return $this->resultado(self::SIN_VALOR, $key . ' no tiene un valor cargado para probar.', null);
        }

        return $this->probar_deepseek((string) $valor);
    }

    /**
     * Prueba una clave de DeepSeek con un GET a la lista de modelos (no consume tokens).
     *
     * @param  string  $clave  Clave en claro (sólo viaja en el header Authorization: Bearer).
     * @return array{estado: string, mensaje: string, http: int|null}
     */
    private function probar_deepseek(string $clave): array
    {
        $http = Http::withHeaders([
            'Authorization' => 'Bearer ' . trim($clave),
        ])->timeout(self::TIMEOUT_SEGUNDOS)
            /* Sin seguir redirecciones: la clave no puede viajar a otro host por un `Location`. */
            ->withOptions(['allow_redirects' => false]);

        /* Configuración TLS según entorno (WAMP en Windows requiere cacert explícito). */
        if (! DeepSeekClient::verify_ssl()) {
            $http = $http->withoutVerifying();
        } elseif (DeepSeekClient::ca_bundle() !== null && is_file((string) DeepSeekClient::ca_bundle())) {
            $http = $http->withOptions(['verify' => DeepSeekClient::ca_bundle()]);
        }

        /* URL validada en DeepSeekClient: hacia Anthropic no se prueba nada (la clave no viaja a ningún lado). */
        try {
            $url = DeepSeekClient::url_modelos();
        } catch (DeepSeekUrlInvalida $e) {
            return $this->resultado(self::NO_SOPORTADA, 'No se probó la clave: ' . $e->getMessage(), null);
        }

        try {
            $respuesta = $http->get($url);
        } catch (\Throwable $e) {
            /* No se usa el mensaje de la excepción: no hace falta y no se arriesga a filtrar nada. */
            return $this->resultado(
                self::NO_CONCLUYENTE,
                'No se pudo conectar con DeepSeek para probar la clave. Reintentá en un momento.',
                null
            );
        }

        $codigo = $respuesta->status();

        if ($codigo === 200) {
            return $this->resultado(self::VALIDA, 'DeepSeek aceptó la clave.', $codigo);
        }

        if ($codigo === 401 || $codigo === 403) {
            return $this->resultado(self::RECHAZADA, 'DeepSeek rechazó la clave (HTTP ' . $codigo . '): no es válida o fue revocada.', $codigo);
        }

        return $this->resultado(
            self::NO_CONCLUYENTE,
            'DeepSeek respondió HTTP ' . $codigo . ' y no se pudo confirmar si la clave sirve.',
            $codigo
        );
    }

    /**
     * Arma el resultado con la forma fija que consumen los controladores y la SPA.
     *
     * @param  string    $estado
     * @param  string    $mensaje
     * @param  int|null  $http
     * @return array{estado: string, mensaje: string, http: int|null}
     */
    private function resultado(string $estado, string $mensaje, $http): array
    {
        return ['estado' => $estado, 'mensaje' => $mensaje, 'http' => $http];
    }
}
