<?php

namespace App\Console\Commands;

use App\Models\Lead;
use App\Models\PipelineOpportunity;
use App\Services\AdminTaskAssignmentResolver;
use App\Services\LeadOfertaDePruebaService;
use App\Services\LeadTareaVendedorService;
use App\Services\Pipelines\PipelineOpportunityService;
use App\Services\Pipelines\TableroDeJuanService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Reclasifica como CALIFICADOS a los leads que ya estaban en el embudo antes de la ronda 2 (misión embudo-prueba-y-reunion-lucas, PLAN §2.4).
 *
 * Lucas pidió (3/12/2026) revisar los leads de los estados actuales y reasignar los que son realmente calificados. La lista de ids la arma una
 * persona (el Coordinador, leyendo producción y juzgando cada conversación con los tres criterios); este comando sólo ejecuta, por cada id:
 *  - lo pasa a `calificado` si está en un estado de antes (nuevo, contactado, en pausa, acepto probar, link enviado, implementación pedida) y
 *    cierra sus tareas abiertas de Juan;
 *  - deja su tarjeta en «Calificados» (en «En prueba» si ya tiene su prueba, sin tocar su estado), con Lucas de responsable y la nota
 *    «Reclasificado como calificado (fecha)» más la de `--nota`: la mueve si estaba en otra columna, la crea si no tenía;
 *  - sella `calificado_at` en la ficha (así Martín no le repite el aviso de que lo contactamos).
 * Se saltea al cliente (ganado o promovido que no está en prueba) y avisa del id que no existe.
 *
 * Sin `--aplicar` es un ENSAYO: imprime una línea por lead y no escribe NADA. Es idempotente: sin nada que cambiar dice «sin cambios» y no
 * escribe ninguna fila. NO manda ningún mensaje a nadie (los mensajes de la nueva dinámica los decide Lucas).
 */
class EmbudoReclasificarCalificadosCommand extends Command
{
    /**
     * @var string
     */
    protected $signature = 'embudo:reclasificar-calificados
        {--ids= : Ids de los leads separados por coma (obligatorio)}
        {--aplicar : Escribe los cambios (sin esta opción es un ensayo que no toca nada)}
        {--nota= : Texto que se suma a la nota de la tarjeta}';

    /**
     * @var string
     */
    protected $description = 'Pasa los leads indicados a calificados: estado, tarjeta en Calificados con Lucas, tareas de Juan cerradas y ficha sellada. Sin --aplicar es un ensayo; idempotente; no manda mensajes.';

    /** Estados desde los que el lead pasa a `calificado` al reclasificarlo. */
    private const ESTADOS_QUE_PASAN_A_CALIFICADO = ['nuevo', 'contactado', 'en_pausa', 'acepto_probar', 'link_enviado', 'implementacion_pedida'];

    /**
     * @param TableroDeJuanService       $tablero
     * @param PipelineOpportunityService $oportunidades
     *
     * @return int 0 si salió bien; 1 si falta `--ids`, no hay pipeline de leads o no hay admin de la reunión (no se escribe nada).
     */
    public function handle(TableroDeJuanService $tablero, PipelineOpportunityService $oportunidades): int
    {
        $ids = $this->ids_pedidos();
        if ($ids === []) {
            $this->error('Falta --ids=ID1,ID2,… con los leads a reclasificar.');

            return 1;
        }

        $pipeline = $tablero->pipeline();
        if ($pipeline === null) {
            $this->error('No hay pipeline de leads: corré los seeders del tablero primero.');

            return 1;
        }

        $responsables = AdminTaskAssignmentResolver::for_reunion_task();
        if ($responsables === []) {
            $this->error('No hay admin de la reunión (lead_reunion_admin_id): no se sabe quién es el responsable de las tarjetas.');

            return 1;
        }
        $lucas_id = (int) $responsables[0];
        $aplicar  = (bool) $this->option('aplicar');
        $nota_extra = trim((string) $this->option('nota'));

        $this->line($aplicar ? 'Reclasificando como calificados (se escribe):' : 'Ensayo (no se escribe nada); con --aplicar se haría esto:');

        foreach ($ids as $id) {
            $this->procesar($id, $aplicar, $nota_extra, $lucas_id, $tablero, $oportunidades);
        }

        if (! $aplicar) {
            $this->line('Ensayo: no se escribió nada. Para aplicar: --aplicar. No se manda ningún mensaje.');
        }

        return 0;
    }

    /**
     * Los ids pedidos, como enteros positivos y sin repetidos, en el orden en que vinieron.
     *
     * @return array<int, int>
     */
    private function ids_pedidos(): array
    {
        $ids = [];
        foreach (explode(',', (string) $this->option('ids')) as $crudo) {
            $id = (int) trim($crudo);
            if ($id > 0 && ! in_array($id, $ids, true)) {
                $ids[] = $id;
            }
        }

        return $ids;
    }

    /**
     * Resuelve un lead: lo informa y, con `--aplicar`, lo reclasifica.
     *
     * @param int                        $id
     * @param bool                       $aplicar
     * @param string                     $nota_extra
     * @param int                        $lucas_id   Responsable de las tarjetas.
     * @param TableroDeJuanService       $tablero
     * @param PipelineOpportunityService $oportunidades
     *
     * @return void
     */
    private function procesar(int $id, bool $aplicar, string $nota_extra, int $lucas_id, TableroDeJuanService $tablero, PipelineOpportunityService $oportunidades): void
    {
        $lead = Lead::query()->find($id);
        if ($lead === null) {
            $this->line('#' . $id . ': no existe.');

            return;
        }

        $nombre = trim((string) $lead->contact_name . ' ' . (string) $lead->company_name);
        $etiqueta = '#' . $id . ' ' . ($nombre !== '' ? $nombre : '(sin nombre)');

        $con_prueba = LeadOfertaDePruebaService::tiene_prueba($lead);
        if ((string) $lead->status === 'cerrado_ganado' || ($lead->promoted_client_id !== null && ! $con_prueba)) {
            $this->line($etiqueta . ': se saltea (ya es cliente).');

            return;
        }

        $pipeline      = $tablero->pipeline();
        $clave_destino = $con_prueba ? TableroDeJuanService::ETAPA_EN_PRUEBA_SOLA : TableroDeJuanService::ETAPA_INTERESADOS;
        $destino       = $tablero->etapa($pipeline, $clave_destino);
        if ($destino === null) {
            $this->line($etiqueta . ': falta la columna «' . $clave_destino . '» en el pipeline, se saltea.');

            return;
        }

        $estado_actual = (string) $lead->status;
        $estado_final  = (! $con_prueba && in_array($estado_actual, self::ESTADOS_QUE_PASAN_A_CALIFICADO, true)) ? 'calificado' : $estado_actual;
        $tarjeta       = $tablero->tarjeta_abierta($lead, $pipeline);
        $ficha         = is_array($lead->ficha_vendedor) ? $lead->ficha_vendedor : [];

        /* Qué falta hacer. */
        $cambia_el_estado   = $estado_final !== $estado_actual;
        $falta_la_tarjeta   = $tarjeta === null;
        $esta_en_otra       = $tarjeta !== null && (int) $tarjeta->stage_id !== (int) $destino->id;
        $otro_responsable   = $tarjeta !== null && (int) $tarjeta->owner_admin_id !== $lucas_id;
        /* La ficha guarda el sello y, si se sabe, los empleados (no hace falta el plazo: eso lo contó o no el lead). */
        $ficha_nueva        = $ficha;
        if (empty($ficha_nueva['calificado_at'])) {
            $ficha_nueva['calificado_at'] = '__sello__';
        }
        if (! isset($ficha_nueva['empleados']) && (int) $lead->cantidad_empleados > 0) {
            $ficha_nueva['empleados'] = (int) $lead->cantidad_empleados;
        }
        $falta_el_sello     = $ficha_nueva !== $ficha;
        $tareas_de_juan     = $cambia_el_estado ? $this->tareas_de_juan_abiertas($lead) : 0;

        if (! $cambia_el_estado && ! $falta_la_tarjeta && ! $esta_en_otra && ! $otro_responsable && ! $falta_el_sello && $tareas_de_juan === 0) {
            $this->line($etiqueta . ': sin cambios.');

            return;
        }

        $columna_actual = $tarjeta === null ? 'sin tarjeta' : (string) optional(\App\Models\PipelineStage::query()->find((int) $tarjeta->stage_id))->name;
        $this->line($etiqueta . ' · estado: ' . $estado_actual . ' → ' . $estado_final
            . ' · tarjeta: ' . $columna_actual . ' → ' . $destino->name
            . ' · responsable: #' . $lucas_id
            . ($tareas_de_juan > 0 ? ' · tareas de Juan a cerrar: ' . $tareas_de_juan : ''));

        if (! $aplicar) {
            return;
        }

        $nota = 'Reclasificado como calificado (' . \App\Helpers\AppTime::now()->format('d/m/Y') . ').' . ($nota_extra !== '' ? ' ' . $nota_extra : '');

        DB::transaction(function () use ($lead, $cambia_el_estado, $estado_final, $tarjeta, $falta_la_tarjeta, $esta_en_otra, $otro_responsable, $falta_el_sello, $ficha_nueva, $tablero, $oportunidades, $pipeline, $destino, $clave_destino, $lucas_id, $nota) {
            /* 1. Estado: `Lead::saved` mete la tarjeta a Calificados si no tenía y cuenta como LeadSubmitted para Meta. Las tareas de Juan se cierran. */
            if ($cambia_el_estado) {
                $lead->status = $estado_final;
                $lead->save();
                LeadTareaVendedorService::cerrar_las_abiertas_por_estado($lead);
            }

            /* 2. Ficha: el sello evita que Martín le repita el aviso de que lo contactamos. */
            if ($falta_el_sello) {
                $ficha = $ficha_nueva;
                if ($ficha['calificado_at'] === '__sello__') {
                    $ficha['calificado_at'] = \App\Helpers\AppTime::now()->toIso8601String();
                }
                DB::table('leads')->where('id', (int) $lead->id)->update(['ficha_vendedor' => json_encode($ficha, JSON_UNESCAPED_UNICODE)]);
            }

            /* 3. Tarjeta: se crea, se mueve y/o pasa a Lucas, y siempre deja la nota de la reclasificación. */
            $actual = $tablero->tarjeta_abierta($lead, $pipeline);
            if ($actual === null) {
                $oportunidades->alta_masiva($pipeline, [['type' => PipelineOpportunity::SUBJECT_LEAD, 'id' => (int) $lead->id]], (int) $destino->id, $lucas_id, $nota, null);

                return;
            }

            if ($esta_en_otra) {
                $tablero->mover_a($lead, $clave_destino, ['note' => $nota]);
                $actual = $tablero->tarjeta_abierta($lead, $pipeline);
            } elseif ($falta_la_tarjeta || $otro_responsable || $cambia_el_estado || $falta_el_sello) {
                $oportunidades->agregar_nota($actual, $nota, null, null, null);
            }

            if ((int) $actual->owner_admin_id !== $lucas_id) {
                $oportunidades->actualizar($actual, ['owner_admin_id' => $lucas_id], null);
            }
        });
    }

    /**
     * Cuántas tareas de Juan abiertas tiene el lead (las que se cierran al reclasificarlo).
     *
     * @param Lead $lead
     *
     * @return int
     */
    private function tareas_de_juan_abiertas(Lead $lead): int
    {
        return (int) \App\Models\AdminTask::query()
            ->where('lead_id', (int) $lead->id)
            ->whereIn('created_via', ['embudo_prueba_creada', 'embudo_impl_pedida', 'embudo_acepto_probar', 'embudo_pedido_agenda'])
            ->where('is_done', false)
            ->count();
    }
}
