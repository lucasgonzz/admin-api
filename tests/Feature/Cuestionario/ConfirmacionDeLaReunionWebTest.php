<?php

namespace Tests\Feature\Cuestionario;

use App\Jobs\ConfirmarReunionWebJob;
use App\Models\AdminSetting;
use App\Models\FollowupTemplate;
use App\Models\LeadCuestionario;
use App\Models\LeadMessage;
use App\Models\WhatsappWebEnvio;
use App\Services\Diagnostico\CuestionarioConversacionService;
use App\Services\Prueba\PruebaSettings;
use App\Services\WhatsappWeb\WhatsappWebColaService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Artisan;

/** La reserva inicia una confirmación en el mismo WhatsApp personal del diagnóstico. */
class ConfirmacionDeLaReunionWebTest extends BaseDelCuestionario
{
    private const PLANTILLA = 'cc_videollamada_lucas_web';

    private const ORIGEN_CONFIRMACION = 'confirmacion_reunion';

    public function test_agendada_con_meet_sale_por_el_worker_del_personal_sin_usar_la_plantilla_principal(): void
    {
        $plantilla = FollowupTemplate::create([
            'template_name' => self::PLANTILLA,
            'estado'        => 'videollamada_lucas',
            'dia_numero'    => 0,
            'body_template' => 'Hola {{1}}, queda confirmada tu videollamada del {{2}}. {{3}}',
            'language_code' => 'es_AR',
            'activa'        => true,
            'meta_status'   => 'APPROVED',
            'meta_category' => 'UTILITY',
        ]);
        $this->crear_a_lucas_para_la_reunion(true);
        $enviado = $this->enviar_y_obtener('calificado');
        $inicio  = $this->primer_horario_libre($enviado['uuid']);

        $reserva = $this->reservar_turno($enviado['uuid'], ['inicio' => $inicio]);
        $reserva->assertStatus(201);
        $this->assertSame('agendada', $reserva->json('estado'));
        $this->assertSame(self::$MEET_DE_PRUEBA, $reserva->json('meet_url'));

        $envio = $this->confirmacion_de($enviado['uuid']);
        $this->assertSame($enviado['telefono'], $envio->chat_telefono);
        $this->assertSame('programado', $envio->estado);
        $this->assertTrue($envio->vence_at->equalTo(Carbon::parse($inicio, 'America/Argentina/Buenos_Aires')), 'Si la reunión empieza antes de las seis horas, ahí vence su confirmación.');
        $this->assertCount(1, $envio->burbujas);
        $this->assertStringContainsString('Hola Raúl', $envio->burbujas[0]);
        $this->assertStringContainsString('Habla Martín de ComercioCity', $envio->burbujas[0]);
        $this->assertStringContainsString((string) $reserva->json('turno.texto'), $envio->burbujas[0]);
        $this->assertStringContainsString(self::$MEET_DE_PRUEBA, $envio->burbujas[0]);
        $this->assertSame([], $this->whatsapp->plantillas, 'La plantilla principal aprobada nunca se usa.');
        $this->assertSame([], $this->whatsapp->textos);
        $this->assertFalse(LeadMessage::query()->where('lead_id', $enviado['lead']->id)->where('followup_template_id', $plantilla->id)->exists());
        $this->assertFalse(LeadMessage::query()->where('lead_id', $enviado['lead']->id)->where('system_message_kind', 'reunion_lucas_web')->exists());

        $worker = app(WhatsappWebColaService::class)->reclamar('worker-personal-de-prueba');
        $this->assertNotNull($worker);
        $this->assertSame((int) $envio->id, $worker['id']);
        $this->assertSame(self::ORIGEN_CONFIRMACION, $worker['origen']);
        $this->assertSame($enviado['telefono'], $worker['telefono']);
        $this->assertSame($envio->burbujas, $worker['burbujas']);

        $cuestionario = LeadCuestionario::query()->findOrFail($envio->lead_cuestionario_id);
        $ficha = app(CuestionarioConversacionService::class)->mostrar($cuestionario, null, 20);
        $this->assertCount(1, $ficha['envios_web']);
        $this->assertSame((int) $envio->id, $ficha['envios_web'][0]['id']);
        $this->assertSame(self::ORIGEN_CONFIRMACION, $ficha['envios_web'][0]['origen']);
        $this->assertSame('reclamado', $ficha['envios_web'][0]['estado']);
    }

    public function test_franja_sin_calendario_confirma_la_preferencia_aunque_no_haya_plantilla_ni_primer_contacto(): void
    {
        config(['cuestionario.primer_contacto.activo' => false]);
        Carbon::setTestNow(Carbon::parse('2026-12-01 22:00:00', 'America/Argentina/Buenos_Aires'));
        $this->crear_a_lucas_para_la_reunion(false);
        $enviado = $this->enviar_y_obtener('calificado');

        $reserva = $this->reservar_turno($enviado['uuid'], ['dia' => '2026-12-03', 'franja' => 'tarde']);
        $reserva->assertStatus(201);
        $this->assertSame('a_coordinar', $reserva->json('estado'));
        $this->assertNull($reserva->json('meet_url'));

        $envio = $this->confirmacion_de($enviado['uuid']);
        $this->assertStringContainsString((string) $reserva->json('turno.texto'), $envio->burbujas[0]);
        $this->assertStringContainsString('Lucas te escribe por acá para confirmarte el horario.', $envio->burbujas[0]);
        $this->assertStringNotContainsString('meet.google.com', $envio->burbujas[0]);
        $apertura = Carbon::parse('2026-12-02 08:30:00', 'America/Argentina/Buenos_Aires');
        $this->assertTrue($envio->programado_para->equalTo($apertura), 'De noche se programa a la próxima apertura del worker.');
        $this->assertTrue($envio->vence_at->equalTo($apertura->copy()->addHours(6)));
        $this->assertSame([], $this->whatsapp->plantillas);
        $this->assertSame([], $this->whatsapp->textos);
        $this->assertFalse(LeadMessage::query()->where('lead_id', $enviado['lead']->id)->where('content', 'like', 'No salió el WhatsApp de confirmación%')->exists());
        $cola = app(WhatsappWebColaService::class);
        $this->assertNull($cola->reclamar('worker-personal-de-prueba'));
        Carbon::setTestNow($apertura);
        $reclamo = $cola->reclamar('worker-personal-de-prueba');
        $this->assertNotNull($reclamo);
        $this->assertSame((int) $envio->id, $reclamo['id']);
    }

    public function test_reserva_y_job_repetidos_no_duplican_la_confirmacion(): void
    {
        $this->crear_a_lucas_para_la_reunion(false);
        $enviado = $this->enviar_y_obtener('calificado');
        $turno = ['dia' => '2026-12-03', 'franja' => 'tarde'];

        $this->reservar_turno($enviado['uuid'], $turno)->assertStatus(201);
        $primera = $this->confirmacion_de($enviado['uuid']);
        $this->reservar_turno($enviado['uuid'], $turno)->assertStatus(409);

        $job = new ConfirmarReunionWebJob((int) $primera->lead_cuestionario_id);
        $job->handle();

        $this->assertSame((int) $primera->id, (int) $this->confirmacion_de($enviado['uuid'])->id);
    }

    public function test_una_confirmacion_vencida_se_muestra_y_no_se_reprograma(): void
    {
        $lucas = $this->crear_a_lucas_para_la_reunion(true);
        $enviado = $this->enviar_y_obtener('calificado');
        $inicio = $this->primer_horario_libre($enviado['uuid']);
        $this->reservar_turno($enviado['uuid'], ['inicio' => $inicio])->assertStatus(201);
        $envio = $this->confirmacion_de($enviado['uuid']);
        Carbon::setTestNow($envio->vence_at->copy()->addSecond());
        app(WhatsappWebColaService::class)->mantener(\Illuminate\Support\Carbon::now());

        $cuestionario = LeadCuestionario::query()->findOrFail($envio->lead_cuestionario_id);
        $conversacion = app(CuestionarioConversacionService::class);
        $ficha = $conversacion->mostrar($cuestionario, null, 20);
        $this->assertSame('vencido', $ficha['envios_web'][0]['estado']);
        $this->assertFalse($ficha['envios_web'][0]['reprogramable']);

        $resultado = $conversacion->reprogramar_envio($cuestionario, (int) $envio->id, $lucas);
        $this->assertSame(409, $resultado['status']);
        $this->assertSame('no_reprogramable', $resultado['body']['code']);
        $this->assertSame('vencido', $envio->fresh()->estado);
    }

    public function test_un_ensayo_puede_reservar_sin_encolar_una_confirmacion(): void
    {
        FollowupTemplate::create([
            'template_name' => self::PLANTILLA,
            'estado'        => 'videollamada_lucas',
            'dia_numero'    => 0,
            'body_template' => 'Hola {{1}}, queda confirmada tu videollamada del {{2}}. {{3}}',
            'language_code' => 'es_AR',
            'activa'        => true,
            'meta_status'   => 'APPROVED',
            'meta_category' => 'UTILITY',
        ]);
        $this->crear_a_lucas_para_la_reunion(false);
        $correo = 'ensayo-reunion-diagnostico@ejemplo.test';
        AdminSetting::set(PruebaSettings::KEY_ENSAYO_CORREOS, $correo);
        $enviado = $this->enviar_y_obtener('calificado', ['email' => $correo]);
        $this->assertTrue($enviado['respuesta']->json('ensayo'));

        $this->reservar_turno($enviado['uuid'], ['dia' => '2026-12-03', 'franja' => 'tarde'])->assertStatus(201);

        $id = $this->fila_del_cuestionario($enviado['uuid'])->id;
        $this->assertFalse(WhatsappWebEnvio::query()->where('lead_cuestionario_id', $id)->exists());
        $this->assertSame([], $this->whatsapp->plantillas);
        $this->assertSame([], $this->whatsapp->textos);
    }

    private function confirmacion_de(string $uuid): WhatsappWebEnvio
    {
        $id = $this->fila_del_cuestionario($uuid)->id;
        $filas = WhatsappWebEnvio::query()->where('lead_cuestionario_id', $id)->where('origen', self::ORIGEN_CONFIRMACION)->get();
        $this->assertCount(1, $filas, 'La reserva tiene una sola confirmación en la cola del WhatsApp personal.');

        return $filas->first();
    }

    /**
     * CA12. `cuestionario:crear-plantilla` sin `--crear` es una simulación: termina bien, no hace ningún pedido a Meta y no escribe
     * ninguna fila en `followup_templates`.
     *
     * @return void
     */
    public function test_comando_simula_sin_tocar_meta(): void
    {
        $this->assertArrayHasKey('cuestionario:crear-plantilla', Artisan::all(), 'Falta el comando cuestionario:crear-plantilla.');
        $antes = FollowupTemplate::query()->count();

        $salida = Artisan::call('cuestionario:crear-plantilla');

        $this->assertSame(0, $salida, 'La simulación termina bien.');
        $this->assertSame(0, $this->pedidos_a_meta(), 'No llama a Meta.');
        $this->assertSame($antes, FollowupTemplate::query()->count(), 'No escribe filas.');
        $this->assertSame(0, FollowupTemplate::query()->where('template_name', self::PLANTILLA)->count(), 'No registra la plantilla.');
        $this->assertStringContainsString(self::PLANTILLA, Artisan::output(), 'Muestra qué crearía.');
    }
}
