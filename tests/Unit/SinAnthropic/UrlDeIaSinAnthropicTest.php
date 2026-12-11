<?php

namespace Tests\Unit\SinAnthropic;

use App\Exceptions\DeepSeekNoConfigurado;
use App\Exceptions\DeepSeekUrlInvalida;
use App\Services\DeepSeekClient;
use App\Services\LeadAiProveedor;
use Tests\TestCase;

/**
 * Validación de las URL de IA (ronda 2 de `producto-sin-anthropic`): las bases son configurables
 * (`DEEPSEEK_BASE_URL`, `DEEPSEEK_MODELS_URL`) y NINGUNA puede apuntar a `anthropic.com` ni a un subdominio suyo.
 * La validación vive en `DeepSeekClient` y la reusan todos los flujos.
 */
class UrlDeIaSinAnthropicTest extends TestCase
{
    /**
     * Destinos de Anthropic que se tienen que rechazar (host parseado, sin importar mayúsculas, puerto ni usuario).
     *
     * @return array<string, array<int, string>>
     */
    public static function urls_prohibidas(): array
    {
        $urls = [
            'https://api.anthropic.com',
            'https://api.anthropic.com/v1/messages',
            'https://anthropic.com',
            'https://console.anthropic.com/x',
            'https://API.ANTHROPIC.COM',
            'https://Api.Anthropic.Com/anthropic',
            'https://api.anthropic.com:443',
            'https://api.anthropic.com:8443/v1',
            'http://api.anthropic.com',
            'https://eu.api.anthropic.com',
        ];

        $casos = [];
        foreach ($urls as $url) {
            $casos[$url] = [$url];
        }

        return $casos;
    }

    /**
     * URL mal formadas que cURL igual resuelve hacia Anthropic (sin esquema, con una sola barra, hosts no ASCII),
     * más lo que no es una URL http(s) interpretable. La lista es estricta: se rechaza todo lo que no sea
     * `http(s)://host` en ASCII puro, aunque `parse_url` no encuentre host.
     *
     * @return array<string, array<int, string>>
     */
    public static function urls_mal_formadas(): array
    {
        $urls = [
            'api.anthropic.com',
            'api.anthropic.com/anthropic',
            'https:/api.anthropic.com',
            'http:/api.anthropic.com/anthropic',
            'https://api.anthropic' . "\u{3002}" . 'com',
            'https://api.anthropic' . "\u{FF0E}" . 'com',
            '//api.anthropic.com',
            'ftp://api.deepseek.com',
            'https://',
            'https:///anthropic',
            'https://api.deepseek.com/ruta con espacio',
            'https://api.deepseek.com\\@api.anthropic.com',
            "https://api.deepseek.com/\x01",
            'https://api.deepseek.com/ñ',
            'https://api.deepseek.com/anthropic ',
            /* Ronda 4: puertos mal formados (parse_url deja `api.anthropic.com:80` de host y cURL igual conecta a Anthropic). */
            'http://api.anthropic.com:80:80',
            'https://api.anthropic.com:443:443',
            'http://API.anthropic.com:80:80',
            'http://api.anthropic.com:80:x',
            'https://api.anthropic.com:99999',
            'https://api.anthropic.com:',
            'https://api.anthropic.com:0',
            'https://[api.anthropic.com]',
            'https://[::1]',
            'https://api.%61nthropic.com',
            'https://x?@api.anthropic.com',
            'https://api.anthropic.com#@x',
            /* Lo que la lista cerrada no admite: usuario@, query, fragmento, punto final y espacios en los bordes. */
            'https://api.deepseek.com@api.anthropic.com',
            'https://api.deepseek.com:pass@api.anthropic.com/anthropic',
            'https://api.anthropic.com./',
            '  https://api.anthropic.com  ',
            'https://api.deepseek.com/?host=api.anthropic.com',
            'https://api.anthropic.com.deepseek.test@proxy.local/v1',
        ];

        $casos = [];
        foreach ($urls as $url) {
            $casos[json_encode($url)] = [$url];
        }

        return $casos;
    }

    /**
     * Todo lo que la validación tiene que rechazar: los destinos de Anthropic y las URL mal formadas.
     *
     * @return array<string, array<int, string>>
     */
    public static function urls_rechazadas(): array
    {
        return array_merge(self::urls_prohibidas(), self::urls_mal_formadas());
    }

    /**
     * Destinos legítimos (incluida la URL propia de DeepSeek, que lleva `/anthropic` en el camino) y hosts que sólo
     * se le parecen a Anthropic.
     *
     * @return array<string, array<int, string>>
     */
    public static function urls_permitidas(): array
    {
        $urls = [
            'https://api.deepseek.com/anthropic',
            'https://api.deepseek.com/anthropic/',
            'https://API.DeepSeek.com/anthropic',
            'https://api.deepseek.com/models',
            'https://proxy.local/anthropic/',
            'https://notanthropic.com/v1',
            'https://anthropic.com.ejemplo.test/v1',
            'https://api.deepseek.com',
            'http://localhost:8080',
            'HTTPS://API.DEEPSEEK.COM/anthropic',
            'https://127.0.0.1:1/',
        ];

        $casos = [];
        foreach ($urls as $url) {
            $casos[$url] = [$url];
        }

        return $casos;
    }

    /**
     * @dataProvider urls_prohibidas
     *
     * @param string $url URL de Anthropic.
     *
     * @return void
     */
    public function test_es_host_de_anthropic_detecta_el_host_parseado(string $url): void
    {
        $this->assertTrue(DeepSeekClient::es_host_de_anthropic($url), $url);
    }

    /**
     * @dataProvider urls_permitidas
     *
     * @param string $url URL que no es de Anthropic.
     *
     * @return void
     */
    public function test_es_host_de_anthropic_no_confunde_otros_destinos(string $url): void
    {
        $this->assertFalse(DeepSeekClient::es_host_de_anthropic($url), $url);
    }

    /**
     * La validación falla claro nombrando la variable mal configurada, y sigue siendo una `DeepSeekNoConfigurado`
     * (así los flujos que ya atrapaban "la IA no está configurada" la tratan igual).
     *
     * @dataProvider urls_rechazadas
     *
     * @param string $url URL de Anthropic.
     *
     * @return void
     */
    public function test_validar_url_rechaza_anthropic_nombrando_la_variable(string $url): void
    {
        try {
            DeepSeekClient::validar_url($url, 'DEEPSEEK_MODELS_URL');
            $this->fail("Tendría que haber rechazado {$url}.");
        } catch (DeepSeekUrlInvalida $e) {
            $this->assertInstanceOf(DeepSeekNoConfigurado::class, $e);
            $this->assertStringContainsString('DEEPSEEK_MODELS_URL', $e->getMessage());
            $this->assertStringNotContainsString(trim($url), $e->getMessage());
        }
    }

    /**
     * @dataProvider urls_permitidas
     *
     * @param string $url URL legítima.
     *
     * @return void
     */
    public function test_validar_url_deja_pasar_lo_legitimo(string $url): void
    {
        $this->assertSame($url, DeepSeekClient::validar_url($url, 'DEEPSEEK_BASE_URL'));
    }

    /**
     * `url_messages()` (base del endpoint) rechaza la base mal configurada y nombra `DEEPSEEK_BASE_URL`; también
     * `LeadAiProveedor::url_messages()` y `cabeceras()` (que nadie arme un pedido con la clave hacia Anthropic).
     *
     * @dataProvider urls_rechazadas
     *
     * @param string $url URL de Anthropic.
     *
     * @return void
     */
    public function test_la_base_de_mensajes_rechaza_anthropic(string $url): void
    {
        config(['services.deepseek.api_key' => 'sk-deepseek-unit-0001', 'services.deepseek.base_url' => $url]);

        foreach ([
            function () { return DeepSeekClient::url_messages(); },
            function () { return LeadAiProveedor::url_messages(); },
            function () { return DeepSeekClient::cabeceras(); },
        ] as $llamada) {
            try {
                $llamada();
                $this->fail("Tendría que haber rechazado la base {$url}.");
            } catch (DeepSeekUrlInvalida $e) {
                $this->assertStringContainsString('DEEPSEEK_BASE_URL', $e->getMessage());
                $this->assertStringNotContainsString('sk-deepseek-unit-0001', $e->getMessage());
            }
        }
    }

    /**
     * `url_modelos()` rechaza `DEEPSEEK_MODELS_URL` hacia Anthropic.
     *
     * @dataProvider urls_rechazadas
     *
     * @param string $url URL de Anthropic.
     *
     * @return void
     */
    public function test_la_url_de_modelos_rechaza_anthropic(string $url): void
    {
        config(['services.deepseek.models_url' => $url]);

        $this->expectException(DeepSeekUrlInvalida::class);
        $this->expectExceptionMessage('DEEPSEEK_MODELS_URL');

        DeepSeekClient::url_modelos();
    }

    /**
     * La URL legítima de DeepSeek (con `/anthropic` en el camino) y los valores vacíos (que caen al default) andan.
     *
     * @return void
     */
    public function test_las_urls_legitimas_y_los_defaults_andan(): void
    {
        config(['services.deepseek.api_key' => 'sk-deepseek-unit-0001', 'services.deepseek.base_url' => 'https://api.deepseek.com/anthropic/', 'services.deepseek.models_url' => '']);

        $this->assertSame('https://api.deepseek.com/anthropic/v1/messages', DeepSeekClient::url_messages());
        $this->assertSame('https://api.deepseek.com/anthropic/v1/messages', LeadAiProveedor::url_messages());
        $this->assertSame('https://api.deepseek.com/models', DeepSeekClient::url_modelos());
        $this->assertSame(['Authorization' => 'Bearer sk-deepseek-unit-0001', 'content-type' => 'application/json'], DeepSeekClient::cabeceras());

        config(['services.deepseek.base_url' => '   ']);
        $this->assertSame('https://api.deepseek.com/anthropic/v1/messages', DeepSeekClient::url_messages());
    }
}
