<?php

namespace Tests\Feature\SeguimientoContextual;

use App\Models\ImplementationFollowup;
use Illuminate\Support\Str;

/**
 * Alcance 1 de la misión `seguimiento-implementacion-contextual` (CA3 y CA4): Martín es el ejecutor ÚNICO del
 * seguimiento de las implementaciones.
 *
 * CA3: nadie habla encima. Si después del claim alguien del equipo le escribió al cliente, el `send` se frena.
 * CA4: ninguna otra sesión manda un «seguimiento» por `POST claude/implementations/{id}/whatsapp` mientras el
 * seguimiento de ese cliente está en curso; las demás acciones y el simulacro no cambian.
 *
 * Hoy fallan: el `send` no mira lo que el equipo escribió después del claim (CA3) y `accion=seguimiento` se manda sin
 * freno (CA4, primer test). El segundo test de CA4 es de caracterización: nace verde y protege lo que no se toca.
 */
class MartinEjecutorUnicoTest extends BaseDelSeguimientoContextual
{
    /** Ruta del WhatsApp de la implementación, con el id a completar. */
    const RUTA_WHATSAPP = '/api/claude/implementations/%d/whatsapp';

    /**
     * CA3. Tras el claim, un mensaje real del equipo en soporte (o un saliente registrado en la implementación) frena el
     * `send` con 409 `otro_contacto_reciente`: no sale nada y no queda evento `enviado`.
     *
     * @return void
     */
    public function test_send_se_frena_si_otro_le_hablo_despues_del_claim(): void
    {
        /* Variante 1: el equipo le escribe por soporte. */
        [$client, $implementation] = $this->escenario(3);
        $followup = $this->seguimiento($client, $implementation);
        $token    = (string) $this->claim($followup)->assertOk()->json('lease_token');

        $this->mensaje_del_equipo_en_soporte($client, now()->addMinute(), null, 'Hola, soy Lucas, ya te llamo.');
        \Carbon\Carbon::setTestNow(now()->addMinutes(2));

        $this->mandar_el_seguimiento($followup, $token)->assertStatus(409)->assertJson(['error' => 'otro_contacto_reciente']);
        $this->assertCount(0, $this->espia->plantillas);
        $this->assertCount(0, $this->espia->textos);
        $this->assertCount(0, $this->eventos_del_seguimiento($followup, 'enviado'));

        /* Variante 2: el equipo registra un saliente por la implementación. */
        $this->clavar_el_instante(self::AHORA_DEL_CASO);
        [$otro, $otra_impl] = $this->escenario(3);
        $otro_seguimiento   = $this->seguimiento($otro, $otra_impl);
        $otro_token         = (string) $this->claim($otro_seguimiento)->assertOk()->json('lease_token');

        $this->mensaje_de_implementacion($otra_impl, 'outbound', now()->addMinute(), 'Te escribí por mi WhatsApp personal.');
        \Carbon\Carbon::setTestNow(now()->addMinutes(2));

        $this->mandar_el_seguimiento($otro_seguimiento, $otro_token)->assertStatus(409)->assertJson(['error' => 'otro_contacto_reciente']);
        $this->assertCount(0, $this->espia->plantillas);
        $this->assertCount(0, $this->espia->textos);
        $this->assertCount(0, $this->eventos_del_seguimiento($otro_seguimiento, 'enviado'));
    }

    /**
     * CA4. Con el seguimiento del cliente en curso, `accion=seguimiento` real por `claude/implementations/{id}/whatsapp`
     * es 422 `seguimiento_lo_manda_martin` y no sale nada; el simulacro (dry-run) no cambia.
     *
     * @return void
     */
    public function test_whatsapp_de_claude_no_manda_seguimientos(): void
    {
        [$client, $implementation] = $this->escenario(3);
        $this->seguimiento($client, $implementation);

        $pedido = [
            'texto' => 'Hola Ana, ¿cómo venís con los archivos?', 'accion' => 'seguimiento',
            'operation_id' => 'op-' . Str::random(12), 'dry_run' => false, 'confirm_client_name' => $client->name,
        ];

        $real = $this->postJson(sprintf(self::RUTA_WHATSAPP, $implementation->id), $pedido, $this->headers());
        $real->assertStatus(422);
        $this->assertCodigoDeError($real, 'seguimiento_lo_manda_martin');
        $this->assertCount(0, $this->espia->plantillas);
        $this->assertCount(0, $this->espia->textos);

        /* El simulacro sigue igual. */
        $this->postJson(sprintf(self::RUTA_WHATSAPP, $implementation->id), ['texto' => $pedido['texto'], 'accion' => 'seguimiento'], $this->headers())
            ->assertStatus(200)->assertJsonPath('dry_run', true);
    }

    /**
     * CA4 (caracterización: nace verde). Las otras acciones siguen saliendo con el seguimiento en curso; y un cliente sin
     * seguimiento, o con el seguimiento `terminado`, puede mandar `accion=seguimiento` como hoy.
     *
     * @return void
     */
    public function test_las_otras_acciones_siguen_igual(): void
    {
        $casos = [
            'progreso con seguimiento activo'           => ['progreso', ImplementationFollowup::STATUS_ACTIVO],
            'seguimiento con el seguimiento terminado'  => ['seguimiento', ImplementationFollowup::STATUS_TERMINADO],
            'seguimiento sin seguimiento'               => ['seguimiento', null],
        ];

        foreach ($casos as $nombre => $caso) {
            [$client, $implementation] = $this->escenario(3);
            if ($caso[1] !== null) {
                $this->seguimiento($client, $implementation, ['status' => $caso[1]]);
            }

            $respuesta = $this->postJson(sprintf(self::RUTA_WHATSAPP, $implementation->id), [
                'texto' => 'Hola Ana, te escribo por la implementación.', 'accion' => $caso[0],
                'operation_id' => 'op-' . Str::random(12), 'dry_run' => false, 'confirm_client_name' => $client->name,
            ], $this->headers());

            $respuesta->assertStatus(200);
            $this->assertTrue((bool) $respuesta->json('enviado'), 'No salió el caso: ' . $nombre);
        }

        $this->assertCount(3, $this->espia->plantillas);
    }
}
