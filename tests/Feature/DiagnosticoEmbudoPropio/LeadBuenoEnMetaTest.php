<?php

namespace Tests\Feature\DiagnosticoEmbudoPropio;

use App\Models\AdminSetting;
use App\Models\LeadEventoMeta;
use App\Services\MetaConversionesService;
use App\Services\Prueba\PruebaSettings;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

/**
 * U1 de la misión diagnostico-embudo-propio: cuando Lucas marca un diagnóstico como «Bueno» el servidor le avisa a Meta con el evento `LeadBueno`
 * (la señal para que la campaña traiga más gente como ese lead). Criterios CA3, CA4 y CA5 del PLAN.
 *
 * Reglas bajo prueba:
 *  - Una sola fila por lead (`cc-lead-<id>-web-leadbueno`), por el conjunto de datos de la web, con el contexto del navegador de su
 *    `SubmitApplication` y `custom_data = {content_name, resultado}`; sale aunque el canal del lead sea WhatsApp y no cambia ese canal.
 *  - Sólo Bueno avisa a Meta; No sirve nunca crea fila; quitar o cambiar la marca no retracta.
 *  - Ensayo, sin lead, ya registrado, sin configurar y fuera de la ventana de 7 días: cada uno con su `meta.estado` y su mensaje.
 *
 * Meta va simulada (`Http::fake`); la cola con `Queue::fake()` cuando el test mira el estado `pendiente` (con la cola de pruebas sincrónica la
 * fila pasaría a `enviado` en el acto).
 *
 * 🔴 Hoy están EN ROJO: la ruta `PUT …/marca` no existe (404) y `LeadEventoMeta` no tiene las constantes de `LeadBueno`.
 */
class LeadBuenoEnMetaTest extends BaseDelEmbudoPropio
{
    /** Textos de `meta.mensaje` por estado (PLAN §6, CA5). */
    const MENSAJES = [
        'pendiente'      => 'Le avisamos a Meta que este lead fue bueno.',
        'sin_configurar' => 'Falta configurar el píxel: se manda cuando esté.',
        'ensayo'         => 'Es un ensayo: no se le avisa a Meta.',
        'sin_lead'       => 'Este diagnóstico no tiene lead: no hay a quién informar a Meta.',
        'omitido'        => 'Meta ya no lo puede atribuir al anuncio: el diagnóstico tiene más de 7 días. Quedó marcado como Bueno, pero no se le avisó a Meta.',
    ];

    /**
     * Un tibio de hace dos días, con su lead y su fila `SubmitApplication` (el camino real del diagnóstico).
     *
     * @return array{uuid: string, telefono: string, lead: \App\Models\Lead, respuesta: \Illuminate\Testing\TestResponse, cuestionario: \App\Models\LeadCuestionario}
     */
    private function tibio_de_hace_dos_dias(): array
    {
        $enviado = $this->diagnostico('tibio', Carbon::now()->subDays(2));
        $this->assertNotNull($enviado['lead'], 'Precondición: el tibio tiene lead.');
        $this->assertCount(1, LeadEventoMeta::query()->where('lead_id', $enviado['lead']->id)->where('evento', 'SubmitApplication')->get(), 'Precondición: tiene su SubmitApplication.');

        return $enviado;
    }

    /**
     * CA3. Marcar Bueno un tibio de hace 2 días con su `SubmitApplication` crea UNA fila `LeadBueno` del canal web, con el `event_id` del contrato, `pendiente`
     * y el `contexto_web` de la solicitud; la respuesta dice `meta.estado = pendiente` con su mensaje. Al enviarla, el payload es del sitio
     * (`action_source = website`) y lleva `custom_data = {content_name: diagnostico, resultado: tibio}`.
     *
     * @return void
     */
    public function test_bueno_encola_leadbueno_con_contexto_y_custom_data(): void
    {
        Queue::fake();
        $enviado = $this->tibio_de_hace_dos_dias();
        $lead    = $enviado['lead'];

        $respuesta = $this->marcar_como((int) $enviado['cuestionario']->id, 'bueno');
        $respuesta->assertStatus(200);
        $this->assertSame('pendiente', $respuesta->json('meta.estado'));
        $this->assertSame(self::MENSAJES['pendiente'], $respuesta->json('meta.mensaje'));

        $filas = $this->filas_lead_bueno((int) $lead->id);
        $this->assertCount(1, $filas, 'Queda UNA fila LeadBueno.');
        $fila = $filas[0];
        $this->assertSame(LeadEventoMeta::CANAL_WEB, $fila->canal);
        $this->assertSame('cc-lead-' . $lead->id . '-web-leadbueno', $fila->event_id);
        $this->assertSame(LeadEventoMeta::ESTADO_PENDIENTE, $fila->estado);
        $this->assertSame(Carbon::now()->getTimestamp(), $fila->event_time->getTimestamp(), 'El event_time es el momento de la marca.');

        /* Hereda el contexto del navegador de su SubmitApplication: así Meta lo cruza con el clic del anuncio. */
        $solicitud = LeadEventoMeta::query()->where('lead_id', $lead->id)->where('evento', 'SubmitApplication')->first();
        $this->assertNotEmpty($solicitud->contexto_web, 'Precondición: la solicitud guardó el contexto.');
        $this->assertSame($solicitud->contexto_web, $fila->contexto_web, 'El LeadBueno copia el contexto de la SubmitApplication.');

        /* Con la fila ya creada en el modelo real, las constantes del contrato existen. */
        $this->assertSame(self::EVENTO_LEAD_BUENO, constant(LeadEventoMeta::class . '::EVENTO_WEB_LEAD_BUENO'));

        /* El envío arma el payload del sitio con el custom_data del contrato. */
        app(MetaConversionesService::class)->enviar($fila->fresh());
        $enviados = $this->lead_bueno_enviados();
        $this->assertCount(1, $enviados, 'Un LeadBueno salió a Meta.');
        $evento = $enviados[0];
        $this->assertSame('cc-lead-' . $lead->id . '-web-leadbueno', $evento['event_id']);
        $this->assertSame('website', $evento['action_source']);
        $this->assertSame(self::URL_PAGINA, $evento['event_source_url'], 'La URL de la página del diagnóstico, la de su solicitud.');
        $this->assertSame(['content_name' => 'diagnostico', 'resultado' => 'tibio'], $evento['custom_data']);
        $this->assertSame(LeadEventoMeta::ESTADO_ENVIADO, $fila->fresh()->estado);
    }

    /**
     * CA3 (canal). Un lead cuyo canal es WhatsApp (tiene `ctwa_clid`) igual manda el `LeadBueno` por el conjunto de datos de la web, y después de eso su
     * `canal_del_lead` sigue siendo `whatsapp` (el `LeadBueno` no decide el canal).
     *
     * @return void
     */
    public function test_sale_aunque_el_canal_sea_whatsapp(): void
    {
        Queue::fake();
        $enviado = $this->tibio_de_hace_dos_dias();
        $lead    = $enviado['lead'];

        /* El anuncio de WhatsApp lo atribuye más tarde: el lead pasa a tener click id. */
        DB::table('leads')->where('id', $lead->id)->update(['ctwa_clid' => 'ctwa-de-prueba-123', 'origen' => 'anuncio_whatsapp']);
        $lead = $lead->fresh();
        $this->assertSame(LeadEventoMeta::CANAL_WHATSAPP, MetaConversionesService::canal_del_lead($lead), 'Precondición: el canal del lead es WhatsApp.');

        $this->marcar_como((int) $enviado['cuestionario']->id, 'bueno')->assertStatus(200);

        $filas = $this->filas_lead_bueno((int) $lead->id);
        $this->assertCount(1, $filas, 'El LeadBueno se registra aunque el canal sea WhatsApp.');
        $this->assertSame(LeadEventoMeta::CANAL_WEB, $filas[0]->canal, 'Va por el conjunto de datos de la web.');
        $this->assertSame(LeadEventoMeta::ESTADO_PENDIENTE, $filas[0]->estado);

        /* El envío no pasa por el control de canal de WhatsApp (como la SubmitApplication). */
        app(MetaConversionesService::class)->enviar($filas[0]->fresh());
        $this->assertCount(1, $this->lead_bueno_enviados(), 'Salió a Meta.');
        $this->assertSame(LeadEventoMeta::ESTADO_ENVIADO, $filas[0]->fresh()->estado);

        /* Y el LeadBueno no le cambia el canal al lead. */
        $this->assertSame(LeadEventoMeta::CANAL_WHATSAPP, MetaConversionesService::canal_del_lead($lead->fresh()), 'El canal sigue siendo whatsapp.');
    }

    /**
     * CA4. Marcar Bueno, pasar a No sirve y volver a Bueno deja UNA sola fila y la respuesta dice `ya_registrado`; No sirve nunca crea fila y no retracta;
     * un ensayo del cuestionario no deja fila pendiente (`ensayo`); un lead de ensayo deja la fila `omitido` con el motivo de ensayo; un descalificado sin
     * lead no deja fila (`sin_lead`).
     *
     * @return void
     */
    public function test_una_sola_fila_y_casos_sin_envio(): void
    {
        Queue::fake();

        /* Una sola fila aunque la marca vaya y venga. */
        $enviado = $this->tibio_de_hace_dos_dias();
        $id      = (int) $enviado['cuestionario']->id;
        $lead_id = (int) $enviado['lead']->id;

        $this->marcar_como($id, 'bueno')->assertStatus(200);
        $this->assertCount(1, $this->filas_lead_bueno($lead_id));

        $this->marcar_como($id, 'no_sirve')->assertStatus(200);
        $this->assertCount(1, $this->filas_lead_bueno($lead_id), 'Pasar a No sirve no retracta ni borra la fila.');

        $de_nuevo = $this->marcar_como($id, 'bueno');
        $de_nuevo->assertStatus(200);
        $this->assertCount(1, $this->filas_lead_bueno($lead_id), 'Volver a Bueno no crea otra fila.');
        $this->assertSame('ya_registrado', $de_nuevo->json('meta.estado'));

        /* No sirve de entrada: nunca crea fila. */
        $otro = $this->tibio_de_hace_dos_dias();
        $filas_antes = $this->cantidad_de_filas_de_meta();
        $this->marcar_como((int) $otro['cuestionario']->id, 'no_sirve')->assertStatus(200);
        $this->assertCount(0, $this->filas_lead_bueno((int) $otro['lead']->id), 'No sirve no le avisa a Meta.');
        $this->assertSame($filas_antes, $this->cantidad_de_filas_de_meta(), 'No sirve no crea ninguna fila de Meta.');
        $this->assertSame('bueno', $this->columnas_de_marca($id)->marca, 'El primero sigue marcado Bueno.');

        /* Ensayo del cuestionario: sin fila pendiente. */
        $correo = 'ensayo-lead-bueno@ejemplo.test';
        AdminSetting::set(PruebaSettings::KEY_ENSAYO_CORREOS, $correo);
        $ensayo = $this->diagnostico('tibio', Carbon::now()->subDays(1), ['email' => $correo]);
        $this->assertTrue((bool) $ensayo['cuestionario']->ensayo, 'Precondición: es un ensayo.');
        $respuesta_ensayo = $this->marcar_como((int) $ensayo['cuestionario']->id, 'bueno');
        $respuesta_ensayo->assertStatus(200);
        $this->assertSame('ensayo', $respuesta_ensayo->json('meta.estado'));
        $this->assertCount(0, $this->lead_bueno_filas_que_pueden_salir((int) $ensayo['lead']->id), 'Un ensayo no deja una fila que pueda salir.');

        /* Lead de ensayo (el cuestionario no lo es, pero el correo del lead sí): la fila nace omitida con el motivo de ensayo. */
        $lead_ensayo = $this->tibio_de_hace_dos_dias();
        DB::table('leads')->where('id', $lead_ensayo['lead']->id)->update(['email' => $correo]);
        $respuesta_lead = $this->marcar_como((int) $lead_ensayo['cuestionario']->id, 'bueno');
        $respuesta_lead->assertStatus(200);
        $this->assertSame('ensayo', $respuesta_lead->json('meta.estado'));
        $this->assertCount(0, $this->lead_bueno_filas_que_pueden_salir((int) $lead_ensayo['lead']->id));
        foreach ($this->filas_lead_bueno((int) $lead_ensayo['lead']->id) as $fila) {
            $this->assertSame(LeadEventoMeta::ESTADO_OMITIDO, $fila->estado);
            $this->assertSame(LeadEventoMeta::MOTIVO_ENSAYO, $fila->ultimo_error);
        }
        AdminSetting::set(PruebaSettings::KEY_ENSAYO_CORREOS, '');

        /* Descalificado sin lead: no hay a quién informar. */
        $sin_lead = $this->diagnostico('descalificado', Carbon::now()->subDays(1));
        $this->assertNull($sin_lead['lead'], 'Precondición: el descalificado no tiene lead.');
        $antes = $this->cantidad_de_filas_de_meta();
        $respuesta_sin_lead = $this->marcar_como((int) $sin_lead['cuestionario']->id, 'bueno');
        $respuesta_sin_lead->assertStatus(200);
        $this->assertSame('sin_lead', $respuesta_sin_lead->json('meta.estado'));
        $this->assertSame($antes, $this->cantidad_de_filas_de_meta(), 'Sin lead no se crea ninguna fila.');
        $this->assertSame([], $this->lead_bueno_enviados(), 'Nada de esto salió a Meta.');
    }

    /**
     * Las filas `LeadBueno` de un lead que todavía pueden salir hacia Meta (`pendiente`, `enviando`, `sin_configurar`, `error`).
     *
     * @param int $lead_id
     *
     * @return \Illuminate\Support\Collection
     */
    private function lead_bueno_filas_que_pueden_salir(int $lead_id)
    {
        return $this->filas_lead_bueno($lead_id)->filter(function ($fila) {
            return in_array($fila->estado, [LeadEventoMeta::ESTADO_PENDIENTE, LeadEventoMeta::ESTADO_ENVIANDO, LeadEventoMeta::ESTADO_SIN_CONFIGURAR, LeadEventoMeta::ESTADO_ERROR], true);
        })->values();
    }

    /**
     * CA5. Un diagnóstico de hace 8 días deja la fila `omitido` con el motivo de «fuera de la ventana» y nada sale a Meta; uno de 6 días 23 horas
     * sigue `pendiente`.
     *
     * @return void
     */
    public function test_fuera_de_ventana_queda_omitido(): void
    {
        Queue::fake();

        /* 8 días: queda el registro pero no sale. */
        $viejo     = $this->diagnostico('tibio', Carbon::now()->subDays(8));
        $respuesta = $this->marcar_como((int) $viejo['cuestionario']->id, 'bueno');
        $respuesta->assertStatus(200);
        $this->assertSame('omitido', $respuesta->json('meta.estado'));

        $filas = $this->filas_lead_bueno((int) $viejo['lead']->id);
        $this->assertCount(1, $filas, 'Queda el registro de que se intentó.');
        $this->assertSame(LeadEventoMeta::ESTADO_OMITIDO, $filas[0]->estado);
        $this->assertSame(constant(LeadEventoMeta::class . '::MOTIVO_LEAD_BUENO_FUERA_DE_VENTANA'), $filas[0]->ultimo_error);
        $this->assertSame([], $this->lead_bueno_enviados(), 'Nada salió a Meta.');
        $this->assertSame(7, constant(LeadEventoMeta::class . '::DIAS_PARA_LEAD_BUENO'));

        /* 6 días 23 horas: todavía entra en la ventana. */
        $justo     = $this->diagnostico('tibio', Carbon::now()->subDays(6)->subHours(23));
        $respuesta = $this->marcar_como((int) $justo['cuestionario']->id, 'bueno');
        $respuesta->assertStatus(200);
        $this->assertSame('pendiente', $respuesta->json('meta.estado'));
        $filas = $this->filas_lead_bueno((int) $justo['lead']->id);
        $this->assertCount(1, $filas);
        $this->assertSame(LeadEventoMeta::ESTADO_PENDIENTE, $filas[0]->estado);
    }

    /**
     * CA5 (textos). Cada estado devuelve su `meta.estado` y su `meta.mensaje` exactos: pendiente, sin_configurar (falta el píxel de la web),
     * ensayo, sin_lead y omitido (más de 7 días).
     *
     * @return void
     */
    public function test_mensajes_por_estado(): void
    {
        Queue::fake();

        /* pendiente */
        $pendiente = $this->diagnostico('tibio', Carbon::now()->subDays(2));
        $r         = $this->marcar_como((int) $pendiente['cuestionario']->id, 'bueno');
        $r->assertStatus(200);
        $this->assertSame('pendiente', $r->json('meta.estado'));
        $this->assertSame(self::MENSAJES['pendiente'], $r->json('meta.mensaje'));

        /* omitido (más de 7 días) */
        $viejo = $this->diagnostico('tibio', Carbon::now()->subDays(9));
        $r     = $this->marcar_como((int) $viejo['cuestionario']->id, 'bueno');
        $r->assertStatus(200);
        $this->assertSame('omitido', $r->json('meta.estado'));
        $this->assertSame(self::MENSAJES['omitido'], $r->json('meta.mensaje'));

        /* sin lead */
        $sin_lead = $this->diagnostico('descalificado', Carbon::now()->subDays(1));
        $r        = $this->marcar_como((int) $sin_lead['cuestionario']->id, 'bueno');
        $r->assertStatus(200);
        $this->assertSame('sin_lead', $r->json('meta.estado'));
        $this->assertSame(self::MENSAJES['sin_lead'], $r->json('meta.mensaje'));

        /* ensayo */
        $correo = 'ensayo-mensajes@ejemplo.test';
        AdminSetting::set(PruebaSettings::KEY_ENSAYO_CORREOS, $correo);
        $ensayo = $this->diagnostico('tibio', Carbon::now()->subDays(1), ['email' => $correo]);
        $r      = $this->marcar_como((int) $ensayo['cuestionario']->id, 'bueno');
        $r->assertStatus(200);
        $this->assertSame('ensayo', $r->json('meta.estado'));
        $this->assertSame(self::MENSAJES['ensayo'], $r->json('meta.mensaje'));
        AdminSetting::set(PruebaSettings::KEY_ENSAYO_CORREOS, '');

        /* sin_configurar: falta el token del píxel de la web. */
        config(['services.meta_capi.web_token' => '']);
        $sin_config = $this->diagnostico('tibio', Carbon::now()->subDays(2));
        $r          = $this->marcar_como((int) $sin_config['cuestionario']->id, 'bueno');
        $r->assertStatus(200);
        $this->assertSame('sin_configurar', $r->json('meta.estado'));
        $this->assertSame(self::MENSAJES['sin_configurar'], $r->json('meta.mensaje'));
        $this->assertSame(LeadEventoMeta::ESTADO_SIN_CONFIGURAR, $this->filas_lead_bueno((int) $sin_config['lead']->id)[0]->estado);
    }

    /**
     * El resultado que viaja a Meta es el de la pre-calificación del diagnóstico marcado Bueno, aunque después se elimine (borrado lógico): el
     * `custom_data` lo lee con `withTrashed()`.
     *
     * @return void
     */
    public function test_resultado_sobrevive_a_eliminar_el_diagnostico(): void
    {
        Queue::fake();
        $enviado = $this->tibio_de_hace_dos_dias();

        $this->marcar_como((int) $enviado['cuestionario']->id, 'bueno')->assertStatus(200);
        $fila = $this->filas_lead_bueno((int) $enviado['lead']->id)[0];
        $enviado['cuestionario']->delete();

        app(MetaConversionesService::class)->enviar($fila->fresh());

        $enviados = $this->lead_bueno_enviados();
        $this->assertCount(1, $enviados);
        $this->assertSame(['content_name' => 'diagnostico', 'resultado' => 'tibio'], $enviados[0]['custom_data']);
    }
}
