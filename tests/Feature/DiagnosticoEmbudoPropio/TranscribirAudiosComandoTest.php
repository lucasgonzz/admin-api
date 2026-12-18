<?php

namespace Tests\Feature\DiagnosticoEmbudoPropio;

use App\Jobs\TranscribePersonalAudioJob;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

/**
 * U6 de la misión diagnostico-embudo-propio: `php artisan diagnostico:transcribir-audios [--dias=60] [--aplicar]`, el backfill de los audios viejos de los
 * diagnósticos. Criterio CA15 del PLAN. Gasta crédito de OpenAI: por eso simula por defecto, muestra cuántos audios son, y `--aplicar` sólo encola el job
 * (que hace el UPDATE condicional y no pisa texto). En los tests el job no corre (`Queue::fake()`) y OpenAI nunca se llama.
 *
 * Escenario (diagnósticos de dos teléfonos y uno eliminado):
 *  - A1 (entrante, diagnóstico 1), A2 (`history_sync`, mismo diagnóstico, teléfono sin código de país): los dos entran.
 *  - X1 con texto ya transcripto, X2 sin `media_id`, X3 de hace 70 días, X4 de un teléfono ajeno, X5 de un diagnóstico eliminado: ninguno entra
 *    (X3 sí entra con `--dias=90`).
 *
 * 🔴 Hoy están EN ROJO: el comando no existe.
 */
class TranscribirAudiosComandoTest extends BaseDeLosAudiosDelDiagnostico
{
    /** Teléfono del diagnóstico eliminado. */
    const TEL_ELIMINADO = '+5493417770000';

    /** @var array<string, int> Ids de los mensajes del escenario por nombre. */
    private $ids = [];

    /** @var int Id del diagnóstico del teléfono principal. */
    private $diagnostico_id = 0;

    /**
     * Arma el escenario con la clave de OpenAI cargada y el interruptor general apagado.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->transcripcion(false);

        $this->diagnostico_id = (int) $this->crear_cuestionario(['telefono' => self::TEL_CLIENTE])->id;
        $eliminado            = $this->crear_cuestionario(['telefono' => self::TEL_ELIMINADO]);
        DB::table('lead_cuestionarios')->where('id', $eliminado->id)->update(['eliminado_at' => '2026-12-10 09:00:00']);

        $this->ids['A1'] = $this->audio_sin_texto(['chat_telefono' => self::TEL_CLIENTE, 'sent_at' => Carbon::now()->subDays(3)]);
        $this->ids['A2'] = $this->audio_sin_texto(['chat_telefono' => self::TEL_CLIENTE, 'origen' => 'history_sync', 'sent_at' => Carbon::now()->subDays(10)]);
        $this->ids['X1'] = $this->audio_sin_texto(['chat_telefono' => self::TEL_CLIENTE, 'cuerpo' => 'ya estaba transcripto', 'sent_at' => Carbon::now()->subDays(4)]);
        $this->ids['X2'] = $this->audio_sin_texto(['chat_telefono' => self::TEL_CLIENTE, 'media_id' => null, 'sent_at' => Carbon::now()->subDays(5)]);
        $this->ids['X3'] = $this->audio_sin_texto(['chat_telefono' => self::TEL_CLIENTE, 'sent_at' => Carbon::now()->subDays(70)]);
        $this->ids['X4'] = $this->audio_sin_texto(['chat_telefono' => self::TEL_AJENO, 'sent_at' => Carbon::now()->subDays(2)]);
        $this->ids['X5'] = $this->audio_sin_texto(['chat_telefono' => self::TEL_ELIMINADO, 'sent_at' => Carbon::now()->subDays(2)]);
    }

    /**
     * Corre el comando y devuelve su código y su salida.
     *
     * @param array<string, mixed> $opciones Opciones del comando.
     *
     * @return array{codigo: int, salida: string}
     */
    private function correr(array $opciones = []): array
    {
        $codigo = Artisan::call('diagnostico:transcribir-audios', $opciones);

        return ['codigo' => $codigo, 'salida' => Artisan::output()];
    }

    /**
     * Ids de mensaje de los jobs encolados, ordenados.
     *
     * @return array<int, int>
     */
    private function ids_encolados(): array
    {
        $ids = [];
        foreach (Queue::pushed(TranscribePersonalAudioJob::class) as $job) {
            $ids[] = (int) $job->message_id;
        }
        sort($ids);

        return $ids;
    }

    /**
     * CA15 (a): sin `--aplicar` el comando simula: lista 2 audios, dice de qué diagnóstico son, avisa que la duración no está registrada y no encola nada.
     *
     * @return void
     */
    public function test_simula_por_defecto_y_cuenta_los_audios(): void
    {
        $resultado = $this->correr(['--dias' => 60]);

        $this->assertSame(0, $resultado['codigo']);
        $this->assertStringContainsString('Audios por transcribir: 2', $resultado['salida']);
        $this->assertStringContainsString('diagnóstico #' . $this->diagnostico_id . ' ·', $resultado['salida'], 'Dice de qué diagnóstico son.');
        $this->assertStringContainsString('Simulación', $resultado['salida']);
        $this->assertStringContainsString('duración', $resultado['salida'], 'Avisa que no hay duración registrada para estimar minutos.');
        Queue::assertNothingPushed();
        $this->assertSame(0, $this->pedidos_a_openai());
    }

    /**
     * CA15 (b): con `--aplicar` encola EXACTAMENTE los 2 audios (el entrante y el `history_sync`), en la conexión `database`.
     *
     * @return void
     */
    public function test_aplicar_encola_los_dos_audios(): void
    {
        $resultado = $this->correr(['--dias' => 60, '--aplicar' => true]);

        $this->assertSame(0, $resultado['codigo']);
        $this->assertSame([$this->ids['A1'], $this->ids['A2']], $this->ids_encolados());
        Queue::assertPushed(TranscribePersonalAudioJob::class, function ($job) {
            return $job->connection === 'database';
        });
        $this->assertStringContainsString('Encolados: 2', $resultado['salida']);
        $this->assertSame(0, $this->pedidos_a_openai(), 'El comando sólo encola: OpenAI lo llama el job.');
    }

    /**
     * `--dias` acota la búsqueda: con 90 entra también el audio de hace 70 días; con 5 sólo el de hace 3.
     *
     * @return void
     */
    public function test_dias_acota_la_ventana(): void
    {
        $this->correr(['--dias' => 90, '--aplicar' => true]);
        $this->assertSame([$this->ids['A1'], $this->ids['A2'], $this->ids['X3']], $this->ids_encolados());

        Queue::fake();
        $this->correr(['--dias' => 5, '--aplicar' => true]);
        $this->assertSame([$this->ids['A1']], $this->ids_encolados());
    }

    /**
     * Sin clave de OpenAI el comando no encola nada ni siquiera con `--aplicar`: dice qué falta y termina con error.
     *
     * @return void
     */
    public function test_aplicar_sin_clave_se_niega(): void
    {
        $this->transcripcion(false, null);

        $resultado = $this->correr(['--aplicar' => true]);

        $this->assertNotSame(0, $resultado['codigo']);
        $this->assertStringContainsString('OPENAI_TRANSCRIPTION_API_KEY', $resultado['salida']);
        Queue::assertNothingPushed();
    }

    /**
     * El audio de un chat ajeno y el de un diagnóstico eliminado no aparecen ni en la simulación (la cuenta es exacta y no los nombra).
     *
     * @return void
     */
    public function test_la_simulacion_no_cuenta_lo_ajeno(): void
    {
        $resultado = $this->correr();

        $this->assertStringContainsString('Audios por transcribir: 2', $resultado['salida']);
        $this->assertStringNotContainsString(self::TEL_AJENO, $resultado['salida']);
        $this->assertStringNotContainsString(self::TEL_ELIMINADO, $resultado['salida']);
    }
}
