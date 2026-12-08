<?php

namespace Tests\Fakes;

use Illuminate\Http\Client\Factory;

/**
 * El cliente HTTP de los tests: el de Laravel, con una sola diferencia — un pedido que NINGÚN
 * `Http::fake()` atiende no sale a internet: lanza `PedidoHttpRealBloqueado`.
 *
 * 🔴 POR QUÉ EXISTE (5/10/2026). Un test de `ClaudeImplementaciones` avanzó una implementación a la
 * etapa 2 sin falsear la llamada al user setup, y el POST salió de verdad a
 * `https://api-panchito.comerciocity.com/api/admin-sync/user-setup`. Del otro lado ese endpoint corre
 * `migrate:fresh`: vació la base de producción de un cliente real. Un test no puede ser capaz de eso.
 *
 * Esto es lo que en Laravel 9+ se llama `Http::preventStrayRequests()`. El admin corre sobre Laravel
 * 8.83, que no lo trae, y por eso está escrito acá. Lo instala el `TestCase` base en cada test.
 *
 * CÓMO FUNCIONA. Cada pedido pasa por una lista de "stubs" (los que registra `Http::fake()`), y
 * Laravel se queda con la primera respuesta que no sea nula; si todos devuelven nulo, deja que el
 * pedido siga hacia la red. Acá se envuelve esa lista en un único stub que hace exactamente lo mismo
 * (se invocan TODOS los stubs, igual que en el original, y gana el primero que responde) y, si
 * ninguno respondió, en vez de dejar seguir el pedido lo frena. Con un fake que cubre la URL, el
 * comportamiento es idéntico al de siempre.
 *
 * Cada pedido frenado queda anotado (`frenados()`): el `TestCase` los vuelca a
 * `storage/logs/http-frenado-en-tests.log` al terminar el test, para que un test que se tragó la
 * excepción —la aplicación atrapa `\Throwable` casi en todas partes— no pase desapercibido.
 *
 * 🔴 ANTHROPIC SE FRENA SIEMPRE (misión producto-sin-anthropic, 8/12/2026). Ningún componente de ComercioCity le
 * habla a Anthropic. Un pedido a `anthropic.com` o a cualquier subdominio suyo se frena AUNQUE haya un
 * `Http::fake()` que lo atienda (incluido el comodín `'*'`): antes ese fake devolvía una respuesta falsa y el test
 * quedaba en verde, que es justo lo que escondió que los flujos de IA corrieran por Claude. Se compara el HOST, no
 * un pedazo de la URL: el endpoint compatible de DeepSeek vive en `api.deepseek.com/anthropic/...` y pasa. El pedido
 * queda en `frenados()` y también en `anthropic_frenados()`, y el `TestCase` hace fallar al test que lo intentó.
 *
 * Esto es la primera de varias capas; las otras viven en `phpunit.xml` (un proxy muerto para todo lo
 * que use Guzzle sin pasar por acá) y en `ImplementationUserSetupService` (el user setup no apunta a
 * un host que no sea `.test` cuando `APP_ENV=testing`).
 */
class HttpFactorySinSalida extends Factory
{
    /**
     * Los pedidos frenados desde el último `vaciar()`, como "POST https://…".
     *
     * @var array<int, string>
     */
    protected static $frenados = [];

    /**
     * Los pedidos a un host de Anthropic frenados desde el último `vaciar()` (también están en `$frenados`).
     *
     * @var array<int, string>
     */
    protected static $anthropic_frenados = [];

    /**
     * @return array<int, string> Los pedidos que se frenaron desde el último `vaciar()`.
     */
    public static function frenados(): array
    {
        return self::$frenados;
    }

    /**
     * @return array<int, string> Los pedidos a un host de Anthropic que se frenaron desde el último `vaciar()`.
     */
    public static function anthropic_frenados(): array
    {
        return self::$anthropic_frenados;
    }

    /**
     * Borra las listas de pedidos frenados (el `TestCase` lo hace al arrancar cada test).
     *
     * @return void
     */
    public static function vaciar(): void
    {
        self::$frenados            = [];
        self::$anthropic_frenados = [];
    }

    /**
     * ¿La URL apunta a `anthropic.com` o a un subdominio suyo? Se mira el host (no un pedazo del texto de la URL).
     *
     * @param string $url URL completa del pedido.
     *
     * @return bool
     */
    public static function es_host_de_anthropic(string $url): bool
    {
        /* No se confía en parse_url (con `:80:80` deja el puerto pegado al host): se mira la autoridad entera. */
        $autoridad = (string) preg_replace('~^[a-z][a-z0-9+.-]*://~i', '', trim($url));
        $autoridad = (string) preg_split('~[/?#]~', $autoridad)[0];
        $autoridad = (string) preg_replace('~^.*@~', '', $autoridad);

        return (bool) preg_match('~(^|\.)anthropic\.com\.?(:|$)~i', $autoridad);
    }

    /**
     * Igual que `Factory::__call()`, salvo que la lista de stubs del pedido es un único stub que, si
     * ninguno de los registrados responde, frena el pedido.
     *
     * @param string $method     Método del `PendingRequest` (`post`, `get`, `withHeaders`…).
     * @param array  $parameters Argumentos.
     *
     * @return mixed
     */
    public function __call($method, $parameters)
    {
        if (static::hasMacro($method)) {
            return $this->macroCall($method, $parameters);
        }

        $stubs = $this->stubCallbacks;

        $guarda = function ($request, $opciones) use ($stubs) {
            /* Anthropic no se atiende NUNCA, ni con un fake que lo cubra: se corta antes de mirar los stubs. */
            if (self::es_host_de_anthropic($request->url())) {
                $pedido = $request->method() . ' ' . $request->url();

                self::$frenados[]           = $pedido;
                self::$anthropic_frenados[] = $pedido;

                throw new PedidoHttpRealBloqueado(
                    'Pedido a Anthropic bloqueado en un test: ' . $pedido . '. ComercioCity no le habla a Anthropic '
                    . '(todo va por DeepSeek): ni un Http::fake() puede atender este host.'
                );
            }

            /* Un fake que corta el pedido lanzando una excepción (un timeout simulado, un `ConnectionException`) no deja
             * nada en `Http::recorded()`, porque Laravel sólo anota los pares que tuvieron respuesta. Pero el pedido SE
             * INTENTÓ, y un test que mira "¿se le pegó a este host?" tiene que poder verlo: se anota sin respuesta y se
             * vuelve a lanzar la excepción tal cual. */
            try {
                $respuesta = $stubs->map->__invoke($request, $opciones)->filter()->first();
            } catch (\Throwable $excepcion) {
                $this->recordRequestResponsePair($request, null);

                throw $excepcion;
            }

            if ($respuesta !== null) {
                return $respuesta;
            }

            $pedido = $request->method() . ' ' . $request->url();

            self::$frenados[] = $pedido;

            throw new PedidoHttpRealBloqueado(
                'Pedido HTTP real bloqueado en un test: ' . $pedido . '. Ningún Http::fake() lo atiende y los '
                . 'tests de admin-api no salen a internet. Falsealo con Http::fake([...]).'
            );
        };

        return tap($this->newPendingRequest(), function ($pendiente) use ($guarda) {
            $pendiente->stub(collect([$guarda]));
        })->{$method}(...$parameters);
    }
}
