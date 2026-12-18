<?php

namespace Tests\Feature\DiagnosticoEmbudoPropio;

/**
 * Ronda 2 de la unidad U2 (misión diagnostico-embudo-propio), hallazgo H1: la fila de chat que arma `LeadChatsController` (la de la lista y la de
 * `GET lead/chats/{id}`, que el SPA usa para refrescar un chat por Pusher) trae el campo aditivo `es_del_embudo_diagnostico`, para que el SPA no
 * meta en la bandeja de Leads a un lead del diagnóstico que escribe al número principal.
 *
 * Contrato: el campo es `true` sólo si el lead es del embudo propio (motivo `diagnostico_web`, sin `ctwa_clid`) Y el interruptor está prendido.
 * Cuando no es `true`, la fila NO lleva la clave (el SPA la lee como falso): así no cambia el contrato de claves de la fila que ya fija
 * `ListaDeChatsDeLeadsTest` para los leads comunes.
 */
class Ronda2DeU2Test extends BaseDeLaSeparacionDeLeads
{
    /**
     * Lo que dice la fila sobre el embudo del diagnóstico: ausente o falso es «no».
     *
     * @param array<string, mixed> $fila
     *
     * @return bool
     */
    private function marca_de_la_fila(array $fila): bool
    {
        return array_key_exists('es_del_embudo_diagnostico', $fila) && $fila['es_del_embudo_diagnostico'] === true;
    }

    /** `GET lead/chats/{id}` del lead marcado y con el interruptor prendido trae `es_del_embudo_diagnostico: true`. */
    public function test_la_fila_de_la_ficha_marca_al_lead_del_diagnostico(): void
    {
        $this->fijar_embudo_propio(true);
        $marcado = $this->crear_lead_del_modulo('Ronda Dos Marcado', true);
        $this->dejar_entrante_sin_leer($marcado);

        $respuesta = $this->getJson('/api/admin/lead/chats/' . $marcado->id);

        $respuesta->assertStatus(200);
        $this->assertTrue($this->marca_de_la_fila($respuesta->json('data')), 'La fila del lead del diagnóstico dice es_del_embudo_diagnostico = true.');
    }

    /** El lead común no se marca, aunque el interruptor esté prendido. */
    public function test_la_fila_del_lead_comun_no_se_marca(): void
    {
        $this->fijar_embudo_propio(true);
        $normal = $this->crear_lead_del_modulo('Ronda Dos Normal', false);
        $this->dejar_entrante_sin_leer($normal);

        $respuesta = $this->getJson('/api/admin/lead/chats/' . $normal->id);

        $respuesta->assertStatus(200);
        $this->assertFalse($this->marca_de_la_fila($respuesta->json('data')));
    }

    /** Con `ctwa_clid` el lead es de anuncio: vuelve a Leads y no se marca. */
    public function test_la_fila_del_lead_con_ctwa_clid_no_se_marca(): void
    {
        $this->fijar_embudo_propio(true);
        $de_anuncio = $this->crear_lead_del_modulo('Ronda Dos Anuncio', true, ['ctwa_clid' => 'clid-de-prueba']);
        $this->dejar_entrante_sin_leer($de_anuncio);

        $respuesta = $this->getJson('/api/admin/lead/chats/' . $de_anuncio->id);

        $respuesta->assertStatus(200);
        $this->assertFalse($this->marca_de_la_fila($respuesta->json('data')));
    }

    /** Con el interruptor apagado el módulo Leads se ve como antes: la fila del lead marcado NO dice que es del embudo. */
    public function test_con_el_interruptor_apagado_la_fila_no_se_marca(): void
    {
        $this->fijar_embudo_propio(false);
        $marcado = $this->crear_lead_del_modulo('Ronda Dos Apagado', true);
        $this->dejar_entrante_sin_leer($marcado);

        $respuesta = $this->getJson('/api/admin/lead/chats/' . $marcado->id);

        $respuesta->assertStatus(200);
        $this->assertFalse($this->marca_de_la_fila($respuesta->json('data')), 'Interruptor apagado: la fila no es del embudo propio.');
    }

    /** La lista con `incluir_diagnosticos=1` trae al marcado con la marca, y al común sin ella. */
    public function test_la_lista_con_incluir_diagnosticos_marca_solo_al_del_diagnostico(): void
    {
        $this->fijar_embudo_propio(true);
        $marcado = $this->crear_lead_del_modulo('Ronda Dos Lista Marcado', true);
        $normal  = $this->crear_lead_del_modulo('Ronda Dos Lista Normal', false);
        $this->dejar_entrante_sin_leer($marcado);
        $this->dejar_entrante_sin_leer($normal);

        $respuesta = $this->getJson('/api/admin/lead/chats?q=Ronda%20Dos%20Lista&incluir_diagnosticos=1&per_page=200');

        $respuesta->assertStatus(200);
        $por_id = [];
        foreach ($respuesta->json('data') as $fila) {
            $por_id[(int) $fila['id']] = $fila;
        }
        $this->assertArrayHasKey((int) $marcado->id, $por_id);
        $this->assertArrayHasKey((int) $normal->id, $por_id);
        $this->assertTrue($this->marca_de_la_fila($por_id[(int) $marcado->id]), 'En la lista, el del diagnóstico viene marcado.');
        $this->assertFalse($this->marca_de_la_fila($por_id[(int) $normal->id]), 'En la lista, el común no.');
    }
}
