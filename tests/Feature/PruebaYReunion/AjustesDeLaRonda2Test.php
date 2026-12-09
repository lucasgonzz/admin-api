<?php

namespace Tests\Feature\PruebaYReunion;

use App\Models\AdminSetting;
use App\Models\AdminTask;
use App\Services\LeadFlujoEntradaService;
use App\Services\LeadOrigenService;
use App\Services\LeadPruebaYReunionService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Ronda 2 de la misión embudo-prueba-y-reunion-lucas (hallazgos A2, C1 y notas de la revisión): el comando prende el flujo y sella el modo, la
 * bienvenida nueva sólo vale para leads creados después y no externos, y la reunión vacía la caché y no deja un evento huérfano sin Meet.
 */
class AjustesDeLaRonda2Test extends TestCase
{
    use DatabaseTransactions;
    use BaseDePruebaYReunion;

    /** @var bool true = el Google simulado crea el evento sin devolver link de Meet. */
    private $sin_meet = false;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->preparar_pyr(true);
        $this->sellar_el_flujo_un_dia_atras();
    }

    /**
     * @return void
     */
    protected function tearDown(): void
    {
        $this->desarmar_pyr();

        parent::tearDown();
    }

    /**
     * Google simulado: igual que el de la base, pero con la opción de crear el evento sin link de Meet.
     *
     * @param \Illuminate\Http\Client\Request $request
     *
     * @return mixed
     */
    protected function responder_como_google($request)
    {
        if ($this->sin_meet && $request->method() === 'POST' && strpos($request->url(), 'www.googleapis.com/calendar/v3/calendars/') !== false) {
            return Http::response(['id' => 'evt-sin-meet'], 200);
        }

        /* La del trait (no se puede llamar con `parent::` en un trait): se replica lo mínimo que usan estos tests. */
        $url = $request->url();
        if (strpos($url, 'api.anthropic.com') !== false) {
            $this->pedidos_a_la_ia[] = (string) $request->body();

            return empty($this->cola_ia) ? Http::response(['error' => 'Sin respuestas en la cola.'], 500) : Http::response(array_shift($this->cola_ia), 200);
        }
        if (strpos($url, 'oauth2.googleapis.com/token') !== false) {
            return Http::response(['access_token' => 'tok-de-prueba', 'expires_in' => 3600, 'token_type' => 'Bearer'], 200);
        }
        if (strpos($url, 'calendar/v3/freeBusy') !== false) {
            $datos      = $request->data();
            $calendario = isset($datos['items'][0]['id']) ? $datos['items'][0]['id'] : self::$CALENDARIO_DE_LUCAS;
            $ocupados   = [];
            foreach ($this->ocupados_de_google as $rango) {
                $ocupados[] = ['start' => $rango[0], 'end' => $rango[1]];
            }

            return Http::response(['calendars' => [$calendario => ['busy' => $ocupados]]], 200);
        }
        if (strpos($url, 'www.googleapis.com/calendar/v3/calendars/') !== false && $request->method() === 'POST') {
            return Http::response(['id' => 'evt-pyr-1', 'hangoutLink' => self::$MEET_DE_PRUEBA], 200);
        }

        return Http::response(['ok' => true], 200);
    }

    // ------------------------------------------------------------------------------------------
    // A2 — comando
    // ------------------------------------------------------------------------------------------

    /**
     * El ensayo muestra el flujo y avisa de los textos propios sin escribir; con --aplicar prende el flujo apagado y sella el modo una sola vez.
     *
     * @return void
     */
    public function test_el_comando_prende_el_flujo_sella_el_modo_y_avisa_los_textos(): void
    {
        AdminSetting::set(self::$KEY_PYR, '0');
        AdminSetting::set(self::$KEY_CHARLA_PYR, '1');
        AdminSetting::set(LeadFlujoEntradaService::KEY_ACTIVO, '0');
        AdminSetting::set('lead_embudo_paso_charla_nuevo_3h', 'Texto propio de la charla');
        AdminSetting::set('lead_embudo_paso_link_2h', 'Este sigue rigiendo');

        Artisan::call('embudo:prueba-y-reunion');
        $ensayo = Artisan::output();
        $this->assertStringContainsString('APAGADO', $ensayo, 'El ensayo dice que el flujo está apagado.');
        $this->assertStringContainsString('lead_embudo_paso_charla_nuevo_3h', $ensayo, 'Y avisa del texto propio que deja de regir.');
        $this->assertStringNotContainsString('lead_embudo_paso_link_2h', $ensayo, 'Los pasos del link siguen rigiendo: no se avisan.');
        $this->assertSame('0', AdminSetting::query()->where('key', LeadFlujoEntradaService::KEY_ACTIVO)->value('value'), 'El ensayo no escribe.');
        $this->assertNull(LeadPruebaYReunionService::activado_en());

        Artisan::call('embudo:prueba-y-reunion', ['--aplicar' => true]);
        AdminSetting::flush_memo();
        $this->assertTrue(LeadFlujoEntradaService::activo(), 'Prendió el flujo de entrada.');
        $this->assertNotNull(LeadFlujoEntradaService::activado_en(), 'Con su fecha de encendido.');
        $sello = AdminSetting::query()->where('key', LeadPruebaYReunionService::KEY_ACTIVADO_EN)->value('value');
        $this->assertNotEmpty($sello, 'Sellado el primer encendido del modo.');

        $this->avanzar(600);
        Artisan::call('embudo:prueba-y-reunion', ['--aplicar' => true]);
        $this->assertStringContainsStringIgnoringCase('sin cambios', Artisan::output());
        $this->assertSame($sello, AdminSetting::query()->where('key', LeadPruebaYReunionService::KEY_ACTIVADO_EN)->value('value'), 'El sello no se pisa.');
    }

    // ------------------------------------------------------------------------------------------
    // C1 — bienvenida sólo para leads nuevos y no externos
    // ------------------------------------------------------------------------------------------

    /**
     * Un lead en curso al prender el modo no recibe pyr_3/pyr_4; uno externo tampoco; uno creado después sí recibe los cuatro.
     *
     * @return void
     */
    public function test_los_puntos_nuevos_son_para_leads_nuevos_y_no_externos(): void
    {
        $en_curso = $this->crear_lead_de_flujo('nuevo');
        $this->mensaje_del_lead($en_curso, 'Hola, quiero info');
        $this->dejar_entregado_el_paso_1($en_curso);

        $externo = $this->crear_lead_de_flujo('nuevo');
        $externo->origen = LeadOrigenService::ORIGEN_REFERIDO;
        $externo->save();
        $this->mensaje_del_lead($externo, 'Hola, me pasaron tu contacto');

        AdminSetting::set(LeadPruebaYReunionService::KEY_ACTIVADO_EN, Carbon::now()->addSeconds(30)->toIso8601String());
        $this->avanzar(60);

        $nuevo = $this->crear_lead_de_flujo('nuevo');
        $this->mensaje_del_lead($nuevo, 'Hola, quiero info');
        $externo_nuevo = $this->crear_lead_de_flujo('nuevo');
        $externo_nuevo->origen = LeadOrigenService::ORIGEN_WHATSAPP_PERSONAL;
        $externo_nuevo->save();

        $debidos_del_nuevo = LeadFlujoEntradaService::puntos_debidos($nuevo->fresh());
        $this->assertSame(['pyr_1', 'pyr_2', 'pyr_3', 'pyr_4'], $debidos_del_nuevo, 'El lead creado después recibe los cuatro.');

        foreach ([$en_curso, $externo, $externo_nuevo] as $lead) {
            foreach (LeadFlujoEntradaService::puntos_debidos($lead->fresh()) as $punto) {
                $this->assertStringStartsNotWith('pyr_', $punto, 'Ni el lead en curso ni el externo reciben un punto de la bienvenida nueva.');
            }
        }

        /* completar_paquete del lead en curso: el mensaje no se completa con pyr_3 ni pyr_4. */
        $paquete = LeadFlujoEntradaService::completar_paquete($en_curso->fresh(), $this->paquete_ia('Te cuento cómo funciona.', 'nuevo'), false);
        $this->assertStringNotContainsString(LeadPruebaYReunionService::DEFAULT_LLEGADA_3, (string) $paquete['mensaje_sugerido']);
        $this->assertStringNotContainsString(LeadPruebaYReunionService::DEFAULT_LLEGADA_4, (string) $paquete['mensaje_sugerido']);

        /* El del lead nuevo sí. */
        $paquete_nuevo = LeadFlujoEntradaService::completar_paquete($nuevo->fresh(), $this->paquete_ia('Te cuento cómo funciona.', 'nuevo'), false);
        $this->assertStringContainsString(LeadPruebaYReunionService::DEFAULT_LLEGADA_3, (string) $paquete_nuevo['mensaje_sugerido']);
    }

    /**
     * Ronda 3. Un lead externo creado DESPUÉS del sello, con el modo prendido, no tiene puntos debidos: `completar_paquete` no le agrega ningún texto
     * de bienvenida ni de prueba («gratis»); uno no externo sigue recibiendo los pyr_*.
     *
     * @return void
     */
    public function test_el_externo_con_el_modo_prendido_no_recibe_ningun_texto_automatico(): void
    {
        AdminSetting::set(LeadPruebaYReunionService::KEY_ACTIVADO_EN, Carbon::now()->subMinute()->toIso8601String());

        foreach ([LeadOrigenService::ORIGEN_REFERIDO, LeadOrigenService::ORIGEN_WHATSAPP_PERSONAL, LeadOrigenService::ORIGEN_LLAMADA, LeadOrigenService::ORIGEN_OTRO] as $origen) {
            $externo = $this->crear_lead_de_flujo('nuevo');
            $externo->origen = $origen;
            $externo->save();
            $this->mensaje_del_lead($externo, 'Hola, me pasó tu contacto un colega');

            $this->assertSame([], LeadFlujoEntradaService::puntos_debidos($externo->fresh()), "«{$origen}»: sin puntos debidos.");

            $paquete = LeadFlujoEntradaService::completar_paquete($externo->fresh(), $this->paquete_ia('Hola, soy Martín. Contame de tu negocio.', 'nuevo'), false);
            $mensaje = (string) $paquete['mensaje_sugerido'];
            $this->assertSame('Hola, soy Martín. Contame de tu negocio.', $mensaje, "«{$origen}»: la respuesta de Martín sale tal cual.");
            $this->assertStringNotContainsStringIgnoringCase(' gratis ', ' ' . $mensaje . ' ');
        }

        $nuevo = $this->crear_lead_de_flujo('nuevo');
        $this->mensaje_del_lead($nuevo, 'Hola, quiero info');
        $this->assertSame(['pyr_1', 'pyr_2', 'pyr_3', 'pyr_4'], LeadFlujoEntradaService::puntos_debidos($nuevo->fresh()), 'El no externo sigue recibiendo los cuatro.');
    }

    // ------------------------------------------------------------------------------------------
    // Reunión — caché y evento sin Meet
    // ------------------------------------------------------------------------------------------

    /**
     * Al crear el evento se vacía la caché del día: el horario recién tomado deja de ofrecerse aunque la consulta anterior se haya cacheado.
     *
     * @return void
     */
    public function test_al_crear_el_evento_se_vacia_la_cache_del_dia(): void
    {
        $this->sembrar_protocolo_de_leads();
        $this->espiar_whatsapp();
        $this->crear_a_lucas_para_la_reunion(true);
        $this->fakear_google();

        $lead     = $this->lead_con_la_bienvenida('link_enviado');
        $horarios = $this->horarios_del_bloque(\App\Services\ReunionConLucasService::bloque_para_el_agente(true));
        $elegido  = $horarios[0];

        $this->aplicar_la_reunion($lead, $this->paquete_ia('Dale.', 'link_enviado', 'conversacional', [], ['reunion_lucas' => ['inicio' => $elegido]]));

        /* Google ahora informa ese horario como ocupado; sin vaciar la caché se seguiría ofreciendo. */
        $inicio = Carbon::parse($elegido, 'America/Argentina/Buenos_Aires');
        $this->ocupados_de_google = [[$inicio->toIso8601String(), $inicio->copy()->addMinutes(45)->toIso8601String()]];

        $otro = $this->lead_con_la_bienvenida('link_enviado');
        $nuevos = $this->horarios_del_bloque(\App\Services\ReunionConLucasService::bloque_para_el_agente(true));
        $this->assertNotContains($elegido, $nuevos, 'El horario tomado no se vuelve a ofrecer.');
    }

    /**
     * Google crea el evento pero sin link de Meet: se considera agendado (sin evento huérfano ni tarea de coordinar), la tarea lo avisa y el
     * mensaje dice que Lucas manda el link.
     *
     * @return void
     */
    public function test_evento_sin_meet_queda_agendado_y_lucas_manda_el_link(): void
    {
        $this->sembrar_protocolo_de_leads();
        $this->espiar_whatsapp();
        $this->crear_a_lucas_para_la_reunion(true);
        $this->fakear_google();
        $this->sin_meet = true;

        $lead     = $this->lead_con_la_bienvenida('link_enviado');
        $horarios = $this->horarios_del_bloque(\App\Services\ReunionConLucasService::bloque_para_el_agente(true));

        $mensaje = $this->aplicar_la_reunion($lead, $this->paquete_ia('Perfecto, quedamos.', 'link_enviado', 'conversacional', [], ['reunion_lucas' => ['inicio' => $horarios[0]]]));

        $this->assertCount(1, $this->eventos_creados_en_google(), 'Un solo evento.');
        $tareas = AdminTask::query()->where('lead_id', $lead->id)->where('created_via', 'reunion_lucas')->get();
        $this->assertCount(1, $tareas, 'Una sola tarea.');
        $this->assertStringStartsWith('Reunión con', (string) $tareas[0]->title, 'Está agendada, no «Coordinar reunión».');
        $this->assertStringContainsString('no devolvió el link de Meet', (string) $tareas[0]->content);
        $this->assertStringContainsString('Lucas te manda el link de la videollamada.', (string) $mensaje->content);

        /* Repetir el paquete no crea otro evento ni cambia la frase. */
        $this->avanzar(120);
        $this->mensaje_del_lead($lead, 'Dale, confirmo');
        $otro = $this->aplicar_la_reunion($lead, $this->paquete_ia('Perfecto.', 'link_enviado', 'conversacional', [], ['reunion_lucas' => ['inicio' => $horarios[0]]]));
        $this->assertCount(1, $this->eventos_creados_en_google());
        $this->assertStringContainsString('Lucas te manda el link de la videollamada.', (string) $otro->content);
    }

    /**
     * Aplica la reunión con Lucas sobre un paquete del agente y devuelve el mensaje resultante con la forma de un `LeadMessage` (`content`).
     *
     * Ronda 2 (3/12/2026): Martín ya NO propone ni agenda reuniones y `LeadPruebaYReunionService` descarta la clave `reunion_lucas`; el
     * servicio de la reunión queda apagado pero intacto (E5). Estos tests lo siguen fijando por su punto de entrada propio
     * (`ReunionConLucasService::aplicar`), con las mismas aserciones de la ronda 1.
     *
     * @param \App\Models\Lead        $lead
     * @param array<string, mixed> $paquete Paquete del agente con `reunion_lucas`.
     *
     * @return \stdClass Con `content`: el `mensaje_sugerido` que sale al lead.
     */
    private function aplicar_la_reunion(\App\Models\Lead $lead, array $paquete): \stdClass
    {
        $resultado = \App\Services\ReunionConLucasService::aplicar($lead->fresh(), $paquete);

        return (object) ['content' => (string) (isset($resultado['mensaje_sugerido']) ? $resultado['mensaje_sugerido'] : '')];
    }
}
