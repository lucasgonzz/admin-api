<?php

namespace Tests\Unit;

use App\Services\SupportClosingCourtesyDetector;
use PHPUnit\Framework\TestCase;

/**
 * Matriz de textos del detector de cortesías de cierre (misión aviso-soporte-sin-respuesta, CA11).
 *
 * Regla: si el detector calla un aviso, el usuario puede quedar sin respuesta. Por eso la lista es
 * cerrada y cualquier palabra de más hace que el mensaje avise.
 */
class SupportClosingCourtesyDetectorTest extends TestCase
{
    /** Respuesta previa sin pregunta. */
    const SIN_PREGUNTA = 'Listo, ya quedó actualizado.';

    /** Respuesta previa que le pregunta algo al usuario. */
    const CON_PREGUNTA = '¿Lo actualizo hoy?';

    /**
     * Agradecimientos SIN acuse: son cortesía aunque la respuesta anterior haya preguntado algo.
     *
     * @return array<int, array<int, string>>
     */
    public function agradecimientos(): array
    {
        return [
            ['gracias'], ['Gracias!'], ['muchas gracias'], ['Mil gracias, genio'], ['te agradezco'],
            ['Gracias Martín, saludos'], ['gracias. un abrazo'], ['Muchas gracias crack, hasta luego'],
        ];
    }

    /**
     * Acuses y emojis, solos o junto a un agradecimiento: cortesía sólo si la respuesta anterior no preguntó
     * («Dale, gracias» a «¿lo actualizo hoy?» es un sí).
     *
     * @return array<int, array<int, string>>
     */
    public function acuses(): array
    {
        return [
            ['ok'], ['Oka'], ['okey'], ['dale'], ['Listo!'], ['perfecto'], ['buenísimo'], ['genial'],
            ['bárbaro'], ['excelente'], ['joya'], ['👍'], ['👍🏽'], ['👌👌'], ['❤️'], ['✅'], ['🙌 👏'],
            ['Dale, gracias'], ['Ok, muchas gracias'], ['Ok, muchas gracias Lucas!'], ['Dale, gracias 👍'],
            ['gracias 🙏🏽'],
        ];
    }

    /**
     * Textos que siempre tienen que avisar.
     *
     * @return array<int, array<int, string>>
     */
    public function pedidos(): array
    {
        return [
            ['Gracias, pero sigue igual'], ['sí'], ['si'], ['hola'], ['ok?'], ['¿gracias'], ['gracias por nada'],
            ['no me anda'], ['lucas'], ['saludos'], ['🤔'], ['ok 😡'], [''], ['   '],
            ['gracias ' . str_repeat('gracias ', 12)],
        ];
    }

    /**
     * @dataProvider agradecimientos
     */
    public function test_un_agradecimiento_es_cortesia_siempre(string $texto)
    {
        $detector = new SupportClosingCourtesyDetector();

        $this->assertTrue($detector->is_courtesy($texto, self::SIN_PREGUNTA), $texto);
        $this->assertTrue($detector->is_courtesy($texto, self::CON_PREGUNTA), $texto);
    }

    /**
     * @dataProvider acuses
     */
    public function test_un_acuse_es_cortesia_solo_sin_pregunta_previa(string $texto)
    {
        $detector = new SupportClosingCourtesyDetector();

        $this->assertTrue($detector->is_courtesy($texto, self::SIN_PREGUNTA), $texto);
        $this->assertFalse($detector->is_courtesy($texto, self::CON_PREGUNTA), $texto);
    }

    /**
     * @dataProvider pedidos
     */
    public function test_un_pedido_nunca_es_cortesia(string $texto)
    {
        $detector = new SupportClosingCourtesyDetector();

        $this->assertFalse($detector->is_courtesy($texto, self::SIN_PREGUNTA), $texto);
    }

    /**
     * Sin respuesta previa no hay nada que cerrar: ni el agradecimiento cuenta.
     *
     * @return void
     */
    public function test_sin_respuesta_previa_nada_es_cortesia()
    {
        $detector = new SupportClosingCourtesyDetector();

        $this->assertFalse($detector->is_courtesy('gracias', null));
        $this->assertFalse($detector->is_courtesy('ok', null));
    }
}
