<?php

namespace App\Console\Commands;

use App\Models\WhatsappConfig;
use App\Services\MetaTemplateService;
use App\Services\PruebaPlantillasService;
use Illuminate\Console\Command;

/**
 * Crea en Meta (por la API de Kapso) y registra en el admin las plantillas de la prueba gratuita que falten
 * (misión cruzada prueba-martin-importacion, 3/11/2026): `cc_prueba_bienvenida` y las `cc_prueba_paso_*`.
 *
 * Sin `--crear` solo lista qué haría: crear plantillas en Meta es una escritura en un sistema de un tercero
 * con revisión humana de hasta 24 h y un tope de 100 por hora por WABA, así que no se dispara sin querer.
 * Las que ya están registradas no se vuelven a crear. Quedan con `activa = false` y `meta_status = PENDING`;
 * las enciende `templates:sync-meta` (cada hora) cuando Meta las aprueba. La clave de Kapso sale de la
 * configuración y no se imprime.
 *
 * Uso: `php artisan prueba:crear-plantillas` (simula) · `php artisan prueba:crear-plantillas --crear`.
 */
class PruebaCrearPlantillasCommand extends Command
{
    /**
     * @var string
     */
    protected $signature = 'prueba:crear-plantillas {--crear : Crea de verdad en Meta y registra; sin esto solo lista}
        {--primer-recorrido : Prepara solamente los dos saludos del primer recorrido, cada uno en su canal}';

    /**
     * @var string
     */
    protected $description = 'Crea en Meta y registra las plantillas de WhatsApp de la prueba gratuita que falten';

    /**
     * @param PruebaPlantillasService $plantillas
     * @param MetaTemplateService     $meta
     *
     * @return int
     */
    public function handle(PruebaPlantillasService $plantillas, MetaTemplateService $meta)
    {
        $crear = (bool) $this->option('crear');

        if (! $crear) {
            $this->warn('Simulación: no se crea nada en Meta ni se escribe ninguna fila. Repetí con --crear para crearlas.');
        }

        $primer_recorrido = (bool) $this->option('primer-recorrido');
        $resultados = $plantillas->crear_las_que_faltan($meta, $crear, $primer_recorrido ? PruebaPlantillasService::BIENVENIDA_PRIMER_RECORRIDO : null);
        if ($primer_recorrido) {
            if (! $crear) {
                $this->line('WhatsApp de Soporte · ' . PruebaPlantillasService::IDIOMA . ' · {{1}} nombre, {{2}} dirección de ingreso');
                $this->line(PruebaPlantillasService::cuerpo_de(PruebaPlantillasService::BIENVENIDA_PRIMER_RECORRIDO));
            }
            $resultados[] = $this->plantilla_del_asistente($plantillas, $meta, $crear);
        }

        $filas = [];
        $con_error = 0;
        foreach ($resultados as $resultado) {
            $filas[] = [
                $resultado['plantilla'],
                $resultado['resultado'],
                $resultado['meta_status'] !== null ? $resultado['meta_status'] : '-',
                $resultado['detalle'] !== null ? $resultado['detalle'] : '',
            ];
            if ($resultado['resultado'] === 'meta_rechazo') {
                $con_error++;
            }
        }

        $this->table(['Plantilla', 'Resultado', 'Estado en Meta', 'Detalle'], $filas);

        if ($con_error > 0) {
            $this->error($con_error . ' plantilla(s) no se pudieron crear. Si el motivo es sin_permiso_en_meta, la clave de Kapso no tiene permiso de plantillas sobre la WABA: se cargan a mano con el procedimiento de contexto/cuentas_meta.md y se registran con POST claude/followup-templates.');

            return 1;
        }

        return 0;
    }

    /** Simula o registra el saludo en Meta en la WABA propia del asistente. */
    private function plantilla_del_asistente(PruebaPlantillasService $plantillas, MetaTemplateService $meta, bool $crear): array
    {
        $definicion = $plantillas->definicion_primer_recorrido_del_asistente();
        $nombre = $definicion['name'];
        $detalle = 'WhatsApp del asistente · ' . $definicion['language'] . ' · {{1}} nombre, {{2}} enlace';
        if (! $crear) {
            $this->line($definicion['components'][0]['text']);

            return ['plantilla' => $nombre, 'resultado' => 'se_crearia', 'meta_status' => null, 'detalle' => $detalle];
        }

        $canal = WhatsappConfig::canalListo(WhatsappConfig::PROPOSITO_ASISTENTE);
        if ($canal === null || $canal->test_mode) {
            return ['plantilla' => $nombre, 'resultado' => 'meta_rechazo', 'meta_status' => null, 'detalle' => 'El canal del asistente todavía no está listo.'];
        }

        $listado = $meta->listar(['name' => $nombre], $canal);
        if (! $listado['ok']) {
            return ['plantilla' => $nombre, 'resultado' => 'meta_rechazo', 'meta_status' => null, 'detalle' => $listado['mensaje']];
        }

        foreach ($listado['datos'] as $fila) {
            if (($fila['name'] ?? null) === $nombre && ($fila['language'] ?? null) === $definicion['language']) {
                return ['plantilla' => $nombre, 'resultado' => 'ya_registrada', 'meta_status' => $fila['status'] ?? null, 'detalle' => $detalle];
            }
        }

        $resultado = $meta->crear_en_canal($definicion, $canal);

        return [
            'plantilla' => $nombre,
            'resultado' => $resultado['ok'] ? 'creada' : 'meta_rechazo',
            'meta_status' => $resultado['datos']['status'] ?? null,
            'detalle' => $resultado['ok'] ? $detalle : $resultado['mensaje'],
        ];
    }
}
