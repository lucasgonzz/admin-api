<?php

namespace Tests\Feature\SimulacionEmbudo;

use App\Models\Lead;
use App\Models\LeadMessage;
use Illuminate\Support\Carbon;

/**
 * Misión simulacion-embudo-perfiles, ronda 2 de revisión, punto 7: marcas viejas de escalada.
 *
 * `requiere_intervencion_humana` quedó en 1 en leads de hace meses (nadie la limpiaba). El «escalado» nuevo (primero y en rojo en la
 * bandeja, con motivo `escalado`, y el bloque «TEMA DERIVADO A UNA PERSONA» del prompt) aplica SÓLO si la marca está prendida Y
 * `intervencion_motivo` no es null (toda escalada nueva lo setea). Una marca vieja sin motivo sigue como hasta hoy: sin subir arriba
 * ni bloque nuevo.
 */
class EscaladoSoloConMotivoTest extends BaseDeLaSimulacionEmbudo
{
    /**
     * Lead mínimo con un mensaje entrante en el momento dado.
     *
     * @param string               $nombre
     * @param Carbon               $ultimo_mensaje
     * @param array<string, mixed> $campos
     * @param string               $sender `lead` (queda sin responder) o `sistema` (el último mensaje es nuestro: no suma atención por sí solo).
     *
     * @return Lead
     */
    private function lead_con_mensaje(string $nombre, Carbon $ultimo_mensaje, array $campos = [], string $sender = 'lead'): Lead
    {
        $lead = new Lead();
        $lead->forceFill(array_merge(['contact_name' => $nombre, 'phone' => '54911' . random_int(1000000, 9999999), 'status' => 'contactado'], $campos));
        $lead->save();
        LeadMessage::create([
            'lead_id' => $lead->id, 'sender' => $sender, 'content' => 'Hola, quiero ver el sistema', 'status' => 'enviado', 'kind' => 'text',
            'is_status_event' => false, 'is_error' => false, 'sent_at' => $ultimo_mensaje,
        ]);
        Lead::query()->whereKey($lead->id)->update(['last_message_at' => $ultimo_mensaje]);

        return $lead->fresh();
    }

    /**
     * Las filas de la bandeja, en el orden del servidor, indexadas por id (el orden se conserva en las claves).
     *
     * @param string $query Query string (p. ej. `?solo_atencion=1`).
     *
     * @return array<int, array<string, mixed>>
     */
    private function filas(string $query = ''): array
    {
        $admin = $this->crear_admin_del_tablero('Lucas');
        $filas = $this->actingAs($admin, 'sanctum')->getJson('/api/admin/lead/chats' . $query)->assertStatus(200)->json('data');
        $por_id = [];
        foreach ($filas as $fila) {
            $por_id[(int) $fila['id']] = $fila;
        }

        return $por_id;
    }

    /**
     * Bandeja: el lead con marca vieja (sin motivo) NO sube arriba, no sale rojo por «escalado» y `escalado` es false; el que tiene
     * motivo va primero, en rojo con motivo `escalado`.
     *
     * @return void
     */
    public function test_la_marca_vieja_sin_motivo_no_sube_ni_pinta_de_escalado(): void
    {
        $viejo   = $this->lead_con_mensaje('Marca vieja', Carbon::now()->subDays(40), ['requiere_intervencion_humana' => true]);
        $reciente = $this->lead_con_mensaje('Reciente', Carbon::now()->subMinutes(5));
        $nuevo   = $this->lead_con_mensaje('Escalado nuevo', Carbon::now()->subDays(2), ['requiere_intervencion_humana' => true, 'intervencion_motivo' => 'Pidió hablar con una persona']);

        $filas = $this->filas();
        $ids   = array_keys($filas);

        $this->assertSame((int) $nuevo->id, $ids[0], 'El escalado con motivo va primero.');
        $this->assertSame('escalado', $filas[(int) $nuevo->id]['atencion_motivo']);
        $this->assertTrue($filas[(int) $nuevo->id]['escalado']);

        $this->assertLessThan(array_search((int) $viejo->id, $ids, true), array_search((int) $reciente->id, $ids, true), 'La marca vieja queda donde le toca por su último mensaje, detrás del reciente.');
        $this->assertNotSame('escalado', $filas[(int) $viejo->id]['atencion_motivo'], 'La marca vieja no pinta de «escalado».');
        $this->assertFalse($filas[(int) $viejo->id]['escalado'], 'Sin motivo no es un escalado nuevo.');
        $this->assertNull($filas[(int) $viejo->id]['intervencion_motivo']);
    }

    /**
     * El filtro «sólo atención» tampoco trae a la marca vieja por «escalado» (sí al escalado con motivo).
     *
     * @return void
     */
    public function test_el_filtro_de_atencion_no_trae_la_marca_vieja(): void
    {
        /* Con el último mensaje nuestro, así el único motivo posible de atención es la marca. */
        $viejo = $this->lead_con_mensaje('Marca vieja', Carbon::now()->subDays(40), ['requiere_intervencion_humana' => true], 'sistema');
        $nuevo = $this->lead_con_mensaje('Escalado nuevo', Carbon::now()->subDays(2), ['requiere_intervencion_humana' => true, 'intervencion_motivo' => 'Pidió hablar con una persona'], 'sistema');

        $filas = $this->filas('?solo_atencion=1');

        $this->assertArrayHasKey((int) $nuevo->id, $filas);
        $this->assertArrayNotHasKey((int) $viejo->id, $filas, 'La marca vieja no cuenta como atención.');
    }

    /**
     * Prompt: el bloque «TEMA DERIVADO A UNA PERSONA» sólo lo lleva el lead con motivo.
     *
     * @return void
     */
    public function test_el_bloque_del_prompt_sale_solo_con_motivo(): void
    {
        $this->prender_la_charla();

        $viejo = $this->lead_en_charla('contactado', 3);
        Lead::query()->whereKey($viejo->id)->update(['requiere_intervencion_humana' => true, 'intervencion_motivo' => null]);
        $this->avanzar(60);
        $this->mensaje_del_lead($viejo, 'Hola, ¿siguen ahí?');
        $this->turno($viejo, $this->paquete_ia('Acá estoy, contame.', 'contactado'));
        $this->assertCount(1, $this->pedidos_a_la_ia);
        $this->assertStringNotContainsString('TEMA DERIVADO A UNA PERSONA', $this->pedidos_a_la_ia[0], 'Una marca vieja sin motivo no lleva el bloque.');

        $nuevo = $this->lead_en_charla('contactado', 3);
        Lead::query()->whereKey($nuevo->id)->update(['requiere_intervencion_humana' => true, 'intervencion_motivo' => 'anuncios de Facebook']);
        $this->avanzar(60);
        $this->mensaje_del_lead($nuevo, 'Hola, ¿siguen ahí?');
        $this->turno($nuevo, $this->paquete_ia('Acá estoy, contame.', 'contactado'));
        $this->assertStringContainsString('TEMA DERIVADO A UNA PERSONA: anuncios de Facebook', $this->pedidos_a_la_ia[0]);
    }

    /**
     * Marcar a mano desde el panel (el toggle) también deja un motivo: es una escalada nueva y tiene que verse como tal.
     *
     * @return void
     */
    public function test_marcar_a_mano_deja_un_motivo(): void
    {
        $lead  = $this->lead_con_mensaje('A mano', Carbon::now()->subHour());
        $admin = $this->crear_admin_del_tablero('Lucas');

        $this->actingAs($admin, 'sanctum')->postJson('/api/admin/lead/' . $lead->id . '/toggle-requiere-intervencion-humana')->assertStatus(200);

        $lead = $lead->fresh();
        $this->assertTrue((bool) $lead->requiere_intervencion_humana);
        $this->assertNotNull($lead->intervencion_motivo, 'La marca puesta a mano lleva motivo.');
        $this->assertTrue($this->filas()[(int) $lead->id]['escalado']);
    }
}
