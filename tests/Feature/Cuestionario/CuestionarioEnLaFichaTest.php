<?php

namespace Tests\Feature\Cuestionario;

use Carbon\Carbon;

/**
 * El cuestionario en la ficha del lead del admin (misión formulario-calificacion-leads, criterio CA15 del PLAN; contrato C5:
 * `GET api/admin/lead/{id}/cuestionarios`).
 *
 * Lo pedido por Lucas: en la ficha del lead, ver las respuestas del cuestionario y el resultado. El endpoint devuelve cada
 * respuesta como `{pregunta, respuesta}` en TEXTO legible (no los slugs del contrato con la página), el resultado con su etiqueta, el
 * contacto, la atribución y la reunión si la reservó. Es interno: pide admin autenticado.
 *
 * Hoy están EN ROJO: la ruta no existe.
 */
class CuestionarioEnLaFichaTest extends BaseDelCuestionario
{
    /**
     * Pide los cuestionarios de un lead.
     *
     * @param int $lead_id
     *
     * @return \Illuminate\Testing\TestResponse
     */
    private function cuestionarios_de(int $lead_id)
    {
        return $this->getJson('/api/admin/lead/' . $lead_id . '/cuestionarios');
    }

    /**
     * CA15. Con admin autenticado: 200 con las 6 respuestas como texto legible («¿Qué tipo de negocio tenés?» / «Ferretería», «¿Cuántas
     * personas trabajan…?» / «4 a 10»), la etiqueta del resultado, el contacto y la atribución; sin reunión mientras no reserve; y con la
     * reunión (estado y texto) cuando reserva.
     *
     * @return void
     */
    public function test_detalle_legible(): void
    {
        $this->loguear_a($this->crear_admin_del_tablero('Lucas'));
        $this->crear_a_lucas_para_la_reunion(false);
        $enviado = $this->enviar_y_obtener('calificado', ['email' => 'raul@ferreteria.test']);
        $lead_id = (int) $enviado['lead']->id;

        $respuesta = $this->cuestionarios_de($lead_id);
        $respuesta->assertStatus(200);

        $lista = $respuesta->json('cuestionarios');
        $this->assertCount(1, $lista, 'Un cuestionario.');
        $uno = $lista[0];

        $this->assertSame($enviado['uuid'], $uno['uuid']);
        $this->assertNotEmpty($uno['id']);
        $this->assertNotEmpty($uno['created_at']);
        $this->assertSame('calificado', $uno['resultado']);
        $this->assertNotEmpty($uno['resultado_label'], 'La etiqueta del resultado, para mostrar.');
        $this->assertArrayHasKey('motivo', $uno);

        $this->assertCount(6, $uno['respuestas'], 'Las seis preguntas.');
        foreach ($uno['respuestas'] as $par) {
            $this->assertSame(['pregunta', 'respuesta'], array_keys($par));
            $this->assertNotEmpty($par['pregunta']);
            $this->assertNotEmpty($par['respuesta']);
            $this->assertStringNotContainsString('_', $par['respuesta'], 'La respuesta es texto legible, no el slug del contrato: ' . $par['respuesta']);
        }
        $this->assertSame('¿Qué tipo de negocio tenés?', $uno['respuestas'][0]['pregunta'], 'Las preguntas, en el orden del formulario.');
        $this->assertSame('Ferretería', $uno['respuestas'][0]['respuesta']);
        $this->assertStringStartsWith('¿Cuántas personas trabajan', $uno['respuestas'][1]['pregunta']);
        $this->assertSame('4 a 10', $uno['respuestas'][1]['respuesta']);

        $this->assertSame('Raúl Benítez', $uno['contacto']['nombre']);
        $this->assertSame('Ferretería Benítez', $uno['contacto']['negocio']);
        $this->assertSame($enviado['telefono'], $uno['contacto']['whatsapp']);
        $this->assertSame('raul@ferreteria.test', $uno['contacto']['email']);

        $this->assertSame('facebook', $uno['atribucion']['utm_source']);
        $this->assertSame('120200000003', $uno['atribucion']['ad_id']);
        $this->assertNull($uno['reunion'], 'Sin reunión mientras no reserve.');

        /* Reserva (sin calendario: a coordinar) y vuelve a pedir. */
        $this->reservar_turno($enviado['uuid'], ['dia' => '2026-12-03', 'franja' => 'tarde'])->assertStatus(201);
        $con_reunion = $this->cuestionarios_de($lead_id)->json('cuestionarios.0.reunion');
        $this->assertSame('a_coordinar', $con_reunion['estado']);
        $this->assertNotEmpty($con_reunion['texto']);
        $this->assertArrayHasKey('meet_url', $con_reunion);
    }

    /**
     * CA15. Un lead que contestó dos veces trae los dos, con el más nuevo primero (hasta 10).
     *
     * @return void
     */
    public function test_mas_nuevo_primero(): void
    {
        $this->loguear_a($this->crear_admin_del_tablero('Lucas'));
        $telefono = $this->telefono_nuevo();

        $primero = $this->enviar($this->cuerpo('tibio', ['whatsapp' => $telefono['entrada']]));
        $primero->assertStatus(201);
        Carbon::setTestNow(Carbon::now()->addMinutes(30));
        $segundo = $this->enviar($this->cuerpo('calificado', ['whatsapp' => $telefono['entrada']]));
        $segundo->assertStatus(201);

        $lead = \App\Models\Lead::query()->where('phone', $telefono['normalizado'])->firstOrFail();
        $lista = $this->cuestionarios_de((int) $lead->id)->assertStatus(200)->json('cuestionarios');

        $this->assertSame([$segundo->json('uuid'), $primero->json('uuid')], array_column($lista, 'uuid'), 'El más nuevo primero.');
        $this->assertSame(['calificado', 'tibio'], array_column($lista, 'resultado'));
    }

    /**
     * CA15. Sin autenticación, la ruta es un 401: las respuestas de un lead no son públicas.
     *
     * @return void
     */
    public function test_sin_auth_401(): void
    {
        $enviado = $this->enviar_y_obtener('calificado');

        $this->cuestionarios_de((int) $enviado['lead']->id)->assertStatus(401);
    }

    /**
     * CA15. Un lead que nunca contestó el cuestionario: 200 con `cuestionarios: []` (la ficha no muestra nada).
     *
     * @return void
     */
    public function test_lead_sin_cuestionarios(): void
    {
        $this->loguear_a($this->crear_admin_del_tablero('Lucas'));
        $lead = $this->crear_lead_del_tablero('contactado');

        $respuesta = $this->cuestionarios_de((int) $lead->id);

        $respuesta->assertStatus(200);
        $this->assertSame([], $respuesta->json('cuestionarios'));
    }
}
