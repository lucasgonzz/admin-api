<?php

namespace App\Services;

use App\Helpers\AppTime;
use App\Models\CorreccionAuditada;
use App\Models\LeadCompromiso;
use App\Models\LeadMessage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Los dos carriles AUDITABLES sobre un compromiso (misión entrega-real-compromisos, 1/12/2026): corregir su estado y reintentar su
 * envío. Los dos exigen motivo y solicitante, dejan una fila en `correcciones_auditadas` y se simulan por defecto (`dry_run`).
 *
 * Existen para que ninguna corrección de producción se haga por SQL ni por tinker: lo que el sistema dejó mal (un compromiso
 * `ejecutado` cuyo mensaje nunca llegó) se arregla con motivo, con auditoría y sin tocar nada más.
 *
 * Corregir ({@see self::corregir()}): sólo lleva el compromiso a `revisar`, `cumplido` o `cancelado` (nunca a `ejecutado`, que sólo
 * lo da una entrega real, ni a un estado que re-arme el motor). Re-sincroniza la entrega desde el mensaje. NO envía nada, NO crea
 * mensajes ni tareas y NO toca otros compromisos.
 *
 * Reintentar ({@see self::reintentar()}): UN solo reintento, sólo si el fallo es de sistema, nadie escribió después ni por otro canal y
 * el mensaje anterior está muerto. Pasa por el mismo camino que el envío normal, así que respeta todos los interruptores.
 */
class LeadCompromisoCorreccionService
{
    /** Los únicos destinos válidos de una corrección. */
    const DESTINOS = [LeadCompromiso::STATUS_REVISAR, LeadCompromiso::STATUS_CUMPLIDO, LeadCompromiso::STATUS_CANCELADO];

    /** Los status desde los que se puede corregir. */
    const ORIGENES = [
        LeadCompromiso::STATUS_EJECUTADO, LeadCompromiso::STATUS_ESPERANDO, LeadCompromiso::STATUS_REVISAR,
        LeadCompromiso::STATUS_CUMPLIDO, LeadCompromiso::STATUS_CANCELADO,
    ];

    /** Cuántos mensajes como máximo se dejan por compromiso: el original y un solo reintento. */
    const TOPE_DE_INTENTOS = 2;

    /**
     * Corrige el estado de un compromiso.
     *
     * @param LeadCompromiso       $compromiso
     * @param array<string, mixed> $datos      `status` (destino), `motivo`, `solicitante`, `resultado` y `entrega_error` (opcionales).
     * @param bool                 $simular    true = no escribe nada.
     * @param string|null          $ip         IP de quien pide (para la auditoría).
     *
     * @return array{http: int, body: array<string, mixed>} Código HTTP y cuerpo de la respuesta.
     */
    public function corregir(LeadCompromiso $compromiso, array $datos, bool $simular, $ip = null): array
    {
        $destino = (string) $datos['status'];
        if (! in_array((string) $compromiso->status, self::ORIGENES, true)) {
            return ['http' => 409, 'body' => [
                'message' => 'Un compromiso ' . (string) $compromiso->status . ' no se corrige por este carril (si está vigente, cancelalo o esperá al comando).',
                'code'    => 'origen_no_corregible',
            ]];
        }

        $motivo        = trim((string) $datos['motivo']);
        $resultado     = isset($datos['resultado']) && trim((string) $datos['resultado']) !== '' ? trim((string) $datos['resultado']) : $motivo;
        $resultado     = mb_substr($resultado, 0, 1000);
        $entrega_error = isset($datos['entrega_error']) && trim((string) $datos['entrega_error']) !== '' ? mb_substr(trim((string) $datos['entrega_error']), 0, 500) : null;
        $clave         = sha1('lead_compromiso|' . (int) $compromiso->id . '|' . $destino . '|' . $resultado . '|' . (string) $entrega_error);

        $entrega_nueva = $this->entrega_desde_el_mensaje($compromiso);

        /* Idempotencia: la misma corrección sobre un compromiso que ya está en ese estado no deja otra fila. */
        $ya_estaba = (string) $compromiso->status === $destino
            && CorreccionAuditada::query()->where('clave', $clave)->where('objeto', CorreccionAuditada::OBJETO_LEAD_COMPROMISO)->exists();
        if ($ya_estaba) {
            return ['http' => 200, 'body' => [
                'dry_run'   => $simular,
                'ya_estaba' => true,
                'message'   => 'El compromiso ya estaba corregido con estos mismos datos: no se cambió nada.',
                'model'     => app(LeadCompromisoService::class)->a_json($compromiso),
            ]];
        }

        if ($simular) {
            return ['http' => 200, 'body' => [
                'dry_run'   => true,
                'message'   => 'Simulación: no se escribió nada. Mandá dry_run=false para corregirlo.',
                'que_haria' => [
                    'compromiso_id'      => (int) $compromiso->id,
                    'status_actual'      => (string) $compromiso->status,
                    'pasaria_a'          => $destino,
                    'entrega_actual'     => $compromiso->entrega,
                    'entrega_pasaria_a'  => $entrega_nueva,
                    'entrega_error'      => $entrega_nueva === LeadCompromiso::ENTREGA_FALLIDO ? $entrega_error : null,
                ],
            ]];
        }

        $correccion = DB::transaction(function () use ($compromiso, $destino, $resultado, $entrega_error, $motivo, $datos, $clave, $ip) {
            $bloqueado = LeadCompromiso::query()->lockForUpdate()->find((int) $compromiso->id);
            $antes     = $this->instantanea($bloqueado);
            $entrega   = $this->entrega_desde_el_mensaje($bloqueado);
            $ahora     = AppTime::now();

            $cambios = [
                'status'               => $destino,
                'resultado'            => $resultado,
                'cerrado_por_admin_id' => null,
                'procesando_desde'     => null,
                'entrega'              => $entrega,
                'entrega_at'           => $ahora,
                'updated_at'           => $ahora,
            ];

            if ($entrega === LeadCompromiso::ENTREGA_FALLIDO) {
                $mensaje = $bloqueado->lead_message_id !== null ? LeadMessage::query()->lockForUpdate()->find((int) $bloqueado->lead_message_id) : null;
                $error   = $entrega_error !== null ? $entrega_error : ($mensaje !== null && trim((string) $mensaje->whatsapp_send_error) !== '' ? mb_substr(trim((string) $mensaje->whatsapp_send_error), 0, 500) : $bloqueado->entrega_error);
                if ($error !== null && $error !== '') {
                    $codigo = app(LeadCompromisoEntregaService::class)->codigo_del_texto((string) $error);
                    $cambios['entrega_error']        = $error;
                    $cambios['entrega_codigo']       = $codigo !== null ? $codigo : $bloqueado->entrega_codigo;
                    $cambios['entrega_reintentable'] = LeadCompromisoEntregaService::es_reintentable($cambios['entrega_codigo']);
                }

                /* El motivo que se aporta también queda en el mensaje fallido que no lo tenía (el defecto original: nunca se guardó). */
                if ($mensaje !== null && $entrega_error !== null && trim((string) $mensaje->whatsapp_send_error) === '') {
                    LeadMessage::query()->where('id', (int) $mensaje->id)->update(['whatsapp_send_error' => $entrega_error]);
                }
            }

            LeadCompromiso::query()->where('id', (int) $bloqueado->id)->update($cambios);
            $despues = $this->instantanea(LeadCompromiso::query()->find((int) $bloqueado->id));

            return CorreccionAuditada::create([
                'objeto'      => CorreccionAuditada::OBJETO_LEAD_COMPROMISO,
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

        return ['http' => 200, 'body' => [
            'dry_run'    => false,
            'model'      => app(LeadCompromisoService::class)->a_json(LeadCompromiso::query()->find((int) $compromiso->id)),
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
     * La entrega que corresponde según lo que SABE el mensaje del hilo (la verdad de Meta), no lo que el compromiso creyó.
     *
     * @param LeadCompromiso $compromiso
     *
     * @return string|null La entrega, o la que ya tenía el compromiso si no hay mensaje.
     */
    private function entrega_desde_el_mensaje(LeadCompromiso $compromiso)
    {
        $mensaje = $compromiso->lead_message_id !== null ? LeadMessage::query()->find((int) $compromiso->lead_message_id) : null;
        if ($mensaje === null) {
            return $compromiso->entrega;
        }

        $estado = (string) $mensaje->whatsapp_delivery_status;
        if (in_array($estado, [LeadCompromiso::ENTREGA_LEIDO, LeadCompromiso::ENTREGA_ENTREGADO, LeadCompromiso::ENTREGA_FALLIDO], true)) {
            return $estado;
        }
        if ((string) $mensaje->status === 'rechazado') {
            return LeadCompromiso::ENTREGA_FALLIDO;
        }
        if ((string) $mensaje->status === 'enviado' && trim((string) $mensaje->whatsapp_message_id) !== '') {
            return LeadCompromiso::ENTREGA_ENVIADO;
        }
        if ((string) $mensaje->status === 'sugerido') {
            return LeadCompromiso::ENTREGA_PENDIENTE;
        }

        return $compromiso->entrega;
    }

    /**
     * La foto del compromiso que va a la auditoría (antes y después).
     *
     * @param LeadCompromiso|null $compromiso
     *
     * @return array<string, mixed>
     */
    private function instantanea($compromiso): array
    {
        if ($compromiso === null) {
            return [];
        }

        return [
            'status'            => (string) $compromiso->status,
            'resultado'         => $compromiso->resultado,
            'entrega'           => $compromiso->entrega,
            'entrega_error'     => $compromiso->entrega_error,
            'entrega_codigo'    => $compromiso->entrega_codigo,
            'lead_message_id'   => $compromiso->lead_message_id,
            'admin_task_id'     => $compromiso->admin_task_id,
            'intentos_de_envio' => (int) $compromiso->intentos_de_envio,
        ];
    }

    // ------------------------------------------------------------------------------------------
    // Reintento seguro
    // ------------------------------------------------------------------------------------------

    /**
     * Las condiciones que impiden reintentar el envío (vacío = se puede). Códigos estables.
     *
     * @param LeadCompromiso $compromiso
     *
     * @return array<int, string>
     */
    public function motivos_en_contra_del_reintento(LeadCompromiso $compromiso): array
    {
        /* Sólo se reintenta un compromiso que quedó para revisar por un fallo de entrega. */
        if ((string) $compromiso->status !== LeadCompromiso::STATUS_REVISAR || (string) $compromiso->entrega !== LeadCompromiso::ENTREGA_FALLIDO) {
            return ['no_esta_en_revisar'];
        }

        $motivos = [];
        $mensaje = $compromiso->lead_message_id !== null ? LeadMessage::query()->find((int) $compromiso->lead_message_id) : null;
        if ($mensaje === null) {
            return ['sin_mensaje_que_reintentar'];
        }

        /* Una sola lead_message viva por compromiso: el anterior tiene que estar muerto (fallido por Meta o rechazado por la API). */
        if ((string) $mensaje->whatsapp_delivery_status !== LeadCompromiso::ENTREGA_FALLIDO && (string) $mensaje->status !== 'rechazado') {
            $motivos[] = 'mensaje_vivo';
        }

        if (! (bool) $compromiso->entrega_reintentable) {
            $motivos[] = 'fallo_no_reintentable';
        }

        $desde = $mensaje->sent_at !== null ? $mensaje->sent_at : $mensaje->created_at;

        /* Otro saliente que SÍ salió después: el lead ya recibió algo. */
        $saliente_posterior = LeadMessage::query()
            ->where('lead_id', (int) $compromiso->lead_id)
            ->where('id', '>', (int) $mensaje->id)
            ->where('sender', '!=', 'lead')
            ->where('status', 'enviado')
            ->where('is_status_event', false)
            ->where(function ($consulta) {
                $consulta->whereNull('whatsapp_delivery_status')->orWhere('whatsapp_delivery_status', '!=', LeadCompromiso::ENTREGA_FALLIDO);
            })
            ->exists();
        if ($saliente_posterior) {
            $motivos[] = 'saliente_posterior';
        }

        if (LeadMessage::query()->where('lead_id', (int) $compromiso->lead_id)->where('id', '>', (int) $mensaje->id)->where('sender', 'lead')->exists()) {
            $motivos[] = 'respuesta_del_lead';
        }

        if ((bool) $compromiso->escribe_lucas || $this->lucas_escribio_por_su_whatsapp($compromiso, $desde)) {
            $motivos[] = 'contacto_por_otro_canal';
        }

        if ((int) $compromiso->intentos_de_envio >= self::TOPE_DE_INTENTOS) {
            $motivos[] = 'tope_de_reintentos';
        }

        return $motivos;
    }

    /**
     * ¿Hay un mensaje saliente del WhatsApp personal de Lucas a ese número después del fallo? Sólo se LEE la tabla
     * (`whatsapp_personal_messages`); lo que Lucas escribió desde WhatsApp Web y el admin no ve no está acá, por eso el pedido
     * exige además que quien llama atestigüe que nadie escribió por otro canal.
     *
     * @param LeadCompromiso      $compromiso
     * @param \Carbon\Carbon|null $desde      Momento del mensaje que falló.
     *
     * @return bool
     */
    private function lucas_escribio_por_su_whatsapp(LeadCompromiso $compromiso, $desde): bool
    {
        if (! Schema::hasTable('whatsapp_personal_messages')) {
            return false;
        }

        $lead = \App\Models\Lead::query()->find((int) $compromiso->lead_id);
        $digitos = $lead !== null ? preg_replace('/\D/', '', (string) $lead->phone) : '';
        if ($digitos === '') {
            return false;
        }

        $consulta = DB::table('whatsapp_personal_messages')
            ->where('direccion', 'out')
            ->whereIn('chat_telefono', [$digitos, '+' . $digitos]);
        if ($desde !== null) {
            $consulta->where('sent_at', '>=', $desde);
        }

        return $consulta->exists();
    }

    /**
     * Reintenta el envío del mensaje de un compromiso que Meta no entregó.
     *
     * @param LeadCompromiso       $compromiso
     * @param array<string, mixed> $datos      `motivo` y `solicitante` (confirmo_sin_contacto_por_otro_canal ya se validó).
     * @param bool                 $simular    true = sólo dice si se puede.
     * @param string|null          $ip
     *
     * @return array{http: int, body: array<string, mixed>}
     */
    public function reintentar(LeadCompromiso $compromiso, array $datos, bool $simular, $ip = null): array
    {
        $motivos = $this->motivos_en_contra_del_reintento($compromiso);
        if ($motivos !== []) {
            return ['http' => 422, 'body' => [
                'dry_run' => $simular,
                'puede'   => false,
                'motivos' => $motivos,
                'message' => 'No se puede reintentar: ' . implode(', ', $motivos) . '.',
            ]];
        }

        if ($simular) {
            return ['http' => 200, 'body' => [
                'dry_run'   => true,
                'puede'     => true,
                'motivos'   => [],
                'message'   => 'Simulación: se puede reintentar. Mandá dry_run=false para dejar un mensaje nuevo (respeta todos los interruptores).',
                'que_haria' => ['compromiso_id' => (int) $compromiso->id, 'mensaje_muerto_id' => (int) $compromiso->lead_message_id, 'intento' => (int) $compromiso->intentos_de_envio + 1],
            ]];
        }

        $tomado = DB::transaction(function () use ($compromiso, $datos, $ip) {
            $bloqueado = LeadCompromiso::query()->lockForUpdate()->find((int) $compromiso->id);
            /* Con el candado puesto se vuelve a mirar: otro pedido igual pudo habérsele adelantado. */
            if ($bloqueado === null || $this->motivos_en_contra_del_reintento($bloqueado) !== []) {
                return false;
            }

            $antes = $this->instantanea($bloqueado);
            LeadCompromiso::query()->where('id', (int) $bloqueado->id)->update([
                'status'           => LeadCompromiso::STATUS_PROCESANDO,
                'procesando_desde' => AppTime::now(),
                'lead_message_id'  => null,
                /* La tarea del primer fallo queda guardada en la auditoría (`antes`) y se suelta del compromiso: si el reintento
                   también falla o vence, Juan tiene que recibir una tarea NUEVA (las guardas de «una por intento» miran este campo). */
                'admin_task_id'    => null,
                'resultado'        => mb_substr('Reintento autorizado: ' . trim((string) $datos['motivo']), 0, 1000),
                'updated_at'       => AppTime::now(),
            ]);

            CorreccionAuditada::create([
                'objeto'      => CorreccionAuditada::OBJETO_LEAD_COMPROMISO,
                'objeto_id'   => (int) $bloqueado->id,
                'accion'      => CorreccionAuditada::ACCION_REINTENTAR,
                'antes'       => json_encode($antes, JSON_UNESCAPED_UNICODE),
                'despues'     => json_encode(['status' => LeadCompromiso::STATUS_PROCESANDO, 'lead_message_id' => null, 'admin_task_id' => null], JSON_UNESCAPED_UNICODE),
                'motivo'      => trim((string) $datos['motivo']),
                'solicitante' => mb_substr((string) $datos['solicitante'], 0, 60),
                'clave'       => sha1('lead_compromiso|' . (int) $bloqueado->id . '|reintentar|' . (int) $bloqueado->lead_message_id),
                'ip'          => $ip !== null ? mb_substr((string) $ip, 0, 45) : null,
            ]);

            return true;
        });

        if (! $tomado) {
            return ['http' => 422, 'body' => ['dry_run' => false, 'puede' => false, 'motivos' => ['no_esta_en_revisar'], 'message' => 'El compromiso cambió mientras se pedía el reintento.']];
        }

        /* El mismo camino que el envío normal: respeta el interruptor general, la política de agenda y «escribe Lucas». */
        app(LeadCompromisoService::class)->ejecutar_el_reintento(LeadCompromiso::query()->find((int) $compromiso->id));

        return ['http' => 200, 'body' => [
            'dry_run' => false,
            'puede'   => true,
            'model'   => app(LeadCompromisoService::class)->a_json(LeadCompromiso::query()->find((int) $compromiso->id)),
        ]];
    }
}
