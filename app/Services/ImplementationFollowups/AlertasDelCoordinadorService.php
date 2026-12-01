<?php

namespace App\Services\ImplementationFollowups;

use App\Helpers\AppTime;
use App\Models\Client;
use App\Models\ImplementationFollowup;
use App\Models\ImplementationFollowupEvent;
use Illuminate\Support\Facades\DB;

/**
 * Las ALERTAS del seguimiento de implementaciones que verifica el Coordinador (misión `seguimiento-implementacion-contextual`,
 * 1/12/2026): el Coordinador es el dueño del seguimiento y de verificar que cada aviso se atendió.
 *
 * Una alerta es un evento del seguimiento que le avisó a Lucas (`data.aviso_a_lucas`: `frenado`, `fallido`, el pedido de Martín,
 * el envío incierto y los nuevos `entrega_fallida` y `entrega_revisar`) que todavía no tiene `data.verificacion`. El push a Lucas sigue
 * saliendo igual; esto sólo lleva la cuenta de qué falta mirar. Verificar guarda `data.verificacion = {at, por: 'coordinador', nota}` y
 * es idempotente: verificar de nuevo no cambia nada.
 */
class AlertasDelCoordinadorService
{
    /** Cuántos eventos recientes se revisan al listar (los avisos viejos sin verificar ya no son accionables). */
    const EVENTOS_A_REVISAR = 300;

    /**
     * Las alertas sin verificar, de la más vieja a la más nueva.
     *
     * @return array<int, array<string, mixed>> `{evento_id, client_id, client_name, seguimiento_id, kind, motivo, texto, at, aviso}`.
     */
    public function pendientes(): array
    {
        $eventos = ImplementationFollowupEvent::query()
            ->where('data', 'like', '%aviso_a_lucas%')
            ->orderByDesc('id')
            ->limit(self::EVENTOS_A_REVISAR)
            ->get()
            ->reverse()
            ->values();

        $seguimientos = ImplementationFollowup::whereIn('id', $eventos->pluck('implementation_followup_id')->unique()->all())->get()->keyBy('id');
        $clientes     = Client::whereIn('id', $seguimientos->pluck('client_id')->unique()->all())->get()->keyBy('id');

        $alertas = [];
        foreach ($eventos as $evento) {
            $datos = is_array($evento->data) ? $evento->data : [];

            if (! isset($datos['aviso_a_lucas']) || isset($datos['verificacion']) || ! isset($seguimientos[$evento->implementation_followup_id])) {
                continue;
            }

            $seguimiento = $seguimientos[$evento->implementation_followup_id];
            $aviso       = is_array($datos['aviso_a_lucas']) ? $datos['aviso_a_lucas'] : [];
            $client      = isset($clientes[$seguimiento->client_id]) ? $clientes[$seguimiento->client_id] : null;

            $alertas[] = [
                'evento_id'      => (int) $evento->id,
                'client_id'      => (int) $seguimiento->client_id,
                'client_name'    => $client === null ? null : $client->resolve_display_name(),
                'seguimiento_id' => (int) $seguimiento->id,
                'kind'           => (string) $evento->kind,
                'motivo'         => isset($aviso['motivo']) && $aviso['motivo'] !== '' ? (string) $aviso['motivo'] : (isset($datos['motivo']) ? (string) $datos['motivo'] : (string) $evento->kind),
                'texto'          => isset($aviso['texto']) && $aviso['texto'] !== '' ? (string) $aviso['texto'] : (string) $evento->detail,
                'at'             => $evento->created_at === null ? null : $evento->created_at->toIso8601String(),
                'aviso'          => ['aceptados' => isset($aviso['aceptados']) ? (int) $aviso['aceptados'] : null],
            ];
        }

        return $alertas;
    }

    /**
     * Verifica una alerta: `data.verificacion = {at, por, nota}`. Verificar una ya verificada devuelve lo que había, sin cambiarla.
     *
     * @param int    $evento_id El evento de la alerta.
     * @param string $nota      Qué se miró y qué se decidió.
     *
     * @return array<string, mixed> `{evento_id, verificacion, ya_estaba}`.
     *
     * @throws SeguimientoException 404 `sin_alerta` si el evento no existe o no avisó a Lucas.
     */
    public function verificar($evento_id, $nota): array
    {
        return DB::transaction(function () use ($evento_id, $nota) {
            $evento = ImplementationFollowupEvent::where('id', (int) $evento_id)->lockForUpdate()->first();
            $datos  = $evento !== null && is_array($evento->data) ? $evento->data : [];

            if ($evento === null || ! isset($datos['aviso_a_lucas'])) {
                throw new SeguimientoException(404, 'sin_alerta', 'No existe una alerta con el evento ' . (int) $evento_id . '. No se cambió nada.');
            }

            if (isset($datos['verificacion'])) {
                return ['evento_id' => (int) $evento->id, 'verificacion' => $datos['verificacion'], 'ya_estaba' => true];
            }

            $datos['verificacion'] = ['at' => AppTime::now()->toIso8601String(), 'por' => 'coordinador', 'nota' => mb_substr(trim((string) $nota), 0, 500)];
            $evento->data          = $datos;
            $evento->save();

            return ['evento_id' => (int) $evento->id, 'verificacion' => $datos['verificacion'], 'ya_estaba' => false];
        });
    }
}
