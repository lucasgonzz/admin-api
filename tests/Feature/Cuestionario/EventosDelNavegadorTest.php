<?php

namespace Tests\Feature\Cuestionario;

use App\Models\Lead;
use App\Models\LeadMessage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Los eventos del navegador del diagnóstico (misión diagnostico-sin-perdidas, 20/12/2026; PLAN §2.B6, contrato C3 y criterio CA20).
 *
 * La página manda, sin esperar respuesta, qué le pasó a la persona (`validacion`, `envio_fallido`, `reintento_ok`, `borrador_restaurado`) a
 * `POST api/landing/diagnostico/eventos` con `Content-Type: text/plain` (así el navegador no hace preflight). El servidor lo deja en la bitácora
 * `diagnostico.log`, SIN datos personales (sólo tipo, campo, motivo, estado, intento y el id del envío), contesta siempre 204 y no escribe en la base.
 *
 * 🔴 Hoy están EN ROJO: la ruta no existe (404).
 */
class EventosDelNavegadorTest extends BaseDelCuestionario
{
    /** @var string Ruta del archivo temporal donde escribe el canal `diagnostico` en esta prueba. */
    private $ruta_de_la_bitacora = '';

    /**
     * Apunta el canal `diagnostico` a un archivo temporal (sin tocar su driver ni su nivel).
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->ruta_de_la_bitacora = (string) tempnam(sys_get_temp_dir(), 'bitacora_eventos_');
        config(['logging.channels.diagnostico.path' => $this->ruta_de_la_bitacora]);
        Log::forgetChannel('diagnostico');
    }

    /**
     * Borra el archivo temporal de la bitácora.
     *
     * @return void
     */
    protected function tearDown(): void
    {
        if ($this->ruta_de_la_bitacora !== '' && is_file($this->ruta_de_la_bitacora)) {
            @unlink($this->ruta_de_la_bitacora);
        }

        parent::tearDown();
    }

    /**
     * Manda un evento como lo hace el navegador: el cuerpo es texto JSON con `Content-Type: text/plain`.
     *
     * @param string $cuerpo Lo que viaja en el body (JSON válido o basura).
     *
     * @return \Illuminate\Testing\TestResponse
     */
    private function mandar_evento(string $cuerpo)
    {
        return $this->call('POST', '/api/landing/diagnostico/eventos', [], [], [], [
            'CONTENT_TYPE'    => 'text/plain',
            'HTTP_USER_AGENT' => self::USER_AGENT,
            'HTTP_ACCEPT'     => 'application/json',
        ], $cuerpo);
    }

    /**
     * Todo lo que quedó en la bitácora `diagnostico` en esta prueba.
     *
     * @return string
     */
    private function bitacora(): string
    {
        return (string) file_get_contents($this->ruta_de_la_bitacora);
    }

    /**
     * Cuenta lo que no puede cambiar con un evento: la base.
     *
     * @return array<string, int>
     */
    private function foto(): array
    {
        return [
            'cuestionarios' => $this->cantidad_de_cuestionarios(),
            'leads'         => Lead::query()->count(),
            'mensajes'      => LeadMessage::query()->count(),
            'envios'        => (int) DB::table('whatsapp_web_envios')->count(),
        ];
    }

    /**
     * CA20. Un evento válido da 204 sin cuerpo y deja en la bitácora su tipo, campo y motivo; lo que no está en la lista (`nombre`, un valor) se descarta.
     *
     * @return void
     */
    public function test_evento_valido_se_anota_sin_datos_personales(): void
    {
        $envio_id = '7b0f6c1e-2d3a-4f5b-8c9d-0e1f2a3b4c5d';
        $respuesta = $this->mandar_evento(json_encode([
            'tipo'     => 'validacion',
            'campo'    => 'whatsapp',
            'motivo'   => 'sin_codigo_de_area',
            'status'   => 0,
            'intento'  => 2,
            'envio_id' => $envio_id,
            'nombre'   => 'Raúl Benítez',
            'valor'    => '15 685 4887',
        ]));

        $respuesta->assertStatus(204);
        $this->assertSame('', (string) $respuesta->getContent(), 'El 204 va sin cuerpo.');

        $bitacora = $this->bitacora();
        $this->assertStringContainsString('validacion', $bitacora);
        $this->assertStringContainsString('whatsapp', $bitacora);
        $this->assertStringContainsString('sin_codigo_de_area', $bitacora);
        $this->assertStringContainsString($envio_id, $bitacora);
        $this->assertStringNotContainsString('Benítez', $bitacora, 'No se guarda el nombre.');
        $this->assertStringNotContainsString('685 4887', $bitacora, 'No se guarda lo que tipeó la persona.');
    }

    /**
     * CA20. Un cuerpo que no es JSON, o con un tipo que no existe, da igual 204 (la página no tiene nada que hacer con un error) y queda `evento_invalido`.
     *
     * @return void
     */
    public function test_cuerpo_basura_da_204(): void
    {
        $this->mandar_evento('esto no es un json {{{')->assertStatus(204);
        $this->assertStringContainsString('evento_invalido', $this->bitacora());

        $segundo_archivo = (string) file_get_contents($this->ruta_de_la_bitacora);
        $this->mandar_evento(json_encode(['tipo' => 'tipo_que_no_existe', 'campo' => 'whatsapp']))->assertStatus(204);
        $this->assertGreaterThan(strlen($segundo_archivo), strlen($this->bitacora()), 'El tipo desconocido también deja su línea.');

        $this->mandar_evento('')->assertStatus(204);
        $this->mandar_evento('[1,2,3]')->assertStatus(204);
    }

    /**
     * Ronda 2. Un cuerpo de más de 4096 bytes se descarta (204 y `evento_invalido`) sin decodificarlo, aunque sea un JSON válido.
     *
     * @return void
     */
    public function test_cuerpo_de_mas_de_4096_bytes_se_descarta(): void
    {
        $grande = json_encode(['tipo' => 'validacion', 'campo' => 'whatsapp', 'relleno' => str_repeat('x', 5000)]);
        $this->assertGreaterThan(4096, strlen($grande));

        $this->mandar_evento($grande)->assertStatus(204);

        $bitacora = $this->bitacora();
        $this->assertStringContainsString('evento_invalido', $bitacora);
        $this->assertStringNotContainsString('evento_navegador', $bitacora);
    }

    /**
     * CA20. 30 por minuto por IP: el 31º es un 429.
     *
     * @return void
     */
    public function test_tope_por_minuto(): void
    {
        $evento = json_encode(['tipo' => 'validacion', 'campo' => 'nombre', 'motivo' => 'vacio']);

        for ($i = 1; $i <= 30; $i++) {
            $this->mandar_evento($evento)->assertStatus(204);
        }

        $this->mandar_evento($evento)->assertStatus(429);
    }

    /**
     * CA20. Un evento no escribe en la base: ni cuestionarios, ni leads, ni mensajes, ni envíos.
     *
     * @return void
     */
    public function test_no_escribe_en_la_base(): void
    {
        $antes = $this->foto();

        $this->mandar_evento(json_encode(['tipo' => 'envio_fallido', 'status' => 503, 'intento' => 3]))->assertStatus(204);
        $this->mandar_evento(json_encode(['tipo' => 'reintento_ok', 'intento' => 2]))->assertStatus(204);
        $this->mandar_evento(json_encode(['tipo' => 'borrador_restaurado']))->assertStatus(204);
        $this->mandar_evento('basura')->assertStatus(204);

        $this->assertSame($antes, $this->foto());
        $this->assertStringContainsString('envio_fallido', $this->bitacora());
    }
}
