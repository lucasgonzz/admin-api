<?php

namespace Tests\Feature\PruebaYReunion;

use App\Models\AdminSetting;
use App\Models\AdminTask;
use App\Models\FollowupTemplate;
use App\Services\LeadEmbudoSeguimientosService;
use App\Services\LeadFlujoEntradaService;
use App\Services\PruebaPlantillasService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * Las guardas del modo «prueba y reunión»: ni demo, ni «acepto probar», ni Juan (misión embudo-prueba-y-reunion-lucas, criterios CA7 y
 * CA8 del PLAN; §2.2).
 *
 * Hoy, con la charla prendida (default de producción, clave '1'), un «dale, quiero verlo» pasa a `acepto_probar` y crea la tarea de
 * Juan, y un pedido de demo se convierte en `acepto_probar`. En el modo PyR todo eso se corta: el lead sigue en su estado, no hay tarea
 * de Juan, la demo se descarta y los seguimientos no nombran a Juan ni usan la plantilla del día 3 («decime y te llama Juan»).
 *
 * Los turnos son reales (`generate_suggestion` con la IA simulada y las guardas de `completar_paquete`).
 *
 * Hoy están EN ROJO todos: la charla (clave '1') sigue mandando.
 */
class GuardasSinJuanTest extends TestCase
{
    use DatabaseTransactions;
    use BaseDePruebaYReunion;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->preparar_pyr(true);
        $this->sellar_el_flujo_un_dia_atras();
        $this->sembrar_protocolo_de_leads();
        $this->espiar_whatsapp();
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
     * CA7. Un paquete con `estado_sugerido: acepto_probar` de un lead `contactado` (dos mensajes suyos, el sí citado) deja al lead en
     * `contactado`, no crea la tarea `embudo_acepto_probar`, no agrega el aviso de Juan al mensaje y deja la nota en el razonamiento.
     *
     * @return void
     */
    public function test_acepto_probar_no_aplica_ni_crea_tarea(): void
    {
        $lead = $this->lead_con_la_bienvenida('contactado');

        $mensaje = $this->turno($lead, $this->paquete_ia('¡Genial! Te paso el link de la prueba y la armás vos.', 'acepto_probar'));

        $this->assertSame('contactado', (string) $lead->fresh()->status, 'En PyR el sí no existe: el lead sigue en contactado.');
        $this->assertSame(0, AdminTask::query()->where('lead_id', $lead->id)->where('created_via', 'embudo_acepto_probar')->count(), 'Y no hay tarea de Juan.');
        $this->assertStringNotContainsString('Juan', (string) $mensaje->content, 'El mensaje no agrega el aviso «te va a llamar Juan».');
        $this->assertStringContainsString('acepto_probar', (string) $mensaje->fresh()->ai_reasoning, 'El razonamiento deja la nota de por qué no se aplicó.');
    }

    /**
     * CA7. Los pedidos de demo se descartan: `solicita_disponibilidad: true` y `agendar_demo` (con sus estados) dejan al lead en su estado,
     * no asignan demo, no se pide la segunda llamada a la IA (un solo pedido a Anthropic) y el mensaje no promete a Juan.
     *
     * @return void
     */
    public function test_demo_descartada(): void
    {
        $casos = [
            'solicita_disponibilidad' => $this->paquete_ia('¡Dale! Te muestro la plataforma.', 'solicita_disponibilidad', 'conversacional', [], ['solicita_disponibilidad' => true]),
            'demo_agendada'           => $this->paquete_ia('Listo, te agendé la demo.', 'demo_agendada', 'conversacional', [], ['agendar_demo' => ['dia' => 'jueves', 'hora' => '15:00']]),
        ];

        foreach ($casos as $nombre => $paquete) {
            $lead = $this->lead_con_la_bienvenida('contactado');

            $mensaje = $this->turno($lead, $paquete);

            $this->assertSame('contactado', (string) $lead->fresh()->status, "«{$nombre}»: el estado actual se conserva (no hay demo en PyR).");
            $this->assertNull($lead->fresh()->demo_id, "«{$nombre}»: no se agenda ninguna demo.");
            $this->assertSame(1, count($this->pedidos_a_la_ia), "«{$nombre}»: no hay segunda llamada a la IA para pedir horarios.");
            $this->assertStringNotContainsString('Juan', (string) $mensaje->content, "«{$nombre}»: el mensaje no nombra a Juan.");
            $this->assertSame(0, AdminTask::query()->where('lead_id', $lead->id)->whereIn('created_via', ['embudo_acepto_probar', 'embudo_pedido_agenda'])->count(), "«{$nombre}»: sin tareas de Juan.");
        }
    }

    /**
     * CA7. `charla_activa()` da false con el modo PyR prendido aunque la clave de la charla diga '1' (así todas las guardas y bloques de
     * la charla se apagan solos), y vuelve a ser true con PyR apagado; el lead no está «en la charla».
     *
     * @return void
     */
    public function test_charla_apagada_por_el_modo(): void
    {
        AdminSetting::set(self::$KEY_CHARLA_PYR, '1');
        $lead = $this->lead_con_la_bienvenida('contactado');

        $this->assertFalse(LeadFlujoEntradaService::charla_activa(), 'Con PyR prendido la charla no está activa aunque su clave diga 1.');
        $this->assertFalse(LeadFlujoEntradaService::en_charla($lead), 'Y el lead no está en la charla.');

        AdminSetting::set(self::$KEY_PYR, '0');

        $this->assertTrue(LeadFlujoEntradaService::charla_activa(), 'Con PyR apagado la charla vuelve a regir (control: queda como hoy).');
    }

    /**
     * CA8. Los seguimientos del modo: `contactado` programa sólo `conversando_22h` (aunque haya plantilla configurada para el día 3,
     * que dice «decime y te llama Juan»), y ningún texto de paso PyR, con o sin ficha de dolor, nombra a Juan.
     *
     * @return void
     */
    public function test_seguimientos_pyr_sin_dia_3_ni_juan(): void
    {
        AdminSetting::set('lead_embudo_plantilla_conversando_dia_3', 'cc_embudo_conversando_dia_3');
        FollowupTemplate::create([
            'template_name' => 'cc_embudo_conversando_dia_3', 'estado' => PruebaPlantillasService::ESTADO, 'dia_numero' => 1,
            'body_template' => 'Hola {{1}}, ¿pudiste ver el sistema?', 'language_code' => 'es_AR', 'activa' => true,
            'meta_status' => 'APPROVED', 'meta_category' => 'UTILITY', 'uso' => 'Seguimiento del embudo (test).',
            'solo_si_ingreso_confirmado' => false, 'no_marca_error_de_entrega' => false,
        ]);

        list($lead, $telefono) = $this->llegar_y_recibir_la_bienvenida();
        $this->avanzar(300);
        $this->postear_kapso($telefono, 'Almacén y abastecedora')->assertStatus(200);

        $this->assertSame('contactado', (string) $lead->fresh()->status, 'Precondición: contestar la presentación lo pasa a contactado.');
        $this->assertSame(['conversando_22h'], $this->claves_pendientes($lead), 'Sólo conversando_22h: en PyR no se programa el día 3 (la plantilla nombra a Juan).');

        /* Ningún texto de paso del modo nombra a Juan: ni sin ficha ni con el dolor ya contado. */
        $lead = $lead->fresh();
        $this->assertSame($this->textos_pyr()[5], LeadEmbudoSeguimientosService::texto_del_paso('nuevo_30m', $lead), 'El paso nuevo_30m existe en el modo y tiene el texto de la página (no vacío).');
        foreach (['nuevo_30m', 'nuevo_22h', 'conversando_22h'] as $paso) {
            $this->assertStringNotContainsString('Juan', LeadEmbudoSeguimientosService::texto_del_paso($paso, $lead), "El texto de {$paso} no nombra a Juan.");
        }

        $lead->ficha_vendedor = ['dolor' => 'No controlo el stock'];
        $lead->save();
        $con_dolor = LeadEmbudoSeguimientosService::texto_del_paso('conversando_22h', $lead->fresh());
        $this->assertStringNotContainsString('Juan', $con_dolor, 'Con la ficha de dolor tampoco se nombra a Juan.');
        $this->assertStringContainsString('lo que me contaste', $con_dolor, 'Quien ya contó su dolor recibe «¿Seguimos con lo que me contaste?…».');
        $this->assertStringNotContainsString('link', $con_dolor, 'Ronda 2: ya no se le ofrece el link (Lucas lo contacta si cumple los tres criterios).');
    }
}
