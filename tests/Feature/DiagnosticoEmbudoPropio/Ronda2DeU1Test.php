<?php

namespace Tests\Feature\DiagnosticoEmbudoPropio;

use App\Models\AdminSetting;
use App\Models\LeadEventoMeta;
use App\Services\Prueba\PruebaSettings;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

/**
 * Ronda 2 de la unidad U1 (misión diagnostico-embudo-propio): los tres hallazgos de la revisión.
 *
 *  - H1: «No sirve» en el diagnóstico MÁS NUEVO de una persona la saca del seguimiento (no se reabre con uno anterior sin marca).
 *  - H2: el estado y el mensaje de Meta reflejan lo que de verdad pasó (fila existente en cada estado; reunión sin canal, con compra o con la etapa ya registrada).
 *  - N1: la conversación del diagnóstico trae `meta_lead_bueno` del lead.
 */
class Ronda2DeU1Test extends BaseDelEmbudoPropio
{
    const CLAVE = 'clave-de-prueba';

    /**
     * Los ids de todos los diagnósticos que devuelve el seguimiento (recorre las páginas).
     *
     * @return array<int, int>
     */
    private function ids_del_seguimiento(): array
    {
        config(['services.claude_task_ingest.key' => self::CLAVE]);
        $ids = [];
        for ($pagina = 1; $pagina <= 40; $pagina++) {
            $this->app['auth']->forgetGuards();
            $this->flushHeaders();
            $respuesta = $this->withHeaders(['X-Claude-Task-Key' => self::CLAVE])
                ->getJson('/api/claude/diagnosticos/seguimiento?dias=60&por_pagina=25&pagina=' . $pagina);
            $respuesta->assertStatus(200);
            $lista = $respuesta->json('diagnosticos');
            if (empty($lista)) {
                break;
            }
            foreach ($lista as $diagnostico) {
                $ids[] = (int) $diagnostico['id'];
            }
        }

        return $ids;
    }

    /** H1: el más nuevo de la persona es «No sirve» y el anterior no tiene marca: la persona queda afuera. */
    public function test_h1_no_sirve_en_el_mas_nuevo_saca_a_la_persona(): void
    {
        $telefono = $this->telefono_nuevo()['normalizado'];
        $viejo    = $this->crear_diagnostico_directo('tibio', Carbon::now()->subDays(3)->toDateTimeString(), ['telefono' => $telefono]);
        $nuevo    = $this->crear_diagnostico_directo('calificado', Carbon::now()->subDays(1)->toDateTimeString(), ['telefono' => $telefono]);
        $this->fijar_marca((int) $nuevo->id, 'no_sirve');

        $ids = $this->ids_del_seguimiento();

        $this->assertNotContains((int) $nuevo->id, $ids, 'El «No sirve» no se sigue.');
        $this->assertNotContains((int) $viejo->id, $ids, 'El anterior sin marca no reabre a la persona.');
    }

    /** H1 al revés: el viejo es «No sirve» y el nuevo no tiene marca: la persona SÍ se sigue (por el nuevo). */
    public function test_h1_viejo_no_sirve_y_nuevo_sin_marca_si_aparece(): void
    {
        $telefono = $this->telefono_nuevo()['normalizado'];
        $viejo    = $this->crear_diagnostico_directo('tibio', Carbon::now()->subDays(3)->toDateTimeString(), ['telefono' => $telefono]);
        $nuevo    = $this->crear_diagnostico_directo('calificado', Carbon::now()->subDays(1)->toDateTimeString(), ['telefono' => $telefono]);
        $this->fijar_marca((int) $viejo->id, 'no_sirve');

        $ids = $this->ids_del_seguimiento();

        $this->assertContains((int) $nuevo->id, $ids, 'El nuevo sin marca se sigue.');
        $this->assertNotContains((int) $viejo->id, $ids, 'Uno por persona.');
    }

    /** H1 con lead: dos diagnósticos del mismo lead con teléfonos distintos y el más nuevo «No sirve»: la persona queda afuera. */
    public function test_h1_el_mismo_lead_con_el_mas_nuevo_no_sirve_queda_afuera(): void
    {
        $lead  = $this->crear_lead_del_tablero('nuevo', ['origen' => 'landing']);
        $viejo = $this->crear_diagnostico_directo('tibio', Carbon::now()->subDays(3)->toDateTimeString(), ['lead_id' => $lead->id]);
        $nuevo = $this->crear_diagnostico_directo('tibio', Carbon::now()->subDays(1)->toDateTimeString(), ['lead_id' => $lead->id]);
        $this->fijar_marca((int) $nuevo->id, 'no_sirve');

        $ids = $this->ids_del_seguimiento();

        $this->assertNotContains((int) $nuevo->id, $ids);
        $this->assertNotContains((int) $viejo->id, $ids, 'Es la misma persona (mismo lead): no se reabre.');
    }

    /**
     * Un tibio con LeadBueno ya marcado y la fila llevada al estado pedido; devuelve el diagnóstico.
     *
     * @param string $estado Estado al que se fuerza la fila `LeadBueno`.
     *
     * @return array<string, mixed>
     */
    private function bueno_con_fila_en(string $estado): array
    {
        Queue::fake();
        $enviado = $this->diagnostico('tibio', Carbon::now()->subDays(2));
        $this->marcar_como((int) $enviado['cuestionario']->id, 'bueno')->assertStatus(200);
        DB::table('lead_eventos_meta')->where('lead_id', $enviado['lead']->id)->where('evento', self::EVENTO_LEAD_BUENO)->update(['estado' => $estado]);
        $this->marcar_como((int) $enviado['cuestionario']->id, 'no_sirve')->assertStatus(200);

        return $enviado;
    }

    /** H2: fila ya enviada o pendiente: «ya registrado», con el texto que corresponde a cada una. */
    public function test_h2_lead_bueno_ya_enviado_o_en_camino(): void
    {
        $enviado   = $this->bueno_con_fila_en('enviado');
        $respuesta = $this->marcar_como((int) $enviado['cuestionario']->id, 'bueno');
        $this->assertSame('ya_registrado', $respuesta->json('meta.estado'));
        $this->assertSame('Meta ya tenía el aviso de que este lead fue bueno.', $respuesta->json('meta.mensaje'));

        $en_camino = $this->bueno_con_fila_en('pendiente');
        $respuesta = $this->marcar_como((int) $en_camino['cuestionario']->id, 'bueno');
        $this->assertSame('ya_registrado', $respuesta->json('meta.estado'));
        $this->assertSame('El aviso a Meta ya está en camino.', $respuesta->json('meta.mensaje'));
    }

    /** H2: fila existente `sin_configurar`, `error` u `omitido`: el estado y el mensaje son los de la fila, no «ya registrado». */
    public function test_h2_lead_bueno_con_fila_sin_configurar_error_u_omitida(): void
    {
        $sin_config = $this->bueno_con_fila_en('sin_configurar');
        $r          = $this->marcar_como((int) $sin_config['cuestionario']->id, 'bueno');
        $this->assertSame('sin_configurar', $r->json('meta.estado'));
        $this->assertSame('Falta configurar el píxel: se manda cuando esté.', $r->json('meta.mensaje'));

        $con_error = $this->bueno_con_fila_en('error');
        $r         = $this->marcar_como((int) $con_error['cuestionario']->id, 'bueno');
        $this->assertSame('error', $r->json('meta.estado'));
        $this->assertSame('El aviso a Meta falló y se va a reintentar.', $r->json('meta.mensaje'));

        /* Omitida por la ventana: se marca Bueno a los 8 días y se vuelve a marcar. */
        Queue::fake();
        $viejo = $this->diagnostico('tibio', Carbon::now()->subDays(8));
        $this->marcar_como((int) $viejo['cuestionario']->id, 'bueno')->assertStatus(200);
        $r = $this->marcar_como((int) $viejo['cuestionario']->id, 'bueno');
        $this->assertSame('omitido', $r->json('meta.estado'));
        $this->assertSame('Meta ya no lo puede atribuir al anuncio: el diagnóstico tiene más de 7 días. Quedó marcado como Bueno, pero no se le avisó a Meta.', $r->json('meta.mensaje'));

        /* Omitida por ensayo (lead de ensayo): vuelve a decir que es un ensayo. */
        $correo = 'ensayo-ronda2@ejemplo.test';
        AdminSetting::set(PruebaSettings::KEY_ENSAYO_CORREOS, $correo);
        $ensayo = $this->diagnostico('tibio', Carbon::now()->subDays(1));
        DB::table('leads')->where('id', $ensayo['lead']->id)->update(['email' => $correo]);
        $this->marcar_como((int) $ensayo['cuestionario']->id, 'bueno')->assertStatus(200);
        $r = $this->marcar_como((int) $ensayo['cuestionario']->id, 'bueno');
        $this->assertSame('ensayo', $r->json('meta.estado'));
        $this->assertSame('Es un ensayo: no se le avisa a Meta.', $r->json('meta.mensaje'));
        AdminSetting::set(PruebaSettings::KEY_ENSAYO_CORREOS, '');
    }

    /** Un tibio de la web sin nada registrado, listo para «Tuvo reunión». */
    private function tibio_para_reunion(): array
    {
        Queue::fake();

        return $this->diagnostico('tibio', Carbon::now()->subDays(2));
    }

    /** H2: «Tuvo reunión» en un lead sin canal de medición dice que no se pudo avisar, no «Meta ya tenía esta etapa». */
    public function test_h2_reunion_sin_canal(): void
    {
        $enviado = $this->tibio_para_reunion();
        DB::table('leads')->where('id', $enviado['lead']->id)->update(['origen' => 'otro', 'ctwa_clid' => null]);
        $filas_antes = $this->cantidad_de_filas_de_meta();

        $r = $this->marcar_reunion_realizada((int) $enviado['cuestionario']->id, true);
        $r->assertStatus(200);
        $this->assertSame('sin_canal', $r->json('meta.estado'));
        $this->assertSame('No se pudo avisar a Meta: el lead no tiene canal de medición (ni anuncio de WhatsApp ni web).', $r->json('meta.mensaje'));
        $this->assertSame($filas_antes, $this->cantidad_de_filas_de_meta());
    }

    /** H2: «Tuvo reunión» en un lead que ya figura como comprador no agrega la etapa y lo dice. */
    public function test_h2_reunion_con_compra_ya_registrada(): void
    {
        $enviado = $this->tibio_para_reunion();
        LeadEventoMeta::create([
            'lead_id' => $enviado['lead']->id, 'canal' => LeadEventoMeta::CANAL_WEB, 'evento' => 'Purchase', 'estado' => LeadEventoMeta::ESTADO_ENVIADO,
            'event_id' => 'cc-lead-' . $enviado['lead']->id . '-web-purchase', 'event_time' => Carbon::now()->subDay(), 'intentos' => 1,
        ]);

        $r = $this->marcar_reunion_realizada((int) $enviado['cuestionario']->id, true);
        $this->assertSame('ya_compro', $r->json('meta.estado'));
        $this->assertSame('El lead ya figura como comprador en Meta: no se agrega esta etapa.', $r->json('meta.mensaje'));
    }

    /** H2: «Tuvo reunión» con la etapa ya registrada en cada estado de la fila. */
    public function test_h2_reunion_con_la_etapa_ya_registrada(): void
    {
        $esperado = [
            'enviado'        => ['sin_cambios', 'Meta ya tenía esta etapa del lead: no se manda nada nuevo.'],
            'pendiente'      => ['sin_cambios', 'Meta ya tenía esta etapa del lead: no se manda nada nuevo.'],
            'sin_configurar' => ['sin_configurar', 'Falta configurar el píxel: se manda cuando esté.'],
            'error'          => ['error', 'El aviso de esta etapa a Meta falló y se va a reintentar.'],
            'omitido'        => ['omitido', 'Esta etapa quedó omitida para Meta: no se manda.'],
        ];
        foreach ($esperado as $estado => $par) {
            $enviado = $this->tibio_para_reunion();
            LeadEventoMeta::create([
                'lead_id' => $enviado['lead']->id, 'canal' => LeadEventoMeta::CANAL_WEB, 'evento' => 'Schedule', 'estado' => $estado,
                'event_id' => 'cc-lead-' . $enviado['lead']->id . '-web-schedule', 'event_time' => Carbon::now()->subDay(), 'intentos' => 1,
            ]);

            $r = $this->marcar_reunion_realizada((int) $enviado['cuestionario']->id, true);
            $this->assertSame($par[0], $r->json('meta.estado'), 'Fila en ' . $estado);
            $this->assertSame($par[1], $r->json('meta.mensaje'), 'Fila en ' . $estado);
        }
    }

    /** N1: la conversación del diagnóstico trae el estado del LeadBueno del lead. */
    public function test_n1_la_conversacion_trae_meta_lead_bueno(): void
    {
        config(['cuestionario.conversacion_admin_ids' => [(int) $this->lucas->id]]);
        Queue::fake();
        $enviado = $this->diagnostico('tibio', Carbon::now()->subDays(2));
        $id      = (int) $enviado['cuestionario']->id;

        $sin_marca = $this->getJson('/api/admin/cuestionarios/' . $id . '/conversacion');
        $sin_marca->assertStatus(200);
        $this->assertNull($sin_marca->json('cuestionario.meta_lead_bueno'), 'Sin aviso a Meta, null.');

        $this->marcar_como($id, 'bueno')->assertStatus(200);
        $con_marca = $this->getJson('/api/admin/cuestionarios/' . $id . '/conversacion');
        $con_marca->assertStatus(200);
        $this->assertSame(LeadEventoMeta::ESTADO_PENDIENTE, $con_marca->json('cuestionario.meta_lead_bueno.estado'));
        $this->assertArrayHasKey('motivo', $con_marca->json('cuestionario.meta_lead_bueno'));
    }
}
