<?php

namespace Tests\Feature\SimulacionEmbudo;

use App\Models\AdminSetting;
use App\Models\AdminTask;
use App\Models\Demo;
use App\Models\Lead;
use App\Services\AgendaDemoAutomaticaPolicy;
use App\Services\LeadAiService;
use Illuminate\Support\Str;

/**
 * Misión simulacion-embudo-perfiles, ronda 6, punto 1: cuando la política de agenda (clave en '1') descarta una acción de agenda, el
 * lead NO queda con una mentira y Juan se entera.
 *
 * Un `cancelar_demo` descartado (lead escalado → `intervencion_explicita`; «mejor lo dejamos para otro día» →
 * `cancelacion_sin_evidencia`) deja el turno reservado: el texto no puede decir «ya cancelé la demo» ni «Juan te prepara la demo». Sale una
 * oración honesta («Le paso tu pedido a Juan para que lo vea con vos») y se crea UNA tarea para Juan (o, con el lead escalado, el pedido se
 * suma a la `lead_alert` abierta).
 */
class AgendaDescartadaAvisaAJuanTest extends BaseDeLaSimulacionEmbudo
{
    /** La oración honesta que reemplaza a la confirmación falsa. */
    private const PEDIDO_A_JUAN = 'Le paso tu pedido a Juan para que lo vea con vos.';

    /**
     * La charla prendida y la política de agenda condicional prendida como en producción.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->prender_la_charla();
        AdminSetting::set(AgendaDemoAutomaticaPolicy::KEY_ACTIVA, '1');
    }

    /**
     * Un lead con la demo reservada para mañana (`demo_agendada`) que escribió `$texto`.
     *
     * @param string $texto Último mensaje del lead.
     *
     * @return Lead
     */
    private function lead_con_demo_reservada(string $texto): Lead
    {
        $demo = Demo::create(['uuid' => (string) Str::uuid(), 'erp_spa_url' => 'https://erp.test', 'erp_api_url' => 'https://api-erp.test', 'ecommerce_spa_url' => 'https://tienda.test', 'ecommerce_api_url' => 'https://api-tienda.test']);
        $lead = $this->lead_en_charla('demo_agendada', 3);
        $lead->demo_id         = $demo->id;
        $lead->demo_date       = '2026-11-24';
        $lead->demo_start_time = '10:00:00';
        $lead->demo_end_time   = '11:00:00';
        $lead->save();
        $this->avanzar(60);
        $this->mensaje_del_lead($lead, $texto);

        return $lead->fresh();
    }

    /**
     * Genera el mensaje de un paquete con `cancelar_demo` (por el mismo método que usa el generador).
     *
     * @param Lead   $lead
     * @param string $texto Lo que el modelo quiso decir.
     *
     * @return \App\Models\LeadMessage
     */
    private function generar_con_cancelar(Lead $lead, string $texto)
    {
        $metodo = new \ReflectionMethod(LeadAiService::class, 'create_message_and_update_lead');
        $metodo->setAccessible(true);

        return $metodo->invoke(new LeadAiService(), $lead->fresh(), [
            'mensaje_sugerido' => $texto, 'estado_sugerido' => 'calificado', 'razonamiento' => 'Pidió cancelar.', 'tipo_respuesta' => 'conversacional',
            'fuentes_kb' => [], 'cancelar_demo' => true,
        ], false, null);
    }

    /**
     * @return array<string, array{0: string}> Las tres variantes de texto.
     */
    public function textos_que_confirman_la_cancelacion(): array
    {
        return [
            'sin día'                     => ['Listo, ya cancelé la demo.'],
            'con día'                     => ['Listo, cancelé la demo de mañana a las 10:00. Cuando quieras la reagendamos.'],
            'cancelé la demo del jueves'  => ['Dale, cancelé la demo del jueves.'],
        ];
    }

    /**
     * Afirma el resultado común: sigue reservada, el texto no miente y Juan tiene el pedido.
     *
     * @param Lead   $lead
     * @param string $contenido Texto que salió.
     * @param string $pedido    Lo que escribió el lead.
     *
     * @return void
     */
    private function afirmar_texto_y_reserva(Lead $lead, string $contenido, string $pedido): void
    {
        $lead = $lead->fresh();
        $this->assertSame('demo_agendada', (string) $lead->status, 'La reserva sigue en pie y el estado también.');
        $this->assertNotNull($lead->demo_id, 'La demo sigue reservada.');
        $this->assertDoesNotMatchRegularExpression('/cancel[eé]|cancelad|liber[eé]/iu', $contenido, 'No afirma lo que no se hizo: ' . $contenido);
        $this->assertStringNotContainsString('prepararte la demo', $contenido, 'El aviso de «preparar la demo» no tiene sentido para quien canceló.');
        $this->assertStringContainsString(self::PEDIDO_A_JUAN, $contenido);
    }

    /**
     * Lead escalado (`intervencion_explicita`): el texto es honesto y el pedido se suma a la `lead_alert` abierta, sin tarea nueva.
     *
     * @dataProvider textos_que_confirman_la_cancelacion
     *
     * @param string $texto
     *
     * @return void
     */
    public function test_escalado_el_pedido_se_suma_a_la_alerta_abierta(string $texto): void
    {
        $pedido = 'Cancelame la demo por favor';
        $lead   = $this->lead_con_demo_reservada($pedido);
        $lead->requiere_intervencion_humana = true;
        $lead->intervencion_motivo          = 'Pidió hablar con una persona';
        $lead->save();
        $alerta = AdminTask::create([
            'created_by_admin_id' => 0, 'assigned_admin_id' => null, 'lead_id' => (int) $lead->id, 'title' => 'Alerta', 'content' => 'Pidió una persona.',
            'todos' => null, 'is_done' => false, 'sort_order' => 0, 'created_via' => 'lead_alert',
        ]);

        $mensaje = $this->generar_con_cancelar($lead, $texto);

        $this->afirmar_texto_y_reserva($lead, (string) $mensaje->content, $pedido);
        $this->assertStringContainsString($pedido, (string) $alerta->fresh()->content, 'El pedido del lead quedó en la alerta.');
        $this->assertSame(0, AdminTask::query()->where('lead_id', (int) $lead->id)->where('created_via', 'embudo_pedido_agenda')->count(), 'Y no se creó otra tarea.');
    }

    /**
     * `cancelacion_sin_evidencia` («mejor lo dejamos para otro día» no es cancelar): texto honesto y UNA tarea para Juan con el pedido.
     *
     * @dataProvider textos_que_confirman_la_cancelacion
     *
     * @param string $texto
     *
     * @return void
     */
    public function test_sin_evidencia_se_crea_una_tarea_para_juan(string $texto): void
    {
        $pedido = 'mejor lo dejamos para otro día';
        $lead   = $this->lead_con_demo_reservada($pedido);

        $mensaje = $this->generar_con_cancelar($lead, $texto);

        $this->afirmar_texto_y_reserva($lead, (string) $mensaje->content, $pedido);
        $tareas = AdminTask::query()->where('lead_id', (int) $lead->id)->where('content', 'like', '%' . $pedido . '%')->get();
        $this->assertCount(1, $tareas, 'Una sola tarea para Juan con el pedido del lead.');
        $this->assertStringContainsString('cancelar', mb_strtolower((string) $tareas->first()->title . ' ' . (string) $tareas->first()->content));
    }

    /**
     * Un `agendar_demo` descartado también se avisa: una tarea con el pedido (el texto conserva el aviso de que Juan se comunica).
     *
     * @return void
     */
    public function test_agendar_descartado_tambien_avisa_a_juan(): void
    {
        $pedido = 'Dale, mañana a las 10 me viene bien';
        $lead   = $this->lead_en_charla('acepto_probar', 3);
        $this->avanzar(60);
        $this->mensaje_del_lead($lead, $pedido);

        $metodo = new \ReflectionMethod(LeadAiService::class, 'create_message_and_update_lead');
        $metodo->setAccessible(true);
        $mensaje = $metodo->invoke(new LeadAiService(), $lead->fresh(), [
            'mensaje_sugerido' => 'Listo, te reservé la demo para mañana a las 10:00.', 'estado_sugerido' => 'demo_agendada', 'razonamiento' => 'x',
            'tipo_respuesta' => 'conversacional', 'fuentes_kb' => [], 'agendar_demo' => ['ahora' => false, 'dia' => 'mañana', 'hora' => '10:00'],
        ], false, null);

        $this->assertStringNotContainsString('10:00', (string) $mensaje->content);
        $tareas = AdminTask::query()->where('lead_id', (int) $lead->id)->where('content', 'like', '%' . $pedido . '%')->get();
        $this->assertCount(1, $tareas, 'Juan recibe el pedido de agendar.');
    }

    /**
     * Si la tarea `embudo_pedido_agenda` anterior está CERRADA y no hay otra abierta, un pedido posterior crea una tarea nueva (no se pierde).
     *
     * @return void
     */
    public function test_con_la_tarea_anterior_cerrada_el_pedido_nuevo_crea_otra(): void
    {
        $lead = $this->lead_con_demo_reservada('mejor lo dejamos para otro día');
        $this->generar_con_cancelar($lead, 'Listo, ya cancelé la demo.');
        $primera = AdminTask::query()->where('lead_id', (int) $lead->id)->where('created_via', 'embudo_pedido_agenda')->first();
        $this->assertNotNull($primera, 'Precondición: nació la primera tarea.');
        $primera->is_done = true;
        $primera->save();

        $this->avanzar(60);
        $this->mensaje_del_lead($lead, 'che, mejor lo dejamos para más adelante');
        $this->generar_con_cancelar($lead, 'Listo, ya cancelé la demo.');

        $abiertas = AdminTask::query()->where('lead_id', (int) $lead->id)->where('is_done', false)->where('content', 'like', '%lo dejamos para más adelante%')->count();
        $this->assertSame(1, $abiertas, 'El pedido nuevo quedó en una tarea abierta.');
    }
}
