<?php

namespace App\Services\ImplementationFollowups;

use App\Models\ImplementationFollowup;
use App\Models\ImplementationFollowupEvent;
use App\Models\SupportMessage;
use Carbon\Carbon;

/**
 * La ENTREGA REAL de lo que mandó el seguimiento (misión `seguimiento-implementacion-contextual`, 1/12/2026, alcance 5): que la API
 * de WhatsApp haya aceptado un mensaje NO es que le llegó al cliente. Nada del seguimiento se da por dicho sin entrega.
 *
 * Al enviar, el evento `enviado` queda con `data.entrega = 'enviado'` (la escala de `entrega-real-compromisos`: `enviado`,
 * `entregado`, `leido`, `fallido`; esta misión suma `revisar`). El webhook de WhatsApp escribe el estado real en
 * `support_messages.whatsapp_delivery_status`; este servicio lo cruza (por `data.message_id` = `support_messages.id`) en cada
 * vuelta del comando y de `pending`/`claim`, SIN tocar el webhook:
 *
 *  - `entregado` / `leido`: un evento `entregado` (una sola vez por envío) y el `enviado` pasa a ese estado (no retrocede de `leido`).
 *  - `fallido`: no le llegó. Un evento `entrega_fallida`, el contador sin respuesta vuelve a bajar (un mensaje que no llegó no es «uno
 *    sin respuesta»), el próximo vence en 2 días hábiles, y aviso a Lucas. 🔴 NUNCA reenvía. Dos fallidas seguidas frenan el seguimiento.
 *  - sin estado a las 24 horas: un evento `entrega_revisar` y un aviso (una sola vez por envío); si después llega el estado real, se
 *    actualiza igual.
 *
 * Es idempotente: cada envío deja como mucho un evento por estado y marca `data.entrega_conciliada_at` cuando llegó a un estado final.
 * Corre con la fila del seguimiento ya bloqueada por quien llama.
 */
class EntregaDelSeguimientoService
{
    /** Los estados de entrega, de menos a más (el ranking no retrocede). */
    const ESTADOS = ['enviado' => 0, 'revisar' => 1, 'entregado' => 2, 'leido' => 3];

    /** Horas sin estado de WhatsApp a partir de las cuales un envío se marca para revisar. */
    const HORAS_PARA_REVISAR = 24;

    /** Cuántos días hacia atrás se miran los envíos (más viejos ya no se reconcilian). */
    const DIAS_A_MIRAR = 14;

    /** Cuántas fallas de entrega seguidas frenan el seguimiento (la segunda). */
    const FALLAS_QUE_FRENAN = 2;

    /**
     * Reconcilia los envíos recientes del seguimiento con el estado de entrega que dejó el webhook.
     *
     * @param ImplementationFollowup $followup La fila (bloqueada por el llamador; esta función la modifica y la guarda si hace falta).
     * @param Carbon                 $ahora    Ahora, en hora de Argentina.
     *
     * @return array{avisos: array<int, array{0: string, 1: string, 2: mixed}>, frenar: array<string, string>|null} Los avisos para mandar
     *         DESPUÉS del commit y, si corresponde, el frenado que tiene que aplicar quien llama.
     */
    public function reconciliar(ImplementationFollowup $followup, Carbon $ahora): array
    {
        $resultado = ['avisos' => [], 'frenar' => null];

        $envios = ImplementationFollowupEvent::where('implementation_followup_id', $followup->id)
            ->where('kind', ImplementationFollowupEvent::KIND_ENVIADO)
            ->where('created_at', '>=', $ahora->copy()->subDays(self::DIAS_A_MIRAR))
            ->orderBy('id')
            ->get();

        foreach ($envios as $envio) {
            $datos = is_array($envio->data) ? $envio->data : [];

            if (isset($datos['entrega_conciliada_at']) || ! isset($datos['message_id']) || $datos['message_id'] === null) {
                continue;
            }

            $mensaje = SupportMessage::find((int) $datos['message_id']);
            if ($mensaje === null) {
                continue;
            }

            $real = (string) $mensaje->whatsapp_delivery_status;

            if ($real === 'fallido') {
                $this->al_fallar($followup, $envio, $mensaje, $ahora, $resultado);
            } elseif (in_array($real, ['entregado', 'leido'], true)) {
                $this->al_entregarse($followup, $envio, $real, $ahora);
            } elseif ($real === '' && $envio->created_at->lte($ahora->copy()->subHours(self::HORAS_PARA_REVISAR)) && ! isset($datos['entrega_revisar_at'])) {
                $this->al_quedar_sin_estado($followup, $envio, $ahora, $resultado);
            }
        }

        return $resultado;
    }

    /**
     * `entregado` o `leido`: un evento `entregado` (una sola vez por envío) y el estado del `enviado`, sin retroceder.
     *
     * @param ImplementationFollowup      $followup La fila.
     * @param ImplementationFollowupEvent $envio    El evento `enviado`.
     * @param string                      $real     `entregado` o `leido`.
     * @param Carbon                      $ahora    Ahora.
     *
     * @return void
     */
    protected function al_entregarse(ImplementationFollowup $followup, ImplementationFollowupEvent $envio, $real, Carbon $ahora): void
    {
        $datos  = is_array($envio->data) ? $envio->data : [];
        $actual = isset($datos['entrega']) ? (string) $datos['entrega'] : 'enviado';

        if (isset(self::ESTADOS[$actual]) && self::ESTADOS[$actual] >= self::ESTADOS[$real]) {
            return;
        }

        /* Un solo evento `entregado` por envío, aunque el estado pase de entregado a leído. */
        $ya_aviso = false;
        foreach (ImplementationFollowupEvent::where('implementation_followup_id', $followup->id)->where('kind', ImplementationFollowupEvent::KIND_ENTREGADO)->get() as $previo) {
            if (is_array($previo->data) && isset($previo->data['evento_envio_id']) && (int) $previo->data['evento_envio_id'] === (int) $envio->id) {
                $ya_aviso = true;
            }
        }

        if (! $ya_aviso) {
            ImplementationFollowupEvent::create([
                'implementation_followup_id' => (int) $followup->id,
                'kind'                       => ImplementationFollowupEvent::KIND_ENTREGADO,
                'source'                     => ImplementationFollowupEvent::SOURCE_SISTEMA,
                'detail'                     => 'WhatsApp confirmó que el seguimiento le ' . ($real === 'leido' ? 'llegó y lo leyó.' : 'llegó.'),
                'data'                       => ['evento_envio_id' => (int) $envio->id, 'estado' => $real, 'at' => $ahora->toIso8601String()],
                'support_ticket_id'          => $envio->support_ticket_id,
            ]);
        }

        $datos['entrega'] = $real;
        if ($real === 'leido') {
            $datos['entrega_conciliada_at'] = $ahora->toIso8601String();
        }
        $envio->data = $datos;
        $envio->save();
    }

    /**
     * `fallido`: no le llegó. Evento `entrega_fallida`, un sin-respuesta menos, el próximo vence en 2 días hábiles y aviso (o frenado
     * si es la segunda seguida). Nunca reenvía.
     *
     * @param ImplementationFollowup      $followup  La fila.
     * @param ImplementationFollowupEvent $envio     El evento `enviado`.
     * @param SupportMessage              $mensaje   El mensaje de soporte que WhatsApp devolvió fallido.
     * @param Carbon                      $ahora     Ahora.
     * @param array<string, mixed>        $resultado Se le agregan los avisos y el frenado.
     *
     * @return void
     */
    protected function al_fallar(ImplementationFollowup $followup, ImplementationFollowupEvent $envio, SupportMessage $mensaje, Carbon $ahora, array &$resultado): void
    {
        /* ¿La falla anterior de entrega fue la última noticia de entrega del seguimiento? Entonces ésta es la segunda seguida. */
        $anterior = ImplementationFollowupEvent::where('implementation_followup_id', $followup->id)
            ->whereIn('kind', [ImplementationFollowupEvent::KIND_ENTREGADO, ImplementationFollowupEvent::KIND_ENTREGA_FALLIDA])
            ->orderByDesc('id')->first();
        $segunda_seguida = $anterior !== null && $anterior->kind === ImplementationFollowupEvent::KIND_ENTREGA_FALLIDA;

        $codigo = trim((string) $mensaje->whatsapp_send_error);
        $codigo = $codigo === '' ? null : mb_substr($codigo, 0, 300);

        $evento = ImplementationFollowupEvent::create([
            'implementation_followup_id' => (int) $followup->id,
            'kind'                       => ImplementationFollowupEvent::KIND_ENTREGA_FALLIDA,
            'source'                     => ImplementationFollowupEvent::SOURCE_SISTEMA,
            'detail'                     => 'WhatsApp informó que el seguimiento NO le llegó al cliente' . ($codigo !== null ? ' (' . $codigo . ')' : '') . '. No se reenvía solo.',
            'data'                       => ['evento_envio_id' => (int) $envio->id, 'codigo' => $codigo, 'at' => $ahora->toIso8601String()],
            'support_ticket_id'          => $envio->support_ticket_id,
        ]);

        $datos                          = is_array($envio->data) ? $envio->data : [];
        $datos['entrega']               = 'fallido';
        $datos['codigo']                = $codigo;
        $datos['entrega_conciliada_at'] = $ahora->toIso8601String();
        $envio->data                    = $datos;
        $envio->save();

        /* Un mensaje que no llegó no es «uno sin respuesta»: el contador baja y el próximo corre 2 días hábiles. Sin reenvío. */
        $followup->unanswered_count = max(0, (int) $followup->unanswered_count - 1);
        $followup->next_due_at      = DiasHabiles::sumar($ahora, (int) $followup->interval_business_days);
        $followup->save();

        $texto = 'El seguimiento NO le llegó al cliente (WhatsApp lo devolvió fallido' . ($codigo !== null ? ': ' . $codigo : '') . '). No se reenvía solo: el próximo vence en '
            . (int) $followup->interval_business_days . ' días hábiles. Mirá el ticket y decidí si se reintenta por otro lado.';

        if ($segunda_seguida) {
            $resultado['frenar'] = [
                'motivo'  => 'entrega_fallida',
                'detalle' => 'Frenado: ' . self::FALLAS_QUE_FRENAN . ' seguimientos seguidos que WhatsApp no le entregó. No se le escribe más hasta que conteste o Lucas lo reactive.',
                'aviso'   => self::FALLAS_QUE_FRENAN . ' seguimientos seguidos no le llegaron al cliente (WhatsApp los devolvió fallidos): Martín frenó. Hay que mirar el teléfono o la cuenta de WhatsApp.',
            ];

            return;
        }

        $resultado['avisos'][] = ['entrega_fallida', $texto, $evento];
    }

    /**
     * Sin estado de WhatsApp pasadas 24 horas: se marca para revisar (una sola vez por envío) y se avisa.
     *
     * @param ImplementationFollowup      $followup  La fila.
     * @param ImplementationFollowupEvent $envio     El evento `enviado`.
     * @param Carbon                      $ahora     Ahora.
     * @param array<string, mixed>        $resultado Se le agrega el aviso.
     *
     * @return void
     */
    protected function al_quedar_sin_estado(ImplementationFollowup $followup, ImplementationFollowupEvent $envio, Carbon $ahora, array &$resultado): void
    {
        $evento = ImplementationFollowupEvent::create([
            'implementation_followup_id' => (int) $followup->id,
            'kind'                       => ImplementationFollowupEvent::KIND_ENTREGA_REVISAR,
            'source'                     => ImplementationFollowupEvent::SOURCE_SISTEMA,
            'detail'                     => 'Pasaron ' . self::HORAS_PARA_REVISAR . ' horas y WhatsApp no informó si el seguimiento le llegó al cliente.',
            'data'                       => ['evento_envio_id' => (int) $envio->id, 'at' => $ahora->toIso8601String()],
            'support_ticket_id'          => $envio->support_ticket_id,
        ]);

        $datos                       = is_array($envio->data) ? $envio->data : [];
        $datos['entrega']            = 'revisar';
        $datos['entrega_revisar_at'] = $ahora->toIso8601String();
        $envio->data                 = $datos;
        $envio->save();

        $resultado['avisos'][] = ['entrega_revisar', 'Pasaron ' . self::HORAS_PARA_REVISAR . ' horas y WhatsApp no confirmó si el seguimiento le llegó al cliente. Mirá el ticket antes de darlo por dicho.', $evento];
    }
}
