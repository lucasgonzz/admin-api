<?php

namespace App\Console\Commands;

use App\Models\DiagnosticoGrabacion;
use App\Models\LeadCall;
use App\Services\RecallService;
use App\Services\VideoDeVideollamadaService;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * Rescata los videos (y transcripciones) de las videollamadas de los últimos días que Recall todavía tenga (misión videollamada-grabar-video).
 *
 * Por defecto SIMULA: consulta a Recall y lista, sin escribir ni encolar. Con `--aplicar` registra y encola; repetirlo no duplica. Un bot pisado por
 * otro se rescata con `--bot=ID --llamada=ID` (su id queda en el log diario, `[RECALL] Bot creado…`).
 */
class VideollamadasRescatarVideosCommand extends Command
{
    /** @var string */
    protected $signature = 'videollamadas:rescatar-videos
        {--dias=7 : Cuántos días hacia atrás mirar}
        {--bot= : Un bot puntual (con --llamada)}
        {--llamada= : Id de la lead_call de ese bot}
        {--aplicar : Registrar y encolar (sin esto sólo se lista)}';

    /** @var string */
    protected $description = 'Rescata de Recall los videos de las videollamadas recientes';

    /**
     * @param VideoDeVideollamadaService $videos
     * @param RecallService              $recall
     *
     * @return int
     */
    public function handle(VideoDeVideollamadaService $videos, RecallService $recall): int
    {
        $aplicar = (bool) $this->option('aplicar');
        $bot     = (string) $this->option('bot');
        $llamada = (string) $this->option('llamada');

        if ($bot !== '' || $llamada !== '') {
            $call = $llamada !== '' ? LeadCall::query()->find((int) $llamada) : null;
            if ($bot === '' || $call === null) {
                $this->error('--bot y --llamada van juntos, y la llamada tiene que existir.');

                return 1;
            }
            $candidatos = [['bot' => $bot, 'registro' => $call, 'desde' => Carbon::now()]];
        } else {
            $candidatos = $this->candidatos((int) $this->option('dias'));
        }

        foreach ($candidatos as $candidato) {
            $registro  = $candidato['registro'];
            $respuesta = $recall->videos_del_bot($candidato['bot']);
            $this->line(sprintf(
                'bot %s · lead %s · %s %d · %s · videos: %d',
                $candidato['bot'],
                $registro->lead_id !== null ? $registro->lead_id : '-',
                $registro instanceof LeadCall ? 'llamada' : 'diagnóstico',
                $registro->id,
                $respuesta['resultado'] === 'ok' ? ($respuesta['codigo'] ?: 'sin estado') : $respuesta['resultado'],
                count($respuesta['videos'])
            ));

            if (! $aplicar || $respuesta['resultado'] === 'no_existe') {
                continue;
            }
            if ($registro instanceof LeadCall) {
                $videos->registrar_de_llamada($registro, $candidato['bot'], $candidato['desde']);
            } else {
                $videos->registrar_de_grabacion($registro, $candidato['bot'], $candidato['desde']);
            }
            $videos->encolar_busqueda($candidato['bot']);
        }

        $this->info(count($candidatos) . ' bot(s) revisados.' . ($aplicar ? ' Encolados.' : ' Simulación: para aplicarlo agregá --aplicar.'));

        return 0;
    }

    /**
     * Las llamadas y grabaciones de diagnóstico con bot dentro de los días pedidos.
     *
     * @param int $dias Días hacia atrás.
     *
     * @return array<int, array{bot: string, registro: \Illuminate\Database\Eloquent\Model, desde: mixed}>
     */
    private function candidatos(int $dias): array
    {
        $limite     = Carbon::now()->subDays(max(1, $dias));
        $candidatos = [];

        $llamadas = LeadCall::query()
            ->whereNotNull('recall_bot_id')->where('recall_bot_id', '!=', '')
            ->where(function ($donde) use ($limite) {
                $donde->where('started_at', '>=', $limite)->orWhere('updated_at', '>=', $limite);
            })
            ->orderBy('id')->get();
        foreach ($llamadas as $call) {
            $candidatos[] = ['bot' => (string) $call->recall_bot_id, 'registro' => $call, 'desde' => $call->started_at ?: $call->updated_at];
        }

        $grabaciones = DiagnosticoGrabacion::query()
            ->whereNotNull('recall_bot_id')->where('recall_bot_id', '!=', '')
            ->whereRaw('COALESCE(join_at, created_at) >= ?', [$limite->toDateTimeString()])
            ->orderBy('id')->get();
        foreach ($grabaciones as $grabacion) {
            $candidatos[] = ['bot' => (string) $grabacion->recall_bot_id, 'registro' => $grabacion, 'desde' => $grabacion->join_at ?: $grabacion->created_at];
        }

        return $candidatos;
    }
}
