<?php

namespace App\Services;

use App\Helpers\AppTime;
use App\Models\CorreccionAuditada;
use App\Models\SupportMessage;
use Illuminate\Support\Facades\DB;

/**
 * Carril AUDITABLE para corregir la entrega REAL de un mensaje de soporte histórico (misión entrega-real-compromisos, ronda 3, 1/12/2026).
 *
 * El caso: Meta aceptó el mensaje (`delivered_at` = hora de aceptación) y horas después Kapso informó `failed` 131042, pero el admin anterior al
 * arreglo no guardó nada de eso: sin `whatsapp_delivery_status` ni `whatsapp_send_error`. «Aceptado no es entregado». Este carril deja la verdad
 * sin SQL ni tinker: motivo, solicitante, auditoría en `correcciones_auditadas` (antes/después, sin teléfonos ni nombres) y `dry_run` por defecto.
 *
 * Qué hace con `estado = fallido` ({@see self::DESTINOS}):
 *  - `whatsapp_delivery_status = 'fallido'`;
 *  - `whatsapp_send_error` con el formato de {@see WhatsappErrorDeMeta} (`Código 131042 — <texto>`), sólo si estaba vacío;
 *  - NO toca `delivered_at` (es otra cosa: la hora de aceptación) y NO setea `whatsapp_delivered_at` (nunca hubo entrega real);
 *  - si el mensaje es el empujón de un hito de la prueba, la fila pasa a `revisar` ({@see PruebaWhatsappService::marcar_hito_para_revisar()}).
 *
 * Qué NO hace, a propósito: no envía nada, no crea tareas, no registra el fallo en `whatsapp_fallos_de_entrega` ni dispara la alerta de racha
 * (es una corrección HISTÓRICA: avisar de un fallo de hace horas como si fuera nuevo mezclaría la racha actual con la vieja) y no dispara
 * eventos de WhatsApp ni de tiempo real.
 *
 * Una entrega real (`entregado`/`leido` o `whatsapp_delivered_at` con valor) nunca se pisa: 409.
 */
class SoporteEntregaCorreccionService
{
    /** Los únicos destinos válidos: una entrega real jamás se inventa por este carril. */
    const DESTINOS = ['fallido'];

    /**
     * Corrige la entrega de un mensaje saliente de soporte.
     *
     * @param SupportMessage       $mensaje
     * @param array<string, mixed> $datos   `estado`, `motivo`, `solicitante` y opcionales `codigo` (entero) y `texto`.
     * @param bool                 $simular true = no escribe nada.
     * @param string|null          $ip      IP de quien pide (para la auditoría).
     *
     * @return array{http: int, body: array<string, mixed>} Código HTTP y cuerpo de la respuesta.
     */
    public function corregir(SupportMessage $mensaje, array $datos, bool $simular, $ip = null): array
    {
        /* Sólo mensajes salientes de admin que salieron por WhatsApp (tienen wamid): un entrante o uno sin wamid no tiene entrega que corregir. */
        if ((string) $mensaje->sender_type !== 'admin' || trim((string) $mensaje->whatsapp_message_id) === '') {
            return ['http' => 422, 'body' => [
                'message' => 'Este carril sólo corrige mensajes salientes de soporte que salieron por WhatsApp (con whatsapp_message_id).',
                'errors'  => ['id' => ['El mensaje ' . (int) $mensaje->id . ' no es un saliente de admin con whatsapp_message_id.']],
            ]];
        }

        /* Una entrega real no se pisa nunca. */
        if ($this->tiene_entrega_real($mensaje)) {
            return ['http' => 409, 'body' => [
                'message' => 'El mensaje ya tiene una entrega real (' . (string) $mensaje->whatsapp_delivery_status . '): no se pisa.',
                'code'    => 'entrega_real_existente',
            ]];
        }

        $destino = (string) $datos['estado'];
        $motivo  = trim((string) $datos['motivo']);
        $codigo  = isset($datos['codigo']) && $datos['codigo'] !== '' ? (int) $datos['codigo'] : null;
        $texto   = isset($datos['texto']) ? trim((string) $datos['texto']) : '';
        $clave   = sha1('support_message|' . (int) $mensaje->id . '|' . $destino . '|' . (string) $codigo . '|' . $texto . '|' . $motivo);

        /* Idempotencia: el mismo pedido sobre un mensaje ya corregido no deja otra fila de auditoría ni cambia nada. */
        $ya_estaba = (string) $mensaje->whatsapp_delivery_status === $destino
            && CorreccionAuditada::query()->where('clave', $clave)->where('objeto', CorreccionAuditada::OBJETO_SUPPORT_MESSAGE)->exists();
        if ($ya_estaba) {
            return ['http' => 200, 'body' => [
                'dry_run'   => $simular,
                'ya_estaba' => true,
                'message'   => 'El mensaje ya estaba corregido con estos mismos datos: no se cambió nada.',
                'model'     => $this->foto($mensaje),
            ]];
        }

        $error_de_meta = $this->texto_del_error($codigo, $texto);

        if ($simular) {
            return ['http' => 200, 'body' => [
                'dry_run'   => true,
                'message'   => 'Simulación: no se escribió nada. Mandá dry_run=false para corregirlo.',
                'que_haria' => [
                    'support_message_id'      => (int) $mensaje->id,
                    'estado_actual'           => $mensaje->whatsapp_delivery_status,
                    'pasaria_a'               => $destino,
                    'whatsapp_send_error'     => trim((string) $mensaje->whatsapp_send_error) === '' ? $error_de_meta : 'se conserva el que ya tiene',
                    'delivered_at'            => 'no se toca (es la hora de aceptación, no una entrega)',
                    'whatsapp_delivered_at'   => 'queda nulo (nunca hubo entrega real)',
                    'marcaria_hito_en_revisar' => $this->hay_hito_enviado((int) $mensaje->id),
                    'no_hace'                 => 'No envía nada, no crea tareas ni dispara la alerta de racha (corrección histórica).',
                ],
            ]];
        }

        $correccion = DB::transaction(function () use ($mensaje, $destino, $motivo, $datos, $clave, $ip, $error_de_meta) {
            $bloqueado = SupportMessage::query()->lockForUpdate()->find((int) $mensaje->id);

            /* Entre el chequeo y el candado pudo llegar un `delivered` del webhook: nunca se lo pisa. */
            if ($this->tiene_entrega_real($bloqueado)) {
                return null;
            }

            $antes       = $this->foto($bloqueado);
            $cambios     = ['whatsapp_delivery_status' => $destino];
            if ($error_de_meta !== '' && trim((string) $bloqueado->whatsapp_send_error) === '') {
                $cambios['whatsapp_send_error'] = mb_substr($error_de_meta, 0, 1000);
            }
            /* Query builder: no toca `updated_at` ni dispara eventos del modelo; `delivered_at` y `whatsapp_delivered_at` quedan como estaban. */
            DB::table('support_messages')->where('id', (int) $bloqueado->id)->update($cambios + ['updated_at' => AppTime::now()]);

            /* Si era el empujón de un hito de la prueba, la fila deja de contar como avisada. */
            app(PruebaWhatsappService::class)->marcar_hito_para_revisar((int) $bloqueado->id, $error_de_meta);

            $despues = $this->foto(SupportMessage::query()->find((int) $bloqueado->id));

            return CorreccionAuditada::create([
                'objeto'      => CorreccionAuditada::OBJETO_SUPPORT_MESSAGE,
                'objeto_id'   => (int) $bloqueado->id,
                'accion'      => CorreccionAuditada::ACCION_CORREGIR,
                'antes'       => json_encode($antes, JSON_UNESCAPED_UNICODE),
                'despues'     => json_encode($despues, JSON_UNESCAPED_UNICODE),
                'motivo'      => $motivo,
                'solicitante' => mb_substr((string) $datos['solicitante'], 0, 60),
                'clave'       => $clave,
                'ip'          => $ip !== null ? mb_substr((string) $ip, 0, 45) : null,
            ]);
        });

        if ($correccion === null) {
            return ['http' => 409, 'body' => [
                'message' => 'Mientras se corregía llegó una entrega real del webhook: no se pisa.',
                'code'    => 'entrega_real_existente',
            ]];
        }

        return ['http' => 200, 'body' => [
            'dry_run'    => false,
            'model'      => $this->foto(SupportMessage::query()->find((int) $mensaje->id)),
            'correccion' => [
                'id'          => (int) $correccion->id,
                'antes'       => json_decode((string) $correccion->antes, true),
                'despues'     => json_decode((string) $correccion->despues, true),
                'motivo'      => (string) $correccion->motivo,
                'solicitante' => (string) $correccion->solicitante,
                'created_at'  => $correccion->created_at->format('Y-m-d H:i:s'),
            ],
        ]];
    }

    /**
     * ¿El mensaje ya tiene una entrega real? (`entregado`/`leido` o `whatsapp_delivered_at` con valor).
     *
     * @param SupportMessage $mensaje
     *
     * @return bool
     */
    private function tiene_entrega_real(SupportMessage $mensaje): bool
    {
        return in_array((string) $mensaje->whatsapp_delivery_status, ['entregado', 'leido'], true) || $mensaje->whatsapp_delivered_at !== null;
    }

    /**
     * ¿Hay una fila de hito de la prueba en `enviado` apuntando a este mensaje? (para decir en el dry_run qué pasaría).
     *
     * @param int $support_message_id
     *
     * @return bool
     */
    private function hay_hito_enviado(int $support_message_id): bool
    {
        return \App\Models\PruebaWhatsappEnvio::query()
            ->where('support_message_id', $support_message_id)
            ->where('plantilla', 'like', PruebaPlantillasService::PASO_PREFIJO . '%')
            ->where('estado', \App\Models\PruebaWhatsappEnvio::ESTADO_ENVIADO)
            ->exists();
    }

    /**
     * El texto del error con el mismo formato que {@see WhatsappErrorDeMeta} (`Código 131042 — <texto>`); vacío si no vino ni código ni texto.
     *
     * @param int|null $codigo
     * @param string   $texto
     *
     * @return string
     */
    private function texto_del_error($codigo, string $texto): string
    {
        $error = [];
        if ($codigo !== null) {
            $error['code'] = $codigo;
        }
        if ($texto !== '') {
            $error['title'] = $texto;
        }
        if ($error === []) {
            return '';
        }

        return WhatsappErrorDeMeta::extraer(['errors' => [$error]])['texto'];
    }

    /**
     * La foto del mensaje que va a la auditoría y a la respuesta: sólo estados, horas y ids (nunca teléfonos, nombres ni el cuerpo).
     *
     * @param SupportMessage|null $mensaje
     *
     * @return array<string, mixed>
     */
    private function foto($mensaje): array
    {
        if ($mensaje === null) {
            return [];
        }

        return [
            'id'                       => (int) $mensaje->id,
            'support_ticket_id'        => (int) $mensaje->support_ticket_id,
            'delivered_at'             => $mensaje->delivered_at !== null ? $mensaje->delivered_at->format('Y-m-d H:i:s') : null,
            'whatsapp_delivery_status' => $mensaje->whatsapp_delivery_status,
            'whatsapp_delivered_at'    => $mensaje->whatsapp_delivered_at !== null ? $mensaje->whatsapp_delivered_at->format('Y-m-d H:i:s') : null,
            'whatsapp_seen_at'         => $mensaje->whatsapp_seen_at !== null ? $mensaje->whatsapp_seen_at->format('Y-m-d H:i:s') : null,
            'whatsapp_send_error'      => $mensaje->whatsapp_send_error,
        ];
    }
}
