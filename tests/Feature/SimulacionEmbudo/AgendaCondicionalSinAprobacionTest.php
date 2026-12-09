<?php

namespace Tests\Feature\SimulacionEmbudo;

use App\Jobs\AutoSendLeadAiSuggestionJob;
use App\Models\AdminSetting;
use App\Models\AdminTask;
use App\Models\Lead;
use App\Models\LeadMessage;
use App\Services\AgendaDemoAutomaticaPolicy;
use App\Services\LeadAiService;
use Illuminate\Support\Facades\Queue;

/**
 * Misión simulacion-embudo-perfiles, ronda 5, puntos 1 y 2 (segunda simulación, entorno local con la configuración de PRODUCCIÓN).
 *
 * En producción `lead_agenda_demo_automatica_condicional = '1'`. Con esa clave la política de agenda seguía reteniendo mensajes aunque el
 * interruptor «ningún mensaje a un lead espera aprobación» estuviera prendido (14 de 44 respuestas retenidas: el paso a Juan, la
 * escalada, el lead en post-demo, Omar mudo después de escalar). Los CA6/CA13/CA15 de la aceptación corrían con el default `'0'` y no
 * lo vieron.
 *
 * Todos los tests de este archivo corren con la clave en '1', como producción, y con el interruptor de «sin aprobación» en su
 * default (prendido). Lo que se custodia:
 *  - el mensaje que pasa al lead a Juan sale solo;
 *  - la escalada deja la marca roja y la `lead_alert` YA (sin esperar una aprobación) y el turno siguiente se contesta;
 *  - un lead en post-demo recibe respuesta sola;
 *  - un paquete con una acción de agenda que la política no permite pierde la ACCIÓN (no se reserva nada) y el texto no confirma un
 *    horario: dice que Juan se comunica para prepararle la demo;
 *  - el mensaje del día pactado de un compromiso sale solo aunque el setting viejo de compromisos esté apagado y el lead esté en un
 *    estado que la política retiene.
 */
class AgendaCondicionalSinAprobacionTest extends BaseDeLaSimulacionEmbudo
{
    /** El aviso de Juan del sí. */
    private const AVISO_NUEVO = 'Juan, del equipo, se va a comunicar con vos para prepararte la demo de la plataforma.';

    /** La frase que cierra el mensaje del pedido de una persona. */
    private const FRASE_PERSONA = 'Ahora le pido a una persona del equipo que revise el chat.';

    /**
     * La charla prendida, la política de agenda condicional prendida como en producción y el motor de compromisos con el envío
     * automático viejo APAGADO (lo que hace salir al mensaje tiene que ser el interruptor nuevo).
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->prender_la_charla();
        AdminSetting::set(AgendaDemoAutomaticaPolicy::KEY_ACTIVA, '1');
        $this->prender_el_motor(['envio_automatico' => false]);
    }

    /**
     * Corre el job de envío automático que dejó encolado el turno y afirma que el mensaje SALIÓ por WhatsApp.
     *
     * @param LeadMessage $mensaje Mensaje recién creado por el turno.
     * @param string      $contexto Qué se prueba (va en el mensaje de falla).
     *
     * @return LeadMessage El mensaje recargado.
     */
    private function afirmar_que_sale_y_sale(LeadMessage $mensaje, string $contexto): LeadMessage
    {
        $this->afirmar_que_sale_solo($mensaje, $contexto);

        $trabajos = $this->jobs_encolados(AutoSendLeadAiSuggestionJob::class)->filter(function ($job) use ($mensaje) {
            /* `message_id` es privado: se lee por reflexión. */
            $propiedad = new \ReflectionProperty(AutoSendLeadAiSuggestionJob::class, 'message_id');
            $propiedad->setAccessible(true);

            return (int) $propiedad->getValue($job) === (int) $mensaje->id;
        });
        $this->assertCount(1, $trabajos, 'Precondición: el generador encoló el envío de este mensaje. ' . $contexto);
        $this->correr_job($trabajos->first());

        $mensaje = $mensaje->fresh();
        $this->assertSame('enviado', (string) $mensaje->status, 'El mensaje tiene que haber salido y no quedar retenido por la política de agenda. ' . $contexto);
        $this->assertFalse((bool) $mensaje->requiere_verificacion, 'No quedó marcado para aprobar. ' . $contexto);

        return $mensaje;
    }

    /**
     * Martín ofrece la demo y el lead contesta `$respuesta`.
     *
     * @param string $estado    Estado del lead.
     * @param string $respuesta Lo que contesta el lead.
     *
     * @return Lead
     */
    private function lead_con_oferta(string $estado, string $respuesta): Lead
    {
        $lead = $this->lead_en_charla($estado, 2);
        $this->avanzar(60);
        $this->mensaje_de_sistema($lead, '¿Te gustaría ver la plataforma en una demo con Juan?');
        $this->avanzar(60);
        $this->mensaje_del_lead($lead, $respuesta);

        return $lead->fresh();
    }

    /**
     * Precondición común: la política de agenda está prendida como en producción.
     *
     * @return void
     */
    private function afirmar_la_politica_prendida(): void
    {
        $this->assertTrue(AgendaDemoAutomaticaPolicy::activa(), 'Precondición: lead_agenda_demo_automatica_condicional = 1 (producción).');
    }

    /**
     * Punto 1 (Seba, Alina, Diego, Valeria): el mensaje que pasa al lead a Juan (`acepto_probar`) sale solo con la política prendida,
     * con el aviso de Juan, y el lead entra a Interesados con su tarea en el mismo turno.
     *
     * @return void
     */
    public function test_el_paso_a_juan_sale_solo_con_la_politica_de_agenda_prendida(): void
    {
        $this->afirmar_la_politica_prendida();
        $lead = $this->lead_con_oferta('contactado', 'Dale, sí, quiero verla');

        $mensaje = $this->turno($lead, $this->paquete_ia('Genial, anotado.', 'acepto_probar', 'conversacional', [], ['cita_del_si' => 'Dale, sí, quiero verla']));

        $this->assertSame('acepto_probar', (string) $lead->fresh()->status, 'Pasó a Juan en el mismo turno.');
        $this->assertSame(1, AdminTask::query()->where('lead_id', (int) $lead->id)->where('created_via', 'like', 'embudo\\_%')->count(), 'Una tarea para Juan.');

        $enviado = $this->afirmar_que_sale_y_sale($mensaje, 'Paso a Juan.');
        $this->assertStringContainsString(self::AVISO_NUEVO, (string) $enviado->content);
        $salieron = array_filter($this->cuerpos_enviados($this->envios), function ($cuerpo) {
            return strpos((string) $cuerpo, self::AVISO_NUEVO) !== false;
        });
        $this->assertCount(1, $salieron, 'El aviso de Juan salió por WhatsApp, una sola vez.');
    }

    /**
     * Punto 1 (Omar y Marcela): al escalar, la marca roja y la `lead_alert` nacen en el turno (sin esperar una aprobación), el mensaje
     * sale solo y el turno SIGUIENTE del lead también se contesta (antes Martín quedaba mudo: 0 de 4 respuestas).
     *
     * @return void
     */
    public function test_la_escalada_es_inmediata_y_el_turno_siguiente_se_contesta(): void
    {
        $this->afirmar_la_politica_prendida();
        $lead = $this->lead_en_charla('contactado', 2);
        $this->avanzar(60);
        $this->mensaje_del_lead($lead, 'quiero hablar con una persona');

        $primero = $this->turno($lead->fresh(), $this->paquete_ia('Dale, contame qué necesitás y lo vemos.', 'contactado'));

        $lead = $lead->fresh();
        $this->assertTrue((bool) $lead->requiere_intervencion_humana, 'La marca roja nace en el turno, no al aprobar.');
        $this->assertSame('Pidió hablar con una persona', (string) $lead->intervencion_motivo);
        $this->assertCount(1, $this->tareas_de($lead, 'lead_alert'), 'La alerta nace en el turno.');
        $enviado = $this->afirmar_que_sale_y_sale($primero, 'Pidió una persona.');
        $this->assertStringContainsString(self::FRASE_PERSONA, (string) $enviado->content);

        /* El lead sigue escribiendo: Martín contesta el resto. */
        $this->avanzar(60);
        $this->mensaje_del_lead($lead, 'Y cuánto sale el plan por mes?');
        $segundo = $this->turno($lead->fresh(), $this->paquete_ia('El Inicial sale con una bonificación de bienvenida los primeros meses.', 'contactado'));
        $this->afirmar_que_sale_y_sale($segundo, 'Turno siguiente de un lead escalado.');

        $this->assertCount(1, $this->tareas_de($lead->fresh(), 'lead_alert'), 'Y no se duplica la alerta.');
    }

    /**
     * Punto 1: un lead que ya pasó a Juan (`acepto_probar`) o está en post-demo recibe respuesta sola: la política los llama
     * «post_demo_manual» y los retenía.
     *
     * @return void
     */
    public function test_un_lead_en_post_demo_recibe_respuesta_sola(): void
    {
        $this->afirmar_la_politica_prendida();

        foreach (['acepto_probar', 'demo_realizada'] as $estado) {
            $lead = $this->lead_en_charla($estado, 3);
            $this->avanzar(60);
            $this->mensaje_del_lead($lead, 'Che, y el sistema sirve para facturar con ARCA?');

            $mensaje = $this->turno($lead->fresh(), $this->paquete_ia('Sí, factura con ARCA desde el mismo sistema.', $estado));

            $this->afirmar_que_sale_y_sale($mensaje, 'Lead en ' . $estado . '.');
        }
    }

    /**
     * Punto 1: un paquete con `agendar_demo` (turno concreto) de un lead que la política no deja agendar solo: se descarta la ACCIÓN (no
     * se reserva nada, el lead no cambia a `demo_agendada`) y el texto NO confirma el horario: sale el aviso de que Juan se comunica
     * para prepararle la demo. El mensaje sale solo.
     *
     * @return void
     */
    public function test_la_accion_de_agenda_no_permitida_se_descarta_y_el_texto_no_confirma_un_horario(): void
    {
        $this->afirmar_la_politica_prendida();
        $lead = $this->lead_en_charla('acepto_probar', 3);
        $this->avanzar(60);
        $this->mensaje_del_lead($lead, 'Dale, mañana a las 10 me viene bien');

        $metodo = new \ReflectionMethod(LeadAiService::class, 'create_message_and_update_lead');
        $metodo->setAccessible(true);
        $mensaje = $metodo->invoke(new LeadAiService(), $lead->fresh(), [
            'mensaje_sugerido' => 'Listo, te reservé la demo para mañana a las 10:00. Te llega el mail con el acceso.',
            'estado_sugerido'  => 'demo_agendada',
            'razonamiento'     => 'El lead pidió un horario.',
            'tipo_respuesta'   => 'conversacional',
            'fuentes_kb'       => [],
            'agendar_demo'     => ['ahora' => false, 'dia' => 'mañana', 'hora' => '10:00'],
        ], false, null);

        $lead = $lead->fresh();
        $this->assertNull($lead->demo_id, 'No se reservó ninguna demo.');
        $this->assertNull($lead->demo_date, 'No quedó fecha de demo.');
        $this->assertSame('acepto_probar', (string) $lead->status, 'Sin reserva el lead no pasa a demo_agendada.');

        $enviado = $this->afirmar_que_sale_y_sale($mensaje, 'Acción de agenda no permitida.');
        $this->assertStringNotContainsString('10:00', (string) $enviado->content, 'El texto no puede confirmar un horario que no se reservó.');
        $this->assertStringNotContainsString('reservé', (string) $enviado->content);
        $this->assertStringContainsString(self::AVISO_NUEVO, (string) $enviado->content, 'En su lugar: Juan se comunica para prepararle la demo.');
        $this->assertEmpty($enviado->pending_actions['agendar_demo'] ?? null, 'La acción de agenda no quedó pendiente de aplicar.');
    }

    /**
     * Punto 2 (Graciela): el mensaje del día pactado de un compromiso `escribir` sale solo con la política de agenda prendida, con el
     * setting viejo de envío automático de compromisos APAGADO y con el lead en un estado que la política retiene (post-demo).
     *
     * Superado por entrega-real-compromisos (1/12/2026): con la política reteniendo al lead y el interruptor general apagado el mensaje NO sale solo; queda sugerido y el compromiso espera (punto 3).
     *
     * @return void
     */
    public function test_el_mensaje_del_dia_pactado_sale_solo_aunque_la_politica_retenga_al_lead(): void
    {
        $this->afirmar_la_politica_prendida();
        $this->assertSame('0', (string) AdminSetting::get('lead_compromisos_envio_automatico', '0'), 'Precondición: el setting viejo está apagado.');

        $this->ir_a('2026-11-26 12:00:00');
        $lead = $this->lead_de_ro(['phone' => '+54935111' . random_int(10000, 99999), 'status' => 'acepto_probar']);
        $this->entrante_a_las($lead, 'Mirá, lo hablo con mi socio y mañana te escribo yo.', '2026-11-26 11:30:00');
        $fila = $this->crear_compromiso_por_el_panel($lead, [
            'vence_at' => '2026-11-27 10:00', 'accion' => 'escribir', 'resumen' => 'Retomar lo del local.', 'cita_del_lead' => 'mañana te escribo yo',
        ]);
        $this->fakear_la_ia_de_compromisos([$this->texto_valido_de_martin()]);

        $this->ir_a('2026-11-27 10:00:30');
        $this->assertSame(0, $this->correr_el_comando_de_compromisos());

        $mensajes = $this->mensajes_del_motor($lead->fresh());
        $this->assertCount(1, $mensajes, 'El compromiso dejó su mensaje.');
        $this->assertSame('sugerido', (string) $mensajes->first()->status, 'El mensaje del día pactado queda para aprobar: la política de agenda y el interruptor general no se saltan.');
        $this->assertCount(0, $this->envios->textos, 'No salió nada por WhatsApp.');
        $this->assertSame('esperando', $this->compromiso((int) $fila->id)->status);
    }
}
