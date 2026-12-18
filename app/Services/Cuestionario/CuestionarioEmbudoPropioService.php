<?php

namespace App\Services\Cuestionario;

use App\Models\Lead;
use App\Services\Diagnostico\DiagnosticoWhatsappSettings;
use App\Services\LeadOrigenService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Embudo propio del diagnóstico web (misión diagnostico-embudo-propio, U2, Lucas 18/12/2026).
 *
 * El lead que CREA el diagnóstico se marca con `leads.fuera_del_embudo_motivo = diagnostico_web` (columna que ya frena los seguimientos programados y los
 * pasos del embudo). Con esa marca, y sin `ctwa_clid`, el módulo Leads no lo lista ni lo cuenta, no se le crea la tarjeta de «Calificados» y no le corren
 * Martín, la bienvenida ni los seguimientos del WhatsApp: su embudo es el módulo Diagnósticos. Esta clase concentra dos cosas:
 *
 *  1. la decisión al crear el lead ({@see motivo_para_un_lead_nuevo()}) y la de la tarjeta ({@see debe_quedar_sin_tarjeta()});
 *  2. la separación de los datos que ya existen (comando `diagnostico:separar-leads`): {@see candidatos()}, {@see marcar()} y {@see revertir()}.
 *
 * Un lead que YA existía nunca se marca desde el endpoint público (regla de seguridad: con un teléfono ajeno nadie puede sacar a un lead de Leads).
 */
class CuestionarioEmbudoPropioService
{
    /** Tolerancia, en segundos, entre `leads.created_at` y el primer diagnóstico del lead para decir que lo creó el diagnóstico. */
    const TOLERANCIA_SEGUNDOS = 120;

    /**
     * El motivo con el que se marca a un lead que nace con el diagnóstico, o null si el interruptor está apagado (se crea como siempre).
     *
     * @return string|null
     */
    public function motivo_para_un_lead_nuevo(): ?string
    {
        return DiagnosticoWhatsappSettings::embudo_propio_activo() ? Lead::FUERA_DEL_EMBUDO_DIAGNOSTICO : null;
    }

    /**
     * ¿Hay que saltearse la tarjeta de «Calificados» de este lead? Sí si el interruptor está prendido y es un lead del embudo propio del diagnóstico.
     * Con el interruptor apagado la tarjeta nace como antes de la misión.
     *
     * @param Lead $lead
     *
     * @return bool
     */
    public function debe_quedar_sin_tarjeta(Lead $lead): bool
    {
        return DiagnosticoWhatsappSettings::embudo_propio_activo() && $lead->es_del_embudo_diagnostico();
    }

    /**
     * Los leads que hoy cumplen la definición de «creado por el diagnóstico» y todavía no están marcados: origen `landing`, sin `ctwa_clid`, sin
     * `fuera_del_embudo_motivo`, con algún diagnóstico no eliminado y creados a ±120 s del diagnóstico más viejo del lead (aunque ese esté eliminado:
     * lo que importa es quién creó el lead).
     *
     * @return array<int, array{id: int, lead_creado: string, primer_diagnostico: string, diferencia_segundos: int}> Ordenados por id.
     */
    public function candidatos(): array
    {
        $filas = DB::table('lead_cuestionarios')
            ->join('leads', 'leads.id', '=', 'lead_cuestionarios.lead_id')
            ->where('leads.origen', LeadOrigenService::ORIGEN_LANDING)
            ->where(function ($sin_clic) {
                $sin_clic->whereNull('leads.ctwa_clid')->orWhere('leads.ctwa_clid', '');
            })
            ->where(function ($sin_motivo) {
                $sin_motivo->whereNull('leads.fuera_del_embudo_motivo')->orWhere('leads.fuera_del_embudo_motivo', '');
            })
            ->groupBy('leads.id', 'leads.created_at')
            ->havingRaw('SUM(CASE WHEN lead_cuestionarios.eliminado_at IS NULL THEN 1 ELSE 0 END) > 0')
            ->orderBy('leads.id')
            ->select('leads.id as id', 'leads.created_at as lead_creado', DB::raw('MIN(lead_cuestionarios.created_at) as primer_diagnostico'))
            ->get();

        $candidatos = [];
        foreach ($filas as $fila) {
            $diferencia = abs(Carbon::parse($fila->lead_creado)->diffInSeconds(Carbon::parse($fila->primer_diagnostico), false));
            if ($diferencia > self::TOLERANCIA_SEGUNDOS) {
                continue;
            }
            $candidatos[] = [
                'id'                  => (int) $fila->id,
                'lead_creado'         => (string) $fila->lead_creado,
                'primer_diagnostico'  => (string) $fila->primer_diagnostico,
                'diferencia_segundos' => (int) $diferencia,
            ];
        }

        return $candidatos;
    }

    /**
     * Marca como del embudo propio a los leads indicados (sólo si siguen sin motivo). No toca tarjetas, `claude_auto_reply` ni nada más.
     *
     * @param array<int, int> $ids Ids de lead.
     *
     * @return int Cuántos se marcaron.
     */
    public function marcar(array $ids): int
    {
        if (empty($ids)) {
            return 0;
        }

        $total = 0;
        foreach (array_chunk($ids, 200) as $tanda) {
            $total += DB::table('leads')
                ->whereIn('id', $tanda)
                ->where(function ($sin_motivo) {
                    $sin_motivo->whereNull('fuera_del_embudo_motivo')->orWhere('fuera_del_embudo_motivo', '');
                })
                ->update(['fuera_del_embudo_motivo' => Lead::FUERA_DEL_EMBUDO_DIAGNOSTICO]);
        }

        return $total;
    }

    /**
     * Los ids de los leads marcados del embudo propio (candidatos a revertir).
     *
     * @return array<int, int>
     */
    public function marcados(): array
    {
        return DB::table('leads')
            ->where('fuera_del_embudo_motivo', Lead::FUERA_DEL_EMBUDO_DIAGNOSTICO)
            ->orderBy('id')
            ->pluck('id')
            ->map(function ($id) {
                return (int) $id;
            })
            ->all();
    }

    /**
     * Limpia la marca de los leads indicados, sólo si es `diagnostico_web` (cualquier otro motivo, como `cliente_soporte`, no se toca).
     *
     * @param array<int, int> $ids Ids de lead.
     *
     * @return int Cuántos se limpiaron.
     */
    public function revertir(array $ids): int
    {
        if (empty($ids)) {
            return 0;
        }

        $total = 0;
        foreach (array_chunk($ids, 200) as $tanda) {
            $total += DB::table('leads')
                ->whereIn('id', $tanda)
                ->where('fuera_del_embudo_motivo', Lead::FUERA_DEL_EMBUDO_DIAGNOSTICO)
                ->update(['fuera_del_embudo_motivo' => null]);
        }

        return $total;
    }
}
