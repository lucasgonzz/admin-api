<?php

namespace App\Services\Cuestionario;

use App\Models\Admin;
use App\Models\LeadCuestionario;
use App\Models\WhatsappWebEnvio;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Eliminar un diagnóstico web desde el módulo «Diagnósticos» (misión diagnosticos-conversacion-sugerencia, Lucas 17/12/2026).
 *
 * El borrado es LÓGICO y reversible: se llena `eliminado_at` (SoftDeletes del modelo) y quién lo hizo, y los envíos por WhatsApp Web todavía `programado`
 * de ese diagnóstico se cancelan para que no salgan después. No toca el Lead del CRM, las sugerencias ni los mensajes del chat personal. Todo el resto
 * del sistema deja de ver el diagnóstico por el global scope del modelo.
 *
 * Volver atrás (sin pantalla): `LeadCuestionario::withTrashed()->find($id)->restore()`; los envíos cancelados no se reactivan.
 */
class CuestionarioEliminacionService
{
    /**
     * Elimina un diagnóstico y cancela sus envíos pendientes, todo en una transacción.
     *
     * @param int   $id    Id del diagnóstico.
     * @param Admin $admin Admin que lo elimina.
     *
     * @return array{status: int, body: array<string, mixed>} 200 con `{eliminado, id, eliminado_at, envios_cancelados}`; 404 con `{message, code: cuestionario_inexistente}`
     *                                                       si no existe o ya estaba eliminado.
     */
    public function eliminar(int $id, Admin $admin): array
    {
        return DB::transaction(function () use ($id, $admin) {
            /* El scope de SoftDeletes ya deja afuera los eliminados: uno ya eliminado se trata igual que uno que no existe. */
            $cuestionario = LeadCuestionario::query()->whereKey($id)->lockForUpdate()->first();
            if ($cuestionario === null) {
                return [
                    'status' => 404,
                    'body'   => ['message' => 'No hay un diagnóstico con ese id.', 'code' => 'cuestionario_inexistente'],
                ];
            }

            $ahora = Carbon::now();

            /* Quién lo eliminó queda guardado antes del delete(), que llena `eliminado_at`. */
            $cuestionario->eliminado_por_admin_id = (int) $admin->id;
            $cuestionario->save();
            $cuestionario->delete();

            /* UPDATE condicional: sólo los `programado` (uno que el worker ya reclamó no se toca acá; al reclamarse de nuevo se cancela en la cola). */
            $cancelados = WhatsappWebEnvio::query()
                ->where('lead_cuestionario_id', (int) $cuestionario->id)
                ->where('estado', WhatsappWebEnvio::ESTADO_PROGRAMADO)
                ->update([
                    'estado'                 => WhatsappWebEnvio::ESTADO_CANCELADO,
                    'cancelado_por_admin_id' => (int) $admin->id,
                    'cancelado_at'           => $ahora->toDateTimeString(),
                    'updated_at'             => $ahora->toDateTimeString(),
                ]);

            /* Sin datos personales: sólo ids y la cantidad. */
            Log::info('Diagnóstico eliminado.', ['cuestionario_id' => $cuestionario->id, 'admin_id' => $admin->id, 'envios_cancelados' => $cancelados]);

            return [
                'status' => 200,
                'body'   => [
                    'eliminado'         => true,
                    'id'                => (int) $cuestionario->id,
                    'eliminado_at'      => $ahora->toIso8601String(),
                    'envios_cancelados' => (int) $cancelados,
                ],
            ];
        });
    }
}
