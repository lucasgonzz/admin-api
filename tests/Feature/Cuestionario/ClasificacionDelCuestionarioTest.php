<?php

namespace Tests\Feature\Cuestionario;

use Tests\TestCase;

/**
 * La clasificación del cuestionario de `comerciocity.com/diagnostico` (misión formulario-calificacion-leads, criterio CA1 del PLAN).
 *
 * Lo pedido por Lucas: la calcula el BACKEND (no la página, para que no se pueda falsear) con estas reglas:
 *  - descalificado: presupuesto «busco algo más barato» O personas «solo yo»;
 *  - calificado: 2 o más personas Y plazo «este mes» o «en 1 o 2 meses» Y presupuesto «sí» o «necesito ver qué incluye»
 *    (Adenda 1 de la misión diagnosticos-admin, 10/12/2026: «ver qué incluye» con perfil fuerte va a la videollamada);
 *  - tibio: todo el resto.
 *
 * `CuestionarioCatalogo::clasificar(array $respuestas): array{resultado, motivo}` es una función pura: se prueba sin base. El orden de
 * las reglas importa para el `motivo`: primero `presupuesto`, después `solo_yo`; en un tibio, primero `plazo` y después `presupuesto`.
 *
 * El test trae SU PROPIA versión de las reglas ({@see resultado_esperado()}) escrita a partir del pedido, para no copiar la del código.
 *
 * Hoy están EN ROJO: la clase `App\Services\Cuestionario\CuestionarioCatalogo` no existe.
 */
class ClasificacionDelCuestionarioTest extends TestCase
{
    /** Clase del catálogo (literal: todavía no existe). */
    private const CLASE = 'App\\Services\\Cuestionario\\CuestionarioCatalogo';

    /** Valores de «cuántas personas trabajan» (slugs del contrato). */
    private const PERSONAS = ['solo_yo', 'de_2_a_3', 'de_4_a_10', 'mas_de_10'];

    /** Valores de «para cuándo lo querés funcionando». */
    private const PLAZOS = ['este_mes', 'uno_a_dos_meses', 'sin_fecha'];

    /** Valores de «¿está dentro de lo que pensás invertir?». */
    private const PRESUPUESTOS = ['si', 'ver_que_incluye', 'mas_barato'];

    /**
     * Llama a `CuestionarioCatalogo::clasificar` con las tres respuestas que cuentan y las otras tres fijas.
     *
     * @param string               $personas
     * @param string               $plazo
     * @param string               $presupuesto
     * @param array<string, string> $otras Pisan `tipo_negocio`, `organizacion` o `problema`.
     *
     * @return array{resultado: string, motivo: string|null}
     */
    private function clasificar(string $personas, string $plazo, string $presupuesto, array $otras = []): array
    {
        $this->assertTrue(class_exists(self::CLASE), 'Falta la clase ' . self::CLASE . ' (CA1).');

        $respuestas = array_merge([
            'tipo_negocio' => 'ferreteria',
            'personas'     => $personas,
            'organizacion' => 'excel',
            'plazo'        => $plazo,
            'presupuesto'  => $presupuesto,
            'problema'     => 'stock',
        ], $otras);

        $clase = self::CLASE;

        return $clase::clasificar($respuestas);
    }

    /**
     * El resultado y el motivo que salen de aplicar el pedido de Lucas, escritos a mano en el test.
     *
     * @param string $personas
     * @param string $plazo
     * @param string $presupuesto
     *
     * @return array{resultado: string, motivo: string|null}
     */
    private function resultado_esperado(string $personas, string $plazo, string $presupuesto): array
    {
        if ($presupuesto === 'mas_barato') {
            return ['resultado' => 'descalificado', 'motivo' => 'presupuesto'];
        }
        if ($personas === 'solo_yo') {
            return ['resultado' => 'descalificado', 'motivo' => 'solo_yo'];
        }

        $plazo_corto = in_array($plazo, ['este_mes', 'uno_a_dos_meses'], true);
        if ($plazo_corto && in_array($presupuesto, ['si', 'ver_que_incluye'], true)) {
            return ['resultado' => 'calificado', 'motivo' => null];
        }

        /* Con plazo corto el presupuesto ya no puede fallar (`mas_barato` se descalificó arriba): el tibio que queda es plazo `sin_fecha`. */
        return ['resultado' => 'tibio', 'motivo' => 'plazo'];
    }

    /**
     * CA1. Sobre las 36 combinaciones de personas × plazo × presupuesto: exactamente 18 descalificados, 12 calificados y 6 tibios, y cada
     * combinación da el resultado y el motivo del pedido. Los doce calificados son 2 a 3 / 4 a 10 / más de 10 personas, con plazo «este
     * mes» o «1 o 2 meses», y presupuesto «sí» o «necesito ver qué incluye».
     *
     * @return void
     */
    public function test_las_36_combinaciones(): void
    {
        $cuenta       = ['calificado' => 0, 'tibio' => 0, 'descalificado' => 0];
        $calificados  = [];
        $combinaciones = 0;

        foreach (self::PERSONAS as $personas) {
            foreach (self::PLAZOS as $plazo) {
                foreach (self::PRESUPUESTOS as $presupuesto) {
                    $combinaciones++;
                    $obtenido = $this->clasificar($personas, $plazo, $presupuesto);
                    $esperado = $this->resultado_esperado($personas, $plazo, $presupuesto);
                    $cual     = $personas . ' / ' . $plazo . ' / ' . $presupuesto;

                    $this->assertIsArray($obtenido, "clasificar() tiene que devolver un array ({$cual}).");
                    $this->assertArrayHasKey('resultado', $obtenido, "Falta la clave `resultado` ({$cual}).");
                    $this->assertArrayHasKey('motivo', $obtenido, "Falta la clave `motivo` ({$cual}).");
                    $this->assertSame($esperado['resultado'], $obtenido['resultado'], "Resultado de {$cual}.");
                    $this->assertSame($esperado['motivo'], $obtenido['motivo'], "Motivo de {$cual}.");

                    $cuenta[$obtenido['resultado']]++;
                    if ($obtenido['resultado'] === 'calificado') {
                        $calificados[] = $cual;
                    }
                }
            }
        }

        $this->assertSame(36, $combinaciones);
        $this->assertSame(18, $cuenta['descalificado'], 'Tienen que ser 18 descalificados.');
        $this->assertSame(12, $cuenta['calificado'], 'Tienen que ser 12 calificados.');
        $this->assertSame(6, $cuenta['tibio'], 'Tienen que ser 6 tibios.');

        sort($calificados);
        $this->assertSame([
            'de_2_a_3 / este_mes / si',
            'de_2_a_3 / este_mes / ver_que_incluye',
            'de_2_a_3 / uno_a_dos_meses / si',
            'de_2_a_3 / uno_a_dos_meses / ver_que_incluye',
            'de_4_a_10 / este_mes / si',
            'de_4_a_10 / este_mes / ver_que_incluye',
            'de_4_a_10 / uno_a_dos_meses / si',
            'de_4_a_10 / uno_a_dos_meses / ver_que_incluye',
            'mas_de_10 / este_mes / si',
            'mas_de_10 / este_mes / ver_que_incluye',
            'mas_de_10 / uno_a_dos_meses / si',
            'mas_de_10 / uno_a_dos_meses / ver_que_incluye',
        ], $calificados, 'Los doce calificados son 2+ personas, plazo corto y presupuesto «sí» o «necesito ver qué incluye».');
    }

    /**
     * CA1. Los casos de borde que nombra el plan, con su motivo.
     *
     * @return void
     */
    public function test_casos_borde_y_motivos(): void
    {
        $this->assertSame(['resultado' => 'calificado', 'motivo' => null], $this->clasificar('de_2_a_3', 'este_mes', 'si'));
        $this->assertSame(['resultado' => 'descalificado', 'motivo' => 'solo_yo'], $this->clasificar('solo_yo', 'este_mes', 'si'));
        $this->assertSame(['resultado' => 'tibio', 'motivo' => 'plazo'], $this->clasificar('mas_de_10', 'sin_fecha', 'si'));
        $this->assertSame(['resultado' => 'calificado', 'motivo' => null], $this->clasificar('de_4_a_10', 'este_mes', 'ver_que_incluye'));
        $this->assertSame(['resultado' => 'descalificado', 'motivo' => 'presupuesto'], $this->clasificar('solo_yo', 'este_mes', 'mas_barato'));

        /* Dos motivos posibles en un tibio: gana el plazo (se mira primero). */
        $this->assertSame(['resultado' => 'tibio', 'motivo' => 'plazo'], $this->clasificar('de_4_a_10', 'sin_fecha', 'ver_que_incluye'));
    }

    /**
     * CA15 (Adenda 1). «Necesito ver qué incluye» con 2 o más personas y plazo corto califica igual que «sí»; con «sin fecha» sigue tibio por
     * plazo, y «solo yo» o «más barato» siguen descalificando aunque el resto sea fuerte.
     *
     * @return void
     */
    public function test_ver_que_incluye_con_equipo_y_plazo_corto_califica(): void
    {
        foreach (['de_2_a_3', 'de_4_a_10', 'mas_de_10'] as $personas) {
            foreach (['este_mes', 'uno_a_dos_meses'] as $plazo) {
                $this->assertSame(
                    ['resultado' => 'calificado', 'motivo' => null],
                    $this->clasificar($personas, $plazo, 'ver_que_incluye'),
                    "{$personas} / {$plazo} / ver_que_incluye tiene que calificar."
                );
            }
            $this->assertSame(['resultado' => 'tibio', 'motivo' => 'plazo'], $this->clasificar($personas, 'sin_fecha', 'ver_que_incluye'));
        }

        $this->assertSame(['resultado' => 'descalificado', 'motivo' => 'solo_yo'], $this->clasificar('solo_yo', 'este_mes', 'ver_que_incluye'));
        $this->assertSame(['resultado' => 'descalificado', 'motivo' => 'presupuesto'], $this->clasificar('de_4_a_10', 'este_mes', 'mas_barato'));
    }

    /**
     * CA1. El tipo de negocio, cómo se organiza hoy y el problema principal NO cambian el resultado: sólo cuentan personas, plazo y
     * presupuesto. Con una combinación de cada resultado, se recorren todos los valores de las otras tres preguntas.
     *
     * @return void
     */
    public function test_las_otras_tres_preguntas_no_cambian_el_resultado(): void
    {
        $combinaciones = [
            ['de_4_a_10', 'este_mes', 'si', 'calificado'],
            ['de_4_a_10', 'sin_fecha', 'si', 'tibio'],
            ['solo_yo', 'este_mes', 'si', 'descalificado'],
        ];
        $tipos          = ['distribuidora', 'ferreteria', 'supermercado', 'autopartes', 'otro'];
        $organizaciones = ['excel', 'sistema_limitado', 'sistema_conforme', 'papel', 'otro'];
        $problemas      = ['stock', 'plata', 'automatizar', 'informacion', 'facturacion', 'vender_online'];

        foreach ($combinaciones as $c) {
            foreach ($tipos as $tipo) {
                foreach ($organizaciones as $organizacion) {
                    foreach ($problemas as $problema) {
                        $obtenido = $this->clasificar($c[0], $c[1], $c[2], [
                            'tipo_negocio' => $tipo, 'organizacion' => $organizacion, 'problema' => $problema,
                        ]);
                        $this->assertSame($c[3], $obtenido['resultado'], "{$c[0]} / {$c[1]} / {$c[2]} con {$tipo}, {$organizacion} y {$problema}.");
                    }
                }
            }
        }
    }
}
