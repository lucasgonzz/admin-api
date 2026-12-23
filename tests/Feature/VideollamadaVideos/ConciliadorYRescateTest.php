<?php

namespace Tests\Feature\VideollamadaVideos;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

/**
 * CA8, CA9, CA13 y CA14: el conciliador cubre la falta de webhook, el rescate de lo viejo y el scheduler.
 */
class ConciliadorYRescateTest extends BaseDeVideosDeVideollamada
{
    /**
     * Corre el conciliador y los jobs que encole.
     *
     * @return void
     */
    private function conciliar(): void
    {
        $this->artisan('videollamadas:conciliar-videos')->assertExitCode(0);
        $this->correr_jobs();
    }

    /**
     * CA8. Sin webhook, el conciliador lleva a `listo` un bot de llamada y uno de diagnóstico; un bot programado a futuro no se consulta.
     *
     * @return void
     */
    public function test_concilia_sin_webhook(): void
    {
        $de_llamada = $this->mandar_bot($this->llamada());
        $diagnostico = $this->diagnostico('calificado', Carbon::now()->subDay());
        $this->postJson('/api/admin/cuestionarios/' . $diagnostico['cuestionario']->id . '/grabaciones', ['meet_url' => self::MEET])->assertStatus(201);
        $futuro = $this->diagnostico('calificado', Carbon::now()->subDay());
        DB::table('lead_cuestionarios')->where('id', $futuro['cuestionario']->id)
            ->update(['reunion_inicio' => Carbon::now()->addDays(2), 'reunion_meet_url' => self::MEET]);
        $this->postJson('/api/admin/cuestionarios/' . $futuro['cuestionario']->id . '/grabaciones', [])->assertStatus(201);
        $this->bot($de_llamada, ['rec-l' => 'done']);
        $this->bot('bot-2', ['rec-d' => 'done']);
        $this->bot('bot-3', []);

        $this->conciliar();

        $this->assertSame('listo', $this->fila_de($de_llamada)->estado);
        $this->assertSame('listo', $this->fila_de('bot-2')->estado);
        $this->assertSame('esperando', $this->fila_de('bot-3')->estado);
        $this->assertCount(0, $this->pedidos('/bot/bot-3/'), 'Un bot a futuro no se consulta.');
    }

    /**
     * CA8. Retoma un `descargando` de 36 minutos y no uno de 10, y borra los `.part` de más de 24 horas.
     *
     * @return void
     */
    public function test_retoma_solo_las_colgadas(): void
    {
        $filas = [];
        foreach (['bot-colgado' => 36, 'bot-vivo' => 10] as $bot => $minutos) {
            $this->llamada(null, ['recall_bot_id' => $bot]);
            $this->bot($bot, ['rec-' . $bot => 'done']);
            $this->webhook('bot.done', $bot);
            foreach (Queue::pushed(\App\Jobs\BuscarVideosDelBotJob::class) as $job) {
                if ($job->bot_id === $bot) {
                    $this->app->call([$job, 'handle']);
                }
            }
            $filas[$bot] = $this->fila_de($bot);
            DB::table('lead_videollamada_videos')->where('id', $filas[$bot]->id)->update([
                'estado'      => 'descargando',
                'tomada_at'   => Carbon::now()->subMinutes($minutos),
                'encolado_at' => Carbon::now()->subMinutes($minutos),
            ]);
        }
        Storage::disk('local')->put('lead_videollamadas/tmp/viejo-1.part', 'x');
        Storage::disk('local')->put('lead_videollamadas/tmp/nuevo-1.part', 'x');
        touch(Storage::disk('local')->path('lead_videollamadas/tmp/viejo-1.part'), Carbon::now()->subHours(25)->timestamp);
        touch(Storage::disk('local')->path('lead_videollamadas/tmp/nuevo-1.part'), Carbon::now()->subHour()->timestamp);

        /* Los jobs de la primera vuelta quedaron como muertos: no se corren. */
        foreach (Queue::pushed(\App\Jobs\DescargarVideoDeVideollamadaJob::class) as $job) {
            $job->corrido_en_el_test = true;
        }
        $this->conciliar();

        $this->assertSame('listo', $this->fila_de('bot-colgado')->estado);
        $this->assertSame((int) $filas['bot-colgado']->intento + 1, (int) $this->fila_de('bot-colgado')->intento);
        $this->assertSame('descargando', $this->fila_de('bot-vivo')->estado);
        $this->assertFalse(Storage::disk('local')->exists('lead_videollamadas/tmp/viejo-1.part'));
        $this->assertTrue(Storage::disk('local')->exists('lead_videollamadas/tmp/nuevo-1.part'));
    }

    /**
     * CA9. `done` sin grabaciones es `sin_video` con motivo; `fatal` reciente sigue esperando y a la hora pasa a `sin_video`; un bot inexistente queda
     * `cancelado` y no se lista.
     *
     * @return void
     */
    public function test_bot_sin_video(): void
    {
        $llamada = $this->llamada();
        $hecho   = $this->mandar_bot($llamada);
        $caido   = $this->mandar_bot($this->llamada());
        $fantasma = $this->mandar_bot($this->llamada($llamada->lead));
        $this->bot($hecho, [], ['sub_code' => 'meeting_not_found']);
        $this->bot($caido, [], ['codigo' => 'fatal']);

        $this->conciliar();

        $this->assertSame('sin_video', $this->fila_de($hecho)->estado);
        $this->assertStringContainsString('meeting_not_found', (string) $this->fila_de($hecho)->error);
        $this->assertSame('esperando', $this->fila_de($caido)->estado);
        $this->assertSame('cancelado', $this->fila_de($fantasma)->estado);
        $listado = $this->getJson('/api/admin/lead/' . $llamada->lead_id . '/videollamada-videos')->assertStatus(200);
        $this->assertCount(1, $listado->json('videos'), 'El cancelado no se lista.');

        $this->pasan_minutos(61);
        $this->conciliar();
        $this->assertSame('sin_video', $this->fila_de($caido)->estado);
    }

    /**
     * CA13. El rescate sin `--aplicar` no escribe ni encola; con `--aplicar` registra y encola; repetido no duplica; un bot de 8 días queda afuera.
     *
     * @return void
     */
    public function test_rescate_simula_y_aplica(): void
    {
        $reciente = $this->llamada(null, ['recall_bot_id' => 'bot-reciente', 'started_at' => Carbon::now()->subDays(2)]);
        $viejo    = $this->llamada(null, ['recall_bot_id' => 'bot-viejo']);
        DB::table('lead_calls')->where('id', $viejo->id)->update(['updated_at' => Carbon::now()->subDays(8), 'started_at' => null]);
        $this->grabacion_de_diagnostico($this->lead(), ['recall_bot_id' => 'bot-diag', 'estado' => 'lista']);
        $this->bot('bot-reciente', ['rec-r' => 'done']);
        $this->bot('bot-viejo', ['rec-v' => 'done']);
        $this->bot('bot-diag', ['rec-d' => 'done']);
        $this->bot('bot-pisado', ['rec-p' => 'done']);

        $this->artisan('videollamadas:rescatar-videos')->assertExitCode(0);
        $this->assertSame([], $this->filas());
        Queue::assertNothingPushed();
        $this->assertGreaterThan(0, count($this->pedidos('/bot/bot-reciente/')), 'La simulación consulta a Recall.');

        $this->artisan('videollamadas:rescatar-videos', ['--aplicar' => true])->assertExitCode(0);
        $this->artisan('videollamadas:rescatar-videos', ['--aplicar' => true])->assertExitCode(0);
        $this->correr_jobs();

        $this->assertCount(2, $this->filas());
        $this->assertSame('listo', $this->fila_de('bot-reciente')->estado);
        $this->assertSame('listo', $this->fila_de('bot-diag')->estado);
        $this->assertSame('Lucas: Hola desde bot-reciente', (string) $reciente->fresh()->transcript);

        $this->artisan('videollamadas:rescatar-videos', ['--bot' => 'bot-pisado', '--llamada' => $viejo->id, '--aplicar' => true])->assertExitCode(0);
        $this->correr_jobs();
        $this->assertSame((int) $viejo->lead_id, (int) $this->fila_de('bot-pisado')->lead_id);
        $this->assertSame('listo', $this->fila_de('bot-pisado')->estado);
    }

    /**
     * CA14. Conciliador cada 5 minutos y un worker de la cola en segundo plano, con el candado del cron cerrado y timeout 1500, menor que `retry_after`.
     *
     * @return void
     */
    public function test_scheduler(): void
    {
        $this->app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
        $eventos = $this->app->make(Schedule::class)->events();

        $conciliador = array_values(array_filter($eventos, function ($evento) {
            return strpos((string) $evento->command, 'videollamadas:conciliar-videos') !== false;
        }));
        $this->assertCount(1, $conciliador);
        $this->assertSame('*/5 * * * *', $conciliador[0]->expression);

        $workers = array_values(array_filter($eventos, function ($evento) {
            return strpos((string) $evento->command, 'queue:work database --queue=' . self::COLA . ' ') !== false;
        }));
        $this->assertCount(1, $workers);
        $this->assertSame('* * * * *', $workers[0]->expression);
        $this->assertTrue($workers[0]->runInBackground);
        $this->assertStringStartsWith('exec 3>&-', $workers[0]->command);
        $this->assertStringContainsString('--timeout=1500', $workers[0]->command);
        $this->assertStringContainsString('--stop-when-empty', $workers[0]->command);
        $this->assertGreaterThan(1500, (int) config('queue.connections.database.retry_after'));
    }
}
