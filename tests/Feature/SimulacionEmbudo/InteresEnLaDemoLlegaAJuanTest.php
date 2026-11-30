<?php

namespace Tests\Feature\SimulacionEmbudo;

use App\Models\AdminTask;
use App\Models\Lead;
use App\Services\LeadFlujoEntradaService;

/**
 * Misión simulacion-embudo-perfiles, ronda 2 de revisión, punto 3: el interés en la demo tiene que llegar a Juan.
 *
 * Con la validación del sí explícito (U4) el modelo que devuelve `acepto_probar` / `implementacion_pedida` SIN `cita_del_si`
 * dejaba al lead afuera de Interesados aunque hubiera dicho que sí. Ahora:
 *  (a) los bloques del prompt piden `cita_del_si` y usan el aviso nuevo de Juan;
 *  (b) red de seguridad: sin cita se toma el último mensaje del lead POSTERIOR a la oferta, si existe, es corto y no es pregunta ni
 *      muletilla (siguen protegidos Rubén —sin respuesta— y Graciela —muletilla—);
 *  (c) si igual se rechaza el sí, el mensaje no promete que Juan llama: lo convierte en una pregunta de confirmación.
 *
 * Archivo nuevo: el helper de CharlaAceptaProbarTest y los tests de aceptación (308de6eb) no se tocan.
 */
class InteresEnLaDemoLlegaAJuanTest extends BaseDeLaSimulacionEmbudo
{
    /** El aviso nuevo de Juan. */
    private const AVISO_NUEVO = 'Juan, del equipo, se va a comunicar con vos para prepararte la demo de la plataforma.';

    /** La pregunta de confirmación que reemplaza a la promesa cuando el sí no valió. */
    private const CONFIRMACION = '¿Querés que Juan se comunique con vos para prepararte la demo?';

    /**
     * La charla prendida y el espía de WhatsApp.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->prender_la_charla();
    }

    /**
     * Cantidad de tareas del embudo del lead.
     *
     * @param Lead $lead
     *
     * @return int
     */
    private function tareas_del_embudo(Lead $lead): int
    {
        return AdminTask::query()->where('lead_id', (int) $lead->id)->where('created_via', 'like', 'embudo\\_%')->count();
    }

    /**
     * Martín ofrece la demo y el lead contesta `$respuesta` (o no contesta si es null).
     *
     * @param string      $estado    Estado del lead.
     * @param string|null $respuesta Lo que contesta el lead.
     *
     * @return Lead
     */
    private function lead_con_oferta(string $estado, ?string $respuesta): Lead
    {
        $lead = $this->lead_en_charla($estado, 2);
        $this->avanzar(60);
        $this->mensaje_de_sistema($lead, '¿Te gustaría ver la plataforma en una demo con Juan?');
        $this->avanzar(60);
        if ($respuesta !== null) {
            $this->mensaje_del_lead($lead, $respuesta);
        }

        return $lead->fresh();
    }

    /**
     * Afirma que el lead quedó en Interesados con una tarea y el aviso nuevo de Juan.
     *
     * @param Lead   $lead
     * @param string $mensaje Texto que salió.
     * @param string $estado  Estado esperado.
     *
     * @return void
     */
    private function afirmar_que_paso_a_juan(Lead $lead, string $mensaje, string $estado): void
    {
        $this->assertSame($estado, (string) $lead->fresh()->status);
        $this->assertSame(1, $this->tareas_del_embudo($lead), 'Una tarea para Juan.');
        $tarjetas = $this->tarjetas_del_lead($lead);
        $this->assertCount(1, $tarjetas, 'Una tarjeta.');
        $this->assertSame('interesados', $this->clave_de_la_columna($tarjetas[0]), 'Entra en Interesados.');
        $this->assertStringContainsString('Juan', $mensaje);
    }

    /**
     * (a) La demo a pedido en la charla pide `cita_del_si` y usa el aviso nuevo, no «lo llama Juan para mostrarle la plataforma».
     *
     * @return void
     */
    public function test_el_bloque_de_la_demo_a_pedido_pide_la_cita_y_usa_el_aviso_nuevo(): void
    {
        $bloque = LeadFlujoEntradaService::bloque_de_la_demo_a_pedido('contactado');

        $this->assertStringContainsString('cita_del_si', $bloque);
        $this->assertStringContainsString(self::AVISO_NUEVO, $bloque);
        $this->assertStringNotContainsString('para mostrarle la plataforma', $bloque);

        $ya_acepto = LeadFlujoEntradaService::bloque_de_la_demo_a_pedido('acepto_probar');
        $this->assertStringNotContainsString('para mostrársela', $ya_acepto);
        $this->assertStringContainsString('prepararle la demo', $ya_acepto);
    }

    /**
     * (a) Con la charla apagada, el bloque del flujo del link también pide `cita_del_si` para la implementación.
     *
     * @return void
     */
    public function test_el_bloque_del_flujo_del_link_pide_la_cita_en_la_implementacion(): void
    {
        \App\Models\AdminSetting::set('lead_whatsapp_charla_antes_de_la_demo_activa', '0');
        $lead   = $this->crear_lead_de_flujo('contactado');
        $bloque = LeadFlujoEntradaService::bloque_para_el_agente($lead);

        $this->assertNotSame('', $bloque);
        $posicion = strpos($bloque, 'estado_sugerido: "implementacion_pedida"');
        $this->assertNotFalse($posicion, 'Precondición: el bloque habla de implementacion_pedida.');
        $this->assertStringContainsString('cita_del_si', substr($bloque, (int) $posicion, 200), 'implementacion_pedida va junto con la cita del lead.');
    }

    /**
     * (b) `acepto_probar` sin cita pero con un «dale, sí, quiero verla» posterior a la oferta: pasa a Interesados.
     *
     * @return void
     */
    public function test_acepto_probar_sin_cita_con_un_si_claro_pasa_a_juan(): void
    {
        $lead = $this->lead_con_oferta('contactado', 'Dale, sí, quiero verla');

        $mensaje = $this->turno($lead, $this->paquete_ia('Genial, anotado.', 'acepto_probar'));

        $this->afirmar_que_paso_a_juan($lead, (string) $mensaje->content, 'acepto_probar');
        $this->assertStringContainsString(self::AVISO_NUEVO, (string) $mensaje->content);
    }

    /**
     * (b) Un pedido de demo (`solicita_disponibilidad`) sin cita, con un mensaje claro del lead: la guarda lo toma como sí y pasa.
     *
     * @return void
     */
    public function test_pedido_de_demo_sin_cita_con_un_mensaje_claro_pasa_a_juan(): void
    {
        $lead = $this->lead_con_oferta('contactado', 'Sí, quiero ver la demo');

        $mensaje = $this->turno($lead, $this->paquete_ia('Perfecto, ¿cuándo te queda bien?', 'solicita_disponibilidad', 'conversacional', [], ['solicita_disponibilidad' => true]));

        $this->afirmar_que_paso_a_juan($lead, (string) $mensaje->content, 'acepto_probar');
    }

    /**
     * (b) `implementacion_pedida` sin cita con un «sí, quiero que me lo carguen ustedes»: con la lista blanca de la ronda 4 esa frase no
     * alcanza como cita sin que el modelo la mande, así que NO pasa; antes pregunta si quiere que Juan se comunique (camino seguro). Con
     * `cita_del_si` del modelo sí pasa (lo cubre `TareaDeJuanConFichaTest`).
     *
     * @return void
     */
    public function test_implementacion_pedida_sin_cita_pregunta_antes_de_pasar(): void
    {
        $lead = $this->lead_con_oferta('contactado', 'Sí, quiero que me lo carguen ustedes');

        $mensaje = $this->turno($lead, $this->paquete_ia('Perfecto, hoy te llama Juan.', 'implementacion_pedida'));

        $this->assertSame('contactado', (string) $lead->fresh()->status);
        $this->assertSame(0, AdminTask::query()->where('lead_id', (int) $lead->id)->where('created_via', 'like', 'embudo\\_%')->count());
        $this->assertStringContainsString('¿Querés que Juan se comunique con vos para contarte cómo es la implementación?', (string) $mensaje->content);
    }

    /**
     * (b)+(c) Sin ningún mensaje del lead posterior a la oferta no pasa, y el texto que sale NO promete que Juan lo llama: lo
     * convierte en una pregunta de confirmación (caso Rubén).
     *
     * @return void
     */
    public function test_sin_mensaje_posterior_no_pasa_y_no_se_promete_a_juan(): void
    {
        foreach ([
            $this->paquete_ia('Genial, Juan te llama mañana para mostrarte la plataforma.', 'acepto_probar'),
            $this->paquete_ia('Genial. Juan, del equipo, se va a comunicar con vos para prepararte la demo de la plataforma.', 'solicita_disponibilidad', 'conversacional', [], ['solicita_disponibilidad' => true]),
        ] as $paquete) {
            $lead = $this->lead_con_oferta('contactado', null);

            $mensaje = $this->turno($lead, $paquete);

            $this->assertSame('contactado', (string) $lead->fresh()->status);
            $this->assertSame(0, $this->tareas_del_embudo($lead));
            $this->assertCount(0, $this->tarjetas_del_lead($lead));
            $this->assertStringContainsString(self::CONFIRMACION, (string) $mensaje->content, 'Pregunta en vez de prometer.');
            $this->assertSame(0, preg_match('/juan[^.?!\n]*\b(llama|llamar|comunic(a|ar)|contact(a|ar)|escrib)/iu', str_replace(self::CONFIRMACION, '', (string) $mensaje->content)), 'No promete a Juan: ' . $mensaje->content);
        }
    }

    /**
     * Las protecciones siguen: una pregunta (Valeria) y una muletilla en un audio largo (Graciela) NO se toman como sí aunque no
     * haya cita.
     *
     * @return void
     */
    public function test_pregunta_y_muletilla_larga_no_se_toman_como_si(): void
    {
        $largo = 'Ah mirá qué bueno, sí sí, y decime una cosa, yo tengo el local del centro y otro en la terminal, mi marido lleva las compras con un cuaderno y siempre se pisan los precios';
        foreach (['¿Y cuánto sale?', $largo] as $respuesta) {
            $lead = $this->lead_con_oferta('contactado', $respuesta);

            $this->turno($lead, $this->paquete_ia('Genial, te llama Juan.', 'acepto_probar'));

            $this->assertSame('contactado', (string) $lead->fresh()->status, 'No es un sí: ' . $respuesta);
            $this->assertSame(0, $this->tareas_del_embudo($lead));
        }
    }
}
