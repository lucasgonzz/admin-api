<?php

namespace Tests\Feature\EntregaRealCompromisos;

use App\Models\AdminSetting;
use App\Models\AdminTask;
use App\Models\LeadMessage;
use App\Services\WhatsappFallosDeEntregaService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Ronda 2 de la misión entrega-real-compromisos: los tres huecos que dejó la revisión de la ronda 1.
 *
 *  (a) Un compromiso `procesando` colgado que ya tiene su mensaje (el corte pasó entre guardar `lead_message_id` y dejarlo
 *      `esperando`) NO se cierra `ejecutado` sin entrega real: se sincroniza con el estado verdadero del mensaje.
 *  (b) Tras un reintento, el segundo fallo o el vencimiento de 4 h dejan tarea NUEVA para Juan (la del primer fallo no los silencia).
 *  (c) La alerta de racha toma un candado por código: con otro proceso evaluándola no se duplica.
 *
 * Datos sintéticos: «Lead de prueba», wamid `wamid.PRUEBA…`.
 */
class RondaDosReentradasTest extends BaseDeEntregaReal
{
    /**
     * Cuántas tareas de compromiso (`embudo_compromiso`) tiene el lead.
     *
     * @param int $lead_id
     *
     * @return int
     */
    private function tareas_del_lead(int $lead_id): int
    {
        return AdminTask::query()->where('lead_id', $lead_id)->where('created_via', 'embudo_compromiso')->count();
    }

    /**
     * Estados en los que puede estar el mensaje de un compromiso colgado, y lo que se espera del compromiso.
     *
     * @return array<string, array<int, mixed>>
     */
    public function mensajes_de_un_colgado(): array
    {
        return [
            'fallido por webhook'  => ['fallido', 'revisar', true],
            'rechazado por la API' => ['rechazado', 'revisar', true],
            'sugerido sin aprobar' => ['sugerido', 'esperando', false],
            'enviado sin confirmar' => ['enviado', 'esperando', false],
            'entregado'            => ['entregado', 'ejecutado', false],
            'leido'                => ['leido', 'ejecutado', false],
        ];
    }

    /**
     * (a) Un colgado con `lead_message_id` apuntando a un mensaje real: tras dos corridas del comando nunca queda `ejecutado`
     * salvo que Meta haya entregado/leído; no reenvía nada ni crea otro mensaje.
     *
     * @dataProvider mensajes_de_un_colgado
     *
     * @param string $estado         Qué le pasó al mensaje.
     * @param string $status         Cómo tiene que quedar el compromiso.
     * @param bool   $con_tarea      Si Juan tiene que tener su tarea.
     *
     * @return void
     */
    public function test_colgado_con_mensaje_se_sincroniza_con_el_mensaje(string $estado, string $status, bool $con_tarea): void
    {
        list($lead, $fila, $mensaje) = $this->dejar_salir_el_compromiso(false);
        $this->assertNotNull($mensaje, 'Precondición: el compromiso dejó su mensaje.');

        switch ($estado) {
            case 'fallido':
                DB::table('lead_messages')->where('id', $mensaje->id)->update(['whatsapp_delivery_status' => 'fallido', 'whatsapp_send_error' => 'Código 131042 — Business eligibility payment issue']);
                break;
            case 'rechazado':
                DB::table('lead_messages')->where('id', $mensaje->id)->update(['status' => 'rechazado', 'whatsapp_message_id' => null, 'whatsapp_send_error' => 'La API de WhatsApp no aceptó el mensaje de prueba.']);
                break;
            case 'sugerido':
                DB::table('lead_messages')->where('id', $mensaje->id)->update(['status' => 'sugerido', 'whatsapp_message_id' => null]);
                break;
            case 'entregado':
            case 'leido':
                DB::table('lead_messages')->where('id', $mensaje->id)->update(['whatsapp_delivery_status' => $estado]);
                break;
        }

        /* El corte: el compromiso quedó `procesando` hace 20 minutos con el mensaje ya guardado. */
        DB::table('lead_compromisos')->where('id', $fila->id)->update([
            'status' => 'procesando', 'procesando_desde' => now()->subMinutes(20), 'entrega' => null, 'esperando_desde' => null, 'admin_task_id' => null,
            /* La huella ya cubre el mensaje: el motor no re-evalúa y ejecuta directo (el camino donde se ve el hueco). */
            'baseline_lead_message_id' => (int) DB::table('lead_messages')->where('lead_id', $lead->id)->max('id'),
        ]);
        $envios_antes = $this->total_de_envios();

        $this->correr_el_comando_de_compromisos();
        $this->correr_el_comando_de_compromisos();

        $despues = $this->compromiso((int) $fila->id);
        $this->assertSame($status, $despues->status, 'El colgado se sincroniza con el estado real del mensaje (' . $estado . ').');
        if ($status !== 'ejecutado') {
            $this->assertNotSame('El mensaje ya estaba creado.', $despues->resultado, 'Nunca «ya estaba creado» sin entrega real.');
        }
        $this->assertSame($con_tarea ? 1 : 0, $this->tareas_del_lead((int) $lead->id), 'Tarea para Juan sólo si falló.');
        $this->assertCount(1, $this->mensajes_del_motor($lead), 'No se creó otro mensaje.');
        $this->assertSame($envios_antes, $this->total_de_envios(), 'No se reenvió nada.');
    }

    /**
     * (b) Reintento y un NUEVO fallo 131042: queda una tarea NUEVA para Juan (la del primer fallo no la silencia) y no se duplica
     * si el webhook llega repetido.
     *
     * @return void
     */
    public function test_el_segundo_fallo_tras_un_reintento_deja_tarea_nueva(): void
    {
        list($lead, $id) = $this->compromiso_en_revisar_por(131042);
        $this->assertSame(1, $this->tareas_del_lead((int) $lead->id), 'Precondición: el primer fallo dejó su tarea.');
        $this->avanzar(300);

        $this->withHeaders($this->cabeceras_de_claude())->postJson('/api/claude/lead-compromisos/' . $id . '/reintentar', [
            'motivo' => 'El envío falló por un problema de sistema y nadie escribió por otro canal.', 'solicitante' => 'operador',
            'confirmo_sin_contacto_por_otro_canal' => true, 'dry_run' => false,
        ])->assertStatus(200);

        $nuevo = LeadMessage::query()->where('lead_id', $lead->id)->where('system_message_kind', 'lead_compromiso')->orderByDesc('id')->first();
        $this->assertNotNull($nuevo->whatsapp_message_id, 'Precondición: el reintento salió.');
        $this->assertSame('esperando', $this->compromiso($id)->status);

        $this->fallido((string) $nuevo->whatsapp_message_id, 131042);
        $this->fallido((string) $nuevo->whatsapp_message_id, 131042);

        $this->assertSame('revisar', $this->compromiso($id)->status);
        $this->assertSame(2, $this->tareas_del_lead((int) $lead->id), 'El segundo fallo dejó una tarea nueva (y una sola).');
    }

    /**
     * (b) Reintento que queda sugerido (envío automático apagado) y pasan 4 horas: pasa a `revisar` con tarea NUEVA.
     *
     * @return void
     */
    public function test_el_reintento_sugerido_vencido_a_las_4h_deja_tarea_nueva(): void
    {
        list($lead, $id) = $this->compromiso_en_revisar_por(131042);
        $this->avanzar(300);
        AdminSetting::set('lead_compromisos_envio_automatico', '0');

        $this->withHeaders($this->cabeceras_de_claude())->postJson('/api/claude/lead-compromisos/' . $id . '/reintentar', [
            'motivo' => 'El envío falló por un problema de sistema y nadie escribió por otro canal.', 'solicitante' => 'operador',
            'confirmo_sin_contacto_por_otro_canal' => true, 'dry_run' => false,
        ])->assertStatus(200);
        $this->assertSame('esperando', $this->compromiso($id)->status, 'Precondición: el reintento quedó sugerido, esperando.');

        $this->avanzar(241 * 60);
        $this->correr_el_comando_de_compromisos();

        $this->assertSame('revisar', $this->compromiso($id)->status);
        $this->assertSame(2, $this->tareas_del_lead((int) $lead->id), 'El vencimiento dejó tarea nueva para Juan.');
    }

    /**
     * (c) Con el candado de la alerta tomado por otro proceso, un fallo que completa la racha queda REGISTRADO pero no crea una
     * segunda alerta; al soltarse, la próxima evaluación crea exactamente una y las siguientes no duplican.
     *
     * @return void
     */
    public function test_el_candado_de_la_alerta_evita_duplicados(): void
    {
        $uno  = $this->mensaje_de_lead_con_wamid();
        $dos  = $this->mensaje_de_lead_con_wamid();
        $tres = $this->mensaje_de_lead_con_wamid();
        $cuatro = $this->mensaje_de_lead_con_wamid();

        $this->fallido((string) $uno->whatsapp_message_id);
        $this->assertCount(0, $this->alertas_de_meta());

        /* Otro proceso está evaluando la alerta de este código. */
        $otro = Cache::lock('whatsapp_alerta_meta_' . self::CODIGO_DE_CUENTA, 30);
        $this->assertTrue($otro->get(), 'Precondición: el candado estaba libre.');

        $this->avanzar(10);
        $this->fallido((string) $dos->whatsapp_message_id);
        $this->assertSame(2, $this->fallos_registrados(), 'El fallo se registró igual.');
        $this->assertCount(0, $this->alertas_de_meta(), 'Con el candado tomado por otro, este llamado no crea una alerta paralela.');

        $otro->release();

        $this->avanzar(10);
        $this->fallido((string) $tres->whatsapp_message_id);
        $this->assertCount(1, $this->alertas_de_meta(), 'Libre el candado se crea una sola alerta.');

        $this->avanzar(10);
        $this->fallido((string) $cuatro->whatsapp_message_id);
        $this->assertCount(1, $this->alertas_de_meta(), 'Y el siguiente fallo no duplica.');
        $this->assertSame(4, $this->fallos_registrados());
    }
}
