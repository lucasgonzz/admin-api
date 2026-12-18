<?php

namespace Tests\Feature\DiagnosticoEmbudoPropio;

use App\Models\Lead;

/**
 * U2 de la misión diagnostico-embudo-propio: el módulo Leads no lista ni cuenta a los leads del embudo del diagnóstico (`fuera_del_embudo_motivo =
 * diagnostico_web` y sin `ctwa_clid`). Criterios CA10 y CA13 (parte API) del PLAN.
 *
 * Escenario: un lead A «normal» y un lead M marcado como del diagnóstico, los dos con un mensaje entrante sin leer ni responder. Como la base de los
 * tests puede traer otros leads, los contadores se miden por DIFERENCIA contra una lectura previa y las listas por la presencia de los ids.
 *
 * 🔴 Hoy están EN ROJO: ninguna consulta mira la marca, así que M aparece y cuenta en todo.
 */
class SeparacionDelModuloLeadsTest extends BaseDeLaSeparacionDeLeads
{
    /**
     * Los ids de las filas de una respuesta de lista (`data` de la bandeja de chats o `models.data` del listado de leads).
     *
     * @param \Illuminate\Testing\TestResponse $respuesta
     * @param string                           $clave     Ruta de la lista en el JSON.
     *
     * @return array<int, int>
     */
    private function ids_de(\Illuminate\Testing\TestResponse $respuesta, string $clave): array
    {
        $ids = [];
        foreach ((array) $respuesta->json($clave) as $fila) {
            $ids[] = (int) $fila['id'];
        }

        return $ids;
    }

    /**
     * Suma de `total` y de `sin_responder` de las tarjetas de estado (versión 2) del módulo Leads.
     *
     * @param string $parametros Query string (por ejemplo `&incluir_diagnosticos=1`).
     *
     * @return array{total: int, sin_responder: int}
     */
    private function sumas_de_las_tarjetas(string $parametros = ''): array
    {
        $respuesta = $this->getJson('/api/admin/lead/status-cards?version=2' . $parametros);
        $respuesta->assertStatus(200);
        $suma = ['total' => 0, 'sin_responder' => 0];
        foreach ($respuesta->json('cards') as $tarjeta) {
            $suma['total']         += (int) $tarjeta['total'];
            $suma['sin_responder'] += (int) $tarjeta['sin_responder'];
        }

        return $suma;
    }

    /**
     * Lo que cuentan hoy los badges del menú Leads y la tarjeta del panel de inicio.
     *
     * @return array{no_leidos: int, no_leidos_contactado: int, sin_responder_inicio: int}
     */
    private function contadores(): array
    {
        $badges = $this->getJson('/api/admin/lead/unread-badges');
        $badges->assertStatus(200);
        $inicio = $this->getJson('/api/admin/inicio/tarjetas');
        $inicio->assertStatus(200);

        return [
            'no_leidos'            => (int) $badges->json('unread_total'),
            'no_leidos_contactado' => (int) ($badges->json('unread_by_status.contactado') ?? 0),
            'sin_responder_inicio' => (int) $inicio->json('leads_sin_responder'),
        ];
    }

    /**
     * CA10. El lead marcado no se lista en `GET lead/chats` ni en `GET lead`, y no suma a los badges de no leídos, a las tarjetas de estado ni al
     * «sin responder» del panel de inicio; el lead normal con el mismo mensaje sí.
     *
     * @return void
     */
    public function test_listados_y_contadores_lo_excluyen(): void
    {
        $this->fijar_embudo_propio(true);
        $contadores_antes = $this->contadores();
        $tarjetas_antes   = $this->sumas_de_las_tarjetas();

        $marcado = $this->crear_lead_del_modulo('Zeta Marcado', true);
        $this->dejar_entrante_sin_leer($marcado);

        /* Con sólo el marcado en la base: nada cambia en los contadores. */
        $this->assertSame($contadores_antes, $this->contadores(), 'El lead del diagnóstico no cuenta en los badges ni en el inicio.');
        $this->assertSame($tarjetas_antes, $this->sumas_de_las_tarjetas(), 'El lead del diagnóstico no cuenta en las tarjetas de estado.');

        /* Un lead normal con el mismo mensaje: sí cuenta (control de que el escenario sirve). */
        $normal = $this->crear_lead_del_modulo('Zeta Normal', false);
        $this->dejar_entrante_sin_leer($normal);
        $despues = $this->contadores();
        $this->assertSame($contadores_antes['no_leidos'] + 1, $despues['no_leidos'], 'Control: el lead normal suma un no leído.');
        $this->assertSame($contadores_antes['no_leidos_contactado'] + 1, $despues['no_leidos_contactado']);
        $this->assertSame($contadores_antes['sin_responder_inicio'] + 1, $despues['sin_responder_inicio']);
        $tarjetas = $this->sumas_de_las_tarjetas();
        $this->assertSame($tarjetas_antes['total'] + 1, $tarjetas['total']);
        $this->assertSame($tarjetas_antes['sin_responder'] + 1, $tarjetas['sin_responder']);

        /* Las listas. */
        $chats = $this->getJson('/api/admin/lead/chats?q=Zeta&per_page=200');
        $chats->assertStatus(200);
        $this->assertSame([(int) $normal->id], $this->ids_de($chats, 'data'), 'La bandeja de chats sólo trae al lead normal.');
        $chats_sin_responder = $this->getJson('/api/admin/lead/chats?q=Zeta&sin_responder=1&per_page=200');
        $this->assertSame([(int) $normal->id], $this->ids_de($chats_sin_responder, 'data'), 'El filtro «sin responder» tampoco trae al marcado.');

        $leads = $this->getJson('/api/admin/lead?page=1&per_page=200');
        $leads->assertStatus(200);
        $ids = $this->ids_de($leads, 'models.data');
        $this->assertContains((int) $normal->id, $ids);
        $this->assertNotContains((int) $marcado->id, $ids, 'El listado de leads no trae al del diagnóstico.');
    }

    /**
     * CA10. Con `incluir_diagnosticos=1` los listados y las tarjetas de estado SÍ traen al lead marcado (la casilla «Incluir diagnósticos web» de la bandeja).
     *
     * @return void
     */
    public function test_incluir_diagnosticos(): void
    {
        $this->fijar_embudo_propio(true);
        $tarjetas_antes_con = $this->sumas_de_las_tarjetas('&incluir_diagnosticos=1');

        $marcado = $this->crear_lead_del_modulo('Zeta Marcado', true);
        $this->dejar_entrante_sin_leer($marcado);

        /* Control: sin la casilla el lead marcado no está (así la casilla es lo que lo trae). */
        $sin_casilla = $this->getJson('/api/admin/lead/chats?q=Zeta&per_page=200');
        $sin_casilla->assertStatus(200);
        $this->assertSame([], $this->ids_de($sin_casilla, 'data'), 'Sin la casilla, la bandeja no trae al lead del diagnóstico.');

        $chats = $this->getJson('/api/admin/lead/chats?q=Zeta&per_page=200&incluir_diagnosticos=1');
        $chats->assertStatus(200);
        $this->assertSame([(int) $marcado->id], $this->ids_de($chats, 'data'), 'Con la casilla, la bandeja trae al lead del diagnóstico.');

        $leads = $this->getJson('/api/admin/lead?page=1&per_page=200&incluir_diagnosticos=1');
        $leads->assertStatus(200);
        $this->assertContains((int) $marcado->id, $this->ids_de($leads, 'models.data'), 'Con la casilla, el listado de leads lo trae.');

        $tarjetas = $this->sumas_de_las_tarjetas('&incluir_diagnosticos=1');
        $this->assertSame($tarjetas_antes_con['total'] + 1, $tarjetas['total'], 'Con la casilla, las tarjetas lo cuentan.');
        $this->assertSame($tarjetas_antes_con['sin_responder'] + 1, $tarjetas['sin_responder']);
    }

    /**
     * CA10. Un lead marcado que tiene `ctwa_clid` (llegó por un anuncio de WhatsApp) SÍ aparece: la definición de «lead del embudo del diagnóstico» exige click id vacío.
     *
     * @return void
     */
    public function test_con_ctwa_aparece(): void
    {
        $this->fijar_embudo_propio(true);
        $con_anuncio = $this->crear_lead_del_modulo('Zeta Anuncio', true, ['ctwa_clid' => 'AR-clic-de-prueba-123']);
        $this->dejar_entrante_sin_leer($con_anuncio);

        $chats = $this->getJson('/api/admin/lead/chats?q=Zeta&per_page=200');
        $chats->assertStatus(200);
        $this->assertSame([(int) $con_anuncio->id], $this->ids_de($chats, 'data'), 'El marcado con ctwa_clid vuelve a Leads solo.');
    }

    /**
     * CA10. La ficha no se filtra: `GET lead/chats/{id}` y `GET lead/{id}` del lead marcado siguen devolviendo 200 («Ficha del lead» desde Diagnósticos).
     *
     * @return void
     */
    public function test_ficha_abre(): void
    {
        $this->fijar_embudo_propio(true);
        $marcado = $this->crear_lead_del_modulo('Zeta Marcado', true);
        $this->dejar_entrante_sin_leer($marcado);

        $this->getJson('/api/admin/lead/chats/' . $marcado->id)->assertStatus(200)->assertJsonPath('data.id', (int) $marcado->id);
        $this->getJson('/api/admin/lead/' . $marcado->id)->assertStatus(200);
    }

    /**
     * CA10. Con el interruptor APAGADO el módulo Leads se comporta como hoy: la marca existente no excluye a nadie.
     *
     * @return void
     */
    public function test_con_el_interruptor_apagado_no_excluye(): void
    {
        $this->fijar_embudo_propio(false);
        $marcado = $this->crear_lead_del_modulo('Zeta Marcado', true);
        $this->dejar_entrante_sin_leer($marcado);

        $chats = $this->getJson('/api/admin/lead/chats?q=Zeta&per_page=200');
        $chats->assertStatus(200);
        $this->assertSame([(int) $marcado->id], $this->ids_de($chats, 'data'), 'Apagado el interruptor, el lead marcado se ve en Leads como antes.');
    }

    /**
     * CA13 (API). El listado de diagnósticos trae `lead.mensajes_sin_leer_principal` = cantidad de mensajes entrantes sin leer del lead en el número principal;
     * un mensaje leído por Lucas no cuenta y un lead sin mensajes trae 0.
     *
     * @return void
     */
    public function test_mensajes_sin_leer_principal(): void
    {
        $this->fijar_embudo_propio(true);
        $enviado = $this->diagnostico('tibio');
        $lead    = $enviado['lead'];
        $this->assertNotNull($lead, 'Precondición: el tibio tiene lead.');

        $sin_mensajes = $this->getJson('/api/admin/cuestionarios?per_page=50');
        $sin_mensajes->assertStatus(200);
        $this->assertSame(0, (int) $this->fila_de_la_lista($sin_mensajes, (int) $enviado['cuestionario']->id)['lead']['mensajes_sin_leer_principal'], 'Sin mensajes: 0.');

        $this->dejar_entrante_sin_leer($lead, 'Hola, soy el de la ferretería');
        $leido = $this->dejar_entrante_sin_leer($lead, 'Ya lo leí');
        \Illuminate\Support\Facades\DB::table('lead_message_reads')->insert([
            'lead_message_id' => $leido->id, 'admin_id' => $this->lucas->id, 'read_at' => now(),
        ]);

        $con_mensajes = $this->getJson('/api/admin/cuestionarios?per_page=50');
        $con_mensajes->assertStatus(200);
        $fila = $this->fila_de_la_lista($con_mensajes, (int) $enviado['cuestionario']->id);
        $this->assertSame(1, (int) $fila['lead']['mensajes_sin_leer_principal'], 'Cuenta el entrante sin leer y no el que Lucas ya leyó.');
        $this->assertSame((int) $lead->id, (int) $fila['lead']['id'], 'El lead trae su id para el link a la ficha.');
    }

    /**
     * Una fila del listado de diagnósticos por id (falla el test si no está).
     *
     * @param \Illuminate\Testing\TestResponse $respuesta
     * @param int                              $id
     *
     * @return array<string, mixed>
     */
    private function fila_de_la_lista(\Illuminate\Testing\TestResponse $respuesta, int $id): array
    {
        foreach ($respuesta->json('cuestionarios') as $fila) {
            if ((int) $fila['id'] === $id) {
                return $fila;
            }
        }
        $this->fail('El diagnóstico ' . $id . ' no está en el listado.');
    }
}
