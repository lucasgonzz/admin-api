<?php

namespace Tests\Feature\DiagnosticoWhatsapp;

use App\Models\LeadCuestionario;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Correcciones de la ronda 2 de la misión diagnostico-whatsapp-auto (admin-api, hallazgos F1 a F4 de `.mision/HALLAZGOS-RONDA-2.md`).
 *
 * Son tests NUEVOS: no tocan los de aceptación del commit 6878c316.
 *
 *  - F1: `sugerencia` de la conversación es la MÁS RECIENTE de todas; si no está `lista` o `fallida`, es `null`.
 *  - F2: los envíos `admin` a la cola de WhatsApp Web (y «volver a programar») respetan la franja 08:30–21:30 de Argentina.
 *  - F3: la cola web es idempotente por `op` y sólo encola lo que la Cloud API todavía no mandó.
 *  - F4: tope de 1200 caracteres en total para lo que sale por WhatsApp Web.
 */
class Ronda2ConversacionTest extends BaseDeDiagnosticoWhatsapp
{
    /** Teléfono de un diagnóstico cuya ventana de 24 h está cerrada. */
    const TEL_CERRADA = '+5493415558801';

    /**
     * Crea un diagnóstico con la ventana de 24 h cerrada (último entrante de hace 5 días).
     *
     * @param string $telefono Teléfono del diagnóstico.
     *
     * @return LeadCuestionario
     */
    private function cuestionario_con_ventana_cerrada(string $telefono = self::TEL_CERRADA): LeadCuestionario
    {
        $cuestionario = $this->crear_cuestionario(['telefono' => $telefono]);
        $this->sembrar_mensaje(['chat_telefono' => $telefono, 'direccion' => 'in', 'cuerpo' => 'Hola, hace rato', 'sent_at' => Carbon::now()->subDays(5)]);

        return $cuestionario;
    }

    /**
     * `POST conversacion/enviar` como Lucas.
     *
     * @param LeadCuestionario     $cuestionario El diagnóstico.
     * @param array<string, mixed> $cuerpo       Cuerpo del pedido.
     *
     * @return \Illuminate\Testing\TestResponse
     */
    private function enviar_texto_como_lucas(LeadCuestionario $cuestionario, array $cuerpo)
    {
        return $this->pedir_como_admin($this->lucas, 'POST', $this->ruta_conversacion((int) $cuestionario->id, '/enviar'), $cuerpo);
    }

    /**
     * `GET conversacion` como Lucas.
     *
     * @param LeadCuestionario $cuestionario El diagnóstico.
     *
     * @return \Illuminate\Testing\TestResponse
     */
    private function leer_conversacion(LeadCuestionario $cuestionario)
    {
        return $this->pedir_como_admin($this->lucas, 'GET', $this->ruta_conversacion((int) $cuestionario->id));
    }

    // ---------------------------------------------------------------------------------------------
    // F1: la sugerencia es la más reciente de todas
    // ---------------------------------------------------------------------------------------------

    /**
     * F1: una sugerencia `fallida` vieja no reaparece cuando una `lista` más nueva ya se envió o se descartó: `sugerencia` es la más reciente de
     * todas y sólo se manda si está `lista` o `fallida`.
     *
     * @return void
     */
    public function test_f1_la_sugerencia_mas_reciente_manda(): void
    {
        $cuestionario = $this->crear_cuestionario(['telefono' => '+5493415558811']);
        $base         = ['lead_cuestionario_id' => $cuestionario->id, 'chat_telefono' => '+5493415558811'];

        $fallida = $this->sembrar_sugerencia($base + ['estado' => 'fallida', 'error' => 'ia_no_disponible']);
        $this->assertSame($fallida, (int) $this->leer_conversacion($cuestionario)->json('sugerencia.id'), 'Sola, la fallida se muestra.');

        $lista = $this->sembrar_sugerencia($base + ['estado' => 'lista']);
        $this->assertSame($lista, (int) $this->leer_conversacion($cuestionario)->json('sugerencia.id'), 'La lista más nueva gana.');

        DB::table('diagnostico_sugerencias')->where('id', $lista)->update(['estado' => 'enviada']);
        $this->assertNull($this->leer_conversacion($cuestionario)->json('sugerencia'), 'Enviada la lista, la fallida vieja NO reaparece.');

        DB::table('diagnostico_sugerencias')->where('id', $lista)->update(['estado' => 'descartada']);
        $this->assertNull($this->leer_conversacion($cuestionario)->json('sugerencia'), 'Descartada la lista, la fallida vieja NO reaparece.');

        DB::table('diagnostico_sugerencias')->where('id', $lista)->update(['estado' => 'reemplazada']);
        $this->assertNull($this->leer_conversacion($cuestionario)->json('sugerencia'), 'Reemplazada, tampoco.');

        $generando = $this->sembrar_sugerencia($base + ['estado' => 'generando']);
        $this->assertNull($this->leer_conversacion($cuestionario)->json('sugerencia'), 'Si la más reciente se está generando, no hay nada para mostrar.');

        DB::table('diagnostico_sugerencias')->where('id', $generando)->update(['estado' => 'fallida', 'error' => 'ia_no_disponible']);
        $this->assertSame($generando, (int) $this->leer_conversacion($cuestionario)->json('sugerencia.id'), 'La fallida más reciente sí se muestra.');
    }

    // ---------------------------------------------------------------------------------------------
    // F2: franja horaria de los envíos manuales por WhatsApp Web
    // ---------------------------------------------------------------------------------------------

    /**
     * F2: a las 22:30 el envío queda para mañana a las 08:30 y vence 6 horas después (14:30); a las 03:00, para hoy a las 08:30; a las 15:00 sale ya. La
     * respuesta 202 y el GET traen ese `programado_para`, y el worker no lo reclama antes de tiempo.
     *
     * @return void
     */
    public function test_f2_envio_manual_respeta_la_franja(): void
    {
        $casos = [
            ['2026-12-12 22:30:00', '2026-12-13 08:30:00', '2026-12-13 14:30:00'],
            ['2026-12-12 03:00:00', '2026-12-12 08:30:00', '2026-12-12 14:30:00'],
            ['2026-12-12 15:00:00', '2026-12-12 15:00:00', '2026-12-12 21:00:00'],
            ['2026-12-12 08:30:00', '2026-12-12 08:30:00', '2026-12-12 14:30:00'],
            ['2026-12-12 21:30:00', '2026-12-12 21:30:00', '2026-12-13 03:30:00'],
            ['2026-12-12 21:30:30', '2026-12-13 08:30:00', '2026-12-13 14:30:00'],
        ];

        foreach ($casos as $indice => $caso) {
            $this->fijar_ahora('2026-12-12 10:00:00');
            $telefono     = '+54934155588' . (20 + $indice);
            $cuestionario = $this->cuestionario_con_ventana_cerrada($telefono);
            $this->fijar_ahora($caso[0]);

            $respuesta = $this->enviar_texto_como_lucas($cuestionario, ['burbujas' => ['Hola, te escribo'], 'op' => 'op-franja-000' . $indice]);

            $respuesta->assertStatus(202);
            $fila = DB::table('whatsapp_web_envios')->where('id', $respuesta->json('envio.id'))->first();
            $this->assertSame($caso[1], $this->momento_de($fila->programado_para)->format('Y-m-d H:i:s'), 'programado_para a las ' . $caso[0]);
            $this->assertSame($caso[2], $this->momento_de($fila->vence_at)->format('Y-m-d H:i:s'), 'vence_at a las ' . $caso[0]);
            $this->assertSame($caso[1], $this->momento_de($respuesta->json('envio.programado_para'))->setTimezone(self::ZONA)->format('Y-m-d H:i:s'), 'La respuesta 202 trae la hora real.');

            $leido = $this->leer_conversacion($cuestionario)->json('envios_web.0.programado_para');
            $this->assertSame($caso[1], $this->momento_de($leido)->setTimezone(self::ZONA)->format('Y-m-d H:i:s'), 'El GET trae la misma hora.');
        }
    }

    /**
     * F2: de noche el worker no reclama el envío manual hasta que abre la franja.
     *
     * @return void
     */
    public function test_f2_el_worker_no_lo_reclama_de_noche(): void
    {
        $cuestionario = $this->cuestionario_con_ventana_cerrada();
        $this->fijar_ahora('2026-12-12 22:30:00');
        $this->enviar_texto_como_lucas($cuestionario, ['burbujas' => ['Hola'], 'op' => 'op-noche-00001'])->assertStatus(202);

        $this->fijar_ahora('2026-12-12 23:30:00');
        $this->assertNull($this->como_worker('POST', 'whatsapp-web-envios/reclamar', ['worker' => 'lucas-pc'])->json('envio'));

        $this->fijar_ahora('2026-12-13 08:31:00');
        $this->assertIsArray($this->como_worker('POST', 'whatsapp-web-envios/reclamar', ['worker' => 'lucas-pc'])->json('envio'));
    }

    /**
     * F2: «volver a programar» de noche también espera la apertura (mañana 08:30, vigente hasta las 14:30); dentro de la franja sale en 1 minuto.
     *
     * @return void
     */
    public function test_f2_reprogramar_respeta_la_franja(): void
    {
        $cuestionario = $this->cuestionario_con_ventana_cerrada();
        $id           = (int) $cuestionario->id;

        $this->fijar_ahora('2026-12-12 22:30:00');
        $envio = $this->sembrar_envio([
            'origen'               => 'admin',
            'lead_cuestionario_id' => $id,
            'chat_telefono'        => self::TEL_CERRADA,
            'estado'               => 'vencido',
            'programado_para'      => Carbon::now()->subHours(7),
            'vence_at'             => Carbon::now()->subHour(),
        ]);

        $respuesta = $this->pedir_como_admin($this->lucas, 'POST', '/api/admin/cuestionarios/' . $id . '/envios-web/' . $envio . '/reprogramar');
        $respuesta->assertStatus(200);
        $fila = DB::table('whatsapp_web_envios')->where('id', $envio)->first();
        $this->assertSame('2026-12-13 08:30:00', $this->momento_de($fila->programado_para)->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-13 14:30:00', $this->momento_de($fila->vence_at)->format('Y-m-d H:i:s'));

        /* Dentro de la franja: 1 minuto después, 6 horas de vigencia. */
        $this->fijar_ahora('2026-12-13 15:00:00');
        DB::table('whatsapp_web_envios')->where('id', $envio)->update(['estado' => 'fallo']);
        $this->pedir_como_admin($this->lucas, 'POST', '/api/admin/cuestionarios/' . $id . '/envios-web/' . $envio . '/reprogramar')->assertStatus(200);
        $fila = DB::table('whatsapp_web_envios')->where('id', $envio)->first();
        $this->assertSame('2026-12-13 15:01:00', $this->momento_de($fila->programado_para)->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-13 21:01:00', $this->momento_de($fila->vence_at)->format('Y-m-d H:i:s'));
    }

    // ---------------------------------------------------------------------------------------------
    // F3: idempotencia por `op` en la cola web
    // ---------------------------------------------------------------------------------------------

    /**
     * F3: repetir el pedido con la misma `op` devuelve el MISMO envío (202) y no crea otro, aunque el primero ya haya terminado y aunque cambie el texto.
     *
     * @return void
     */
    public function test_f3_misma_op_devuelve_el_mismo_envio(): void
    {
        $cuestionario = $this->cuestionario_con_ventana_cerrada();

        $primero = $this->enviar_texto_como_lucas($cuestionario, ['burbujas' => ['Hola', 'Soy Lucas'], 'op' => 'op-idem-00001']);
        $primero->assertStatus(202);
        $id = (int) $primero->json('envio.id');
        $this->assertSame('op-idem-00001', DB::table('whatsapp_web_envios')->where('id', $id)->value('op'), 'La op queda guardada en el envío.');

        foreach (['programado', 'enviado', 'vencido', 'cancelado', 'incierto'] as $estado) {
            DB::table('whatsapp_web_envios')->where('id', $id)->update(['estado' => $estado]);

            $repetido = $this->enviar_texto_como_lucas($cuestionario, ['burbujas' => ['Hola', 'Soy Lucas'], 'op' => 'op-idem-00001']);
            $repetido->assertStatus(202);
            $this->assertSame($id, (int) $repetido->json('envio.id'), 'Mismo envío con estado ' . $estado);
            $this->assertSame($estado, $repetido->json('envio.estado'));
        }

        $this->assertSame(1, DB::table('whatsapp_web_envios')->where('lead_cuestionario_id', $cuestionario->id)->count());

        /* Otra op es otro envío. */
        $otro = $this->enviar_texto_como_lucas($cuestionario, ['burbujas' => ['Hola', 'Soy Lucas'], 'op' => 'op-idem-00002']);
        $otro->assertStatus(202);
        $this->assertNotSame($id, (int) $otro->json('envio.id'));
    }

    /**
     * F3: si la misma `op` ya mandó burbujas por la Cloud API (la ventana se cerró en el medio), a la cola van SÓLO las que no salieron.
     *
     * @return void
     */
    public function test_f3_solo_se_encolan_las_burbujas_que_no_salieron(): void
    {
        $cuestionario = $this->cuestionario_con_ventana_cerrada();

        foreach ([1 => 'enviado', 3 => 'entregado'] as $n => $estado) {
            $this->sembrar_mensaje([
                'chat_telefono' => self::TEL_CERRADA,
                'direccion'     => 'out',
                'origen'        => 'cloud_api',
                'cuerpo'        => 'burbuja ' . $n,
                'estado'        => $estado,
                'op_id'         => 'op-parcial-0001:' . $n,
                'sent_at'       => Carbon::now()->subMinutes(2),
            ]);
        }
        /* La 2 quedó fallida: no salió, tiene que ir a la cola. */
        $this->sembrar_mensaje([
            'chat_telefono' => self::TEL_CERRADA, 'direccion' => 'out', 'origen' => 'cloud_api', 'cuerpo' => 'burbuja 2', 'estado' => 'fallido',
            'op_id' => 'op-parcial-0001:2', 'sent_at' => Carbon::now()->subMinutes(2),
        ]);

        $respuesta = $this->enviar_texto_como_lucas($cuestionario, ['burbujas' => ['burbuja 1', 'burbuja 2', 'burbuja 3', 'burbuja 4'], 'op' => 'op-parcial-0001']);

        $respuesta->assertStatus(202);
        $this->assertSame(['burbuja 2', 'burbuja 4'], $respuesta->json('envio.burbujas'));
        $this->assertSame(['burbuja 2', 'burbuja 4'], json_decode((string) DB::table('whatsapp_web_envios')->where('id', $respuesta->json('envio.id'))->value('burbujas'), true));
    }

    /**
     * F3: si la misma `op` ya mandó TODAS las burbujas por la Cloud API, no se encola nada: 200 `cloud_api` y ninguna fila en la cola.
     *
     * @return void
     */
    public function test_f3_si_ya_salieron_todas_no_se_encola_nada(): void
    {
        $cuestionario = $this->cuestionario_con_ventana_cerrada();

        foreach ([1, 2] as $n) {
            $this->sembrar_mensaje([
                'chat_telefono' => self::TEL_CERRADA, 'direccion' => 'out', 'origen' => 'cloud_api', 'cuerpo' => 'burbuja ' . $n, 'estado' => 'leido',
                'op_id' => 'op-completa-001:' . $n, 'sent_at' => Carbon::now()->subMinutes(2),
            ]);
        }

        $respuesta = $this->enviar_texto_como_lucas($cuestionario, ['burbujas' => ['burbuja 1', 'burbuja 2'], 'op' => 'op-completa-001']);

        $respuesta->assertStatus(200);
        $this->assertSame('cloud_api', $respuesta->json('canal'));
        $this->assertCount(2, $respuesta->json('enviados'));
        $this->assertSame(0, DB::table('whatsapp_web_envios')->where('lead_cuestionario_id', $cuestionario->id)->count());
    }

    // ---------------------------------------------------------------------------------------------
    // F4: tope de largo para WhatsApp Web
    // ---------------------------------------------------------------------------------------------

    /**
     * F4: lo que va a la cola web no puede pasar de 1200 caracteres en total: 422 `demasiado_largo_para_whatsapp_web` con el mensaje del contrato y sin
     * crear nada; 1200 justos pasan. Con la ventana abierta (Cloud API) el tope no aplica.
     *
     * @return void
     */
    public function test_f4_tope_de_1200_caracteres_para_la_cola_web(): void
    {
        $cuestionario = $this->cuestionario_con_ventana_cerrada();

        $largo = $this->enviar_texto_como_lucas($cuestionario, ['burbujas' => [str_repeat('a', 600), str_repeat('b', 601)], 'op' => 'op-largo-00001']);
        $largo->assertStatus(422);
        $this->assertSame('demasiado_largo_para_whatsapp_web', $largo->json('code'));
        $this->assertSame('Con la ventana cerrada el mensaje sale por WhatsApp Web y tiene que tener hasta 1200 caracteres en total. Acortalo o esperá a que el cliente escriba.', $largo->json('message'));
        $this->assertSame(0, DB::table('whatsapp_web_envios')->where('lead_cuestionario_id', $cuestionario->id)->count());

        /* Cuenta caracteres, no bytes: 1200 «ñ» entran. */
        $justo = $this->enviar_texto_como_lucas($cuestionario, ['burbujas' => [str_repeat('ñ', 600), str_repeat('é', 600)], 'op' => 'op-largo-00002']);
        $justo->assertStatus(202);

        /* Con la ventana abierta sale por la Cloud API y el tope no corre. */
        $abierta = $this->crear_cuestionario(['telefono' => '+5493415558890']);
        $this->abrir_ventana('+5493415558890');
        $this->fakear_http($this->stub_de_kapso_ok());
        $this->enviar_texto_como_lucas($abierta, ['burbujas' => [str_repeat('c', 700), str_repeat('d', 700)], 'op' => 'op-largo-00003'])->assertStatus(200);
    }
}
