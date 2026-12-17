<?php

namespace Tests\Feature\DiagnosticoWhatsapp;

use App\Models\LeadCuestionario;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;

/**
 * La sugerencia del diagnóstico se genera SÓLO cuando Lucas aprieta el botón (misión diagnosticos-conversacion-sugerencia, Lucas 17/12/2026; CA1 a CA3).
 *
 * Antes el comando `diagnostico:sugerir-respuestas` corría cada minuto, armaba la sugerencia sola al entrar un mensaje y mandaba un push. Ahora el
 * scheduler no lo programa, una sugerencia `automatica` ya no se muestra ni marca el listado, y el pedido a mano (`POST …/conversacion/sugerencia`)
 * sigue andando sin avisar por push.
 *
 * NO se usa `schedule:run` (dispararía otros comandos en segundo plano): el scheduler se inspecciona por sus eventos.
 */
class SugerenciaSoloAPedidoTest extends BaseDeDiagnosticoWhatsapp
{
    /** Lo que contesta el DeepSeek falso. */
    const BURBUJAS = ['Hola José! Cómo andás', 'Te escribo para dejar agendada la videollamada con Lucas, te queda bien mañana a las 10?'];

    /** @var LeadCuestionario Diagnóstico de José (teléfono `TEL_CLIENTE`). */
    private $cuestionario;

    /**
     * Un diagnóstico de José, el push simulado y DeepSeek contestando con {@see BURBUJAS}.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->cuestionario = $this->crear_cuestionario(['telefono' => self::TEL_CLIENTE]);
        $this->espiar_push();
        $this->fakear_http($this->stub_de_deepseek(['burbujas' => self::BURBUJAS, 'razonamiento' => 'Hay que cerrar la reunión.']));
    }

    /**
     * Lee la conversación del diagnóstico como Lucas.
     *
     * @return \Illuminate\Testing\TestResponse
     */
    private function leer_conversacion()
    {
        return $this->pedir_como_admin($this->lucas, 'GET', $this->ruta_conversacion((int) $this->cuestionario->id));
    }

    /**
     * La marca `whatsapp.sugerencia_lista` de este diagnóstico en el listado.
     *
     * @return bool|null
     */
    private function marca_del_listado(): ?bool
    {
        $respuesta = $this->pedir_como_admin($this->lucas, 'GET', '/api/admin/cuestionarios', ['per_page' => 50]);
        $respuesta->assertStatus(200);

        foreach ($respuesta->json('cuestionarios') as $fila) {
            if ((int) $fila['id'] === (int) $this->cuestionario->id) {
                return $fila['whatsapp']['sugerencia_lista'];
            }
        }

        return null;
    }

    /**
     * Esperado de CA1: el scheduler no tiene ningún evento cuyo comando contenga `diagnostico:sugerir-respuestas`.
     *
     * @return void
     */
    public function test_el_scheduler_no_agenda_sugerencias(): void
    {
        $eventos = array_filter($this->app->make(Schedule::class)->events(), function ($evento) {
            return strpos((string) $evento->command, 'diagnostico:sugerir-respuestas') !== false;
        });

        $this->assertCount(0, $eventos);
    }

    /**
     * Esperado de CA1: un mensaje entrante del lead (por el webhook real) no crea filas en `diagnostico_sugerencias`, no manda push ni le pide nada a la IA,
     * y abrir la conversación tampoco genera nada.
     *
     * @return void
     */
    public function test_un_entrante_no_genera_sugerencia(): void
    {
        $this->postear_al_webhook($this->entrante(self::TEL_CLIENTE_WA, 'Hola, quisiera un control de stock', 'wamid.SOLO.PEDIDO.1', time() - 180, 'José Agustín Sánchez'))->assertStatus(200);
        $this->assertSame(1, DB::table('whatsapp_personal_messages')->where('whatsapp_message_id', 'wamid.SOLO.PEDIDO.1')->count(), 'El entrante se guardó.');

        $this->leer_conversacion()->assertStatus(200);

        $this->assertSame(0, DB::table('diagnostico_sugerencias')->count(), 'Ninguna sugerencia sola.');
        $this->assertCount(0, $this->pedidos_a_deepseek(), 'Ni una llamada a DeepSeek.');
        $this->assertSame([], $this->push_enviados, 'Ni un push.');
    }

    /**
     * Esperado de CA2: una sugerencia `lista` de origen `automatica` (la que dejó el comando viejo) no es la vigente ni marca «Sugerencia lista».
     *
     * @return void
     */
    public function test_la_automatica_no_es_vigente_ni_marca(): void
    {
        $this->sembrar_sugerencia(['lead_cuestionario_id' => $this->cuestionario->id, 'origen' => 'automatica', 'estado' => 'lista']);

        $respuesta = $this->leer_conversacion();
        $respuesta->assertStatus(200);
        $this->assertNull($respuesta->json('sugerencia'));
        $this->assertFalse($this->marca_del_listado());
    }

    /**
     * Esperado de CA2: una `lista` de origen `manual` sí es la vigente y marca el listado. Ronda 2 (R2-2): una de origen `seguimiento` (la que deja Claude
     * sola) NO es vigente ni marca «Sugerencia lista»: la sugerencia aparece recién cuando Lucas aprieta el botón.
     *
     * @return void
     */
    public function test_manual_si_es_vigente_y_seguimiento_no(): void
    {
        $id = $this->sembrar_sugerencia(['lead_cuestionario_id' => $this->cuestionario->id, 'origen' => 'manual', 'estado' => 'lista']);
        $respuesta = $this->leer_conversacion();
        $respuesta->assertStatus(200);
        $this->assertSame($id, (int) $respuesta->json('sugerencia.id'));
        $this->assertSame('manual', $respuesta->json('sugerencia.origen'));
        $this->assertTrue($this->marca_del_listado());

        DB::table('diagnostico_sugerencias')->where('lead_cuestionario_id', $this->cuestionario->id)->delete();
        $this->sembrar_sugerencia(['lead_cuestionario_id' => $this->cuestionario->id, 'origen' => 'seguimiento', 'estado' => 'lista']);
        $respuesta = $this->leer_conversacion();
        $respuesta->assertStatus(200);
        $this->assertNull($respuesta->json('sugerencia'));
        $this->assertFalse($this->marca_del_listado());
    }

    /**
     * Esperado de CA2: una `fallida` manual sigue vigente aunque exista una `automatica` posterior (la automática no cuenta como «hay una más nueva»).
     *
     * @return void
     */
    public function test_fallida_manual_no_la_tapa_una_automatica(): void
    {
        $fallida = $this->sembrar_sugerencia(['lead_cuestionario_id' => $this->cuestionario->id, 'origen' => 'manual', 'estado' => 'fallida', 'burbujas' => null, 'error' => 'DeepSeek no respondió']);
        $this->sembrar_sugerencia(['lead_cuestionario_id' => $this->cuestionario->id, 'origen' => 'automatica', 'estado' => 'lista']);

        $respuesta = $this->leer_conversacion();
        $respuesta->assertStatus(200);
        $this->assertSame($fallida, (int) $respuesta->json('sugerencia.id'));
        $this->assertSame('fallida', $respuesta->json('sugerencia.estado'));
    }

    /**
     * Esperado de CA3: pedir la sugerencia a mano sigue andando: 200, origen `manual`, estado `lista`, una sola llamada a DeepSeek y ningún push.
     *
     * @return void
     */
    public function test_pedir_a_mano_genera_manual_sin_push(): void
    {
        $this->abrir_ventana();

        $respuesta = $this->pedir_como_admin($this->lucas, 'POST', $this->ruta_conversacion((int) $this->cuestionario->id, '/sugerencia'));

        $respuesta->assertStatus(200);
        $this->assertSame('manual', $respuesta->json('sugerencia.origen'));
        $this->assertSame('lista', $respuesta->json('sugerencia.estado'));
        $this->assertSame(self::BURBUJAS, $respuesta->json('sugerencia.burbujas'));
        $this->assertCount(1, $this->pedidos_a_deepseek());
        $this->assertSame([], $this->push_enviados);
    }
}
