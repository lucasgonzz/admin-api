<?php

namespace Tests\Feature\SeguimientoContextual;

use App\Models\ClientSupportMemoryEntry;

/**
 * Alcance 4 de la misión `seguimiento-implementacion-contextual` (CA14): la salud se consulta antes de vender pero NO se
 * guarda. La ficha del cliente rechaza (422 `dato_de_salud`) lo que escribe Martín desde el seguimiento si menciona una
 * internación, una operación, un tratamiento médico; lo que escribe Lucas no se frena; y las frases de negocio parecidas
 * («operación de caja», «tratamiento del IVA», «diagnóstico del sistema», «retoma actividades el 10/12») pasan.
 *
 * Hoy fallan: la ficha sólo rechaza claves, CBU y tarjetas, así que guarda el dato de salud.
 */
class SaludNoSeGuardaTest extends BaseDelSeguimientoContextual
{
    /**
     * Un seguimiento reclamado: [client, followup, token].
     *
     * @return array
     */
    private function reclamado(): array
    {
        [$client, $implementation] = $this->escenario(3);
        $followup = $this->seguimiento($client, $implementation);
        $token    = (string) $this->claim($followup)->assertOk()->json('lease_token');

        return [$client, $followup, $token];
    }

    /**
     * Una operación de ficha de Martín desde el seguimiento.
     *
     * @param \App\Models\ImplementationFollowup $followup El seguimiento.
     * @param string                             $token    La reserva.
     * @param string                             $texto    El texto a guardar.
     *
     * @return \Illuminate\Testing\TestResponse
     */
    private function guardar_como_martin($followup, string $token, string $texto)
    {
        return $this->postJson('/api/claude/support-codex/implementation-followups/' . $followup->id . '/client-memory', [
            'lease_token' => $token,
            'operaciones' => [['accion' => 'agregar', 'categoria' => 'otro', 'texto' => $texto]],
        ], $this->headers());
    }

    /**
     * CA14 (a). «lo operaron de la vesícula» desde el seguimiento: 422 `dato_de_salud` y ninguna entrada nueva.
     *
     * @return void
     */
    public function test_martin_no_guarda_salud(): void
    {
        [$client, $followup, $token] = $this->reclamado();

        $this->guardar_como_martin($followup, $token, 'El dueño no pudo seguir porque lo operaron de la vesícula.')
            ->assertStatus(422)->assertJsonPath('error', 'dato_de_salud');

        $this->assertSame(0, ClientSupportMemoryEntry::where('client_id', $client->id)->count());
    }

    /**
     * CA14 (b). Frases de negocio que se parecen a la salud pasan sin frenarse.
     *
     * @return void
     */
    public function test_falsos_positivos_pasan(): void
    {
        [$client, $followup, $token] = $this->reclamado();

        $frases = [
            'Retoma actividades el 10/12.',
            'Hace una operación de caja distinta los sábados.',
            'Tiene dudas con el tratamiento del IVA en las compras.',
            'Pidió un diagnóstico del sistema porque anda lento.',
        ];

        foreach ($frases as $frase) {
            $this->guardar_como_martin($followup, $token, $frase)->assertStatus(200);
        }

        $this->assertSame(count($frases), ClientSupportMemoryEntry::where('client_id', $client->id)->count());
    }

    /**
     * CA14 (c). Lucas (por `POST claude/client-memory`) puede guardar el mismo texto: no se lo frena (comportamiento de
     * hoy, decisión D6 del plan).
     *
     * @return void
     */
    public function test_lucas_no_se_frena(): void
    {
        [$client] = $this->reclamado();

        $this->postJson('/api/claude/client-memory', [
            'client_id'   => $client->id,
            'operaciones' => [['accion' => 'agregar', 'categoria' => 'otro', 'texto' => 'Lo operaron de la vesícula; vuelve el 10/12.']],
        ], $this->headers())->assertStatus(200);

        $this->assertSame(1, ClientSupportMemoryEntry::where('client_id', $client->id)->count());
    }
}
