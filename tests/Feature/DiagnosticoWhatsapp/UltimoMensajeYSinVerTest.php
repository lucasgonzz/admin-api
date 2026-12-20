<?php

namespace Tests\Feature\DiagnosticoWhatsapp;

use App\Models\LeadCuestionario;
use Illuminate\Support\Facades\DB;

/**
 * Pruebas de aceptación de la misión diag-ultimo-mensaje (CA1 a CA4 del PLAN, contrato C1): en el listado de Diagnósticos cada fila dice quién habló
 * último (`whatsapp.ultimo_mensaje_direccion`) y si hay un mensaje del lead que Lucas todavía no vio (`whatsapp.sin_ver`); la respuesta suma
 * `pestanas_sin_ver` (cantidad de leads sin ver por pestaña) y abrir la conversación mueve el cursor de lectura `leido_hasta`.
 *
 * Definición de «sin ver»: el último mensaje del chat es un entrante real (`last_inbound_at` no nulo y >= `last_message_at`, o sea no cuenta el
 * historial sincronizado) y `leido_hasta` es null o anterior a ese entrante.
 */
class UltimoMensajeYSinVerTest extends BaseDeDiagnosticoWhatsapp
{
    /** Ruta del listado de diagnósticos. */
    const RUTA_LISTADO = '/api/admin/cuestionarios';

    /**
     * Crea un diagnóstico con un teléfono propio y, opcionalmente, mensajes sembrados en su chat.
     *
     * @param string               $sufijo   Texto que identifica al diagnóstico en el filtro `q` (va en el negocio).
     * @param array<int, array>    $mensajes Mensajes a sembrar (campos de `sembrar_mensaje`), en el orden dado.
     * @param array<string, mixed> $campos   Campos extra del diagnóstico (por ejemplo `marca`).
     *
     * @return LeadCuestionario
     */
    private function lead_con_chat(string $sufijo, array $mensajes, array $campos = []): LeadCuestionario
    {
        $telefono     = $this->telefono_nuevo()['normalizado'];
        $cuestionario = $this->crear_cuestionario(array_merge(['telefono' => $telefono, 'negocio' => 'Negocio UMS ' . $sufijo], $campos));

        foreach ($mensajes as $mensaje) {
            $this->sembrar_mensaje(array_merge(['chat_telefono' => $telefono], $mensaje));
        }

        return $cuestionario;
    }

    /**
     * Pide el listado filtrado por los diagnósticos de esta clase (negocio «Negocio UMS»).
     *
     * @return \Illuminate\Testing\TestResponse
     */
    private function listado()
    {
        $respuesta = $this->pedir_como_admin($this->lucas, 'GET', self::RUTA_LISTADO, ['q' => 'Negocio UMS', 'per_page' => 50]);
        $respuesta->assertStatus(200);

        return $respuesta;
    }

    /**
     * El bloque `whatsapp` de un diagnóstico dentro de la respuesta del listado.
     *
     * @param \Illuminate\Testing\TestResponse $respuesta Respuesta del listado.
     * @param LeadCuestionario                 $lead      Diagnóstico buscado.
     *
     * @return array<string, mixed>
     */
    private function bloque(\Illuminate\Testing\TestResponse $respuesta, LeadCuestionario $lead): array
    {
        foreach ($respuesta->json('cuestionarios') as $fila) {
            if ((int) $fila['id'] === (int) $lead->id) {
                return $fila['whatsapp'];
            }
        }
        $this->fail('El diagnóstico ' . $lead->id . ' no vino en el listado.');
    }

    /**
     * CA1: la dirección del último mensaje es `in` si habló último el lead, `out` si Lucas, y null sin mensajes.
     *
     * @return void
     */
    public function test_ca1_direccion_del_ultimo_mensaje(): void
    {
        $entrante = $this->lead_con_chat('A', [
            ['direccion' => 'out', 'origen' => 'business_app', 'sent_at' => $this->a_las('2026-12-12 08:00:00')],
            ['direccion' => 'in', 'sent_at' => $this->a_las('2026-12-12 09:00:00')],
        ]);
        $saliente = $this->lead_con_chat('B', [
            ['direccion' => 'in', 'sent_at' => $this->a_las('2026-12-12 08:00:00')],
            ['direccion' => 'out', 'origen' => 'business_app', 'sent_at' => $this->a_las('2026-12-12 09:00:00')],
        ]);
        $vacio = $this->lead_con_chat('C', []);

        $respuesta = $this->listado();

        $this->assertSame('in', $this->bloque($respuesta, $entrante)['ultimo_mensaje_direccion']);
        $this->assertSame('out', $this->bloque($respuesta, $saliente)['ultimo_mensaje_direccion']);
        $this->assertNull($this->bloque($respuesta, $vacio)['ultimo_mensaje_direccion']);
    }

    /**
     * CA2: `sin_ver` es true sólo con último entrante real posterior a `leido_hasta` (o sin cursor); false si Lucas respondió después, si el
     * entrante es del historial sincronizado o si ya lo leyó.
     *
     * @return void
     */
    public function test_ca2_sin_ver_solo_con_ultimo_entrante_real_sin_leer(): void
    {
        $sin_cursor = $this->lead_con_chat('A', [['direccion' => 'in', 'sent_at' => $this->a_las('2026-12-12 09:00:00')]]);

        $respondido = $this->lead_con_chat('B', [
            ['direccion' => 'in', 'sent_at' => $this->a_las('2026-12-12 08:00:00')],
            ['direccion' => 'out', 'origen' => 'business_app', 'sent_at' => $this->a_las('2026-12-12 09:00:00')],
        ]);

        $historial = $this->lead_con_chat('C', [['direccion' => 'in', 'origen' => 'history_sync', 'sent_at' => $this->a_las('2026-12-12 09:00:00')]]);
        /* El historial sincronizado no cuenta como entrante real: el webhook no mueve `last_inbound_at` con él. */
        DB::table('whatsapp_personal_chats')->where('chat_telefono', $historial->telefono)->update(['last_inbound_at' => null]);

        $leido = $this->lead_con_chat('D', [['direccion' => 'in', 'sent_at' => $this->a_las('2026-12-12 09:00:00')]]);
        DB::table('whatsapp_personal_chats')->where('chat_telefono', $leido->telefono)->update(['leido_hasta' => '2026-12-12 09:30:00']);

        $leido_viejo = $this->lead_con_chat('E', [['direccion' => 'in', 'sent_at' => $this->a_las('2026-12-12 09:00:00')]]);
        DB::table('whatsapp_personal_chats')->where('chat_telefono', $leido_viejo->telefono)->update(['leido_hasta' => '2026-12-12 08:00:00']);

        $respuesta = $this->listado();

        $this->assertTrue($this->bloque($respuesta, $sin_cursor)['sin_ver'], 'entrante sin cursor de lectura');
        $this->assertFalse($this->bloque($respuesta, $respondido)['sin_ver'], 'Lucas respondió después');
        $this->assertFalse($this->bloque($respuesta, $historial)['sin_ver'], 'history_sync no cuenta');
        $this->assertFalse($this->bloque($respuesta, $leido)['sin_ver'], 'ya lo leyó');
        $this->assertTrue($this->bloque($respuesta, $leido_viejo)['sin_ver'], 'llegó después de la última lectura');
    }

    /**
     * CA3: `pestanas_sin_ver` cuenta por pestaña (nuevos, buenos, no_sirven) cruzando por los últimos 10 dígitos, y una persona cuenta una vez;
     * un admin sin acceso a la conversación recibe null.
     *
     * @return void
     */
    public function test_ca3_pestanas_sin_ver(): void
    {
        $entrante = ['direccion' => 'in', 'sent_at' => $this->a_las('2026-12-12 09:00:00')];

        $this->lead_con_chat('A', [$entrante]);
        $this->lead_con_chat('B', [$entrante]);
        $this->lead_con_chat('C', [$entrante], ['marca' => LeadCuestionario::MARCA_BUENO]);
        $this->lead_con_chat('D', [$entrante], ['marca' => LeadCuestionario::MARCA_NO_SIRVE]);
        /* Respondido: no cuenta. */
        $this->lead_con_chat('E', [$entrante, ['direccion' => 'out', 'origen' => 'business_app', 'sent_at' => $this->a_las('2026-12-12 09:30:00')]], ['marca' => LeadCuestionario::MARCA_BUENO]);

        /* El chat está guardado con `+549…` y el diagnóstico con el número sin país: se cruzan por los últimos 10 dígitos. */
        $telefono_corto = '3415559876';
        $this->crear_cuestionario(['telefono' => $telefono_corto, 'negocio' => 'Negocio UMS F']);
        $this->sembrar_mensaje(array_merge(['chat_telefono' => '+549' . $telefono_corto], $entrante));

        $lucas = $this->listado()->json('pestanas_sin_ver');
        $this->assertSame(['nuevos' => 3, 'buenos' => 1, 'no_sirven' => 1], $lucas);

        $otro = $this->crear_humano('Otro humano sin acceso');
        $this->pedir_como_admin($otro, 'GET', self::RUTA_LISTADO)->assertStatus(200)->assertJsonPath('pestanas_sin_ver', null);
    }

    /**
     * CA4: abrir la conversación (primera página, sin `antes_de`) deja el chat leído; pedir una página anterior (`antes_de`) no toca el cursor.
     *
     * @return void
     */
    public function test_ca4_abrir_la_conversacion_marca_como_vista(): void
    {
        $lead = $this->lead_con_chat('A', [
            ['direccion' => 'in', 'sent_at' => $this->a_las('2026-12-12 08:00:00')],
            ['direccion' => 'in', 'sent_at' => $this->a_las('2026-12-12 09:00:00')],
        ]);
        $this->assertTrue($this->bloque($this->listado(), $lead)['sin_ver']);

        /* Con `antes_de` (paginando hacia atrás) el cursor no se mueve. */
        $primera = $this->pedir_como_admin($this->lucas, 'GET', $this->ruta_conversacion($lead->id), ['limite' => 1]);
        $primera->assertStatus(200);
        $cursor = $primera->json('antes_de');
        $this->assertNotEmpty($cursor);
        DB::table('whatsapp_personal_chats')->where('chat_telefono', $lead->telefono)->update(['leido_hasta' => null]);
        $this->pedir_como_admin($this->lucas, 'GET', $this->ruta_conversacion($lead->id), ['limite' => 1, 'antes_de' => $cursor])->assertStatus(200);
        $this->assertNull(DB::table('whatsapp_personal_chats')->where('chat_telefono', $lead->telefono)->value('leido_hasta'));
        $this->assertTrue($this->bloque($this->listado(), $lead)['sin_ver']);

        /* Sin `antes_de` (Lucas abrió la conversación) queda leído. */
        $this->pedir_como_admin($this->lucas, 'GET', $this->ruta_conversacion($lead->id))->assertStatus(200);
        $this->assertNotNull(DB::table('whatsapp_personal_chats')->where('chat_telefono', $lead->telefono)->value('leido_hasta'));
        $despues = $this->listado();
        $this->assertFalse($this->bloque($despues, $lead)['sin_ver']);
        $this->assertSame(0, $despues->json('pestanas_sin_ver.nuevos'));
    }
}
