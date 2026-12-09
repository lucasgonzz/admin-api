<?php

namespace App\Console\Commands;

use App\Models\FollowupTemplate;
use App\Services\MetaTemplateService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Crea en Meta (por la API de Kapso) y registra en el admin la plantilla de confirmación de la videollamada con Lucas que se reserva desde el
 * diagnóstico de la landing (misión formulario-calificacion-leads, 9/12/2026): `cc_videollamada_lucas_web`.
 *
 * Sin `--crear` SÓLO SIMULA: crear una plantilla en Meta es una escritura en un sistema de un tercero con revisión humana de hasta 24 h, así que no se
 * dispara sin querer. Con `--crear` la manda a Meta (categoría UTILITY, `es_AR`) y la registra INACTIVA y en `PENDING`: la enciende `templates:sync-meta`
 * cuando Meta la aprueba. Hasta entonces la confirmación por WhatsApp no sale y queda un evento en el hilo; la pantalla y el Meet no dependen de ella.
 * Si ya está registrada no se vuelve a crear.
 *
 * Uso: `php artisan cuestionario:crear-plantilla` (simula) · `php artisan cuestionario:crear-plantilla --crear`.
 */
class CuestionarioCrearPlantillaCommand extends Command
{
    /** Cuerpo de la plantilla: `{{1}}` primer nombre, `{{2}}` turno en texto, `{{3}}` link de Meet o aviso de que Lucas coordina. */
    const CUERPO = "Hola {{1}}, quedó agendada tu videollamada con Lucas de ComercioCity para el {{2}}. {{3}}\n\nSi necesitás cambiar el horario, respondé este mensaje.";

    /** Valores de ejemplo que Meta pide para revisar las variables. */
    const EJEMPLOS = ['Marcela', 'jueves 10/12 a las 10:00', 'Entrás desde este link: https://meet.google.com/abc-defg-hij'];

    /**
     * @var string
     */
    protected $signature = 'cuestionario:crear-plantilla {--crear : Crea de verdad en Meta y registra; sin esto solo simula}';

    /**
     * @var string
     */
    protected $description = 'Crea en Meta y registra la plantilla de confirmación de la videollamada con Lucas del diagnóstico web';

    /** @var OutputInterface|null La salida REAL de la consola, la que le pasó quien corre el comando (ver {@see run()}). */
    private $salida_real;

    /**
     * Guarda la salida real antes de correr el comando.
     *
     * 🔴 Por qué: `Command::run()` reemplaza `$this->output` por lo que resuelve el contenedor para `OutputStyle`. Un test que sembró algo con
     * `$this->seed()` deja ese binding en un doble de `PendingCommand` que se TRAGA lo que se escribe, y un `Artisan::call()` posterior devuelve la
     * salida vacía aunque el comando haya hablado. Escribir en la salida que llega a `run()` anda igual en la consola, en el scheduler y en ese test.
     *
     * @param InputInterface  $input
     * @param OutputInterface $output
     *
     * @return int
     */
    public function run(InputInterface $input, OutputInterface $output)
    {
        $this->salida_real = $output;

        return parent::run($input, $output);
    }

    /**
     * Escribe una línea en la salida real de la consola (ver {@see run()}).
     *
     * @param string $texto
     *
     * @return void
     */
    private function decir(string $texto): void
    {
        $salida = $this->salida_real !== null ? $this->salida_real : $this->output;
        $salida->writeln($texto);
    }

    /**
     * @param MetaTemplateService $meta
     *
     * @return int 0 si salió bien (o si sólo simuló), 1 si Meta rechazó la creación.
     */
    public function handle(MetaTemplateService $meta)
    {
        $nombre = (string) config('cuestionario.plantilla_confirmacion');
        $crear  = (bool) $this->option('crear');

        $existente = FollowupTemplate::query()->where('template_name', $nombre)->first();
        if ($existente !== null) {
            $this->decir($nombre . ': ya está registrada (activa=' . ((bool) $existente->activa ? '1' : '0') . ', Meta=' . ($existente->meta_status !== null ? $existente->meta_status : '-') . '). No se vuelve a crear.');

            return 0;
        }

        if (! $crear) {
            $this->decir('Simulación: no se crea nada en Meta ni se escribe ninguna fila. Repetí con --crear para crearla.');
            $this->decir('Se crearía la plantilla ' . $nombre . ' (UTILITY, es_AR):');
            $this->decir(self::CUERPO);

            return 0;
        }

        $componentes = [[
            'type'    => 'BODY',
            'text'    => self::CUERPO,
            'example' => ['body_text' => [self::EJEMPLOS]],
        ]];

        $respuesta = $meta->crear([
            'name'       => $nombre,
            'language'   => 'es_AR',
            'category'   => 'UTILITY',
            'components' => $componentes,
        ]);

        if ($respuesta['ok'] !== true) {
            $this->decir('ERROR: ' . $nombre . ': Meta no la creó (' . (string) $respuesta['motivo'] . ($respuesta['mensaje'] !== null ? ': ' . $respuesta['mensaje'] : '') . ').');

            return 1;
        }

        $estado_de_meta = isset($respuesta['datos']['status']) && trim((string) $respuesta['datos']['status']) !== ''
            ? strtoupper(trim((string) $respuesta['datos']['status']))
            : 'PENDING';

        $fila = FollowupTemplate::create([
            'template_name'              => $nombre,
            'estado'                     => 'videollamada_lucas',
            'dia_numero'                 => 0,
            'body_template'              => self::CUERPO,
            'language_code'              => 'es_AR',
            /* `activa = false` SIEMPRE: la enciende el sync al confirmar APPROVED contra Meta. */
            'activa'                     => false,
            'meta_status'                => $estado_de_meta,
            'meta_category'              => 'UTILITY',
            'meta_template_id'           => isset($respuesta['datos']['id']) ? (string) $respuesta['datos']['id'] : null,
            'meta_rechazo'               => null,
            'meta_synced_at'             => now(),
            'components'                 => $componentes,
            'solo_si_ingreso_confirmado' => false,
            'no_marca_error_de_entrega'  => false,
        ]);

        Log::channel('daily')->info('CuestionarioCrearPlantilla: plantilla creada en Meta y registrada.', [
            'template_name' => $nombre,
            'meta_status'   => $estado_de_meta,
            'id'            => (int) $fila->id,
        ]);
        $this->decir($nombre . ': creada en Meta (' . $estado_de_meta . ') y registrada inactiva; la enciende templates:sync-meta al aprobarse.');

        return 0;
    }
}
