<?php

namespace Tests\Feature\Cuestionario;

use App\Models\Lead;
use App\Models\LeadCuestionario;
use App\Models\LeadMessage;
use App\Services\Cuestionario\CuestionarioPresenter;
use App\Services\Diagnostico\DiagnosticoSeguimientoService;
use App\Services\LeadAtribucionService;
use App\Services\MetaConversionesService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Feature\DiagnosticoWhatsapp\BaseDeDiagnosticoWhatsapp;

/**
 * El comando `diagnostico:ficha-manual` (misión diagnostico-sin-perdidas, 20/12/2026; PLAN §2.C y criterios CA21 a CA25).
 *
 * Un lead escribió «Hola, completé el diagnóstico de ComercioCity» pero su envío nunca se guardó. El comando le crea la ficha en Diagnósticos dándola por
 * calificada (sin respuestas, sin avisarle a Meta y sin el primer contacto automático) y le manda el primer mensaje que redactó Lucas por la conversación
 * humana: la Cloud API con la ventana de 24 h abierta, y si no la cola de WhatsApp Web con origen `admin`.
 *
 * Sin `--ejecutar` es una SIMULACIÓN: imprime lo que haría y no escribe ni manda nada. Salidas: 0 todo bien, 1 algo inválido (no escribe), 2 la ficha quedó
 * pero el mensaje no salió.
 *
 * 🔴 Hoy están EN ROJO: el comando no existe.
 */
class FichaManualComandoTest extends BaseDeDiagnosticoWhatsapp
{
    /** El teléfono del caso real, como lo tipeó quien pidió la ficha. */
    const TELEFONO_DE_ENTRADA = '+54 9 3416 85-4887';

    /** El mismo teléfono, canónico. */
    const TELEFONO_CANONICO = '+5493416854887';

    /** @var array<int, string> Archivos temporales creados por la prueba. */
    private $temporales = [];

    /**
     * Borra los archivos temporales de los mensajes.
     *
     * @return void
     */
    protected function tearDown(): void
    {
        foreach ($this->temporales as $ruta) {
            if (is_file($ruta)) {
                @unlink($ruta);
            }
        }

        parent::tearDown();
    }

    /**
     * Deja un archivo temporal con ese contenido y devuelve su ruta.
     *
     * @param string $contenido
     *
     * @return string
     */
    private function archivo(string $contenido): string
    {
        $ruta = (string) tempnam(sys_get_temp_dir(), 'ficha_manual_');
        file_put_contents($ruta, $contenido);
        $this->temporales[] = $ruta;

        return $ruta;
    }

    /**
     * El mensaje válido de dos burbujas que usan casi todas las pruebas.
     *
     * @return string Contenido del archivo del mensaje (burbujas separadas por una línea `---`).
     */
    private function mensaje_valido(): string
    {
        return "Hola, soy Martín de ComercioCity. Vi que completaste el diagnóstico de la web, pero la verdad es que no se nos guardaron tus respuestas.\n---\nContame qué negocio tenés y qué estás buscando, así lo vemos con Lucas.\n";
    }

    /**
     * Una referencia de atribución real (la que emite la landing al tocar el botón de WhatsApp).
     *
     * @return string Los 32 hex de la referencia.
     */
    private function referencia(): string
    {
        $emitida = app(LeadAtribucionService::class)->emitir([
            'utm_source'   => 'facebook',
            'utm_campaign' => 'diagnostico-diciembre',
            'campaign_id'  => '120200000001',
        ]);

        return (string) $emitida['reference'];
    }

    /**
     * Corre el comando y devuelve su salida y su código.
     *
     * @param array<string, mixed> $opciones Argumentos y opciones de Artisan (el WhatsApp se agrega solo).
     * @param bool                 $ejecutar true agrega `--ejecutar`.
     *
     * @return array{codigo: int, salida: string}
     */
    private function correr(array $opciones = [], bool $ejecutar = true): array
    {
        $parametros = array_merge(['whatsapp' => self::TELEFONO_DE_ENTRADA, '--resultado' => 'calificado'], $opciones);
        if ($ejecutar) {
            $parametros['--ejecutar'] = true;
        }

        $codigo = Artisan::call('diagnostico:ficha-manual', $parametros);

        return ['codigo' => $codigo, 'salida' => Artisan::output()];
    }

    /**
     * Las cuentas que no pueden cambiar en una simulación o en un rechazo.
     *
     * @return array<string, int>
     */
    private function foto(): array
    {
        return [
            'leads'          => (int) DB::table('leads')->count(),
            'cuestionarios'  => (int) DB::table('lead_cuestionarios')->count(),
            'mensajes'       => (int) DB::table('lead_messages')->count(),
            'envios'         => (int) DB::table('whatsapp_web_envios')->count(),
            'eventos_meta'   => (int) DB::table('lead_eventos_meta')->count(),
            'personales'     => (int) DB::table('whatsapp_personal_messages')->count(),
        ];
    }

    /**
     * La ficha manual del caso (una sola), o null.
     *
     * @return \stdClass|null
     */
    private function ficha()
    {
        return DB::table('lead_cuestionarios')->where('telefono', self::TELEFONO_CANONICO)->orderBy('id', 'desc')->first();
    }

    /**
     * CA21. Sin `--ejecutar` el comando es una simulación: imprime `SIMULACION FICHA_MANUAL` y `SIMULACION MENSAJE` y la base queda exactamente igual.
     *
     * @return void
     */
    public function test_simulacion_no_escribe(): void
    {
        $antes = $this->foto();

        $resultado = $this->correr([
            '--referencia'    => $this->referencia(),
            '--mensaje-file'  => $this->archivo($this->mensaje_valido()),
            '--nombre'        => 'Lead del 4887',
        ], false);

        $this->assertSame(0, $resultado['codigo'], $resultado['salida']);
        $this->assertStringContainsString('SIMULACION FICHA_MANUAL', $resultado['salida']);
        $this->assertStringContainsString('SIMULACION MENSAJE', $resultado['salida']);
        $this->assertSame($antes, $this->foto(), 'La simulación no escribe nada.');
    }

    /**
     * CA22. Con `--ejecutar`: un lead calificado `whatsapp_personal` (sin auto-respuesta de Martín, fuera del embudo con la marca del diagnóstico), una ficha
     * `manual` calificada con las respuestas `{"_sin_respuestas":"ficha_manual"}` y la atribución de la referencia, un evento de sistema en el hilo, NINGÚN
     * evento de Meta (tampoco después de conciliar) y ningún primer contacto automático.
     *
     * @return void
     */
    public function test_ejecutar_crea_ficha_calificada_sin_meta(): void
    {
        $resultado = $this->correr(['--referencia' => $this->referencia()]);

        $this->assertSame(0, $resultado['codigo'], $resultado['salida']);
        $this->assertStringContainsString('FICHA_MANUAL lead_id=', $resultado['salida']);
        $this->assertStringContainsString('resultado=calificado', $resultado['salida']);
        $this->assertStringContainsString('atribucion=si', $resultado['salida']);

        $lead = Lead::query()->where('phone', self::TELEFONO_CANONICO)->first();
        $this->assertNotNull($lead, 'Se crea el lead con el teléfono canónico.');
        $this->assertSame(1, Lead::query()->where('phone', self::TELEFONO_CANONICO)->count());
        $this->assertSame('whatsapp_personal', (string) $lead->origen);
        $this->assertSame('calificado', (string) $lead->status);
        $this->assertFalse((bool) $lead->claude_auto_reply, 'Lo atiende Lucas: sin auto-respuesta de Martín.');
        $this->assertSame('diagnostico_web', (string) $lead->fuera_del_embudo_motivo);

        $fila = $this->ficha();
        $this->assertNotNull($fila);
        $this->assertSame(1, (int) DB::table('lead_cuestionarios')->where('telefono', self::TELEFONO_CANONICO)->count());
        $this->assertSame('manual', $fila->version);
        $this->assertSame('calificado', $fila->resultado);
        $this->assertSame((int) $lead->id, (int) $fila->lead_id);
        $this->assertSame(['_sin_respuestas' => 'ficha_manual'], json_decode((string) $fila->respuestas, true));
        $this->assertSame(0, (int) $fila->ensayo);
        $atribucion = (array) json_decode((string) $fila->atribucion, true);
        $this->assertSame('facebook', $atribucion['utm_source']);
        $this->assertSame('120200000001', $atribucion['campaign_id']);

        $this->assertSame(
            1,
            LeadMessage::query()->where('lead_id', (int) $lead->id)->where('sender', 'sistema')->where('content', 'like', 'Ficha cargada a mano%')->count(),
            'Un evento de sistema en el hilo.'
        );

        /* Nada de Meta: ni al crear ni cuando el conciliador recorre los leads. */
        $this->assertSame(0, (int) DB::table('lead_eventos_meta')->where('lead_id', (int) $lead->id)->count());
        app(MetaConversionesService::class)->conciliar();
        $this->assertSame(0, (int) DB::table('lead_eventos_meta')->where('lead_id', (int) $lead->id)->count(), 'El conciliador tampoco le inventa eventos.');

        /* Sin primer contacto automático. */
        $this->assertSame(0, (int) DB::table('whatsapp_web_envios')->where('lead_cuestionario_id', (int) $fila->id)->where('origen', 'primer_contacto')->count());
    }

    /**
     * CA22. Con la ventana de 24 h cerrada el mensaje sale por la cola de WhatsApp Web con origen `admin`: UN envío con las dos burbujas, `programado`, de
     * esta ficha y con `op` `ficha-manual-<uuid>`.
     *
     * @return void
     */
    public function test_mensaje_por_la_cola_con_origen_admin(): void
    {
        $resultado = $this->correr(['--mensaje-file' => $this->archivo($this->mensaje_valido())]);

        $this->assertSame(0, $resultado['codigo'], $resultado['salida']);
        $this->assertStringContainsString('MENSAJE canal=whatsapp_web', $resultado['salida']);

        $fila   = $this->ficha();
        $envios = DB::table('whatsapp_web_envios')->where('chat_telefono', self::TELEFONO_CANONICO)->get();
        $this->assertCount(1, $envios);
        $envio = $envios[0];
        $this->assertSame('admin', $envio->origen);
        $this->assertSame('programado', $envio->estado);
        $this->assertSame((int) $fila->id, (int) $envio->lead_cuestionario_id);
        $this->assertSame('ficha-manual-' . $fila->uuid, $envio->op);
        $this->assertSame((int) $this->lucas->id, (int) $envio->creado_por_admin_id, 'Sale a nombre del admin de la conversación.');
        $this->assertCount(2, json_decode((string) $envio->burbujas, true));
        $this->assertSame(0, (int) DB::table('whatsapp_web_envios')->where('origen', 'primer_contacto')->where('chat_telefono', self::TELEFONO_CANONICO)->count());
    }

    /**
     * CA22. Con el número personal listo y la ventana de 24 h abierta el mensaje sale por la Cloud API (una llamada por burbuja) y no se encola nada.
     *
     * @return void
     */
    public function test_mensaje_por_la_api_con_ventana_abierta(): void
    {
        $this->abrir_ventana(self::TELEFONO_CANONICO);
        $this->fakear_http($this->stub_de_kapso_ok());

        $resultado = $this->correr(['--mensaje-file' => $this->archivo($this->mensaje_valido())]);

        $this->assertSame(0, $resultado['codigo'], $resultado['salida']);
        $this->assertStringContainsString('MENSAJE canal=cloud_api', $resultado['salida']);
        $this->assertCount(2, $this->pedidos_del_personal('/messages'), 'Una llamada a la Cloud API por burbuja.');
        $this->assertSame(0, (int) DB::table('whatsapp_web_envios')->where('chat_telefono', self::TELEFONO_CANONICO)->count(), 'No se encola nada.');
    }

    /**
     * CA23. Correr dos veces con `--ejecutar` (el reintento de un mensaje que no salió) no duplica: sigue habiendo un lead, una ficha y un envío.
     *
     * @return void
     */
    public function test_dos_veces_no_duplica(): void
    {
        $archivo = $this->archivo($this->mensaje_valido());

        $primera = $this->correr(['--mensaje-file' => $archivo]);
        $segunda = $this->correr(['--mensaje-file' => $archivo]);

        $this->assertSame(0, $primera['codigo'], $primera['salida']);
        $this->assertSame(0, $segunda['codigo'], $segunda['salida']);
        $this->assertSame(1, Lead::query()->where('phone', self::TELEFONO_CANONICO)->count());
        $this->assertSame(1, (int) DB::table('lead_cuestionarios')->where('telefono', self::TELEFONO_CANONICO)->count());
        $this->assertSame(1, (int) DB::table('whatsapp_web_envios')->where('chat_telefono', self::TELEFONO_CANONICO)->count(), 'La misma op: un solo envío.');
    }

    /**
     * CA23. Si ese teléfono ya tiene un diagnóstico web de verdad (no una ficha manual), el comando sale con 1, avisa y no escribe nada.
     *
     * @return void
     */
    public function test_con_diagnostico_web_previo_no_escribe(): void
    {
        $this->crear_cuestionario(['telefono' => self::TELEFONO_CANONICO, 'version' => 'v1']);
        $antes = $this->foto();

        $resultado = $this->correr(['--mensaje-file' => $this->archivo($this->mensaje_valido())]);

        $this->assertSame(1, $resultado['codigo'], $resultado['salida']);
        $this->assertStringContainsString('ya tiene un diagnóstico web', $resultado['salida']);
        $this->assertSame($antes, $this->foto());
    }

    /**
     * CA23. Si Lucas ya le escribió por su WhatsApp personal (hay un saliente), la ficha se crea pero el mensaje NO se manda y el código es 2.
     *
     * @return void
     */
    public function test_si_lucas_ya_le_escribio_no_manda(): void
    {
        $this->sembrar_mensaje([
            'chat_telefono' => self::TELEFONO_CANONICO,
            'direccion'     => 'out',
            'origen'        => 'cloud_api',
            'cuerpo'        => 'Hola, ¿cómo estás?',
            'sent_at'       => \Illuminate\Support\Carbon::now()->subHours(3),
        ]);
        $this->fakear_http($this->stub_de_kapso_ok());

        $resultado = $this->correr(['--mensaje-file' => $this->archivo($this->mensaje_valido())]);

        $this->assertSame(2, $resultado['codigo'], $resultado['salida']);
        $this->assertStringContainsString('MENSAJE omitido motivo=omitido_ya_contactado', $resultado['salida']);
        $this->assertNotNull($this->ficha(), 'La ficha queda.');
        $this->assertSame(0, (int) DB::table('whatsapp_web_envios')->where('chat_telefono', self::TELEFONO_CANONICO)->count(), 'No se encola nada.');
        $this->assertCount(0, $this->pedidos_del_personal('/messages'), 'No se le habla a la Cloud API.');
    }

    /**
     * Los mensajes que no cumplen el contrato de las burbujas.
     *
     * @return array<string, array{0: string}>
     */
    public function mensajes_invalidos(): array
    {
        $valida = 'Hola, soy Martín de ComercioCity. Vi que completaste el diagnóstico.';

        return [
            'una burbuja de 281 caracteres' => [$valida . "\n---\n" . str_repeat('a', 281)],
            'cinco burbujas'                => [implode("\n---\n", [$valida, 'dos', 'tres', 'cuatro', 'cinco'])],
            'con signo de apertura ¿'       => [$valida . "\n---\n¿Qué negocio tenés?"],
            'ofreciendo la prueba gratis'   => [$valida . "\n---\nProbá el sistema con la prueba gratis de siete días."],
            'la primera sin Martín'         => ["Hola, soy de ComercioCity. Vi que completaste el diagnóstico.\n---\nContame qué negocio tenés."],
        ];
    }

    /**
     * CA24. Un mensaje que no cumple el contrato (281 caracteres, 5 burbujas, `¿`, «prueba gratis», sin «Martín» en la primera) sale con 1 y no escribe NADA:
     * ni ficha, ni lead, ni envío.
     *
     * @dataProvider mensajes_invalidos
     *
     * @param string $contenido El contenido del archivo del mensaje.
     *
     * @return void
     */
    public function test_mensaje_invalido_no_escribe(string $contenido): void
    {
        $antes = $this->foto();

        $resultado = $this->correr(['--mensaje-file' => $this->archivo($contenido)]);

        $this->assertSame(1, $resultado['codigo'], $resultado['salida']);
        $this->assertSame($antes, $this->foto(), 'Un mensaje inválido no escribe nada.');
    }

    /**
     * CA25. La ficha sin respuestas se lee: el presentador de la ficha y el seguimiento diario de Claude traen el par explicativo
     * `{pregunta: Respuestas, respuesta: No se guardaron: ficha cargada a mano (ficha_manual).}`, sin error, y una fila web normal sigue con sus seis pares.
     *
     * @return void
     */
    public function test_ficha_sin_respuestas_se_lee_en_ficha_y_seguimiento(): void
    {
        $resultado = $this->correr();
        $this->assertSame(0, $resultado['codigo'], $resultado['salida']);

        $esperado = [['pregunta' => 'Respuestas', 'respuesta' => 'No se guardaron: ficha cargada a mano (ficha_manual).']];
        $fila     = LeadCuestionario::query()->where('telefono', self::TELEFONO_CANONICO)->first();
        $this->assertNotNull($fila);

        $this->assertSame($esperado, CuestionarioPresenter::presentar($fila)['respuestas'], 'La ficha del admin.');

        $seguimiento = app(DiagnosticoSeguimientoService::class)->listar((int) $fila->id, 30, 1, 10);
        $this->assertCount(1, $seguimiento['diagnosticos'], 'El diagnóstico manual está abierto para el seguimiento.');
        $this->assertSame($esperado, $seguimiento['diagnosticos'][0]['respuestas'], 'El seguimiento diario de Claude.');

        /* Una fila web normal sigue con sus seis pares. */
        $normal = $this->crear_cuestionario(['telefono' => '+5493415550001', 'respuestas' => $this->respuestas_base()]);
        $this->assertCount(6, CuestionarioPresenter::presentar($normal)['respuestas']);
    }
}
