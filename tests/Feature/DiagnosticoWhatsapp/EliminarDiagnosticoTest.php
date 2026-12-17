<?php

namespace Tests\Feature\DiagnosticoWhatsapp;

use App\Models\LeadCuestionario;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Eliminar un diagnóstico desde el módulo Diagnósticos (misión diagnosticos-conversacion-sugerencia, Lucas 17/12/2026; CA6 a CA8).
 *
 * `DELETE api/admin/cuestionarios/{id}` hace un borrado lógico reversible (`eliminado_at`, `eliminado_por_admin_id`): el diagnóstico desaparece del listado, de
 * la ficha del lead, de la conversación y de todo proceso automático (seguimiento de Claude, comando de sugerencias, cola de WhatsApp Web); sus envíos
 * `programado` se cancelan; el Lead del CRM no se toca. Un agente con token queda frenado como `borrado` (necesita código de confirmación).
 */
class EliminarDiagnosticoTest extends BaseDeDiagnosticoWhatsapp
{
    /** Clave de ingesta de Claude para el seguimiento. */
    const CLAVE = 'clave-de-prueba';

    /** @var LeadCuestionario Diagnóstico de José (teléfono `TEL_CLIENTE`) que se elimina en los tests. */
    private $cuestionario;

    /**
     * Un diagnóstico de José («Negocio ELIM») y los servicios externos simulados (nada sale a la red).
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->cuestionario = $this->crear_cuestionario(['telefono' => self::TEL_CLIENTE, 'negocio' => 'Negocio ELIM']);
        $this->espiar_push();
        $this->fakear_http(array_merge(
            $this->stub_de_kapso_ok(),
            $this->stub_de_deepseek(['burbujas' => ['Hola José! Cómo estás'], 'razonamiento' => 'Prueba.'])
        ));
    }

    /**
     * Ruta del DELETE de un diagnóstico.
     *
     * @param int $id Id del diagnóstico.
     *
     * @return string
     */
    private function ruta_eliminar(int $id): string
    {
        return '/api/admin/cuestionarios/' . $id;
    }

    /**
     * Elimina el diagnóstico de José como Lucas.
     *
     * @return \Illuminate\Testing\TestResponse
     */
    private function eliminar_el_de_jose()
    {
        return $this->pedir_como_admin($this->lucas, 'DELETE', $this->ruta_eliminar((int) $this->cuestionario->id));
    }

    /**
     * La fila cruda del diagnóstico de José (incluye el eliminado).
     *
     * @return object
     */
    private function fila_de_jose()
    {
        return DB::table('lead_cuestionarios')->where('id', $this->cuestionario->id)->first();
    }

    /**
     * Crea un lead directo en la base y lo vincula al diagnóstico de José.
     *
     * @return int Id del lead.
     */
    private function vincular_lead(): int
    {
        $lead_id = (int) DB::table('leads')->insertGetId([
            'uuid'         => (string) Str::uuid(),
            'contact_name' => 'Lead de prueba',
            'company_name' => 'Negocio de prueba',
            'phone'        => '5493415559999',
            'status'       => 'calificado',
            'created_at'   => Carbon::now()->toDateTimeString(),
            'updated_at'   => Carbon::now()->toDateTimeString(),
        ]);
        DB::table('lead_cuestionarios')->where('id', $this->cuestionario->id)->update(['lead_id' => $lead_id]);

        return $lead_id;
    }

    /**
     * Esperado de CA6: el admin elimina, recibe el contrato `{eliminado, id, eliminado_at, envios_cancelados}`, la fila queda con `eliminado_at` y quién
     * fue, y el lead vinculado sigue igual.
     *
     * @return void
     */
    public function test_admin_elimina_y_el_lead_queda(): void
    {
        $lead_id    = $this->vincular_lead();
        $lead_antes = (array) DB::table('leads')->where('id', $lead_id)->first();

        $respuesta = $this->eliminar_el_de_jose();

        $respuesta->assertStatus(200);
        $this->assertTrue($respuesta->json('eliminado'));
        $this->assertSame((int) $this->cuestionario->id, (int) $respuesta->json('id'));
        $this->assertSame(0, $respuesta->json('envios_cancelados'));
        $this->assertTrue(Carbon::parse((string) $respuesta->json('eliminado_at'))->eq(Carbon::now()), 'eliminado_at es ahora.');

        $fila = $this->fila_de_jose();
        $this->assertNotNull($fila, 'El borrado es lógico: la fila sigue en la base.');
        $this->assertNotNull($fila->eliminado_at);
        $this->assertSame((int) $this->lucas->id, (int) $fila->eliminado_por_admin_id);

        $this->assertSame($lead_antes, (array) DB::table('leads')->where('id', $lead_id)->first(), 'El lead del CRM queda intacto.');
        $this->assertSame($lead_id, (int) $fila->lead_id);
    }

    /**
     * Esperado de CA6: eliminar dos veces, o un id que no existe, da 404 `cuestionario_inexistente`.
     *
     * @return void
     */
    public function test_segundo_delete_e_inexistente_dan_404(): void
    {
        $this->eliminar_el_de_jose()->assertStatus(200);

        $segundo = $this->eliminar_el_de_jose();
        $segundo->assertStatus(404);
        $this->assertSame('cuestionario_inexistente', $segundo->json('code'));

        $inexistente = $this->pedir_como_admin($this->lucas, 'DELETE', $this->ruta_eliminar(99999999));
        $inexistente->assertStatus(404);
        $this->assertSame('cuestionario_inexistente', $inexistente->json('code'));
    }

    /**
     * Esperado de CA6: sin sesión 401 y el perfil «Sólo Leads» 403 `solo_leads`; en los dos casos el diagnóstico no se toca.
     *
     * @return void
     */
    public function test_sin_sesion_401_y_solo_leads_403(): void
    {
        $this->pedir_como_admin(null, 'DELETE', $this->ruta_eliminar((int) $this->cuestionario->id))->assertStatus(401);

        $solo_leads = $this->pedir_como_admin($this->crear_solo_leads(), 'DELETE', $this->ruta_eliminar((int) $this->cuestionario->id));
        $solo_leads->assertStatus(403);
        $this->assertSame('solo_leads', $solo_leads->json('code'));

        $this->assertNull($this->fila_de_jose()->eliminado_at);
    }

    /**
     * Esperado de CA6: un token de agente sin código de confirmación no elimina (queda frenado) y el catálogo `agente/operaciones` clasifica
     * `DELETE cuestionarios/{id}` como `borrado`.
     *
     * @return void
     */
    public function test_agente_sin_codigo_no_elimina_y_es_borrado(): void
    {
        $this->iniciar_agente();

        $respuesta = $this->pedir_como($this->token_agente, 'DELETE', $this->ruta_eliminar((int) $this->cuestionario->id));
        $respuesta->assertStatus(428);
        $this->assertSame('borrado', $respuesta->json('categoria'));
        $this->assertNull($this->fila_de_jose()->eliminado_at, 'Sin el código no se elimina.');

        $catalogo = $this->pedir_como($this->token_agente, 'GET', '/api/admin/agente/operaciones');
        $catalogo->assertStatus(200);
        $encontrada = null;
        foreach ($catalogo->json('operaciones') as $operacion) {
            if ($operacion['metodo'] === 'DELETE' && $operacion['ruta'] === 'cuestionarios/{id}') {
                $encontrada = $operacion;
            }
        }
        $this->assertNotNull($encontrada, 'DELETE cuestionarios/{id} figura en el catálogo.');
        $this->assertSame('borrado', $encontrada['categoria']);
        $this->assertTrue($encontrada['frenada']);
    }

    /**
     * Esperado de CA7: los envíos `programado` del diagnóstico quedan `cancelado` (con quién y cuándo), uno ya `enviado` no cambia y se informa la cantidad.
     *
     * @return void
     */
    public function test_cancela_los_envios_programados(): void
    {
        $id         = (int) $this->cuestionario->id;
        $programado = $this->sembrar_envio(['origen' => 'primer_contacto', 'lead_cuestionario_id' => $id, 'estado' => 'programado']);
        $enviado    = $this->sembrar_envio(['origen' => 'admin', 'lead_cuestionario_id' => $id, 'estado' => 'enviado']);

        $respuesta = $this->eliminar_el_de_jose();

        $respuesta->assertStatus(200);
        $this->assertSame(1, $respuesta->json('envios_cancelados'));

        $cancelado = DB::table('whatsapp_web_envios')->where('id', $programado)->first();
        $this->assertSame('cancelado', $cancelado->estado);
        $this->assertSame((int) $this->lucas->id, (int) $cancelado->cancelado_por_admin_id);
        $this->assertNotNull($cancelado->cancelado_at);
        $this->assertSame('enviado', DB::table('whatsapp_web_envios')->where('id', $enviado)->value('estado'));
    }

    /**
     * Esperado de CA7: el worker no recibe envíos de un diagnóstico eliminado; uno que vuelve a `programado` por un reintento queda `cancelado` al
     * reclamar y el reclamo sigue con el envío siguiente (de otro diagnóstico).
     *
     * @return void
     */
    public function test_reclamar_no_entrega_envios_de_un_eliminado(): void
    {
        $id      = (int) $this->cuestionario->id;
        $del_eliminado = $this->sembrar_envio(['origen' => 'admin', 'lead_cuestionario_id' => $id, 'estado' => 'programado', 'programado_para' => Carbon::now()->subMinutes(10)]);

        $otro        = $this->crear_cuestionario(['telefono' => '+5493415557777', 'negocio' => 'Negocio ELIM otro']);
        $del_otro    = $this->sembrar_envio(['origen' => 'admin', 'lead_cuestionario_id' => $otro->id, 'chat_telefono' => '+5493415557777', 'estado' => 'programado', 'programado_para' => Carbon::now()->subMinutes(5)]);

        $this->eliminar_el_de_jose()->assertStatus(200);
        $this->assertSame('cancelado', DB::table('whatsapp_web_envios')->where('id', $del_eliminado)->value('estado'));

        /* Un reintento lo deja otra vez `programado` (el worker lo había reclamado antes de la eliminación). */
        DB::table('whatsapp_web_envios')->where('id', $del_eliminado)->update(['estado' => 'programado']);

        $reclamo = $this->como_worker('POST', 'whatsapp-web-envios/reclamar', ['worker' => 'lucas-pc', 'version' => '1.0.0']);
        $reclamo->assertStatus(200);
        $this->assertSame($del_otro, (int) $reclamo->json('envio.id'), 'Se salta el del eliminado y entrega el del otro diagnóstico.');
        $this->assertSame('cancelado', DB::table('whatsapp_web_envios')->where('id', $del_eliminado)->value('estado'));
    }

    /**
     * Esperado de CA8: el diagnóstico eliminado no aparece en el listado (ni con `incluir_ensayos=1`), el resumen baja en 1 y tampoco en la ficha del lead.
     *
     * @return void
     */
    public function test_no_aparece_en_listado_resumen_ni_ficha(): void
    {
        $lead_id = $this->vincular_lead();
        $otro    = $this->crear_cuestionario(['telefono' => '+5493415558888', 'negocio' => 'Negocio ELIM otro']);

        $listar = function (array $extra = []) {
            $respuesta = $this->pedir_como_admin($this->lucas, 'GET', '/api/admin/cuestionarios', array_merge(['q' => 'Negocio ELIM', 'per_page' => 50], $extra));
            $respuesta->assertStatus(200);

            return $respuesta;
        };

        $antes = $listar();
        $this->assertSame(2, $antes->json('resumen.total'));
        $this->assertCount(2, $antes->json('cuestionarios'));
        $this->pedir_como_admin($this->lucas, 'GET', '/api/admin/lead/' . $lead_id . '/cuestionarios')->assertStatus(200)->assertJsonCount(1, 'cuestionarios');

        $this->eliminar_el_de_jose()->assertStatus(200);

        foreach ([[], ['incluir_ensayos' => 1]] as $extra) {
            $despues = $listar($extra);
            $this->assertSame(1, $despues->json('resumen.total'), 'El resumen baja en 1.');
            $ids = array_map('intval', array_column($despues->json('cuestionarios'), 'id'));
            $this->assertSame([(int) $otro->id], $ids);
        }

        $this->pedir_como_admin($this->lucas, 'GET', '/api/admin/lead/' . $lead_id . '/cuestionarios')->assertStatus(200)->assertJsonCount(0, 'cuestionarios');
    }

    /**
     * Esperado de CA8: la conversación y el pedido de sugerencia de un diagnóstico eliminado dan 404 `cuestionario_inexistente` y no le piden nada a la IA.
     *
     * @return void
     */
    public function test_conversacion_y_sugerencia_dan_404(): void
    {
        $id = (int) $this->cuestionario->id;
        $this->abrir_ventana();
        $this->eliminar_el_de_jose()->assertStatus(200);

        foreach ([['GET', ''], ['POST', '/sugerencia']] as $caso) {
            $respuesta = $this->pedir_como_admin($this->lucas, $caso[0], $this->ruta_conversacion($id, $caso[1]));
            $respuesta->assertStatus(404);
            $this->assertSame('cuestionario_inexistente', $respuesta->json('code'), $caso[0] . ' ' . $caso[1]);
        }

        $this->assertCount(0, $this->pedidos_a_deepseek());
    }

    /**
     * Esperado de CA8: el listado de seguimiento de Claude no lista al eliminado (y sí lo listaba antes).
     *
     * @return void
     */
    public function test_seguimiento_de_claude_no_lo_lista(): void
    {
        config(['services.claude_task_ingest.key' => self::CLAVE]);
        $this->abrir_ventana();

        $ids_del_listado = function () {
            $this->app['auth']->forgetGuards();
            $this->flushHeaders();
            $respuesta = $this->withHeaders(['X-Claude-Task-Key' => self::CLAVE])->json('GET', '/api/claude/diagnosticos/seguimiento?por_pagina=25');
            $respuesta->assertStatus(200);

            return array_map('intval', array_column((array) $respuesta->json('diagnosticos'), 'id'));
        };

        $this->assertContains((int) $this->cuestionario->id, $ids_del_listado(), 'Precondición: antes de eliminar el seguimiento lo lista.');

        $this->eliminar_el_de_jose()->assertStatus(200);

        $this->assertNotContains((int) $this->cuestionario->id, $ids_del_listado());
    }

    /**
     * Esperado de CA8: el comando `diagnostico:sugerir-respuestas` corrido a mano no genera nada para el teléfono de un eliminado aunque tenga un entrante
     * sin responder (y sí para otro diagnóstico en las mismas condiciones: control positivo).
     *
     * @return void
     */
    public function test_el_comando_manual_no_lo_toma(): void
    {
        $this->sembrar_mensaje(['chat_telefono' => self::TEL_CLIENTE, 'direccion' => 'in', 'origen' => 'cloud_api', 'cuerpo' => 'Hola, quiero ver el stock', 'sent_at' => Carbon::now()->subSeconds(120)]);

        $control = $this->crear_cuestionario(['telefono' => '+5493415556666', 'negocio' => 'Negocio ELIM control']);
        $this->sembrar_mensaje(['chat_telefono' => '+5493415556666', 'direccion' => 'in', 'origen' => 'cloud_api', 'cuerpo' => 'Hola, quiero ver el stock', 'sent_at' => Carbon::now()->subSeconds(120)]);

        $this->eliminar_el_de_jose()->assertStatus(200);
        $this->assertSame(0, Artisan::call('diagnostico:sugerir-respuestas'));

        $this->assertSame(0, DB::table('diagnostico_sugerencias')->where('lead_cuestionario_id', $this->cuestionario->id)->count(), 'Nada para el eliminado.');
        $this->assertSame(1, DB::table('diagnostico_sugerencias')->where('lead_cuestionario_id', $control->id)->count(), 'Control: el otro diagnóstico sí se procesa.');
    }
}
