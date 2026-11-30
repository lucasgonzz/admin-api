<?php

namespace Tests\Feature\TableroDeJuan;

/**
 * Misión simulacion-embudo-perfiles, unidad U9 (criterio CA44 del PLAN): el buscador de leads por nombre
 * (`GET lead-tablero/candidatos`, el que usa el agente cuando Juan manda un audio) devuelve `unico` cuando hay UN solo candidato.
 *
 * El caso de la simulación del 28/11: buscar «Alina» con un único lead Alina daba `ambiguo` (el nombre solo vale 50 puntos y `unico`
 * pedía 80), y el agente de Juan no podía registrar la llamada sin preguntar. Con un solo candidato en la lista no hay a quién
 * confundir; con DOS que contienen todo el texto sigue siendo `ambiguo`.
 *
 * Los nombres del test son poco comunes a propósito (la base de testing puede traer leads reales).
 *
 * Tests de aceptación EN ROJO: hoy el nombre solo nunca llega a `unico`.
 */
class CandidatoUnicoPorNombreTest extends BaseDelTableroDeJuan
{
    /**
     * Siembra el tablero y loguea a un admin común (el agente usa la misma ruta con su token).
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->sembrar_el_tablero();
        $this->loguear_a($this->crear_admin_del_tablero('Lucas'));
    }

    /**
     * Pide los candidatos.
     *
     * @param array<string, string> $query
     *
     * @return \Illuminate\Testing\TestResponse
     */
    private function buscar(array $query)
    {
        return $this->getJson('/api/admin/lead-tablero/candidatos?' . http_build_query($query));
    }

    /**
     * CA44. Un solo lead «Zulemita» en el universo: `q=Zulemita` da `unico` y trae a ese lead primero.
     *
     * @return void
     */
    public function test_un_solo_candidato_es_unico(): void
    {
        $lead = $this->crear_lead_del_tablero('contactado', ['contact_name' => 'Zulemita Paz', 'company_name' => 'Textil Zulema']);

        $respuesta = $this->buscar(['q' => 'Zulemita']);

        $respuesta->assertStatus(200);
        $this->assertCount(1, $respuesta->json('models'), 'Precondición: hay un solo candidato.');
        $this->assertSame((int) $lead->id, (int) $respuesta->json('models.0.lead_id'));
        $this->assertSame('unico', $respuesta->json('decision'), 'Con un solo candidato no hay a quién confundir.');
    }

    /**
     * CA44. Dos leads «Zulemita» (los dos contienen todo el texto buscado): `ambiguo`. Con el primero solo, la misma búsqueda era
     * `unico`: lo que cambia la decisión es que llegó el segundo.
     *
     * @return void
     */
    public function test_dos_con_el_mismo_nombre_son_ambiguos(): void
    {
        $this->crear_lead_del_tablero('contactado', ['contact_name' => 'Zulemita Paz', 'company_name' => 'Textil Zulema']);
        $this->assertSame('unico', $this->buscar(['q' => 'Zulemita'])->json('decision'), 'Control: con un solo Zulemita la búsqueda es única.');

        $this->crear_lead_del_tablero('contactado', ['contact_name' => 'Zulemita Rey', 'company_name' => 'Kiosco Rey']);

        $respuesta = $this->buscar(['q' => 'Zulemita']);

        $respuesta->assertStatus(200);
        $this->assertCount(2, $respuesta->json('models'), 'Precondición: hay dos candidatos.');
        $this->assertSame('ambiguo', $respuesta->json('decision'), 'Con dos que contienen el texto el servidor no elige.');
    }
}
