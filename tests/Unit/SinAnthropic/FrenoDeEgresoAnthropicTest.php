<?php

namespace Tests\Unit\SinAnthropic;

use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\AssertionFailedError;
use ReflectionMethod;
use Tests\Fakes\HttpFactorySinSalida;
use Tests\Fakes\PedidoHttpRealBloqueado;
use Tests\TestCase;

/**
 * Prueba negativa de egreso (CA4b de `producto-sin-anthropic`): los tests de admin-api NO pueden hablar con
 * Anthropic NI SIQUIERA si hay un `Http::fake()` que atiende ese host.
 *
 * 🔴 El hueco que se cierra: `HttpFactorySinSalida` ya frenaba lo que ningún fake atiende, pero un
 * `Http::fake(['api.anthropic.com/*' => ...])` (o un comodín `'*'`) le devolvía una respuesta falsa a un pedido a
 * Anthropic y el test quedaba en verde: justo lo que escondió que la suite corriera por el camino de Claude.
 * Ahora un host `anthropic.com` o `*.anthropic.com` se frena SIEMPRE, se anota en `anthropic_frenados()` y el
 * test que lo intentó falla en el cierre.
 *
 * Estos tests frenan pedidos A PROPÓSITO, así que vacían las listas antes de terminar.
 */
class FrenoDeEgresoAnthropicTest extends TestCase
{
    /**
     * Cada test deja las listas del freno vacías aunque falle: un frenado a propósito no puede contagiar al siguiente.
     *
     * @return void
     */
    protected function tearDown(): void
    {
        HttpFactorySinSalida::vaciar();

        parent::tearDown();
    }

    /**
     * Un fake que atiende `api.anthropic.com` NO lo atiende: el pedido se frena.
     *
     * @return void
     */
    public function test_un_fake_de_anthropic_no_atiende(): void
    {
        Http::fake(['api.anthropic.com/*' => Http::response(['content' => [['type' => 'text', 'text' => 'hola']]], 200)]);

        $this->expectException(PedidoHttpRealBloqueado::class);

        Http::post('https://api.anthropic.com/v1/messages', ['model' => 'x']);
    }

    /**
     * Un fake comodín (`'*'`) tampoco: Anthropic y cualquiera de sus subdominios se frenan, pero DeepSeek (cuyo
     * camino contiene `/anthropic/` por ser el endpoint compatible) y otros hosts que sólo se le parecen, NO.
     *
     * @return void
     */
    public function test_un_fake_comodin_no_atiende_anthropic(): void
    {
        Http::fake(['*' => Http::response(['ok' => true], 200)]);

        /* Lo que no es Anthropic sigue atendido por el comodín. */
        $this->assertTrue(Http::post('https://api.deepseek.com/anthropic/v1/messages', [])->json('ok'));
        $this->assertTrue(Http::get('https://notanthropic.com/algo')->json('ok'));
        $this->assertTrue(Http::get('https://anthropic.com.ejemplo.test/algo')->json('ok'));

        /* Anthropic, su raíz y sus subdominios, no. */
        foreach (['https://api.anthropic.com/v1/messages', 'https://anthropic.com/', 'https://console.anthropic.com/x'] as $url) {
            try {
                Http::get($url);
                $this->fail("El pedido a {$url} tendría que haberse frenado aunque el comodín lo atienda.");
            } catch (PedidoHttpRealBloqueado $e) {
                $this->assertStringContainsString($url, $e->getMessage());
            }
        }

        $this->assertCount(3, HttpFactorySinSalida::anthropic_frenados());
    }

    /**
     * La alarma: un test que intentó llamar a Anthropic FALLA en el cierre aunque su código se haya tragado la
     * excepción (la aplicación atrapa `\Throwable` casi en todas partes).
     *
     * @return void
     */
    public function test_la_alarma_falla_el_test(): void
    {
        Http::fake(['*' => Http::response(['ok' => true], 200)]);

        try {
            Http::post('https://api.anthropic.com/v1/messages', []);
        } catch (PedidoHttpRealBloqueado $e) {
            /* El código bajo prueba se la tragaría: lo que importa es la alarma de abajo. */
        }

        $this->assertSame(['POST https://api.anthropic.com/v1/messages'], HttpFactorySinSalida::anthropic_frenados());

        /* El cierre del TestCase es el que levanta la falla: se lo llama a mano y tiene que lanzar. */
        $metodo = new ReflectionMethod(TestCase::class, 'exigir_que_no_se_haya_frenado_ningun_pedido');
        $metodo->setAccessible(true);

        try {
            $metodo->invoke($this);
            $this->fail('El cierre del test tendría que fallar por el pedido a Anthropic.');
        } catch (AssertionFailedError $falla) {
            $this->assertStringContainsString('El test intentó llamar a Anthropic', $falla->getMessage());
            $this->assertStringContainsString('api.anthropic.com', $falla->getMessage());
        }

        /* Se vacía todo: este test frenó a propósito y no puede romper al siguiente. */
        HttpFactorySinSalida::vaciar();
        $this->assertSame([], HttpFactorySinSalida::anthropic_frenados());
    }
}
