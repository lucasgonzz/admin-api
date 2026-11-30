<?php

namespace Tests\Feature\SimulacionEmbudo;

use App\Models\Lead;
use App\Models\LeadMessage;
use App\Models\LeadScheduledMessage;
use App\Services\LeadAiService;
use App\Services\LeadEmbudoSeguimientosService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;

/**
 * Misión simulacion-embudo-perfiles, unidad U7 (criterios CA35 a CA39 del PLAN): los seguimientos y el ruido del embudo.
 *
 * Los casos de la simulación del 28/11:
 *  - Carlos: ya había contado su dolor y el seguimiento le volvió a preguntar «contame qué es lo que más te complica».
 *  - Marcela: es clienta (Soporte) y le llegó un seguimiento de ventas.
 *  - Lubricentro: su contestador automático «respondió» al mensaje de Martín y se armó un bucle de respuestas.
 *  - Brian: escribió «no me escriban más» y Martín siguió escribiendo.
 *  - Marcela (sin su teléfono cargado como cliente): reclamó por una falla del sistema y la trataron como a un lead.
 *
 * Contrato (PLAN §2, U7): columnas nuevas `lead_messages.es_autorrespuesta` y `leads.fuera_del_embudo_motivo`; claves opcionales del
 * paquete `es_autorrespuesta`, `pide_baja` y `es_cliente_con_reclamo`; motivos de cancelación `es_cliente`, `autorrespuesta` y
 * `fuera_del_embudo`. 🔴 Los frenos nuevos de `frenar_paso_del_embudo()` van ANTES de la espera por conversación pendiente: un lead que
 * escribió algo sin contestar tiene que ver cancelado el paso, no pospuesto 60 minutos.
 *
 * Tests de aceptación EN ROJO: hoy el seguimiento es el mismo para todos y no existen las columnas ni los motivos.
 */
class SeguimientosYRuidoTest extends BaseDeLaSimulacionEmbudo
{
    /** Texto del seguimiento de quien ya contó su dolor (PLAN §2, U7). */
    private const TEXTO_CONVERSANDO_CON_DOLOR = '¿Seguimos con lo que me contaste? Si querés ver cómo lo resolvemos, Juan, del equipo, se comunica con vos para prepararte la demo de la plataforma.';

    /** La respuesta de Martín a quien pide la baja (PLAN §2, U7). */
    private const FRASE_BAJA = 'Listo, no te escribimos más. Si algún día lo necesitás, escribinos por acá.';

    /**
     * La charla prendida: los seguimientos del embudo sólo corren con el flujo de entrada prendido.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->prender_la_charla();
    }

    /**
     * Lead que charla (`contactado`), con un último mensaje de Martín (así no hay «conversación a medio contestar»), y con sus pasos
     * del embudo programados (`conversando_22h` pendiente).
     *
     * @param array<string, mixed> $campos Atributos que se fuerzan en el lead antes de programar.
     *
     * @return Lead
     */
    private function lead_con_su_seguimiento_programado(array $campos = []): Lead
    {
        $lead = $this->lead_en_charla('contactado', 2);
        $this->avanzar(60);
        $this->mensaje_de_sistema($lead, 'Entiendo. ¿Y cuántos productos manejás más o menos?');

        if ($campos !== []) {
            $lead->forceFill($campos)->save();
        }

        LeadEmbudoSeguimientosService::programar_para_estado($lead->fresh());

        return $lead->fresh();
    }

    /**
     * El paso pendiente `conversando_22h` del lead (exige que haya uno).
     *
     * @param Lead $lead
     *
     * @return LeadScheduledMessage
     */
    private function el_seguimiento_pendiente(Lead $lead): LeadScheduledMessage
    {
        $paso = LeadScheduledMessage::query()->where('lead_id', (int) $lead->id)->where('paso_embudo', 'conversando_22h')
            ->where('status', LeadScheduledMessage::STATUS_PENDIENTE)->first();
        $this->assertNotNull($paso, 'Precondición: el seguimiento conversando_22h está programado.');

        return $paso;
    }

    /**
     * Corre el reloj un minuto pasada la hora del paso y despacha lo vencido, como el comando de cada minuto.
     *
     * @param LeadScheduledMessage $paso
     *
     * @return void
     */
    private function despachar_cuando_vence(LeadScheduledMessage $paso): void
    {
        Carbon::setTestNow(Carbon::instance($paso->scheduled_send_at)->addMinute());
        Artisan::call('leads:send-scheduled-messages');
    }

    /**
     * Falla con un mensaje claro si falta una columna que crea la migración de U5 o de U7.
     *
     * @param string $tabla
     * @param string $columna
     *
     * @return void
     */
    private function exigir_columna(string $tabla, string $columna): void
    {
        $this->assertTrue(Schema::hasColumn($tabla, $columna), 'Falta la columna ' . $tabla . '.' . $columna . ' (migración de la misión).');
    }

    /**
     * Los textos que salieron por WhatsApp, en orden.
     *
     * @return array<int, string>
     */
    private function textos_salidos(): array
    {
        return array_column($this->envios->textos, 'body');
    }

    /**
     * CA35 (Carlos). `conversando_22h` de un lead con `ficha_vendedor.dolor` cargado: sale el texto que retoma lo que contó y ofrece
     * a Juan, no la pregunta genérica.
     *
     * @return void
     */
    public function test_conversando_con_dolor_cambia_el_texto(): void
    {
        $this->exigir_columna('leads', 'ficha_vendedor');
        $lead = $this->lead_con_su_seguimiento_programado(['ficha_vendedor' => ['dolor' => 'no sabe el stock de los dos locales']]);

        $this->despachar_cuando_vence($this->el_seguimiento_pendiente($lead));

        $this->assertSame([self::TEXTO_CONVERSANDO_CON_DOLOR], $this->textos_salidos(), 'Sale el seguimiento que retoma lo que el lead contó.');
    }

    /**
     * CA36 (Marcela). `conversando_22h` de un lead cuyo teléfono pasó a ser el de un cliente: no sale y queda cancelado `es_cliente`.
     *
     * @return void
     */
    public function test_conversando_no_sale_a_un_cliente(): void
    {
        $lead = $this->lead_con_su_seguimiento_programado();
        $paso = $this->el_seguimiento_pendiente($lead);

        /* El número del lead se carga después como el de un cliente activo (la ficha de Marcela). */
        $this->crear_cliente_del_tablero(['phone' => (string) $lead->phone]);

        $this->despachar_cuando_vence($paso);

        $this->assertSame([], $this->textos_salidos(), 'A un cliente no le sale un seguimiento de ventas.');
        $paso = $paso->fresh();
        $this->assertSame(LeadScheduledMessage::STATUS_CANCELADO, (string) $paso->status);
        $this->assertSame('es_cliente', (string) $paso->canceled_reason);
    }

    /**
     * CA37 (Lubricentro). Un paquete con `es_autorrespuesta: true`: ningún mensaje saliente nuevo (sólo queda el evento de estado),
     * el entrante queda marcado `es_autorrespuesta = 1` y el seguimiento pendiente queda cancelado `autorrespuesta`.
     *
     * @return void
     */
    public function test_autorrespuesta_no_se_contesta_y_frena(): void
    {
        $this->exigir_columna('lead_messages', 'es_autorrespuesta');
        $lead = $this->lead_con_su_seguimiento_programado();
        $paso = $this->el_seguimiento_pendiente($lead);

        $this->avanzar(60);
        $entrante = $this->mensaje_del_lead($lead, 'Gracias por comunicarte con el lubricentro. En este momento no podemos atenderte, te responderemos a la brevedad.');
        $salientes_antes = LeadMessage::query()->where('lead_id', (int) $lead->id)->where('sender', 'sistema')->where('is_status_event', false)->count();

        $this->fakear_ia([$this->paquete_ia('Hola, ¿cómo andás?', 'contactado', 'conversacional', [], ['es_autorrespuesta' => true])]);
        app(LeadAiService::class)->generate_suggestion($lead->fresh(), false);

        $salientes_despues = LeadMessage::query()->where('lead_id', (int) $lead->id)->where('sender', 'sistema')->where('is_status_event', false)->count();
        $this->assertSame($salientes_antes, $salientes_despues, 'A un contestador automático no se le contesta.');
        $this->assertTrue((bool) $entrante->fresh()->es_autorrespuesta, 'El entrante queda marcado como autorrespuesta.');

        $this->despachar_cuando_vence($paso);

        $this->assertSame([], $this->textos_salidos(), 'Y el seguimiento tampoco sale.');
        $this->assertSame('autorrespuesta', (string) $paso->fresh()->canceled_reason);
    }

    /**
     * CA38 (Brian). «no me escriban más»: sale la confirmación de la baja, el lead queda con `no_recibe_mensajes_at` y motivo
     * `pidio_baja`, y los programados pendientes no salen.
     *
     * @return void
     */
    public function test_no_me_escriban_mas_confirma_y_marca(): void
    {
        $lead = $this->lead_con_su_seguimiento_programado();
        $paso = $this->el_seguimiento_pendiente($lead);

        $this->avanzar(60);
        $this->mensaje_del_lead($lead, 'no me escriban más');
        $mensaje = $this->turno($lead, $this->paquete_ia('Dale, ¿me contás qué tipo de negocio tenés?', 'contactado'));

        $this->assertSame(self::FRASE_BAJA, trim((string) $mensaje->content), 'Sale la confirmación de la baja y nada más.');
        $this->afirmar_que_sale_solo($mensaje, 'La confirmación de la baja sale.');

        $lead = $lead->fresh();
        $this->assertNotNull($lead->no_recibe_mensajes_at, 'El lead queda marcado como «no recibe mensajes».');
        $this->assertSame('pidio_baja', (string) $lead->no_recibe_mensajes_motivo);

        $this->despachar_cuando_vence($paso);

        $this->assertSame([], $this->textos_salidos(), 'Ningún programado sale después de la baja.');
        $this->assertSame(LeadScheduledMessage::STATUS_CANCELADO, (string) $paso->fresh()->status);
    }

    /**
     * CA39 (Marcela sin teléfono registrado). Un paquete `es_cliente_con_reclamo: true`: `fuera_del_embudo_motivo = cliente_soporte`,
     * el lead queda escalado con su motivo y el seguimiento pendiente queda cancelado `fuera_del_embudo`.
     *
     * @return void
     */
    public function test_cliente_con_reclamo_sale_del_embudo(): void
    {
        $this->exigir_columna('leads', 'fuera_del_embudo_motivo');
        $this->exigir_columna('leads', 'intervencion_motivo');
        $lead = $this->lead_con_su_seguimiento_programado();
        $paso = $this->el_seguimiento_pendiente($lead);

        $this->avanzar(60);
        $this->mensaje_del_lead($lead, 'Hola, soy clienta y desde ayer no me deja facturar, me tira error');
        $this->turno($lead, $this->paquete_ia('Para eso te ayuda Soporte desde el chat del sistema.', 'contactado', 'conversacional', [], ['es_cliente_con_reclamo' => true]));

        $lead = $lead->fresh();
        $this->assertSame('cliente_soporte', (string) $lead->fuera_del_embudo_motivo);
        $this->assertTrue((bool) $lead->requiere_intervencion_humana, 'Queda escalado a una persona.');
        $this->assertSame('Cliente con un reclamo de soporte escribió a ventas', (string) $lead->intervencion_motivo);
        $this->assertCount(1, $this->tareas_de($lead, 'lead_alert'), 'Una tarea de alerta.');

        $this->despachar_cuando_vence($paso);

        $this->assertSame([], $this->textos_salidos(), 'A un cliente con un reclamo no le sale un seguimiento de ventas.');
        $this->assertSame('fuera_del_embudo', (string) $paso->fresh()->canceled_reason);
    }
}
