<?php

namespace Tests\Feature\DiagnosticoEmbudoPropio;

use App\Models\AdminSetting;

/**
 * Misión diagnostico-embudo-propio, U5 (ronda de detalles): el título de un recurso no puede llevar saltos de línea (\r o \n), porque se inserta
 * como `titulo\nurl` en el borrador y un salto rompería el formato. El PUT devuelve 422 con un error claro y no guarda nada.
 */
class RecursosSinSaltosEnElTituloTest extends BaseDelEmbudoPropio
{
    /** URL de la ruta bajo prueba. */
    const URL = '/api/admin/cuestionarios/recursos';

    /**
     * Habilita a Lucas en el subgrupo de la conversación personal.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        config(['cuestionario.conversacion_admin_ids' => [(int) $this->lucas->id]]);
    }

    /**
     * Títulos con \n, \r o \r\n (en el medio) se rechazan con 422 y un mensaje que nombra los saltos de línea.
     *
     * @return void
     */
    public function test_el_titulo_con_saltos_de_linea_da_422_y_no_se_guarda(): void
    {
        $con_saltos = ["Uno\ndos", "Uno\rdos", "Uno\r\ndos"];
        foreach ($con_saltos as $titulo) {
            $res = $this->putJson(self::URL, ['recursos' => [['titulo' => $titulo, 'url' => 'https://a.com/x', 'tipo' => 'otro']]]);
            $this->assertSame(422, $res->getStatusCode(), 'Debía ser 422 con el título ' . json_encode($titulo));
            $this->assertStringContainsString('salto', implode(' ', (array) $res->json('errores')));
        }
        $this->assertNull(AdminSetting::get('diagnostico_recursos', null), 'No debe guardar nada.');

        /* Un título normal sigue pasando. */
        $this->putJson(self::URL, ['recursos' => [['titulo' => 'Uno dos', 'url' => 'https://a.com/x', 'tipo' => 'otro']]])->assertStatus(200);
    }
}
