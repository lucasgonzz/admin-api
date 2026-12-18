<?php

namespace Tests\Feature\DiagnosticoEmbudoPropio;

use Illuminate\Support\Carbon;

/**
 * Ronda 2 de U6 (misión diagnostico-embudo-propio): el autor de lo que sale por la cola de WhatsApp Web depende del `origen` del envío.
 *
 * La cola `WhatsappWebEnvio` la usan el programa (`primer_contacto`, `confirmacion_reunion`) y Lucas desde el panel con la ventana de 24 h cerrada
 * (`origen = admin`). Lo que mandó Lucas por esa vía tiene que salir `autor = lucas`; lo automático sigue `programa`.
 */
class Ronda2DeU6Test extends BaseDeLosAudiosDelDiagnostico
{
    /** Clave de ingesta de Claude usada en los pedidos. */
    const CLAVE = 'clave-de-prueba-u6-r2';

    /** Teléfono del diagnóstico. */
    const TEL = '+5493415550201';

    /**
     * Los mensajes de salida del diagnóstico por id de fila, tal como los devuelve la ruta.
     *
     * @param int $cuestionario_id Id del diagnóstico.
     *
     * @return array<int, array<string, mixed>>
     */
    private function mensajes_de(int $cuestionario_id): array
    {
        config(['services.claude_task_ingest.key' => self::CLAVE]);
        $this->app['auth']->forgetGuards();
        $this->flushHeaders();

        $respuesta = $this->withHeaders(['X-Claude-Task-Key' => self::CLAVE])
            ->json('GET', '/api/claude/diagnosticos/conversaciones?id=' . $cuestionario_id);
        $respuesta->assertStatus(200);

        $mapa = [];
        foreach ((array) $respuesta->json('diagnosticos') as $diagnostico) {
            foreach ((array) $diagnostico['mensajes'] as $mensaje) {
                $mapa[(int) $mensaje['id']] = $mensaje;
            }
        }

        return $mapa;
    }

    /**
     * Un envío `admin` enviado sale `lucas`; el `primer_contacto` sigue `programa`.
     *
     * @return void
     */
    public function test_envio_de_origen_admin_sale_como_lucas_y_el_automatico_como_programa(): void
    {
        $cuestionario = $this->crear_cuestionario(['telefono' => self::TEL]);

        $automatico = $this->sembrar_mensaje([
            'chat_telefono' => self::TEL, 'direccion' => 'out', 'origen' => 'business_app', 'estado' => 'enviado',
            'cuerpo' => 'Hola Marta! Cómo estás', 'sent_at' => Carbon::now()->subHours(5),
        ]);
        $this->sembrar_envio([
            'lead_cuestionario_id' => $cuestionario->id, 'chat_telefono' => self::TEL, 'origen' => 'primer_contacto', 'estado' => 'enviado',
            'burbujas' => ['Hola Marta! Cómo estás'], 'burbujas_enviadas' => 1,
        ]);

        $de_lucas = $this->sembrar_mensaje([
            'chat_telefono' => self::TEL, 'direccion' => 'out', 'origen' => 'business_app', 'estado' => 'enviado',
            'cuerpo' => 'Te paso el link para agendar', 'sent_at' => Carbon::now()->subHours(2),
        ]);
        $this->sembrar_envio([
            'lead_cuestionario_id' => $cuestionario->id, 'chat_telefono' => self::TEL, 'origen' => 'admin', 'estado' => 'enviado',
            'burbujas' => ['Te paso el link para agendar'], 'burbujas_enviadas' => 1,
        ]);

        $mensajes = $this->mensajes_de((int) $cuestionario->id);

        $this->assertSame('programa', $mensajes[$automatico]['autor'], 'El primer contacto automático sigue saliendo como programa.');
        $this->assertSame('lucas', $mensajes[$de_lucas]['autor'], 'Lo que Lucas mandó por la cola con origen admin sale como lucas.');
    }
}
