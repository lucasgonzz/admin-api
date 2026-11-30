<?php

namespace Tests\Feature\SimulacionEmbudo;

use App\Models\AdminSetting;
use App\Models\AdminTask;
use App\Models\Lead;
use App\Models\LeadMessage;
use App\Services\LeadFlujoEntradaService;

/**
 * Misión simulacion-embudo-perfiles, unidad U4 (criterios CA20 a CA25 del PLAN): un lead pasa a «Aceptó probar» (y a la tarea
 * de Juan) SÓLO con un sí explícito suyo, y al aceptar Martín le dice lo que pidió Lucas.
 *
 * Lo que se custodia (los casos de la simulación del 28/11):
 *  - Rubén: Martín preguntó «¿Te parece?» y el lead no contestó; igual pasó a Interesados porque ya había escrito 2 mensajes.
 *  - Graciela: una muletilla en un audio largo («ah mirá qué bueno, sí sí») se tomó por un sí.
 *  - Valeria: preguntar «¿y la implementación cuánto sale?» creó la tarea de «pidió la implementación».
 *  - Con un sí de verdad («dale, sí») el aviso al lead es «Juan, del equipo, se va a comunicar con vos para prepararte la demo de
 *    la plataforma.» y el lead entra a Interesados con una tarea.
 *
 * La validación es del servidor: el paquete trae la clave nueva `cita_del_si` (lo que el lead dijo, literal) y el servidor
 * comprueba que existe en un mensaje del lead POSTERIOR al último mensaje de Martín; las muletillas en un mensaje largo no valen.
 *
 * Tests de aceptación EN ROJO: hoy alcanza con 2 mensajes del lead y el aviso es el viejo.
 */
class AceptacionExplicitaTest extends BaseDeLaSimulacionEmbudo
{
    /** El aviso nuevo de Juan (pedido de Lucas, 29/11/2026). */
    private const AVISO_NUEVO = 'Juan, del equipo, se va a comunicar con vos para prepararte la demo de la plataforma.';

    /** El aviso viejo, el que había hasta hoy. */
    private const AVISO_VIEJO = 'Genial. Te va a llamar Juan, del equipo, para mostrarte la plataforma.';

    /**
     * La charla prendida y el espía de WhatsApp registrado.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->prender_la_charla();
    }

    /**
     * Cantidad de tareas del embudo (`created_via` que empieza con `embudo_`) del lead.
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
     * Afirma que el lead NO pasó a Juan: el estado no cambió, no hay tareas del embudo ni tarjeta en el tablero.
     *
     * @param Lead   $lead
     * @param string $estado_esperado El estado en el que tiene que seguir.
     *
     * @return void
     */
    private function afirmar_que_no_paso_a_juan(Lead $lead, string $estado_esperado): void
    {
        $this->assertSame($estado_esperado, (string) $lead->fresh()->status, 'El estado no tiene que cambiar sin un sí explícito.');
        $this->assertSame(0, $this->tareas_del_embudo($lead), 'No tiene que haber tarea para Juan.');
        $this->assertCount(0, $this->tarjetas_del_lead($lead), 'No tiene que haber tarjeta en el tablero.');
    }

    /**
     * Deja la oferta de Martín como último mensaje del hilo.
     *
     * @param Lead   $lead
     * @param string $oferta
     *
     * @return void
     */
    private function martin_ofrece(Lead $lead, string $oferta): void
    {
        $this->avanzar(60);
        $this->mensaje_de_sistema($lead, $oferta);
        $this->avanzar(60);
    }

    /**
     * CA20 (Rubén). El último mensaje es de Martín («…¿Te parece?») y el lead no contestó: un paquete `acepto_probar` sin
     * `cita_del_si` deja el estado en `contactado`, sin tareas del embudo y sin tarjeta.
     *
     * @return void
     */
    public function test_te_parece_sin_respuesta_no_acepta(): void
    {
        $lead = $this->lead_en_charla('contactado', 3);
        $this->martin_ofrece($lead, 'Entiendo, con dos negocios se complica. Te muestro la plataforma en una demo con Juan. ¿Te parece?');

        $this->turno($lead, $this->paquete_ia('Genial, quedamos así.', 'acepto_probar'));

        $this->afirmar_que_no_paso_a_juan($lead, 'contactado');
    }

    /**
     * CA21. El lead contestó «los precios. cuanto sale» y el paquete trae `cita_del_si: "sí"`: la cita no está en lo que dijo el
     * lead, así que no acepta.
     *
     * @return void
     */
    public function test_cita_que_no_dijo_el_lead_no_acepta(): void
    {
        $lead = $this->lead_en_charla('contactado', 2);
        $this->martin_ofrece($lead, '¿Te gustaría ver la plataforma en una demo con Juan?');
        $this->mensaje_del_lead($lead, 'los precios. cuanto sale');

        $this->turno($lead, $this->paquete_ia('Perfecto, entonces te la muestra Juan.', 'acepto_probar', 'conversacional', [], ['cita_del_si' => 'sí']));

        $this->afirmar_que_no_paso_a_juan($lead, 'contactado');
    }

    /**
     * CA22 (Graciela). Una transcripción de audio de unas 40 palabras con «ah mirá qué bueno, sí sí» y una pregunta; el paquete cita
     * «sí sí»: es una muletilla en un mensaje largo, no un sí.
     *
     * @return void
     */
    public function test_muletilla_en_audio_largo_no_acepta(): void
    {
        $lead = $this->lead_en_charla('contactado', 2);
        $this->martin_ofrece($lead, 'Con el sistema ves el stock de los dos locales juntos. ¿Querés que te lo muestre Juan?');

        $transcripcion = 'Ah mirá qué bueno, sí sí, y decime una cosa, yo tengo el local del centro y otro en la terminal, '
            . 'mi marido lleva las compras con un cuaderno y siempre se pisan los precios, ¿eso se puede llevar con ustedes o no, y cuánto sale por mes?';
        $this->assertGreaterThan(30, str_word_count($transcripcion, 0, 'áéíóúñÁÉÍÓÚÑ'), 'Precondición: el audio es largo.');
        LeadMessage::create([
            'lead_id' => (int) $lead->id, 'sender' => 'lead', 'kind' => 'audio', 'content' => $transcripcion, 'is_status_event' => false,
            'status' => 'enviado', 'sent_at' => now(), 'whatsapp_message_id' => 'wamid.simulacion.audio.1',
        ]);

        $this->turno($lead, $this->paquete_ia('Sí, se puede llevar todo junto.', 'acepto_probar', 'conversacional', [], ['cita_del_si' => 'sí sí']));

        $this->afirmar_que_no_paso_a_juan($lead, 'contactado');
    }

    /**
     * CA23. Oferta «¿Te gustaría ver la plataforma en una demo?», lead «dale, sí» y `cita_del_si: "dale, sí"`: pasa a
     * `acepto_probar`, el mensaje enviado lleva el aviso nuevo de Juan, hay UNA tarjeta en Interesados y UNA tarea del embudo.
     *
     * @return void
     */
    public function test_si_explicito_acepta_con_el_aviso_de_juan(): void
    {
        $lead = $this->lead_en_charla('contactado', 2);
        $this->martin_ofrece($lead, '¿Te gustaría ver la plataforma en una demo?');
        $this->mensaje_del_lead($lead, 'dale, sí');

        $mensaje = $this->turno($lead, $this->paquete_ia('Genial, anotado.', 'acepto_probar', 'conversacional', [], ['cita_del_si' => 'dale, sí']));

        $this->assertSame('acepto_probar', (string) $lead->fresh()->status, 'Con un sí explícito el lead pasa a «Aceptó probar».');
        $this->assertStringContainsString(self::AVISO_NUEVO, (string) $mensaje->content, 'El mensaje al lead dice que Juan se va a comunicar para prepararle la demo.');
        $this->assertStringNotContainsString(self::AVISO_VIEJO, (string) $mensaje->content, 'El aviso viejo ya no se usa.');

        $tarjetas = $this->tarjetas_del_lead($lead);
        $this->assertCount(1, $tarjetas, 'Una sola tarjeta.');
        $this->assertSame('interesados', $this->clave_de_la_columna($tarjetas[0]), 'La tarjeta entra en «Interesados».');
        $this->assertSame(1, $this->tareas_del_embudo($lead), 'Una sola tarea para Juan.');
    }

    /**
     * CA24 (Valeria). El lead pregunta «¿y la implementación cuánto sale?» y el paquete sugiere `implementacion_pedida` sin
     * `cita_del_si`: preguntar un precio no es pedir la implementación; el estado no cambia y no hay tarea.
     *
     * @return void
     */
    public function test_preguntar_precio_no_es_implementacion_pedida(): void
    {
        /* Con el escudo prendido, como estaba Valeria: hoy ese camino aplica `implementacion_pedida` en el acto, antes de aprobar. */
        $lead = $this->prender_el_escudo($this->lead_en_charla('contactado', 2));
        $this->martin_ofrece($lead, 'Si querés, también te cargamos todo nosotros.');
        $this->mensaje_del_lead($lead, '¿y la implementación cuánto sale?');

        $this->turno($lead, $this->paquete_ia('La implementación sale $628.400 y se arranca con la mitad.', 'implementacion_pedida'));

        $this->afirmar_que_no_paso_a_juan($lead, 'contactado');
    }

    /**
     * CA25. `EmbudoAvisoDeJuanSeeder` (standalone, para las bases de producción): pisa el aviso guardado cuando es EXACTAMENTE el
     * viejo y deja intacto uno personalizado.
     *
     * @return void
     */
    public function test_seeder_actualiza_solo_el_aviso_viejo(): void
    {
        $clase = 'Database\\Seeders\\EmbudoAvisoDeJuanSeeder';
        $this->exigir_clase($clase, 'CA25: el seeder del aviso de Juan');

        AdminSetting::set(LeadFlujoEntradaService::KEY_CHARLA_AVISO_JUAN, self::AVISO_VIEJO);
        $this->seed($clase);
        $this->assertSame(self::AVISO_NUEVO, (string) AdminSetting::get(LeadFlujoEntradaService::KEY_CHARLA_AVISO_JUAN), 'El aviso viejo exacto se reemplaza por el nuevo.');

        $personalizado = 'Genial, mañana te llama Juan para mostrarte todo.';
        AdminSetting::set(LeadFlujoEntradaService::KEY_CHARLA_AVISO_JUAN, $personalizado);
        $this->seed($clase);
        $this->assertSame($personalizado, (string) AdminSetting::get(LeadFlujoEntradaService::KEY_CHARLA_AVISO_JUAN), 'Un aviso personalizado no se toca.');
    }
}
