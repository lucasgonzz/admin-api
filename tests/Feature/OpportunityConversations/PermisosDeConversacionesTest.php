<?php

namespace Tests\Feature\OpportunityConversations;

/**
 * CA7 — Quién puede pedir las conversaciones de una oportunidad: sin token 401, oportunidad inexistente 404 y el perfil
 * «Sólo Leads» (Juan) únicamente en las oportunidades del pipeline de Leads, con la misma salida que ve un admin común (la
 * lista blanca de salida de la política no le saca `canales`, `mensajes` ni `media`).
 */
class PermisosDeConversacionesTest extends BaseDeConversaciones
{
    /**
     * CA7 — Sin token es 401 en las dos rutas.
     *
     * @return void
     */
    public function test_sin_token_401(): void
    {
        $this->admin_logueado();
        $s = $this->sembrar_conversaciones();

        // Con sesión responde: la ruta existe.
        $this->pedir_resumen($s['op'])->assertOk();

        \Illuminate\Support\Facades\Auth::forgetGuards();

        $this->pedir_resumen($s['op'])->assertStatus(401);
        $this->pedir_mensajes($s['op'], 'todo')->assertStatus(401);
        $this->pedir_mensajes($s['op'], 'lead')->assertStatus(401);
    }

    /**
     * CA7 — Una oportunidad que no existe es 404 con `message` (el mismo `no_existe` de la ficha), tanto en el resumen como
     * en los mensajes; la existente responde 200.
     *
     * @return void
     */
    public function test_oportunidad_inexistente_404(): void
    {
        $this->admin_logueado();
        $s = $this->sembrar_conversaciones();

        $this->pedir_resumen($s['op'])->assertOk();
        $this->pedir_mensajes($s['op'], 'todo')->assertOk();

        $r = $this->pedir_resumen(987654321);
        $r->assertStatus(404);
        $this->assertNotEmpty($r->json('message'));

        $this->pedir_mensajes(987654321, 'todo')->assertStatus(404);
        $this->pedir_mensajes(987654321, 'personal')->assertStatus(404);
    }

    /**
     * CA7 — Juan, sobre una oportunidad del pipeline de Leads, recibe 200 y exactamente lo mismo que un admin común: ve
     * `canales`, `mensajes` y la `media.url` (nada se pierde en el filtro de salida del perfil).
     *
     * @return void
     */
    public function test_juan_ve_las_conversaciones_de_su_pipeline(): void
    {
        $this->admin_logueado();
        $s = $this->sembrar_conversaciones();

        $resumen_comun = $this->pedir_resumen($s['op'])->assertOk()->json();
        $todo_comun    = $this->pedir_mensajes($s['op'], 'todo')->assertOk()->json();
        $this->assertCount(10, $todo_comun['mensajes']);

        $juan = $this->crear_a_juan_de_conversaciones();
        $this->loguear_como($juan);

        $resumen = $this->pedir_resumen($s['op']);
        $resumen->assertOk();
        $this->assertSame(['sujeto', 'canales', 'total'], array_keys($resumen->json()));
        $this->assertSame($resumen_comun, $resumen->json());
        $this->assertCount(3, $resumen->json('canales'));
        $this->assertSame(4, $resumen->json('canales.0.cantidad'));
        $this->assertSame('te paso el presupuesto', $resumen->json('canales.2.ultimo_texto'));

        foreach (['todo', 'lead', 'soporte', 'personal'] as $canal) {
            $r = $this->pedir_mensajes($s['op'], $canal);
            $r->assertOk();
            $this->assertNotEmpty($r->json('mensajes'), 'Juan tiene que ver el canal ' . $canal . '.');
        }

        $todo = $this->pedir_mensajes($s['op'], 'todo')->assertOk();
        $this->assertSame($todo_comun, $todo->json());

        $audio_personal = null;
        foreach ($todo->json('mensajes') as $mensaje) {
            if ($mensaje['id'] === 'personal:' . $s['ids']['personal'][2]) {
                $audio_personal = $mensaje;
            }
        }
        $this->assertNotNull($audio_personal);
        $this->assertNotEmpty($audio_personal['media']['url']);
        $this->assertTrue($audio_personal['transcripcion']);
    }

    /**
     * CA7 — Juan sobre una oportunidad de OTRO pipeline es 403 `solo_leads` en las dos rutas (la regla se resuelve contra
     * la base, no por la URL); el admin común sí la ve.
     *
     * @return void
     */
    public function test_juan_403_en_otro_pipeline(): void
    {
        $this->admin_logueado();
        $s = $this->sembrar_conversaciones();

        $otra = $this->oportunidad_en_otro_pipeline($s['lead']);
        $this->pedir_resumen($otra)->assertOk();

        $juan = $this->crear_a_juan_de_conversaciones();
        $this->loguear_como($juan);

        $r = $this->pedir_resumen($otra);
        $r->assertStatus(403);
        $this->assertSame('solo_leads', $r->json('code'));

        $r = $this->pedir_mensajes($otra, 'todo');
        $r->assertStatus(403);
        $this->assertSame('solo_leads', $r->json('code'));

        $this->pedir_mensajes($otra, 'personal')->assertStatus(403);

        // Y en su pipeline sigue entrando.
        $this->pedir_resumen($s['op'])->assertOk();
    }
}
