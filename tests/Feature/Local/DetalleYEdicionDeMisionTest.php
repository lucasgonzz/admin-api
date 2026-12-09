<?php

namespace Tests\Feature\Local;

use App\Helpers\AppTime;
use App\Models\Admin;
use App\Models\Client;
use App\Models\SupportCodexCase;
use App\Models\SupportCodexMission;
use App\Models\SupportMessage;
use App\Models\SupportTicket;
use App\Services\Local\EscenaService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Detalle y edición del prompt de una misión pendiente desde «El local» (misión local-detalle-mision).
 *
 * Contrato: `GET api/admin/local/misiones/{mission_id}/detalle` y `PUT api/admin/local/misiones/{mission_id}/prompt`
 * (el id es el de `support_codex_missions`, no el del ticket). Criterios CA1 a CA7 del plan.
 *
 * Igual que `EscenaDelLocalTest`: DatabaseTransactions, se siembra por id y no se afirman totales globales.
 */
class DetalleYEdicionDeMisionTest extends TestCase
{
    use DatabaseTransactions;

    /** Texto del prompt original de las misiones sembradas. */
    const PROMPT = 'Diagnóstico completo: corregir el recargo consolidado.';

    /**
     * Crea un admin autenticable.
     *
     * @return Admin
     */
    private function crear_admin(): Admin
    {
        return Admin::create([
            'name'     => 'Lucas',
            'email'    => 'detalle-mision-' . uniqid() . '@test.local',
            'password' => bcrypt('secret'),
        ]);
    }

    /**
     * Crea un cliente mínimo.
     *
     * @return Client
     */
    private function crear_cliente(): Client
    {
        $client               = new Client();
        $client->name         = 'Ferretería Detalle';
        $client->company_name = 'Ferretería Detalle SA';
        $client->slug         = 'detalle-' . Str::lower(Str::random(8));
        $client->phone        = '+5493417771' . random_int(100, 999);
        $client->is_active    = true;
        $client->save();

        return $client;
    }

    /**
     * Crea un ticket abierto con asunto.
     *
     * @param Client $client
     *
     * @return SupportTicket
     */
    private function crear_ticket(Client $client): SupportTicket
    {
        return SupportTicket::create([
            'client_id'      => $client->id,
            'client_user_id' => 0,
            'name'           => 'Recargos consolidados',
            'status'         => 'open',
            'source'         => 'whatsapp',
            'whatsapp_phone' => $client->phone,
            'opened_at'      => AppTime::now()->subHour(),
        ]);
    }

    /**
     * Crea un mensaje de un emisor dado en el ticket.
     *
     * @param SupportTicket $ticket
     * @param string        $emisor user|admin|...
     * @param string        $texto
     * @param int           $minutos Hace cuántos minutos se creó.
     *
     * @return SupportMessage
     */
    private function crear_mensaje(SupportTicket $ticket, string $emisor, string $texto, int $minutos): SupportMessage
    {
        $mensaje = SupportMessage::create([
            'support_ticket_id'      => $ticket->id,
            'sender_type'            => $emisor,
            'kind'                   => 'text',
            'body'                   => $texto,
            'is_ai_suggestion_draft' => false,
            'delivered_at'           => AppTime::now(),
        ]);

        $cuando = AppTime::now()->subMinutes($minutos)->format('Y-m-d H:i:s');
        DB::table('support_messages')->where('id', $mensaje->id)->update(['created_at' => $cuando, 'updated_at' => $cuando]);

        return $mensaje;
    }

    /**
     * Siembra ticket + caso + misión pendiente y devuelve la fila de la misión.
     *
     * @param string|null $prompt Prompt de la misión (por defecto PROMPT).
     *
     * @return SupportCodexMission
     */
    private function sembrar_mision_pendiente(?string $prompt = null): SupportCodexMission
    {
        $ticket = $this->crear_ticket($this->crear_cliente());
        SupportCodexCase::create([
            'support_ticket_id' => $ticket->id,
            'state'             => 'mission_pending',
            'mission'           => $prompt !== null ? $prompt : self::PROMPT,
            'thread_id'         => 'hilo-soporte',
        ]);

        return SupportCodexMission::where('support_ticket_id', $ticket->id)->latest('id')->firstOrFail();
    }

    /**
     * URL del detalle.
     *
     * @param int $mission_id
     *
     * @return string
     */
    private function url_detalle(int $mission_id): string
    {
        return '/api/admin/local/misiones/' . $mission_id . '/detalle';
    }

    /**
     * URL de la edición del prompt.
     *
     * @param int $mission_id
     *
     * @return string
     */
    private function url_prompt(int $mission_id): string
    {
        return '/api/admin/local/misiones/' . $mission_id . '/prompt';
    }

    /**
     * Lee el item de la bandeja de la escena para una misión.
     *
     * @param Admin $admin
     * @param int   $mission_id
     *
     * @return array<string, mixed>|null
     */
    private function item_de_bandeja(Admin $admin, int $mission_id): ?array
    {
        Cache::forget(EscenaService::CACHE_KEY);
        $escena = $this->actingAs($admin, 'sanctum')->getJson('/api/admin/local/escena')->assertOk()->json();

        foreach ($escena['bandeja'] as $item) {
            if ((int) $item['mission_id'] === $mission_id) {
                return $item;
            }
        }

        return null;
    }

    /**
     * CA1: el detalle devuelve el prompt completo, su sha, el pedido del cliente (sólo mensajes del cliente,
     * en orden cronológico), el cliente, el asunto y editable=true.
     *
     * @return void
     */
    public function test_ca1_el_detalle_devuelve_prompt_sha_y_pedido_del_cliente(): void
    {
        $admin   = $this->crear_admin();
        $mision  = $this->sembrar_mision_pendiente();
        $ticket  = SupportTicket::findOrFail($mision->support_ticket_id);

        $segundo = $this->crear_mensaje($ticket, 'user', 'Sigo sin poder facturar', 5);
        $primero = $this->crear_mensaje($ticket, 'user', 'No me deja facturar', 30);
        $this->crear_mensaje($ticket, 'admin', 'Respuesta interna del equipo', 10);

        $respuesta = $this->actingAs($admin, 'sanctum')->getJson($this->url_detalle($mision->id))->assertOk();

        $respuesta->assertJsonPath('mission_id', (int) $mision->id)
            ->assertJsonPath('ticket_id', (int) $ticket->id)
            ->assertJsonPath('mission_type', $mision->mission_type)
            ->assertJsonPath('estado_inicio', 'pendiente')
            ->assertJsonPath('editable', true)
            ->assertJsonPath('motivo_no_editable', null)
            ->assertJsonPath('mission', self::PROMPT)
            ->assertJsonPath('mission_sha256', hash('sha256', self::PROMPT))
            ->assertJsonPath('cliente.nombre', 'Ferretería Detalle SA')
            ->assertJsonPath('asunto', 'Recargos consolidados');

        $pedido = $respuesta->json('pedido_cliente');
        $this->assertCount(2, $pedido, 'Sólo entran los mensajes del cliente.');
        $this->assertSame((int) $primero->id, $pedido[0]['id']);
        $this->assertSame('No me deja facturar', $pedido[0]['texto']);
        $this->assertSame((int) $segundo->id, $pedido[1]['id']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}[+-]\d{2}:\d{2}$/', $pedido[0]['creado_at']);
    }

    /**
     * CA1 (bordes): el detalle recorta cada mensaje a 3000 letras y devuelve como máximo los 30 últimos.
     *
     * @return void
     */
    public function test_ca1_el_pedido_del_cliente_se_recorta_y_se_limita_a_30_mensajes(): void
    {
        $admin  = $this->crear_admin();
        $mision = $this->sembrar_mision_pendiente();
        $ticket = SupportTicket::findOrFail($mision->support_ticket_id);

        for ($i = 1; $i <= 32; $i++) {
            $texto = $i === 32 ? str_repeat('a', 3500) : 'mensaje ' . $i;
            $this->crear_mensaje($ticket, 'user', $texto, 100 - $i);
        }

        $pedido = $this->actingAs($admin, 'sanctum')->getJson($this->url_detalle($mision->id))->assertOk()->json('pedido_cliente');

        $this->assertCount(30, $pedido);
        $this->assertSame('mensaje 3', $pedido[0]['texto'], 'Se descartan los más viejos, no los últimos.');
        $this->assertSame(3000, mb_strlen($pedido[29]['texto']));
    }

    /**
     * CA1 (borde): una misión inexistente da 404 y un pedido sin mensajes del cliente devuelve lista vacía.
     *
     * @return void
     */
    public function test_ca1_mision_inexistente_da_404_y_sin_mensajes_lista_vacia(): void
    {
        $admin  = $this->crear_admin();
        $mision = $this->sembrar_mision_pendiente();

        $this->actingAs($admin, 'sanctum')->getJson($this->url_detalle($mision->id + 999999))->assertNotFound();
        $this->getJson($this->url_detalle($mision->id))->assertOk()->assertJsonPath('pedido_cliente', []);
    }

    /**
     * CA2: el PUT con el sha vigente cambia `mission` y `mission_hash`, refleja el texto en el caso (era el mismo),
     * invalida el caché de la escena y la bandeja pasa a mostrar el sha nuevo.
     *
     * @return void
     */
    public function test_ca2_guardar_con_sha_vigente_actualiza_mision_caso_y_bandeja(): void
    {
        $admin  = $this->crear_admin();
        $mision = $this->sembrar_mision_pendiente();
        $nuevo  = "Prompt editado por Lucas.\nCon más contexto.";

        // La escena queda cacheada con el sha viejo.
        $this->assertSame(hash('sha256', self::PROMPT), $this->item_de_bandeja($admin, $mision->id)['mission_sha256']);

        $this->putJson($this->url_prompt($mision->id), ['mission' => $nuevo, 'mission_sha256' => hash('sha256', self::PROMPT)])
            ->assertOk()
            ->assertJsonPath('mission', $nuevo)
            ->assertJsonPath('mission_sha256', hash('sha256', $nuevo))
            ->assertJsonPath('editable', true);

        $fila = SupportCodexMission::findOrFail($mision->id);
        $this->assertSame($nuevo, $fila->mission);
        $this->assertSame(hash('sha256', $nuevo), $fila->mission_hash);

        $caso = SupportCodexCase::where('support_ticket_id', $mision->support_ticket_id)->firstOrFail();
        $this->assertSame($nuevo, $caso->mission, 'El caso tenía el mismo texto: se refleja.');

        // Sin borrar el caché a mano: el guardado ya lo invalidó.
        $escena = $this->getJson('/api/admin/local/escena')->assertOk()->json();
        $item   = null;
        foreach ($escena['bandeja'] as $candidato) {
            if ((int) $candidato['mission_id'] === (int) $mision->id) {
                $item = $candidato;
            }
        }
        $this->assertNotNull($item);
        $this->assertSame(hash('sha256', $nuevo), $item['mission_sha256']);
    }

    /**
     * CA2 (bordes): si el caso del ticket tenía otro texto no se pisa; y si el texto no cambió no se toca nada.
     *
     * @return void
     */
    public function test_ca2_no_pisa_el_caso_si_tenia_otro_texto_y_sin_cambios_no_toca_nada(): void
    {
        $admin  = $this->crear_admin();
        $mision = $this->sembrar_mision_pendiente();

        // El caso avanzó a otro diagnóstico distinto del de la misión.
        DB::table('support_codex_cases')->where('support_ticket_id', $mision->support_ticket_id)->update(['mission' => 'Otro diagnóstico más nuevo']);

        $this->actingAs($admin, 'sanctum')->putJson($this->url_prompt($mision->id), ['mission' => 'Texto editado', 'mission_sha256' => hash('sha256', self::PROMPT)])
            ->assertOk();
        $this->assertSame('Otro diagnóstico más nuevo', SupportCodexCase::where('support_ticket_id', $mision->support_ticket_id)->value('mission'));

        // Mismo texto que el actual: 200 y la fila queda intacta (updated_at incluido).
        $antes = DB::table('support_codex_missions')->where('id', $mision->id)->first();
        $this->putJson($this->url_prompt($mision->id), ['mission' => 'Texto editado', 'mission_sha256' => hash('sha256', 'Texto editado')])->assertOk();
        $despues = DB::table('support_codex_missions')->where('id', $mision->id)->first();
        $this->assertEquals($antes, $despues);
    }

    /**
     * CA3: el PUT con un sha viejo da 409 y no cambia nada.
     *
     * @return void
     */
    public function test_ca3_guardar_con_sha_viejo_da_409_sin_cambios(): void
    {
        $admin  = $this->crear_admin();
        $mision = $this->sembrar_mision_pendiente();

        $this->actingAs($admin, 'sanctum')->putJson($this->url_prompt($mision->id), ['mission' => 'Texto nuevo', 'mission_sha256' => str_repeat('a', 64)])
            ->assertStatus(409);

        $fila = SupportCodexMission::findOrFail($mision->id);
        $this->assertSame(self::PROMPT, $fila->mission);
        $this->assertSame(hash('sha256', self::PROMPT), $fila->mission_hash);
    }

    /**
     * CA4: el PUT vacío (o sólo espacios) da 422 y no cambia nada; también sin el sha.
     *
     * @return void
     */
    public function test_ca4_guardar_vacio_da_422_sin_cambios(): void
    {
        $admin  = $this->crear_admin();
        $mision = $this->sembrar_mision_pendiente();
        $sha    = hash('sha256', self::PROMPT);

        $this->actingAs($admin, 'sanctum')->putJson($this->url_prompt($mision->id), ['mission' => '', 'mission_sha256' => $sha])->assertStatus(422);
        $this->putJson($this->url_prompt($mision->id), ['mission' => "  \n\t ", 'mission_sha256' => $sha])->assertStatus(422);
        $this->putJson($this->url_prompt($mision->id), ['mission' => 'Algo'])->assertStatus(422);
        $this->putJson($this->url_prompt($mision->id), ['mission' => str_repeat('x', 60001), 'mission_sha256' => $sha])->assertStatus(422);

        $this->assertSame(self::PROMPT, SupportCodexMission::findOrFail($mision->id)->mission);
    }

    /**
     * CA5: una misión ya solicitada (o ya iniciada) no se puede editar: 409 sin cambios, y el detalle lo explica.
     *
     * @return void
     */
    public function test_ca5_no_se_edita_una_mision_solicitada_ni_iniciada(): void
    {
        $admin  = $this->crear_admin();
        $mision = $this->sembrar_mision_pendiente();
        $sha    = hash('sha256', self::PROMPT);

        // Solicitada por el endpoint real de iniciar.
        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/admin/local/misiones/' . $mision->support_ticket_id . '/iniciar', ['mission_sha256' => $sha, 'mission_id' => (int) $mision->id])
            ->assertStatus(202);

        $this->putJson($this->url_prompt($mision->id), ['mission' => 'Texto nuevo', 'mission_sha256' => $sha])->assertStatus(409);
        $this->assertSame(self::PROMPT, SupportCodexMission::findOrFail($mision->id)->mission);

        $detalle = $this->getJson($this->url_detalle($mision->id))->assertOk();
        $detalle->assertJsonPath('estado_inicio', 'solicitada')->assertJsonPath('editable', false);
        $this->assertNotEmpty($detalle->json('motivo_no_editable'));

        // Iniciada: tiene hora de inicio.
        $iniciada = $this->sembrar_mision_pendiente('Otra misión ya en marcha.');
        DB::table('support_codex_missions')->where('id', $iniciada->id)->update(['mission_started_at' => AppTime::now()->format('Y-m-d H:i:s')]);

        $this->putJson($this->url_prompt($iniciada->id), ['mission' => 'Texto nuevo', 'mission_sha256' => hash('sha256', 'Otra misión ya en marcha.')])->assertStatus(409);
        $this->assertSame('Otra misión ya en marcha.', SupportCodexMission::findOrFail($iniciada->id)->mission);
        $this->getJson($this->url_detalle($iniciada->id))->assertOk()->assertJsonPath('editable', false);
    }

    /**
     * CA5 (borde): si otra misión del mismo ticket ya tiene el hash del texto nuevo da 409 sin cambios.
     *
     * @return void
     */
    public function test_ca5_texto_igual_al_de_otra_mision_del_ticket_da_409(): void
    {
        $admin  = $this->crear_admin();
        $mision = $this->sembrar_mision_pendiente();

        SupportCodexMission::create([
            'support_ticket_id' => $mision->support_ticket_id,
            'mission'           => 'Segunda misión del ticket',
            'mission_hash'      => hash('sha256', 'Segunda misión del ticket'),
            'mission_type'      => 'bug',
        ]);

        $this->actingAs($admin, 'sanctum')
            ->putJson($this->url_prompt($mision->id), ['mission' => 'Segunda misión del ticket', 'mission_sha256' => hash('sha256', self::PROMPT)])
            ->assertStatus(409);
        $this->assertSame(self::PROMPT, SupportCodexMission::findOrFail($mision->id)->mission);
    }

    /**
     * CA6: sin autenticar, ambas rutas dan 401/403.
     *
     * @return void
     */
    public function test_ca6_sin_autenticar_no_se_ve_ni_se_edita(): void
    {
        $mision = $this->sembrar_mision_pendiente();

        $this->getJson($this->url_detalle($mision->id))->assertUnauthorized();
        $this->putJson($this->url_prompt($mision->id), ['mission' => 'Texto nuevo', 'mission_sha256' => hash('sha256', self::PROMPT)])->assertUnauthorized();
        $this->assertSame(self::PROMPT, SupportCodexMission::findOrFail($mision->id)->mission);
    }

    /**
     * CA7: tras editar, `iniciar` con el sha nuevo funciona y con el viejo da 409.
     *
     * @return void
     */
    public function test_ca7_iniciar_con_el_sha_nuevo_funciona_y_con_el_viejo_da_409(): void
    {
        $admin  = $this->crear_admin();
        $mision = $this->sembrar_mision_pendiente();
        $nuevo  = 'Prompt editado antes de iniciar.';
        $iniciar = '/api/admin/local/misiones/' . $mision->support_ticket_id . '/iniciar';

        $this->actingAs($admin, 'sanctum')->putJson($this->url_prompt($mision->id), ['mission' => $nuevo, 'mission_sha256' => hash('sha256', self::PROMPT)])->assertOk();

        $this->postJson($iniciar, ['mission_sha256' => hash('sha256', self::PROMPT), 'mission_id' => (int) $mision->id])->assertStatus(409);
        $this->postJson($iniciar, ['mission_sha256' => hash('sha256', $nuevo), 'mission_id' => (int) $mision->id])
            ->assertStatus(202)
            ->assertJsonPath('estado_inicio', 'solicitada');
    }
}
