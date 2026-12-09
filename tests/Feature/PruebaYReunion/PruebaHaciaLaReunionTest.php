<?php

namespace Tests\Feature\PruebaYReunion;

use App\Models\Admin;
use App\Models\AdminSetting;
use App\Services\PruebaDelClienteService;
use App\Services\PruebaWhatsappService;
use Tests\Feature\PruebaGratuita\BaseDeLaPrueba;

/**
 * Durante y al final de la prueba el camino es la reunión con Lucas, no la llamada de Juan (misión embudo-prueba-y-reunion-lucas, criterio
 * CA12 del PLAN; §2.3). Este archivo cubre el aviso interno del día 5 y de la prueba vencida; el alta de la prueba (que ya no crea la
 * tarea de Juan) está en `AltaDePruebaSinTareaDeJuanTest`, que necesita otra base de tests.
 *
 * Hoy el aviso del día 5 va a Juan («Es el momento de llamarlo para cerrar»). En el modo PyR va a quien hace la reunión (Lucas, el admin de
 * `lead_reunion_admin_id`) y le dice que es el momento de la reunión. Los identificadores `aviso_tomas` y `TOMAS_*` no cambian: son contrato
 * con el SPA.
 *
 * Nada sale de la máquina: el espía de `WhatsappSendService` guarda los textos y a quién iban.
 *
 * Hoy están EN ROJO los de PyR prendido; `test_apagado_aviso_a_juan` es de no-regresión y pasa ya.
 */
class PruebaHaciaLaReunionTest extends BaseDeLaPrueba
{
    /** Teléfono de Juan (perfil «Sólo Leads»). */
    private const TELEFONO_DE_JUAN = '+5493416660000';

    /** Teléfono de Lucas (admin de la reunión). */
    private const TELEFONO_DE_LUCAS = '+5493415550001';

    /**
     * Deja a Juan (Sólo Leads, con teléfono) y a Lucas (con teléfono, admin de la reunión) y la config de WhatsApp.
     *
     * @param bool $pyr true = modo «prueba y reunión» prendido.
     *
     * @return void
     */
    private function preparar_admins(bool $pyr): void
    {
        $this->crear_config_whatsapp();
        Admin::query()->update(['solo_leads' => false, 'es_vendedor' => false, 'is_closer' => false, 'es_setter' => false]);

        Admin::create(['name' => 'Juan', 'email' => 'juan-pyr@test.local', 'password' => bcrypt('secret'), 'solo_leads' => true, 'phone_number' => self::TELEFONO_DE_JUAN]);
        $lucas = Admin::create(['name' => 'Lucas', 'email' => 'lucas-pyr@test.local', 'password' => bcrypt('secret'), 'phone_number' => self::TELEFONO_DE_LUCAS]);

        AdminSetting::set('lead_reunion_admin_id', (string) $lucas->id);
        AdminSetting::set('lead_whatsapp_prueba_y_reunion_activa', $pyr ? '1' : '0');
    }

    /**
     * El aviso del día 5 de un negocio que está en su día 5.
     *
     * @return array<string, mixed> Resultado de `avisar_a_tomas_si_es_el_dia_5`.
     */
    private function avisar_el_dia_5(): array
    {
        $client = $this->cliente_en_prueba(2, 7);
        $lead   = $this->lead_en_prueba($client);

        return app(PruebaWhatsappService::class)->avisar_a_tomas_si_es_el_dia_5($client->fresh(), $lead, app(PruebaDelClienteService::class)->datos($client->fresh()));
    }

    /**
     * CA12. En PyR el aviso del día 5 va al teléfono de Lucas (el admin de la reunión) y no al de Juan; el texto habla de la reunión («es el
     * momento de la reunión con vos») y no de «llamarlo para cerrar». Con la prueba vencida pasa lo mismo: «ofrecele la reunión».
     *
     * @return void
     */
    public function test_aviso_dia_5_a_lucas(): void
    {
        $espia = $this->espiar_sender();
        $this->preparar_admins(true);

        $this->assertSame('avisado', $this->avisar_el_dia_5()['estado']);

        $this->assertCount(1, $espia->textos, 'Un solo aviso.');
        $this->assertSame(self::TELEFONO_DE_LUCAS, $espia->textos[0]['to'], 'El aviso va al admin de la reunión, no a Juan.');
        $this->assertStringContainsStringIgnoringCase('reunión', $espia->textos[0]['body'], 'El texto habla de la reunión.');
        $this->assertStringNotContainsString('llamarlo para cerrar', $espia->textos[0]['body'], 'Ya no dice «llamarlo para cerrar».');
        $this->assertStringNotContainsString('Juan', $espia->textos[0]['body'], 'Ni nombra a Juan.');

        /* La prueba vencida: otro negocio, mismo destinatario y texto de reunión. */
        $vencido = $this->cliente_en_prueba(-1, 7, '+5493411234599');
        $lead    = $this->lead_en_prueba($vencido, 'Roberto Díaz');
        $this->assertSame('avisado', app(PruebaWhatsappService::class)->avisar_a_tomas($vencido->fresh(), $lead, PruebaWhatsappService::TOMAS_VENCIDA)['estado']);

        $this->assertCount(2, $espia->textos);
        $this->assertSame(self::TELEFONO_DE_LUCAS, $espia->textos[1]['to'], 'El de la prueba vencida también va a Lucas.');
        $this->assertStringContainsStringIgnoringCase('reunión', $espia->textos[1]['body'], 'Y pide ofrecer la reunión.');
        $this->assertStringNotContainsString('llamarlo para cerrar', $espia->textos[1]['body']);
    }

    /**
     * CA12 (no-regresión). Con PyR apagado el aviso del día 5 sigue yendo a Juan con «llamarlo»: igual que hoy. Pasa ya.
     *
     * @return void
     */
    public function test_apagado_aviso_a_juan(): void
    {
        $espia = $this->espiar_sender();
        $this->preparar_admins(false);

        $this->assertSame('avisado', $this->avisar_el_dia_5()['estado']);

        $this->assertSame(self::TELEFONO_DE_JUAN, $espia->textos[0]['to'], 'Apagado: el aviso va a Juan.');
        $this->assertStringContainsString('llamarlo', $espia->textos[0]['body'], 'Apagado: el texto es el de hoy.');
    }
}
