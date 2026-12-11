<?php

namespace App\Services;

use App\Exceptions\DeepSeekNoConfigurado;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Log;

/**
 * Proveedor de IA del agente de WhatsApp de los leads (`LeadAiService`): DeepSeek, el único.
 *
 * Misión leads-agente-deepseek (16/10/2026) pasó el agente a DeepSeek con clave propia y dejó a Claude como camino
 * alternativo. Misión producto-sin-anthropic (8/12/2026, pedido de Lucas): ningún componente de ComercioCity le
 * habla a Anthropic, así que acá ya NO hay dos proveedores. Esta clase sigue existiendo porque `LeadAiService`,
 * `LeadCompromisoIaService` y `LeadReminderComposer` le preguntan la URL, la clave, el modelo y el cuerpo de cada
 * llamada, y no se enteran de más: les alcanza con que la respuesta salga de acá.
 *
 * 🔴 `LEAD_AI_PROVEEDOR` YA NO ELIGE NADA. Un `.env` viejo con `LEAD_AI_PROVEEDOR=anthropic` se IGNORA: el agente
 * corre DeepSeek igual y se deja un warning en el log (uno por proceso) para que se vea que ese interruptor quedó
 * suelto. Tirar abajo el agente de leads por una variable vieja sería peor que ignorarla.
 *
 * 🔴 SIN CLAVE DE DEEPSEEK NO HAY OTRO PROVEEDOR. Antes, sin `DEEPSEEK_API_KEY` el agente se quedaba en Claude. Ahora
 * `api_key()` devuelve '' y quien manda la llamada (`LeadAiService::generate_suggestion()`, las llamadas directas)
 * falla claro con `DeepSeekNoConfigurado` —el texto nombra la variable que falta— y no sale ningún pedido.
 *
 * 🔴 LA ÚNICA DIFERENCIA DE PAYLOAD ES `thinking`. DeepSeek trae el razonamiento prendido por defecto y hay que decirle
 * explícitamente que no: `cuerpo()` suma `thinking: disabled` (ver el porqué en ese método).
 */
class LeadAiProveedor
{
    /** Nombre del proveedor del agente de leads (se registra en `ai_token_usages.proveedor`). */
    const DEEPSEEK = 'deepseek';

    /** Modelo de DeepSeek si `DEEPSEEK_MODEL_LEADS` viene vacío. */
    const MODELO_DEEPSEEK_POR_DEFECTO = 'deepseek-flash';

    /** Razonamiento de DeepSeek en el agente de leads: apagado (ver cuerpo()). */
    const THINKING = 'disabled';

    /**
     * Se emitió ya el aviso de "LEAD_AI_PROVEEDOR se ignora" en este proceso.
     *
     * @var bool
     */
    private static $aviso_emitido = false;

    /**
     * Vuelve a armar el aviso de "LEAD_AI_PROVEEDOR se ignora" (para los tests: es uno por proceso).
     *
     * @return void
     */
    public static function reiniciar_avisos(): void
    {
        self::$aviso_emitido = false;
    }

    /**
     * ¿El agente de leads corre contra DeepSeek? Siempre: no hay otro proveedor.
     *
     * Si el `.env` todavía pide otro proveedor (`LEAD_AI_PROVEEDOR=anthropic`), lo ignora y deja UN warning por
     * proceso. La existencia de la clave no cambia la respuesta: sin clave el agente falla claro (ver `api_key()`).
     *
     * @return bool
     */
    public static function es_deepseek(): bool
    {
        $configurado = strtolower(trim((string) config('services.lead_ai.proveedor', self::DEEPSEEK)));

        if ($configurado !== '' && $configurado !== self::DEEPSEEK && ! self::$aviso_emitido) {
            self::$aviso_emitido = true;

            Log::warning('LeadAiProveedor: LEAD_AI_PROVEEDOR pide otro proveedor y se IGNORA; el agente de leads corre sólo con DeepSeek.', [
                'configurado' => $configurado,
                'efectivo'    => self::DEEPSEEK,
            ]);
        }

        return true;
    }

    /**
     * Nombre del proveedor que corre: 'deepseek'.
     *
     * @return string
     */
    public static function nombre(): string
    {
        self::es_deepseek();

        return self::DEEPSEEK;
    }

    /**
     * Nombre legible para mensajes de error y logs ("Error DeepSeek HTTP 402...").
     *
     * @return string
     */
    public static function etiqueta(): string
    {
        return 'DeepSeek';
    }

    /**
     * Clave de API de DeepSeek. Vacía si no está cargada (no hay otro proveedor al que caer).
     *
     * @return string
     */
    public static function api_key(): string
    {
        self::es_deepseek();

        return DeepSeekClient::api_key();
    }

    /**
     * Devuelve la clave o lanza `DeepSeekNoConfigurado` (con el texto que nombra `DEEPSEEK_API_KEY`) si falta.
     *
     * @return string
     *
     * @throws DeepSeekNoConfigurado Si falta la clave.
     */
    public static function exigir_clave(): string
    {
        self::es_deepseek();

        return DeepSeekClient::exigir_clave();
    }

    /**
     * Id del modelo que se manda en cada llamada.
     *
     * @return string
     */
    public static function modelo(): string
    {
        $modelo = trim((string) config('services.deepseek.model_leads'));

        return $modelo !== '' ? $modelo : self::MODELO_DEEPSEEK_POR_DEFECTO;
    }

    /**
     * URL completa del endpoint de mensajes de DeepSeek.
     *
     * @return string
     */
    public static function url_messages(): string
    {
        return DeepSeekClient::url_messages();
    }

    /**
     * Cabeceras de toda llamada del agente (la clave como Bearer). Lanza si falta la clave.
     *
     * @return array<string, string>
     *
     * @throws DeepSeekNoConfigurado Si falta la clave.
     */
    public static function cabeceras(): array
    {
        self::es_deepseek();

        return DeepSeekClient::cabeceras();
    }

    /**
     * Arma el cuerpo de una llamada a partir del que ya armaba `LeadAiService`, sumándole `thinking`.
     *
     * DeepSeek trae el razonamiento prendido por defecto: sin esta clave cada respuesta del agente razonaría de más,
     * tardaría más contra el timeout de 90 s y gastaría tokens que el guion no necesita.
     *
     * @param  array<string, mixed>  $payload  Cuerpo de la llamada (model, max_tokens, system, messages, tools?).
     *
     * @return array<string, mixed>
     */
    public static function cuerpo(array $payload): array
    {
        /* 🔴 Siempre 'disabled', y NO sale de la config. Un thinking 'enabled' no está soportado en
         * este agente: los tokens de razonamiento cuentan contra `max_tokens` (3000 en las llamadas
         * con tools, 400 en las directas), así que la respuesta se cortaría "sin texto", y empresa lo
         * resuelve subiendo el techo a 8000 y mandando `budget_tokens`, cosa que acá no se hace.
         * Una variable de entorno que lo prendiera sería una trampa; si algún día hace falta
         * razonar, se hace con su propio techo de tokens. */
        $payload['thinking'] = ['type' => self::THINKING];

        return $payload;
    }

    /**
     * Manda la llamada a DeepSeek con su respaldo de modelo (Flash↔Pro) del turno.
     *
     * @param PendingRequest   $http     Cliente armado con `DeepSeekClient::http()`.
     * @param array            $payload  Cuerpo de la llamada.
     * @param int              $timeout  Segundos máximos (incluye el reintento con el otro modelo).
     * @param RespaldoDeepSeek $respaldo Respaldo compartido por las vueltas del turno.
     *
     * @return Response
     */
    public static function enviar(PendingRequest $http, array $payload, int $timeout, RespaldoDeepSeek $respaldo): Response
    {
        self::es_deepseek();

        return $respaldo->enviar($http, self::url_messages(), self::cuerpo($payload), $timeout);
    }

    /**
     * ¿Se valida el certificado TLS de DeepSeek? Falso sólo en desarrollo.
     *
     * @return bool
     */
    public static function verify_ssl(): bool
    {
        return DeepSeekClient::verify_ssl();
    }

    /**
     * Ruta al cacert.pem (WAMP/Windows), o null si no hay.
     *
     * @return string|null
     */
    public static function ca_bundle()
    {
        return DeepSeekClient::ca_bundle();
    }
}
