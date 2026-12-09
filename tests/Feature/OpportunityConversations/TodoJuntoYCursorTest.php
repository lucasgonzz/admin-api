<?php

namespace Tests\Feature\OpportunityConversations;

/**
 * CA5 — «Todo junto»: los tres canales mezclados por (momento, rango del canal, id) y paginados con el cursor opaco
 * `antes_de`, sin repetir ni saltear mensajes, ni siquiera con mensajes de canales distintos en el MISMO segundo.
 */
class TodoJuntoYCursorTest extends BaseDeConversaciones
{
    /**
     * Recorre `todo` de a `$limite` hasta que `hay_mas` sea false.
     *
     * @param int $oportunidad_id Oportunidad.
     * @param int $limite         Tamaño de página.
     *
     * @return array<int, array<int, string>> Ids por página, cada página en orden ascendente.
     */
    private function recorrer_todo(int $oportunidad_id, int $limite): array
    {
        $paginas = [];
        $antes   = null;

        for ($vuelta = 0; $vuelta < 50; $vuelta++) {
            $query = ['limite' => $limite];
            if ($antes !== null) {
                $query['antes_de'] = $antes;
            }

            $r = $this->pedir_mensajes($oportunidad_id, 'todo', $query)->assertOk();
            $this->assertSame('todo', $r->json('canal'));

            $paginas[] = array_column($r->json('mensajes'), 'id');

            if (! $r->json('hay_mas')) {
                $this->assertNull($r->json('antes_de'), 'Sin más páginas, antes_de es null.');

                return $paginas;
            }

            $this->assertNotNull($r->json('antes_de'));
            $antes = $r->json('antes_de');
        }

        $this->fail('El recorrido no terminó: el cursor no avanza.');
    }

    /**
     * CA5 — Los 4 más nuevos de los 10, ascendentes; y recorriendo con `antes_de` salen exactamente los 10 ids, sin
     * repetidos ni faltantes, en el orden total.
     *
     * @return void
     */
    public function test_todo_junto_pagina_sin_huecos_ni_repetidos(): void
    {
        $this->admin_logueado();
        $s = $this->sembrar_conversaciones();

        $l = $s['ids']['lead'];
        $t = $s['ids']['soporte'];
        $p = $s['ids']['personal'];

        // Orden total esperado: 09:00 p, 09:30 p, 10:00 l, 10:01 l, 10:05 l, 10:10 l, 11:00 s, 11:01 s, 11:15 p, 11:30 s.
        $esperado = [
            'personal:' . $p[0], 'personal:' . $p[1],
            'lead:' . $l[0], 'lead:' . $l[1], 'lead:' . $l[2], 'lead:' . $l[3],
            'soporte:' . $t[0], 'soporte:' . $t[1], 'personal:' . $p[2], 'soporte:' . $t[2],
        ];

        $primera = $this->pedir_mensajes($s['op'], 'todo', ['limite' => 4])->assertOk();
        $this->assertSame(array_slice($esperado, 6, 4), array_column($primera->json('mensajes'), 'id'));
        $this->assertTrue($primera->json('hay_mas'));
        $this->assertNotNull($primera->json('antes_de'));

        $paginas = $this->recorrer_todo((int) $s['op']->id, 4);
        $this->assertCount(3, $paginas);
        $this->assertCount(4, $paginas[0]);
        $this->assertCount(4, $paginas[1]);
        $this->assertCount(2, $paginas[2]);

        // Las páginas van de la más nueva a la más vieja: se rearma el hilo completo anteponiendo cada página.
        $hilo = [];
        foreach ($paginas as $pagina) {
            $hilo = array_merge($pagina, $hilo);
        }
        $this->assertSame($esperado, $hilo);
        $this->assertSame(10, count(array_unique($hilo)));

        // Con una página que alcanza para todo no hay más.
        $todo = $this->pedir_mensajes($s['op'], 'todo', ['limite' => 100])->assertOk();
        $this->assertSame($esperado, array_column($todo->json('mensajes'), 'id'));
        $this->assertFalse($todo->json('hay_mas'));
        $this->assertNull($todo->json('antes_de'));
    }

    /**
     * CA5 — Un mensaje por canal en el MISMO segundo (más dos del mismo canal en ese segundo): el orden es
     * momento, rango (lead, soporte, personal) y id, y la paginación de a 1 y de a 2 no duplica ni saltea ninguno.
     *
     * @return void
     */
    public function test_empates_en_el_mismo_segundo(): void
    {
        $this->admin_logueado();

        $lead   = $this->crear_lead(['phone' => '0351 15 717-8716']);
        $client = $this->crear_cliente(['phone' => '+54 9 351 717-8716']);
        $lead->promoted_client_id = (int) $client->id;
        $lead->save();
        $op = $this->oportunidad_de_leads($lead->fresh());

        $ticket = $this->ticket_de($client, 'whatsapp');
        $mismo  = $this->a_las('10:00:00');

        $temprano  = $this->mensaje_de_lead($lead, 'lead', $this->a_las('09:59:59'), 'Antes de todo');
        $lead_a    = $this->mensaje_de_lead($lead, 'lead', $mismo, 'Lead A');
        $lead_b    = $this->mensaje_de_lead($lead, 'sistema', $mismo, 'Lead B');
        $soporte_a = $this->mensaje_de_soporte($ticket, 'user', $mismo, 'Soporte A');
        $personal  = $this->sembrar_personal(['cuerpo' => 'Personal A', 'sent_at' => $mismo]);
        $tarde     = $this->mensaje_de_lead($lead, 'lead', $this->a_las('10:00:01'), 'Despues de todo');

        $esperado = [
            'lead:' . $temprano->id,
            'lead:' . $lead_a->id,
            'lead:' . $lead_b->id,
            'soporte:' . $soporte_a->id,
            'personal:' . $personal,
            'lead:' . $tarde->id,
        ];

        foreach ([1, 2, 3] as $limite) {
            $paginas = $this->recorrer_todo((int) $op->id, $limite);

            $hilo = [];
            foreach ($paginas as $pagina) {
                $hilo = array_merge($pagina, $hilo);
            }

            $this->assertSame($esperado, $hilo, 'Con limite=' . $limite . ' el hilo tiene que ser exacto.');
        }
    }

    /**
     * CA5 — Un cursor mal formado es 422 `cursor_invalido`, en «todo» y en un canal puntual. Con un cursor válido el mismo
     * pedido responde 200 (así el 422 no puede ser de una ruta que falta).
     *
     * @return void
     */
    public function test_cursor_invalido_422(): void
    {
        $this->admin_logueado();
        $s = $this->sembrar_conversaciones();

        $valido = $this->pedir_mensajes($s['op'], 'todo', ['limite' => 4])->assertOk()->json('antes_de');
        $this->pedir_mensajes($s['op'], 'todo', ['limite' => 4, 'antes_de' => $valido])->assertOk();

        foreach (['todo', 'lead', 'soporte', 'personal'] as $canal) {
            foreach (['basura', base64_encode('no|es|un-cursor'), rtrim(strtr(base64_encode('2026-11-27 11:15:00|9|79'), '+/', '-_'), '=')] as $malo) {
                $r = $this->pedir_mensajes($s['op'], $canal, ['antes_de' => $malo]);
                $r->assertStatus(422);
                $this->assertSame('cursor_invalido', $r->json('code'), 'Canal ' . $canal . ' con cursor «' . $malo . '».');
                $this->assertNotEmpty($r->json('message'));
            }
        }
    }
}
