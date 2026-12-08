<?php

namespace App\Services;

use App\Exceptions\DeepSeekNoConfigurado;
use App\Exceptions\DeepSeekUrlInvalida;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Cliente ÚNICO de IA del admin: DeepSeek (misión producto-sin-anthropic, Lucas, 8/12/2026).
 *
 * Ningún componente de ComercioCity le habla a la API de Claude/Anthropic. Antes cada servicio del admin armaba su
 * propio cliente HTTP (URL escrita a mano, clave, headers, TLS, modelo) y por eso había una copia de todo eso en
 * cada archivo. Ahora hay UN lugar que sabe cómo se le habla a DeepSeek, y los servicios sólo piden "mandame esto
 * con el perfil Flash" o "con el perfil Pro".
 *
 * 🔴 EL ENDPOINT. DeepSeek publica un endpoint compatible con el formato de mensajes (`{base_url}/v1/messages`,
 * por defecto `https://api.deepseek.com/anthropic`): acepta system, tools con `input_schema`, bloques `tool_use`/
 * `tool_result` y de imagen, y devuelve `content` con bloques `text` (y `thinking` si razona). Se autentica con
 * `Authorization: Bearer <clave>`; ignora los headers `anthropic-*`, por eso no se mandan.
 *
 * 🔴 DOS PERFILES (los ids salen de `config/services.php`, nunca hardcodeados acá):
 *  - FLASH (`deepseek-flash`): rápido, ve imágenes, razonamiento apagado. Es el de casi todos los flujos.
 *  - PRO (`deepseek-v4-pro`): razona (thinking prendido) y NO ve imágenes (DeepSeek no avisa: contesta como si la
 *    foto no estuviera). Se usa sólo donde hay un análisis de texto largo y un error cuesta caro: el resumen de la
 *    llamada del closer. Con razonamiento, los tokens de pensar cuentan contra `max_tokens`, así que el perfil
 *    sube el techo (`max_tokens_pro`).
 *
 * 🔴 SIN CLAVE NO HAY OTRO PROVEEDOR. Sin `DEEPSEEK_API_KEY` se lanza `DeepSeekNoConfigurado` (o el llamador
 * chequea `disponible()` antes) y cada flujo sigue por su camino sin IA de siempre. Nunca hay un respaldo hacia otro
 * proveedor: el único respaldo que existe es Flash↔Pro dentro de DeepSeek (`RespaldoDeepSeek`).
 */
class DeepSeekClient
{
    /** Perfil rápido y con visión (`services.deepseek.model_flash`), razonamiento apagado. */
    const FLASH = 'flash';

    /** Perfil profundo (`services.deepseek.model_pro`), con razonamiento y sin visión. */
    const PRO = 'pro';

    /** Ruta del endpoint de mensajes, colgada de `services.deepseek.base_url`. */
    const RUTA_MESSAGES = '/v1/messages';

    /** Base del endpoint si `DEEPSEEK_BASE_URL` viene vacía. */
    const BASE_URL_POR_DEFECTO = 'https://api.deepseek.com/anthropic';

    /** URL de la lista de modelos si `DEEPSEEK_MODELS_URL` viene vacía (la usa el probador de claves). */
    const MODELS_URL_POR_DEFECTO = 'https://api.deepseek.com/models';

    /** Id del modelo Flash si `DEEPSEEK_MODEL_FLASH` viene vacío (el mismo de empresa-api y de config/ia_precios.php). */
    const MODELO_FLASH_POR_DEFECTO = 'deepseek-flash';

    /** Id del modelo Pro si `DEEPSEEK_MODEL_PRO` viene vacío (el mismo de empresa-api y de config/ia_precios.php). */
    const MODELO_PRO_POR_DEFECTO = 'deepseek-v4-pro';

    /** Techo de tokens del perfil Pro si la config no lo define (cubre el razonamiento más la respuesta). */
    const MAX_TOKENS_PRO_POR_DEFECTO = 8000;

    /** `budget_tokens` que acompaña al razonamiento prendido (DeepSeek lo ignora; el esquema que imita lo exige). */
    const BUDGET_PRO_POR_DEFECTO = 4000;

    /**
     * Clave de DeepSeek cargada en el `.env` del admin (vacía si no hay).
     *
     * @return string
     */
    public static function api_key(): string
    {
        return trim((string) config('services.deepseek.api_key'));
    }

    /**
     * ¿La IA del admin está configurada? (¿hay clave de DeepSeek?)
     *
     * @return bool
     */
    public static function disponible(): bool
    {
        return self::api_key() !== '';
    }

    /**
     * Devuelve la clave o lanza `DeepSeekNoConfigurado` si falta.
     *
     * @return string
     *
     * @throws DeepSeekNoConfigurado Si falta `DEEPSEEK_API_KEY`.
     */
    public static function exigir_clave(): string
    {
        $clave = self::api_key();

        if ($clave === '') {
            throw new DeepSeekNoConfigurado();
        }

        return $clave;
    }

    /**
     * Id del modelo de un perfil.
     *
     * @param string $perfil self::FLASH o self::PRO.
     *
     * @return string
     */
    public static function modelo(string $perfil): string
    {
        if ($perfil === self::PRO) {
            $modelo = trim((string) config('services.deepseek.model_pro'));

            return $modelo !== '' ? $modelo : self::MODELO_PRO_POR_DEFECTO;
        }

        $modelo = trim((string) config('services.deepseek.model_flash'));

        return $modelo !== '' ? $modelo : self::MODELO_FLASH_POR_DEFECTO;
    }

    /**
     * Bloque `thinking` de un perfil: Flash apagado, Pro prendido (con su `budget_tokens`).
     *
     * @param string $perfil self::FLASH o self::PRO.
     *
     * @return array<string, mixed>
     */
    public static function thinking(string $perfil): array
    {
        if ($perfil !== self::PRO) {
            return ['type' => 'disabled'];
        }

        $presupuesto = (int) config('services.deepseek.thinking_budget_tokens', self::BUDGET_PRO_POR_DEFECTO);

        return ['type' => 'enabled', 'budget_tokens' => max(1024, $presupuesto)];
    }

    /**
     * ¿La URL apunta a `anthropic.com` o a un subdominio suyo? Se mira el HOST parseado (no un pedazo del texto): sin
     * importar mayúsculas, puerto, punto final ni `usuario@` delante, y sin confundir a DeepSeek, cuyo camino
     * (`/anthropic`) sí contiene la palabra.
     *
     * @param string $url URL completa.
     *
     * @return bool
     */
    public static function es_host_de_anthropic(string $url): bool
    {
        /* Host en minúsculas y sin el punto final de un nombre absoluto (`api.anthropic.com.`). */
        $host = rtrim(strtolower((string) parse_url(trim($url), PHP_URL_HOST)), '.');

        return $host === 'anthropic.com' || substr($host, -14) === '.anthropic.com';
    }

    /**
     * ¿Es una URL `http(s)://` interpretable y de ASCII puro? Exige el esquema con `//` (sin importar mayúsculas), un
     * host no vacío que `parse_url` entienda, y ningún byte fuera de ASCII imprimible (sin control, espacios ni
     * barra invertida) en toda la URL.
     *
     * @param string $url URL a revisar (se recorta de espacios en los bordes, como hace el resto de la validación).
     *
     * @return bool
     */
    public static function es_url_http_ascii_valida(string $url): bool
    {
        $url = trim($url);

        /* Esquema http(s) con `//`, y sólo ASCII imprimible (0x21-0x7E): sin espacios, control, barra invertida ni bytes >= 0x80. */
        if (! preg_match('#^https?://[\x21-\x7E]+$#Di', $url) || strpos($url, '\\') !== false) {
            return false;
        }

        $host = parse_url($url, PHP_URL_HOST);

        return is_string($host) && $host !== '';
    }

    /**
     * Valida una URL de IA configurable: la devuelve tal cual o lanza `DeepSeekUrlInvalida` si apunta a Anthropic.
     * Es la ÚNICA validación: la reusan la base de mensajes, la URL de modelos y cualquier flujo que arme la suya.
     *
     * @param string $url      URL a validar.
     * @param string $variable Variable del `.env` de donde sale (para nombrarla en el error).
     *
     * @return string La misma URL.
     *
     * @throws DeepSeekUrlInvalida Si el host es `anthropic.com` o un subdominio.
     */
    public static function validar_url(string $url, string $variable): string
    {
        /* Lista estricta: sólo `http(s)://host` en ASCII puro. Una URL sin esquema, con una sola barra o con puntos
         * Unicode (`。`, `．`) hace que `parse_url` no encuentre host pero cURL igual resuelva a Anthropic. */
        if (! self::es_url_http_ascii_valida($url)) {
            throw new DeepSeekUrlInvalida('La URL de la IA es inválida: revisá ' . $variable . ' en el .env (tiene que ser una URL completa http(s) con el host en ASCII).');
        }

        if (self::es_host_de_anthropic($url)) {
            throw new DeepSeekUrlInvalida('La IA del admin no puede apuntar a Anthropic: revisá ' . $variable . ' en el .env (ComercioCity usa sólo DeepSeek).');
        }

        return $url;
    }

    /**
     * Base del endpoint de mensajes, validada (`DEEPSEEK_BASE_URL`, sin barra final).
     *
     * @return string
     *
     * @throws DeepSeekUrlInvalida Si apunta a Anthropic.
     */
    public static function base_url(): string
    {
        /* Una `DEEPSEEK_BASE_URL=` en blanco en el .env llega como '' (env() sólo usa el default cuando la variable no
         * existe) y daría una URL relativa: todas las llamadas fallarían. */
        $base = rtrim(trim((string) config('services.deepseek.base_url')), '/');

        if ($base === '') {
            $base = self::BASE_URL_POR_DEFECTO;
        }

        return self::validar_url($base, 'DEEPSEEK_BASE_URL');
    }

    /**
     * URL completa del endpoint de mensajes.
     *
     * @return string
     *
     * @throws DeepSeekUrlInvalida Si la base apunta a Anthropic.
     */
    public static function url_messages(): string
    {
        return self::base_url() . self::RUTA_MESSAGES;
    }

    /**
     * URL de la lista de modelos de DeepSeek, validada (`DEEPSEEK_MODELS_URL`; el probador de claves la usa).
     *
     * @return string
     *
     * @throws DeepSeekUrlInvalida Si apunta a Anthropic.
     */
    public static function url_modelos(): string
    {
        $url = trim((string) config('services.deepseek.models_url'));

        if ($url === '') {
            $url = self::MODELS_URL_POR_DEFECTO;
        }

        return self::validar_url($url, 'DEEPSEEK_MODELS_URL');
    }

    /**
     * Cabeceras de todo pedido a DeepSeek: la clave como Bearer y el tipo de contenido. Nada de `x-api-key` ni
     * `anthropic-*`.
     *
     * @return array<string, string>
     *
     * @throws DeepSeekNoConfigurado Si falta la clave (o `DeepSeekUrlInvalida` si la base apunta a Anthropic).
     */
    public static function cabeceras(): array
    {
        /* Que la clave no salga armada hacia una base que apunta a Anthropic (aunque el llamador arme su propia URL). */
        self::base_url();

        return [
            'Authorization' => 'Bearer ' . self::exigir_clave(),
            'content-type'  => 'application/json',
        ];
    }

    /**
     * ¿Se valida el certificado TLS de DeepSeek? Falso sólo en desarrollo.
     *
     * @return bool
     */
    public static function verify_ssl(): bool
    {
        return (bool) config('services.deepseek.verify_ssl', true);
    }

    /**
     * Ruta al cacert.pem (WAMP/Windows), o null si no hay.
     *
     * @return string|null
     */
    public static function ca_bundle()
    {
        $ruta = config('services.deepseek.ca_bundle');

        return is_string($ruta) && $ruta !== '' ? $ruta : null;
    }

    /**
     * Cliente HTTP listo para DeepSeek: cabeceras con la clave, timeout y TLS según el entorno.
     *
     * @param int      $timeout         Segundos máximos de la llamada.
     * @param int|null $connect_timeout Segundos máximos para conectar (opcional).
     *
     * @return PendingRequest
     *
     * @throws DeepSeekNoConfigurado Si falta la clave.
     */
    public static function http(int $timeout, ?int $connect_timeout = null): PendingRequest
    {
        /* Sin seguir redirecciones: la clave de DeepSeek no puede viajar a otro host (p. ej. Anthropic) por un `Location`. */
        $http = Http::withHeaders(self::cabeceras())->timeout($timeout)->withOptions(['allow_redirects' => false]);

        if ($connect_timeout !== null) {
            $http = $http->withOptions(['connect_timeout' => $connect_timeout]);
        }

        /* TLS según entorno (cacert para WAMP en Windows). */
        $ca_bundle = self::ca_bundle();
        if (! self::verify_ssl()) {
            $http = $http->withoutVerifying();
        } elseif ($ca_bundle !== null && is_file($ca_bundle)) {
            $http = $http->withOptions(['verify' => $ca_bundle]);
        }

        return $http;
    }

    /**
     * Arma el cuerpo de un pedido para un perfil: pone el modelo (si el llamador no fijó uno) y el razonamiento
     * del perfil (si no lo fijó), y en Pro sube `max_tokens` al techo que cubre el razonamiento.
     *
     * @param string               $perfil  self::FLASH o self::PRO.
     * @param array<string, mixed> $payload Cuerpo que armó el llamador (system, messages, max_tokens, tools...).
     *
     * @return array<string, mixed>
     */
    public static function cuerpo(string $perfil, array $payload): array
    {
        if (empty($payload['model'])) {
            $payload['model'] = self::modelo($perfil);
        }

        if (! isset($payload['thinking'])) {
            $payload['thinking'] = self::thinking($perfil);
        }

        if ($perfil === self::PRO) {
            $techo = (int) config('services.deepseek.max_tokens_pro', self::MAX_TOKENS_PRO_POR_DEFECTO);
            $payload['max_tokens'] = max((int) ($payload['max_tokens'] ?? 0), $techo);
        }

        return $payload;
    }

    /**
     * Manda un pedido a DeepSeek con su respaldo Flash↔Pro (`RespaldoDeepSeek`: sólo ante 408/429/5xx o corte de
     * red, y no cuando el pedido lleva imágenes o herramientas del proveedor).
     *
     * @param string                $perfil   self::FLASH o self::PRO.
     * @param array<string, mixed>  $payload  Cuerpo del pedido.
     * @param int                   $timeout  Segundos máximos de la llamada (incluye el reintento con el otro modelo).
     * @param string                $uso      Nombre del uso, para el log del respaldo.
     * @param RespaldoDeepSeek|null $respaldo Respaldo compartido por las vueltas de un mismo turno (opcional).
     *
     * @return Response
     *
     * @throws DeepSeekNoConfigurado               Si falta la clave.
     * @throws \Illuminate\Http\Client\ConnectionException Si la red falla (timeout, conexión).
     */
    public static function enviar(string $perfil, array $payload, int $timeout, string $uso, ?RespaldoDeepSeek $respaldo = null): Response
    {
        $http      = self::http($timeout);
        $respaldo  = $respaldo ?? new RespaldoDeepSeek($uso);

        return $respaldo->enviar($http, self::url_messages(), self::cuerpo($perfil, $payload), $timeout);
    }

    /**
     * Texto de una respuesta: concatena los bloques `text` y descarta los de `thinking` (el razonamiento no es la
     * respuesta, y un bloque de razonamiento puede traer llaves o corchetes que confunden a un extractor de JSON).
     *
     * @param mixed $cuerpo JSON decodificado de la respuesta (`$response->json()`).
     *
     * @return string
     */
    public static function texto_de($cuerpo): string
    {
        $texto = '';

        if (! is_array($cuerpo) || ! isset($cuerpo['content']) || ! is_array($cuerpo['content'])) {
            return $texto;
        }

        foreach ($cuerpo['content'] as $bloque) {
            if (is_array($bloque) && isset($bloque['text']) && is_string($bloque['text'])
                && (! isset($bloque['type']) || $bloque['type'] === 'text')) {
                $texto .= $bloque['text'];
            }
        }

        return $texto;
    }
}
