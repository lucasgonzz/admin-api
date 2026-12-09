<?php

namespace Tests\Feature\Calificados;

use App\Models\AdminSetting;
use App\Models\LeadScheduledMessage;
use App\Services\LeadEmbudoSeguimientosService;
use App\Services\LeadFlujoEntradaService;
use App\Services\LeadOfertaDePruebaService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * Correcciones de la revisión de la ronda 2 (misión embudo-prueba-y-reunion-lucas; revisiones R2-A y R2-B, 3/12/2026).
 *
 * Cubren, con el modo PyR prendido: A1 (la pregunta por empleados no se borra), A2 (la oferta «¿te paso el link?» no se convierte en link),
 * A3 (los pasos `link_*` no se programan ni se mandan), A4/B1 (la promesa de contacto sólo la lleva el aviso del sistema), B2 (`pidio_demo`
 * solo, sobre un lead ya calificado) y que la tarjeta que ya existía pasa a Lucas al calificar.
 *
 * Hoy están EN ROJO.
 */
class CorreccionesDeLaRevisionTest extends TestCase
{
    use DatabaseTransactions;
    use BaseDeCalificados;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->preparar_calificados(true);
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
     * A1. Con el modo prendido la pregunta por los empleados (criterio a) NO se borra; las otras preguntas de calificación que ya se sacaban
     * (el nombre) siguen saliendo.
     *
     * @return void
     */
    public function test_la_pregunta_por_empleados_se_conserva(): void
    {
        $lead = $this->lead_con_la_bienvenida('contactado');

        $paquete = LeadFlujoEntradaService::completar_paquete($lead, $this->paquete_ia('Entiendo. ¿Cuántas personas trabajan con vos?', 'contactado'), false);
        $this->assertStringContainsString('Cuántas personas trabajan con vos', (string) $paquete['mensaje_sugerido'], 'La pregunta por empleados queda.');

        $paquete = LeadFlujoEntradaService::completar_paquete($lead->fresh(), $this->paquete_ia('Dale. ¿Cómo te llamás?', 'contactado'), false);
        $this->assertStringNotContainsString('Cómo te llamás', (string) $paquete['mensaje_sugerido'], 'La pregunta por el nombre se sigue sacando.');
    }

    /**
     * A2. La oferta «¿te paso el link?» se saca del mensaje (el resto queda) y NO se convierte en link ni en `link_enviado`, con estado
     * sugerido `contactado` o `calificado`.
     *
     * @return void
     */
    public function test_la_oferta_del_link_se_saca_y_no_se_convierte_en_link(): void
    {
        foreach (['contactado', 'calificado'] as $sugerido) {
            $lead = $this->lead_con_la_bienvenida('contactado');

            $paquete = LeadFlujoEntradaService::completar_paquete($lead, $this->paquete_ia('Te cuento cómo funciona el stock. ¿Querés que te paso el link de la prueba?', $sugerido), false);

            $mensaje = (string) $paquete['mensaje_sugerido'];
            $this->assertStringContainsString('Te cuento cómo funciona el stock', $mensaje, "«{$sugerido}»: el resto del mensaje queda.");
            $this->assertStringNotContainsString(LeadOfertaDePruebaService::link(), $mensaje, "«{$sugerido}»: no se agrega el link.");
            $this->assertStringNotContainsStringIgnoringCase('link', $mensaje, "«{$sugerido}»: ni se ofrece.");
            $this->assertNotSame('link_enviado', $paquete['estado_sugerido'], "«{$sugerido}»: no pasa a link_enviado.");
        }
    }

    /**
     * A3. Con el modo prendido los pasos `link_*` no se programan: un lead en `link_enviado` que escribe de nuevo (también uno ya calificado)
     * no los recupera, y los que había pendientes se cancelan.
     *
     * @return void
     */
    public function test_los_pasos_del_link_no_se_programan(): void
    {
        $this->assertSame([], LeadEmbudoSeguimientosService::pasos_del_estado('link_enviado'), 'En el modo no hay pasos del link.');

        /* Pendientes de antes del modo: se programan con el modo apagado. */
        AdminSetting::set(self::$KEY_PYR, '0');
        AdminSetting::flush_memo();
        $lead = $this->lead_con_la_bienvenida('link_enviado');
        LeadEmbudoSeguimientosService::programar_para_estado($lead->fresh());
        $this->assertNotEmpty($this->claves_pendientes($lead), 'Precondición: había pasos del link pendientes.');
        AdminSetting::set(self::$KEY_PYR, '1');
        AdminSetting::flush_memo();

        /* Califica y escribe de nuevo. */
        LeadFlujoEntradaService::completar_paquete($lead->fresh(), $this->paquete_de_calificado(), false);
        $this->avanzar(120);
        $this->mensaje_del_lead($lead, 'Gracias, quedo atento');
        LeadEmbudoSeguimientosService::al_llegar_un_mensaje($lead->fresh());

        $this->assertSame([], $this->claves_pendientes($lead), 'No queda ningún paso del link pendiente.');
        $this->assertSame(0, LeadScheduledMessage::query()->where('lead_id', $lead->id)->where('status', LeadScheduledMessage::STATUS_PENDIENTE)->count());
    }

    /**
     * A4 / B1. En CUALQUIER paquete (sin objeto `calificado` y con estado sugerido `contactado`) la promesa de contacto se saca si el lead no
     * queda calificado ni lo estaba. Si ya estaba calificado (`calificado_at`), no se toca.
     *
     * @return void
     */
    public function test_la_promesa_de_contacto_se_saca_si_no_esta_calificado(): void
    {
        $promesas = ['Te contactamos para pasarte el acceso.', 'Lucas te contacta pronto.', 'Lucas te escribe en el día.', 'Te vamos a contactar lo antes posible.'];

        foreach ($promesas as $promesa) {
            $lead = $this->lead_con_la_bienvenida('contactado');

            $paquete = LeadFlujoEntradaService::completar_paquete($lead, $this->paquete_ia("Dale, entiendo.\n---\n" . $promesa, 'contactado'), false);

            $mensaje = (string) $paquete['mensaje_sugerido'];
            $this->assertStringNotContainsStringIgnoringCase('contact', $mensaje, "«{$promesa}»: se saca.");
            $this->assertStringNotContainsString('Lucas te', $mensaje, "«{$promesa}»: se saca.");
            $this->assertStringContainsString('Dale, entiendo', $mensaje, 'Y el resto queda.');
        }

        $calificado                = $this->lead_con_la_bienvenida('contactado');
        $calificado->ficha_vendedor = ['calificado_at' => '2026-12-01T10:00:00-03:00', 'dolor' => 'stock', 'plazo_semanas' => 2, 'empleados' => 2];
        $calificado->save();
        $paquete = LeadFlujoEntradaService::completar_paquete($calificado->fresh(), $this->paquete_ia('Quedate tranquilo. Lucas te contacta pronto.', 'contactado'), false);
        $this->assertStringContainsString('Lucas te contacta', (string) $paquete['mensaje_sugerido'], 'Al ya calificado no se le saca.');
    }

    /**
     * B2. Sobre un lead ya calificado, `{"pidio_demo": true}` solo (sin repetir problema ni plazo) marca la demo, suma «Pidió demo.» a la misma
     * tarjeta y da el aviso de la demo UNA vez (no «no cumple»).
     *
     * @return void
     */
    public function test_pidio_demo_solo_sobre_un_lead_ya_calificado(): void
    {
        $lead = $this->lead_con_la_bienvenida('contactado');
        LeadFlujoEntradaService::completar_paquete($lead, $this->paquete_de_calificado(), false);
        $tarjeta = $this->tarjetas_abiertas($lead)[0];
        $this->avanzar(300);

        $minimo  = $this->paquete_ia('Dale, anotado.', 'calificado', 'conversacional', [], ['calificado' => ['pidio_demo' => true]]);
        $paquete = LeadFlujoEntradaService::completar_paquete($lead->fresh(), $minimo, false);

        $this->assertStringNotContainsString('no cumple', (string) $paquete['razonamiento'], 'No se vuelve a validar desde cero.');
        $this->assertSame(1, $this->veces(self::$AVISO_DEMO, (string) $paquete['mensaje_sugerido']), 'El aviso de la demo sale una vez.');
        $this->assertTrue((bool) ($this->ficha_de($lead)['pidio_demo'] ?? false), 'La ficha marca la demo.');
        $this->assertSame(2, (int) ($this->ficha_de($lead)['plazo_semanas'] ?? -1), 'Y conserva el plazo.');
        $tarjetas = $this->tarjetas_abiertas($lead);
        $this->assertCount(1, $tarjetas);
        $this->assertSame((int) $tarjeta->id, (int) $tarjetas[0]->id);
        $this->assertStringContainsString('Pidió demo.', $this->notas_de($tarjetas[0]));

        $this->avanzar(300);
        $otra = LeadFlujoEntradaService::completar_paquete($lead->fresh(), $minimo, false);
        $this->assertStringNotContainsString('lo antes posible', (string) $otra['mensaje_sugerido'], 'Repetido no vuelve a avisar.');
    }

    /**
     * Responsable. Si el lead ya tenía una tarjeta abierta (de Juan, en otra columna), al calificar el responsable pasa a Lucas y la columna no
     * se mueve.
     *
     * @return void
     */
    public function test_la_tarjeta_existente_pasa_a_lucas_sin_cambiar_de_columna(): void
    {
        $lead = $this->lead_con_la_bienvenida('contactado');
        $this->dar_de_alta_en($lead, 'esperando_llamada');
        $this->tarjeta_del_lead($lead)->update(['owner_admin_id' => $this->juan_cal->id]);

        LeadFlujoEntradaService::completar_paquete($lead->fresh(), $this->paquete_de_calificado(), false);

        $tarjetas = $this->tarjetas_abiertas($lead);
        $this->assertCount(1, $tarjetas);
        $this->assertSame((int) $this->lucas_cal->id, (int) $tarjetas[0]->owner_admin_id, 'Ahora es de Lucas.');
        $this->assertSame('esperando_llamada', $this->clave_de_la_columna($tarjetas[0]), 'La columna no se mueve.');
    }
}
